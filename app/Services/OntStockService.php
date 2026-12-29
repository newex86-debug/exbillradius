<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

class OntStockService
{
    private Database $db;
    private Auth $auth;

    public function __construct(Database $db, Auth $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
    }

    public static function detectVendor(string $ontSerial, string $ontName = ''): string
    {
        $hay = strtoupper(trim($ontSerial . ' ' . $ontName));
        if (str_contains($hay, 'ZTE') || str_starts_with(strtoupper(trim($ontSerial)), 'ZTEG')) {
            return 'ZTE';
        }
        if (str_contains($hay, 'HUAWEI') || str_starts_with(strtoupper(trim($ontSerial)), 'HWTC')) {
            return 'Huawei';
        }
        if (str_contains($hay, 'FIBERHOME') || str_starts_with(strtoupper(trim($ontSerial)), 'FHTT')) {
            return 'FiberHome';
        }
        if (str_contains($hay, 'TP-LINK') || str_contains($hay, 'TPLINK')) {
            return 'TP-Link';
        }
        if (str_contains($hay, 'MIKROTIK')) {
            return 'MikroTik';
        }
        return $ontName !== '' ? strtok($ontName, ' ') : 'ONT';
    }

    /**
     * Recover ONT unit from customer premise into ont_stock_units, clearing active SN/MAC
     * and optionally ensuring ODP port & Static IP are freed.
     * Caller may invoke inside an existing DB transaction via $inTransaction = true.
     */
    public function recoverFromCustomer(
        int $customerId,
        array $opts,
        array $actor,
        ?int $popScope = null,
        bool $inTransaction = false
    ): array {
        $c = $this->db->queryOne('SELECT * FROM customers WHERE id = :id', [':id' => $customerId]);
        if (!$c) {
            throw new \RuntimeException('Pelanggan tidak ditemukan.');
        }
        if ($popScope && $popScope > 0 && !empty($c['pop_id']) && (int) $c['pop_id'] !== $popScope) {
            throw new \RuntimeException('Akses ditolak: pelanggan berada di cabang POP lain.');
        }

        $now = date('Y-m-d H:i:s');
        $actorName = trim((string) ($actor['full_name'] ?? 'Teknisi')) ?: 'Teknisi';
        $actorId = (int) ($actor['id'] ?? 1);

        $rawCond = strtolower(trim((string) ($opts['condition_grade'] ?? 'good')));
        $cond = in_array($rawCond, ['good', 'fair', 'faulty'], true) ? $rawCond : 'good';
        $stockStatus = $cond === 'faulty' ? 'retired' : 'ready';

        $ontSerial = strtoupper(mb_substr(trim((string) ($opts['ont_serial'] ?? ($c['ont_serial'] ?? ''))), 0, 80));
        $ontName = mb_substr(trim((string) ($opts['ont_name'] ?? ($c['ont_name'] ?? ''))), 0, 120);
        $mac = strtoupper(mb_substr(trim((string) ($opts['mac_address'] ?? ($c['mac_address'] ?? ''))), 0, 40));
        $ticketId = !empty($opts['ticket_id']) ? (int) $opts['ticket_id'] : null;
        $notes = mb_substr(trim((string) ($opts['notes'] ?? '')), 0, 350);
        $releaseOdp = !isset($opts['release_odp']) || !empty($opts['release_odp']);
        $releaseIp = !isset($opts['release_static_ip']) || !empty($opts['release_static_ip']);

        $ownTx = false;
        if (!$inTransaction) {
            $this->db->beginTransaction();
            $ownTx = true;
        }

        $stockId = null;
        $odpReleased = false;
        $ipReleased = false;
        $resolvedTickets = 0;

        try {
            if ($ontSerial !== '') {
                $vendor = self::detectVendor($ontSerial, $ontName);
                $existing = $this->db->queryOne(
                    'SELECT id FROM ont_stock_units WHERE LOWER(ont_serial) = LOWER(:sn)',
                    [':sn' => $ontSerial]
                );
                $unitNote = $notes !== ''
                    ? $notes
                    : "Ditarik dari {$c['full_name']} ({$c['customer_code']})";
                $payload = [
                    'ont_serial'           => $ontSerial,
                    'ont_name'             => $ontName,
                    'mac_address'          => $mac,
                    'vendor'               => $vendor,
                    'condition_grade'      => $cond,
                    'status'               => $stockStatus,
                    'source_customer_id'   => $customerId,
                    'source_customer_name' => (string) ($c['full_name'] ?? ''),
                    'source_ticket_id'     => $ticketId,
                    'deployed_customer_id' => null,
                    'deployed_customer_name' => '',
                    'pop_id'               => (int) ($c['pop_id'] ?: 1),
                    'notes'                => $unitNote,
                    'recovered_at'         => $now,
                    'updated_at'           => $now,
                ];
                if ($existing) {
                    $stockId = (int) $existing['id'];
                    $this->db->update('ont_stock_units', $payload, 'id = :id', [':id' => $stockId]);
                } else {
                    $payload['created_at'] = $now;
                    $stockId = $this->db->insert('ont_stock_units', $payload);
                }
            }

            $custUpd = [
                'device_return_status' => 'returned',
                'ont_serial'           => '',
                'ont_serial_enabled'   => 0,
                'mac_address'          => '',
                'mac_address_enabled'  => 0,
            ];
            $oldOdpId = !empty($c['odp_id']) ? (int) $c['odp_id'] : null;
            $oldOdpPort = (int) ($c['odp_port'] ?? 0);
            if ($releaseOdp && ($oldOdpId || $oldOdpPort > 0)) {
                $custUpd['odp_id'] = null;
                $custUpd['odp_port'] = 0;
                $odpReleased = true;
            }
            if ($releaseIp && trim((string) ($c['static_ip'] ?? '')) !== '') {
                $custUpd['static_ip'] = '';
                $ipReleased = true;
            }
            $this->db->update('customers', $custUpd, 'id = :id', [':id' => $customerId]);

            if ($odpReleased && $oldOdpId) {
                $cntRow = $this->db->queryOne(
                    "SELECT COUNT(*) AS cnt FROM (
                        SELECT odp_port AS p FROM customers WHERE odp_id = :oid1 AND status != 'terminated' AND odp_port > 0
                        UNION
                        SELECT odp_port AS p FROM installation_bookings WHERE odp_id = :oid2 AND odp_port_reserved = 1 AND status NOT IN ('activated','cancelled') AND odp_port > 0
                    ) t",
                    [':oid1' => $oldOdpId, ':oid2' => $oldOdpId]
                );
                $this->db->update('odp_nodes', ['used_ports' => (int) ($cntRow['cnt'] ?? 0)], 'id = :id', [':id' => $oldOdpId]);
            }

            $resNoteParts = ['Perangkat ONT telah ditarik oleh ' . $actorName];
            if ($ontSerial !== '') {
                $statusTxt = $stockStatus === 'ready' ? 'Siap Pakai (Stok Ready)' : 'Afkir / Rusak (Retired)';
                $resNoteParts[] = "SN {$ontSerial} ({$cond}) -> {$statusTxt}";
            }
            if ($odpReleased) {
                $resNoteParts[] = 'Port ODP dilepas';
            }
            if ($ipReleased) {
                $resNoteParts[] = 'IP Static dilepas';
            }
            if ($notes !== '') {
                $resNoteParts[] = $notes;
            }
            $resNote = implode(' • ', $resNoteParts);

            if ($ticketId) {
                $this->db->update('tickets', [
                    'status'           => 'resolved',
                    'assigned_to'      => $actorName,
                    'resolution_notes' => $resNote,
                    'resolved_at'      => $now,
                ], 'id = :id', [':id' => $ticketId]);
                $resolvedTickets = 1;
            } else {
                $openPickups = $this->db->query(
                    "SELECT id FROM tickets WHERE customer_id = :cid AND category = 'Penarikan Perangkat' AND status IN ('open', 'in_progress')",
                    [':cid' => $customerId]
                );
                foreach ($openPickups as $ot) {
                    $this->db->update('tickets', [
                        'status'           => 'resolved',
                        'assigned_to'      => $actorName,
                        'resolution_notes' => $resNote,
                        'resolved_at'      => $now,
                    ], 'id = :id', [':id' => (int) $ot['id']]);
                    $resolvedTickets++;
                }
            }

            if ($ownTx) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $this->db->pdo()->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        if ($ontSerial !== '' || $resolvedTickets > 0) {
            $desc = "Penarikan ONT {$c['full_name']} ({$c['customer_code']})"
                . ($ontSerial !== '' ? " SN {$ontSerial} [{$cond} -> {$stockStatus}]" : ' tanpa SN')
                . ($odpReleased ? ' • ODP dilepas' : '')
                . ($ipReleased ? ' • IP dilepas' : '');
            $this->auth->audit($actorId, $actorName, 'ONT_PICKUP_RESTOCK', $desc, 'customer', $customerId);
        }

        return [
            'customer_id'      => $customerId,
            'customer_name'    => (string) ($c['full_name'] ?? ''),
            'stock_id'         => $stockId,
            'ont_serial'       => $ontSerial,
            'ont_name'         => $ontName,
            'condition_grade'  => $cond,
            'stock_status'     => $stockStatus,
            'odp_released'     => $odpReleased,
            'ip_released'      => $ipReleased,
            'resolved_tickets' => $resolvedTickets,
        ];
    }

    public function markDeployedBySerial(
        string $ontSerial,
        int $customerId,
        string $customerName,
        string $ontName = '',
        string $mac = '',
        ?string $now = null
    ): ?array {
        $sn = strtoupper(trim($ontSerial));
        if ($sn === '') {
            return null;
        }
        $unit = $this->db->queryOne(
            'SELECT * FROM ont_stock_units WHERE LOWER(ont_serial) = LOWER(:sn)',
            [':sn' => $sn]
        );
        if (!$unit) {
            return null;
        }
        $ts = $now ?: date('Y-m-d H:i:s');
        $upd = [
            'status'                 => 'deployed',
            'deployed_customer_id'   => $customerId > 0 ? $customerId : null,
            'deployed_customer_name' => $customerName,
            'deployed_at'            => $ts,
            'updated_at'             => $ts,
        ];
        if (trim($ontName) !== '' && empty($unit['ont_name'])) {
            $upd['ont_name'] = trim($ontName);
        }
        if (trim($mac) !== '' && empty($unit['mac_address'])) {
            $upd['mac_address'] = strtoupper(trim($mac));
        }
        $this->db->update('ont_stock_units', $upd, 'id = :id', [':id' => (int) $unit['id']]);
        return array_merge($unit, $upd);
    }

    public function listStock(?int $popScope = null, ?string $status = null): array
    {
        $where = ['1=1'];
        $params = [];
        if ($popScope && $popScope > 0) {
            $where[] = '(u.pop_id = :pid OR u.pop_id IS NULL)';
            $params[':pid'] = $popScope;
        }
        if ($status !== null && $status !== '' && $status !== 'all') {
            $where[] = 'u.status = :st';
            $params[':st'] = $status;
        }
        return $this->db->query(
            "SELECT u.*, p.code AS pop_code, p.city AS pop_city
             FROM ont_stock_units u
             LEFT JOIN pops p ON p.id = u.pop_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY CASE u.status WHEN 'ready' THEN 0 WHEN 'deployed' THEN 1 ELSE 2 END, u.id DESC",
            $params
        );
    }

    public function saveUnit(array $in, array $actor, ?int $popScope = null): array
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc']);
        $id = !empty($in['id']) ? (int) $in['id'] : 0;
        $sn = strtoupper(mb_substr(trim((string) ($in['ont_serial'] ?? '')), 0, 80));
        $ontName = mb_substr(trim((string) ($in['ont_name'] ?? '')), 0, 120);
        $mac = strtoupper(mb_substr(trim((string) ($in['mac_address'] ?? '')), 0, 40));
        $cond = in_array((string) ($in['condition_grade'] ?? 'good'), ['good', 'fair', 'faulty'], true)
            ? (string) $in['condition_grade']
            : 'good';
        $status = in_array((string) ($in['status'] ?? 'ready'), ['ready', 'deployed', 'retired'], true)
            ? (string) $in['status']
            : ($cond === 'faulty' ? 'retired' : 'ready');
        $popId = $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : 1);
        $notes = mb_substr(trim((string) ($in['notes'] ?? '')), 0, 350);

        if ($sn === '') {
            throw new \RuntimeException('Serial Number ONT wajib diisi.');
        }

        $dup = $id > 0
            ? $this->db->queryOne('SELECT id FROM ont_stock_units WHERE LOWER(ont_serial) = LOWER(:sn) AND id != :id', [':sn' => $sn, ':id' => $id])
            : $this->db->queryOne('SELECT id FROM ont_stock_units WHERE LOWER(ont_serial) = LOWER(:sn)', [':sn' => $sn]);
        if ($dup) {
            throw new \RuntimeException("Serial Number '{$sn}' sudah terdaftar di Stok ONT.");
        }

        $now = date('Y-m-d H:i:s');
        $actorName = trim((string) ($actor['full_name'] ?? 'Admin')) ?: 'Admin';
        $actorId = (int) ($actor['id'] ?? 1);
        $vendor = trim((string) ($in['vendor'] ?? '')) ?: self::detectVendor($sn, $ontName);

        $data = [
            'ont_serial'      => $sn,
            'ont_name'        => $ontName,
            'mac_address'     => $mac,
            'vendor'          => $vendor,
            'condition_grade' => $cond,
            'status'          => $status,
            'pop_id'          => $popId,
            'notes'           => $notes,
            'updated_at'      => $now,
        ];
        if ($status === 'ready') {
            $data['deployed_customer_id'] = null;
            $data['deployed_customer_name'] = '';
        }

        if ($id > 0) {
            $ex = $this->db->queryOne('SELECT * FROM ont_stock_units WHERE id = :id', [':id' => $id]);
            if (!$ex) {
                throw new \RuntimeException('Unit Stok ONT tidak ditemukan.');
            }
            if ($popScope && !empty($ex['pop_id']) && (int) $ex['pop_id'] !== $popScope) {
                throw new \RuntimeException('Akses ditolak: unit stok ONT milik cabang POP lain.');
            }
            $this->db->update('ont_stock_units', $data, 'id = :id', [':id' => $id]);
            $this->auth->audit($actorId, $actorName, 'ONT_STOCK_UPDATE', "Update stok ONT {$sn} ({$status})", 'ont_stock', $id);
            return array_merge($ex, $data, ['id' => $id]);
        }

        $data['recovered_at'] = $now;
        $data['created_at'] = $now;
        $newId = $this->db->insert('ont_stock_units', $data);
        $this->auth->audit($actorId, $actorName, 'ONT_STOCK_CREATE', "Tambah stok ONT {$sn} ({$status})", 'ont_stock', $newId);
        return array_merge($data, ['id' => $newId]);
    }

    public function deleteUnit(int $id, array $actor, ?int $popScope = null): array
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        $ex = $this->db->queryOne('SELECT * FROM ont_stock_units WHERE id = :id', [':id' => $id]);
        if (!$ex) {
            throw new \RuntimeException('Unit Stok ONT tidak ditemukan.');
        }
        if ($popScope && !empty($ex['pop_id']) && (int) $ex['pop_id'] !== $popScope) {
            throw new \RuntimeException('Akses ditolak: unit stok ONT milik cabang POP lain.');
        }
        $this->db->execute('DELETE FROM ont_stock_units WHERE id = :id', [':id' => $id]);
        $this->auth->audit((int) ($actor['id'] ?? 1), $actor['full_name'] ?? 'Admin', 'ONT_STOCK_DELETE', "Hapus stok ONT {$ex['ont_serial']}", 'ont_stock', $id);
        return $ex;
    }

    /**
     * Atomic ONT Error Replacement (RMA Swap):
     * 1. Validate customer (not terminated, not hotspot, matches POP scope) & new SN uniqueness.
     * 2. Disposition old ONT SN -> 'retired' (faulty/RMA), 'ready' (reusable), or 'customer_owned'.
     * 3. Update customer ONT serial/model/MAC/Rx Power + append swap log to notes.
     * 4. Mark selected/matching new SN stock unit as 'deployed' cleanly.
     * 5. Close stale ont_remote_sessions & optionally resolve linked trouble ticket.
     * 6. Post-commit clear Calling-Station-Id, sync FreeRADIUS, send PoD/CoA disconnect, and audit.
     */
    public function replaceCustomerOnt(
        int $customerId,
        array $in,
        array $actor,
        ?int $popScope = null,
        ?RadiusService $radius = null
    ): array {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'cs']);

        $cust = $this->db->queryOne('SELECT * FROM customers WHERE id = :id', [':id' => $customerId]);
        if (!$cust) {
            throw new \RuntimeException('Pelanggan tidak ditemukan.');
        }
        if ($popScope && $popScope > 0 && !empty($cust['pop_id']) && (int) $cust['pop_id'] !== $popScope) {
            throw new \RuntimeException('Akses ditolak: pelanggan milik cabang POP lain.');
        }
        if (($cust['status'] ?? '') === 'terminated') {
            throw new \RuntimeException('Pelanggan berstatus Stop Permanen; tidak dapat mengganti ONT.');
        }
        if (strtolower((string) ($cust['service_type'] ?? 'pppoe')) === 'hotspot') {
            throw new \RuntimeException('Ganti ONT hanya berlaku untuk layanan FTTH/PPPoE atau Dedicated.');
        }

        $now = date('Y-m-d H:i:s');
        $actorId = (int) ($actor['id'] ?? 1);
        $actorName = trim((string) ($actor['full_name'] ?? 'Admin')) ?: 'Admin';

        $stockUnitId = (int) ($in['stock_unit_id'] ?? 0);
        $newSerial = strtoupper(mb_substr(trim((string) ($in['new_ont_serial'] ?? $in['ont_serial'] ?? '')), 0, 80));
        $newName = mb_substr(trim((string) ($in['new_ont_name'] ?? $in['ont_name'] ?? '')), 0, 120);
        $newMac = strtoupper(mb_substr(trim((string) ($in['new_mac_address'] ?? $in['mac_address'] ?? '')), 0, 40));
        $rxRaw = $in['rx_power_dbm'] ?? null;
        $newRx = ($rxRaw !== null && $rxRaw !== '') ? (float) $rxRaw : null;

        $oldOntAction = strtolower(trim((string) ($in['old_ont_action'] ?? 'retired')));
        if (!in_array($oldOntAction, ['retired', 'ready', 'customer_owned'], true)) {
            throw new \RuntimeException('Status penarikan ONT lama tidak valid (gunakan retired, ready, atau customer_owned).');
        }
        $reason = mb_substr(trim((string) ($in['reason'] ?? 'ONT error / perangkat bermasalah')), 0, 240);
        if ($reason === '') {
            $reason = 'ONT error / perangkat bermasalah';
        }
        $ticketId = (int) ($in['ticket_id'] ?? 0);
        $syncRadius = !array_key_exists('sync_radius', $in) || !empty($in['sync_radius']);

        $stockUnit = null;
        if ($stockUnitId > 0) {
            $stockUnit = $this->db->queryOne('SELECT * FROM ont_stock_units WHERE id = :id', [':id' => $stockUnitId]);
            if (!$stockUnit) {
                throw new \RuntimeException('Unit stok ONT pengganti tidak ditemukan.');
            }
            if ($popScope && $popScope > 0 && !empty($stockUnit['pop_id']) && (int) $stockUnit['pop_id'] !== $popScope) {
                throw new \RuntimeException('Akses ditolak: unit stok ONT milik cabang POP lain.');
            }
            if (($stockUnit['status'] ?? '') !== 'ready') {
                throw new \RuntimeException("Unit stok ONT {$stockUnit['ont_serial']} tidak berstatus Siap Pakai ({$stockUnit['status']}).");
            }
            if ($newSerial === '') {
                $newSerial = strtoupper(trim((string) ($stockUnit['ont_serial'] ?? '')));
            }
            if ($newName === '') {
                $newName = trim((string) ($stockUnit['ont_name'] ?? ''));
            }
            if ($newMac === '') {
                $newMac = strtoupper(trim((string) ($stockUnit['mac_address'] ?? '')));
            }
        }

        if ($newSerial === '') {
            throw new \RuntimeException('Serial Number (SN) ONT pengganti wajib diisi atau dipilih dari stok siap pakai.');
        }

        $oldSerial = strtoupper(trim((string) ($cust['ont_serial'] ?? '')));
        $oldName = trim((string) ($cust['ont_name'] ?? ''));
        $oldMac = strtoupper(trim((string) ($cust['mac_address'] ?? '')));

        if ($oldSerial !== '' && strcasecmp($newSerial, $oldSerial) === 0) {
            throw new \RuntimeException("SN ONT pengganti sama dengan SN yang sedang terpasang ({$oldSerial}).");
        }

        $dupCust = $this->db->queryOne(
            "SELECT id, customer_code, full_name FROM customers WHERE UPPER(TRIM(COALESCE(ont_serial, ''))) = :sn AND id != :cid AND status != 'terminated' LIMIT 1",
            [':sn' => $newSerial, ':cid' => $customerId]
        );
        if ($dupCust) {
            throw new \RuntimeException("SN {$newSerial} masih tercatat terpasang pada pelanggan {$dupCust['full_name']} ({$dupCust['customer_code']}).");
        }

        if (!$stockUnit) {
            $foundUnit = $this->db->queryOne(
                'SELECT * FROM ont_stock_units WHERE LOWER(ont_serial) = LOWER(:sn)',
                [':sn' => $newSerial]
            );
            if ($foundUnit) {
                if ($popScope && $popScope > 0 && !empty($foundUnit['pop_id']) && (int) $foundUnit['pop_id'] !== $popScope) {
                    throw new \RuntimeException('Akses ditolak: SN ONT pengganti milik stok cabang POP lain.');
                }
                if (($foundUnit['status'] ?? '') === 'retired') {
                    throw new \RuntimeException("SN {$newSerial} berstatus Afkir/Rusak (Retired) di gudang stok. Ubah statusnya ke Siap Pakai dahulu jika sudah diperbaiki.");
                }
                if (($foundUnit['status'] ?? '') === 'deployed' && (int) ($foundUnit['deployed_customer_id'] ?? 0) !== $customerId) {
                    throw new \RuntimeException("SN {$newSerial} di gudang masih berstatus terpasang pada pelanggan lain ({$foundUnit['deployed_customer_name']}).");
                }
                if (($foundUnit['status'] ?? '') === 'ready') {
                    $stockUnit = $foundUnit;
                    $stockUnitId = (int) $foundUnit['id'];
                    if ($newName === '') {
                        $newName = trim((string) ($foundUnit['ont_name'] ?? ''));
                    }
                    if ($newMac === '') {
                        $newMac = strtoupper(trim((string) ($foundUnit['mac_address'] ?? '')));
                    }
                }
            }
        }

        $ticket = null;
        if ($ticketId > 0) {
            $ticket = $this->db->queryOne('SELECT * FROM tickets WHERE id = :id', [':id' => $ticketId]);
            if (!$ticket) {
                throw new \RuntimeException('Tiket gangguan terkait tidak ditemukan.');
            }
            if (!empty($ticket['customer_id']) && (int) $ticket['customer_id'] !== $customerId) {
                throw new \RuntimeException('Tiket gangguan tidak cocok dengan pelanggan yang dipilih.');
            }
        }

        if ($newName === '') {
            $newName = self::detectVendor($newSerial);
        }

        $oldStockId = null;
        $newStockId = null;
        $ticketResolved = false;

        $this->db->beginTransaction();
        try {
            // 1. Catat disposisi ONT lama ke ont_stock_units bila memiliki SN
            if ($oldSerial !== '') {
                $existingOld = $this->db->queryOne(
                    'SELECT * FROM ont_stock_units WHERE LOWER(ont_serial) = LOWER(:sn)',
                    [':sn' => $oldSerial]
                );
                if ($oldOntAction !== 'customer_owned') {
                    $oldStatus = $oldOntAction === 'ready' ? 'ready' : 'retired';
                    $oldCond = $oldOntAction === 'ready' ? 'fair' : 'faulty';
                    $oldLabel = $oldStatus === 'retired' ? 'Afkir/RMA' : 'Cadangan Layak Pakai';
                    $oldPayload = [
                        'ont_serial'             => $oldSerial,
                        'ont_name'               => $oldName,
                        'mac_address'            => $oldMac,
                        'vendor'                 => self::detectVendor($oldSerial, $oldName),
                        'condition_grade'        => $oldCond,
                        'status'                 => $oldStatus,
                        'source_customer_id'     => $customerId,
                        'source_customer_name'   => (string) ($cust['full_name'] ?? ''),
                        'source_ticket_id'       => $ticketId > 0 ? $ticketId : null,
                        'deployed_customer_id'   => null,
                        'deployed_customer_name' => '',
                        'pop_id'                 => (int) ($cust['pop_id'] ?: 1),
                        'notes'                  => "Cabutan Ganti ONT Error ({$oldLabel}) dari {$cust['full_name']} ({$cust['customer_code']}): {$reason}",
                        'recovered_at'           => $now,
                        'updated_at'             => $now,
                    ];
                    if ($existingOld) {
                        $oldStockId = (int) $existingOld['id'];
                        $this->db->update('ont_stock_units', $oldPayload, 'id = :id', [':id' => $oldStockId]);
                    } else {
                        $oldPayload['created_at'] = $now;
                        $oldStockId = $this->db->insert('ont_stock_units', $oldPayload);
                    }
                } elseif ($existingOld && (int) ($existingOld['deployed_customer_id'] ?? 0) === $customerId) {
                    $oldStockId = (int) $existingOld['id'];
                    $this->db->update('ont_stock_units', [
                        'status'                 => 'retired',
                        'deployed_customer_id'   => null,
                        'deployed_customer_name' => '',
                        'notes'                  => "ONT milik pelanggan dilepas saat swap ({$cust['full_name']}): {$reason}",
                        'updated_at'             => $now,
                    ], 'id = :id', [':id' => $oldStockId]);
                }
            }

            // 2. Perbarui data perangkat pada pelanggan
            $oldLabelStr = $oldSerial !== '' ? $oldSerial : '-';
            $swapEntry = '[' . substr($now, 0, 16) . " • {$actorName}] Ganti ONT: {$oldLabelStr} → {$newSerial}"
                . ($newMac !== '' ? " (MAC {$newMac})" : '')
                . " — {$reason}";
            $prevNotes = trim((string) ($cust['notes'] ?? ''));
            $updatedNotes = $prevNotes !== '' ? ($prevNotes . "\n" . $swapEntry) : $swapEntry;

            $custUpd = [
                'ont_serial'           => $newSerial,
                'ont_serial_enabled'   => 1,
                'ont_name'             => $newName,
                'mac_address'          => $newMac,
                'mac_address_enabled'  => $newMac !== '' ? 1 : 0,
                'device_return_status' => 'active',
                'notes'                => $updatedNotes,
            ];
            if ($newRx !== null) {
                $custUpd['rx_power_dbm'] = $newRx;
            }
            $this->db->update('customers', $custUpd, 'id = :id', [':id' => $customerId]);

            // 3. Tandai unit stok pengganti menjadi terpasang (deployed)
            if ($stockUnit) {
                $deployedUnit = $this->markDeployedBySerial(
                    $newSerial,
                    $customerId,
                    (string) ($cust['full_name'] ?? ''),
                    $newName,
                    $newMac,
                    $now
                );
                $newStockId = (int) ($deployedUnit['id'] ?? $stockUnit['id']);
            }

            // 4. Tutup sesi Remote ONT lama yang terbuka agar tidak menuju IP/perangkat lama
            $this->db->execute(
                "UPDATE ont_remote_sessions SET tunnel_status = 'closed', closed_at = :ca WHERE customer_id = :cid AND closed_at IS NULL",
                [':ca' => $now, ':cid' => $customerId]
            );

            // 5. Jika dipicu dari tiket gangguan, selesaikan tiket secara otomatis
            if ($ticket && !in_array((string) ($ticket['status'] ?? ''), ['resolved', 'closed'], true)) {
                $resNote = "Ganti ONT selesai oleh {$actorName}: {$oldLabelStr} → {$newSerial}"
                    . ($newMac !== '' ? " (MAC {$newMac})" : '')
                    . ($newRx !== null ? " • Rx {$newRx} dBm" : '')
                    . " • Alasan: {$reason}";
                $this->db->update('tickets', [
                    'status'           => 'resolved',
                    'assigned_to'      => $actorName,
                    'resolution_notes' => $resNote,
                    'resolved_at'      => $now,
                ], 'id = :id', [':id' => $ticketId]);
                $ticketResolved = true;
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        // 6. Sinkronisasi FreeRADIUS & Reset MAC Binding + CoA Disconnect pasca-commit
        $radiusSynced = false;
        $coaTriggered = false;
        if ($syncRadius) {
            foreach ([$cust['pppoe_username'] ?? '', $cust['bonus_hotspot_username'] ?? ''] as $u) {
                $uClean = trim((string) $u);
                if ($uClean !== '') {
                    $this->db->execute(
                        "DELETE FROM radcheck WHERE LOWER(username) = LOWER(:u) AND attribute = 'Calling-Station-Id'",
                        [':u' => $uClean]
                    );
                }
            }
            if ($radius) {
                $radius->syncCustomer($customerId);
                $radiusSynced = true;
                $pppoeUser = trim((string) ($cust['pppoe_username'] ?? ''));
                if ($pppoeUser !== '') {
                    try {
                        $coaRes = $radius->sendCoaDisconnect($pppoeUser, 'ONT-Replacement-Swap');
                        $coaTriggered = true;
                        // Pada mode simulasi non-live, pertahankan status online pelanggan aktif agar tidak tampil offline palsu
                        if (($cust['status'] ?? '') === 'active' && ($coaRes['mode'] ?? '') !== 'live') {
                            $this->db->update('customers', ['is_online' => 1], 'id = :id', [':id' => $customerId]);
                        }
                    } catch (\Throwable $ignored) {
                    }
                }
            }
        }

        $actionLbl = match ($oldOntAction) {
            'ready' => 'ONT lama -> Stok Ready',
            'customer_owned' => 'ONT lama milik pelanggan',
            default => 'ONT lama -> Afkir/RMA',
        };
        $this->auth->audit(
            $actorId,
            $actorName,
            'CUSTOMER_ONT_REPLACE',
            "Ganti ONT {$cust['full_name']} ({$cust['customer_code']}): SN {$oldLabelStr} → {$newSerial} [{$actionLbl}] • {$reason}",
            'customer',
            $customerId
        );

        return [
            'customer_id'     => $customerId,
            'customer_name'   => (string) ($cust['full_name'] ?? ''),
            'customer_code'   => (string) ($cust['customer_code'] ?? ''),
            'old_ont_serial'  => $oldSerial,
            'old_ont_action'  => $oldOntAction,
            'old_stock_id'    => $oldStockId,
            'new_ont_serial'  => $newSerial,
            'new_ont_name'    => $newName,
            'new_mac_address' => $newMac,
            'rx_power_dbm'    => $newRx ?? (float) ($cust['rx_power_dbm'] ?? -19.8),
            'new_stock_id'    => $newStockId,
            'ticket_resolved' => $ticketResolved,
            'radius_synced'   => $radiusSynced,
            'coa_triggered'   => $coaTriggered,
        ];
    }
}
