<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;
use App\Services\RadiusService;

class RadiusController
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

    public function overview(?int $popScope = null): never
    {
        Response::ok($this->radius->getOverview($popScope));
    }

    public function syncAll(array $actor, ?int $popScope = null): never
    {
        $res = $this->radius->syncAll($popScope);
        $this->auth->audit(
            (int) $actor['id'],
            (string) $actor['full_name'],
            'EXRADIUS_SYNC_ALL',
            "Sinkronisasi EXRadius: {$res['nas_synced']} NAS, {$res['groups_synced']} Profile, {$res['users_synced']} User PPPoE, {$res['vouchers_synced']} Voucher"
        );
        Response::ok($res, "Sync EXRadius selesai ({$res['users_synced']} User & {$res['vouchers_synced']} Voucher tersinkron).");
    }

    public function applyNas(array $actor, ?int $popScope = null): never
    {
        try {
            $res = $this->radius->validateAndApplyNas($actor, $popScope);
            $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'EXRADIUS_APPLY_NAS', $res['message']);
            Response::ok($res, $res['message']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function saveNas(array $actor, ?int $popScope = null): never
    {
        try {
            $res = $this->radius->saveNas(Response::input(), $actor, $popScope);
            $nas = $res['nas'] ?? [];
            $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'EXRADIUS_NAS_SAVE', "Simpan NAS {$nas['shortname']} ({$nas['nasname']})", 'nas', (int) ($res['id'] ?? 0));
            Response::ok($res, "Klien NAS '{$nas['shortname']}' ({$nas['nasname']}) tersimpan & script RouterOS siap.");
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 409);
        }
    }

    public function deleteNas(int $id, array $actor): never
    {
        $n = $this->db->queryOne('SELECT shortname, nasname FROM nas WHERE id = :id', [':id' => $id]);
        if (!$n) Response::error('Klien NAS tidak ditemukan.', 404);
        $this->db->execute('DELETE FROM nas WHERE id = :id', [':id' => $id]);
        $this->radius->markPendingReload(true);
        $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'EXRADIUS_NAS_DEL', "Hapus NAS {$n['shortname']} ({$n['nasname']})", 'nas', $id);
        Response::ok(null, "Klien NAS '{$n['shortname']}' berhasil dihapus.");
    }

    public function testNas(int $id, array $actor): never
    {
        try {
            $res = $this->radius->testNasConnection($id);
            $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'EXRADIUS_NAS_TEST', $res['message'], 'nas', $id);
            Response::ok($res, $res['message']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function testAllNas(array $actor, ?int $popScope = null): never
    {
        $rows = $this->db->query('SELECT id FROM nas' . ($popScope ? ' WHERE pop_id = :pid' : ''), $popScope ? [':pid' => $popScope] : []);
        $ok = 0;
        foreach ($rows as $n) {
            $res = $this->radius->testNasConnection((int) $n['id']);
            if ($res['status'] === 'online') $ok++;
        }
        Response::ok(['tested' => count($rows), 'online' => $ok, 'offline' => count($rows) - $ok], "Cek koneksi selesai: {$ok}/" . count($rows) . ' NAS Online.');
    }

    public function scriptPreview(): never
    {
        $in = Response::input();
        $nasId = (int) ($in['nas_id'] ?? ($_GET['nas_id'] ?? 0));
        $routerId = (int) ($in['router_id'] ?? ($_GET['router_id'] ?? 0));

        $row = null;
        if ($nasId > 0) {
            $row = $this->db->queryOne(
                'SELECT n.*, r.name AS router_name, r.host AS router_host, r.api_port, r.username AS api_username, r.password AS api_password, r.connection_type AS router_connection_type, r.vpn_type AS router_vpn_type, r.vpn_ip AS router_vpn_ip, r.last_status_note FROM nas n LEFT JOIN routers r ON r.id = n.router_id WHERE n.id = :id',
                [':id' => $nasId]
            );
        } elseif ($routerId > 0) {
            $row = $this->db->queryOne(
                'SELECT r.*, r.id AS router_id, n.id AS nas_id, n.nasname, n.shortname, n.secret, n.coa_port FROM routers r LEFT JOIN nas n ON n.router_id = r.id WHERE r.id = :id',
                [':id' => $routerId]
            );
        }
        if (!$row) {
            $row = $this->db->queryOne('SELECT n.*, r.name AS router_name, r.host AS router_host, r.api_port, r.username AS api_username, r.password AS api_password, r.connection_type AS router_connection_type, r.vpn_type AS router_vpn_type, r.vpn_ip AS router_vpn_ip, r.last_status_note FROM nas n LEFT JOIN routers r ON r.id = n.router_id ORDER BY n.id ASC LIMIT 1') ?: [];
        }

        // Persist user's Multi-WAN or ROS selection cleanly when explicitly saving script preferences
        if (!empty($in['persist']) && !empty($row['id']) && $nasId > 0) {
            $normRos = \App\Services\MikroTikScriptService::normalizeVersionKey((string) ($in['ros_version'] ?? ($row['ros_version'] ?? 'auto')), 'auto');
            $this->db->update('nas', [
                'ros_version' => $normRos,
                'wan_mode' => (string) ($in['wan_mode'] ?? ($row['wan_mode'] ?? 'single')),
                'wan_gw_1' => trim((string) ($in['wan_gw_1'] ?? '')),
                'wan_gw_2' => trim((string) ($in['wan_gw_2'] ?? '')),
                'wan_gw_3' => trim((string) ($in['wan_gw_3'] ?? '')),
            ], 'id = :id', [':id' => $nasId]);
            if (!empty($row['router_id'])) {
                $this->db->update('routers', ['ros_version' => $normRos], 'id = :rid', [':rid' => (int) $row['router_id']]);
            }
        }

        $opts = [
            'ros_version' => $in['ros_version'] ?? ($_GET['ros_version'] ?? ($row['ros_version'] ?? 'auto')),
            'wan_mode' => $in['wan_mode'] ?? ($_GET['wan_mode'] ?? ($row['wan_mode'] ?? 'single')),
            'wan_gw_1' => $in['wan_gw_1'] ?? ($_GET['wan_gw_1'] ?? ($row['wan_gw_1'] ?? '')),
            'wan_gw_2' => $in['wan_gw_2'] ?? ($_GET['wan_gw_2'] ?? ($row['wan_gw_2'] ?? '')),
            'wan_gw_3' => $in['wan_gw_3'] ?? ($_GET['wan_gw_3'] ?? ($row['wan_gw_3'] ?? '')),
            'vps_ip' => $in['vps_ip'] ?? ($_GET['vps_ip'] ?? ''),
            'snippet_mode' => $in['snippet_mode'] ?? ($_GET['snippet_mode'] ?? 'full'),
            'snmp_enabled' => !isset($in['snmp_enabled']) ? (!isset($_GET['snmp_enabled']) || !empty($_GET['snmp_enabled'])) : !empty($in['snmp_enabled']),
            'snmp_interface' => trim((string) ($in['snmp_interface'] ?? ($_GET['snmp_interface'] ?? ''))),
            'force' => !empty($in['force']) || !empty($_GET['force']),
        ];
        Response::ok($this->radius->buildScriptForNas($row, $opts));
    }

    public function scriptDownload(): never
    {
        $nasId = (int) ($_GET['nas_id'] ?? 0);
        $row = $nasId > 0
            ? ($this->db->queryOne('SELECT n.*, r.name AS router_name, r.host AS router_host, r.api_port, r.username AS api_username, r.password AS api_password, r.connection_type AS router_connection_type, r.vpn_type AS router_vpn_type, r.vpn_ip AS router_vpn_ip, r.last_status_note FROM nas n LEFT JOIN routers r ON r.id = n.router_id WHERE n.id = :id', [':id' => $nasId]) ?: [])
            : ($this->db->queryOne('SELECT n.*, r.name AS router_name, r.host AS router_host, r.api_port, r.username AS api_username, r.password AS api_password, r.connection_type AS router_connection_type, r.vpn_type AS router_vpn_type, r.vpn_ip AS router_vpn_ip, r.last_status_note FROM nas n LEFT JOIN routers r ON r.id = n.router_id ORDER BY n.id ASC LIMIT 1') ?: []);

        $opts = [
            'ros_version' => $_GET['ros_version'] ?? ($row['ros_version'] ?? 'auto'),
            'wan_mode' => $_GET['wan_mode'] ?? ($row['wan_mode'] ?? 'single'),
            'wan_gw_1' => $_GET['wan_gw_1'] ?? ($row['wan_gw_1'] ?? ''),
            'wan_gw_2' => $_GET['wan_gw_2'] ?? ($row['wan_gw_2'] ?? ''),
            'wan_gw_3' => $_GET['wan_gw_3'] ?? ($row['wan_gw_3'] ?? ''),
            'vps_ip' => $_GET['vps_ip'] ?? '',
            'snippet_mode' => $_GET['snippet_mode'] ?? 'full',
            'snmp_enabled' => !isset($_GET['snmp_enabled']) || !empty($_GET['snmp_enabled']),
            'snmp_interface' => trim((string) ($_GET['snmp_interface'] ?? '')),
            'force' => !empty($_GET['force']),
        ];
        $res = $this->radius->buildScriptForNas($row, $opts);
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . ($res['filename'] ?? 'exradius-script.rsc') . '"');
        echo $res['script'] ?? '';
        exit;
    }

    public function regenerateSecret(array $actor): never
    {
        $in = Response::input();
        $nasId = (int) ($in['nas_id'] ?? ($in['id'] ?? 0));
        try {
            $res = $this->radius->regenerateSecret($nasId, $actor);
            $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'EXRADIUS_REGEN_SECRET', "Regenerate RADIUS secret untuk NAS #{$nasId}", 'nas', $nasId);
            Response::ok($res, 'RADIUS Secret baru & script Force berhasil dibuat.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function saveConfig(array $actor): never
    {
        $ctx = \App\Core\TenantContext::current();
        if (empty($ctx['is_landlord'])) {
            Response::error('Pengaturan Server VPS & VPN Pool hanya dapat diakses oleh Admin Owner.', 403);
        }
        try {
            $cfg = $this->radius->saveServerConnectionConfig(Response::input());
            $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'EXRADIUS_CONFIG_SAVE', 'Memperbarui konfigurasi server EXRadius & OpenVPN');
            Response::ok($cfg, 'Pengaturan server EXRadius berhasil disimpan.');
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function onlineUsers(?int $popScope = null): never
    {
        Response::ok($this->radius->getOnlineUsers($popScope, $_GET));
    }

    public function coaDisconnect(array $actor): never
    {
        $in = Response::input();
        $radacctId = (int) ($in['radacctid'] ?? 0);
        $username = trim((string) ($in['username'] ?? ''));
        try {
            $res = $this->radius->disconnectSession($radacctId, $username, $actor);
            $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'EXRADIUS_DISCONNECT', $res['message']);
            Response::ok($res, $res['message']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function authLogs(?int $popScope = null): never
    {
        Response::ok($this->radius->getAuthLogs($popScope, $_GET));
    }

    public function deleteAuthLogs(array $actor): never
    {
        $in = Response::input();
        $mode = (string) ($in['mode'] ?? 'selected');
        $ids = is_array($in['ids'] ?? null) ? $in['ids'] : (!empty($in['id']) ? [(int) $in['id']] : []);
        $cnt = $this->radius->deleteAuthLogs($ids, $mode);
        $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'EXRADIUS_LOGS_DELETE', "Menghapus {$cnt} log autentikasi ({$mode})");
        Response::ok(['deleted' => $cnt], "{$cnt} riwayat log autentikasi berhasil dihapus.");
    }

    public function exportAuthLogsCsv(?int $popScope = null): never
    {
        $data = $this->radius->getAuthLogs($popScope, array_merge($_GET, ['page' => 1, 'per_page' => 100]));
        $rows = [];
        foreach ($data['items'] as $l) {
            $rows[] = [
                $l['authdate'],
                $l['username'],
                $l['account_type'],
                $l['customer_name'],
                $l['package_name'],
                $l['reply'],
                $l['reason'],
                $l['nas_ip'],
            ];
        }
        Response::csv('exradius_auth_logs_' . date('Ymd_His') . '.csv', ['Waktu', 'Username', 'Tipe', 'Pelanggan', 'Paket', 'Reply', 'Diagnosa', 'NAS IP'], $rows);
    }
}
