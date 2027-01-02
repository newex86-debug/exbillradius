<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

/**
 * Router MikroTik Inventory, Area Coverage, PIC, Auto-Mirror Backup & Failover Service
 */
class RouterManagementService
{
    private Database $db;
    private Auth $auth;
    private RadiusService $radius;

    public function __construct(Database $db, Auth $auth, RadiusService $radius)
    {
        $this->db = $db;
        $this->auth = $auth;
        $this->radius = $radius;
    }

    public function getOverview(?int $popScope = null): array
    {
        $pArg = $popScope ? [':pid' => $popScope] : [];
        $routers = $this->db->query(
            "SELECT r.*, p.code AS pop_code, p.name AS pop_name, a.name AS linked_area_name,
                    n.id AS nas_id, n.secret AS nas_secret, n.coa_port,
                    (SELECT COUNT(*) FROM customers c WHERE c.router_id = r.id AND c.status != 'terminated') AS customer_count,
                    (SELECT COUNT(*) FROM odp_nodes o WHERE o.pop_id = r.pop_id AND (LOWER(TRIM(COALESCE(o.area,''))) = LOWER(TRIM(COALESCE(NULLIF(r.area_name,''), a.name,''))) OR COALESCE(r.area_name,'') = '')) AS odp_count
             FROM routers r
             LEFT JOIN pops p ON p.id = r.pop_id
             LEFT JOIN areas a ON a.id = r.area_id
             LEFT JOIN nas n ON n.router_id = r.id
             " . ($popScope ? 'WHERE r.pop_id = :pid' : '') . '
             ORDER BY r.id DESC',
            $pArg
        );

        $online = 0;
        $offline = 0;
        $coveredAreas = [];
        foreach ($routers as &$r) {
            if (strtolower((string) ($r['status'] ?? 'online')) === 'online') {
                $online++;
            } else {
                $offline++;
            }
            $areaDisp = trim((string) ($r['area_name'] ?: $r['linked_area_name'] ?: $r['location'] ?: ''));
            $r['area_display'] = $areaDisp;
            if ($areaDisp !== '') $coveredAreas[strtolower($areaDisp)] = true;
            $r['ros_version'] = MikroTikScriptService::normalizeVersionKey($r['ros_version'] ?? 'auto', 'auto');
            $r['ros_label'] = MikroTikScriptService::labelFor($r['ros_version']);
            $det = MikroTikScriptService::detectMetaFromNote((string) ($r['last_status_note'] ?? ''));
            $r['detected_ros_raw'] = $det['raw'] ?? null;
            $r['detected_ros_key'] = $det['key'] ?? null;
            $r['detected_ros_short'] = $det['short'] ?? null;
            if (empty($r['last_status_note'])) {
                $r['last_status_note'] = ($r['status'] ?? 'offline') === 'online'
                    ? 'RouterOS API terhubung.'
                    : 'Belum terhubung — periksa koneksi/kredensial RouterOS API.';
            }
        }
        unset($r);

        $areas = $this->db->query(
            'SELECT id, code, name, pop_id FROM areas WHERE is_active = 1' . ($popScope ? ' AND (pop_id = :pid OR pop_id IS NULL)' : '') . ' ORDER BY name ASC',
            $pArg
        );
        $employees = $this->db->query(
            "SELECT id, full_name, position, department FROM employees WHERE status = 'active'" . ($popScope ? ' AND (pop_id = :pid OR pop_id IS NULL)' : '') . ' ORDER BY full_name ASC',
            $pArg
        );

        return [
            'summary' => [
                'total_routers' => count($routers),
                'online_routers' => $online,
                'offline_routers' => $offline,
                'covered_areas' => count($coveredAreas),
                'total_areas' => count($areas),
            ],
            'items' => $routers,
            'areas' => $areas,
            'employees' => $employees,
            'ros_versions' => MikroTikScriptService::versionCatalog(),
            'multi_wan_modes' => MikroTikScriptService::multiWanCatalog(),
        ];
    }

    public function listLightResources(?int $popScope = null): array
    {
        return $this->db->query(
            'SELECT id, name, host, vpn_ip, connection_type, pop_id, status, area_name FROM routers'
            . ($popScope ? ' WHERE pop_id = :pid' : '') . ' ORDER BY name ASC',
            $popScope ? [':pid' => $popScope] : []
        );
    }

    public function saveRouter(array $in, array $actor, ?int $popScope = null): array
    {
        $id = isset($in['id']) && (int) $in['id'] > 0 ? (int) $in['id'] : null;
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('Nama Router wajib diisi.');
        }

        $rawConn = (string) ($in['connection_type'] ?? 'public_ip');
        $connType = in_array($rawConn, ['public_ip', 'vpn'], true) ? $rawConn : 'public_ip';
        $rawVpnType = (string) ($in['vpn_type'] ?? 'sstp');
        $vpnType = $connType === 'vpn'
            ? (in_array($rawVpnType, ['openvpn', 'wireguard', 'sstp', 'l2tp'], true) ? $rawVpnType : 'sstp')
            : '';

        $existing = $id ? $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => $id]) : null;
        $vpnAuto = ($connType === 'vpn') && (!empty($in['vpn_ip_auto']) || trim((string) ($in['vpn_ip'] ?? ($in['host'] ?? ''))) === '');

        if ($connType === 'vpn') {
            $curVpnIp = ($existing && !empty($existing['vpn_ip'])) ? (string) $existing['vpn_ip'] : '';
            $isLegacy = str_starts_with($curVpnIp, '10.9.0.') || str_starts_with($curVpnIp, '10.88.0.');
            $isWrongSubnet = $curVpnIp !== '' && (
                ($vpnType === 'wireguard' && !str_starts_with($curVpnIp, '10.218.40.'))
                || ($vpnType !== 'wireguard' && !str_starts_with($curVpnIp, '10.218.42.'))
            );
            $vpnIp = $vpnAuto
                ? (($curVpnIp !== '' && !$isLegacy && !$isWrongSubnet) ? $curVpnIp : $this->radius->allocateNextVpnIp(null, $id, $vpnType))
                : trim((string) ($in['vpn_ip'] ?? ($in['host'] ?? '')));
            if (!filter_var($vpnIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                throw new \InvalidArgumentException('IP VPN Router tidak valid.');
            }
            $host = $vpnIp;
            $publicIp = '';
        } else {
            $publicIp = trim((string) ($in['public_ip'] ?? ($in['host'] ?? '')));
            if (!filter_var($publicIp, FILTER_VALIDATE_IP) && !filter_var($publicIp, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                throw new \InvalidArgumentException('IP Sumber NAS / Host MikroTik wajib diisi dengan benar.');
            }
            $host = $publicIp;
            $vpnIp = '';
        }

        $popId = $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : 1);
        $areaId = !empty($in['area_id']) ? (int) $in['area_id'] : null;
        $areaName = '';
        if ($areaId) {
            $ar = $this->db->queryOne('SELECT name FROM areas WHERE id = :id', [':id' => $areaId]);
            $areaName = $ar ? (string) $ar['name'] : '';
        }

        $picEmpId = !empty($in['pic_employee_id']) ? (int) $in['pic_employee_id'] : null;
        $picName = trim((string) ($in['pic_name'] ?? ''));
        $picRole = trim((string) ($in['pic_role'] ?? 'Admin'));
        if ($picEmpId) {
            $emp = $this->db->queryOne('SELECT full_name, position FROM employees WHERE id = :id', [':id' => $picEmpId]);
            if ($emp) {
                $picName = (string) $emp['full_name'];
                $picRole = (string) ($emp['position'] ?: 'Teknisi/PIC');
            }
        }

        $rosVer = MikroTikScriptService::normalizeVersionKey($in['ros_version'] ?? 'auto', 'auto');
        $rawWan = (string) ($in['wan_mode'] ?? 'single');
        $wanMode = isset(MikroTikScriptService::MULTI_WAN_MODES[$rawWan]) ? $rawWan : 'single';
        $now = date('Y-m-d H:i:s');

        $vpnAccount = ($connType === 'vpn' && in_array($vpnType, ['sstp', 'openvpn', 'l2tp'], true))
            ? (($existing && !empty($existing['vpn_account'])) ? (string) $existing['vpn_account'] : ('exr-' . bin2hex(random_bytes(8))))
            : null;

        $data = [
            'name' => $name,
            'host' => $host,
            'api_port' => max(1, min(65535, (int) ($in['api_port'] ?? 8728))),
            'winbox_port' => max(1, min(65535, (int) ($in['winbox_port'] ?? 8291))),
            'username' => trim((string) ($in['username'] ?? '')) ?: 'exradius_api',
            'password' => trim((string) ($in['password'] ?? '')) ?: ($existing['password'] ?? 'exradius123'),
            'location' => $areaName !== '' ? $areaName : ($existing['location'] ?? 'POP #' . $popId),
            'pop_id' => $popId,
            'connection_type' => $connType,
            'vpn_type' => $vpnType,
            'vpn_ip' => $vpnIp ?: null,
            'vpn_ip_auto' => $vpnAuto ? 1 : 0,
            'vpn_account' => $vpnAccount,
            'public_ip' => $publicIp ?: null,
            'ros_version' => $rosVer,
            'wan_mode' => $wanMode,
            'wan_gw_1' => trim((string) ($in['wan_gw_1'] ?? '')),
            'wan_gw_2' => trim((string) ($in['wan_gw_2'] ?? '')),
            'wan_gw_3' => trim((string) ($in['wan_gw_3'] ?? '')),
            'area_id' => $areaId,
            'area_name' => $areaName,
            'noc_monitor_source' => in_array((string) ($in['noc_monitor_source'] ?? 'mikrotik_api'), ['mikrotik_api', 'snmp_v3'], true) ? (string) ($in['noc_monitor_source'] ?? 'mikrotik_api') : 'mikrotik_api',
            'pic_employee_id' => $picEmpId,
            'pic_name' => $picName,
            'pic_role' => $picRole,
            'auto_mirror_backup' => !empty($in['auto_mirror_backup']) ? 1 : 0,
            'mode' => 'live',
            'status' => $existing['status'] ?? 'offline',
            'last_sync' => $now,
        ];

        if ($id && $existing) {
            $this->db->update('routers', $data, 'id = :id', [':id' => $id]);
        } else {
            \App\Core\TenantContext::checkQuota($this->db, 'routers', 1);
            $data['last_status_note'] = 'Menunggu verifikasi koneksi RouterOS API.';
            $data['created_at'] = $now;
            $id = $this->db->insert('routers', $data);
        }

        $saved = $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => $id]);
        $nasId = $this->radius->syncNasFromRouter($saved, !empty($in['nas_secret']) ? trim((string) $in['nas_secret']) : null, isset($in['coa_port']) ? (int) $in['coa_port'] : null);
        return ['id' => $id, 'nas_id' => $nasId, 'router' => $saved];
    }

    public function deleteRouter(int $id, array $actor): void
    {
        $used = (int) ($this->db->queryOne("SELECT COUNT(*) AS c FROM customers WHERE router_id = :id AND status != 'terminated'", [':id' => $id])['c'] ?? 0);
        if ($used > 0) {
            throw new \RuntimeException("Router masih dipakai oleh {$used} pelanggan aktif. Pindahkan pelanggan terlebih dahulu.");
        }
        $this->db->execute('DELETE FROM nas WHERE router_id = :id', [':id' => $id]);
        $this->db->execute('DELETE FROM routers WHERE id = :id', [':id' => $id]);
        $this->radius->markPendingReload(true);
    }

    public function testRouter(int $id): array
    {
        $r = $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => $id]);
        if (!$r) {
            throw new \RuntimeException('Router tidak ditemukan.');
        }

        $host = (string) ($r['host'] ?? '');
        $port = (int) ($r['api_port'] ?: 8728);
        $user = trim((string) ($r['username'] ?? ''));
        $pass = (string) ($r['password'] ?? '');

        $api = new RouterOsApiClient();
        $ok = false;
        $lat = 0.0;
        $telemetry = null;

        if ($user !== '' && $pass !== '') {
            if ($api->connect($host, $port, $user, $pass, 2.5)) {
                $ok = true;
                $telemetry = $api->fetchTelemetry();
                $lat = (float) ($telemetry['latency_ms'] ?: $api->getLatencyMs());
                $api->disconnect();
                $ver = $telemetry['version'] !== '' ? " • ROS {$telemetry['version']}" : '';
                $note = "RouterOS API terautentikasi ({$lat} ms{$ver}, CPU {$telemetry['cpu_load']}%, {$telemetry['active_sessions']} sesi aktif).";
            } else {
                $lat = $api->getLatencyMs();
                $note = $api->getLastError() ?: "Gagal terhubung ke API {$host}:{$port}.";
            }
        } else {
            $t0 = microtime(true);
            $fp = @fsockopen($host, $port, $en, $es, 2.0);
            $lat = round((microtime(true) - $t0) * 1000, 1);
            if (is_resource($fp)) {
                fclose($fp);
                $ok = true;
                $note = "Port API {$host}:{$port} terbuka ({$lat} ms); kredensial API belum diisi.";
            } else {
                $note = "Gagal terhubung ke API {$host}:{$port} (" . ($es ?: "Errno {$en}") . ').';
            }
        }

        $st = $ok ? 'online' : 'offline';
        $upd = [
            'status' => $st,
            'mode' => 'live',
            'last_status_note' => $note,
            'last_latency_ms' => $lat,
            'last_sync' => date('Y-m-d H:i:s'),
        ];
        if (is_array($telemetry)) {
            $upd['cpu_load'] = $telemetry['cpu_load'];
            $upd['ram_usage'] = $telemetry['ram_usage'];
            if ($telemetry['uptime'] !== '') {
                $upd['uptime'] = $telemetry['uptime'];
            }
            $upd['active_sessions'] = $telemetry['active_sessions'];
        }
        $this->db->update('routers', $upd, 'id = :id', [':id' => $id]);
        $this->db->execute("UPDATE nas SET status = :s, mode = 'live' WHERE router_id = :rid", [':s' => $st, ':rid' => $id]);
        return [
            'id' => $id,
            'status' => $st,
            'latency_ms' => $lat,
            'telemetry' => $telemetry,
            'message' => "{$r['name']}: {$note}",
        ];
    }

    public function testAllRouters(?int $popScope = null): array
    {
        $rows = $this->db->query('SELECT id FROM routers' . ($popScope ? ' WHERE pop_id = :pid' : ''), $popScope ? [':pid' => $popScope] : []);
        $okCnt = 0;
        foreach ($rows as $r) {
            $res = $this->testRouter((int) $r['id']);
            if ($res['status'] === 'online') $okCnt++;
        }
        return ['tested' => count($rows), 'online' => $okCnt, 'offline' => count($rows) - $okCnt];
    }

    public function syncBackupSecrets(int $id, array $actor): array
    {
        $r = $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => $id]);
        if (!$r) throw new \RuntimeException('Router tidak ditemukan.');

        $custRows = $this->db->query(
            "SELECT c.pppoe_username, c.pppoe_password, p.mikrotik_profile, p.code AS pkg_code
             FROM customers c LEFT JOIN packages p ON p.id = c.package_id
             WHERE c.router_id = :id AND c.status = 'active' AND c.pppoe_username != ''",
            [':id' => $id]
        );
        $vcrRows = $this->db->query(
            "SELECT v.code, v.password, v.profile_name, p.mikrotik_profile, p.code AS pkg_code
             FROM vouchers v LEFT JOIN packages p ON p.id = v.package_id
             WHERE v.router_id = :id AND v.status IN ('unused','active')",
            [':id' => $id]
        );

        $pppSecrets = [];
        foreach ($custRows as $c) {
            $pppSecrets[] = [
                'username' => (string) $c['pppoe_username'],
                'password' => (string) ($c['pppoe_password'] ?? ''),
                'profile' => (string) ($c['mikrotik_profile'] ?: ($c['pkg_code'] ?: 'default')),
            ];
        }
        $hsUsers = [];
        foreach ($vcrRows as $v) {
            $hsUsers[] = [
                'username' => (string) $v['code'],
                'password' => (string) (($v['password'] ?? '') !== '' ? $v['password'] : $v['code']),
                'profile' => (string) ($v['profile_name'] ?: ($v['mikrotik_profile'] ?: ($v['pkg_code'] ?: 'default'))),
            ];
        }

        $api = new RouterOsApiClient();
        if (!$api->connect((string) $r['host'], (int) ($r['api_port'] ?: 8728), (string) ($r['username'] ?? ''), (string) ($r['password'] ?? ''), 3.0)) {
            throw new \RuntimeException("Gagal terhubung ke RouterOS API {$r['name']} ({$r['host']}:{$r['api_port']}): " . $api->getLastError());
        }
        $syncRes = $api->syncMirrorSecrets($pppSecrets, $hsUsers);
        $api->disconnect();

        $total = (int) $syncRes['total'];
        $now = date('Y-m-d H:i:s');
        $this->db->update('routers', ['backup_synced_count' => $total, 'backup_last_sync' => $now], 'id = :id', [':id' => $id]);
        return [
            'id' => $id,
            'synced_count' => $total,
            'ppp_synced' => $syncRes['ppp_synced'],
            'hotspot_synced' => $syncRes['hotspot_synced'],
            'last_sync' => $now,
            'message' => "Mirror backup {$total} secret standby ({$syncRes['ppp_synced']} PPPoE + {$syncRes['hotspot_synced']} Hotspot) berhasil dikirim ke {$r['name']}.",
        ];
    }

    public function toggleLocalFailover(int $id, array $actor): array
    {
        $r = $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => $id]);
        if (!$r) throw new \RuntimeException('Router tidak ditemukan.');
        $next = !empty($r['local_failover_active']) ? 0 : 1;

        $api = new RouterOsApiClient();
        if (!$api->connect((string) $r['host'], (int) ($r['api_port'] ?: 8728), (string) ($r['username'] ?? ''), (string) ($r['password'] ?? ''), 3.0)) {
            throw new \RuntimeException("Gagal mengubah Failover Lokal pada {$r['name']} ({$r['host']}:{$r['api_port']}): " . $api->getLastError());
        }
        $togRes = $api->setLocalFailover($next === 1);
        $api->disconnect();

        $this->db->update('routers', ['local_failover_active' => $next], 'id = :id', [':id' => $id]);
        return [
            'id' => $id,
            'local_failover_active' => $next,
            'toggled' => $togRes,
            'message' => $next
                ? "Mode Failover Secret Lokal pada {$r['name']} DIAKTIFKAN ({$togRes['ppp_toggled']} PPPoE + {$togRes['hotspot_toggled']} Hotspot aktif)."
                : "Mode Failover Lokal pada {$r['name']} DINONAKTIFKAN (kembali ke EXRadius RADIUS AAA).",
        ];
    }

    public function toggleAutoFailover(int $id, array $actor): array
    {
        $r = $this->db->queryOne('SELECT id, name, auto_failover FROM routers WHERE id = :id', [':id' => $id]);
        if (!$r) throw new \RuntimeException('Router tidak ditemukan.');
        $next = !empty($r['auto_failover']) ? 0 : 1;
        $this->db->update('routers', ['auto_failover' => $next], 'id = :id', [':id' => $id]);
        return [
            'id' => $id,
            'auto_failover' => $next,
            'message' => "Auto-Failover {$r['name']} " . ($next ? 'diaktifkan.' : 'dimatikan.'),
        ];
    }
}
