<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;
use App\Services\MikroTikScriptService;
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

    public function overview(?int $popId = null): never
    {
        Response::ok($this->radius->getOverview($popId));
    }

    public function syncAll(array $actor, ?int $popId = null): never
    {
        $res = $this->radius->syncAll($popId);
        $scopeLbl = $popId ? " (POP #{$popId})" : ' (Semua POP)';
        $this->auth->audit(
            (int) $actor['id'],
            $actor['full_name'],
            'RADIUS_SYNC_ALL',
            "Sinkronisasi FreeRADIUS{$scopeLbl}: {$res['nas_synced']} NAS, {$res['groups_synced']} Group, {$res['users_synced']} User PPPoE, {$res['vouchers_synced']} Voucher"
        );
        Response::ok($res, "Sinkronisasi FreeRADIUS{$scopeLbl} selesai ({$res['users_synced']} User & {$res['vouchers_synced']} Voucher tersinkron).");
    }

    public function saveNas(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $id = isset($in['id']) && (int) $in['id'] > 0 ? (int) $in['id'] : null;
        $rawConnType = (string) ($in['connection_type'] ?? 'public_ip');
        $connType = in_array($rawConnType, ['public_ip', 'vpn'], true) ? $rawConnType : 'public_ip';
        $vpnType = in_array((string) ($in['vpn_type'] ?? ''), ['', 'wireguard', 'l2tp', 'sstp', 'openvpn'], true)
            ? (string) ($in['vpn_type'] ?? '')
            : '';
        if ($connType === 'vpn' && $vpnType === '') {
            $vpnType = 'wireguard';
        }
        $vpnIp = trim((string) ($in['vpn_ip'] ?? ''));
        $publicIp = trim((string) ($in['public_ip'] ?? ''));
        $rawNas = trim((string) ($in['nasname'] ?? ''));

        if ($connType === 'vpn' && $vpnIp === '' && $rawNas !== '') {
            $vpnIp = $rawNas;
        }
        if ($connType === 'public_ip' && $publicIp === '' && $rawNas !== '') {
            $publicIp = $rawNas;
        }
        $nasname = $connType === 'vpn'
            ? ($vpnIp !== '' ? $vpnIp : $rawNas)
            : ($publicIp !== '' ? $publicIp : $rawNas);

        $shortname = trim((string) ($in['shortname'] ?? ''));
        $secret = trim((string) ($in['secret'] ?? ''));

        if ($nasname === '' || $secret === '') {
            Response::error('IP NAS (' . ($connType === 'vpn' ? 'IP Tunnel VPN' : 'IP Public') . ') dan Shared Secret wajib diisi.');
        }
        if (!filter_var($nasname, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            Response::error('Format IPv4 NAS tidak valid (contoh: 103.145.22.1 atau 10.88.0.11).', 422);
        }
        $dupNas = $this->db->queryOne(
            'SELECT id, shortname FROM nas WHERE LOWER(nasname) = LOWER(:ip) AND id != :id LIMIT 1',
            [':ip' => $nasname, ':id' => $id ?: 0]
        );
        if ($dupNas) {
            Response::error('IP NAS ' . $nasname . ' sudah terdaftar pada NAS "' . ($dupNas['shortname'] ?? '#' . $dupNas['id']) . '". Gunakan IP berbeda atau edit NAS tersebut.', 409);
        }

        $popId = $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : 1);
        $rawMode = (string) ($in['mode'] ?? 'simulator');
        $mode = in_array($rawMode, ['simulator', 'live'], true) ? $rawMode : 'simulator';
        $nasVendor = in_array(trim((string) ($in['type'] ?? 'mikrotik')), ['mikrotik', 'other'], true)
            ? trim((string) ($in['type'] ?? 'mikrotik'))
            : 'other';
        $transLbl = $connType === 'vpn' ? 'VPN ' . strtoupper($vpnType ?: 'TUNNEL') : 'IP Public';

        $rosVer = MikroTikScriptService::normalizeVersionKey($in['ros_version'] ?? 'auto', 'auto');
        $data = [
            'nasname' => $nasname,
            'shortname' => $shortname ?: $nasname,
            'type' => $nasVendor,
            'ports' => max(1, min(65535, (int) ($in['ports'] ?? 1812))),
            'secret' => $secret,
            'coa_port' => max(1, min(65535, (int) ($in['coa_port'] ?? 3799))),
            'pop_id' => $popId,
            'connection_type' => $connType,
            'vpn_type' => $connType === 'vpn' ? $vpnType : '',
            'vpn_ip' => $vpnIp !== '' ? $vpnIp : null,
            'public_ip' => $publicIp !== '' ? $publicIp : null,
            'ros_version' => $rosVer,
            'mode' => $mode,
            'description' => trim((string) ($in['description'] ?? 'MikroTik RADIUS NAS')),
            'status' => 'online',
        ];

        if ($id) {
            $existing = $this->db->queryOne('SELECT router_id, pop_id FROM nas WHERE id = :id', [':id' => $id]);
            if (!$existing || ($popScope !== null && (int) $existing['pop_id'] !== $popScope)) {
                Response::error('NAS client tidak ditemukan.', 404);
            }
            $this->db->update('nas', $data, 'id = :id', [':id' => $id]);
            if (!empty($existing['router_id'])) {
                $rUpdate = [
                    'host' => $nasname,
                    'connection_type' => $connType,
                    'vpn_type' => $data['vpn_type'],
                    'vpn_ip' => $data['vpn_ip'],
                    'public_ip' => $data['public_ip'],
                    'ros_version' => $rosVer,
                    'mode' => $mode,
                ];
                if ($popScope === null && $popId > 0) {
                    $rUpdate['pop_id'] = $popId;
                }
                $this->db->update('routers', $rUpdate, 'id = :rid', [':rid' => (int) $existing['router_id']]);
            }
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'RADIUS_NAS_UPDATE', "Update NAS {$shortname} ({$nasname} via {$transLbl}) POP #{$popId}", 'nas', $id);
            Response::ok(['id' => $id], "Konfigurasi NAS RADIUS [{$transLbl}] berhasil diperbarui.");
        }

        $data['created_at'] = date('Y-m-d H:i:s');
        $newId = $this->db->insert('nas', $data);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'RADIUS_NAS_CREATE', "Tambah NAS RADIUS {$shortname} ({$nasname} via {$transLbl}) POP #{$popId}", 'nas', $newId);
        Response::ok(['id' => $newId], "Router NAS RADIUS [{$transLbl}] baru berhasil didaftarkan.");
    }

    public function saveConfig(array $actor): never
    {
        try {
            $cfg = $this->radius->saveServerConnectionConfig(Response::input());
            $this->auth->audit(
                (int) $actor['id'],
                $actor['full_name'],
                'RADIUS_CONFIG_SAVE',
                "Update koneksi RADIUS Server: mode={$cfg['connection_mode']}, public={$cfg['public_ip']}, vpn={$cfg['vpn_ip']} ({$cfg['vpn_type']})"
            );
            Response::ok($cfg, 'Pengaturan koneksi Server RADIUS (VPN & IP Public) berhasil disimpan.');
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function testNas(int $id, array $actor): never
    {
        try {
            $res = $this->radius->testNasConnection($id);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'RADIUS_NAS_TEST', $res['message'], 'nas', $id);
            Response::ok($res, $res['message']);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function setPopLock(array $actor): never
    {
        $in = Response::input();
        $raw = (string) ($in['mode'] ?? 'roaming');
        $mode = in_array($raw, ['roaming', 'lock_pop'], true) ? $raw : 'roaming';
        $res = $this->radius->setPopLockMode($mode);
        $label = $mode === 'lock_pop'
            ? 'Kunci Login per POP (NAS-IP-Address aktif)'
            : 'Mode Roaming Multi-POP (Login fleksibel lintas NAS)';
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'RADIUS_POP_LOCK', "Mengubah kebijakan Multi-POP RADIUS menjadi: {$label}");
        Response::ok($res, "Kebijakan Multi-POP RADIUS diubah ke: {$label} ({$res['synced']['users_synced']} akun disinkron ulang).");
    }

    public function deleteNas(int $id, array $actor): never
    {
        $this->db->execute('DELETE FROM nas WHERE id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'RADIUS_NAS_DELETE', "Menghapus NAS ID #{$id}", 'nas', $id);
        Response::ok(null, 'NAS RADIUS berhasil dihapus.');
    }

    public function coaDisconnect(array $actor): never
    {
        $in = Response::input();
        $username = trim((string) ($in['username'] ?? ''));
        $reason = trim((string) ($in['reason'] ?? 'Admin-Reset (CoA PoD)'));
        if ($username === '') {
            Response::error('Username PPPoE/Hotspot wajib diisi.');
        }
        $res = $this->radius->sendCoaDisconnect($username, $reason);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'RADIUS_COA_POD', $res['message']);
        Response::ok($res, $res['message']);
    }

    public function coaRateChange(array $actor): never
    {
        $in = Response::input();
        $username = trim((string) ($in['username'] ?? ''));
        $rateLimit = trim((string) ($in['rate_limit'] ?? ''));
        if ($username === '' || $rateLimit === '') {
            Response::error('Username dan Mikrotik-Rate-Limit wajib diisi (contoh: 100M/100M).');
        }
        $res = $this->radius->sendCoaRateChange($username, $rateLimit);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'RADIUS_COA_RATE', $res['message']);
        Response::ok($res, $res['message']);
    }

    public function saveGroupAttribute(array $actor): never
    {
        $in = Response::input();
        $groupname = trim((string) ($in['groupname'] ?? ''));
        $attribute = trim((string) ($in['attribute'] ?? ''));
        $rawOp = (string) ($in['op'] ?? ':=');
        $op = in_array($rawOp, [':=', '=', '+=', '=='], true) ? $rawOp : ':=';
        $value = trim((string) ($in['value'] ?? ''));

        if ($groupname === '' || $attribute === '' || $value === '') {
            Response::error('Groupname, Attribute, dan Value wajib diisi.');
        }

        $id = $this->db->insert('radgroupreply', [
            'groupname' => $groupname,
            'attribute' => $attribute,
            'op' => $op,
            'value' => $value,
        ]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'RADIUS_ATTR_ADD', "Tambah radgroupreply {$groupname}: {$attribute} {$op} {$value}");
        Response::ok(['id' => $id], 'Atribut RADIUS Group berhasil ditambahkan.');
    }

    public function deleteGroupAttribute(int $id, array $actor): never
    {
        $this->db->execute('DELETE FROM radgroupreply WHERE id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'RADIUS_ATTR_DEL', "Hapus radgroupreply #{$id}");
        Response::ok(null, 'Atribut RADIUS berhasil dihapus.');
    }

    public function exportSql(): never
    {
        $sql = $this->radius->exportFreeradiusSqlDump();
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="vizbill_freeradius_' . date('Ymd_His') . '.sql"');
        echo $sql;
        exit;
    }
}
