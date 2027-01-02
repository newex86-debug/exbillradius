<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * EXRadius Core SQL & RFC 5176 CoA/PoD Engine
 * - Manages FreeRADIUS-compatible SQL tables: nas, radcheck, radreply, radgroupreply, radusergroup, radacct, radpostauth
 * - Handles OpenVPN IP pool allocation (10.9.0.x), Pending Reload workflow, CoA/PoD Disconnect, Online Sessions & Auth Logs
 */
class RadiusService
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function getSetting(string $key, string $default = ''): string
    {
        $row = $this->db->queryOne('SELECT setting_value FROM settings WHERE setting_key = :k LIMIT 1', [':k' => $key]);
        $val = isset($row['setting_value']) ? (string) $row['setting_value'] : '';
        return $val !== '' ? $val : $default;
    }

    public function setSetting(string $key, string $value, string $group = 'radius'): void
    {
        $now = date('Y-m-d H:i:s');
        $exists = $this->db->queryOne('SELECT setting_key FROM settings WHERE setting_key = :k LIMIT 1', [':k' => $key]);
        if ($exists) {
            $this->db->update('settings', ['setting_value' => $value, 'updated_at' => $now], 'setting_key = :k', [':k' => $key]);
        } else {
            $this->db->insert('settings', [
                'setting_key' => $key,
                'setting_value' => $value,
                'setting_group' => $group,
                'updated_at' => $now,
            ]);
        }
    }

    public function markPendingReload(bool $pending = true): void
    {
        $this->setSetting('exradius_pending_reload', $pending ? '1' : '0', 'radius');
    }

    private function readVpnSnapshot(): array
    {
        $snapPath = '/run/exradius-vpn/addresses.json';
        if (is_file($snapPath) && is_readable($snapPath)) {
            $raw = @file_get_contents($snapPath);
            $decoded = $raw !== false ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return [];
    }

    private function readManagedVpnCredential(int $routerId): array
    {
        if ($routerId <= 0) {
            return [];
        }
        $credPath = "/run/exradius-vpn/credentials/{$routerId}.json";
        if (is_file($credPath) && is_readable($credPath)) {
            $raw = @file_get_contents($credPath);
            $decoded = $raw !== false ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return [];
    }

    private static function generateManagedVpnAccount(): string
    {
        return 'exr-' . bin2hex(random_bytes(8));
    }

    private static function generateRadiusSecret(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function allocateNextVpnIp(?int $excludeNasId = null, ?int $excludeRouterId = null, string $vpnType = 'sstp'): string
    {
        $used = [];
        foreach ($this->db->query('SELECT id, nasname, vpn_ip FROM nas') as $n) {
            if ($excludeNasId && (int) $n['id'] === $excludeNasId) continue;
            if (!empty($n['nasname'])) $used[(string) $n['nasname']] = true;
            if (!empty($n['vpn_ip'])) $used[(string) $n['vpn_ip']] = true;
        }
        foreach ($this->db->query('SELECT id, host, vpn_ip FROM routers') as $r) {
            if ($excludeRouterId && (int) $r['id'] === $excludeRouterId) continue;
            if (!empty($r['host'])) $used[(string) $r['host']] = true;
            if (!empty($r['vpn_ip'])) $used[(string) $r['vpn_ip']] = true;
        }

        $snap = $this->readVpnSnapshot();
        $proto = strtolower(trim($vpnType ?: 'sstp'));

        if ($proto === 'wireguard') {
            $wgPool = $snap['pools']['wireguard'] ?? [];
            foreach ((array) ($wgPool['occupied'] ?? []) as $cidr) {
                $ipPart = explode('/', (string) $cidr, 2)[0];
                if ($ipPart !== '') $used[$ipPart] = true;
            }
            $firstLong = ip2long((string) ($wgPool['first'] ?? '10.218.40.11'));
            $lastLong = ip2long((string) ($wgPool['last'] ?? '10.218.40.253'));
            if ($firstLong !== false && $lastLong !== false && $firstLong <= $lastLong) {
                for ($cur = $firstLong; $cur <= $lastLong; $cur++) {
                    $cand = long2ip($cur);
                    if ($cand !== false && !isset($used[$cand])) {
                        return $cand;
                    }
                }
            }
            throw new \RuntimeException('Pool IP WireGuard (10.218.40.11–253) penuh.');
        }

        // SoftEther SSTP / OpenVPN uses /30 step=4 reservations (10.218.42.201, 205, 209, ... 237)
        $sePool = $snap['pools']['softether'] ?? [];
        foreach ((array) ($sePool['occupied'] ?? []) as $occIp) {
            $occIp = trim((string) $occIp);
            if ($occIp !== '') $used[$occIp] = true;
        }
        $firstLong = ip2long((string) ($sePool['first'] ?? '10.218.42.201'));
        $lastLong = ip2long((string) ($sePool['last'] ?? '10.218.42.237'));
        $step = max(1, (int) ($sePool['step'] ?? 4));
        if ($firstLong !== false && $lastLong !== false && $firstLong <= $lastLong) {
            for ($cur = $firstLong; $cur <= $lastLong; $cur += $step) {
                $cand = long2ip($cur);
                if ($cand !== false && !isset($used[$cand])) {
                    return $cand;
                }
            }
        }
        throw new \RuntimeException('Pool IP VPN SoftEther (10.218.42.201–237) sudah penuh.');
    }

    public function getServerConfig(): array
    {
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? '157.66.140.29'));
        $hostOnly = preg_replace('/:\d+$/', '', $host) ?: '157.66.140.29';
        $detectedPublic = filter_var($hostOnly, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            ? $hostOnly
            : (string) @gethostbyname($hostOnly);
        if (!filter_var($detectedPublic, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $detectedPublic = '157.66.140.29';
        }

        $publicIp = $this->getSetting('radius_public_ip', $this->getSetting('radius_server_public_ip', $detectedPublic));
        $vpnType = $this->getSetting('radius_vpn_type', $this->getSetting('radius_server_vpn_type', 'sstp'));
        $wgIp = $this->getSetting('radius_vpn_ip', '10.218.40.1');
        $sstpIp = $this->getSetting('radius_sstp_vpn_ip', $this->getSetting('radius_server_vpn_ip', '10.218.42.1'));
        $ovpnIp = $this->getSetting('radius_openvpn_vpn_ip', $sstpIp);
        $vpnHost = $this->getSetting('radius_vpn_host', $hostOnly ?: $publicIp);
        $connMode = $this->getSetting('radius_connection_mode', 'hybrid');

        $vpnIps = [
            'wireguard' => $wgIp,
            'sstp' => $sstpIp,
            'openvpn' => $ovpnIp,
            'l2tp' => $sstpIp,
        ];
        $activeVpnIp = $vpnIps[$vpnType] ?? $sstpIp;

        return [
            'public_ip' => $publicIp,
            'vpn_host' => $vpnHost,
            'active_server_ip' => $connMode === 'vpn' ? $activeVpnIp : $publicIp,
            'vpn_ip' => $activeVpnIp,
            'vpn_type' => $vpnType,
            'vpn_ips' => $vpnIps,
            'sstp_port' => (int) $this->getSetting('radius_sstp_vpn_port', '4443'),
            'openvpn_port' => (int) $this->getSetting('radius_openvpn_vpn_port', '1194'),
            'wireguard_port' => (int) $this->getSetting('radius_vpn_port', '51820'),
            'wireguard_public_key' => $this->getSetting('radius_wireguard_public_key', ''),
            'l2tp_ipsec_psk' => $this->getSetting('radius_l2tp_ipsec_psk', ''),
            'connection_mode' => $connMode,
            'auth_port' => (int) $this->getSetting('radius_auth_port', '1812'),
            'acct_port' => (int) $this->getSetting('radius_acct_port', '1813'),
            'coa_port' => (int) $this->getSetting('radius_coa_port', '3799'),
            'default_secret' => $this->getSetting('radius_default_secret', 'EXRadiusSecret2026!EXRadius'),
            'pop_lock_mode' => $this->getSetting('radius_pop_lock_mode', 'roaming'),
            'pending_reload' => $this->getSetting('exradius_pending_reload', '1') === '1',
            'last_applied_at' => $this->getSetting('exradius_last_applied_at', ''),
        ];
    }

    public function saveServerConnectionConfig(array $in): array
    {
        $connMode = in_array((string) ($in['connection_mode'] ?? 'hybrid'), ['hybrid', 'public_ip', 'vpn'], true)
            ? (string) $in['connection_mode']
            : 'hybrid';
        $publicIp = trim((string) ($in['public_ip'] ?? ''));
        $vpnIp = trim((string) ($in['vpn_ip'] ?? ''));
        $vpnType = in_array((string) ($in['vpn_type'] ?? 'sstp'), ['openvpn', 'wireguard', 'sstp', 'l2tp'], true)
            ? (string) $in['vpn_type']
            : 'sstp';

        if ($publicIp !== '' && !filter_var($publicIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new \InvalidArgumentException('IP Public Server EXRadius harus IPv4 valid.');
        }
        if ($vpnIp !== '' && !filter_var($vpnIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new \InvalidArgumentException('IP VPN Server EXRadius harus IPv4 valid (contoh: 10.218.42.1 atau 10.218.40.1).');
        }

        if ($publicIp !== '') {
            $this->setSetting('radius_public_ip', $publicIp);
            $this->setSetting('radius_server_public_ip', $publicIp);
        }
        if ($vpnIp !== '') {
            if ($vpnType === 'wireguard') {
                $this->setSetting('radius_vpn_ip', $vpnIp);
            } else {
                $this->setSetting('radius_sstp_vpn_ip', $vpnIp);
                $this->setSetting('radius_openvpn_vpn_ip', $vpnIp);
            }
            $this->setSetting('radius_server_vpn_ip', $vpnIp);
        }
        $this->setSetting('radius_vpn_type', $vpnType);
        $this->setSetting('radius_server_vpn_type', $vpnType);
        $this->setSetting('radius_connection_mode', $connMode);
        $this->setSetting('radius_auth_port', (string) max(1, min(65535, (int) ($in['auth_port'] ?? 1812))));
        $this->setSetting('radius_acct_port', (string) max(1, min(65535, (int) ($in['acct_port'] ?? 1813))));
        $this->setSetting('radius_coa_port', (string) max(1, min(65535, (int) ($in['coa_port'] ?? 3799))));
        if (!empty($in['default_secret'])) {
            $sec = trim((string) $in['default_secret']);
            if (strlen($sec) < 24) {
                throw new \InvalidArgumentException('RADIUS Secret minimal 24 karakter agar diterima FreeRADIUS dynamic client.');
            }
            $this->setSetting('radius_default_secret', $sec);
        }
        $this->markPendingReload(true);
        return $this->getServerConfig();
    }

    public function syncNasFromRouter(array $router, ?string $secret = null, int $coaPort = 3799): int
    {
        $connType = in_array((string) ($router['connection_type'] ?? 'public_ip'), ['public_ip', 'vpn'], true)
            ? (string) $router['connection_type']
            : 'public_ip';
        $vpnType = trim((string) ($router['vpn_type'] ?? ''));
        if ($connType === 'vpn' && $vpnType === '') {
            $vpnType = 'openvpn';
        }
        $vpnIp = trim((string) ($router['vpn_ip'] ?? ''));
        $publicIp = trim((string) ($router['public_ip'] ?? ''));
        $rawHost = trim((string) ($router['host'] ?? ''));
        if ($connType === 'vpn' && $vpnIp === '' && $rawHost !== '') $vpnIp = $rawHost;
        if ($connType === 'public_ip' && $publicIp === '' && $rawHost !== '') $publicIp = $rawHost;
        $effectiveNasIp = ($connType === 'vpn' && $vpnIp !== '') ? $vpnIp : (($publicIp !== '') ? $publicIp : $rawHost);

        $existing = !empty($router['id'])
            ? $this->db->queryOne('SELECT id, secret FROM nas WHERE router_id = :rid OR nasname = :host LIMIT 1', [':rid' => $router['id'], ':host' => $effectiveNasIp])
            : $this->db->queryOne('SELECT id, secret FROM nas WHERE nasname = :host LIMIT 1', [':host' => $effectiveNasIp]);

        $cfg = $this->getServerConfig();
        $existingSecret = trim((string) ($existing['secret'] ?? ''));
        $genSecret = $secret ?: (strlen($existingSecret) >= 24 ? $existingSecret : self::generateRadiusSecret());
        $data = [
            'nasname' => $effectiveNasIp,
            'shortname' => (string) ($router['name'] ?? $effectiveNasIp),
            'type' => 'mikrotik',
            'ports' => $cfg['auth_port'],
            'secret' => $genSecret,
            'server' => 'default',
            'description' => (string) ($router['location'] ?? 'RADIUS Client'),
            'coa_port' => $coaPort > 0 ? $coaPort : $cfg['coa_port'],
            'router_id' => !empty($router['id']) ? (int) $router['id'] : null,
            'pop_id' => !empty($router['pop_id']) ? (int) $router['pop_id'] : null,
            'connection_type' => $connType,
            'vpn_type' => $connType === 'vpn' ? $vpnType : '',
            'vpn_ip' => $vpnIp !== '' ? $vpnIp : null,
            'public_ip' => $publicIp !== '' ? $publicIp : null,
            'ros_version' => MikroTikScriptService::normalizeVersionKey($router['ros_version'] ?? 'auto', 'auto'),
            'wan_mode' => (string) ($router['wan_mode'] ?? 'single'),
            'wan_gw_1' => (string) ($router['wan_gw_1'] ?? ''),
            'wan_gw_2' => (string) ($router['wan_gw_2'] ?? ''),
            'wan_gw_3' => (string) ($router['wan_gw_3'] ?? ''),
            'mode' => 'live',
            'status' => (string) ($router['status'] ?? 'offline'),
        ];

        $this->markPendingReload(true);
        if ($existing) {
            if ($secret === null || $secret === '') {
                unset($data['secret']);
            }
            $this->db->update('nas', $data, 'id = :id', [':id' => (int) $existing['id']]);
            return (int) $existing['id'];
        }
        $data['created_at'] = date('Y-m-d H:i:s');
        return $this->db->insert('nas', $data);
    }

    public function getOverview(?int $popScope = null): array
    {
        $cfg = $this->getServerConfig();
        $pArg = $popScope ? [':pid' => $popScope] : [];
        $nasRows = $this->db->query(
            "SELECT n.*, r.id AS linked_router_id, r.name AS router_name, r.host AS router_host, r.api_port, r.winbox_port,
                    r.username AS api_username, r.password AS api_password, r.area_name, r.last_status_note, r.last_latency_ms,
                    p.code AS pop_code, p.name AS pop_name
             FROM nas n
             LEFT JOIN routers r ON r.id = n.router_id
             LEFT JOIN pops p ON p.id = COALESCE(n.pop_id, r.pop_id)
             " . ($popScope ? 'WHERE COALESCE(n.pop_id, r.pop_id, 1) = :pid' : '') . '
             ORDER BY n.id DESC',
            $pArg
        );

        $onlineCnt = 0;
        $offlineCnt = 0;
        foreach ($nasRows as &$n) {
            $st = strtolower((string) ($n['status'] ?? 'online'));
            if ($st === 'online') {
                $onlineCnt++;
            } else {
                $offlineCnt++;
            }
            $n['ros_version'] = MikroTikScriptService::normalizeVersionKey($n['ros_version'] ?? 'auto', 'auto');
            $n['ros_label'] = MikroTikScriptService::labelFor($n['ros_version']);
            $det = MikroTikScriptService::detectMetaFromNote((string) ($n['last_status_note'] ?? ''));
            $n['detected_ros_raw'] = $det['raw'] ?? null;
            $n['detected_ros_key'] = $det['key'] ?? null;
            $n['detected_ros_short'] = $det['short'] ?? null;
            $n['effective_note'] = ($n['last_status_note'] ?? '') !== ''
                ? $n['last_status_note']
                : ($st === 'online' ? 'API terautentikasi; accounting mutakhir.' : 'Tunnel / router tidak merespons.');
        }
        unset($n);

        $stats = [
            'total_nas' => count($nasRows),
            'online_nas' => $onlineCnt,
            'offline_nas' => $offlineCnt,
            'pending_reload' => $cfg['pending_reload'],
            'total_users' => (int) ($this->db->queryOne('SELECT COUNT(DISTINCT username) AS c FROM radcheck')['c'] ?? 0),
            'online_sessions' => (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM radacct WHERE acctstoptime IS NULL')['c'] ?? 0),
        ];

        $scriptSvc = new MikroTikScriptService();
        $ctx = \App\Core\TenantContext::current();
        return [
            'is_landlord' => !empty($ctx['is_landlord']),
            'config' => $cfg,
            'stats' => $stats,
            'nas_list' => $nasRows,
            'ros_versions' => MikroTikScriptService::versionCatalog(),
            'multi_wan_modes' => MikroTikScriptService::multiWanCatalog(),
            'sample_script' => !empty($nasRows) ? $this->buildScriptForNas($nasRows[0], []) : $scriptSvc->generate([
                'name' => 'MIKROTIK-PUSAT',
                'connection_type' => 'vpn',
                'vpn_type' => $cfg['vpn_type'] ?: 'sstp',
                'vpn_ip' => '10.218.42.201',
                'ros_version' => 'auto',
            ], $cfg, $cfg['default_secret'], []),
        ];
    }

    public function buildScriptForNas(array $nasOrRouter, array $opts = []): array
    {
        $cfg = $this->getServerConfig();
        if (($cfg['l2tp_ipsec_psk'] ?? '') === '') {
            $snap = $this->readVpnSnapshot();
            if (!empty($snap['l2tp_psk'])) {
                $cfg['l2tp_ipsec_psk'] = (string) $snap['l2tp_psk'];
            }
        }
        $secret = trim((string) ($nasOrRouter['secret'] ?? '')) ?: $cfg['default_secret'];
        $routerId = (int) ($nasOrRouter['router_id'] ?? ($nasOrRouter['linked_router_id'] ?? ($nasOrRouter['id'] ?? 0)));
        $cred = $this->readManagedVpnCredential($routerId);
        $vpnAccount = trim((string) ($cred['account'] ?? ($nasOrRouter['vpn_account'] ?? '')));
        $vpnPass = trim((string) ($cred['password'] ?? ''));
        $wgPrivKey = trim((string) ($cred['private_key'] ?? ''));
        $wgPubKey = trim((string) ($cred['public_key'] ?? ''));

        $cfg['isolir_rate'] = $this->getSetting('radius_isolir_rate', '128k/128k');
        $cfg['isolir_pool'] = $this->getSetting('radius_isolir_pool', 'POOL-ISOLIR');
        $baseUrl = function_exists('app_base_url') ? rtrim((string) app_base_url(), '/') : ('https://' . ($cfg['vpn_host'] ?: 'ex-radius.com'));
        $cfg['isolir_url'] = $baseUrl . '/portal.php?isolir=1';
        $cfg['snmp_pass'] = substr(hash('sha256', 'snmp|' . $secret . '|' . ($routerId ?: '0')), 0, 16);
        try {
            $cfg['packages'] = $this->db->query('SELECT * FROM packages WHERE is_active = 1 ORDER BY category ASC, id ASC');
        } catch (\Throwable) {
            $cfg['packages'] = [];
        }

        $scriptSvc = new MikroTikScriptService();
        $merged = array_merge($nasOrRouter, [
            'id' => $routerId ?: (int) ($nasOrRouter['id'] ?? 0),
            'name' => $nasOrRouter['shortname'] ?? ($nasOrRouter['router_name'] ?? ($nasOrRouter['name'] ?? 'MIKROTIK')),
            'host' => $nasOrRouter['nasname'] ?? ($nasOrRouter['router_host'] ?? ($nasOrRouter['host'] ?? '')),
            'connection_type' => $nasOrRouter['connection_type'] ?? ($nasOrRouter['router_connection_type'] ?? 'public_ip'),
            'vpn_type' => $nasOrRouter['vpn_type'] ?? ($nasOrRouter['router_vpn_type'] ?? 'sstp'),
            'vpn_ip' => $nasOrRouter['vpn_ip'] ?? ($nasOrRouter['router_vpn_ip'] ?? ''),
            'username' => $nasOrRouter['api_username'] ?? ($nasOrRouter['username'] ?? 'exradius_api'),
            'password' => $nasOrRouter['api_password'] ?? ($nasOrRouter['password'] ?? ''),
            'vpn_account' => $vpnAccount,
            'vpn_password' => $vpnPass,
            'wireguard_router_private_key' => $wgPrivKey,
            'wireguard_router_public_key' => $wgPubKey,
        ]);
        return $scriptSvc->generate($merged, $cfg, $secret, $opts);
    }

    public function saveNas(array $in, array $actor, ?int $popScope = null): array
    {
        $id = isset($in['id']) && (int) $in['id'] > 0 ? (int) $in['id'] : null;
        $useVpnAuto = !empty($in['use_vpn_auto']) || (($in['connection_type'] ?? '') === 'vpn' && trim((string) ($in['vpn_ip'] ?? '')) === '' && trim((string) ($in['nasname'] ?? '')) === '');
        $connType = $useVpnAuto || ($in['connection_type'] ?? '') === 'vpn' ? 'vpn' : 'public_ip';
        $cfgServer = $this->getServerConfig();
        $defaultVpnProto = in_array($cfgServer['vpn_type'], ['sstp', 'openvpn', 'wireguard', 'l2tp'], true) ? $cfgServer['vpn_type'] : 'sstp';
        $vpnType = $connType === 'vpn' ? (in_array((string) ($in['vpn_type'] ?? ''), ['openvpn', 'wireguard', 'sstp', 'l2tp'], true) ? (string) $in['vpn_type'] : $defaultVpnProto) : '';

        $existingNas = $id ? $this->db->queryOne('SELECT * FROM nas WHERE id = :id', [':id' => $id]) : null;
        $existingRouter = ($existingNas && !empty($existingNas['router_id']))
            ? $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => (int) $existingNas['router_id']])
            : null;

        if ($useVpnAuto) {
            $curVpnIp = ($existingNas && !empty($existingNas['vpn_ip']) && ($existingNas['connection_type'] ?? '') === 'vpn')
                ? (string) $existingNas['vpn_ip']
                : '';
            $isLegacyRange = str_starts_with($curVpnIp, '10.9.0.') || str_starts_with($curVpnIp, '10.88.0.');
            $isWrongSubnet = $curVpnIp !== '' && (
                ($vpnType === 'wireguard' && !str_starts_with($curVpnIp, '10.218.40.'))
                || ($vpnType !== 'wireguard' && !str_starts_with($curVpnIp, '10.218.42.'))
            );
            $nasname = ($curVpnIp !== '' && !$isLegacyRange && !$isWrongSubnet)
                ? $curVpnIp
                : $this->allocateNextVpnIp($id, $existingNas['router_id'] ?? null, $vpnType);
            $vpnIp = $nasname;
            $publicIp = '';
        } else {
            $rawNas = trim((string) ($in['nasname'] ?? ($in['public_ip'] ?? ($in['vpn_ip'] ?? ''))));
            if ($rawNas === '0.0.0.0' || $rawNas === '0.0.0.0/0') {
                throw new \InvalidArgumentException('Wildcard 0.0.0.0/0 dilarang! Gunakan IPv4 spesifik atau aktifkan VPN Tunnel.');
            }
            if (!filter_var($rawNas, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                throw new \InvalidArgumentException('IP Sumber NAS harus berupa alamat IPv4 yang valid.');
            }
            $nasname = $rawNas;
            $vpnIp = $connType === 'vpn' ? $rawNas : '';
            $publicIp = $connType === 'public_ip' ? $rawNas : '';
        }

        $shortname = trim((string) ($in['shortname'] ?? ''));
        if ($shortname === '') {
            throw new \InvalidArgumentException('Shortname / Nama Singkat Router wajib diisi.');
        }
        $dup = $this->db->queryOne(
            'SELECT id, shortname FROM nas WHERE LOWER(nasname) = LOWER(:ip) AND id != :id LIMIT 1',
            [':ip' => $nasname, ':id' => $id ?: 0]
        );
        if ($dup) {
            throw new \RuntimeException("IP NAS {$nasname} sudah dipakai oleh NAS '{$dup['shortname']}'.");
        }

        $secret = trim((string) ($in['secret'] ?? ''));
        if ($secret === '') {
            $secret = self::generateRadiusSecret();
        } elseif (strlen($secret) < 24) {
            throw new \InvalidArgumentException('RADIUS Secret Key minimal 24 karakter agar diterima FreeRADIUS dynamic client.');
        }
        $nasVendor = in_array((string) ($in['type'] ?? 'mikrotik'), ['mikrotik', 'other'], true) ? (string) ($in['type'] ?? 'mikrotik') : 'mikrotik';
        $coaPort = max(1, min(65535, (int) ($in['coa_port'] ?? 3799)));
        $popId = $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : 1);
        $rosVer = MikroTikScriptService::normalizeVersionKey($in['ros_version'] ?? 'auto', 'auto');
        $rawWan = (string) ($in['wan_mode'] ?? 'single');
        $wanMode = isset(MikroTikScriptService::MULTI_WAN_MODES[$rawWan]) ? $rawWan : 'single';
        $now = date('Y-m-d H:i:s');

        $routerId = !empty($in['router_id']) ? (int) $in['router_id'] : ($existingNas['router_id'] ?? null);
        $isManagedSoftEther = ($connType === 'vpn') && in_array($vpnType, ['sstp', 'openvpn', 'l2tp'], true);
        $vpnAccount = $isManagedSoftEther
            ? (($existingRouter && !empty($existingRouter['vpn_account'])) ? (string) $existingRouter['vpn_account'] : self::generateManagedVpnAccount())
            : null;

        $routerQuotaChecked = false;
        if (!$routerId) {
            $matchedRtr = $this->db->queryOne('SELECT id, vpn_account FROM routers WHERE LOWER(host) = LOWER(:h) OR LOWER(name) = LOWER(:n) LIMIT 1', [':h' => $nasname, ':n' => $shortname]);
            if ($matchedRtr) {
                $routerId = (int) $matchedRtr['id'];
                if ($isManagedSoftEther) {
                    $vpnAccount = !empty($matchedRtr['vpn_account']) ? (string) $matchedRtr['vpn_account'] : self::generateManagedVpnAccount();
                } else {
                    $vpnAccount = null;
                }
                $this->db->update('routers', [
                    'host' => $nasname,
                    'connection_type' => $connType,
                    'vpn_type' => $vpnType,
                    'vpn_ip' => $vpnIp ?: null,
                    'vpn_ip_auto' => $useVpnAuto ? 1 : 0,
                    'vpn_account' => $vpnAccount,
                    'public_ip' => $publicIp ?: null,
                    'mode' => 'live',
                ], 'id = :id', [':id' => $routerId]);
            } else {
                \App\Core\TenantContext::checkQuota($this->db, 'routers', 1);
                $routerQuotaChecked = true;
                $routerId = $this->db->insert('routers', [
                    'name' => $shortname,
                    'host' => $nasname,
                    'api_port' => 8728,
                    'winbox_port' => 8291,
                    'username' => 'exradius_api',
                    'password' => substr(hash('sha256', $secret . '|' . $shortname), 0, 14),
                    'location' => 'POP #' . $popId,
                    'pop_id' => $popId,
                    'connection_type' => $connType,
                    'vpn_type' => $vpnType,
                    'vpn_ip' => $vpnIp ?: null,
                    'vpn_ip_auto' => $useVpnAuto ? 1 : 0,
                    'vpn_account' => $vpnAccount,
                    'public_ip' => $publicIp ?: null,
                    'ros_version' => $rosVer,
                    'wan_mode' => $wanMode,
                    'wan_gw_1' => trim((string) ($in['wan_gw_1'] ?? '')),
                    'wan_gw_2' => trim((string) ($in['wan_gw_2'] ?? '')),
                    'wan_gw_3' => trim((string) ($in['wan_gw_3'] ?? '')),
                    'mode' => 'live',
                    'status' => 'offline',
                    'last_status_note' => 'Menunggu koneksi router / script diterapkan.',
                    'last_sync' => $now,
                    'created_at' => $now,
                ]);
            }
        } elseif ($existingRouter) {
            $this->db->update('routers', [
                'host' => $nasname,
                'connection_type' => $connType,
                'vpn_type' => $vpnType,
                'vpn_ip' => $vpnIp ?: null,
                'vpn_ip_auto' => $useVpnAuto ? 1 : 0,
                'vpn_account' => $vpnAccount,
                'public_ip' => $publicIp ?: null,
                'mode' => 'live',
            ], 'id = :id', [':id' => $routerId]);
        }

        $data = [
            'nasname' => $nasname,
            'shortname' => $shortname,
            'type' => $nasVendor,
            'ports' => 1812,
            'secret' => $secret,
            'server' => 'default',
            'description' => trim((string) ($in['description'] ?? 'RADIUS Client')),
            'coa_port' => $coaPort,
            'router_id' => $routerId,
            'pop_id' => $popId,
            'connection_type' => $connType,
            'vpn_type' => $vpnType,
            'vpn_ip' => $vpnIp ?: null,
            'public_ip' => $publicIp ?: null,
            'ros_version' => $rosVer,
            'wan_mode' => $wanMode,
            'wan_gw_1' => trim((string) ($in['wan_gw_1'] ?? '')),
            'wan_gw_2' => trim((string) ($in['wan_gw_2'] ?? '')),
            'wan_gw_3' => trim((string) ($in['wan_gw_3'] ?? '')),
            'mode' => 'live',
            'status' => $existingNas['status'] ?? 'offline',
        ];

        if ($id && $existingNas) {
            $this->db->update('nas', $data, 'id = :id', [':id' => $id]);
        } else {
            if (!$routerQuotaChecked) {
                \App\Core\TenantContext::checkQuota($this->db, 'routers', 1);
            }
            $data['created_at'] = $now;
            $id = $this->db->insert('nas', $data);
        }

        $this->markPendingReload(true);
        $saved = $this->db->queryOne(
            'SELECT n.*, r.name AS router_name, r.host AS router_host, r.api_port, r.username AS api_username, r.password AS api_password, r.vpn_account
             FROM nas n LEFT JOIN routers r ON r.id = n.router_id WHERE n.id = :id',
            [':id' => $id]
        );
        $script = $this->buildScriptForNas($saved ?: $data, ['force' => true]);
        return ['id' => $id, 'nas' => $saved, 'script' => $script];
    }

    public function regenerateSecret(int $nasId, array $actor): array
    {
        $nas = $this->db->queryOne(
            'SELECT n.*, r.name AS router_name, r.host AS router_host, r.api_port, r.username AS api_username, r.password AS api_password, r.vpn_account
             FROM nas n LEFT JOIN routers r ON r.id = n.router_id WHERE n.id = :id',
            [':id' => $nasId]
        );
        if (!$nas) {
            throw new \RuntimeException('Klien NAS tidak ditemukan.');
        }
        $newSecret = self::generateRadiusSecret();
        $this->db->update('nas', ['secret' => $newSecret, 'mode' => 'live'], 'id = :id', [':id' => $nasId]);
        $this->markPendingReload(true);
        $nas['secret'] = $newSecret;
        return ['id' => $nasId, 'secret' => $newSecret, 'script' => $this->buildScriptForNas($nas, ['force' => true])];
    }

    public function validateAndApplyNas(array $actor, ?int $popScope = null): array
    {
        $nasList = $this->db->query(
            'SELECT * FROM nas' . ($popScope ? ' WHERE pop_id = :pid' : ''),
            $popScope ? [':pid' => $popScope] : []
        );
        $invalid = [];
        $shortSecrets = [];
        $validCnt = 0;
        foreach ($nasList as $n) {
            $ip = trim((string) ($n['nasname'] ?? ''));
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || $ip === '0.0.0.0') {
                $invalid[] = "#{$n['id']} ({$n['shortname']})";
                continue;
            }
            if (($n['mode'] ?? '') !== 'live') {
                $this->db->update('nas', ['mode' => 'live'], 'id = :id', [':id' => (int) $n['id']]);
            }
            if (strlen((string) ($n['secret'] ?? '')) < 24) {
                $shortSecrets[] = "#{$n['id']} ({$n['shortname']})";
            }
            $validCnt++;
        }
        if (!empty($invalid)) {
            throw new \RuntimeException('Ditemukan IP NAS tidak valid/wildcard: ' . implode(', ', $invalid));
        }
        if (!empty($shortSecrets)) {
            throw new \RuntimeException('Secret RADIUS kurang dari 24 karakter (klik Regenerate): ' . implode(', ', $shortSecrets));
        }

        // Probe real FreeRADIUS daemon auth socket if local UDP/1812 is bound
        $daemonNote = 'EXRadius SQL aktif';
        if (function_exists('socket_create')) {
            $s = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
            if ($s) {
                @socket_set_option($s, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 0, 'usec' => 350000]);
                // Status-Server (code 12) check to local FreeRADIUS loopback
                $ra = random_bytes(16);
                $pkt = chr(12) . chr(1) . pack('n', 20) . $ra;
                @socket_sendto($s, $pkt, strlen($pkt), 0, '127.0.0.1', 1812);
                $buf = '';
                $f = '';
                $fp = 0;
                $rx = @socket_recvfrom($s, $buf, 256, 0, $f, $fp);
                @socket_close($s);
                if (is_int($rx) && $rx >= 20) {
                    $daemonNote = 'Daemon FreeRADIUS UDP 1812 merespons langsung';
                }
            }
        }

        $now = date('Y-m-d H:i:s');
        $this->markPendingReload(false);
        $this->setSetting('exradius_last_applied_at', $now, 'radius');
        return [
            'applied_nas' => $validCnt,
            'applied_at' => $now,
            'message' => "Konfigurasi {$validCnt} klien NAS valid (live mode, {$daemonNote}).",
        ];
    }

    public function testNasConnection(int $nasId): array
    {
        $nas = $this->db->queryOne(
            'SELECT n.*, r.api_port, r.winbox_port, r.host AS router_host, r.username AS api_username, r.password AS api_password
             FROM nas n LEFT JOIN routers r ON r.id = n.router_id WHERE n.id = :id',
            [':id' => $nasId]
        );
        if (!$nas) {
            throw new \RuntimeException('Klien NAS tidak ditemukan.');
        }
        $ip = (string) ($nas['nasname'] ?: $nas['router_host']);
        $port = (int) ($nas['api_port'] ?: 8728);
        $apiUser = trim((string) ($nas['api_username'] ?? ''));
        $apiPass = (string) ($nas['api_password'] ?? '');

        $ok = false;
        $lat = 0.0;
        $note = '';
        $telemetry = null;

        if ($apiUser !== '' && $apiPass !== '') {
            $api = new RouterOsApiClient();
            if ($api->connect($ip, $port, $apiUser, $apiPass, 2.5)) {
                $ok = true;
                $telemetry = $api->fetchTelemetry();
                $lat = (float) ($telemetry['latency_ms'] ?: $api->getLatencyMs());
                $api->disconnect();
                $ver = $telemetry['version'] !== '' ? " • ROS {$telemetry['version']}" : '';
                $note = "RouterOS API terautentikasi ({$lat} ms{$ver}, {$telemetry['active_sessions']} sesi aktif).";
            } else {
                $lat = $api->getLatencyMs();
                $note = $api->getLastError() ?: "Gagal koneksi ke RouterOS API {$ip}:{$port}.";
            }
        } else {
            $t0 = microtime(true);
            $fp = @fsockopen($ip, $port, $errno, $errstr, 2.0);
            $lat = round((microtime(true) - $t0) * 1000, 1);
            if (is_resource($fp)) {
                fclose($fp);
                $ok = true;
                $note = "Port API {$ip}:{$port} terbuka ({$lat} ms); kredensial API belum lengkap.";
            } else {
                $note = "Timeout / gagal koneksi ke {$ip}:{$port} (" . ($errstr ?: "Errno {$errno}") . ').';
            }
        }

        $status = $ok ? 'online' : 'offline';
        $this->db->update('nas', ['status' => $status, 'mode' => 'live'], 'id = :id', [':id' => $nasId]);
        if (!empty($nas['router_id'])) {
            $updRouter = [
                'status' => $status,
                'mode' => 'live',
                'last_status_note' => $note,
                'last_latency_ms' => $lat,
                'last_sync' => date('Y-m-d H:i:s'),
            ];
            if (is_array($telemetry)) {
                $updRouter['cpu_load'] = $telemetry['cpu_load'];
                $updRouter['ram_usage'] = $telemetry['ram_usage'];
                if ($telemetry['uptime'] !== '') {
                    $updRouter['uptime'] = $telemetry['uptime'];
                }
                $updRouter['active_sessions'] = $telemetry['active_sessions'];
            }
            $this->db->update('routers', $updRouter, 'id = :rid', [':rid' => (int) $nas['router_id']]);
        }
        return [
            'id' => $nasId,
            'status' => $status,
            'latency_ms' => $lat,
            'detected_ros_raw' => is_array($telemetry) ? ($telemetry['version'] ?: null) : null,
            'detected_ros_key' => (is_array($telemetry) && !empty($telemetry['version'])) ? (MikroTikScriptService::detectFromVersionString((string) $telemetry['version']) ?: null) : null,
            'telemetry' => $telemetry,
            'message' => "NAS {$nas['shortname']} ({$ip}): " . ($ok ? "Online — {$note}" : "Offline — {$note}"),
        ];
    }

    public function syncAll(?int $popScope = null): array
    {
        $routers = $this->db->query(
            'SELECT * FROM routers' . ($popScope ? ' WHERE pop_id = :pid' : ''),
            $popScope ? [':pid' => $popScope] : []
        );
        $nasCnt = 0;
        foreach ($routers as $r) {
            $this->syncNasFromRouter($r);
            $nasCnt++;
        }

        // Sync active packages -> radgroupreply & radgroupcheck via ProfileSyncService
        $profSync = new ProfileSyncService($this->db);
        $pkgs = $this->db->query('SELECT * FROM packages WHERE is_active = 1');
        $grpCnt = 0;
        foreach ($pkgs as $p) {
            $profSync->syncPackageToRadius($p);
            $grpCnt++;
        }

        // Sync PPPoE / Hotspot customers -> radcheck & radusergroup
        $custs = $this->db->query(
            "SELECT c.*, p.mikrotik_profile, p.code AS pkg_code
             FROM customers c LEFT JOIN packages p ON p.id = c.package_id
             WHERE c.status != 'terminated'" . ($popScope ? ' AND c.pop_id = :pid' : ''),
            $popScope ? [':pid' => $popScope] : []
        );
        $custCnt = 0;
        foreach ($custs as $c) {
            $u = trim((string) ($c['pppoe_username'] ?? ''));
            $pw = (string) ($c['pppoe_password'] ?? '');
            if ($u === '') continue;
            $grp = ($c['status'] === 'isolated') ? 'ISOLIR-EXPIRED' : (string) ($c['mikrotik_profile'] ?: $c['pkg_code'] ?: 'DEFAULT');
            $this->upsertRadCheck($u, 'Cleartext-Password', ':=', $pw);
            $this->upsertRadUserGroup($u, $grp);
            if (!empty($c['static_ip'])) {
                $this->upsertRadReply($u, 'Framed-IP-Address', ':=', (string) $c['static_ip']);
            }
            $custCnt++;
        }

        // Sync valid vouchers -> radcheck & radusergroup
        $vouchers = $this->db->query(
            "SELECT v.code, v.password, v.status, v.profile_name, p.mikrotik_profile, p.code AS pkg_code
             FROM vouchers v LEFT JOIN packages p ON p.id = v.package_id
             WHERE v.status IN ('unused', 'active')"
        );
        $vCnt = 0;
        foreach ($vouchers as $v) {
            $code = trim((string) ($v['code'] ?? ''));
            if ($code === '') continue;
            $pw = trim((string) ($v['password'] ?? ''));
            if ($pw === '') $pw = $code;
            $grp = trim((string) ($v['profile_name'] ?? '')) ?: (string) ($v['mikrotik_profile'] ?: $v['pkg_code'] ?: 'PROF-VOUCHER');
            $this->upsertRadCheck($code, 'Cleartext-Password', ':=', $pw);
            $this->upsertRadUserGroup($code, $grp);
            $vCnt++;
        }

        $this->markPendingReload(false);
        $this->setSetting('exradius_last_applied_at', date('Y-m-d H:i:s'), 'radius');
        return [
            'nas_synced' => $nasCnt,
            'groups_synced' => $grpCnt,
            'users_synced' => $custCnt,
            'vouchers_synced' => $vCnt,
        ];
    }

    private function upsertRadCheck(string $u, string $attr, string $op, string $val): void
    {
        $row = $this->db->queryOne('SELECT id FROM radcheck WHERE username = :u AND attribute = :a LIMIT 1', [':u' => $u, ':a' => $attr]);
        if ($row) {
            $this->db->update('radcheck', ['op' => $op, 'value' => $val], 'id = :id', [':id' => (int) $row['id']]);
        } else {
            $this->db->insert('radcheck', ['username' => $u, 'attribute' => $attr, 'op' => $op, 'value' => $val]);
        }
    }

    private function upsertRadReply(string $u, string $attr, string $op, string $val): void
    {
        $row = $this->db->queryOne('SELECT id FROM radreply WHERE username = :u AND attribute = :a LIMIT 1', [':u' => $u, ':a' => $attr]);
        if ($row) {
            $this->db->update('radreply', ['op' => $op, 'value' => $val], 'id = :id', [':id' => (int) $row['id']]);
        } else {
            $this->db->insert('radreply', ['username' => $u, 'attribute' => $attr, 'op' => $op, 'value' => $val]);
        }
    }

    private function upsertRadUserGroup(string $u, string $group): void
    {
        $this->db->execute('DELETE FROM radusergroup WHERE username = :u', [':u' => $u]);
        $this->db->insert('radusergroup', ['username' => $u, 'groupname' => $group, 'priority' => 1]);
    }

    /**
     * Live Online Users from radacct (acctstoptime IS NULL) enriched with Customer/Voucher/Router metadata.
     */
    public function getOnlineUsers(?int $popScope = null, array $filters = []): array
    {
        $q = strtolower(trim((string) ($filters['q'] ?? '')));
        $routerFilter = trim((string) ($filters['router_id'] ?? ''));
        $svcFilter = trim((string) ($filters['service_type'] ?? 'all'));

        $openSessions = $this->db->query(
            "SELECT * FROM radacct WHERE acctstoptime IS NULL ORDER BY radacctid DESC"
        );

        // Build lookup dictionaries once for O(1) enrichment
        $custByUser = [];
        foreach ($this->db->query(
            "SELECT c.id, c.customer_code, c.full_name, c.pppoe_username, c.bonus_hotspot_username, c.service_type,
                    c.area, c.pop_id, c.router_id, p.name AS pkg_name, p.speed_down_mbps, p.speed_up_mbps
             FROM customers c LEFT JOIN packages p ON p.id = c.package_id
             WHERE c.status != 'terminated'"
        ) as $c) {
            if (!empty($c['pppoe_username'])) $custByUser[strtolower((string) $c['pppoe_username'])] = $c;
            if (!empty($c['bonus_hotspot_username'])) $custByUser[strtolower((string) $c['bonus_hotspot_username'])] = $c + ['is_bonus' => true];
        }

        $voucherByCode = [];
        foreach ($this->db->query(
            "SELECT v.id, v.code, v.buyer_name, v.reseller_name, COALESCE(r.pop_id, 1) AS pop_id, v.router_id,
                    p.name AS pkg_name, p.speed_down_mbps, p.speed_up_mbps
             FROM vouchers v
             LEFT JOIN packages p ON p.id = v.package_id
             LEFT JOIN routers r ON r.id = v.router_id"
        ) as $v) {
            if (!empty($v['code'])) $voucherByCode[strtolower((string) $v['code'])] = $v;
        }

        $routerByIp = [];
        $routerById = [];
        $routersList = $this->db->query(
            'SELECT r.id, r.name, r.host, r.vpn_ip, r.pop_id FROM routers r' . ($popScope ? ' WHERE r.pop_id = :pid' : '') . ' ORDER BY r.name ASC',
            $popScope ? [':pid' => $popScope] : []
        );
        foreach ($this->db->query('SELECT r.id, r.name, r.host, r.vpn_ip, r.pop_id FROM routers r') as $r) {
            $routerById[(int) $r['id']] = $r;
            if (!empty($r['host'])) $routerByIp[(string) $r['host']] = $r;
            if (!empty($r['vpn_ip'])) $routerByIp[(string) $r['vpn_ip']] = $r;
        }
        foreach ($this->db->query('SELECT id, nasname, shortname, router_id, pop_id FROM nas') as $n) {
            if (!empty($n['nasname']) && !isset($routerByIp[(string) $n['nasname']])) {
                $routerByIp[(string) $n['nasname']] = [
                    'id' => (int) ($n['router_id'] ?: 0),
                    'name' => (string) ($n['shortname'] ?: $n['nasname']),
                    'host' => (string) $n['nasname'],
                    'pop_id' => (int) ($n['pop_id'] ?: 1),
                ];
            }
        }

        $nowTs = time();
        $items = [];
        $totalDl = 0;
        $totalUl = 0;
        $servingRouters = [];

        foreach ($openSessions as $s) {
            $uname = (string) ($s['username'] ?? '');
            $uLow = strtolower($uname);
            $nasIp = (string) ($s['nasipaddress'] ?? '');
            $cust = $custByUser[$uLow] ?? null;
            $vcr = $voucherByCode[$uLow] ?? null;
            $rtr = $routerByIp[$nasIp] ?? ($cust && !empty($cust['router_id']) ? ($routerById[(int) $cust['router_id']] ?? null) : null);

            $rowPopId = $cust ? (int) ($cust['pop_id'] ?? 1) : ($vcr ? (int) ($vcr['pop_id'] ?? 1) : ($rtr ? (int) ($rtr['pop_id'] ?? 1) : 1));
            if ($popScope && $rowPopId !== $popScope) {
                continue;
            }
            $rowRtrId = $rtr ? (int) ($rtr['id'] ?? 0) : 0;
            $isHs = ($vcr !== null)
                || ($cust && (!empty($cust['is_bonus']) || ($cust['service_type'] ?? '') === 'hotspot'))
                || stripos((string) ($s['framedprotocol'] ?? ''), 'PPP') === false && stripos((string) ($s['nasporttype'] ?? ''), 'Wireless') !== false;
            $svcType = $isHs ? 'hotspot' : 'pppoe';

            $startTs = !empty($s['acctstarttime']) ? (int) strtotime((string) $s['acctstarttime']) : $nowTs;
            $uptimeSec = max((int) ($s['acctsessiontime'] ?? 0), max(0, $nowTs - $startTs));
            $dlBytes = (int) ($s['acctoutputoctets'] ?? 0);
            $ulBytes = (int) ($s['acctinputoctets'] ?? 0);

            $fullName = $cust
                ? (string) $cust['full_name']
                : ($vcr ? (string) ($vcr['buyer_name'] ?: ($vcr['reseller_name'] ?: 'User Voucher Hotspot')) : $uname);
            $pkgLabel = $cust
                ? (string) ($cust['pkg_name'] ?: 'Internet Paket')
                : ($vcr ? (string) ($vcr['pkg_name'] ?: 'Hotspot Voucher') : 'RADIUS Session');
            $areaLabel = $cust ? (string) ($cust['area'] ?? '-') : '-';
            $rtrName = $rtr ? (string) $rtr['name'] : ($nasIp ?: 'NAS');

            if ($routerFilter !== '' && $routerFilter !== 'all' && (string) $rowRtrId !== $routerFilter) {
                continue;
            }
            if ($svcFilter !== '' && $svcFilter !== 'all' && $svcType !== $svcFilter) {
                continue;
            }
            if ($q !== '') {
                $hay = strtolower("{$uname} {$fullName} {$s['framedipaddress']} {$s['callingstationid']} {$rtrName} {$nasIp} {$pkgLabel}");
                if (!str_contains($hay, $q)) {
                    continue;
                }
            }

            $totalDl += $dlBytes;
            $totalUl += $ulBytes;
            $servingRouters[$nasIp ?: $rtrName] = true;

            $items[] = [
                'radacctid' => (int) $s['radacctid'],
                'username' => $uname,
                'full_name' => $fullName,
                'customer_id' => $cust ? (int) $cust['id'] : null,
                'service_type' => $svcType,
                'package_label' => $pkgLabel,
                'area' => $areaLabel,
                'framed_ip' => (string) ($s['framedipaddress'] ?: '-'),
                'nas_ip' => $nasIp,
                'router_id' => $rowRtrId,
                'router_name' => $rtrName,
                'mac_address' => (string) ($s['callingstationid'] ?: '-'),
                'uptime_seconds' => $uptimeSec,
                'uptime_formatted' => $this->formatDurationShort($uptimeSec),
                'started_at' => (string) ($s['acctstarttime'] ?? ''),
                'dl_bytes' => $dlBytes,
                'ul_bytes' => $ulBytes,
                'total_bytes' => $dlBytes + $ulBytes,
            ];
        }

        return [
            'summary' => [
                'total_online' => count($items),
                'total_dl_bytes' => $totalDl,
                'total_ul_bytes' => $totalUl,
                'serving_routers' => count($servingRouters),
                'total_routers' => count($routersList),
            ],
            'routers' => $routersList,
            'items' => $items,
        ];
    }

    public function disconnectSession(int $radacctId, string $username, array $actor): array
    {
        $now = date('Y-m-d H:i:s');
        $row = $radacctId > 0
            ? $this->db->queryOne('SELECT * FROM radacct WHERE radacctid = :id', [':id' => $radacctId])
            : $this->db->queryOne('SELECT * FROM radacct WHERE LOWER(username) = LOWER(:u) AND acctstoptime IS NULL ORDER BY radacctid DESC LIMIT 1', [':u' => $username]);

        $targetUser = $row ? (string) $row['username'] : trim($username);
        if ($targetUser === '') {
            throw new \InvalidArgumentException('Session / username tidak ditemukan.');
        }

        // Send authentic RFC 5176 UDP CoA/PoD packet + RouterOS API active session kick
        $coaNotes = [];
        $nas = null;
        if ($row && !empty($row['nasipaddress'])) {
            $nas = $this->db->queryOne(
                'SELECT n.nasname, n.secret, n.coa_port, r.host AS router_host, r.api_port, r.username AS api_username, r.password AS api_password
                 FROM nas n LEFT JOIN routers r ON r.id = n.router_id
                 WHERE n.nasname = :ip LIMIT 1',
                [':ip' => $row['nasipaddress']]
            );
        }
        if (!$nas) {
            $nas = $this->db->queryOne(
                "SELECT n.nasname, n.secret, n.coa_port, r.host AS router_host, r.api_port, r.username AS api_username, r.password AS api_password
                 FROM customers c
                 LEFT JOIN routers r ON r.id = c.router_id
                 LEFT JOIN nas n ON n.router_id = r.id
                 WHERE LOWER(c.pppoe_username) = LOWER(:u) OR LOWER(c.bonus_hotspot_username) = LOWER(:u2)
                 LIMIT 1",
                [':u' => $targetUser, ':u2' => $targetUser]
            );
        }

        if ($nas && !empty($nas['nasname']) && filter_var((string) $nas['nasname'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $coaPort = (int) ($nas['coa_port'] ?: 3799);
            $sent = $this->dispatchCoaPodPacket((string) $nas['nasname'], $coaPort, (string) ($nas['secret'] ?? ''), $targetUser, (string) ($row['acctsessionid'] ?? ''));
            $coaNotes[] = $sent ? "CoA Disconnect-ACK UDP {$coaPort} diterima" : "CoA UDP {$coaPort} dikirim (menunggu ACK router)";
        }

        $apiHost = (string) ($nas['router_host'] ?? ($nas['nasname'] ?? ''));
        if ($apiHost !== '' && !empty($nas['api_username']) && !empty($nas['api_password'])) {
            $api = new RouterOsApiClient();
            if ($api->connect($apiHost, (int) ($nas['api_port'] ?: 8728), (string) $nas['api_username'], (string) $nas['api_password'], 2.2)) {
                $kRes = $api->removeActiveSession($targetUser);
                $api->disconnect();
                if ($kRes['removed'] > 0) {
                    $coaNotes[] = "RouterOS API memutus {$kRes['removed']} sesi (" . implode('+', $kRes['channels']) . ')';
                }
            }
        }
        $coaNote = !empty($coaNotes) ? implode(' • ', $coaNotes) : 'Sesi radacct ditutup (NAS belum terjangkau / offline)';

        $openRows = $this->db->query('SELECT radacctid, acctstarttime FROM radacct WHERE LOWER(username) = LOWER(:u) AND acctstoptime IS NULL', [':u' => $targetUser]);
        foreach ($openRows as $or) {
            $stTs = !empty($or['acctstarttime']) ? strtotime((string) $or['acctstarttime']) : time();
            $this->db->update('radacct', [
                'acctstoptime' => $now,
                'acctsessiontime' => max(1, time() - (int) $stTs),
                'acctterminatecause' => 'Admin-Reset',
            ], 'radacctid = :id', [':id' => (int) $or['radacctid']]);
        }

        // Sync customer/voucher online state
        $this->db->execute("UPDATE customers SET is_online = 0, current_rx_mbps = 0, current_tx_mbps = 0 WHERE LOWER(pppoe_username) = LOWER(:u)", [':u' => $targetUser]);
        return [
            'username' => $targetUser,
            'closed_sessions' => count($openRows),
            'note' => $coaNote,
            'message' => "Sesi '{$targetUser}' diputus ({$coaNote}).",
        ];
    }

    private function dispatchCoaPodPacket(string $ip, int $port, string $secret, string $username, string $sessionId): bool
    {
        if ($secret === '' || $port < 1 || $port > 65535) {
            return false;
        }
        if (!function_exists('socket_create')) {
            return false;
        }
        $attrs = '';
        $attrs .= chr(1) . chr(2 + strlen($username)) . $username; // User-Name
        $nasLong = ip2long($ip);
        if ($nasLong !== false) {
            $attrs .= chr(4) . chr(6) . pack('N', $nasLong); // NAS-IP-Address
        }
        if ($sessionId !== '') {
            $attrs .= chr(44) . chr(2 + strlen($sessionId)) . $sessionId; // Acct-Session-Id
        }
        $attrs .= chr(55) . chr(6) . pack('N', time()); // Event-Timestamp
        $idByte = random_int(1, 254);
        $len = 20 + strlen($attrs);
        $zeroAuth = str_repeat("\x00", 16);
        $rawPkt = chr(40) . chr($idByte) . pack('n', $len) . $zeroAuth . $attrs;
        $reqAuth = md5($rawPkt . $secret, true);
        $pkt = chr(40) . chr($idByte) . pack('n', $len) . $reqAuth . $attrs;

        $sock = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if (!$sock) return false;
        @socket_set_option($sock, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 1, 'usec' => 0]);
        @socket_sendto($sock, $pkt, strlen($pkt), 0, $ip, $port);
        $buf = '';
        $from = '';
        $fromPort = 0;
        $rx = @socket_recvfrom($sock, $buf, 1024, 0, $from, $fromPort);
        @socket_close($sock);
        return is_int($rx) && $rx >= 20 && ord($buf[0]) === 41;
    }

    /**
     * Auth Logs from radpostauth with KPI summary, filters & pagination.
     */
    public function getAuthLogs(?int $popScope = null, array $filters = []): array
    {
        $q = strtolower(trim((string) ($filters['q'] ?? '')));
        $statusFilter = trim((string) ($filters['status'] ?? 'all'));
        $timeFilter = trim((string) ($filters['time_range'] ?? 'all'));
        $typeFilter = trim((string) ($filters['account_type'] ?? 'all'));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(10, min(100, (int) ($filters['per_page'] ?? 15)));

        $custMap = [];
        foreach ($this->db->query(
            "SELECT c.id, c.full_name, c.pppoe_username, c.bonus_hotspot_username, c.service_type, c.pop_id, p.name AS pkg_name
             FROM customers c LEFT JOIN packages p ON p.id = c.package_id"
        ) as $c) {
            if (!empty($c['pppoe_username'])) $custMap[strtolower((string) $c['pppoe_username'])] = $c;
            if (!empty($c['bonus_hotspot_username'])) $custMap[strtolower((string) $c['bonus_hotspot_username'])] = $c + ['is_hs' => true];
        }
        $vcrMap = [];
        foreach ($this->db->query(
            "SELECT v.code, COALESCE(r.pop_id, 1) AS pop_id, p.name AS pkg_name
             FROM vouchers v
             LEFT JOIN packages p ON p.id = v.package_id
             LEFT JOIN routers r ON r.id = v.router_id"
        ) as $v) {
            if (!empty($v['code'])) $vcrMap[strtolower((string) $v['code'])] = $v;
        }
        $nasPopMap = [];
        foreach ($this->db->query('SELECT nasname, pop_id FROM nas') as $n) {
            if (!empty($n['nasname'])) $nasPopMap[(string) $n['nasname']] = (int) ($n['pop_id'] ?: 1);
        }

        $allRows = $this->db->query('SELECT * FROM radpostauth ORDER BY id DESC LIMIT 2000');
        $todayCutoff = date('Y-m-d 00:00:00');
        $cutoff24h = date('Y-m-d H:i:s', time() - 86400);
        $cutoff7d = date('Y-m-d H:i:s', time() - (7 * 86400));

        $totalAll = 0;
        $okAll = 0;
        $failAll = 0;
        $day24Cnt = 0;
        $matched = [];

        foreach ($allRows as $r) {
            $uname = (string) ($r['username'] ?? '');
            $uLow = strtolower($uname);
            $cust = $custMap[$uLow] ?? null;
            $vcr = $vcrMap[$uLow] ?? null;
            $rowPop = $cust ? (int) ($cust['pop_id'] ?? 1) : ($vcr ? (int) ($vcr['pop_id'] ?? 1) : ($nasPopMap[(string) ($r['nasipaddress'] ?? '')] ?? 1));
            if ($popScope && $rowPop !== $popScope) {
                continue;
            }

            $totalAll++;
            $isAccept = strcasecmp((string) ($r['reply'] ?? ''), 'Access-Accept') === 0;
            if ($isAccept) $okAll++;
            else $failAll++;
            $authDate = (string) ($r['authdate'] ?? '');
            if ($authDate >= $cutoff24h) $day24Cnt++;

            $acctType = $vcr ? 'Hotspot' : ($cust ? (!empty($cust['is_hs']) || ($cust['service_type'] ?? '') === 'hotspot' ? 'Hotspot' : 'PPPoE') : 'Non-Terdaftar');
            if ($statusFilter === 'accept' && !$isAccept) continue;
            if ($statusFilter === 'reject' && $isAccept) continue;
            if ($timeFilter === 'today' && $authDate < $todayCutoff) continue;
            if ($timeFilter === '7d' && $authDate < $cutoff7d) continue;
            if ($typeFilter === 'pppoe' && $acctType !== 'PPPoE') continue;
            if ($typeFilter === 'hotspot' && $acctType !== 'Hotspot') continue;

            $custName = $cust ? (string) $cust['full_name'] : ($vcr ? 'Voucher Hotspot' : '');
            $pkgName = $cust ? (string) ($cust['pkg_name'] ?? '') : ($vcr ? (string) ($vcr['pkg_name'] ?? '') : '');
            $reason = trim((string) ($r['reject_reason'] ?? '')) ?: ($isAccept ? 'Autentikasi Berhasil (Login Sukses)' : 'Password Salah / Akun Ditolak');

            if ($q !== '') {
                $hay = strtolower("{$uname} {$custName} {$pkgName} {$r['reply']} {$reason} {$r['nasipaddress']}");
                if (!str_contains($hay, $q)) continue;
            }

            $matched[] = [
                'id' => (int) $r['id'],
                'username' => $uname,
                'account_type' => $acctType,
                'customer_id' => $cust ? (int) $cust['id'] : null,
                'customer_name' => $custName,
                'package_name' => $pkgName,
                'pass' => (string) ($r['pass'] ?? ''),
                'reply' => (string) ($r['reply'] ?? 'Access-Reject'),
                'is_accept' => $isAccept,
                'reason' => $reason,
                'nas_ip' => (string) ($r['nasipaddress'] ?? ''),
                'authdate' => $authDate,
            ];
        }

        $totalFiltered = count($matched);
        $totalPages = max(1, (int) ceil($totalFiltered / $perPage));
        $page = min($page, $totalPages);
        $slice = array_slice($matched, ($page - 1) * $perPage, $perPage);

        return [
            'summary' => [
                'total_logs' => $totalAll,
                'accept_count' => $okAll,
                'reject_count' => $failAll,
                'accept_pct' => $totalAll > 0 ? round(($okAll / $totalAll) * 100, 1) : 0.0,
                'reject_pct' => $totalAll > 0 ? round(($failAll / $totalAll) * 100, 1) : 0.0,
                'today_count' => $day24Cnt,
            ],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $totalFiltered,
                'total_pages' => $totalPages,
            ],
            'items' => $slice,
        ];
    }

    public function deleteAuthLogs(array $ids, string $mode = 'selected'): int
    {
        if ($mode === 'all') {
            $cnt = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM radpostauth')['c'] ?? 0);
            $this->db->execute('DELETE FROM radpostauth');
            return $cnt;
        }
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $x): bool => $x > 0)));
        if (empty($cleanIds)) {
            return 0;
        }
        $ph = implode(',', $cleanIds);
        $this->db->execute("DELETE FROM radpostauth WHERE id IN ({$ph})");
        return count($cleanIds);
    }

    private function formatDurationShort(int $sec): string
    {
        if ($sec < 60) return $sec . 'd';
        $d = intdiv($sec, 86400);
        $h = intdiv($sec % 86400, 3600);
        $m = intdiv($sec % 3600, 60);
        if ($d > 0) return $h > 0 ? "{$d}h {$h}j" : "{$d}h";
        if ($h > 0) return "{$h}j {$m}m";
        return "{$m}m";
    }
}
