<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;
use App\Services\OltRemoteService;
use App\Services\RadiusService;
use App\Services\RouterManagementService;

class NetworkController
{
    private Database $db;
    private Auth $auth;
    private RouterManagementService $routerSvc;
    private OltRemoteService $oltSvc;

    public function __construct(
        Database $db,
        Auth $auth,
        ?RouterManagementService $routerSvc = null,
        ?OltRemoteService $oltSvc = null
    ) {
        $this->db = $db;
        $this->auth = $auth;
        $this->routerSvc = $routerSvc ?? new RouterManagementService($db, $auth, new RadiusService($db));
        $this->oltSvc = $oltSvc ?? new OltRemoteService($db, $auth);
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
                : ($o['is_full'] ? 'full' : (in_array($rawStatus, ['warning', 'critical'], true) ? 'warning' : 'active'));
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
            if ($popScope && (int) ($existing['pop_id'] ?? 0) !== $popScope) {
                Response::error('Node ODP berada di POP lain.', 403);
            }
            $maxCust = $this->db->queryOne("SELECT COALESCE(MAX(odp_port), 0) AS mp FROM customers WHERE odp_id = :oid AND status != 'terminated'", [':oid' => $id]);
            $maxBook = $this->db->queryOne("SELECT COALESCE(MAX(odp_port), 0) AS mp FROM installation_bookings WHERE odp_id = :oid AND odp_port_reserved = 1 AND status NOT IN ('activated','cancelled')", [':oid' => $id]);
            $highestUsedPort = max((int) ($maxCust['mp'] ?? 0), (int) ($maxBook['mp'] ?? 0));
            if ($totalPorts < $highestUsedPort) {
                Response::error("Tidak dapat memperkecil kapasitas menjadi {$totalPorts} port karena Port #{$highestUsedPort} masih terisi/terreservasi.");
            }
        }

        if (isset($in['latitude']) && $in['latitude'] !== '' && (!is_numeric($in['latitude']) || (float) $in['latitude'] < -90 || (float) $in['latitude'] > 90)) {
            Response::error('Latitude GPS harus berada di antara -90 sampai 90.', 422);
        }
        if (isset($in['longitude']) && $in['longitude'] !== '' && (!is_numeric($in['longitude']) || (float) $in['longitude'] < -180 || (float) $in['longitude'] > 180)) {
            Response::error('Longitude GPS harus berada di antara -180 sampai 180.', 422);
        }

        $allowedStatus = ['healthy', 'active', 'warning', 'critical', 'maintenance', 'full'];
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
            'address' => array_key_exists('address', $in) ? trim((string) $in['address']) : (string) ($existing['address'] ?? ''),
            'latitude' => is_numeric($in['latitude'] ?? null) ? (float) $in['latitude'] : (float) ($existing['latitude'] ?? -6.25),
            'longitude' => is_numeric($in['longitude'] ?? null) ? (float) $in['longitude'] : (float) ($existing['longitude'] ?? 106.81),
            'map_x' => max(8, min(92, (float) ($in['map_x'] ?? ($existing['map_x'] ?? rand(15, 85))))),
            'map_y' => max(12, min(88, (float) ($in['map_y'] ?? ($existing['map_y'] ?? rand(18, 82))))),
            'total_ports' => $totalPorts,
            'avg_rx_dbm' => is_numeric($in['avg_rx_dbm'] ?? null) ? (float) $in['avg_rx_dbm'] : ($id ? ($existing['avg_rx_dbm'] ?? null) : null),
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

    public function deleteOdp(int $id, array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc']);
        $odp = $this->db->queryOne('SELECT * FROM odp_nodes WHERE id = :id', [':id' => $id]);
        if (!$odp) {
            Response::error('Node ODP tidak ditemukan.', 404);
        }
        if ($popScope && (int) ($odp['pop_id'] ?? 0) !== $popScope) {
            Response::error('Node ODP berada di POP lain.', 403);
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

    public function releaseOdpPort(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician']);
        $in = Response::input();
        $customerId = (int) ($in['customer_id'] ?? 0);
        if ($customerId <= 0) {
            Response::error('Pelanggan tidak valid.');
        }

        $cust = $this->db->queryOne('SELECT id, customer_code, full_name, odp_id, odp_port, pop_id FROM customers WHERE id = :id', [':id' => $customerId]);
        if (!$cust) {
            Response::error('Pelanggan tidak ditemukan.', 404);
        }
        if ($popScope && (int) ($cust['pop_id'] ?? 0) !== $popScope) {
            Response::error('Pelanggan berada di POP lain.', 403);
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

    private static function isValidGeoCoord($lat, $lng): bool
    {
        if ($lat === null || $lng === null || $lat === '' || $lng === '') {
            return false;
        }
        if (!is_numeric($lat) || !is_numeric($lng)) {
            return false;
        }
        $la = (float) $lat;
        $ln = (float) $lng;
        if (!is_finite($la) || !is_finite($ln)) {
            return false;
        }
        if ($la < -90.0 || $la > 90.0 || $ln < -180.0 || $ln > 180.0) {
            return false;
        }
        if (abs($la) < 0.00001 && abs($ln) < 0.00001) {
            return false;
        }
        return true;
    }

    private static function haversineMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) * sin($dLat / 2)
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) * sin($dLng / 2);
        $c = 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
        return $r * $c;
    }

    public function radarOverview(?int $popId = null): never
    {
        $centerLatRaw = $_GET['center_lat'] ?? null;
        $centerLngRaw = $_GET['center_lng'] ?? null;
        $radiusMeters = isset($_GET['radius_m']) && is_numeric($_GET['radius_m']) ? max(0.0, (float) $_GET['radius_m']) : 0.0;
        $hasCenter = self::isValidGeoCoord($centerLatRaw, $centerLngRaw);
        $centerLat = $hasCenter ? (float) $centerLatRaw : null;
        $centerLng = $hasCenter ? (float) $centerLngRaw : null;

        $odpRows = $this->db->query(
            'SELECT o.*, p.code AS pop_code, p.city AS pop_city
             FROM odp_nodes o
             LEFT JOIN pops p ON p.id = o.pop_id'
            . ($popId ? ' WHERE o.pop_id = :pid' : '')
            . ' ORDER BY o.code ASC, o.id ASC',
            $popId ? [':pid' => $popId] : []
        );

        $custRows = $this->db->query(
            "SELECT c.id, c.customer_code, c.full_name, c.phone, c.area, c.address,
                    c.service_type, c.status, c.is_online, c.is_free,
                    c.pop_id, c.odp_id, c.odp_port, c.rx_power_dbm,
                    c.pppoe_username, c.static_ip, c.ont_name, c.ont_serial,
                    c.latitude, c.longitude,
                    pk.name AS package_name, pk.price AS package_price,
                    p.code AS pop_code, p.city AS pop_city
             FROM customers c
             LEFT JOIN packages pk ON pk.id = c.package_id
             LEFT JOIN pops p ON p.id = c.pop_id
             WHERE c.status != 'terminated'"
            . ($popId ? ' AND c.pop_id = :pid' : '')
            . ' ORDER BY c.full_name ASC, c.id ASC',
            $popId ? [':pid' => $popId] : []
        );

        $resBookRows = $this->db->query(
            "SELECT odp_id, odp_port FROM installation_bookings
             WHERE odp_port_reserved = 1 AND odp_id > 0 AND odp_port > 0 AND status NOT IN ('activated','cancelled')"
        );
        $reservedByOdp = [];
        foreach ($resBookRows as $rb) {
            $oid = (int) $rb['odp_id'];
            $reservedByOdp[$oid][(int) $rb['odp_port']] = true;
        }

        $today = date('Y-m-d');
        $invRows = $this->db->query(
            "SELECT i.id, i.invoice_no, i.customer_id, i.billing_period, i.due_date,
                    i.total_amount, COALESCE(i.paid_amount, 0) AS paid_amount, i.status
             FROM invoices i
             INNER JOIN customers c ON c.id = i.customer_id
             WHERE i.status IN ('unpaid', 'partial', 'overdue')"
            . ($popId ? ' AND c.pop_id = :pid' : '')
            . ' ORDER BY i.due_date ASC, i.id ASC',
            $popId ? [':pid' => $popId] : []
        );

        $curYm = date('Y-m');
        $monthStart = date('Y-m-01');
        $invByCust = [];
        foreach ($invRows as $ir) {
            $cid = (int) $ir['customer_id'];
            $rem = max(0.0, (float) $ir['total_amount'] - (float) $ir['paid_amount']);
            if ($rem <= 0.0) {
                continue;
            }
            if (!isset($invByCust[$cid])) {
                $invByCust[$cid] = [
                    'unpaid_count' => 0,
                    'overdue_count' => 0,
                    'overdue_prev_count' => 0,
                    'overdue_curr_count' => 0,
                    'overdue_prev_amount' => 0.0,
                    'overdue_curr_amount' => 0.0,
                    'unpaid_amount' => 0.0,
                    'oldest_due_date' => null,
                    'invoices' => [],
                ];
            }
            $isOverdue = $ir['status'] === 'overdue' || ((string) $ir['due_date'] !== '' && (string) $ir['due_date'] < $today);
            $bp = (string) ($ir['billing_period'] ?? '');
            $isPrevBucket = $isOverdue && (($bp !== '' && $bp < $curYm) || ($bp === '' && (string) $ir['due_date'] < $monthStart));
            $invByCust[$cid]['unpaid_count']++;
            if ($isOverdue) {
                $invByCust[$cid]['overdue_count']++;
                if ($isPrevBucket) {
                    $invByCust[$cid]['overdue_prev_count']++;
                    $invByCust[$cid]['overdue_prev_amount'] += $rem;
                } else {
                    $invByCust[$cid]['overdue_curr_count']++;
                    $invByCust[$cid]['overdue_curr_amount'] += $rem;
                }
            }
            $invByCust[$cid]['unpaid_amount'] += $rem;
            if ($invByCust[$cid]['oldest_due_date'] === null || (string) $ir['due_date'] < (string) $invByCust[$cid]['oldest_due_date']) {
                $invByCust[$cid]['oldest_due_date'] = (string) $ir['due_date'];
            }
            if (count($invByCust[$cid]['invoices']) < 3) {
                $invByCust[$cid]['invoices'][] = [
                    'id' => (int) $ir['id'],
                    'invoice_no' => (string) $ir['invoice_no'],
                    'billing_period' => (string) $ir['billing_period'],
                    'due_date' => (string) $ir['due_date'],
                    'remaining' => round($rem, 2),
                    'status' => $isOverdue ? 'overdue' : (string) $ir['status'],
                ];
            }
        }

        $odpOccupied = [];
        foreach ($custRows as $cr) {
            $oid = (int) ($cr['odp_id'] ?? 0);
            $op = (int) ($cr['odp_port'] ?? 0);
            if ($oid > 0 && $op > 0) {
                $odpOccupied[$oid][$op] = true;
            }
        }

        $odpIndex = [];
        $odpsOut = [];
        $sumLat = 0.0;
        $sumLng = 0.0;
        $gpsSumCnt = 0;

        foreach ($odpRows as $o) {
            $oid = (int) $o['id'];
            $totalPorts = max(4, (int) ($o['total_ports'] ?? 8));
            $occSet = ($odpOccupied[$oid] ?? []) + ($reservedByOdp[$oid] ?? []);
            $usedPorts = count($occSet);
            if ($usedPorts === 0 && (int) ($o['used_ports'] ?? 0) > 0) {
                $usedPorts = min($totalPorts, (int) $o['used_ports']);
            }
            $freePorts = max(0, $totalPorts - $usedPorts);
            $hasGps = self::isValidGeoCoord($o['latitude'] ?? null, $o['longitude'] ?? null);
            $lat = $hasGps ? round((float) $o['latitude'], 7) : null;
            $lng = $hasGps ? round((float) $o['longitude'], 7) : null;
            $rawStatus = strtolower((string) ($o['status'] ?? 'healthy'));
            $effStatus = $rawStatus === 'maintenance'
                ? 'maintenance'
                : ($usedPorts >= $totalPorts ? 'full' : ($rawStatus === 'warning' || $rawStatus === 'critical' ? 'warning' : 'active'));

            $distM = ($hasCenter && $hasGps) ? round(self::haversineMeters($centerLat, $centerLng, $lat, $lng), 1) : null;

            $item = [
                'id' => $oid,
                'code' => (string) $o['code'],
                'name' => (string) $o['name'],
                'olt_name' => (string) ($o['olt_name'] ?? ''),
                'odc_code' => (string) ($o['odc_code'] ?? ''),
                'vlan_id' => !empty($o['vlan_id']) ? (int) $o['vlan_id'] : null,
                'pop_id' => (int) ($o['pop_id'] ?? 1),
                'pop_code' => (string) ($o['pop_code'] ?? ''),
                'area' => (string) ($o['area'] ?? ''),
                'address' => (string) ($o['address'] ?? ''),
                'total_ports' => $totalPorts,
                'used_ports' => $usedPorts,
                'free_ports' => $freePorts,
                'utilization_pct' => $totalPorts > 0 ? (int) round(($usedPorts / $totalPorts) * 100) : 0,
                'avg_rx_dbm' => $o['avg_rx_dbm'] !== null && $o['avg_rx_dbm'] !== '' ? round((float) $o['avg_rx_dbm'], 2) : null,
                'status' => $rawStatus,
                'effective_status' => $effStatus,
                'has_gps' => $hasGps,
                'lat' => $lat,
                'lng' => $lng,
                'distance_m' => $distM,
                'est_dropcore_m' => $distM !== null ? (int) round($distM * 1.15) : null,
                'customer_count' => 0,
                'unpaid_count' => 0,
                'unpaid_amount' => 0.0,
            ];
            if ($hasGps) {
                $sumLat += $lat;
                $sumLng += $lng;
                $gpsSumCnt++;
            }
            $odpIndex[$oid] = $item;
            $odpsOut[] = $item;
        }

        $customersOut = [];
        $gpsExactCount = 0;
        $gpsEstimatedCount = 0;
        $unpaidCustCount = 0;
        $unpaidTotalAmount = 0.0;
        $isolatedCustCount = 0;
        $odpStats = [];

        foreach ($custRows as $c) {
            $cid = (int) $c['id'];
            $oid = (int) ($c['odp_id'] ?? 0);
            $parentOdp = $oid > 0 && isset($odpIndex[$oid]) ? $odpIndex[$oid] : null;
            $exactGps = self::isValidGeoCoord($c['latitude'] ?? null, $c['longitude'] ?? null);

            $lat = null;
            $lng = null;
            $coordSource = 'none';

            if ($exactGps) {
                $lat = round((float) $c['latitude'], 7);
                $lng = round((float) $c['longitude'], 7);
                $coordSource = 'gps';
                $gpsExactCount++;
                $sumLat += $lat;
                $sumLng += $lng;
                $gpsSumCnt++;
            } elseif ($parentOdp && !empty($parentOdp['has_gps'])) {
                $slot = ((int) ($c['odp_port'] ?? 0) > 0) ? (int) $c['odp_port'] : (($cid % 12) + 1);
                $angle = ($slot * 2.399963) + (($cid % 7) * 0.25);
                $meters = 26.0 + (($slot % 6) * 9.0) + (($cid % 4) * 3.5);
                $dLat = ($meters * cos($angle)) / 111320.0;
                $dLng = ($meters * sin($angle)) / (111320.0 * max(0.25, cos(deg2rad((float) $parentOdp['lat']))));
                $lat = round((float) $parentOdp['lat'] + $dLat, 7);
                $lng = round((float) $parentOdp['lng'] + $dLng, 7);
                $coordSource = 'odp_estimate';
                $gpsEstimatedCount++;
            }

            $invInfo = $invByCust[$cid] ?? null;
            $unpaidAmt = $invInfo ? round((float) $invInfo['unpaid_amount'], 2) : 0.0;
            $unpaidCnt = $invInfo ? (int) $invInfo['unpaid_count'] : 0;
            $overdueCnt = $invInfo ? (int) $invInfo['overdue_count'] : 0;
            $overduePrevCnt = $invInfo ? (int) $invInfo['overdue_prev_count'] : 0;
            $overdueCurrCnt = $invInfo ? (int) $invInfo['overdue_curr_count'] : 0;
            $overduePrevAmt = $invInfo ? round((float) $invInfo['overdue_prev_amount'], 2) : 0.0;
            $overdueCurrAmt = $invInfo ? round((float) $invInfo['overdue_curr_amount'], 2) : 0.0;
            $isIsolated = strtolower((string) ($c['status'] ?? '')) === 'isolated';
            $isUnpaid = $unpaidAmt > 0.0 || $unpaidCnt > 0;
            $needsBilling = $isUnpaid || $isIsolated;

            if ($isUnpaid) {
                $unpaidCustCount++;
                $unpaidTotalAmount += $unpaidAmt;
            }
            if ($isIsolated) {
                $isolatedCustCount++;
            }
            if ($parentOdp) {
                if (!isset($odpStats[$oid])) {
                    $odpStats[$oid] = ['customer_count' => 0, 'unpaid_count' => 0, 'unpaid_amount' => 0.0];
                }
                $odpStats[$oid]['customer_count']++;
                if ($isUnpaid) {
                    $odpStats[$oid]['unpaid_count']++;
                    $odpStats[$oid]['unpaid_amount'] += $unpaidAmt;
                }
            }

            $distM = ($hasCenter && $lat !== null && $lng !== null)
                ? round(self::haversineMeters($centerLat, $centerLng, $lat, $lng), 1)
                : null;

            $dropcoreM = ($parentOdp && !empty($parentOdp['has_gps']) && $lat !== null && $lng !== null)
                ? (int) round(self::haversineMeters((float) $parentOdp['lat'], (float) $parentOdp['lng'], $lat, $lng) * 1.15)
                : null;

            $customersOut[] = [
                'id' => $cid,
                'customer_code' => (string) $c['customer_code'],
                'full_name' => (string) $c['full_name'],
                'phone' => (string) ($c['phone'] ?? ''),
                'area' => (string) ($c['area'] ?? ''),
                'address' => (string) ($c['address'] ?? ''),
                'service_type' => (string) ($c['service_type'] ?? 'pppoe'),
                'status' => (string) ($c['status'] ?? 'active'),
                'is_online' => (int) ($c['is_online'] ?? 0) === 1,
                'is_free' => (int) ($c['is_free'] ?? 0) === 1,
                'pop_id' => (int) ($c['pop_id'] ?? 1),
                'pop_code' => (string) ($c['pop_code'] ?? ''),
                'odp_id' => $oid ?: null,
                'odp_port' => (int) ($c['odp_port'] ?? 0),
                'odp_code' => $parentOdp['code'] ?? '',
                'odp_lat' => $parentOdp['lat'] ?? null,
                'odp_lng' => $parentOdp['lng'] ?? null,
                'rx_power_dbm' => round((float) ($c['rx_power_dbm'] ?? 0), 2),
                'pppoe_username' => (string) ($c['pppoe_username'] ?? ''),
                'static_ip' => (string) ($c['static_ip'] ?? ''),
                'ont_name' => (string) ($c['ont_name'] ?? ''),
                'ont_serial' => (string) ($c['ont_serial'] ?? ''),
                'package_name' => (string) ($c['package_name'] ?? '-'),
                'package_price' => round((float) ($c['package_price'] ?? 0), 2),
                'has_gps' => $exactGps,
                'coord_source' => $coordSource,
                'lat' => $lat,
                'lng' => $lng,
                'distance_m' => $distM,
                'dropcore_m' => $dropcoreM,
                'unpaid_amount' => $unpaidAmt,
                'unpaid_count' => $unpaidCnt,
                'overdue_count' => $overdueCnt,
                'overdue_prev_count' => $overduePrevCnt,
                'overdue_curr_count' => $overdueCurrCnt,
                'overdue_prev_amount' => $overduePrevAmt,
                'overdue_curr_amount' => $overdueCurrAmt,
                'oldest_due_date' => $invInfo['oldest_due_date'] ?? null,
                'unpaid_invoices' => $invInfo['invoices'] ?? [],
                'is_unpaid' => $isUnpaid,
                'is_isolated' => $isIsolated,
                'needs_billing' => $needsBilling,
            ];
        }

        foreach ($odpsOut as &$odpItem) {
            $st = $odpStats[$odpItem['id']] ?? null;
            if ($st) {
                $odpItem['customer_count'] = $st['customer_count'];
                $odpItem['unpaid_count'] = $st['unpaid_count'];
                $odpItem['unpaid_amount'] = round($st['unpaid_amount'], 2);
            }
        }
        unset($odpItem);

        $nearestOdps = [];
        $nearestUnpaid = [];
        if ($hasCenter) {
            $nearestOdps = array_values(array_filter(
                $odpsOut,
                fn (array $x) => $x['distance_m'] !== null && ($radiusMeters <= 0 || $x['distance_m'] <= $radiusMeters)
            ));
            usort($nearestOdps, fn (array $a, array $b) => $a['distance_m'] <=> $b['distance_m']);

            $nearestUnpaid = array_values(array_filter(
                $customersOut,
                fn (array $x) => $x['needs_billing'] && $x['distance_m'] !== null && ($radiusMeters <= 0 || $x['distance_m'] <= $radiusMeters)
            ));
            usort($nearestUnpaid, fn (array $a, array $b) => $a['distance_m'] <=> $b['distance_m']);
        }

        // Pick smart cluster center (avoid arithmetic centroid in empty space when nodes span multiple distant cities)
        $gpsOdps = array_values(array_filter($odpsOut, fn (array $x) => !empty($x['has_gps'])));
        $defaultCenter = ['lat' => -6.2615, 'lng' => 106.8195, 'label' => 'Pusat Jaringan POP'];
        if (count($gpsOdps) > 0) {
            $bestCluster = [];
            foreach ($gpsOdps as $cand) {
                $near = array_values(array_filter($gpsOdps, fn (array $o) => self::haversineMeters((float) $cand['lat'], (float) $cand['lng'], (float) $o['lat'], (float) $o['lng']) <= 12000.0));
                if (count($near) > count($bestCluster)) {
                    $bestCluster = $near;
                }
            }
            if (count($bestCluster) > 0) {
                $cLatSum = array_sum(array_map(fn (array $o) => (float) $o['lat'], $bestCluster));
                $cLngSum = array_sum(array_map(fn (array $o) => (float) $o['lng'], $bestCluster));
                $popTag = count($bestCluster) === count($gpsOdps) ? 'Cluster Utama POP' : ('Cluster ' . ($bestCluster[0]['pop_code'] ?: 'Utama'));
                $defaultCenter = [
                    'lat' => round($cLatSum / count($bestCluster), 6),
                    'lng' => round($cLngSum / count($bestCluster), 6),
                    'label' => $popTag,
                ];
            }
        } elseif ($gpsSumCnt > 0) {
            $defaultCenter = [
                'lat' => round($sumLat / $gpsSumCnt, 6),
                'lng' => round($sumLng / $gpsSumCnt, 6),
                'label' => 'Pusat Jaringan POP',
            ];
        }

        $areas = $this->db->query(
            'SELECT DISTINCT area FROM ('
            . 'SELECT area FROM odp_nodes WHERE area IS NOT NULL AND area != \'\'' . ($popId ? ' AND pop_id = :p1' : '')
            . ' UNION SELECT area FROM customers WHERE area IS NOT NULL AND area != \'\' AND status != \'terminated\'' . ($popId ? ' AND pop_id = :p2' : '')
            . ') t ORDER BY area ASC',
            $popId ? [':p1' => $popId, ':p2' => $popId] : []
        );

        Response::ok([
            'pop_scope' => $popId,
            'odps' => $odpsOut,
            'customers' => $customersOut,
            'areas' => array_values(array_map(fn ($r) => (string) $r['area'], $areas)),
            'default_center' => ['lat' => $defaultCenter['lat'], 'lng' => $defaultCenter['lng']],
            'default_center_label' => $defaultCenter['label'],
            'nearest_odps' => array_slice($nearestOdps, 0, 25),
            'nearest_unpaid' => array_slice($nearestUnpaid, 0, 25),
            'summary' => [
                'total_odps' => count($odpsOut),
                'odps_with_gps' => count(array_filter($odpsOut, fn ($x) => $x['has_gps'])),
                'total_customers' => count($customersOut),
                'customers_with_gps' => $gpsExactCount,
                'customers_estimated_gps' => $gpsEstimatedCount,
                'customers_no_coord' => max(0, count($customersOut) - $gpsExactCount - $gpsEstimatedCount),
                'unpaid_customers' => $unpaidCustCount,
                'unpaid_total_amount' => round($unpaidTotalAmount, 2),
                'isolated_customers' => $isolatedCustCount,
            ],
        ]);
    }

    public function saveRadarCoordinate(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician', 'collector']);
        $in = Response::input();
        $entityType = strtolower(trim((string) ($in['entity_type'] ?? '')));
        $id = (int) ($in['id'] ?? 0);
        if (!in_array($entityType, ['customer', 'odp'], true) || $id <= 0) {
            Response::error('Target entitas tidak valid (harus customer atau odp).', 400);
        }

        $table = $entityType === 'odp' ? 'odp_nodes' : 'customers';
        $row = $this->db->queryOne("SELECT * FROM {$table} WHERE id = :id", [':id' => $id]);
        if (!$row) {
            Response::error($entityType === 'odp' ? 'Node ODP tidak ditemukan.' : 'Data pelanggan tidak ditemukan.', 404);
        }
        if ($popScope && (int) ($row['pop_id'] ?? 0) !== $popScope) {
            Response::error('Akses ditolak: target berada di POP cabang lain.', 403);
        }

        $clear = !empty($in['clear']);
        $lat = $in['latitude'] ?? null;
        $lng = $in['longitude'] ?? null;
        $coordText = trim((string) ($in['coord_text'] ?? ''));
        if (!$clear && $coordText !== '' && ($lat === null || $lat === '' || $lng === null || $lng === '')) {
            if (preg_match('/(-?\d{1,2}\.\d+)\s*[,;\s]\s*(-?\d{1,3}\.\d+)/', $coordText, $m)) {
                $lat = $m[1];
                $lng = $m[2];
            }
        }

        $update = [];
        if ($clear) {
            $update['latitude'] = null;
            $update['longitude'] = null;
        } else {
            if (!self::isValidGeoCoord($lat, $lng)) {
                Response::error('Koordinat GPS tidak valid. Masukkan format desimal valid (contoh: -6.261500, 106.819500).', 400);
            }
            $update['latitude'] = round((float) $lat, 7);
            $update['longitude'] = round((float) $lng, 7);
        }

        if (array_key_exists('address', $in) && trim((string) $in['address']) !== '') {
            $update['address'] = trim((string) $in['address']);
        }

        $this->db->update($table, $update, 'id = :id', [':id' => $id]);

        $label = $entityType === 'odp'
            ? ($row['code'] . ' — ' . $row['name'])
            : ($row['customer_code'] . ' — ' . $row['full_name']);
        $coordMsg = $clear ? 'dihapus/reset' : "{$update['latitude']}, {$update['longitude']}";
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'RADAR_COORD_SAVE', "Update tikor GPS {$label} menjadi {$coordMsg}", $entityType, $id);

        Response::ok([
            'entity_type' => $entityType,
            'id' => $id,
            'latitude' => $update['latitude'],
            'longitude' => $update['longitude'],
            'maps_url' => !$clear ? "https://maps.google.com/?q={$update['latitude']},{$update['longitude']}" : null,
        ], $clear ? "Koordinat GPS {$label} berhasil direset." : "Koordinat GPS {$label} berhasil disimpan.");
    }

    // --- DATA ROUTER MIKROTIK & AUTO-FAILOVER BACKUP ---
    public function routersOverview(?int $popScope = null): never
    {
        Response::ok($this->routerSvc->getOverview($popScope));
    }

    public function routerResources(?int $popScope = null): never
    {
        Response::ok($this->routerSvc->listLightResources($popScope));
    }

    public function saveRouter(array $actor, ?int $popScope = null): never
    {
        try {
            $res = $this->routerSvc->saveRouter(Response::input(), $actor, $popScope);
            $r = $res['router'] ?? [];
            $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'ROUTER_SAVE', "Simpan Router MikroTik {$r['name']} ({$r['host']})", 'routers', (int) ($res['id'] ?? 0));
            Response::ok($res, "Data Router '{$r['name']}' berhasil disimpan & disinkronkan ke EXRadius NAS.");
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function deleteRouter(int $id, array $actor): never
    {
        try {
            $this->routerSvc->deleteRouter($id, $actor);
            $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'ROUTER_DELETE', "Menghapus Router MikroTik #{$id}", 'routers', $id);
            Response::ok(null, 'Data Router MikroTik berhasil dihapus.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function testRouter(int $id, array $actor): never
    {
        try {
            $res = $this->routerSvc->testRouter($id);
            Response::ok($res, $res['message']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function testAllRouters(array $actor, ?int $popScope = null): never
    {
        $res = $this->routerSvc->testAllRouters($popScope);
        Response::ok($res, "Cek koneksi router selesai ({$res['online']}/{$res['tested']} Online).");
    }

    public function syncBackupSecrets(int $id, array $actor): never
    {
        try {
            $res = $this->routerSvc->syncBackupSecrets($id, $actor);
            $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'ROUTER_BACKUP_SYNC', $res['message'], 'routers', $id);
            Response::ok($res, $res['message']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function toggleLocalFailover(int $id, array $actor): never
    {
        try {
            $res = $this->routerSvc->toggleLocalFailover($id, $actor);
            $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'ROUTER_LOCAL_FAILOVER', $res['message'], 'routers', $id);
            Response::ok($res, $res['message']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function toggleAutoFailover(int $id, array $actor): never
    {
        try {
            $res = $this->routerSvc->toggleAutoFailover($id, $actor);
            $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'ROUTER_AUTO_FAILOVER', $res['message'], 'routers', $id);
            Response::ok($res, $res['message']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    // ==================== REMOTE OLT MULTI-BRAND ====================

    public function oltsOverview(?int $popScope = null): never
    {
        $filters = [
            'brand' => (string) ($_GET['brand'] ?? 'all'),
            'pon_tech' => (string) ($_GET['pon_tech'] ?? 'ALL'),
            'q' => (string) ($_GET['q'] ?? ''),
        ];
        Response::ok($this->oltSvc->getOverview($popScope, $filters));
    }

    public function oltSave(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc']);
        try {
            $res = $this->oltSvc->saveOlt(Response::input(), $actor, $popScope);
            Response::ok($res, "Perangkat OLT '{$res['name']}' berhasil disimpan.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function oltDelete(int $id, array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        try {
            $this->oltSvc->deleteOlt($id, $actor, $popScope);
            Response::ok(null, 'Perangkat OLT berhasil dihapus.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    private function assertOltPopScope(int $oltId, ?int $popScope): void
    {
        if (!$popScope) {
            return;
        }
        $row = $this->db->queryOne('SELECT pop_id FROM olt_devices WHERE id = :id', [':id' => $oltId]);
        if ($row && !empty($row['pop_id']) && (int) $row['pop_id'] !== $popScope) {
            Response::error('Akses ditolak: perangkat OLT ini milik POP cabang lain.', 403);
        }
    }

    public function oltTest(int $id, array $actor, ?int $popScope = null): never
    {
        $this->assertOltPopScope($id, $popScope);
        try {
            $res = $this->oltSvc->testOltConnection($id, $actor);
            Response::ok($res, $res['note']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function oltDetail(?int $popScope = null): never
    {
        $id = (int) ($_GET['id'] ?? 0);
        $this->assertOltPopScope($id, $popScope);
        try {
            Response::ok($this->oltSvc->getOltDetail($id));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function oltNatScript(?int $popScope = null): never
    {
        $id = (int) ($_GET['id'] ?? 0);
        $this->assertOltPopScope($id, $popScope);
        try {
            Response::ok($this->oltSvc->generateMikrotikNatScript($id));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function oltExecCli(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc']);
        $in = Response::input();
        $oltId = (int) ($in['olt_id'] ?? 0);
        $this->assertOltPopScope($oltId, $popScope);
        try {
            $res = $this->oltSvc->executeCliCommand(
                $oltId,
                (string) ($in['command'] ?? ''),
                (string) ($in['protocol'] ?? 'telnet'),
                $actor
            );
            Response::ok($res);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function oltOnuReboot(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc']);
        $in = Response::input();
        $oltId = (int) ($in['olt_id'] ?? 0);
        $this->assertOltPopScope($oltId, $popScope);
        try {
            $res = $this->oltSvc->rebootOnu(
                $oltId,
                (int) ($in['customer_id'] ?? 0),
                (string) ($in['pon_slot'] ?? ''),
                $actor
            );
            Response::ok($res, "Perintah reboot ONT '{$res['customer_name']}' dikirim via {$res['olt_name']}.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function oltSyncOptical(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc']);
        $in = Response::input();
        $oltId = (int) ($in['olt_id'] ?? 0);
        $this->assertOltPopScope($oltId, $popScope);
        try {
            $res = $this->oltSvc->syncOltOpticalToCustomers($oltId, $actor);
            Response::ok($res, "Berhasil menyinkronkan {$res['updated_customers']} ONT pelanggan & Peta ODP (Redaman lemah: {$res['weak_signals']}).");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function oltProvisionScript(?int $popScope = null): never
    {
        $in = array_merge($_GET, Response::input());
        $oltId = (int) ($in['olt_id'] ?? 0);
        $this->assertOltPopScope($oltId, $popScope);
        try {
            $res = $this->oltSvc->generateProvisionScript($oltId, $in);
            Response::ok($res);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function oltOnuUpdateCustomer(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc']);
        $in = Response::input();
        try {
            $res = $this->oltSvc->updateOnuCustomer(
                (int) ($in['olt_id'] ?? 0),
                (int) ($in['customer_id'] ?? 0),
                $in,
                $actor,
                $popScope
            );
            Response::ok($res, "Nama pelanggan '{$res['full_name']}' ({$res['customer_code']}) berhasil diperbarui & disinkronkan.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    // ==================== MAPS TOPOLOGI FTTH (POP -> OLT -> ODP -> PELANGGAN) ====================

    public function ftthMapOverview(?int $popId = null): never
    {
        $popRows = $this->db->query(
            "SELECT id, code, name, city, address, backbone_gbps, status, latitude, longitude
             FROM pops WHERE COALESCE(status, 'online') != 'disabled'"
            . ($popId ? ' AND id = :pid' : '') . ' ORDER BY id ASC',
            $popId ? [':pid' => $popId] : []
        );
        $oltRows = $this->db->query(
            'SELECT o.id, o.code, o.name, o.brand, o.model, o.pon_tech, o.pon_ports, o.pop_id, o.status,
                    o.board_temp_c, o.host, o.area_name, o.latitude, o.longitude, p.code AS pop_code
             FROM olt_devices o LEFT JOIN pops p ON p.id = o.pop_id'
            . ($popId ? ' WHERE (o.pop_id = :pid OR o.pop_id IS NULL)' : '') . ' ORDER BY o.id ASC',
            $popId ? [':pid' => $popId] : []
        );
        $odpRows = $this->db->query(
            'SELECT o.*, p.code AS pop_code FROM odp_nodes o LEFT JOIN pops p ON p.id = o.pop_id'
            . ($popId ? ' WHERE o.pop_id = :pid' : '') . ' ORDER BY o.code ASC, o.id ASC',
            $popId ? [':pid' => $popId] : []
        );
        $custRows = $this->db->query(
            "SELECT c.id, c.customer_code, c.full_name, c.phone, c.area, c.address, c.service_type,
                    c.status, c.is_online, c.pop_id, c.odp_id, c.odp_port, c.rx_power_dbm,
                    c.pppoe_username, c.ont_serial, c.ont_name, c.latitude, c.longitude,
                    pk.name AS package_name, pk.speed_down_mbps, p.code AS pop_code
             FROM customers c
             LEFT JOIN packages pk ON pk.id = c.package_id
             LEFT JOIN pops p ON p.id = c.pop_id
             WHERE c.status != 'terminated'"
            . ($popId ? ' AND c.pop_id = :pid' : '') . ' ORDER BY c.full_name ASC',
            $popId ? [':pid' => $popId] : []
        );

        $popsById = [];
        foreach ($popRows as $p) {
            $pid = (int) $p['id'];
            $popsById[$pid] = [
                'node_type' => 'pop',
                'id' => $pid,
                'code' => (string) $p['code'],
                'name' => (string) $p['name'],
                'city' => (string) ($p['city'] ?? ''),
                'address' => (string) ($p['address'] ?? ''),
                'backbone_gbps' => (int) ($p['backbone_gbps'] ?: 10),
                'status' => (string) ($p['status'] ?: 'online'),
                'latitude' => self::isValidGeoCoord($p['latitude'], $p['longitude']) ? (float) $p['latitude'] : null,
                'longitude' => self::isValidGeoCoord($p['latitude'], $p['longitude']) ? (float) $p['longitude'] : null,
                'olt_count' => 0,
                'odp_count' => 0,
                'customer_count' => 0,
            ];
        }

        $oltsById = [];
        $firstOltByPop = [];
        foreach ($oltRows as $o) {
            $oid = (int) $o['id'];
            $pid = (int) ($o['pop_id'] ?: 1);
            if (!isset($firstOltByPop[$pid])) $firstOltByPop[$pid] = $oid;
            if (isset($popsById[$pid])) $popsById[$pid]['olt_count']++;
            $oltsById[$oid] = [
                'node_type' => 'olt',
                'id' => $oid,
                'code' => (string) $o['code'],
                'name' => (string) $o['name'],
                'brand' => (string) $o['brand'],
                'model' => (string) ($o['model'] ?? ''),
                'pon_tech' => (string) ($o['pon_tech'] ?: 'GPON'),
                'pon_ports' => (int) ($o['pon_ports'] ?: 8),
                'pop_id' => $pid,
                'pop_code' => (string) ($o['pop_code'] ?: 'PUSAT'),
                'area_name' => (string) ($o['area_name'] ?? ''),
                'host' => (string) ($o['host'] ?? ''),
                'board_temp_c' => (float) ($o['board_temp_c'] ?? 42.0),
                'status' => (string) ($o['status'] ?: 'online'),
                'latitude' => self::isValidGeoCoord($o['latitude'], $o['longitude']) ? (float) $o['latitude'] : null,
                'longitude' => self::isValidGeoCoord($o['latitude'], $o['longitude']) ? (float) $o['longitude'] : null,
                'odp_count' => 0,
            ];
        }

        $odpsById = [];
        $areaSet = [];
        foreach ($odpRows as $od) {
            $did = (int) $od['id'];
            $pid = (int) ($od['pop_id'] ?: 1);
            $oid = !empty($od['olt_id']) ? (int) $od['olt_id'] : ($firstOltByPop[$pid] ?? null);
            if (isset($popsById[$pid])) $popsById[$pid]['odp_count']++;
            if ($oid && isset($oltsById[$oid])) $oltsById[$oid]['odp_count']++;
            $area = trim((string) ($od['area'] ?? ''));
            if ($area !== '') $areaSet[$area] = true;

            $hasGps = self::isValidGeoCoord($od['latitude'], $od['longitude']);
            $odpsById[$did] = [
                'node_type' => 'odp',
                'id' => $did,
                'code' => (string) $od['code'],
                'name' => (string) $od['name'],
                'pop_id' => $pid,
                'pop_code' => (string) ($od['pop_code'] ?: 'PUSAT'),
                'olt_id' => $oid,
                'olt_name' => (string) ($od['olt_name'] ?? ($oid && isset($oltsById[$oid]) ? $oltsById[$oid]['name'] : '')),
                'olt_pon_port' => (int) ($od['olt_pon_port'] ?? 1),
                'area' => $area,
                'address' => (string) ($od['address'] ?? ''),
                'total_ports' => (int) ($od['total_ports'] ?: 8),
                'used_ports' => (int) ($od['used_ports'] ?: 0),
                'avg_rx_dbm' => $od['avg_rx_dbm'] !== null && $od['avg_rx_dbm'] !== '' ? (float) $od['avg_rx_dbm'] : null,
                'status' => (string) ($od['status'] ?: 'healthy'),
                'latitude' => $hasGps ? (float) $od['latitude'] : null,
                'longitude' => $hasGps ? (float) $od['longitude'] : null,
                'customer_count' => 0,
            ];
        }

        $customers = [];
        $mappedCustomers = 0;
        $onlineCustomers = 0;
        $losCustomers = 0;
        foreach ($custRows as $c) {
            $cid = (int) $c['id'];
            $pid = (int) ($c['pop_id'] ?: 1);
            $did = !empty($c['odp_id']) ? (int) $c['odp_id'] : null;
            if (isset($popsById[$pid])) $popsById[$pid]['customer_count']++;
            if ($did && isset($odpsById[$did])) $odpsById[$did]['customer_count']++;
            $area = trim((string) ($c['area'] ?? ''));
            if ($area !== '') $areaSet[$area] = true;

            $hasGps = self::isValidGeoCoord($c['latitude'], $c['longitude']);
            if ($hasGps) $mappedCustomers++;
            $isOnline = (int) ($c['is_online'] ?? 0) === 1 && ($c['status'] ?? '') === 'active';
            if ($isOnline) $onlineCustomers++;
            else $losCustomers++;

            $customers[] = [
                'node_type' => 'customer',
                'id' => $cid,
                'customer_code' => (string) $c['customer_code'],
                'name' => (string) $c['full_name'],
                'full_name' => (string) $c['full_name'],
                'phone' => (string) ($c['phone'] ?? ''),
                'area' => $area,
                'address' => (string) ($c['address'] ?? ''),
                'pop_id' => $pid,
                'pop_code' => (string) ($c['pop_code'] ?: 'PUSAT'),
                'odp_id' => $did,
                'odp_port' => (int) ($c['odp_port'] ?? 0),
                'rx_power_dbm' => $c['rx_power_dbm'] !== null && $c['rx_power_dbm'] !== '' ? (float) $c['rx_power_dbm'] : null,
                'ont_serial' => (string) ($c['ont_serial'] ?? ''),
                'ont_name' => (string) ($c['ont_name'] ?? ''),
                'pppoe_username' => (string) ($c['pppoe_username'] ?? ''),
                'package_name' => (string) ($c['package_name'] ?? ''),
                'speed_down_mbps' => (int) ($c['speed_down_mbps'] ?? 0),
                'status' => (string) ($c['status'] ?: 'active'),
                'is_online' => $isOnline,
                'latitude' => $hasGps ? (float) $c['latitude'] : null,
                'longitude' => $hasGps ? (float) $c['longitude'] : null,
            ];
        }

        // Build topology links (POP -> OLT -> ODP -> Customer) with geodesic fiber distances
        $links = [];
        $totalLengthM = 0.0;

        foreach ($oltsById as $o) {
            $pop = $popsById[$o['pop_id']] ?? null;
            if (!$pop || $pop['latitude'] === null || $o['latitude'] === null) continue;
            $dist = round(self::haversineMeters($pop['latitude'], $pop['longitude'], $o['latitude'], $o['longitude']), 1);
            $totalLengthM += $dist;
            $links[] = [
                'id' => "pop-{$pop['id']}-olt-{$o['id']}",
                'tier' => 'backbone',
                'label' => "Feeder {$pop['backbone_gbps']}G ({$o['pon_tech']})",
                'source_type' => 'pop',
                'source_id' => $pop['id'],
                'target_type' => 'olt',
                'target_id' => $o['id'],
                'length_m' => $dist,
                'state' => $o['status'] === 'online' ? 'healthy' : 'los',
            ];
        }

        foreach ($odpsById as $od) {
            $olt = ($od['olt_id'] && isset($oltsById[$od['olt_id']])) ? $oltsById[$od['olt_id']] : null;
            $parentLat = null;
            $parentLng = null;
            $srcType = 'olt';
            $srcId = 0;
            if ($olt && $olt['latitude'] !== null) {
                $parentLat = $olt['latitude'];
                $parentLng = $olt['longitude'];
                $srcId = $olt['id'];
            } else {
                $pop = $popsById[$od['pop_id']] ?? null;
                if ($pop && $pop['latitude'] !== null) {
                    $parentLat = $pop['latitude'];
                    $parentLng = $pop['longitude'];
                    $srcType = 'pop';
                    $srcId = $pop['id'];
                }
            }
            if ($parentLat === null || $od['latitude'] === null) continue;
            $dist = round(self::haversineMeters($parentLat, $parentLng, $od['latitude'], $od['longitude']), 1);
            $totalLengthM += $dist;
            $links[] = [
                'id' => "{$srcType}-{$srcId}-odp-{$od['id']}",
                'tier' => 'distribution',
                'label' => "Distribusi PON 0/{$od['olt_pon_port']} → {$od['code']}",
                'source_type' => $srcType,
                'source_id' => $srcId,
                'target_type' => 'odp',
                'target_id' => $od['id'],
                'length_m' => $dist,
                'state' => $od['status'] === 'warning' || $od['status'] === 'maintenance' ? 'warning' : 'healthy',
            ];
        }

        foreach ($customers as $c) {
            $od = ($c['odp_id'] && isset($odpsById[$c['odp_id']])) ? $odpsById[$c['odp_id']] : null;
            if (!$od || $od['latitude'] === null || $c['latitude'] === null) continue;
            $dist = round(self::haversineMeters($od['latitude'], $od['longitude'], $c['latitude'], $c['longitude']), 1);
            $totalLengthM += $dist;
            $state = !$c['is_online'] ? 'los' : ($c['rx_power_dbm'] <= -27.0 ? 'warning' : 'healthy');
            $links[] = [
                'id' => "odp-{$od['id']}-cust-{$c['id']}",
                'tier' => 'dropcore',
                'label' => "Dropcore Port #{$c['odp_port']} → {$c['customer_code']}",
                'source_type' => 'odp',
                'source_id' => $od['id'],
                'target_type' => 'customer',
                'target_id' => $c['id'],
                'length_m' => $dist,
                'state' => $state,
            ];
        }

        $areas = array_keys($areaSet);
        sort($areas, SORT_NATURAL | SORT_FLAG_CASE);

        Response::ok([
            'summary' => [
                'pop_count' => count($popsById),
                'olt_count' => count($oltsById),
                'odp_count' => count($odpsById),
                'customer_count' => count($customers),
                'mapped_customers' => $mappedCustomers,
                'online_customers' => $onlineCustomers,
                'los_customers' => $losCustomers,
                'link_count' => count($links),
                'total_cable_km' => round($totalLengthM / 1000, 2),
            ],
            'pops' => array_values($popsById),
            'olts' => array_values($oltsById),
            'odps' => array_values($odpsById),
            'customers' => $customers,
            'links' => $links,
            'areas' => $areas,
        ]);
    }

    public function saveFtthMapNodeCoord(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician']);
        $in = Response::input();
        $nodeType = strtolower(trim((string) ($in['node_type'] ?? '')));
        $id = (int) ($in['id'] ?? 0);
        if (!in_array($nodeType, ['pop', 'olt', 'odp', 'customer'], true) || $id <= 0) {
            Response::error('Tipe node dan ID wajib valid (pop/olt/odp/customer).', 422);
        }
        $lat = $in['latitude'] ?? null;
        $lng = $in['longitude'] ?? null;
        if (!self::isValidGeoCoord($lat, $lng)) {
            Response::error('Koordinat GPS tidak valid (Lat -90..90, Lng -180..180).', 422);
        }
        $la = round((float) $lat, 7);
        $ln = round((float) $lng, 7);

        $table = match ($nodeType) {
            'pop' => 'pops',
            'olt' => 'olt_devices',
            'odp' => 'odp_nodes',
            'customer' => 'customers',
        };
        $row = $this->db->queryOne("SELECT * FROM {$table} WHERE id = :id", [':id' => $id]);
        if (!$row) {
            Response::error('Node tidak ditemukan.', 404);
        }
        $rowPop = $nodeType === 'pop' ? (int) $row['id'] : (int) ($row['pop_id'] ?? 0);
        if ($popScope && $rowPop > 0 && $rowPop !== $popScope) {
            Response::error('Akses ditolak: node ini milik POP lain.', 403);
        }

        $this->db->update($table, ['latitude' => $la, 'longitude' => $ln], 'id = :id', [':id' => $id]);
        $lbl = (string) ($row['name'] ?? $row['full_name'] ?? $row['code'] ?? "#{$id}");
        $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'FTTH_MAP_COORD_SAVE', "Update koordinat {$nodeType} {$lbl} -> {$la}, {$ln}", $table, $id);

        Response::ok(['node_type' => $nodeType, 'id' => $id, 'latitude' => $la, 'longitude' => $ln], "Koordinat {$lbl} disimpan & tersinkron ke peta.");
    }

    public function saveFtthMapLink(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician']);
        $in = Response::input();
        $targetType = strtolower(trim((string) ($in['target_type'] ?? '')));
        $targetId = (int) ($in['target_id'] ?? 0);

        if ($targetType === 'odp') {
            $odp = $this->db->queryOne('SELECT id, code, pop_id FROM odp_nodes WHERE id = :id', [':id' => $targetId]);
            if (!$odp) Response::error('ODP tidak ditemukan.', 404);
            if ($popScope && (int) ($odp['pop_id'] ?? 0) !== $popScope) Response::error('Akses ditolak.', 403);
            $oltId = !empty($in['olt_id']) ? (int) $in['olt_id'] : null;
            $ponPort = max(1, min(64, (int) ($in['olt_pon_port'] ?? 1)));
            $oltRow = $oltId ? $this->db->queryOne('SELECT id, name FROM olt_devices WHERE id = :id', [':id' => $oltId]) : null;
            $this->db->update('odp_nodes', [
                'olt_id' => $oltId,
                'olt_name' => $oltRow ? (string) $oltRow['name'] : '',
                'olt_pon_port' => $ponPort,
            ], 'id = :id', [':id' => $targetId]);
            Response::ok(null, "Kabel distribusi ODP {$odp['code']} dihubungkan ke " . ($oltRow ? $oltRow['name'] : 'POP') . " PON 0/{$ponPort}.");
        }

        if ($targetType === 'customer') {
            $cust = $this->db->queryOne('SELECT id, full_name, pop_id, odp_id FROM customers WHERE id = :id', [':id' => $targetId]);
            if (!$cust) Response::error('Pelanggan tidak ditemukan.', 404);
            if ($popScope && (int) ($cust['pop_id'] ?? 0) !== $popScope) Response::error('Akses ditolak.', 403);
            $odpId = !empty($in['odp_id']) ? (int) $in['odp_id'] : null;
            $port = max(0, (int) ($in['odp_port'] ?? 0));
            $oldOdp = !empty($cust['odp_id']) ? (int) $cust['odp_id'] : null;
            $this->db->update('customers', ['odp_id' => $odpId, 'odp_port' => $port], 'id = :id', [':id' => $targetId]);
            if ($oldOdp) $this->recalcOdpUsedPorts($oldOdp);
            if ($odpId) $this->recalcOdpUsedPorts($odpId);
            Response::ok(null, "Kabel dropcore pelanggan '{$cust['full_name']}' diperbarui.");
        }

        Response::error('Target koneksi harus odp atau customer.', 422);
    }
}
