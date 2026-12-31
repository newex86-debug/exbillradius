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
        $period = date('Y-m');
        $lockedPop = (!empty($actor['pop_id']) && ($actor['role'] ?? '') !== 'superadmin') ? (int) $actor['pop_id'] : null;

        $pops = $lockedPop
            ? $this->db->query('SELECT * FROM pops WHERE id = :id ORDER BY code ASC', [':id' => $lockedPop])
            : $this->db->query('SELECT * FROM pops ORDER BY code ASC');

        $totals = [
            'pops_count' => count($pops),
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

            $cStat = $this->db->queryOne(
                "SELECT COUNT(*) AS total,
                        SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_cnt,
                        SUM(CASE WHEN status = 'isolated' THEN 1 ELSE 0 END) AS isolated_cnt,
                        SUM(CASE WHEN is_online = 1 THEN 1 ELSE 0 END) AS online_cnt,
                        COALESCE(AVG(rx_power_dbm), -19.5) AS avg_dbm
                 FROM customers WHERE pop_id = :pid AND status != 'terminated'",
                [':pid' => $pid]
            );

            $mrr = (float) ($this->db->queryOne(
                "SELECT COALESCE(SUM(p.price - c.monthly_discount), 0) AS mrr
                 FROM customers c JOIN packages p ON p.id = c.package_id
                 WHERE c.pop_id = :pid AND c.status IN ('active', 'isolated')",
                [':pid' => $pid]
            )['mrr'] ?? 0);

            $inv = $this->db->queryOne(
                "SELECT COALESCE(SUM(i.total_amount), 0) AS billed,
                        COALESCE(SUM(COALESCE(i.paid_amount, CASE WHEN i.status = 'paid' THEN i.total_amount ELSE 0 END)), 0) AS collected,
                        COALESCE(SUM(CASE WHEN i.status IN ('unpaid','partial','overdue') AND i.total_amount > COALESCE(i.paid_amount, 0) THEN (i.total_amount - COALESCE(i.paid_amount, 0)) ELSE 0 END), 0) AS outstanding
                 FROM invoices i JOIN customers c ON c.id = i.customer_id
                 WHERE c.pop_id = :pid AND i.billing_period = :per",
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

            $pop['metrics'] = [
                'customers_total' => (int) ($cStat['total'] ?? 0),
                'customers_active' => (int) ($cStat['active_cnt'] ?? 0),
                'customers_isolated' => (int) ($cStat['isolated_cnt'] ?? 0),
                'sessions_online' => (int) ($cStat['online_cnt'] ?? 0),
                'avg_rx_dbm' => round((float) ($cStat['avg_dbm'] ?? -19.5), 1),
                'mrr' => round($mrr),
                'billed_month' => round($billed),
                'collected_month' => round($collected),
                'outstanding_month' => round((float) ($inv['outstanding'] ?? 0)),
                'collection_rate' => $billed > 0 ? round(($collected / $billed) * 100, 1) : 100.0,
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
            $totals['total_backbone_gbps'] += (int) ($pop['backbone_gbps'] ?? 0);
        }

        Response::ok([
            'period' => $period,
            'locked_pop_id' => $lockedPop,
            'totals' => $totals,
            'items' => $pops,
        ]);
    }

    public function savePop(array $actor): never
    {
        if (!empty($actor['pop_id']) && ($actor['role'] ?? '') !== 'superadmin') {
            Response::error('Hanya Superadmin Pusat yang dapat menambah atau mengubah POP.', 403);
        }

        $in = Response::input();
        $id = isset($in['id']) && (int) $in['id'] > 0 ? (int) $in['id'] : null;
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

        $rawPopSt = (string) ($in['status'] ?? 'online');
        $data = [
            'code' => $code,
            'name' => $name,
            'city' => $city,
            'address' => trim((string) ($in['address'] ?? '')),
            'pic_name' => trim((string) ($in['pic_name'] ?? '')),
            'pic_phone' => trim((string) ($in['pic_phone'] ?? '')),
            'uplink_provider' => trim((string) ($in['uplink_provider'] ?? 'Metro Ethernet / Fiber')),
            'backbone_gbps' => max(1, (int) ($in['backbone_gbps'] ?? 5)),
            'status' => in_array($rawPopSt, ['online', 'maintenance', 'offline'], true) ? $rawPopSt : 'online',
            'notes' => trim((string) ($in['notes'] ?? '')),
        ];

        if ($id) {
            $this->db->update('pops', $data, 'id = :id', [':id' => $id]);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'POP_UPDATE', "Update POP {$code} ({$name})", 'pop', $id);
            Response::ok(['id' => $id], "Data POP {$code} berhasil diperbarui.");
        }

        $data['created_at'] = date('Y-m-d H:i:s');
        $newId = $this->db->insert('pops', $data);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'POP_CREATE', "Tambah POP baru {$code} ({$name} — {$city})", 'pop', $newId);
        Response::ok(['id' => $newId], "POP baru {$code} ({$name}) berhasil ditambahkan.");
    }

    public function deletePop(int $id, array $actor): never
    {
        if (!empty($actor['pop_id']) && ($actor['role'] ?? '') !== 'superadmin') {
            Response::error('Hanya Superadmin Pusat yang dapat menghapus POP.', 403);
        }
        $usedCust = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM customers WHERE pop_id = :id', [':id' => $id])['c'] ?? 0);
        $usedRouter = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM routers WHERE pop_id = :id', [':id' => $id])['c'] ?? 0);
        $usedOdp = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM odp_nodes WHERE pop_id = :id', [':id' => $id])['c'] ?? 0);
        $usedRes = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM resellers WHERE pop_id = :id', [':id' => $id])['c'] ?? 0);
        if ($usedCust > 0 || $usedRouter > 0 || $usedOdp > 0 || $usedRes > 0) {
            Response::error("POP tidak dapat dihapus karena masih memiliki {$usedCust} pelanggan, {$usedRouter} router, {$usedOdp} ODP, dan {$usedRes} mitra reseller.");
        }
        $this->db->execute('DELETE FROM pops WHERE id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'POP_DELETE', "Menghapus POP ID #{$id}", 'pop', $id);
        Response::ok(null, 'POP berhasil dihapus.');
    }
}
