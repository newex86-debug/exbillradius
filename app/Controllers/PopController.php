<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;

class PopController
{
    private Database $db;
    private Auth $auth;

    public function __construct(Database $db, Auth $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
    }

    public function listPops(array $actor): never
    {
        $rawPeriod = trim((string) ($_GET['period'] ?? date('Y-m')));
        $period = preg_match('/^\d{4}-\d{2}$/', $rawPeriod) ? $rawPeriod : date('Y-m');
        $lockedPop = (!empty($actor['pop_id']) && strtolower((string) ($actor['role'] ?? '')) !== 'superadmin') ? (int) $actor['pop_id'] : null;
        $canManage = strtolower((string) ($actor['role'] ?? '')) === 'superadmin' && empty($actor['pop_id']);

        $pops = $lockedPop
            ? $this->db->query('SELECT * FROM pops WHERE id = :id ORDER BY code ASC', [':id' => $lockedPop])
            : $this->db->query('SELECT * FROM pops ORDER BY code ASC');

        $totals = [
            'pops_count' => count($pops),
            'online_pops_count' => 0,
            'total_mrr' => 0,
            'total_collected' => 0,
            'total_expense' => 0,
            'total_profit' => 0,
            'total_customers' => 0,
            'total_online' => 0,
            'total_backbone_gbps' => 0,
        ];

        foreach ($pops as &$pop) {
            $pid = (int) $pop['id'];
            $popSt = strtolower(trim((string) ($pop['status'] ?? 'online')));
            if ($popSt === 'online') {
                $totals['online_pops_count']++;
            }

            $cStat = $this->db->queryOne(
                "SELECT COUNT(*) AS total,
                        SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_cnt,
                        SUM(CASE WHEN status = 'isolated' THEN 1 ELSE 0 END) AS isolated_cnt,
                        SUM(CASE WHEN status = 'suspended' THEN 1 ELSE 0 END) AS suspended_cnt,
                        SUM(CASE WHEN is_online = 1 THEN 1 ELSE 0 END) AS online_cnt,
                        AVG(rx_power_dbm) AS avg_dbm
                 FROM customers WHERE pop_id = :pid AND COALESCE(status, 'active') != 'terminated'",
                [':pid' => $pid]
            );

            $mrr = (float) ($this->db->queryOne(
                "SELECT COALESCE(SUM(CASE WHEN (p.price - COALESCE(c.monthly_discount, 0)) > 0 THEN (p.price - COALESCE(c.monthly_discount, 0)) ELSE 0 END), 0) AS mrr
                 FROM customers c JOIN packages p ON p.id = c.package_id
                 WHERE c.pop_id = :pid AND c.status IN ('active', 'isolated') AND COALESCE(c.is_free, 0) = 0",
                [':pid' => $pid]
            )['mrr'] ?? 0);

            $inv = $this->db->queryOne(
                "SELECT COALESCE(SUM(i.total_amount), 0) AS billed,
                        COALESCE(SUM(COALESCE(i.paid_amount, CASE WHEN i.status = 'paid' THEN i.total_amount ELSE 0 END)), 0) AS collected,
                        COALESCE(SUM(CASE WHEN i.status IN ('unpaid','partial','overdue') AND i.total_amount > COALESCE(i.paid_amount, 0) THEN (i.total_amount - COALESCE(i.paid_amount, 0)) ELSE 0 END), 0) AS outstanding
                 FROM invoices i JOIN customers c ON c.id = i.customer_id
                 WHERE c.pop_id = :pid AND i.billing_period = :per AND COALESCE(i.status, 'unpaid') != 'cancelled'",
                [':pid' => $pid, ':per' => $period]
            );

            $exp = (float) ($this->db->queryOne(
                "SELECT COALESCE(SUM(amount), 0) AS s FROM expenses WHERE pop_id = :pid AND expense_date LIKE :per",
                [':pid' => $pid, ':per' => $period . '%']
            )['s'] ?? 0);

            $rStat = $this->db->queryOne(
                "SELECT COUNT(*) AS cnt, COALESCE(SUM(rx_mbps), 0) AS rx, COALESCE(SUM(tx_mbps), 0) AS tx
                 FROM routers WHERE pop_id = :pid",
                [':pid' => $pid]
            );

            $odpCnt = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM odp_nodes WHERE pop_id = :pid', [':pid' => $pid])['c'] ?? 0);
            $openTkt = (int) ($this->db->queryOne(
                "SELECT COUNT(*) AS c FROM tickets t JOIN customers c ON c.id = t.customer_id WHERE c.pop_id = :pid AND t.status IN ('open','in_progress')",
                [':pid' => $pid]
            )['c'] ?? 0);

            $billed = (float) ($inv['billed'] ?? 0);
            $collected = (float) ($inv['collected'] ?? 0);
            $profit = round($collected - $exp);
            $collectionRate = $billed > 0 ? min(100.0, round(($collected / $billed) * 100, 1)) : 0.0;

            $pop['metrics'] = [
                'customers_total' => (int) ($cStat['total'] ?? 0),
                'customers_active' => (int) ($cStat['active_cnt'] ?? 0),
                'customers_isolated' => (int) ($cStat['isolated_cnt'] ?? 0),
                'customers_suspended' => (int) ($cStat['suspended_cnt'] ?? 0),
                'sessions_online' => (int) ($cStat['online_cnt'] ?? 0),
                'avg_rx_dbm' => $cStat['avg_dbm'] !== null ? round((float) $cStat['avg_dbm'], 1) : null,
                'mrr' => round($mrr),
                'billed_month' => round($billed),
                'collected_month' => round($collected),
                'outstanding_month' => round((float) ($inv['outstanding'] ?? 0)),
                'collection_rate' => $collectionRate,
                'expense_month' => round($exp),
                'net_profit_month' => $profit,
                'routers_count' => (int) ($rStat['cnt'] ?? 0),
                'odps_count' => $odpCnt,
                'rx_mbps' => round((float) ($rStat['rx'] ?? 0), 1),
                'tx_mbps' => round((float) ($rStat['tx'] ?? 0), 1),
                'open_tickets' => $openTkt,
            ];

            $totals['total_mrr'] += round($mrr);
            $totals['total_collected'] += round($collected);
            $totals['total_expense'] += round($exp);
            $totals['total_profit'] += $profit;
            $totals['total_customers'] += (int) ($cStat['total'] ?? 0);
            $totals['total_online'] += (int) ($cStat['online_cnt'] ?? 0);
            if ($popSt !== 'offline') {
                $totals['total_backbone_gbps'] += (int) ($pop['backbone_gbps'] ?? 0);
            }
        }

        Response::ok([
            'period' => $period,
            'locked_pop_id' => $lockedPop,
            'can_manage' => $canManage,
            'totals' => $totals,
            'items' => $pops,
        ]);
    }

    public function savePop(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin']);
        if (!empty($actor['pop_id'])) {
            Response::error('Hanya Superadmin Pusat yang dapat menambah atau mengubah POP.', 403);
        }

        $in = Response::input();
        $id = isset($in['id']) && (int) $in['id'] > 0 ? (int) $in['id'] : null;
        if ($id !== null) {
            $existing = $this->db->queryOne('SELECT id, status FROM pops WHERE id = :id', [':id' => $id]);
            if (!$existing) {
                Response::error('Data POP tidak ditemukan.', 404);
            }
        }
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        $name = trim((string) ($in['name'] ?? ''));
        $city = trim((string) ($in['city'] ?? ''));
        if ($code === '' || $name === '' || $city === '') {
            Response::error('Kode POP, Nama POP, dan Kota wajib diisi.', 400);
        }
        $dupPop = $id
            ? $this->db->queryOne('SELECT id, name FROM pops WHERE UPPER(code) = :c AND id != :id', [':c' => $code, ':id' => $id])
            : $this->db->queryOne('SELECT id, name FROM pops WHERE UPPER(code) = :c', [':c' => $code]);
        if ($dupPop) {
            Response::error("Kode POP '{$code}' sudah digunakan oleh '{$dupPop['name']}'.", 400);
        }

        $rawPopSt = strtolower(trim((string) ($in['status'] ?? ($existing['status'] ?? 'online'))));
        $data = [
            'code' => mb_substr($code, 0, 30),
            'name' => mb_substr($name, 0, 120),
            'city' => mb_substr($city, 0, 80),
            'address' => trim((string) ($in['address'] ?? '')),
            'pic_name' => trim((string) ($in['pic_name'] ?? '')),
            'pic_phone' => trim((string) ($in['pic_phone'] ?? '')),
            'uplink_provider' => trim((string) ($in['uplink_provider'] ?? 'Metro Ethernet / Fiber')),
            'backbone_gbps' => min(10000, max(1, (int) ($in['backbone_gbps'] ?? 5))),
            'status' => in_array($rawPopSt, ['online', 'maintenance', 'offline'], true) ? $rawPopSt : 'online',
            'notes' => trim((string) ($in['notes'] ?? '')),
        ];

        if ($id) {
            $this->db->update('pops', $data, 'id = :id', [':id' => $id]);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'POP_UPDATE', "Update POP {$code} ({$name}) [status={$data['status']}]", 'pop', $id);
            Response::ok(['id' => $id], "Data POP {$code} berhasil diperbarui.");
        }

        $data['created_at'] = date('Y-m-d H:i:s');
        $newId = $this->db->insert('pops', $data);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'POP_CREATE', "Tambah POP baru {$code} ({$name} — {$city})", 'pop', $newId);
        Response::ok(['id' => $newId], "POP baru {$code} ({$name}) berhasil ditambahkan.");
    }

    public function deletePop(int $id, array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin']);
        if (!empty($actor['pop_id'])) {
            Response::error('Hanya Superadmin Pusat yang dapat menghapus POP.', 403);
        }
        $popRow = $this->db->queryOne('SELECT id, code, name FROM pops WHERE id = :id', [':id' => $id]);
        if (!$popRow) {
            Response::error('Data POP tidak ditemukan.', 404);
        }
        $popCount = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM pops')['c'] ?? 0);
        if ($popCount <= 1) {
            Response::error('Minimal harus ada 1 POP aktif di sistem.', 400);
        }
        $usedCust = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM customers WHERE pop_id = :id', [':id' => $id])['c'] ?? 0);
        $usedRouter = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM routers WHERE pop_id = :id', [':id' => $id])['c'] ?? 0);
        $usedOdp = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM odp_nodes WHERE pop_id = :id', [':id' => $id])['c'] ?? 0);
        $usedRes = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM resellers WHERE pop_id = :id', [':id' => $id])['c'] ?? 0);
        $usedArea = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM master_areas WHERE pop_id = :id', [':id' => $id])['c'] ?? 0);
        $usedEmp = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM employees WHERE pop_id = :id', [':id' => $id])['c'] ?? 0);
        $usedExp = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM expenses WHERE pop_id = :id', [':id' => $id])['c'] ?? 0);
        if ($usedCust > 0 || $usedRouter > 0 || $usedOdp > 0 || $usedRes > 0 || $usedArea > 0 || $usedEmp > 0 || $usedExp > 0) {
            Response::error("POP {$popRow['code']} tidak dapat dihapus karena masih terhubung dengan {$usedCust} pelanggan, {$usedRouter} router, {$usedOdp} ODP, {$usedRes} reseller, {$usedEmp} karyawan, dan {$usedExp} catatan pengeluaran.");
        }
        $this->db->execute('DELETE FROM pops WHERE id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'POP_DELETE', "Menghapus POP {$popRow['code']} ({$popRow['name']})", 'pop', $id);
        Response::ok(null, "POP {$popRow['code']} berhasil dihapus.");
    }
}
