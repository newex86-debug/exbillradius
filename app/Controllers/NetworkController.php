<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;
use App\Services\MikroTikService;
use App\Services\RadiusService;
use App\Services\RemoteOntService;

class NetworkController
{
    private Database $db;
    private Auth $auth;
    private MikroTikService $mikrotik;
    private ?RadiusService $radius;
    private ?RemoteOntService $remoteOnt;

    public function __construct(
        Database $db,
        Auth $auth,
        MikroTikService $mikrotik,
        ?RadiusService $radius = null,
        ?RemoteOntService $remoteOnt = null
    ) {
        $this->db = $db;
        $this->auth = $auth;
        $this->mikrotik = $mikrotik;
        $this->radius = $radius;
        $this->remoteOnt = $remoteOnt ?? new RemoteOntService($db, $auth, $mikrotik);
    }

    public function nocOverview(?int $popId = null): never
    {
        $telemetry = $this->mikrotik->getLiveTelemetry();
        if ($popId && !empty($telemetry['routers'])) {
            $telemetry['routers'] = array_values(array_filter($telemetry['routers'], fn($r) => (int) ($r['pop_id'] ?? 0) === $popId));
            $telemetry['total_rx_mbps'] = round(array_sum(array_column($telemetry['routers'], 'rx_mbps')), 2);
            $telemetry['total_tx_mbps'] = round(array_sum(array_column($telemetry['routers'], 'tx_mbps')), 2);
        }
        $sessions = $this->db->query(
            "SELECT c.id, c.customer_code, c.full_name, c.service_type, c.pppoe_username, c.static_ip, c.mac_address,
                    c.rx_power_dbm, c.status, c.is_online, c.current_rx_mbps, c.current_tx_mbps,
                    c.suspend_reason, c.resume_date,
                    p.name AS package_name, p.speed_down_mbps, p.mikrotik_profile,
                    r.name AS router_name, r.mode AS router_mode, o.code AS odp_code
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id
             LEFT JOIN routers r ON r.id = c.router_id
             LEFT JOIN odp_nodes o ON o.id = c.odp_id
             WHERE c.status != 'terminated'"
             . ($popId ? ' AND c.pop_id = :pid' : '') . "
             ORDER BY c.is_online DESC, c.current_rx_mbps DESC",
            $popId ? [':pid' => $popId] : []
        );

        // Add subtle live fluctuation only for online sessions on simulator routers
        foreach ($sessions as &$s) {
            if ((int) $s['is_online'] === 1 && ($s['router_mode'] ?? 'simulator') === 'simulator') {
                $maxDl = max(10, (float) ($s['speed_down_mbps'] ?? 50));
                $delta = rand(-25, 28) / 10;
                $s['current_rx_mbps'] = round(max(1.2, min($maxDl, (float) $s['current_rx_mbps'] + $delta)), 2);
                $s['current_tx_mbps'] = round(max(0.4, (float) $s['current_tx_mbps'] + (rand(-8, 10) / 10)), 2);
            }
        }

        Response::ok([
            'telemetry' => $telemetry,
            'sessions' => $sessions,
        ]);
    }

    public function saveRouter(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $id = isset($in['id']) && (int) $in['id'] > 0 ? (int) $in['id'] : null;
        $name = trim((string) ($in['name'] ?? ''));
        $connType = in_array((string) ($in['connection_type'] ?? 'public_ip'), ['public_ip', 'vpn'], true)
            ? (string) $in['connection_type']
            : 'public_ip';
        $vpnType = in_array((string) ($in['vpn_type'] ?? ''), ['', 'wireguard', 'l2tp', 'sstp', 'openvpn', 'pptp', 'zerotier'], true)
            ? (string) ($in['vpn_type'] ?? '')
            : '';
        if ($connType === 'vpn' && $vpnType === '') {
            $vpnType = 'wireguard';
        }
        $vpnIp = trim((string) ($in['vpn_ip'] ?? ''));
        $publicIp = trim((string) ($in['public_ip'] ?? ''));
        $rawHost = trim((string) ($in['host'] ?? ''));
        if ($connType === 'vpn' && $vpnIp === '' && $rawHost !== '') {
            $vpnIp = $rawHost;
        }
        if ($connType === 'public_ip' && $publicIp === '' && $rawHost !== '') {
            $publicIp = $rawHost;
        }
        $host = $connType === 'vpn'
            ? ($vpnIp !== '' ? $vpnIp : $rawHost)
            : ($publicIp !== '' ? $publicIp : $rawHost);
        if ($name === '' || $host === '') {
            Response::error('Nama router dan alamat IP (' . ($connType === 'vpn' ? 'IP Tunnel VPN' : 'IP Public') . ') wajib diisi.');
        }

        $existing = $id ? $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => $id]) : null;
        if ($id && !$existing) {
            Response::error('Router tidak ditemukan.', 404);
        }
        if (!$id) {
            try {
                \App\Core\TenantContext::checkQuota($this->db, 'routers');
            } catch (\RuntimeException $e) {
                Response::error($e->getMessage(), 402);
            }
        }

        $mode = in_array((string) ($in['mode'] ?? 'simulator'), ['simulator', 'live'], true) ? (string) ($in['mode'] ?? 'simulator') : 'simulator';
        $apiPort = max(1, min(65535, (int) ($in['api_port'] ?? 8728)));
        $winboxPort = max(1, min(65535, (int) ($in['winbox_port'] ?? 8291)));
        $rawPass = (string) ($in['password'] ?? '');
        $finalPass = ($id && $rawPass === '') ? (string) ($existing['password'] ?? '') : $rawPass;

        $areaId = !empty($in['area_id']) ? (int) $in['area_id'] : null;
        $areaName = trim((string) ($in['area_name'] ?? ''));
        if ($areaId) {
            $areaRow = $this->db->queryOne('SELECT name FROM areas WHERE id = :aid', [':aid' => $areaId]);
            if ($areaRow && !empty($areaRow['name'])) {
                $areaName = (string) $areaRow['name'];
            }
        }
        $location = trim((string) ($in['location'] ?? '')) ?: ($areaName !== '' ? $areaName : 'POP Utama');
        if ($areaName === '' && $location !== '') {
            $areaName = $location;
        }

        $monitorSrc = in_array((string) ($in['noc_monitor_source'] ?? 'mikrotik_api'), ['mikrotik_api', 'snmp', 'radius_acct', 'hybrid'], true)
            ? (string) ($in['noc_monitor_source'] ?? 'mikrotik_api')
            : 'mikrotik_api';

        $picEmpId = !empty($in['pic_employee_id']) ? (int) $in['pic_employee_id'] : null;
        $picName = trim((string) ($in['pic_name'] ?? ''));
        $picRole = trim((string) ($in['pic_role'] ?? ''));
        if ($picEmpId) {
            $empRow = $this->db->queryOne('SELECT full_name, position FROM employees WHERE id = :eid', [':eid' => $picEmpId]);
            if ($empRow) {
                if ($picName === '') {
                    $picName = (string) ($empRow['full_name'] ?? '');
                }
                if ($picRole === '') {
                    $picRole = (string) ($empRow['position'] ?? 'Teknisi');
                }
            }
        }
        if ($picName === '') {
            $picName = (string) ($actor['full_name'] ?? 'Admin NOC');
        }
        if ($picRole === '') {
            $picRole = ucfirst((string) ($actor['role'] ?? 'Admin'));
        }

        $autoMirror = !empty($in['auto_mirror_backup']) ? 1 : 0;
        $autoFailover = !empty($in['auto_failover']) ? 1 : 0;

        $data = [
            'name' => $name,
            'host' => $host,
            'connection_type' => $connType,
            'vpn_type' => $connType === 'vpn' ? $vpnType : '',
            'vpn_ip' => $vpnIp !== '' ? $vpnIp : null,
            'public_ip' => $publicIp !== '' ? $publicIp : null,
            'api_port' => $apiPort,
            'winbox_port' => $winboxPort,
            'username' => trim((string) ($in['username'] ?? 'admin')) ?: 'admin',
            'password' => $finalPass,
            'location' => $location,
            'area_id' => $areaId,
            'area_name' => $areaName,
            'noc_monitor_source' => $monitorSrc,
            'pic_employee_id' => $picEmpId,
            'pic_name' => $picName,
            'pic_role' => $picRole,
            'auto_mirror_backup' => $autoMirror,
            'auto_failover' => $autoFailover,
            'pop_id' => $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : 1),
            'mode' => $mode,
            'isolir_profile' => trim((string) ($in['isolir_profile'] ?? 'ISOLIR-EXPIRED')) ?: 'ISOLIR-EXPIRED',
            'status' => $mode === 'simulator' ? 'online' : ($existing ? (string) ($existing['status'] ?? 'offline') : 'offline'),
            'last_sync' => date('Y-m-d H:i:s'),
        ];

        if ($id) {
            $this->db->update('routers', $data, 'id = :id', [':id' => $id]);
            if ($this->radius) {
                $this->radius->syncNasFromRouter(array_merge($data, ['id' => $id]));
            }
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'ROUTER_UPDATE', "Update Router MikroTik {$name} [{$mode}] + NAS RADIUS", 'router', $id);
            Response::ok(['id' => $id], 'Konfigurasi Router MikroTik & NAS RADIUS berhasil diperbarui.');
        }

        $data['cpu_load'] = $mode === 'simulator' ? 18 : 0;
        $data['ram_usage'] = $mode === 'simulator' ? 32 : 0;
        $data['rx_mbps'] = $mode === 'simulator' ? 280.0 : 0.0;
        $data['tx_mbps'] = $mode === 'simulator' ? 95.0 : 0.0;
        $data['uptime'] = $mode === 'simulator' ? '0d 00h 01m' : '—';
        $data['created_at'] = date('Y-m-d H:i:s');
        $newId = $this->db->insert('routers', $data);
        if ($this->radius) {
            $this->radius->syncNasFromRouter(array_merge($data, ['id' => $newId]));
        }
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'ROUTER_CREATE', "Tambah Router MikroTik {$name} ({$host}) [{$mode}] + NAS RADIUS", 'router', $newId);
        Response::ok(['id' => $newId], $mode === 'live'
            ? 'Router Live ditambahkan & disinkronkan ke NAS RADIUS. Klik "Test & Sync API" untuk menguji koneksi RouterOS.'
            : 'Router MikroTik & NAS RADIUS baru berhasil ditambahkan.'
        );
    }

    public function deleteRouter(int $id, array $actor): never
    {
        $r = $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => $id]);
        if (!$r) {
            Response::error('Router tidak ditemukan.', 404);
        }
        $linked = (int) ($this->db->queryOne("SELECT COUNT(*) AS c FROM customers WHERE router_id = :rid AND status != 'terminated'", [':rid' => $id])['c'] ?? 0);
        if ($linked > 0) {
            Response::error("Router {$r['name']} masih terhubung dengan {$linked} pelanggan aktif/terisolir/cuti. Pindahkan pelanggan terlebih dahulu sebelum menghapus router.", 409);
        }
        // Detach historical terminated customers & remove linked NAS entry cleanly
        $this->db->execute('UPDATE customers SET router_id = NULL WHERE router_id = :rid', [':rid' => $id]);
        $this->db->execute('DELETE FROM nas WHERE router_id = :rid', [':rid' => $id]);
        $this->db->execute('DELETE FROM routers WHERE id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'ROUTER_DELETE', "Menghapus Router MikroTik {$r['name']} ({$r['host']}) + NAS RADIUS", 'router', $id);
        Response::ok(['id' => $id], "Router {$r['name']} & entri NAS FreeRADIUS berhasil dihapus.");
    }

    public function testRouter(int $id, array $actor): never
    {
        $router = $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => $id]);
        if (!$router) {
            Response::error('Router tidak ditemukan.', 404);
        }
        $res = $this->mikrotik->testConnection($router);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'ROUTER_SYNC', "Test/Sync {$router['name']}: {$res['message']}", 'router', $id);
        Response::ok($res, $res['message']);
    }

    public function routersOverview(?int $popScope = null): never
    {
        $tel = $this->mikrotik->getLiveTelemetry();
        $routers = $tel['routers'] ?? [];
        if ($popScope) {
            $routers = array_values(array_filter($routers, fn (array $r): bool => (int) ($r['pop_id'] ?? 0) === $popScope));
        }

        $areas = $this->db->query(
            'SELECT a.*, p.code AS pop_code FROM areas a LEFT JOIN pops p ON p.id = a.pop_id WHERE a.is_active = 1'
            . ($popScope ? ' AND (a.pop_id = :pid OR a.pop_id IS NULL)' : '')
            . ' ORDER BY a.name ASC',
            $popScope ? [':pid' => $popScope] : []
        );
        $employees = $this->db->query(
            "SELECT id, employee_code, full_name, email, position, department, pop_id
             FROM employees WHERE status = 'active' ORDER BY full_name ASC"
        );

        $onlineCnt = 0;
        $offlineCnt = 0;
        $coveredAreaSet = [];
        foreach ($routers as $r) {
            if (($r['status'] ?? '') === 'online') {
                $onlineCnt++;
            } else {
                $offlineCnt++;
            }
            $aKey = strtolower(trim((string) ($r['area_display'] ?? '')));
            if ($aKey !== '' && $aKey !== '-') {
                $coveredAreaSet[$aKey] = true;
            }
        }

        Response::ok([
            'routers' => $routers,
            'areas' => $areas,
            'employees' => $employees,
            'stats' => [
                'total_routers' => count($routers),
                'online_routers' => $onlineCnt,
                'offline_routers' => $offlineCnt,
                'covered_areas' => count($coveredAreaSet),
                'total_areas' => max(count($areas), count($coveredAreaSet)),
            ],
        ]);
    }

    public function testAllRouters(array $actor, ?int $popScope = null): never
    {
        $routers = $popScope
            ? $this->db->query('SELECT * FROM routers WHERE pop_id = :pid ORDER BY id ASC', [':pid' => $popScope])
            : $this->db->query('SELECT * FROM routers ORDER BY id ASC');
        $online = 0;
        $offline = 0;
        $details = [];
        foreach ($routers as $r) {
            $res = $this->mikrotik->testConnection($r);
            if (!empty($res['connected'])) {
                $online++;
            } else {
                $offline++;
            }
            $details[] = ['id' => (int) $r['id'], 'name' => $r['name'], 'connected' => !empty($res['connected']), 'message' => $res['message']];
        }
        $msg = "Cek koneksi selesai: {$online} Router Online, {$offline} Offline dari " . count($routers) . " router.";
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'ROUTER_TEST_ALL', $msg);
        Response::ok(['online' => $online, 'offline' => $offline, 'total' => count($routers), 'details' => $details], $msg);
    }

    public function syncBackupSecrets(int $id, array $actor): never
    {
        $router = $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => $id]);
        if (!$router) {
            Response::error('Router tidak ditemukan.', 404);
        }
        $customers = $this->db->query(
            "SELECT c.*, p.mikrotik_profile
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id
             WHERE c.router_id = :rid AND c.status != 'terminated'",
            [':rid' => $id]
        );
        try {
            $res = $this->mikrotik->syncBackupSecrets($router, $customers);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'ROUTER_BACKUP_SYNC', $res['message'], 'router', $id);
            Response::ok($res, $res['message']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function toggleLocalFailover(int $id, array $actor): never
    {
        $router = $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => $id]);
        if (!$router) {
            Response::error('Router tidak ditemukan.', 404);
        }
        $in = Response::input();
        $nextState = array_key_exists('active', $in)
            ? !empty($in['active'])
            : empty($router['local_failover_active']);
        try {
            $res = $this->mikrotik->applyLocalFailover($router, $nextState);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'ROUTER_FAILOVER_TOGGLE', $res['message'], 'router', $id);
            Response::ok($res, $res['message']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function toggleAutoFailover(int $id, array $actor): never
    {
        $router = $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => $id]);
        if (!$router) {
            Response::error('Router tidak ditemukan.', 404);
        }
        $in = Response::input();
        $next = array_key_exists('enabled', $in)
            ? (!empty($in['enabled']) ? 1 : 0)
            : (empty($router['auto_failover']) ? 1 : 0);
        $this->db->update('routers', ['auto_failover' => $next], 'id = :id', [':id' => $id]);
        $msg = $next === 1
            ? "Auto-Failover DIAKTIFKAN pada {$router['name']} (otomatis beralih ke secret backup lokal jika RADIUS tidak merespons)."
            : "Auto-Failover DINONAKTIFKAN pada {$router['name']}.";
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'ROUTER_AUTO_FAILOVER', $msg, 'router', $id);
        Response::ok(['id' => $id, 'auto_failover' => $next], $msg);
    }

    public function routerIntegrationScript(int $id): never
    {
        $router = $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => $id]);
        if (!$router) {
            Response::error('Router tidak ditemukan.', 404);
        }
        $nas = $this->db->queryOne('SELECT * FROM nas WHERE router_id = :rid OR nasname = :h LIMIT 1', [':rid' => $id, ':h' => $router['host']]);
        $cfg = $this->radius ? $this->radius->getServerConnectionConfig() : [];
        $secret = $nas['secret'] ?? ($cfg['default_secret'] ?? 'NexaRadiusSecret2026!');
        $isVpn = ($router['connection_type'] ?? 'public_ip') === 'vpn';
        $radIp = $isVpn ? ($cfg['vpn_ip'] ?? '10.88.0.1') : ($cfg['public_ip'] ?? ($cfg['active_server_ip'] ?? '103.145.22.10'));
        $srcIp = (string) ($router['host'] ?? '');
        $apiPort = (int) ($router['api_port'] ?? 8728);
        $winboxPort = (int) ($router['winbox_port'] ?? 8291) ?: 8291;
        $authPort = (int) ($cfg['auth_port'] ?? 1812);
        $acctPort = (int) ($cfg['acct_port'] ?? 1813);
        $coaPort = (int) ($cfg['coa_port'] ?? 3799);
        $apiUser = trim((string) ($router['username'] ?? 'api_vizbill')) ?: 'api_vizbill';
        $connBadge = $isVpn ? ('VPN TUNNEL (' . strtoupper((string) ($router['vpn_type'] ?: 'wireguard')) . ')') : 'IP PUBLIC LANGSUNG';

        $script = <<<RSC
# ============================================================
# VizBill — Script Integrasi RouterOS: {$router['name']}
# Jalur: {$connBadge} | NAS IP: {$srcIp}
# API Port: {$apiPort} | Winbox Port: {$winboxPort}
# ============================================================

# 1. Identity & Port Akses API / Winbox
/system identity set name="{$router['name']}"
/ip service set api port={$apiPort} disabled=no address={$radIp}/32
/ip service set winbox port={$winboxPort} disabled=no

# 2. Akun API khusus VizBill (jika belum ada)
# /user add name="{$apiUser}" group=full password="PASSWORD_API_ANDA" comment="VizBill API & Auto-Isolir"

# 3. Integrasi FreeRADIUS 3.x (Auth :{$authPort} / Acct :{$acctPort} / CoA :{$coaPort})
/radius add service=ppp,hotspot address={$radIp} src-address={$srcIp} secret="{$secret}" authentication-port={$authPort} accounting-port={$acctPort} timeout=3000ms comment="VizBill RADIUS ({$router['name']})"
/radius incoming set accept=yes port={$coaPort}
/ppp aaa set use-radius=yes accounting=yes interim-update=5m
/ip hotspot profile set [find default=yes] use-radius=yes radius-accounting=yes radius-interim-update=5m

# 4. Auto-Failover Netwatch: Jika Server RADIUS putus -> Aktifkan Backup Secret Lokal [VizBill-Standby-Backup]
/tool netwatch add host={$radIp} interval=15s timeout=2s comment="VizBill Auto-Failover RADIUS" \\
  up-script="/ppp aaa set use-radius=yes; /ppp secret disable [find comment=\\"VizBill-Standby-Backup\\"]; /ip hotspot user disable [find comment=\\"VizBill-Standby-Backup\\"];" \\
  down-script="/ppp aaa set use-radius=no; /ppp secret enable [find comment=\\"VizBill-Standby-Backup\\"]; /ip hotspot user enable [find comment=\\"VizBill-Standby-Backup\\"];"

# 5. Firewall Keamanan & Auto-Isolir
/ip firewall filter add chain=input protocol=udp dst-port={$coaPort} src-address={$radIp} action=accept comment="Izinkan CoA RADIUS dari VizBill"
/ip firewall filter add chain=forward src-address-list=ISOLIR protocol=udp dst-port=53 action=accept comment="DNS Pelanggan Isolir"
/ip firewall filter add chain=forward src-address-list=ISOLIR action=drop comment="Blokir Internet Pelanggan Terisolir"
RSC;

        Response::ok([
            'router_id' => $id,
            'router_name' => $router['name'],
            'connection_type' => $router['connection_type'] ?? 'public_ip',
            'endpoint' => $srcIp,
            'radius_server' => $radIp,
            'script' => $script,
        ]);
    }

    public function routerResources(): never
    {
        $routerId = !empty($_GET['router_id']) ? (int) $_GET['router_id'] : null;
        $res = $this->mikrotik->fetchRouterResources($routerId);
        Response::ok($res, $res['message']);
    }

    public function kickSession(int $customerId, array $actor): never
    {
        $res = $this->mikrotik->kickSession($customerId, $this->radius);
        if (!$res['ok']) {
            Response::error($res['message'], 404);
        }
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SESSION_KICK', $res['message'], 'customer', $customerId);
        Response::ok($res, $res['message']);
    }

    public function reconnectSession(int $customerId, array $actor): never
    {
        $res = $this->mikrotik->reconnectSession($customerId);
        if (!$res['ok']) {
            Response::error($res['message']);
        }
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SESSION_RECONNECT', $res['message'], 'customer', $customerId);
        Response::ok($res, $res['message']);
    }

    /**
     * Recalculate true occupied/reserved ODP port count and keep used_ports synchronized.
     */
    private function recalcOdpUsedPorts(int $odpId): int
    {
        $row = $this->db->queryOne(
            "SELECT COUNT(*) AS cnt FROM (
                SELECT odp_port AS p FROM customers WHERE odp_id = :oid1 AND status != 'terminated' AND odp_port > 0
                UNION
                SELECT odp_port AS p FROM installation_bookings WHERE odp_id = :oid2 AND odp_port_reserved = 1 AND status NOT IN ('activated','cancelled') AND odp_port > 0
            ) t",
            [':oid1' => $odpId, ':oid2' => $odpId]
        );
        $cnt = (int) ($row['cnt'] ?? 0);
        $this->db->update('odp_nodes', ['used_ports' => $cnt], 'id = :id', [':id' => $odpId]);
        return $cnt;
    }

    /**
     * Build enriched ODP nodes with live occupied/reserved/free physical port map.
     */
    private function buildEnrichedOdps(?int $popId = null): array
    {
        $odps = $popId
            ? $this->db->query(
                'SELECT o.*, p.code AS pop_code, p.city AS pop_city FROM odp_nodes o LEFT JOIN pops p ON p.id = o.pop_id WHERE o.pop_id = :pid ORDER BY o.code ASC, o.id ASC',
                [':pid' => $popId]
            )
            : $this->db->query(
                'SELECT o.*, p.code AS pop_code, p.city AS pop_city FROM odp_nodes o LEFT JOIN pops p ON p.id = o.pop_id ORDER BY o.code ASC, o.id ASC'
            );

        foreach ($odps as &$o) {
            $odpId = (int) $o['id'];
            $totalPorts = max(4, (int) ($o['total_ports'] ?? 8));
            $custs = $this->db->query(
                "SELECT id, customer_code, full_name, odp_port, rx_power_dbm, status, is_online,
                        join_date, ont_serial, ont_name, pppoe_username, phone, service_type
                 FROM customers WHERE odp_id = :oid AND status != 'terminated' ORDER BY odp_port ASC, id ASC",
                [':oid' => $odpId]
            );
            $reservedBooks = $this->db->query(
                "SELECT id, booking_code AS booking_no, full_name AS customer_name, odp_port, status, scheduled_date AS survey_date, ont_serial, ont_name
                 FROM installation_bookings
                 WHERE odp_id = :oid AND odp_port_reserved = 1 AND status NOT IN ('activated','cancelled') AND odp_port > 0
                 ORDER BY odp_port ASC",
                [':oid' => $odpId]
            );

            $custByPort = [];
            foreach ($custs as $c) {
                $p = (int) ($c['odp_port'] ?? 0);
                if ($p > 0) {
                    $custByPort[$p] = $c;
                }
            }
            $bookByPort = [];
            foreach ($reservedBooks as $b) {
                $p = (int) ($b['odp_port'] ?? 0);
                if ($p > 0 && !isset($custByPort[$p])) {
                    $bookByPort[$p] = $b;
                }
            }

            $ports = [];
            $occupiedList = [];
            $reservedList = [];
            for ($p = 1; $p <= $totalPorts; $p++) {
                if (isset($custByPort[$p])) {
                    $occupiedList[] = $p;
                    $ports[] = ['port' => $p, 'state' => 'occupied', 'customer' => $custByPort[$p], 'booking' => null];
                } elseif (isset($bookByPort[$p])) {
                    $occupiedList[] = $p;
                    $reservedList[] = $p;
                    $ports[] = ['port' => $p, 'state' => 'reserved', 'customer' => null, 'booking' => $bookByPort[$p]];
                } else {
                    $ports[] = ['port' => $p, 'state' => 'free', 'customer' => null, 'booking' => null];
                }
            }

            $trueUsed = count(array_unique($occupiedList));
            if ($trueUsed !== (int) ($o['used_ports'] ?? 0)) {
                $this->db->update('odp_nodes', ['used_ports' => $trueUsed], 'id = :id', [':id' => $odpId]);
            }

            $o['total_ports'] = $totalPorts;
            $o['customers'] = $custs;
            $o['reserved_bookings'] = $reservedBooks;
            $o['ports'] = $ports;
            $o['occupied_ports'] = array_values(array_unique($occupiedList));
            $o['reserved_ports'] = array_values(array_unique($reservedList));
            $o['used_ports'] = $trueUsed;
            $o['customer_used_count'] = count($custByPort);
            $o['reserved_count'] = count($bookByPort);
            $o['free_ports'] = max(0, $totalPorts - $trueUsed);
            $o['utilization_pct'] = $totalPorts > 0 ? round(($trueUsed / $totalPorts) * 100) : 0;
            $o['is_full'] = $trueUsed >= $totalPorts;
            $o['splitter_ratio'] = !empty($o['splitter_ratio']) ? (string) $o['splitter_ratio'] : ('1:' . $totalPorts);
            $rawStatus = strtolower((string) ($o['status'] ?? 'healthy'));
            $o['effective_status'] = $rawStatus === 'maintenance'
                ? 'maintenance'
                : ($o['is_full'] ? 'full' : ($rawStatus === 'warning' ? 'warning' : 'active'));
        }
        unset($o);
        return $odps;
    }

    public function listOdps(?int $popId = null): never
    {
        Response::ok($this->buildEnrichedOdps($popId));
    }

    public function odpOverview(?int $popId = null): never
    {
        $odps = $this->buildEnrichedOdps($popId);
        $areas = $this->db->query(
            'SELECT a.id, a.name, a.pop_id, p.code AS pop_code FROM areas a LEFT JOIN pops p ON p.id = a.pop_id WHERE a.is_active = 1'
            . ($popId ? ' AND (a.pop_id = :pid OR a.pop_id IS NULL)' : '')
            . ' ORDER BY a.name ASC',
            $popId ? [':pid' => $popId] : []
        );
        $customers = $this->db->query(
            "SELECT c.id, c.customer_code, c.full_name, c.area, c.address, c.service_type, c.status, c.is_online,
                    c.odp_id, c.odp_port, c.rx_power_dbm, c.ont_serial, c.ont_name, c.phone, c.pop_id,
                    o.code AS current_odp_code
             FROM customers c
             LEFT JOIN odp_nodes o ON o.id = c.odp_id
             WHERE c.status != 'terminated'"
            . ($popId ? ' AND c.pop_id = :pid' : '')
            . ' ORDER BY CASE WHEN c.odp_id IS NULL OR c.odp_id = 0 THEN 0 ELSE 1 END, c.full_name ASC',
            $popId ? [':pid' => $popId] : []
        );
        $pops = $this->db->query("SELECT id, code, name, city FROM pops WHERE COALESCE(status, 'online') != 'disabled' ORDER BY id ASC");

        Response::ok([
            'odps' => $odps,
            'areas' => $areas,
            'customers' => $customers,
            'pops' => $pops,
        ]);
    }

    public function saveOdp(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician']);
        $in = Response::input();
        $id = isset($in['id']) && (int) $in['id'] > 0 ? (int) $in['id'] : null;
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        $name = trim((string) ($in['name'] ?? ''));
        if ($code === '' || $name === '') {
            Response::error('Kode dan nama ODP wajib diisi.');
        }

        $dup = $this->db->queryOne(
            'SELECT id FROM odp_nodes WHERE UPPER(code) = :code' . ($id ? ' AND id != :id' : ''),
            $id ? [':code' => $code, ':id' => $id] : [':code' => $code]
        );
        if ($dup) {
            Response::error("Kode ODP {$code} sudah terdaftar pada node lain.");
        }

        $totalPorts = max(4, min(64, (int) ($in['total_ports'] ?? 8)));
        $vlanRaw = trim((string) ($in['vlan_id'] ?? ''));
        $vlanId = $vlanRaw !== '' ? (int) $vlanRaw : null;
        if ($vlanId !== null && ($vlanId < 1 || $vlanId > 4094)) {
            Response::error('VLAN ID OLT harus di antara 1 sampai 4094.');
        }

        $areaId = !empty($in['area_id']) ? (int) $in['area_id'] : null;
        $areaName = trim((string) ($in['area'] ?? ''));
        if ($areaId) {
            $areaRow = $this->db->queryOne('SELECT name FROM areas WHERE id = :aid', [':aid' => $areaId]);
            if ($areaRow && !empty($areaRow['name'])) {
                $areaName = (string) $areaRow['name'];
            }
        }
        if ($areaName === '') {
            $areaName = 'Pusat';
        }

        $existing = null;
        if ($id) {
            $existing = $this->db->queryOne('SELECT * FROM odp_nodes WHERE id = :id', [':id' => $id]);
            if (!$existing) {
                Response::error('Node ODP tidak ditemukan.', 404);
            }
            $maxCust = $this->db->queryOne("SELECT COALESCE(MAX(odp_port), 0) AS mp FROM customers WHERE odp_id = :oid AND status != 'terminated'", [':oid' => $id]);
            $maxBook = $this->db->queryOne("SELECT COALESCE(MAX(odp_port), 0) AS mp FROM installation_bookings WHERE odp_id = :oid AND odp_port_reserved = 1 AND status NOT IN ('activated','cancelled')", [':oid' => $id]);
            $highestUsedPort = max((int) ($maxCust['mp'] ?? 0), (int) ($maxBook['mp'] ?? 0));
            if ($totalPorts < $highestUsedPort) {
                Response::error("Tidak dapat memperkecil kapasitas menjadi {$totalPorts} port karena Port #{$highestUsedPort} masih terisi/terreservasi.");
            }
        }

        $allowedStatus = ['healthy', 'active', 'warning', 'maintenance', 'full'];
        $status = strtolower(trim((string) ($in['status'] ?? ($existing['status'] ?? 'healthy'))));
        if (!in_array($status, $allowedStatus, true)) {
            $status = 'healthy';
        }

        $data = [
            'code' => $code,
            'name' => $name,
            'pop_id' => $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : (int) ($existing['pop_id'] ?? 1)),
            'olt_name' => trim((string) ($in['olt_name'] ?? ($existing['olt_name'] ?? 'OLT-ZTE-C600-01'))),
            'odc_code' => trim((string) ($in['odc_code'] ?? ($existing['odc_code'] ?? 'ODC-MAIN-01'))),
            'olt_pon_port' => trim((string) ($in['olt_pon_port'] ?? ($existing['olt_pon_port'] ?? ''))),
            'vlan_id' => $vlanId,
            'splitter_ratio' => trim((string) ($in['splitter_ratio'] ?? ('1:' . $totalPorts))) ?: ('1:' . $totalPorts),
            'area_id' => $areaId,
            'area' => $areaName,
            'address' => trim((string) ($in['address'] ?? '')),
            'latitude' => is_numeric($in['latitude'] ?? null) ? (float) $in['latitude'] : (float) ($existing['latitude'] ?? -6.25),
            'longitude' => is_numeric($in['longitude'] ?? null) ? (float) $in['longitude'] : (float) ($existing['longitude'] ?? 106.81),
            'map_x' => max(8, min(92, (float) ($in['map_x'] ?? ($existing['map_x'] ?? rand(15, 85))))),
            'map_y' => max(12, min(88, (float) ($in['map_y'] ?? ($existing['map_y'] ?? rand(18, 82))))),
            'total_ports' => $totalPorts,
            'avg_rx_dbm' => is_numeric($in['avg_rx_dbm'] ?? null) ? (float) $in['avg_rx_dbm'] : (float) ($existing['avg_rx_dbm'] ?? -19.2),
            'status' => $status,
            'notes' => trim((string) ($in['notes'] ?? ($existing['notes'] ?? ''))),
        ];

        if ($id) {
            $this->db->update('odp_nodes', $data, 'id = :id', [':id' => $id]);
            $this->recalcOdpUsedPorts($id);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'ODP_UPDATE', "Memperbarui Node ODP {$code} ({$name})", 'odp', $id);
            Response::ok(['id' => $id], 'Data jaringan ODP berhasil diperbarui.');
        }

        $data['used_ports'] = 0;
        $data['created_at'] = date('Y-m-d H:i:s');
        $newId = $this->db->insert('odp_nodes', $data);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'ODP_CREATE', "Menambah Node ODP {$code} ({$name})", 'odp', $newId);
        Response::ok(['id' => $newId], 'Node ODP FTTH baru berhasil ditambahkan.');
    }

    public function deleteOdp(int $id, array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc']);
        $odp = $this->db->queryOne('SELECT * FROM odp_nodes WHERE id = :id', [':id' => $id]);
        if (!$odp) {
            Response::error('Node ODP tidak ditemukan.', 404);
        }

        $custRow = $this->db->queryOne("SELECT COUNT(*) AS cnt FROM customers WHERE odp_id = :id AND status != 'terminated'", [':id' => $id]);
        $bookRow = $this->db->queryOne("SELECT COUNT(*) AS cnt FROM installation_bookings WHERE odp_id = :id AND odp_port_reserved = 1 AND status NOT IN ('activated','cancelled')", [':id' => $id]);
        $custCnt = (int) ($custRow['cnt'] ?? 0);
        $bookCnt = (int) ($bookRow['cnt'] ?? 0);
        if ($custCnt > 0 || $bookCnt > 0) {
            Response::error("Tidak dapat menghapus {$odp['code']}: masih ada {$custCnt} pelanggan aktif & {$bookCnt} reservasi PSB. Lepas port terlebih dahulu.");
        }

        $this->db->execute("UPDATE customers SET odp_id = NULL, odp_port = NULL WHERE odp_id = :id AND status = 'terminated'", [':id' => $id]);
        $this->db->execute('DELETE FROM odp_nodes WHERE id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'ODP_DELETE', "Menghapus Node ODP {$odp['code']}", 'odp', $id);
        Response::ok(['id' => $id], "Node ODP {$odp['code']} berhasil dihapus.");
    }

    public function assignOdpPort(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician']);
        $in = Response::input();
        $odpId = (int) ($in['odp_id'] ?? 0);
        $odpPort = (int) ($in['odp_port'] ?? 0);
        $customerId = (int) ($in['customer_id'] ?? 0);

        if ($odpId <= 0 || $odpPort <= 0 || $customerId <= 0) {
            Response::error('ODP, nomor port fisik, dan pelanggan wajib dipilih.');
        }

        $odp = $this->db->queryOne('SELECT * FROM odp_nodes WHERE id = :id', [':id' => $odpId]);
        if (!$odp) {
            Response::error('Node ODP tidak ditemukan.', 404);
        }
        if ($popScope && (int) ($odp['pop_id'] ?? 0) !== $popScope) {
            Response::error('Node ODP berada di POP lain.', 403);
        }
        $totalPorts = max(4, (int) ($odp['total_ports'] ?? 8));
        if ($odpPort > $totalPorts) {
            Response::error("Nomor port #{$odpPort} melebihi kapasitas {$odp['code']} ({$totalPorts} port).");
        }

        $cust = $this->db->queryOne("SELECT * FROM customers WHERE id = :id AND status != 'terminated'", [':id' => $customerId]);
        if (!$cust) {
            Response::error('Pelanggan tidak ditemukan atau sudah berhenti permanen.', 404);
        }

        $clashCust = $this->db->queryOne(
            "SELECT id, customer_code, full_name FROM customers WHERE odp_id = :oid AND odp_port = :p AND status != 'terminated' AND id != :cid",
            [':oid' => $odpId, ':p' => $odpPort, ':cid' => $customerId]
        );
        if ($clashCust) {
            Response::error("Port #{$odpPort} pada {$odp['code']} sudah dipakai oleh {$clashCust['customer_code']} ({$clashCust['full_name']}).");
        }

        $clashBook = $this->db->queryOne(
            "SELECT booking_code AS booking_no, full_name AS customer_name FROM installation_bookings WHERE odp_id = :oid AND odp_port = :p AND odp_port_reserved = 1 AND status NOT IN ('activated','cancelled')",
            [':oid' => $odpId, ':p' => $odpPort]
        );
        if ($clashBook) {
            Response::error("Port #{$odpPort} pada {$odp['code']} sedang direservasi oleh antrean PSB {$clashBook['booking_no']} ({$clashBook['customer_name']}).");
        }

        $oldOdpId = (int) ($cust['odp_id'] ?? 0);
        $updateCust = [
            'odp_id' => $odpId,
            'odp_port' => $odpPort,
        ];
        if (isset($in['rx_power_dbm']) && $in['rx_power_dbm'] !== '' && is_numeric($in['rx_power_dbm'])) {
            $updateCust['rx_power_dbm'] = (float) $in['rx_power_dbm'];
        }
        if (!empty(trim((string) ($in['ont_serial'] ?? '')))) {
            $updateCust['ont_serial'] = strtoupper(trim((string) ($in['ont_serial'])));
        }
        if (!empty(trim((string) ($in['ont_name'] ?? '')))) {
            $updateCust['ont_name'] = trim((string) ($in['ont_name']));
        }

        $this->db->update('customers', $updateCust, 'id = :id', [':id' => $customerId]);
        $this->recalcOdpUsedPorts($odpId);
        if ($oldOdpId > 0 && $oldOdpId !== $odpId) {
            $this->recalcOdpUsedPorts($oldOdpId);
        }

        $this->auth->audit(
            (int) $actor['id'],
            $actor['full_name'],
            'ODP_PORT_ASSIGN',
            "Alokasi {$cust['customer_code']} ({$cust['full_name']}) ke {$odp['code']} Port #{$odpPort}",
            'odp',
            $odpId
        );
        Response::ok(
            ['odp_id' => $odpId, 'odp_port' => $odpPort, 'customer_id' => $customerId],
            "Port #" . str_pad((string) $odpPort, 2, '0', STR_PAD_LEFT) . " ({$odp['code']}) berhasil dialokasikan ke {$cust['full_name']}."
        );
    }

    public function releaseOdpPort(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician']);
        $in = Response::input();
        $customerId = (int) ($in['customer_id'] ?? 0);
        if ($customerId <= 0) {
            Response::error('Pelanggan tidak valid.');
        }

        $cust = $this->db->queryOne('SELECT id, customer_code, full_name, odp_id, odp_port FROM customers WHERE id = :id', [':id' => $customerId]);
        if (!$cust) {
            Response::error('Pelanggan tidak ditemukan.', 404);
        }
        $oldOdpId = (int) ($cust['odp_id'] ?? 0);
        $oldPort = (int) ($cust['odp_port'] ?? 0);
        if ($oldOdpId <= 0) {
            Response::error('Pelanggan ini belum terhubung ke port ODP manapun.');
        }

        $this->db->execute('UPDATE customers SET odp_id = NULL, odp_port = NULL WHERE id = :id', [':id' => $customerId]);
        $this->recalcOdpUsedPorts($oldOdpId);
        $this->auth->audit(
            (int) $actor['id'],
            $actor['full_name'],
            'ODP_PORT_RELEASE',
            "Melepas {$cust['customer_code']} ({$cust['full_name']}) dari ODP #{$oldOdpId} Port #{$oldPort}",
            'odp',
            $oldOdpId
        );
        Response::ok(['customer_id' => $customerId, 'odp_id' => $oldOdpId], "Port #{$oldPort} berhasil dilepas dan kembali Siap Pakai.");
    }

    public function remoteOntOverview(?int $popScope = null): never
    {
        Response::ok($this->remoteOnt->overview($popScope, $_GET));
    }

    public function remoteOntResolveIp(?int $popScope = null): never
    {
        try {
            $ip = trim((string) ($_GET['ip'] ?? ''));
            Response::ok($this->remoteOnt->resolveByIp($ip, $popScope));
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function remoteOntProbe(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician']);
        try {
            $in = Response::input();
            Response::ok($this->remoteOnt->probeIp($in, $actor, $popScope));
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 500);
        }
    }

    public function remoteOntPing(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician']);
        try {
            $in = Response::input();
            Response::ok($this->remoteOnt->pingFromRouter($in, $actor, $popScope));
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function remoteOntTunnelCreate(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician']);
        try {
            $in = Response::input();
            $res = $this->remoteOnt->createNatTunnel($in, $actor, $popScope);
            Response::ok($res, (string) ($res['message'] ?? 'Tunnel NAT aktif.'));
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function remoteOntTunnelClose(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician']);
        try {
            $in = Response::input();
            $id = (int) ($in['id'] ?? $_GET['id'] ?? 0);
            $res = $this->remoteOnt->closeNatTunnel($id, $actor);
            Response::ok($res, (string) ($res['message'] ?? 'Tunnel NAT ditutup.'));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function remoteOntSaveTarget(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician']);
        try {
            $in = Response::input();
            $res = $this->remoteOnt->saveCustomerTarget($in, $actor);
            Response::ok($res, (string) ($res['message'] ?? 'Konfigurasi Remote ONT tersimpan.'));
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function remoteOntProxySession(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician']);
        try {
            $in = Response::input();
            Response::ok($this->remoteOnt->issueProxySession($in, $actor, $popScope));
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }
}
