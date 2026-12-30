<?php
namespace App\Services;

use App\Core\Database;

/**
 * NexaBill Full FreeRADIUS 3.x SQL & RFC 5176 CoA/PoD Engine
 * - Manages standard FreeRADIUS tables: nas, radcheck, radreply, radgroupcheck, radgroupreply, radusergroup, radacct, radpostauth
 * - Builds & dispatches authentic RFC 5176 UDP Disconnect-Request (Code 40) & CoA-Request (Code 43) with MikroTik VSA (Vendor 14988)
 */
class RadiusService
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function syncNasFromRouter(array $router, ?string $secret = null, int $coaPort = 3799): int
    {
        $connType = in_array((string) ($router['connection_type'] ?? 'public_ip'), ['public_ip', 'vpn'], true)
            ? (string) $router['connection_type']
            : 'public_ip';
        $vpnType = trim((string) ($router['vpn_type'] ?? ''));
        $vpnIp = trim((string) ($router['vpn_ip'] ?? ''));
        $publicIp = trim((string) ($router['public_ip'] ?? ''));
        $rawHost = trim((string) ($router['host'] ?? ''));
        if ($connType === 'vpn' && $vpnIp === '' && $rawHost !== '') {
            $vpnIp = $rawHost;
        }
        if ($connType === 'public_ip' && $publicIp === '' && $rawHost !== '') {
            $publicIp = $rawHost;
        }
        $effectiveNasIp = ($connType === 'vpn' && $vpnIp !== '')
            ? $vpnIp
            : (($publicIp !== '') ? $publicIp : $rawHost);

        $existing = !empty($router['id'])
            ? $this->db->queryOne('SELECT id FROM nas WHERE router_id = :rid OR nasname = :host LIMIT 1', [':rid' => $router['id'], ':host' => $effectiveNasIp])
            : $this->db->queryOne('SELECT id FROM nas WHERE nasname = :host LIMIT 1', [':host' => $effectiveNasIp]);

        $defaultSecret = $this->getSetting('radius_default_secret', 'NexaRadiusSecret2026!');
        $data = [
            'nasname' => $effectiveNasIp,
            'shortname' => $router['name'],
            'type' => 'mikrotik',
            'ports' => (int) $this->getSetting('radius_auth_port', '1812'),
            'secret' => $secret ?: $defaultSecret,
            'server' => 'default',
            'description' => $router['location'] ?? 'MikroTik RADIUS NAS',
            'coa_port' => $coaPort > 0 ? $coaPort : (int) $this->getSetting('radius_coa_port', '3799'),
            'router_id' => $router['id'] ?? null,
            'pop_id' => !empty($router['pop_id']) ? (int) $router['pop_id'] : null,
            'connection_type' => $connType,
            'vpn_type' => $vpnType,
            'vpn_ip' => $vpnIp !== '' ? $vpnIp : null,
            'public_ip' => $publicIp !== '' ? $publicIp : null,
            'ros_version' => MikroTikScriptService::normalizeVersionKey($router['ros_version'] ?? 'auto', 'auto'),
            'mode' => $router['mode'] ?? 'simulator',
            'status' => $router['status'] ?? 'online',
        ];

        if ($existing) {
            unset($data['secret']); // Preserve custom NAS secret unless explicitly edited
            if ($secret !== null && $secret !== '') {
                $data['secret'] = $secret;
            }
            $this->db->update('nas', $data, 'id = :id', [':id' => $existing['id']]);
            return (int) $existing['id'];
        }

        $data['created_at'] = date('Y-m-d H:i:s');
        return $this->db->insert('nas', $data);
    }

    private static function parseRateToKbps(string $token): int
    {
        if (!preg_match('/^(\d+(?:\.\d+)?)\s*([kKmMgG]?)$/', trim($token), $m)) {
            return 0;
        }
        $n = (float) $m[1];
        return match (strtoupper($m[2])) {
            'G' => (int) round($n * 1000000),
            'M' => (int) round($n * 1000),
            'K' => (int) round($n),
            default => (int) round($n * 1000),
        };
    }

    public static function parseMikrotikDurationToSeconds(string $dur): ?int
    {
        $raw = strtolower(trim($dur));
        if ($raw === '' || $raw === 'unlimited' || $raw === 'forever' || $raw === '0') {
            return 0;
        }
        if (preg_match('/^(\d+):([0-5]?\d):([0-5]?\d)$/', $raw, $hm)) {
            return ((int) $hm[1] * 3600) + ((int) $hm[2] * 60) + (int) $hm[3];
        }
        if (!preg_match_all('/(\d+)\s*(w|d|h|m|s)/', $raw, $matches, PREG_SET_ORDER)) {
            if (ctype_digit($raw)) {
                return (int) $raw;
            }
            return null;
        }
        $consumed = '';
        $total = 0;
        foreach ($matches as $m) {
            $consumed .= $m[0];
            $val = (int) $m[1];
            $total += match ($m[2]) {
                'w' => $val * 604800,
                'd' => $val * 86400,
                'h' => $val * 3600,
                'm' => $val * 60,
                's' => $val,
                default => 0,
            };
        }
        if (preg_replace('/\s+/', '', $consumed) !== preg_replace('/\s+/', '', $raw)) {
            return null;
        }
        return $total > 0 ? $total : null;
    }

    public static function parseRateLimitPair(string $rateStr): ?array
    {
        $raw = preg_replace('/\s+/', ' ', trim($rateStr));
        if ($raw === '') {
            return null;
        }
        $tokens = explode(' ', $raw);
        $basePair = $tokens[0] ?? '';
        if (!preg_match('/^(\d+(?:\.\d+)?)\s*([kKmMgG]?)\s*\/\s*(\d+(?:\.\d+)?)\s*([kKmMgG]?)$/', $basePair, $m)) {
            return null;
        }
        $uUnit = $m[2] !== '' ? (strtolower($m[2]) === 'k' ? 'k' : strtoupper($m[2])) : 'M';
        $dUnit = $m[4] !== '' ? (strtolower($m[4]) === 'k' ? 'k' : strtoupper($m[4])) : 'M';
        $upTok = $m[1] . $uUnit;
        $downTok = $m[3] . $dUnit;
        $upK = self::parseRateToKbps($upTok);
        $downK = self::parseRateToKbps($downTok);
        if ($upK <= 0 || $downK <= 0) {
            return null;
        }

        // Validate optional RouterOS extra tokens: [burst] [threshold] [burst-time] [priority] [min-limit]
        if (count($tokens) > 6) {
            return null;
        }
        $pairRe = '/^\d+(?:\.\d+)?[kKmMgG]?\/\d+(?:\.\d+)?[kKmMgG]?$/';
        for ($i = 1; $i < count($tokens); $i++) {
            $t = $tokens[$i];
            if ($i === 4) {
                if (!ctype_digit($t) || (int) $t < 1 || (int) $t > 8) {
                    return null;
                }
            } elseif ($i === 3) {
                if (!preg_match('/^\d+\/\d+$/', $t)) {
                    return null;
                }
            } else {
                if (!preg_match($pairRe, $t)) {
                    return null;
                }
            }
        }

        $normalized = count($tokens) > 1
            ? ($upTok . '/' . $downTok . ' ' . implode(' ', array_slice($tokens, 1)))
            : "{$upTok}/{$downTok}";

        return [
            'normalized' => $normalized,
            'is_full' => count($tokens) > 1,
            'up_mbps' => max(1, (int) ceil($upK / 1000)),
            'down_mbps' => max(1, (int) ceil($downK / 1000)),
        ];
    }

    public static function buildRateLimitString(array $pkg): string
    {
        $explicitRate = trim((string) ($pkg['rate_limit_str'] ?? ''));
        if ($explicitRate !== '' && str_contains($explicitRate, ' ')) {
            return $explicitRate;
        }
        $burstRaw = trim((string) ($pkg['burst_limit'] ?? ''));
        if ($explicitRate !== '' && ($burstRaw === '' || $burstRaw === '-')) {
            return $explicitRate;
        }
        $down = max(1, (int) ($pkg['speed_down_mbps'] ?? 30));
        $up = max(1, (int) ($pkg['speed_up_mbps'] ?? 15));
        $base = $explicitRate !== '' ? $explicitRate : "{$up}M/{$down}M";

        if ($burstRaw === '' || $burstRaw === '-') {
            return $base;
        }

        // Normalize burst pair to RouterOS rx/tx (Upload/Download) & enforce burst >= max-limit
        $burstUp = (int) round($up * 1.5);
        $burstDown = (int) round($down * 1.5);
        $burstNorm = "{$burstUp}M/{$burstDown}M";
        if (preg_match('/^(\d+)\s*([kKmMgG]?)\s*\/\s*(\d+)\s*([kKmMgG]?)$/', $burstRaw, $m)) {
            $t1 = $m[1] . strtoupper($m[2] ?: 'M');
            $t2 = $m[3] . strtoupper($m[4] ?: 'M');
            $k1 = self::parseRateToKbps($t1);
            $k2 = self::parseRateToKbps($t2);
            if ($k1 > $k2 && $down > $up) {
                [$t1, $t2] = [$t2, $t1];
                [$k1, $k2] = [$k2, $k1];
            }
            $bUpM = max($up, (int) ceil($k1 / 1000));
            $bDownM = max($down, (int) ceil($k2 / 1000));
            $burstNorm = "{$bUpM}M/{$bDownM}M";
        }

        // Enforce RouterOS rule: burst-threshold MUST be <= max-limit
        $threshRaw = trim((string) ($pkg['burst_threshold'] ?? ''));
        if (preg_match('/^(\d+)\s*([kKmMgG]?)\s*\/\s*(\d+)\s*([kKmMgG]?)$/', $threshRaw, $tm)) {
            $tk1 = self::parseRateToKbps($tm[1] . strtoupper($tm[2] ?: 'M'));
            $tk2 = self::parseRateToKbps($tm[3] . strtoupper($tm[4] ?: 'M'));
            if ($tk1 > $tk2 && $down > $up) {
                [$tk1, $tk2] = [$tk2, $tk1];
            }
            $tUpM = max(1, min($up, (int) floor($tk1 / 1000)));
            $tDownM = max(1, min($down, (int) floor($tk2 / 1000)));
            $threshNorm = "{$tUpM}M/{$tDownM}M";
        } else {
            $tUp = max(1, (int) round($up * 0.75));
            $tDown = max(1, (int) round($down * 0.75));
            $threshNorm = "{$tUp}M/{$tDown}M";
        }

        $bTime = trim((string) ($pkg['burst_time'] ?? '16/16'));
        if (!preg_match('/^\d+\/\d+$/', $bTime)) {
            $bTime = '16/16';
        }
        $prio = max(1, min(8, (int) ($pkg['priority'] ?? (($pkg['category'] ?? 'pppoe') === 'dedicated' ? 1 : 8))));

        return "{$base} {$burstNorm} {$threshNorm} {$bTime} {$prio}";
    }

    public function syncPackageGroup(array $pkg): void
    {
        $grp = trim((string) ($pkg['mikrotik_profile'] ?: ('PROF-' . ($pkg['code'] ?? 'PKG'))));
        if ($grp === '') {
            return;
        }

        $rate = self::buildRateLimitString($pkg);
        $defaultPool = match ($pkg['category'] ?? 'pppoe') {
            'hotspot'   => 'POOL-HOTSPOT',
            'dedicated' => 'POOL-DEDICATED',
            default     => 'POOL-PPPOE',
        };
        $pool = trim((string) ($pkg['ip_pool'] ?? '')) ?: $defaultPool;
        $shared = max(1, min(50, (int) ($pkg['shared_users'] ?? 1)));
        $interim = $this->getSetting('radius_interim_interval', '300');

        $this->db->execute('DELETE FROM radgroupcheck WHERE groupname = :g', [':g' => $grp]);
        $this->db->execute('DELETE FROM radgroupreply WHERE groupname = :g', [':g' => $grp]);

        $this->db->insert('radgroupcheck', ['groupname' => $grp, 'attribute' => 'Simultaneous-Use', 'op' => ':=', 'value' => (string) $shared]);
        $this->db->insert('radgroupreply', ['groupname' => $grp, 'attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => $rate]);
        $this->db->insert('radgroupreply', ['groupname' => $grp, 'attribute' => 'Framed-Pool', 'op' => ':=', 'value' => $pool]);
        $this->db->insert('radgroupreply', ['groupname' => $grp, 'attribute' => 'Acct-Interim-Interval', 'op' => ':=', 'value' => $interim]);

        if (($pkg['category'] ?? 'pppoe') === 'hotspot' && empty($pkg['is_unlimited_free'])) {
            $durSec = !empty($pkg['session_duration'])
                ? self::parseMikrotikDurationToSeconds((string) $pkg['session_duration'])
                : null;
            if ($durSec === null) {
                $unit = strtolower((string) ($pkg['validity_unit'] ?? 'days'));
                $valNum = $unit === 'hours'
                    ? max(1, (int) ($pkg['validity_value'] ?? ($pkg['validity_days'] ?? 1)))
                    : max(1, (int) ($pkg['validity_days'] ?? 1));
                $durSec = $unit === 'hours' ? ($valNum * 3600) : ($valNum * 86400);
            }
            if ($durSec > 0) {
                $this->db->insert('radgroupreply', ['groupname' => $grp, 'attribute' => 'Session-Timeout', 'op' => ':=', 'value' => (string) $durSec]);
            }
        }

        $fupGb = max(0, (int) ($pkg['fup_quota_gb'] ?? 0));
        if ($fupGb > 0) {
            $bytes = (string) ($fupGb * 1073741824);
            $this->db->insert('radgroupreply', ['groupname' => $grp, 'attribute' => 'Mikrotik-Total-Limit', 'op' => ':=', 'value' => $bytes]);
        }

        $addrList = trim((string) ($pkg['address_list'] ?? ''));
        $useAddrList = !array_key_exists('use_address_list', $pkg) || !empty($pkg['use_address_list']);
        if ($addrList !== '' && $useAddrList) {
            $this->db->insert('radgroupreply', ['groupname' => $grp, 'attribute' => 'Mikrotik-Address-List', 'op' => ':=', 'value' => $addrList]);
        }
    }

    public function removePackageGroup(string $groupName): void
    {
        $grp = trim($groupName);
        if ($grp === '') {
            return;
        }
        $this->db->execute('DELETE FROM radgroupcheck WHERE groupname = :g', [':g' => $grp]);
        $this->db->execute('DELETE FROM radgroupreply WHERE groupname = :g', [':g' => $grp]);
    }

    private function ensureBonusHotspotDefaultGroup(string $groupName = 'PROF-HS-BONUS'): void
    {
        $exists = $this->db->queryOne('SELECT id FROM radgroupcheck WHERE groupname = :g LIMIT 1', [':g' => $groupName]);
        if ($exists) {
            return;
        }
        $interim = $this->getSetting('radius_interim_interval', '300');
        $this->db->insert('radgroupcheck', ['groupname' => $groupName, 'attribute' => 'Simultaneous-Use', 'op' => ':=', 'value' => '1']);
        $this->db->insert('radgroupreply', ['groupname' => $groupName, 'attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => '3M/5M 4M/8M 2M/4M 16/16 8']);
        $this->db->insert('radgroupreply', ['groupname' => $groupName, 'attribute' => 'Framed-Pool', 'op' => ':=', 'value' => 'POOL-HOTSPOT']);
        $this->db->insert('radgroupreply', ['groupname' => $groupName, 'attribute' => 'Acct-Interim-Interval', 'op' => ':=', 'value' => $interim]);
    }

    public function syncCustomer(int $customerId): array
    {
        $c = $this->db->queryOne(
            "SELECT c.*, p.mikrotik_profile, p.shared_users, r.isolir_profile,
                    COALESCE(NULLIF(n.nasname, ''), r.host) AS nas_ip,
                    bp.mikrotik_profile AS bonus_hotspot_profile
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id
             LEFT JOIN packages bp ON bp.id = c.bonus_hotspot_package_id
             LEFT JOIN routers r ON r.id = c.router_id
             LEFT JOIN nas n ON n.router_id = r.id
             WHERE c.id = :id",
            [':id' => $customerId]
        );
        if (!$c || empty($c['pppoe_username'])) {
            return ['ok' => false, 'message' => 'Username layanan kosong, tidak disinkronkan ke RADIUS.'];
        }

        $u = $c['pppoe_username'];
        $stype = $c['service_type'] ?? 'pppoe';
        $shared = max(1, min(50, (int) ($c['shared_users'] ?? 1)));
        $popLockMode = $this->getSetting('radius_pop_lock_mode', 'roaming');

        $this->db->execute('DELETE FROM radcheck WHERE username = :u', [':u' => $u]);
        $this->db->execute('DELETE FROM radreply WHERE username = :u', [':u' => $u]);
        $this->db->execute('DELETE FROM radusergroup WHERE username = :u', [':u' => $u]);

        // Companion Bonus 1 User Hotspot cleanup first
        $bonusUser = trim((string) ($c['bonus_hotspot_username'] ?? ''));
        $bonusEnabled = !empty($c['bonus_hotspot_enabled']) && $bonusUser !== '' && strcasecmp($bonusUser, $u) !== 0;
        if ($bonusUser !== '' && strcasecmp($bonusUser, $u) !== 0) {
            $this->db->execute('DELETE FROM radcheck WHERE username = :u', [':u' => $bonusUser]);
            $this->db->execute('DELETE FROM radreply WHERE username = :u', [':u' => $bonusUser]);
            $this->db->execute('DELETE FROM radusergroup WHERE username = :u', [':u' => $bonusUser]);
        }

        // Terminated (Stop Permanen) customers must remain purged from FreeRADIUS tables (both main + bonus hotspot)
        if (($c['status'] ?? '') === 'terminated') {
            return ['ok' => true, 'username' => $u, 'service_type' => $stype, 'group' => null, 'removed' => true];
        }

        $this->db->insert('radcheck', ['username' => $u, 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => $c['pppoe_password'] ?: 'VB#1234']);
        $this->db->insert('radcheck', ['username' => $u, 'attribute' => 'Simultaneous-Use', 'op' => ':=', 'value' => (string) $shared]);

        // Optional Multi-POP Lock: when enabled, binds customer auth strictly to their POP router's NAS-IP-Address
        if ($popLockMode === 'lock_pop' && !empty($c['nas_ip'])) {
            $this->db->insert('radcheck', ['username' => $u, 'attribute' => 'NAS-IP-Address', 'op' => '==', 'value' => (string) $c['nas_ip']]);
        }

        // Hotspot MAC Binding (optional: active when admin explicitly fills MAC Address for a Hotspot customer)
        if ($stype === 'hotspot' && !empty($c['mac_address'])) {
            $this->db->insert('radcheck', ['username' => $u, 'attribute' => 'Calling-Station-Id', 'op' => '==', 'value' => strtoupper((string) $c['mac_address'])]);
        }

        if (($c['status'] ?? '') === 'suspended') {
            $this->db->insert('radcheck', ['username' => $u, 'attribute' => 'Auth-Type', 'op' => ':=', 'value' => 'Reject']);
        }

        if ($stype === 'pppoe') {
            $this->db->insert('radreply', ['username' => $u, 'attribute' => 'Service-Type', 'op' => ':=', 'value' => 'Framed-User']);
            $this->db->insert('radreply', ['username' => $u, 'attribute' => 'Framed-Protocol', 'op' => ':=', 'value' => 'PPP']);
        }

        if (!empty($c['static_ip'])) {
            $this->db->insert('radreply', ['username' => $u, 'attribute' => 'Framed-IP-Address', 'op' => ':=', 'value' => $c['static_ip']]);
        }

        $group = $c['status'] === 'isolated'
            ? ($c['isolir_profile'] ?: 'ISOLIR-EXPIRED')
            : ($c['mikrotik_profile'] ?: ($stype === 'hotspot' ? 'PROF-HS-24H' : 'PROF-HOME-50M'));

        $this->db->insert('radusergroup', ['username' => $u, 'groupname' => $group, 'priority' => 1]);

        // Sync Bonus 1 User Hotspot (isolir, suspend & active mirror the customer's main package status)
        $bonusGroup = null;
        if ($bonusEnabled) {
            $this->db->insert('radcheck', [
                'username' => $bonusUser,
                'attribute' => 'Cleartext-Password',
                'op' => ':=',
                'value' => $c['bonus_hotspot_password'] ?: 'HS#1234',
            ]);
            $this->db->insert('radcheck', [
                'username' => $bonusUser,
                'attribute' => 'Simultaneous-Use',
                'op' => ':=',
                'value' => '1',
            ]);
            if ($popLockMode === 'lock_pop' && !empty($c['nas_ip'])) {
                $this->db->insert('radcheck', [
                    'username' => $bonusUser,
                    'attribute' => 'NAS-IP-Address',
                    'op' => '==',
                    'value' => (string) $c['nas_ip'],
                ]);
            }
            if (($c['status'] ?? '') === 'suspended') {
                $this->db->insert('radcheck', [
                    'username' => $bonusUser,
                    'attribute' => 'Auth-Type',
                    'op' => ':=',
                    'value' => 'Reject',
                ]);
            }

            if ($c['status'] === 'isolated') {
                $bonusGroup = $c['isolir_profile'] ?: 'ISOLIR-EXPIRED';
            } else {
                $bonusGroup = trim((string) ($c['bonus_hotspot_profile'] ?? ''));
                if ($bonusGroup === '') {
                    $freeProf = $this->db->queryOne(
                        'SELECT mikrotik_profile FROM packages WHERE is_free_customer_profile = 1 AND is_active = 1 LIMIT 1'
                    );
                    $bonusGroup = trim((string) ($freeProf['mikrotik_profile'] ?? ''));
                }
                if ($bonusGroup === '') {
                    $bonusGroup = 'PROF-HS-BONUS';
                    $this->ensureBonusHotspotDefaultGroup($bonusGroup);
                }
            }
            $this->db->insert('radusergroup', ['username' => $bonusUser, 'groupname' => $bonusGroup, 'priority' => 1]);
        }

        return [
            'ok' => true,
            'username' => $u,
            'service_type' => $stype,
            'group' => $group,
            'bonus_hotspot_user' => $bonusEnabled ? $bonusUser : null,
            'bonus_hotspot_group' => $bonusGroup,
        ];
    }

    public function deleteCustomerRadius(string $username, string $terminateCause = 'Admin-Reset'): void
    {
        if ($username === '') {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $this->db->execute(
            'UPDATE radacct SET acctstoptime = :st, acctupdatetime = :ut, acctterminatecause = :tc WHERE username = :u AND acctstoptime IS NULL',
            [':st' => $now, ':ut' => $now, ':tc' => $terminateCause, ':u' => $username]
        );
        $this->db->execute('DELETE FROM radcheck WHERE username = :u', [':u' => $username]);
        $this->db->execute('DELETE FROM radreply WHERE username = :u', [':u' => $username]);
        $this->db->execute('DELETE FROM radusergroup WHERE username = :u', [':u' => $username]);
    }

    public function syncVoucher(array $voucher): void
    {
        $code = (string) ($voucher['code'] ?? '');
        if ($code === '') {
            return;
        }
        $this->db->execute('DELETE FROM radcheck WHERE username = :u', [':u' => $code]);
        $this->db->execute('DELETE FROM radreply WHERE username = :u', [':u' => $code]);
        $this->db->execute('DELETE FROM radusergroup WHERE username = :u', [':u' => $code]);

        if (($voucher['status'] ?? '') === 'disabled') {
            $this->db->insert('radcheck', ['username' => $code, 'attribute' => 'Auth-Type', 'op' => ':=', 'value' => 'Reject']);
            $this->db->insert('radreply', ['username' => $code, 'attribute' => 'Reply-Message', 'op' => ':=', 'value' => 'Voucher diblokir oleh Admin']);
            return;
        }

        $shared = max(1, min(50, (int) ($voucher['shared_users'] ?? 1)));
        $this->db->insert('radcheck', ['username' => $code, 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => (string) ($voucher['password'] ?? $code)]);
        $this->db->insert('radcheck', ['username' => $code, 'attribute' => 'Simultaneous-Use', 'op' => ':=', 'value' => (string) $shared]);
        $isUnl = !empty($voucher['is_unlimited']) || strtolower((string) ($voucher['session_duration'] ?? '')) === 'unlimited';
        if (!$isUnl) {
            $sessSec = !empty($voucher['validity_seconds']) ? (int) $voucher['validity_seconds'] : (max(1, (int) ($voucher['validity_hours'] ?? 24)) * 3600);
            if ($sessSec > 0) {
                $this->db->insert('radreply', ['username' => $code, 'attribute' => 'Session-Timeout', 'op' => ':=', 'value' => (string) $sessSec]);
            }
        }
        if (!empty($voucher['rate_limit_str'])) {
            $this->db->insert('radreply', ['username' => $code, 'attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => (string) $voucher['rate_limit_str']]);
        }

        $quotaMb = max(0, (int) ($voucher['quota_mb'] ?? 0));
        if ($quotaMb > 0) {
            $this->db->insert('radreply', ['username' => $code, 'attribute' => 'Mikrotik-Total-Limit', 'op' => ':=', 'value' => (string) ($quotaMb * 1048576)]);
        }

        $this->db->insert('radusergroup', ['username' => $code, 'groupname' => ($voucher['profile_name'] ?? '') ?: 'PROF-HS-24H', 'priority' => 1]);
    }

    public function deleteVoucherRadius(string $code): void
    {
        $this->deleteCustomerRadius($code);
    }

    public function syncAll(?int $popId = null): array
    {
        $routers = $popId
            ? $this->db->query('SELECT * FROM routers WHERE pop_id = :pid', [':pid' => $popId])
            : $this->db->query('SELECT * FROM routers');
        foreach ($routers as $r) {
            $this->syncNasFromRouter($r);
        }

        $packages = $this->db->query('SELECT * FROM packages');
        foreach ($packages as $p) {
            $this->syncPackageGroup($p);
        }

        // Ensure ISOLIR-EXPIRED group stays synced with settings
        $isoRate = $this->getSetting('radius_isolir_rate', '128k/128k');
        $isoPool = $this->getSetting('radius_isolir_pool', 'POOL-ISOLIR');
        $this->db->execute("DELETE FROM radgroupreply WHERE groupname = 'ISOLIR-EXPIRED'");
        $this->db->insert('radgroupreply', ['groupname' => 'ISOLIR-EXPIRED', 'attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => $isoRate]);
        $this->db->insert('radgroupreply', ['groupname' => 'ISOLIR-EXPIRED', 'attribute' => 'Framed-Pool', 'op' => ':=', 'value' => $isoPool]);
        $this->db->insert('radgroupreply', ['groupname' => 'ISOLIR-EXPIRED', 'attribute' => 'Mikrotik-Address-List', 'op' => ':=', 'value' => 'ISOLIR']);

        $customers = $popId
            ? $this->db->query('SELECT id FROM customers WHERE pop_id = :pid', [':pid' => $popId])
            : $this->db->query('SELECT id FROM customers');
        $syncedCust = 0;
        foreach ($customers as $c) {
            $res = $this->syncCustomer((int) $c['id']);
            if ($res['ok']) {
                $syncedCust++;
            }
        }

        $vouchers = $popId
            ? $this->db->query("SELECT v.* FROM vouchers v LEFT JOIN routers r ON r.id = v.router_id WHERE v.status IN ('unused', 'active') AND (r.pop_id = :pid OR v.router_id IS NULL)", [':pid' => $popId])
            : $this->db->query("SELECT * FROM vouchers WHERE status IN ('unused', 'active')");
        foreach ($vouchers as $v) {
            $this->syncVoucher($v);
        }

        return [
            'pop_id' => $popId,
            'nas_synced' => count($routers),
            'groups_synced' => count($packages) + 1,
            'users_synced' => $syncedCust,
            'vouchers_synced' => count($vouchers),
        ];
    }

    public function setPopLockMode(string $mode): array
    {
        $clean = in_array($mode, ['roaming', 'lock_pop'], true) ? $mode : 'roaming';
        $exists = $this->db->queryOne("SELECT setting_key FROM settings WHERE setting_key = 'radius_pop_lock_mode'");
        $now = date('Y-m-d H:i:s');
        if ($exists) {
            $this->db->update('settings', ['setting_value' => $clean, 'updated_at' => $now], "setting_key = 'radius_pop_lock_mode'");
        } else {
            $this->db->insert('settings', ['setting_key' => 'radius_pop_lock_mode', 'setting_value' => $clean, 'setting_group' => 'radius', 'updated_at' => $now]);
        }
        $synced = $this->syncAll(null);
        return ['mode' => $clean, 'synced' => $synced];
    }

    private function resolveNasTargetByUsername(string $username): array
    {
        $acct = $this->db->queryOne(
            'SELECT a.*, n.nasname AS nas_ip_cfg, n.connection_type, n.vpn_type, n.vpn_ip, n.public_ip,
                    n.secret, n.coa_port, n.mode, n.shortname
             FROM radacct a
             LEFT JOIN nas n ON (n.nasname = a.nasipaddress OR n.vpn_ip = a.nasipaddress OR n.public_ip = a.nasipaddress)
             WHERE a.username = :u
             ORDER BY CASE WHEN a.acctstoptime IS NULL THEN 0 ELSE 1 END, a.radacctid DESC LIMIT 1',
            [':u' => $username]
        );

        $custNas = null;
        if (!$acct || empty($acct['secret'])) {
            $custNas = $this->db->queryOne(
                'SELECT n.*, r.host AS router_host
                 FROM customers c
                 LEFT JOIN routers r ON r.id = c.router_id
                 LEFT JOIN nas n ON n.router_id = r.id
                 WHERE c.pppoe_username = :u
                 LIMIT 1',
                [':u' => $username]
            );
        }

        $src = !empty($acct['nas_ip_cfg']) ? $acct : ($custNas ?: ($acct ?: []));
        $connType = ($src['connection_type'] ?? 'public_ip') === 'vpn' ? 'vpn' : 'public_ip';
        $nasIp = '';
        if ($connType === 'vpn' && !empty($src['vpn_ip'])) {
            $nasIp = (string) $src['vpn_ip'];
        } elseif ($connType === 'public_ip' && !empty($src['public_ip'])) {
            $nasIp = (string) $src['public_ip'];
        } elseif (!empty($src['nasname'])) {
            $nasIp = (string) $src['nasname'];
        } elseif (!empty($src['nas_ip_cfg'])) {
            $nasIp = (string) $src['nas_ip_cfg'];
        } elseif (!empty($acct['nasipaddress'])) {
            $nasIp = (string) $acct['nasipaddress'];
        } elseif (!empty($src['router_host'])) {
            $nasIp = (string) $src['router_host'];
        } else {
            $nasIp = $this->getSetting('radius_public_ip', $this->getSetting('radius_server_ip', '103.145.22.1'));
        }

        return [
            'acct' => $acct ?: [],
            'nas_ip' => $nasIp,
            'connection_type' => $connType,
            'coa_port' => (int) ($src['coa_port'] ?? $this->getSetting('radius_coa_port', '3799')),
            'secret' => (string) ($src['secret'] ?? $this->getSetting('radius_default_secret', 'NexaRadiusSecret2026!')),
            'mode' => (string) ($src['mode'] ?? 'simulator'),
            'session_id' => (string) ($acct['acctsessionid'] ?? ''),
        ];
    }

    /**
     * Send RFC 5176 RADIUS Packet of Disconnect (PoD — Code 40) to NAS UDP port 3799
     */
    public function sendCoaDisconnect(string $username, string $reason = 'Admin-Reset'): array
    {
        $target = $this->resolveNasTargetByUsername($username);
        $nasIp = $target['nas_ip'];
        $coaPort = $target['coa_port'];
        $secret = $target['secret'];
        $mode = $target['mode'];
        $sessionId = $target['session_id'];
        $transportLbl = $target['connection_type'] === 'vpn' ? 'VPN Tunnel' : 'IP Public';

        $packetResult = 'Disconnect-ACK (Simulated)';
        $liveDispatched = false;

        if ($mode === 'live') {
            $attrs = $this->encodeAttr(1, $username); // User-Name
            if ($sessionId !== '') {
                $attrs .= $this->encodeAttr(44, $sessionId); // Acct-Session-Id
            }
            $resp = $this->sendRadiusUdpPacket($nasIp, $coaPort, 40, $secret, $attrs);
            $liveDispatched = $resp['ack'];
            $packetResult = $resp['message'];
        }

        // Update active radacct session & customer online flag
        $now = date('Y-m-d H:i:s');
        $this->db->execute(
            'UPDATE radacct SET acctstoptime = :st, acctupdatetime = :ut, acctterminatecause = :tc WHERE username = :u AND acctstoptime IS NULL',
            [':st' => $now, ':ut' => $now, ':tc' => $reason, ':u' => $username]
        );
        $this->db->execute(
            'UPDATE customers SET is_online = 0, current_rx_mbps = 0, current_tx_mbps = 0 WHERE pppoe_username = :u',
            [':u' => $username]
        );
        $this->db->insert('radpostauth', [
            'username' => $username,
            'pass' => 'CoA-PoD',
            'reply' => 'Disconnect-ACK',
            'nasipaddress' => $nasIp,
            'reject_reason' => "RFC 5176 PoD (UDP {$coaPort} via {$transportLbl}) — {$reason}",
            'authdate' => $now,
        ]);

        return [
            'ok' => true,
            'username' => $username,
            'nas_ip' => $nasIp,
            'connection_type' => $target['connection_type'],
            'coa_port' => $coaPort,
            'mode' => $mode,
            'live_ack' => $liveDispatched,
            'result' => $packetResult,
            'message' => "RADIUS PoD Disconnect terkirim ke {$nasIp}:{$coaPort} [{$transportLbl}] untuk {$username} ({$packetResult}).",
        ];
    }

    /**
     * Send RFC 5176 CoA-Request (Code 43) with MikroTik-Rate-Limit VSA (Vendor 14988, Type 8)
     */
    public function sendCoaRateChange(string $username, string $rateLimit): array
    {
        $target = $this->resolveNasTargetByUsername($username);
        $nasIp = $target['nas_ip'];
        $coaPort = $target['coa_port'];
        $secret = $target['secret'];
        $mode = $target['mode'];
        $sessionId = $target['session_id'];
        $transportLbl = $target['connection_type'] === 'vpn' ? 'VPN Tunnel' : 'IP Public';

        // Persist override in radreply
        $this->db->execute("DELETE FROM radreply WHERE username = :u AND attribute = 'Mikrotik-Rate-Limit'", [':u' => $username]);
        $this->db->insert('radreply', ['username' => $username, 'attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => $rateLimit]);

        $result = 'CoA-ACK (Simulated)';
        if ($mode === 'live') {
            $attrs = $this->encodeAttr(1, $username);
            if ($sessionId !== '') {
                $attrs .= $this->encodeAttr(44, $sessionId);
            }
            $attrs .= $this->encodeVsa(14988, 8, $rateLimit); // Mikrotik-Rate-Limit
            $resp = $this->sendRadiusUdpPacket($nasIp, $coaPort, 43, $secret, $attrs);
            $result = $resp['message'];
        }

        $this->db->insert('radpostauth', [
            'username' => $username,
            'pass' => 'CoA-Rate',
            'reply' => 'CoA-ACK',
            'nasipaddress' => $nasIp,
            'reject_reason' => "CoA Dynamic Rate via {$transportLbl} → {$rateLimit}",
            'authdate' => date('Y-m-d H:i:s'),
        ]);

        return [
            'ok' => true,
            'username' => $username,
            'nas_ip' => $nasIp,
            'connection_type' => $target['connection_type'],
            'rate_limit' => $rateLimit,
            'result' => $result,
            'message' => "CoA-Request [{$transportLbl} → {$nasIp}:{$coaPort}] mengubah bandwidth {$username} menjadi {$rateLimit} ({$result}).",
        ];
    }

    public function recordAuthAccept(string $username, string $nasIp, string $group): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->insert('radpostauth', [
            'username' => $username,
            'pass' => '********',
            'reply' => 'Access-Accept',
            'nasipaddress' => $nasIp ?: '103.145.22.1',
            'reject_reason' => "Re-authenticated — Group {$group}",
            'authdate' => $now,
        ]);

        // Open fresh accounting session if none active
        $active = $this->db->queryOne('SELECT radacctid FROM radacct WHERE username = :u AND acctstoptime IS NULL', [':u' => $username]);
        if (!$active) {
            $c = $this->db->queryOne('SELECT static_ip, mac_address FROM customers WHERE pppoe_username = :u', [':u' => $username]);
            $this->db->insert('radacct', [
                'acctsessionid' => strtoupper(substr(md5($username . microtime(true)), 0, 12)),
                'acctuniqueid' => md5($username . microtime(true)),
                'username' => $username,
                'realm' => 'nexanet.id',
                'nasipaddress' => $nasIp ?: '103.145.22.1',
                'nasportid' => 'ether1-pppoe',
                'nasporttype' => 'Ethernet',
                'acctstarttime' => $now,
                'acctupdatetime' => $now,
                'acctstoptime' => null,
                'acctsessiontime' => 60,
                'acctauthentic' => 'RADIUS',
                'acctinputoctets' => 12500000,
                'acctoutputoctets' => 48000000,
                'calledstationid' => 'PPPOE-CORE',
                'callingstationid' => $c['mac_address'] ?? '4C:5E:0C:AA:BB:CC',
                'acctterminatecause' => '',
                'servicetype' => 'Framed-User',
                'framedprotocol' => 'PPP',
                'framedipaddress' => !empty($c['static_ip']) ? $c['static_ip'] : ('10.200.5.' . rand(20, 240)),
            ]);
        }
    }

    public function getOverview(?int $popId = null): array
    {
        $popArg = $popId ? [':pid' => $popId] : [];
        $activePop = $popId ? $this->db->queryOne('SELECT id, code, name, city FROM pops WHERE id = :id', [':id' => $popId]) : null;

        $nasSql = 'SELECT n.*, p.code AS pop_code, p.name AS pop_name
                   FROM nas n
                   LEFT JOIN routers r ON r.id = n.router_id
                   LEFT JOIN pops p ON p.id = COALESCE(n.pop_id, r.pop_id)';
        if ($popId) {
            $nasSql .= ' WHERE COALESCE(n.pop_id, r.pop_id) = :pid';
        }
        $nasSql .= ' ORDER BY n.id ASC';
        $nas = $this->db->query($nasSql, $popArg);

        // Build safe NAS IP filter clause when POP scoped
        $nasIps = array_values(array_unique(array_filter(array_map(fn($x) => (string) ($x['nasname'] ?? ''), $nas))));
        $buildNasIn = static function (string $col, array $ips, string $prefix, array &$params): string {
            if (empty($ips)) {
                return '1=0';
            }
            $phs = [];
            foreach ($ips as $idx => $ip) {
                $ph = ":{$prefix}{$idx}";
                $phs[] = $ph;
                $params[$ph] = $ip;
            }
            return "{$col} IN (" . implode(', ', $phs) . ')';
        };

        $acctParams = [];
        $acctWhere = '1=1';
        if ($popId) {
            $nasCond = $buildNasIn('a.nasipaddress', $nasIps, 'an', $acctParams);
            $acctParams[':apid'] = $popId;
            $acctWhere = "({$nasCond} OR c.pop_id = :apid)";
        }
        $acct = $this->db->query(
            "SELECT a.*, c.full_name, c.status AS customer_status, c.pop_id AS cust_pop_id,
                    ug.groupname,
                    COALESCE(p1.code, p2.code) AS pop_code,
                    COALESCE(p1.name, p2.name) AS pop_name
             FROM radacct a
             LEFT JOIN customers c ON c.pppoe_username = a.username
             LEFT JOIN radusergroup ug ON ug.username = a.username
             LEFT JOIN nas n ON n.nasname = a.nasipaddress
             LEFT JOIN pops p1 ON p1.id = n.pop_id
             LEFT JOIN pops p2 ON p2.id = c.pop_id
             WHERE {$acctWhere}
             ORDER BY CASE WHEN a.acctstoptime IS NULL THEN 0 ELSE 1 END, a.radacctid DESC
             LIMIT 100",
            $acctParams
        );

        $paParams = [];
        $paWhere = '1=1';
        if ($popId) {
            $paNasCond = $buildNasIn('pa.nasipaddress', $nasIps, 'pn', $paParams);
            $paParams[':ppid'] = $popId;
            $paWhere = "({$paNasCond} OR c.pop_id = :ppid)";
        }
        $postAuth = $this->db->query(
            "SELECT pa.*, COALESCE(p1.code, p2.code) AS pop_code
             FROM radpostauth pa
             LEFT JOIN nas n ON n.nasname = pa.nasipaddress
             LEFT JOIN pops p1 ON p1.id = n.pop_id
             LEFT JOIN customers c ON c.pppoe_username = pa.username
             LEFT JOIN pops p2 ON p2.id = c.pop_id
             WHERE {$paWhere}
             ORDER BY pa.id DESC LIMIT 80",
            $paParams
        );

        $groupReplies = $this->db->query('SELECT * FROM radgroupreply ORDER BY groupname ASC, id ASC');

        $rcParams = [];
        $rcWhere = '1=1';
        if ($popId) {
            $rcParams[':rcpid1'] = $popId;
            $rcParams[':rcpid2'] = $popId;
            $rcWhere = '(c.pop_id = :rcpid1 OR vr.pop_id = :rcpid2)';
        }
        $radChecks = $this->db->query(
            "SELECT rc.id, rc.username, rc.attribute, rc.op, rc.value, ug.groupname,
                    COALESCE(p1.code, p2.code) AS pop_code
             FROM radcheck rc
             LEFT JOIN radusergroup ug ON ug.username = rc.username
             LEFT JOIN customers c ON c.pppoe_username = rc.username
             LEFT JOIN pops p1 ON p1.id = c.pop_id
             LEFT JOIN vouchers v ON v.code = rc.username
             LEFT JOIN routers vr ON vr.id = v.router_id
             LEFT JOIN pops p2 ON p2.id = vr.pop_id
             WHERE {$rcWhere}
             ORDER BY rc.id DESC LIMIT 120",
            $rcParams
        );

        // Scoped KPIs
        $onlineSessions = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS c FROM radacct a LEFT JOIN customers c ON c.pppoe_username = a.username WHERE a.acctstoptime IS NULL AND {$acctWhere}",
            $acctParams
        )['c'] ?? 0);
        $octets = $this->db->queryOne(
            "SELECT COALESCE(SUM(a.acctoutputoctets), 0) AS dl, COALESCE(SUM(a.acctinputoctets), 0) AS ul
             FROM radacct a LEFT JOIN customers c ON c.pppoe_username = a.username WHERE {$acctWhere}",
            $acctParams
        );
        $authStats = $this->db->queryOne(
            "SELECT SUM(CASE WHEN pa.reply = 'Access-Accept' THEN 1 ELSE 0 END) AS accepts,
                    SUM(CASE WHEN pa.reply = 'Access-Reject' THEN 1 ELSE 0 END) AS rejects
             FROM radpostauth pa LEFT JOIN customers c ON c.pppoe_username = pa.username WHERE {$paWhere}",
            $paParams
        );
        $totalRadUsers = (int) ($this->db->queryOne(
            "SELECT COUNT(DISTINCT rc.username) AS c
             FROM radcheck rc
             LEFT JOIN customers c ON c.pppoe_username = rc.username
             LEFT JOIN vouchers v ON v.code = rc.username
             LEFT JOIN routers vr ON vr.id = v.router_id
             WHERE {$rcWhere}",
            $rcParams
        )['c'] ?? 0);

        // Multi-POP Breakdown Summary (computed across all POPs for quick comparison & switching)
        $allPops = $this->db->query('SELECT id, code, name, city FROM pops ORDER BY id ASC');
        $popBreakdown = [];
        foreach ($allPops as $pp) {
            $pid = (int) $pp['id'];
            $pNas = $this->db->query('SELECT nasname FROM nas WHERE pop_id = :pid', [':pid' => $pid]);
            $pIps = array_values(array_unique(array_filter(array_map(fn($x) => (string) $x['nasname'], $pNas))));
            $bp = [':bpid' => $pid];
            $bCond = $buildNasIn('a.nasipaddress', $pIps, 'bn', $bp);
            $pAcct = $this->db->queryOne(
                "SELECT SUM(CASE WHEN a.acctstoptime IS NULL THEN 1 ELSE 0 END) AS online_cnt,
                        COALESCE(SUM(a.acctoutputoctets + a.acctinputoctets), 0) AS total_bytes
                 FROM radacct a
                 LEFT JOIN customers c ON c.pppoe_username = a.username
                 WHERE ({$bCond} OR c.pop_id = :bpid)",
                $bp
            ) ?: [];
            $pUsers = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM customers WHERE pop_id = :pid', [':pid' => $pid])['c'] ?? 0);
            $popBreakdown[] = [
                'id' => $pid,
                'code' => $pp['code'],
                'name' => $pp['name'],
                'city' => $pp['city'],
                'nas_count' => count($pNas),
                'online_sessions' => (int) ($pAcct['online_cnt'] ?? 0),
                'traffic_gb' => round(((float) ($pAcct['total_bytes'] ?? 0)) / 1073741824, 2),
                'customers_count' => $pUsers,
            ];
        }

        $cfg = $this->getServerConnectionConfig();
        $scriptSecret = (!empty($nas[0]['secret']) && $popId) ? (string) $nas[0]['secret'] : $cfg['default_secret'];
        $popTag = $activePop ? " ({$activePop['code']} — {$activePop['name']})" : ' (All POPs)';
        $popLockMode = $this->getSetting('radius_pop_lock_mode', 'roaming');
        $vpnCount = 0;
        $pubCount = 0;
        foreach ($nas as $nr) {
            if (($nr['connection_type'] ?? 'public_ip') === 'vpn') {
                $vpnCount++;
            } else {
                $pubCount++;
            }
        }
        $sampleNasVpnIp = '';
        foreach ($nas as $nr) {
            if (($nr['connection_type'] ?? '') === 'vpn' && !empty($nr['vpn_ip'])) {
                $sampleNasVpnIp = (string) $nr['vpn_ip'];
                break;
            }
        }
        if ($sampleNasVpnIp === '') {
            $sampleNasVpnIp = '10.88.0.11';
        }

        $scriptService = new MikroTikScriptService();
        $publicScripts = $scriptService->variants(['name' => 'IP Publik' . $popTag], $cfg, $scriptSecret);
        $vpnScripts = $scriptService->variants([
            'name' => 'VPN' . $popTag,
            'connection_type' => 'vpn',
            'vpn_type' => $cfg['vpn_type'],
            'vpn_ip' => $sampleNasVpnIp,
        ], $cfg, $scriptSecret);
        $defVer = 'auto';

        return [
            'stats' => [
                'nas_count' => count($nas),
                'nas_vpn_count' => $vpnCount,
                'nas_public_count' => $pubCount,
                'online_sessions' => $onlineSessions,
                'total_rad_users' => $totalRadUsers,
                'total_dl_gb' => round(((float) ($octets['dl'] ?? 0)) / 1073741824, 2),
                'total_ul_gb' => round(((float) ($octets['ul'] ?? 0)) / 1073741824, 2),
                'accepts' => (int) ($authStats['accepts'] ?? 0),
                'rejects' => (int) ($authStats['rejects'] ?? 0),
                'server_ip' => $cfg['active_server_ip'],
                'connection_mode' => $cfg['connection_mode'],
                'public_ip' => $cfg['public_ip'],
                'vpn_ip' => $cfg['vpn_ip'],
                'vpn_type' => $cfg['vpn_type'],
                'vpn_subnet' => $cfg['vpn_subnet'],
                'vpn_port' => $cfg['vpn_port'],
                'wireguard_public_key' => $cfg['wireguard_public_key'] ?? '',
                'auth_port' => $cfg['auth_port'],
                'acct_port' => $cfg['acct_port'],
                'coa_port' => $cfg['coa_port'],
                'default_secret' => $cfg['default_secret'],
                'pop_lock_mode' => $popLockMode,
                'active_pop' => $activePop,
            ],
            'pop_breakdown' => $popBreakdown,
            'nas' => $nas,
            'radacct' => $acct,
            'radpostauth' => $postAuth,
            'radgroupreply' => $groupReplies,
            'radcheck' => $radChecks,
            'mikrotik_script' => $publicScripts[$defVer]['script'] ?? ($publicScripts['v7_16_plus']['script'] ?? ''),
            'mikrotik_vpn_script' => $vpnScripts[$defVer]['script'] ?? ($vpnScripts['v7_16_plus']['script'] ?? ''),
            'mikrotik_scripts' => ['public_ip' => $publicScripts, 'vpn' => $vpnScripts],
            'mikrotik_default_version' => $defVer,
            'freeradius_sql_conf' => $this->generateFreeradiusSqlConfig($cfg),
        ];
    }

    public function getServerConnectionConfig(): array
    {
        $legacyIp = $this->getSetting('radius_server_ip', '103.145.22.10');
        $rawMode = $this->getSetting('radius_connection_mode', 'both');
        $mode = in_array($rawMode, ['public_ip', 'vpn', 'both'], true) ? $rawMode : 'both';
        $publicIp = trim($this->getSetting('radius_public_ip', $legacyIp)) ?: $legacyIp;
        $vpnIp = trim($this->getSetting('radius_vpn_ip', '10.88.0.1')) ?: '10.88.0.1';
        $vpnType = trim($this->getSetting('radius_vpn_type', 'wireguard')) ?: 'wireguard';
        $vpnSubnet = trim($this->getSetting('radius_vpn_subnet', '10.88.0.0/24')) ?: '10.88.0.0/24';
        $vpnPort = max(1, min(65535, (int) $this->getSetting('radius_vpn_port', '51820')));
        $authPort = max(1, min(65535, (int) $this->getSetting('radius_auth_port', '1812')));
        $acctPort = max(1, min(65535, (int) $this->getSetting('radius_acct_port', '1813')));
        $coaPort = max(1, min(65535, (int) $this->getSetting('radius_coa_port', '3799')));
        $defaultSecret = $this->getSetting('radius_default_secret', 'NexaRadiusSecret2026!');

        $activeIp = $mode === 'vpn' ? ($vpnIp ?: $publicIp) : ($publicIp ?: $vpnIp);

        return [
            'connection_mode' => $mode,
            'active_server_ip' => $activeIp,
            'public_ip' => $publicIp,
            'vpn_host' => $this->getSetting('radius_vpn_host', $publicIp) ?: $publicIp,
            'wireguard_public_key' => $this->getSetting('radius_wireguard_public_key', ''),
            'vpn_ip' => $vpnIp,
            'vpn_type' => $vpnType,
            'vpn_ips' => [
                'sstp' => $this->getSetting('radius_sstp_vpn_ip', $vpnIp) ?: $vpnIp,
                'openvpn' => $this->getSetting('radius_openvpn_vpn_ip', $vpnIp) ?: $vpnIp,
            ],
            'vpn_ports' => [
                'sstp' => (int) $this->getSetting('radius_sstp_vpn_port', '443'),
                'openvpn' => (int) $this->getSetting('radius_openvpn_vpn_port', '1194'),
            ],
            'vpn_subnet' => $vpnSubnet,
            'vpn_port' => $vpnPort,
            'auth_port' => $authPort,
            'acct_port' => $acctPort,
            'coa_port' => $coaPort,
            'default_secret' => $defaultSecret,
        ];
    }

    public function saveServerConnectionConfig(array $in): array
    {
        $rawMode = trim((string) ($in['connection_mode'] ?? 'both'));
        $mode = in_array($rawMode, ['public_ip', 'vpn', 'both'], true) ? $rawMode : 'both';
        $publicIp = trim((string) ($in['public_ip'] ?? ''));
        $vpnIp = trim((string) ($in['vpn_ip'] ?? ''));
        $rawVpnType = trim((string) ($in['vpn_type'] ?? 'wireguard'));
        $vpnType = in_array($rawVpnType, ['wireguard', 'l2tp', 'sstp', 'openvpn'], true)
            ? $rawVpnType
            : 'wireguard';
        $vpnSubnet = trim((string) ($in['vpn_subnet'] ?? '10.88.0.0/24')) ?: '10.88.0.0/24';
        $vpnPort = max(1, min(65535, (int) ($in['vpn_port'] ?? 51820)));
        $authPort = max(1, min(65535, (int) ($in['auth_port'] ?? 1812)));
        $acctPort = max(1, min(65535, (int) ($in['acct_port'] ?? 1813)));
        $coaPort = max(1, min(65535, (int) ($in['coa_port'] ?? 3799)));
        $defaultSecret = trim((string) ($in['default_secret'] ?? ''));

        $hostRegex = '/^[a-zA-Z0-9.\-_:]+$/';
        if (in_array($mode, ['public_ip', 'both'], true) && $publicIp === '') {
            throw new \InvalidArgumentException('IP Public / Domain Server RADIUS wajib diisi untuk mode IP Public / Hybrid.');
        }
        if ($publicIp !== '' && !preg_match($hostRegex, $publicIp)) {
            throw new \InvalidArgumentException('Format IP Public / Domain Server RADIUS tidak valid.');
        }
        if (in_array($mode, ['vpn', 'both'], true) && $vpnIp === '') {
            throw new \InvalidArgumentException('IP Tunnel VPN Server RADIUS wajib diisi untuk mode VPN / Hybrid.');
        }
        if ($vpnIp !== '' && !preg_match($hostRegex, $vpnIp)) {
            throw new \InvalidArgumentException('Format IP Tunnel VPN Server RADIUS tidak valid.');
        }
        if ($defaultSecret === '') {
            throw new \InvalidArgumentException('Default RADIUS Shared Secret wajib diisi.');
        }

        $activeIp = $mode === 'vpn' ? $vpnIp : $publicIp;
        $pairs = [
            'radius_connection_mode' => $mode,
            'radius_public_ip' => $publicIp,
            'radius_vpn_ip' => $vpnIp,
            'radius_vpn_type' => $vpnType,
            'radius_vpn_subnet' => $vpnSubnet,
            'radius_vpn_port' => (string) $vpnPort,
            'radius_auth_port' => (string) $authPort,
            'radius_acct_port' => (string) $acctPort,
            'radius_coa_port' => (string) $coaPort,
            'radius_default_secret' => $defaultSecret,
            'radius_server_ip' => $activeIp,
        ];
        foreach ($pairs as $k => $v) {
            $this->saveSetting($k, $v, 'radius');
        }

        return $this->getServerConnectionConfig();
    }

    public function testNasConnection(int $nasId): array
    {
        $n = $this->db->queryOne(
            'SELECT n.*, r.api_port AS router_api_port, r.name AS router_name
             FROM nas n
             LEFT JOIN routers r ON r.id = n.router_id
             WHERE n.id = :id',
            [':id' => $nasId]
        );
        if (!$n) {
            throw new \RuntimeException('Data NAS tidak ditemukan.');
        }

        $connType = ($n['connection_type'] ?? 'public_ip') === 'vpn' ? 'vpn' : 'public_ip';
        $vpnType = trim((string) ($n['vpn_type'] ?? ''));
        $targetIp = $connType === 'vpn' && !empty($n['vpn_ip'])
            ? trim((string) $n['vpn_ip'])
            : ($connType === 'public_ip' && !empty($n['public_ip']) ? trim((string) $n['public_ip']) : trim((string) $n['nasname']));
        $coaPort = max(1, min(65535, (int) ($n['coa_port'] ?? 3799)));
        $authPort = max(1, min(65535, (int) ($n['ports'] ?? 1812)));
        $mode = (string) ($n['mode'] ?? 'simulator');
        $transportLbl = $connType === 'vpn'
            ? ('VPN Tunnel' . ($vpnType !== '' ? ' (' . strtoupper($vpnType) . ')' : ''))
            : 'IP Public';

        if ($mode !== 'live') {
            return [
                'ok' => true,
                'mode' => 'simulator',
                'nas_id' => $nasId,
                'endpoint' => $targetIp,
                'connection_type' => $connType,
                'transport_label' => $transportLbl,
                'coa_port' => $coaPort,
                'auth_port' => $authPort,
                'latency_ms' => 1.5,
                'message' => "NAS {$n['shortname']} ({$targetIp}) siap via {$transportLbl} [Mode Simulator]. Ubah Mode ke Live untuk uji paket CoA nyata.",
            ];
        }

        $t0 = microtime(true);
        $attrs = $this->encodeAttr(1, '__vizbill_coa_probe__');
        $udpResp = $this->sendRadiusUdpPacket($targetIp, $coaPort, 40, (string) $n['secret'], $attrs);
        $udpLatency = round((microtime(true) - $t0) * 1000, 1);

        // Disconnect-ACK (41) or Disconnect-NAK (42) means UDP 3799 reached MikroTik and Shared Secret matched!
        $udpReachable = !empty($udpResp['ack'])
            || str_contains((string) ($udpResp['message'] ?? ''), 'Disconnect-NAK')
            || str_contains((string) ($udpResp['message'] ?? ''), 'CoA-NAK');

        $tcpReachable = null;
        if (!empty($n['router_api_port'])) {
            $sock = @fsockopen($targetIp, (int) $n['router_api_port'], $errno, $errstr, 2);
            if ($sock) {
                $tcpReachable = true;
                fclose($sock);
            } else {
                $tcpReachable = false;
            }
        }

        $ok = $udpReachable || ($tcpReachable === true);
        $this->db->update('nas', ['status' => $ok ? 'online' : 'offline'], 'id = :id', [':id' => $nasId]);

        $msg = $ok
            ? "NAS {$n['shortname']} ({$targetIp}:{$coaPort}) TERJANGKAU via {$transportLbl} ({$udpResp['message']} • {$udpLatency} ms)."
            : "Gagal menjangkau NAS {$n['shortname']} ({$targetIp}:{$coaPort}) via {$transportLbl}: {$udpResp['message']}.";

        return [
            'ok' => $ok,
            'mode' => 'live',
            'nas_id' => $nasId,
            'endpoint' => $targetIp,
            'connection_type' => $connType,
            'transport_label' => $transportLbl,
            'udp_coa_reachable' => $udpReachable,
            'udp_result' => $udpResp['message'],
            'tcp_api_reachable' => $tcpReachable,
            'latency_ms' => $udpLatency,
            'message' => $msg,
        ];
    }

    public function generateMikrotikScript(string $radiusIp, string $secret, string $popTag = '', array $cfg = []): string
    {
        $authP = (int) ($cfg['auth_port'] ?? $this->getSetting('radius_auth_port', '1812'));
        $acctP = (int) ($cfg['acct_port'] ?? $this->getSetting('radius_acct_port', '1813'));
        $coaP = (int) ($cfg['coa_port'] ?? $this->getSetting('radius_coa_port', '3799'));
        return <<<RSC
# ============================================================
# VizBill — MikroTik RouterOS (MODE IP PUBLIC LANGSUNG){$popTag}
# Gunakan script ini jika VPS RADIUS & MikroTik sama-sama punya IP Public Static
# ============================================================

/radius add service=ppp,hotspot address={$radiusIp} secret="{$secret}" authentication-port={$authP} accounting-port={$acctP} timeout=3000ms comment="VizBill FreeRADIUS Public{$popTag}"
/radius incoming set accept=yes port={$coaP}

# Aktifkan RADIUS & Interim Accounting (5 menit) untuk PPPoE & Hotspot
/ppp aaa set use-radius=yes accounting=yes interim-update=5m
/ip hotspot profile set [find default=yes] use-radius=yes radius-accounting=yes radius-interim-update=5m

# Firewall Keamanan: Hanya izinkan CoA ({$coaP}) & API dari IP Public Server RADIUS
/ip firewall filter add chain=input protocol=udp dst-port={$coaP} src-address={$radiusIp} action=accept comment="Izinkan RADIUS CoA dari Server VizBill"
/ip firewall filter add chain=input protocol=udp dst-port={$coaP} action=drop comment="Blokir CoA Palsu dari IP Lain"

# IP Pool untuk Pelanggan Aktif & Terisolir
/ip pool add name=POOL-PPPOE ranges=10.200.1.2-10.200.254.254
/ip pool add name=POOL-ISOLIR ranges=10.250.0.2-10.250.0.254

# Firewall Auto-Isolir: Blokir Internet & Redirect ke Portal Tagihan
/ip firewall filter add chain=forward src-address-list=ISOLIR protocol=udp dst-port=53 action=accept comment="Izinkan DNS untuk Isolir"
/ip firewall filter add chain=forward src-address-list=ISOLIR dst-address={$radiusIp} action=accept comment="Izinkan Akses Portal VizBill"
/ip firewall filter add chain=forward src-address-list=ISOLIR action=drop comment="Blokir Akses Internet Pelanggan Isolir"
/ip firewall nat add chain=dstnat src-address-list=ISOLIR protocol=tcp dst-port=80,443 action=dst-nat to-addresses={$radiusIp} to-ports=80 comment="Redirect Isolir ke Portal Pembayaran"
RSC;
    }

    public function generateVpnMikrotikScript(array $cfg, string $secret, string $popTag = '', string $sampleNasVpnIp = '10.88.0.11'): string
    {
        $pubIp = $cfg['public_ip'] ?: 'IP_PUBLIC_VPS_ANDA';
        $vpnIp = $cfg['vpn_ip'] ?: '10.88.0.1';
        $vpnType = strtoupper((string) ($cfg['vpn_type'] ?? 'wireguard'));
        $vpnPort = (int) ($cfg['vpn_port'] ?? 51820);
        $vpnSub = $cfg['vpn_subnet'] ?: '10.88.0.0/24';
        $authP = (int) ($cfg['auth_port'] ?? 1812);
        $acctP = (int) ($cfg['acct_port'] ?? 1813);
        $coaP = (int) ($cfg['coa_port'] ?? 3799);

        $tunnelSnippet = match ($vpnType) {
            'WIREGUARD' => <<<WG
# 1. Buat Interface WireGuard Client di MikroTik (RouterOS v7) menuju VPS ({$pubIp}:{$vpnPort})
/interface wireguard add name=wg-radius listen-port={$vpnPort} comment="Tunnel VPN ke VPS VizBill RADIUS"
/ip address add address={$sampleNasVpnIp}/24 interface=wg-radius comment="IP VPN Router NAS ini (daftarkan di menu NAS!)"
# Ganti PUBLIC_KEY_VPS_DI_SINI dengan Public Key WireGuard VPS Anda:
/interface wireguard peers add interface=wg-radius public-key="PUBLIC_KEY_VPS_DI_SINI" endpoint-address={$pubIp} endpoint-port={$vpnPort} allowed-address={$vpnSub} persistent-keepalive=25s
WG,
            'L2TP' => <<<L2TP
# 1. Buat L2TP Client Tunnel di MikroTik menuju VPS ({$pubIp})
/interface l2tp-client add name=l2tp-radius connect-to={$pubIp} user="nas-pop1" password="GANTI_PASSWORD_VPN" allow-fast-path=no disabled=no comment="VPN RADIUS ke VPS"
# Pastikan VPS memberi IP static VPN {$sampleNasVpnIp} & Gateway VPS {$vpnIp}
L2TP,
            'SSTP' => <<<SSTP
# 1. Buat SSTP Client Tunnel di MikroTik menuju VPS ({$pubIp})
/interface sstp-client add name=sstp-radius connect-to={$pubIp}:443 user="nas-pop1" password="GANTI_PASSWORD_VPN" verify-server-certificate=no disabled=no comment="VPN SSTP RADIUS ke VPS"
SSTP,
            default => <<<OVPN
# 1. Buat OpenVPN / Tunnel Client ({$vpnType}) menuju VPS ({$pubIp})
# Pastikan IP interface tunnel di MikroTik mendapat IP {$sampleNasVpnIp} dan dapat ping ke {$vpnIp}
OVPN,
        };

        return <<<RSC
# ============================================================
# VizBill — MikroTik RouterOS (MODE VPN TUNNEL: {$vpnType}){$popTag}
# Cocok untuk Router di belakang NAT / IP Dinamis / Multi-Kota tanpa IP Public!
# Server VPN Gateway RADIUS: {$vpnIp} | IP Router NAS ini: {$sampleNasVpnIp}
# ============================================================

{$tunnelSnippet}

# 2. Arahkan RADIUS melalui Tunnel VPN (src-address wajib pakai IP VPN Router NAS!)
/radius add service=ppp,hotspot address={$vpnIp} src-address={$sampleNasVpnIp} secret="{$secret}" authentication-port={$authP} accounting-port={$acctP} timeout=3000ms comment="VizBill FreeRADIUS via VPN {$vpnType}{$popTag}"
/radius incoming set accept=yes port={$coaP}

# 3. Aktifkan RADIUS & Interim Accounting (5 menit)
/ppp aaa set use-radius=yes accounting=yes interim-update=5m
/ip hotspot profile set [find default=yes] use-radius=yes radius-accounting=yes radius-interim-update=5m

# 4. Keamanan CoA lewat VPN & Firewall Isolir
/ip firewall filter add chain=input protocol=udp dst-port={$coaP} src-address={$vpnIp} action=accept comment="Izinkan CoA RADIUS dari VPN Server"
/ip firewall filter add chain=forward src-address-list=ISOLIR protocol=udp dst-port=53 action=accept comment="Izinkan DNS untuk Isolir"
/ip firewall filter add chain=forward src-address-list=ISOLIR dst-address={$pubIp} action=accept comment="Izinkan Portal Pembayaran Pelanggan"
/ip firewall filter add chain=forward src-address-list=ISOLIR action=drop comment="Blokir Internet Pelanggan Isolir"
/ip firewall nat add chain=dstnat src-address-list=ISOLIR protocol=tcp dst-port=80,443 action=dst-nat to-addresses={$pubIp} to-ports=80 comment="Redirect Isolir ke Portal VizBill"
RSC;
    }

    public function generateFreeradiusSqlConfig(array $cfg = []): string
    {
        $pubIp = $cfg['public_ip'] ?? '103.145.22.10';
        $vpnIp = $cfg['vpn_ip'] ?? '10.88.0.1';
        $vpnSub = $cfg['vpn_subnet'] ?? '10.88.0.0/24';
        $authP = (int) ($cfg['auth_port'] ?? 1812);
        $acctP = (int) ($cfg['acct_port'] ?? 1813);
        $coaP = (int) ($cfg['coa_port'] ?? 3799);
        $vpnPort = (int) ($cfg['vpn_port'] ?? 51820);
        $connMode = (string) ($cfg['connection_mode'] ?? 'both');
        $vpnTypeLbl = strtoupper((string) ($cfg['vpn_type'] ?? 'wireguard'));
        $ufwPublic = $connMode === 'vpn'
            ? "# ufw allow from <IP_PUBLIC_MIKROTIK> to any port {$authP},{$acctP} proto udp  # Nonaktif di mode VPN-only"
            : "# ufw allow from <IP_PUBLIC_MIKROTIK> to any port {$authP},{$acctP},{$coaP} proto udp";
        return <<<CONF
# /etc/freeradius/3.0/mods-available/sql (Linux FreeRADIUS Server)
sql {
    driver = "rlm_sql_mysql"
    dialect = "mysql"
    server = "127.0.0.1"
    port = 3306
    login = "root"
    password = ""
    radius_db = "nexabill_isp"

    acct_table1 = "radacct"
    acct_table2 = "radacct"
    postauth_table = "radpostauth"
    authcheck_table = "radcheck"
    groupcheck_table = "radgroupcheck"
    authreply_table = "radreply"
    groupreply_table = "radgroupreply"
    usergroup_table = "radusergroup"
    read_clients = yes
    client_table = "nas"
}

# /etc/freeradius/3.0/sites-available/default (Listen di Semua Interface / VPN + Public)
# listen { type = auth; ipaddr = *; port = {$authP} }
# listen { type = acct; ipaddr = *; port = {$acctP} }

# Firewall VPS (UFW): Mode Server = {$connMode} ({$vpnTypeLbl})
# ufw allow {$vpnPort}/udp comment "VPN {$vpnTypeLbl} RADIUS Tunnel"
# ufw allow from {$vpnSub} to any port {$authP},{$acctP},{$coaP} proto udp
{$ufwPublic}
# Endpoint RADIUS Server: Public={$pubIp} | VPN={$vpnIp}
CONF;
    }

    public function exportFreeradiusSqlDump(): string
    {
        $lines = [
            '-- ============================================================',
            '-- NexaBill ISP Pro — FreeRADIUS 3.x MySQL Export',
            '-- Generated: ' . date('Y-m-d H:i:s'),
            '-- ============================================================',
            'CREATE DATABASE IF NOT EXISTS `nexabill_isp` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;',
            'USE `nexabill_isp`;',
            '',
        ];

        $tables = ['nas', 'radcheck', 'radreply', 'radgroupcheck', 'radgroupreply', 'radusergroup'];
        foreach ($tables as $tbl) {
            $rows = $this->db->query("SELECT * FROM {$tbl}");
            $lines[] = "-- Table: {$tbl} (" . count($rows) . " rows)";
            foreach ($rows as $row) {
                $cols = array_map(fn($c) => "`{$c}`", array_keys($row));
                $vals = array_map(function ($v) {
                    if ($v === null) {
                        return 'NULL';
                    }
                    return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], (string) $v) . "'";
                }, array_values($row));
                $lines[] = "INSERT INTO `{$tbl}` (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ');';
            }
            $lines[] = '';
        }
        return implode("\n", $lines);
    }

    private function encodeAttr(int $type, string $value): string
    {
        return chr($type) . chr(strlen($value) + 2) . $value;
    }

    private function encodeVsa(int $vendorId, int $vendorType, string $value): string
    {
        $inner = pack('N', $vendorId) . chr($vendorType) . chr(strlen($value) + 2) . $value;
        return chr(26) . chr(strlen($inner) + 2) . $inner;
    }

    private function sendRadiusUdpPacket(string $host, int $port, int $code, string $secret, string $attributes): array
    {
        $id = random_int(1, 255);
        $length = 20 + strlen($attributes);
        $zeroAuth = str_repeat("\x00", 16);
        $header = pack('CCn', $code, $id, $length);
        $authenticator = md5($header . $zeroAuth . $attributes . $secret, true);
        $packet = $header . $authenticator . $attributes;

        $fp = @fsockopen("udp://{$host}", $port, $errno, $errstr, 2);
        if (!$fp) {
            return ['ack' => false, 'message' => "UDP error: {$errstr} ({$errno})"];
        }
        stream_set_timeout($fp, 2);
        fwrite($fp, $packet);
        $reply = fread($fp, 1024);
        fclose($fp);

        if ($reply === false || strlen($reply) < 4) {
            return ['ack' => false, 'message' => 'Timeout menunggu CoA/PoD ACK dari NAS'];
        }
        $respCode = ord($reply[0]);
        $map = [41 => 'Disconnect-ACK', 42 => 'Disconnect-NAK', 44 => 'CoA-ACK', 45 => 'CoA-NAK'];
        $ack = in_array($respCode, [41, 44], true);
        return ['ack' => $ack, 'message' => $map[$respCode] ?? "RADIUS Reply Code {$respCode}"];
    }

    private function getSetting(string $key, string $default = ''): string
    {
        $row = $this->db->queryOne('SELECT setting_value FROM settings WHERE setting_key = :k', [':k' => $key]);
        return $row ? (string) $row['setting_value'] : $default;
    }

    private function saveSetting(string $key, string $value, string $group = 'radius'): void
    {
        $now = date('Y-m-d H:i:s');
        $exists = $this->db->queryOne('SELECT setting_key FROM settings WHERE setting_key = :k', [':k' => $key]);
        if ($exists) {
            $this->db->execute(
                'UPDATE settings SET setting_value = :v, updated_at = :u WHERE setting_key = :k',
                [':v' => $value, ':u' => $now, ':k' => $key]
            );
            return;
        }
        $this->db->insert('settings', [
            'setting_key' => $key,
            'setting_value' => $value,
            'setting_group' => $group,
            'updated_at' => $now,
        ]);
    }
}
