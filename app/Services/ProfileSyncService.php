<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Real Internet & Hotspot Package Profile Sync Engine
 * - Synchronizes Package/Hotspot Profiles to FreeRADIUS SQL (radgroupreply, radgroupcheck, radusergroup)
 * - Pushes real /ppp/profile and /ip/hotspot/user/profile directly to live MikroTik RouterOS API routers
 * - Zero simulation: every attribute and router operation reflects real network enforcement.
 */
class ProfileSyncService
{
    private const ROUTER_PACKAGE_ASSIGNMENTS = <<<'SQL'
        SELECT c.router_id, c.package_id FROM customers c
        WHERE c.router_id > 0 AND COALESCE(c.status, 'active') != 'terminated'
        UNION ALL
        SELECT c.router_id, c.bonus_hotspot_package_id FROM customers c
        JOIN packages p ON p.id = c.bonus_hotspot_package_id AND p.category = 'hotspot'
        WHERE c.router_id > 0 AND c.bonus_hotspot_enabled = 1 AND COALESCE(c.status, 'active') != 'terminated'
        UNION ALL
        SELECT v.router_id, v.package_id FROM vouchers v
        JOIN packages p ON p.id = v.package_id AND p.category = 'hotspot'
        WHERE v.router_id > 0 AND v.status IN ('unused', 'active')
        SQL;

    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function getActivePackagesForRouter(int $routerId): array
    {
        return $this->db->query(
            'SELECT p.* FROM packages p WHERE p.is_active = 1 AND p.id IN (
                SELECT a.package_id FROM (' . self::ROUTER_PACKAGE_ASSIGNMENTS . ') a WHERE a.router_id = :rid
            ) ORDER BY p.category ASC, p.id ASC',
            [':rid' => $routerId]
        );
    }

    public static function resolveGroupName(array $pkg): string
    {
        $grp = trim((string) ($pkg['mikrotik_profile'] ?? ''));
        if ($grp !== '') {
            return $grp;
        }
        $code = trim((string) ($pkg['code'] ?? ''));
        if ($code !== '') {
            return 'PROF-' . $code;
        }
        return 'PROF-PKG-' . (int) ($pkg['id'] ?? 0);
    }

    public static function resolveSessionTimeoutSeconds(array $pkg): int
    {
        if (!empty($pkg['is_unlimited_free']) || !empty($pkg['is_free_customer_profile'])) {
            return 0;
        }
        $rawDur = strtolower(trim((string) ($pkg['session_duration'] ?? '')));
        if ($rawDur === 'unlimited' || $rawDur === 'forever') {
            return 0;
        }
        if ($rawDur !== '') {
            $parsed = BandwidthHelper::parseMikrotikDurationToSeconds($rawDur);
            if ($parsed !== null && $parsed > 0) {
                return $parsed;
            }
        }
        if (($pkg['category'] ?? '') !== 'hotspot') {
            return 0;
        }
        $unit = strtolower(trim((string) ($pkg['validity_unit'] ?? 'days')));
        $val = max(1, (int) ($pkg['validity_value'] ?? ($pkg['validity_days'] ?? 1)));
        if ($unit === 'days' && $val === 1 && (int) ($pkg['validity_days'] ?? 1) > 1) {
            $val = (int) $pkg['validity_days'];
        }
        return match ($unit) {
            'hours'  => $val * 3600,
            'weeks'  => $val * 604800,
            'months' => $val * 2592000,
            'years'  => $val * 31536000,
            default  => max(1, (int) ($pkg['validity_days'] ?? $val)) * 86400,
        };
    }

    public static function formatMikrotikTimeout(int $seconds, string $rawDur = ''): string
    {
        if ($seconds <= 0) {
            return 'none';
        }
        $clean = strtolower(trim($rawDur));
        if ($clean !== '' && preg_match('/^(\d+[smhdw])+$/', $clean)) {
            return $clean;
        }
        if ($seconds % 86400 === 0) {
            return (int) ($seconds / 86400) . 'd';
        }
        if ($seconds % 3600 === 0) {
            return (int) ($seconds / 3600) . 'h';
        }
        if ($seconds % 60 === 0) {
            return (int) ($seconds / 60) . 'm';
        }
        return $seconds . 's';
    }

    /**
     * Synchronize a single Internet or Hotspot package profile to FreeRADIUS SQL (radgroupreply & radgroupcheck).
     *
     * @return array<string, mixed>
     */
    public function syncPackageToRadius(array $pkg, ?string $oldGroupName = null): array
    {
        $grp = self::resolveGroupName($pkg);
        $oldGrp = $oldGroupName !== null ? trim($oldGroupName) : '';

        if ($oldGrp !== '' && $oldGrp !== $grp) {
            $this->db->execute(
                'UPDATE radusergroup SET groupname = :new WHERE groupname = :old',
                [':new' => $grp, ':old' => $oldGrp]
            );
            $this->db->execute('DELETE FROM radgroupreply WHERE groupname = :g', [':g' => $oldGrp]);
            $this->db->execute('DELETE FROM radgroupcheck WHERE groupname = :g', [':g' => $oldGrp]);
        }

        $this->db->execute('DELETE FROM radgroupreply WHERE groupname = :g', [':g' => $grp]);
        $this->db->execute('DELETE FROM radgroupcheck WHERE groupname = :g', [':g' => $grp]);

        $isActive = (int) ($pkg['is_active'] ?? 1) === 1;
        if (!$isActive) {
            return [
                'groupname' => $grp,
                'active' => false,
                'radius_reply' => [],
                'radius_check' => [],
            ];
        }

        $cat = (string) ($pkg['category'] ?? 'pppoe');
        $rate = BandwidthHelper::buildRateLimitString($pkg);
        $pool = trim((string) ($pkg['ip_pool'] ?? ''));
        $shared = max(1, (int) ($pkg['shared_users'] ?? 1));
        $addrList = !empty($pkg['use_address_list']) ? trim((string) ($pkg['address_list'] ?? '')) : '';
        $sessSec = ($cat === 'hotspot') ? self::resolveSessionTimeoutSeconds($pkg) : 0;

        $replyAttrs = [];
        if ($rate !== '') {
            $replyAttrs['Mikrotik-Rate-Limit'] = $rate;
        }
        if ($pool !== '') {
            $replyAttrs['Framed-Pool'] = $pool;
        }
        if ($addrList !== '') {
            $replyAttrs['Mikrotik-Address-List'] = $addrList;
        }
        $replyAttrs['Port-Limit'] = (string) $shared;
        $replyAttrs['Acct-Interim-Interval'] = '300';

        if ($sessSec > 0) {
            $replyAttrs['Session-Timeout'] = (string) $sessSec;
        }

        $fupGb = (int) ($pkg['fup_quota_gb'] ?? 0);
        if ($cat === 'hotspot' && $fupGb > 0) {
            $bytes = $fupGb * 1073741824;
            $giga = intdiv($bytes, 4294967296);
            $low = $bytes % 4294967296;
            $replyAttrs['Mikrotik-Total-Limit'] = (string) $low;
            if ($giga > 0) {
                $replyAttrs['Mikrotik-Total-Limit-Gigawords'] = (string) $giga;
            }
        }

        foreach ($replyAttrs as $attr => $val) {
            $this->db->insert('radgroupreply', [
                'groupname' => $grp,
                'attribute' => $attr,
                'op'        => ':=',
                'value'     => $val,
            ]);
        }

        $checkAttrs = [
            'Simultaneous-Use' => (string) $shared,
        ];
        foreach ($checkAttrs as $attr => $val) {
            $this->db->insert('radgroupcheck', [
                'groupname' => $grp,
                'attribute' => $attr,
                'op'        => ':=',
                'value'     => $val,
            ]);
        }

        // Re-ensure active customers on this package point to the updated groupname (except isolated)
        $pkgId = (int) ($pkg['id'] ?? 0);
        if ($pkgId > 0) {
            $custs = $this->db->query(
                "SELECT pppoe_username, status FROM customers WHERE package_id = :pid AND pppoe_username != '' AND status != 'terminated' AND status != 'isolated'",
                [':pid' => $pkgId]
            );
            foreach ($custs as $c) {
                $u = trim((string) $c['pppoe_username']);
                if ($u !== '') {
                    $this->db->execute('DELETE FROM radusergroup WHERE LOWER(username) = LOWER(:u)', [':u' => $u]);
                    $this->db->insert('radusergroup', ['username' => $u, 'groupname' => $grp, 'priority' => 1]);
                }
            }
            if ($cat === 'hotspot') {
                $this->db->execute(
                    "UPDATE vouchers SET profile_name = :grp WHERE package_id = :pid AND status IN ('unused', 'active')",
                    [':grp' => $grp, ':pid' => $pkgId]
                );
                $vRows = $this->db->query(
                    "SELECT code FROM vouchers WHERE package_id = :pid AND status IN ('unused', 'active')",
                    [':pid' => $pkgId]
                );
                foreach ($vRows as $vr) {
                    $vc = trim((string) ($vr['code'] ?? ''));
                    if ($vc !== '') {
                        $this->db->execute('DELETE FROM radusergroup WHERE LOWER(username) = LOWER(:u)', [':u' => $vc]);
                        $this->db->insert('radusergroup', ['username' => $vc, 'groupname' => $grp, 'priority' => 1]);
                    }
                }
            }
        }

        return [
            'groupname' => $grp,
            'active' => true,
            'rate_limit' => $rate,
            'session_timeout' => $sessSec,
            'shared_users' => $shared,
            'radius_reply' => $replyAttrs,
            'radius_check' => $checkAttrs,
        ];
    }

    /**
     * Push real PPP Profile or Hotspot User Profile to live online MikroTik routers via RouterOS API.
     *
     * @return array<string, mixed>
     */
    public function syncPackageToMikroTikRouters(array $pkg, ?int $popScope = null, ?int $onlyRouterId = null, ?string $oldGroupName = null): array
    {
        $grp = self::resolveGroupName($pkg);
        $oldGrp = $oldGroupName !== null ? trim($oldGroupName) : '';
        $cat = (string) ($pkg['category'] ?? 'pppoe');
        $isHotspot = $cat === 'hotspot';
        $rate = BandwidthHelper::buildRateLimitString($pkg);
        $shared = max(1, (int) ($pkg['shared_users'] ?? 1));
        $desiredPool = trim((string) ($pkg['ip_pool'] ?? ''));
        $addrList = !empty($pkg['use_address_list']) ? trim((string) ($pkg['address_list'] ?? '')) : '';
        $sessSec = $isHotspot ? self::resolveSessionTimeoutSeconds($pkg) : 0;
        $sessMt = self::formatMikrotikTimeout($sessSec, (string) ($pkg['session_duration'] ?? ''));

        $where = ["status != 'disabled'"];
        $params = [];
        if ($popScope) {
            $where[] = 'pop_id = :pid';
            $params[':pid'] = $popScope;
        }
        if ($onlyRouterId && $onlyRouterId > 0) {
            $where[] = 'id = :rid';
            $params[':rid'] = $onlyRouterId;
        } else {
            $where[] = 'id IN (SELECT a.router_id FROM (' . self::ROUTER_PACKAGE_ASSIGNMENTS . ') a WHERE a.package_id = :pkg)';
            $params[':pkg'] = (int) ($pkg['id'] ?? 0);
        }
        $routers = $this->db->query('SELECT * FROM routers WHERE ' . implode(' AND ', $where) . ' ORDER BY id ASC', $params);

        $syncedCount = 0;
        $failedCount = 0;
        $skippedCount = 0;
        $results = [];

        foreach ($routers as $r) {
            $rid = (int) $r['id'];
            $rname = (string) ($r['name'] ?? ("Router #{$rid}"));
            $host = trim((string) ($r['host'] ?? ($r['vpn_ip'] ?? '')));
            $port = (int) ($r['api_port'] ?? 8728) ?: 8728;
            $user = trim((string) ($r['username'] ?? ''));
            $pass = (string) ($r['password'] ?? '');

            if ($host === '' || $user === '' || $pass === '') {
                $skippedCount++;
                $results[] = [
                    'router_id' => $rid,
                    'router_name' => $rname,
                    'status' => 'skipped',
                    'message' => 'Host / API credentials belum dilengkapi.',
                ];
                continue;
            }

            $api = new RouterOsApiClient();
            if (!$api->connect($host, $port, $user, $pass, 2.5)) {
                $failedCount++;
                $results[] = [
                    'router_id' => $rid,
                    'router_name' => $rname,
                    'host' => $host,
                    'status' => 'unreachable',
                    'message' => 'RouterOS API tidak terjangkau: ' . $api->getLastError(),
                ];
                continue;
            }

            try {
                // Discover existing IP Pools on the router so remote-address never causes !trap
                $poolsRes = $api->talk('/ip/pool/print');
                $poolNames = [];
                foreach (($poolsRes['rows'] ?? []) as $pr) {
                    if (!empty($pr['name'])) {
                        $poolNames[strtolower((string) $pr['name'])] = (string) $pr['name'];
                    }
                }
                $resolvedPool = '';
                if ($desiredPool !== '' && isset($poolNames[strtolower($desiredPool)])) {
                    $resolvedPool = $poolNames[strtolower($desiredPool)];
                } elseif (!$isHotspot && isset($poolNames['exradiuspool'])) {
                    $resolvedPool = $poolNames['exradiuspool'];
                } elseif (!$isHotspot && isset($poolNames['pool-pppoe'])) {
                    $resolvedPool = $poolNames['pool-pppoe'];
                }

                if ($isHotspot) {
                    $hsPrint = $api->talk('/ip/hotspot/user/profile/print');
                    if (!($hsPrint['ok'] ?? false)) {
                        $skippedCount++;
                        $results[] = [
                            'router_id' => $rid,
                            'router_name' => $rname,
                            'host' => $host,
                            'status' => 'skipped',
                            'message' => 'Menu Hotspot RouterOS tidak tersedia / paket hotspot nonaktif.',
                        ];
                        continue;
                    }

                    $existingRow = null;
                    foreach (($hsPrint['rows'] ?? []) as $row) {
                        $rowName = (string) ($row['name'] ?? '');
                        if ($rowName === $grp || ($oldGrp !== '' && $rowName === $oldGrp)) {
                            $existingRow = $row;
                            break;
                        }
                    }

                    $attrs = [
                        'name'              => $grp,
                        'rate-limit'        => $rate,
                        'shared-users'      => (string) $shared,
                        'session-timeout'   => $sessMt,
                        'keepalive-timeout' => '2m',
                        'status-autorefresh'=> '1m',
                    ];
                    if ($addrList !== '') {
                        $attrs['address-list'] = $addrList;
                    }

                    if ($existingRow && !empty($existingRow['.id'])) {
                        $attrs['.id'] = $existingRow['.id'];
                        $wr = $this->talkAttrs($api, '/ip/hotspot/user/profile/set', $attrs);
                        $action = 'updated';
                    } else {
                        $wr = $this->talkAttrs($api, '/ip/hotspot/user/profile/add', $attrs);
                        $action = 'added';
                    }

                    if ($wr['ok'] ?? false) {
                        $syncedCount++;
                        $results[] = [
                            'router_id' => $rid,
                            'router_name' => $rname,
                            'host' => $host,
                            'status' => 'synced',
                            'type' => 'hotspot_profile',
                            'action' => $action,
                            'profile' => $grp,
                            'rate_limit' => $rate,
                            'session_timeout' => $sessMt,
                            'shared_users' => $shared,
                        ];
                    } else {
                        $failedCount++;
                        $results[] = [
                            'router_id' => $rid,
                            'router_name' => $rname,
                            'host' => $host,
                            'status' => 'error',
                            'message' => 'Gagal sync Hotspot User Profile: ' . ($wr['error'] ?? 'RouterOS trap'),
                        ];
                    }
                } else {
                    $pppPrint = $api->talk('/ppp/profile/print');
                    if (!($pppPrint['ok'] ?? false)) {
                        $failedCount++;
                        $results[] = [
                            'router_id' => $rid,
                            'router_name' => $rname,
                            'host' => $host,
                            'status' => 'error',
                            'message' => 'Gagal membaca /ppp/profile: ' . ($pppPrint['error'] ?? 'RouterOS trap'),
                        ];
                        continue;
                    }

                    $existingRow = null;
                    foreach (($pppPrint['rows'] ?? []) as $row) {
                        $rowName = (string) ($row['name'] ?? '');
                        if ($rowName === $grp || ($oldGrp !== '' && $rowName === $oldGrp)) {
                            $existingRow = $row;
                            break;
                        }
                    }

                    $attrs = [
                        'name'       => $grp,
                        'rate-limit' => $rate,
                        'only-one'   => $shared <= 1 ? 'yes' : 'no',
                        'comment'    => mb_substr("EXRadius: {$pkg['name']} ({$pkg['code']})", 0, 80),
                    ];
                    if ($resolvedPool !== '') {
                        $attrs['remote-address'] = $resolvedPool;
                        if ($resolvedPool === 'EXRADIUSPOOL' && (!$existingRow || empty($existingRow['local-address']))) {
                            $attrs['local-address'] = '10.200.192.1';
                        }
                    }
                    if ($addrList !== '') {
                        $attrs['address-list'] = $addrList;
                    }

                    if ($existingRow && !empty($existingRow['.id'])) {
                        $attrs['.id'] = $existingRow['.id'];
                        $wr = $this->talkAttrs($api, '/ppp/profile/set', $attrs);
                        $action = 'updated';
                    } else {
                        $wr = $this->talkAttrs($api, '/ppp/profile/add', $attrs);
                        $action = 'added';
                    }

                    if ($wr['ok'] ?? false) {
                        $syncedCount++;
                        $results[] = [
                            'router_id' => $rid,
                            'router_name' => $rname,
                            'host' => $host,
                            'status' => 'synced',
                            'type' => 'ppp_profile',
                            'action' => $action,
                            'profile' => $grp,
                            'rate_limit' => $rate,
                            'pool' => $resolvedPool ?: '-',
                        ];
                    } else {
                        $failedCount++;
                        $results[] = [
                            'router_id' => $rid,
                            'router_name' => $rname,
                            'host' => $host,
                            'status' => 'error',
                            'message' => 'Gagal sync PPP Profile: ' . ($wr['error'] ?? 'RouterOS trap'),
                        ];
                    }
                }
            } finally {
                $api->disconnect();
            }
        }

        return [
            'profile' => $grp,
            'rate_limit' => $rate,
            'routers_total' => count($routers),
            'synced_count' => $syncedCount,
            'failed_count' => $failedCount,
            'skipped_count' => $skippedCount,
            'router_results' => $results,
        ];
    }

    public function syncPackageReal(array $pkg, ?int $popScope = null, ?int $routerId = null, ?string $oldGroupName = null, bool $pushToRouters = true): array
    {
        $radiusRes = $this->syncPackageToRadius($pkg, $oldGroupName);
        $routerRes = $pushToRouters && ((int) ($pkg['is_active'] ?? 1) === 1)
            ? $this->syncPackageToMikroTikRouters($pkg, $popScope, $routerId, $oldGroupName)
            : [
                'profile' => $radiusRes['groupname'],
                'rate_limit' => $radiusRes['rate_limit'] ?? '',
                'routers_total' => 0,
                'synced_count' => 0,
                'failed_count' => 0,
                'skipped_count' => 0,
                'router_results' => [],
            ];

        return [
            'package_id' => (int) ($pkg['id'] ?? 0),
            'package_name' => (string) ($pkg['name'] ?? ''),
            'radius' => $radiusRes,
            'mikrotik' => $routerRes,
        ];
    }

    public function syncAllPackages(?int $popScope = null, bool $pushToRouters = true): array
    {
        $pkgs = $this->db->query('SELECT * FROM packages ORDER BY is_active DESC, id ASC');
        $radiusCount = 0;
        $routerSyncTotal = 0;
        $routerFailTotal = 0;
        $details = [];

        foreach ($pkgs as $p) {
            $res = $this->syncPackageReal($p, $popScope, null, null, $pushToRouters);
            $radiusCount++;
            $routerSyncTotal += (int) ($res['mikrotik']['synced_count'] ?? 0);
            $routerFailTotal += (int) ($res['mikrotik']['failed_count'] ?? 0);
            $details[] = [
                'id' => (int) $p['id'],
                'name' => (string) $p['name'],
                'category' => (string) $p['category'],
                'groupname' => $res['radius']['groupname'],
                'synced_routers' => (int) ($res['mikrotik']['synced_count'] ?? 0),
                'failed_routers' => (int) ($res['mikrotik']['failed_count'] ?? 0),
            ];
        }

        return [
            'packages_count' => $radiusCount,
            'router_profiles_synced' => $routerSyncTotal,
            'router_profiles_failed' => $routerFailTotal,
            'details' => $details,
        ];
    }

    /**
     * @param array<string, string|int> $attrs
     * @return array<string, mixed>
     */
    private function talkAttrs(RouterOsApiClient $api, string $command, array $attrs): array
    {
        $words = [];
        foreach ($attrs as $k => $v) {
            $words[] = '=' . $k . '=' . (string) $v;
        }
        return $api->talk($command, $words);
    }

    public function removePackageFromRadius(array $pkg): void
    {
        $grp = self::resolveGroupName($pkg);
        $this->db->execute('DELETE FROM radgroupreply WHERE groupname = :g', [':g' => $grp]);
        $this->db->execute('DELETE FROM radgroupcheck WHERE groupname = :g', [':g' => $grp]);
    }
}
