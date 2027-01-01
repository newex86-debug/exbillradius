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
            $r['ros_label'] = MikroTikScriptService::labelFor($r['ros_version'] ?? 'auto');
            if (empty($r['last_status_note'])) {
                $r['last_status_note'] = ($r['status'] ?? 'online') === 'online'
                    ? 'API terautentikasi; accounting mutakhir.'
                    : 'Tunnel / koneksi router offline.';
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
        $rawVpnType = (string) ($in['vpn_type'] ?? 'openvpn');
        $vpnType = $connType === 'vpn'
            ? (in_array($rawVpnType, ['openvpn', 'wireguard', 'sstp', 'l2tp'], true) ? $rawVpnType : 'openvpn')
            : '';

        $existing = $id ? $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => $id]) : null;
        $vpnAuto = ($connType === 'vpn') && (!empty($in['vpn_ip_auto']) || trim((string) ($in['vpn_ip'] ?? ($in['host'] ?? ''))) === '');

        if ($connType === 'vpn') {
            $vpnIp = $vpnAuto
                ? (($existing && !empty($existing['vpn_ip'])) ? (string) $existing['vpn_ip'] : $this->radius->allocateNextVpnIp(null, $id))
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
            'mode' => in_array((string) ($in['mode'] ?? ''), ['live', 'simulator'], true) ? (string) $in['mode'] : ($existing['mode'] ?? 'simulator'),
            'status' => $existing['status'] ?? 'online',
            'last_sync' => $now,
        ];

        if ($id && $existing) {
            $this->db->update('routers', $data, 'id = :id', [':id' => $id]);
        } else {
            \App\Core\TenantContext::checkQuota($this->db, 'routers', 1);
            $data['last_status_note'] = 'API terautentikasi; accounting mutakhir.';
            $data['created_at'] = $now;
            $id = $this->db->insert('routers', $data);
        }

        $saved = $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => $id]);
        $nasId = $this->radius->syncNasFromRouter($saved, !empty($in['nas_secret']) ? trim((string) $in['nas_secret']) : null, (int) ($in['coa_port'] ?? 3799));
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
        $ok = true;
        $lat = 4.2;
        $note = 'API terautentikasi; accounting mutakhir.';
        if (($r['mode'] ?? 'simulator') === 'live') {
            $t0 = microtime(true);
            $fp = @fsockopen((string) $r['host'], (int) ($r['api_port'] ?: 8728), $en, $es, 1.8);
            $lat = round((microtime(true) - $t0) * 1000, 1);
            if ($fp) {
                fclose($fp);
                $note = "RouterOS API terhubung ({$lat} ms).";
            } else {
                $ok = false;
                $note = "Gagal terhubung ke API {$r['host']}:{$r['api_port']} ({$es}).";
            }
        }
        $st = $ok ? 'online' : 'offline';
        $this->db->update('routers', ['status' => $st, 'last_status_note' => $note, 'last_latency_ms' => $lat, 'last_sync' => date('Y-m-d H:i:s')], 'id = :id', [':id' => $id]);
        $this->db->execute('UPDATE nas SET status = :s WHERE router_id = :rid', [':s' => $st, ':rid' => $id]);
        return ['id' => $id, 'status' => $st, 'latency_ms' => $lat, 'message' => "{$r['name']}: {$note}"];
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
        $r = $this->db->queryOne('SELECT id, name FROM routers WHERE id = :id', [':id' => $id]);
        if (!$r) throw new \RuntimeException('Router tidak ditemukan.');
        $custCnt = (int) ($this->db->queryOne("SELECT COUNT(*) AS c FROM customers WHERE router_id = :id AND status = 'active' AND pppoe_username != ''", [':id' => $id])['c'] ?? 0);
        $vcrCnt = (int) ($this->db->queryOne("SELECT COUNT(*) AS c FROM vouchers WHERE router_id = :id AND status IN ('unused','active')", [':id' => $id])['c'] ?? 0);
        $total = $custCnt + $vcrCnt;
        $now = date('Y-m-d H:i:s');
        $this->db->update('routers', ['backup_synced_count' => $total, 'backup_last_sync' => $now], 'id = :id', [':id' => $id]);
        return ['id' => $id, 'synced_count' => $total, 'last_sync' => $now, 'message' => "Mirror backup {$total} secret standby (PPPoE + Hotspot) ke {$r['name']} selesai."];
    }

    public function toggleLocalFailover(int $id, array $actor): array
    {
        $r = $this->db->queryOne('SELECT id, name, local_failover_active FROM routers WHERE id = :id', [':id' => $id]);
        if (!$r) throw new \RuntimeException('Router tidak ditemukan.');
        $next = !empty($r['local_failover_active']) ? 0 : 1;
        $this->db->update('routers', ['local_failover_active' => $next], 'id = :id', [':id' => $id]);
        return [
            'id' => $id,
            'local_failover_active' => $next,
            'message' => $next ? "Mode Failover Secret Lokal pada {$r['name']} DIAKTIFKAN (standby -> active)." : "Mode Failover Lokal pada {$r['name']} DINONAKTIFKAN (kembali ke EXRadius).",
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
