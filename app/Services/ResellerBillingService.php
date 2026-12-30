<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

/**
 * Penagihan Reseller Service — Enterprise Kasbon & Konsinyasi Deposit Collection Engine.
 * Supports full/partial payments, promise-to-pay, consignment tracking, and bi-directional sync with voucher batches.
 */
class ResellerBillingService
{
    private Database $db;
    private Auth $auth;

    public function __construct(Database $db, Auth $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
    }

    /**
     * Generate a guaranteed unique bill number like INV-202612-1865.
     */
    public function nextBillNo(): string
    {
        $ym = date('Ym');
        for ($i = 0; $i < 15; $i++) {
            $cand = 'INV-' . $ym . '-' . random_int(1000, 9999);
            if (!$this->db->queryOne('SELECT id FROM reseller_bills WHERE bill_no = :n', [':n' => $cand])) {
                return $cand;
            }
        }
        return 'INV-' . $ym . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
    }

    /**
     * Ensure any voucher batches issued to resellers with kasbon/konsinyasi also have a corresponding reseller_bills row.
     */
    public function syncVoucherBatchesToBills(): void
    {
        $missing = $this->db->query(
            "SELECT v.batch_code,
                    MAX(v.reseller_id) AS reseller_id,
                    MAX(v.reseller_name) AS reseller_name,
                    MAX(v.reseller_pay_method) AS reseller_pay_method,
                    MAX(v.kasbon_status) AS kasbon_status,
                    MAX(v.kasbon_paid_at) AS kasbon_paid_at,
                    MAX(v.reseller_commission_pct) AS comm_pct,
                    MAX(v.comment) AS comment,
                    MAX(v.created_at) AS created_at,
                    MAX(p.name) AS package_name,
                    COUNT(*) AS voucher_count,
                    COALESCE(SUM(v.price), 0) AS gross_total
             FROM vouchers v
             LEFT JOIN packages p ON p.id = v.package_id
             WHERE COALESCE(v.is_kasbon, 0) = 1
               AND COALESCE(v.reseller_name, '') != ''
               AND NOT EXISTS (SELECT 1 FROM reseller_bills rb WHERE rb.batch_code = v.batch_code AND rb.batch_code != '')
             GROUP BY v.batch_code"
        );
        if (empty($missing)) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        foreach ($missing as $m) {
            $gross = (float) ($m['gross_total'] ?? 0);
            $commPct = max(0.0, (float) ($m['comm_pct'] ?? 0));
            $net = round(max(0.0, $gross - ($gross * ($commPct / 100))), 2);
            if ($net <= 0) {
                continue;
            }
            $rid = !empty($m['reseller_id']) ? (int) $m['reseller_id'] : null;
            $ag = $rid
                ? $this->db->queryOne('SELECT id, name, phone, area, pop_id FROM resellers WHERE id = :id', [':id' => $rid])
                : $this->db->queryOne('SELECT id, name, phone, area, pop_id FROM resellers WHERE LOWER(name) = LOWER(:n) LIMIT 1', [':n' => $m['reseller_name']]);

            $createdDate = substr((string) ($m['created_at'] ?? $now), 0, 10) ?: date('Y-m-d');
            $isPaid = ($m['kasbon_status'] ?? 'unpaid') === 'paid';
            $billType = ($m['reseller_pay_method'] ?? '') === 'konsinyasi' ? 'konsinyasi' : 'kasbon';

            $this->db->insert('reseller_bills', [
                'bill_no'        => $this->nextBillNo(),
                'reseller_id'    => $ag ? (int) $ag['id'] : $rid,
                'reseller_name'  => (string) ($ag['name'] ?? $m['reseller_name']),
                'reseller_phone' => (string) ($ag['phone'] ?? ''),
                'collector_name' => 'Admin',
                'area'           => (string) ($ag['area'] ?? ''),
                'pop_id'         => (int) ($ag['pop_id'] ?? 1),
                'bill_type'      => $billType,
                'batch_code'     => (string) $m['batch_code'],
                'voucher_count'  => (int) $m['voucher_count'],
                'package_name'   => (string) ($m['package_name'] ?? 'Hotspot Voucher'),
                'total_amount'   => $net,
                'paid_amount'    => $isPaid ? $net : 0,
                'order_date'     => $createdDate,
                'due_date'       => date('Y-m-d', strtotime($createdDate . ' +2 days')),
                'status'         => $isPaid ? 'paid' : 'unpaid',
                'paid_at'        => $isPaid ? ($m['kasbon_paid_at'] ?: $now) : null,
                'notes'          => (string) ($m['comment'] ?? ''),
                'created_by'     => 'Auto-Sync',
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
        }
    }

    /**
     * Load all enriched bills + tab counts + reseller transactions for Penagihan Reseller view and print.
     */
    public function listDashboard(?int $popId = null, array $filters = []): array
    {
        $this->syncVoucherBatchesToBills();

        $areaFilter = trim((string) ($filters['area'] ?? 'all'));
        $dueFrom = trim((string) ($filters['due_from'] ?? ''));
        $dueTo = trim((string) ($filters['due_to'] ?? ''));
        $q = strtolower(trim((string) ($filters['q'] ?? '')));
        $tab = trim((string) ($filters['tab'] ?? 'unpaid'));

        $where = ["rb.status != 'void'"];
        $params = [];
        if ($popId) {
            $where[] = 'rb.pop_id = :pid';
            $params[':pid'] = $popId;
        }
        $sqlWhere = implode(' AND ', $where);

        $rawRows = $this->db->query(
            "SELECT rb.*, r.code AS reseller_code, r.balance AS reseller_balance,
                    r.phone AS ag_phone, r.area AS ag_area, pop.name AS pop_name, pop.code AS pop_code
             FROM reseller_bills rb
             LEFT JOIN resellers r ON r.id = rb.reseller_id
             LEFT JOIN pops pop ON pop.id = rb.pop_id
             WHERE {$sqlWhere}
             ORDER BY
               CASE WHEN rb.status = 'paid' THEN 1 ELSE 0 END ASC,
               rb.due_date ASC,
               rb.id DESC",
            $params
        );

        // Fetch voucher sold/unused counts keyed by batch_code cleanly
        $batchStats = [];
        $vRows = $this->db->query(
            "SELECT batch_code,
                    COUNT(*) AS tot,
                    SUM(CASE WHEN status IN ('active', 'used') THEN 1 ELSE 0 END) AS used_cnt,
                    SUM(CASE WHEN status = 'unused' THEN 1 ELSE 0 END) AS unused_cnt
             FROM vouchers
             WHERE COALESCE(batch_code, '') != ''
             GROUP BY batch_code"
        );
        foreach ($vRows as $vr) {
            $batchStats[(string) $vr['batch_code']] = $vr;
        }

        // Fetch pending settlement totals per bill to guard against duplicate submissions
        $pendingByBill = [];
        $pendRows = $this->db->query(
            "SELECT bill_id, COALESCE(SUM(amount), 0) AS pending_amt, COUNT(*) AS pending_cnt
             FROM reseller_bill_payments
             WHERE validation_status = 'pending'
             GROUP BY bill_id"
        );
        foreach ($pendRows as $pr) {
            $pendingByBill[(int) $pr['bill_id']] = [
                'amount' => round((float) ($pr['pending_amt'] ?? 0), 2),
                'count' => (int) ($pr['pending_cnt'] ?? 0),
            ];
        }

        $today = date('Y-m-d');
        $todayTs = strtotime($today);

        $areasMap = [];
        $counts = [
            'unpaid'              => 0,
            'today'               => 0,
            'upcoming'            => 0,
            'due_today'           => 0,
            'overdue'             => 0,
            'partial'             => 0,
            'promised'            => 0,
            'paid'                => 0,
            'konsinyasi'          => 0,
            'transactions'        => 0,
            'pending_settlements' => 0,
        ];
        $summary = [
            'unpaid_total'               => 0.0,
            'today_total'                => 0.0,
            'upcoming_total'             => 0.0,
            'tomorrow_due_count'         => 0,
            'tomorrow_due_total'         => 0.0,
            'due_today_total'            => 0.0,
            'overdue_total'              => 0.0,
            'paid_total'                 => 0.0,
            'konsinyasi_total'           => 0.0,
            'collected_today'            => 0.0,
            'pending_settlements_total'  => 0.0,
            'pending_kasbon_count'       => 0,
            'pending_konsinyasi_count'   => 0,
            'validated_today_amount'     => 0.0,
            'validated_today_count'      => 0,
            'validated_month_amount'     => 0.0,
            'validated_month_count'      => 0,
            'validated_total_amount'     => 0.0,
            'validated_total_count'      => 0,
            'validated_kasbon_count'     => 0,
            'validated_konsinyasi_count' => 0,
        ];

        $baseFiltered = [];
        foreach ($rawRows as $r) {
            $areaVal = trim((string) ($r['area'] ?: ($r['ag_area'] ?: ($r['pop_name'] ?? ''))));
            if ($areaVal !== '') {
                $areasMap[$areaVal] = true;
            }
            $r['effective_area'] = $areaVal;
            $r['effective_phone'] = trim((string) ($r['reseller_phone'] ?: ($r['ag_phone'] ?? '')));

            $total = round((float) $r['total_amount'], 2);
            $paid = round((float) $r['paid_amount'], 2);
            $remaining = max(0.0, round($total - $paid, 2));
            $pendInfo = $pendingByBill[(int) $r['id']] ?? ['amount' => 0.0, 'count' => 0];
            $r['pending_amount'] = $pendInfo['amount'];
            $r['pending_count'] = $pendInfo['count'];
            $r['claimable_remaining'] = max(0.0, round($remaining - $pendInfo['amount'], 2));
            $r['remaining_amount'] = $remaining;

            $dueTs = strtotime((string) $r['due_date']) ?: $todayTs;
            $daysDiff = (int) round(($dueTs - $todayTs) / 86400);
            $r['days_diff'] = $daysDiff;

            $isPaid = $r['status'] === 'paid' || $remaining <= 0.01;
            $r['is_open'] = !$isPaid;
            $r['is_due_today'] = !$isPaid && $daysDiff === 0;
            $r['is_overdue'] = !$isPaid && $daysDiff < 0;
            $r['is_upcoming'] = !$isPaid && $daysDiff > 0;
            $r['is_partial'] = !$isPaid && $paid > 0.01;
            $r['is_promised'] = !$isPaid && !empty($r['promised_date']);
            $r['is_order_today'] = (string) ($r['order_date'] ?? '') === $today;

            if (!empty($r['batch_code']) && isset($batchStats[$r['batch_code']])) {
                $bs = $batchStats[$r['batch_code']];
                $r['sold_vouchers'] = (int) ($bs['used_cnt'] ?? 0);
                $r['unused_vouchers'] = (int) ($bs['unused_cnt'] ?? 0);
            } else {
                $r['sold_vouchers'] = 0;
                $r['unused_vouchers'] = (int) ($r['voucher_count'] ?? 0);
            }

            // Apply global top filters (area, due_from, due_to, q)
            if ($areaFilter !== '' && $areaFilter !== 'all' && strcasecmp($areaVal, $areaFilter) !== 0) {
                continue;
            }
            if ($dueFrom !== '' && (string) $r['due_date'] < $dueFrom) {
                continue;
            }
            if ($dueTo !== '' && (string) $r['due_date'] > $dueTo) {
                continue;
            }
            if ($q !== '') {
                $hay = strtolower(implode(' ', [
                    $r['bill_no'] ?? '',
                    $r['reseller_name'] ?? '',
                    $r['effective_phone'],
                    $r['collector_name'] ?? '',
                    $areaVal,
                    $r['batch_code'] ?? '',
                    $r['package_name'] ?? '',
                ]));
                if (!str_contains($hay, $q)) {
                    continue;
                }
            }

            // Compute tab counts across filtered scope
            if (!$isPaid) {
                $counts['unpaid']++;
                $summary['unpaid_total'] += $remaining;
                if ($r['is_order_today']) {
                    $counts['today']++;
                    $summary['today_total'] += $remaining;
                }
                if ($r['is_upcoming']) {
                    $counts['upcoming']++;
                    $summary['upcoming_total'] += $remaining;
                    if ($daysDiff === 1) {
                        $summary['tomorrow_due_count']++;
                        $summary['tomorrow_due_total'] += $remaining;
                    }
                }
                if ($r['is_due_today']) {
                    $counts['due_today']++;
                    $summary['due_today_total'] += $remaining;
                }
                if ($r['is_overdue']) {
                    $counts['overdue']++;
                    $summary['overdue_total'] += $remaining;
                }
                if ($r['is_partial']) {
                    $counts['partial']++;
                }
                if ($r['is_promised']) {
                    $counts['promised']++;
                }
            } else {
                $counts['paid']++;
                $summary['paid_total'] += $total;
            }
            if (($r['bill_type'] ?? '') === 'konsinyasi') {
                $counts['konsinyasi']++;
                if (!$isPaid) {
                    $summary['konsinyasi_total'] += $remaining;
                }
            }

            $baseFiltered[] = $r;
        }

        // Load today's collected cash + Reseller Transaksi rows
        $payRows = $this->db->query(
            "SELECT p.*, rb.bill_no, rb.reseller_name, rb.bill_type, rb.batch_code, rb.area
             FROM reseller_bill_payments p
             LEFT JOIN reseller_bills rb ON rb.id = p.bill_id
             WHERE 1=1 " . ($popId ? 'AND p.pop_id = :pid ' : '') . "
             ORDER BY p.id DESC LIMIT 120",
            $popId ? [':pid' => $popId] : []
        );
        $curMonth = substr($today, 0, 7);
        foreach ($payRows as $pr) {
            $vSt = (string) ($pr['validation_status'] ?? 'validated');
            $amt = (float) ($pr['amount'] ?? 0);
            $isKons = ($pr['bill_type'] ?? '') === 'konsinyasi';
            if ($vSt === 'pending') {
                $counts['pending_settlements']++;
                $summary['pending_settlements_total'] += $amt;
                if ($isKons) {
                    $summary['pending_konsinyasi_count']++;
                } else {
                    $summary['pending_kasbon_count']++;
                }
            } elseif ($vSt === 'validated') {
                $vDate = substr((string) ($pr['validated_at'] ?? $pr['paid_at'] ?? ''), 0, 10);
                $summary['validated_total_amount'] += $amt;
                $summary['validated_total_count']++;
                if ($isKons) {
                    $summary['validated_konsinyasi_count']++;
                } else {
                    $summary['validated_kasbon_count']++;
                }
                if (substr($vDate, 0, 7) === $curMonth) {
                    $summary['validated_month_amount'] += $amt;
                    $summary['validated_month_count']++;
                }
                if ($vDate === $today) {
                    $summary['collected_today'] += $amt;
                    $summary['validated_today_amount'] += $amt;
                    $summary['validated_today_count']++;
                }
            }
        }
        $txRows = $this->db->query(
            "SELECT rt.*, r.name AS reseller_name, r.area AS reseller_area, r.phone AS reseller_phone
             FROM reseller_transactions rt
             JOIN resellers r ON r.id = rt.reseller_id
             WHERE rt.tx_type IN ('topup', 'voucher_purchase', 'bill_settlement', 'kasbon_repay') "
             . ($popId ? 'AND rt.pop_id = :pid ' : '')
             . "ORDER BY rt.id DESC LIMIT 120",
            $popId ? [':pid' => $popId] : []
        );
        $filteredTx = [];
        foreach ($txRows as $tx) {
            if ($q !== '') {
                $hay = strtolower(implode(' ', [$tx['tx_no'] ?? '', $tx['reseller_name'] ?? '', $tx['reference_code'] ?? '', $tx['notes'] ?? '']));
                if (!str_contains($hay, $q)) {
                    continue;
                }
            }
            $filteredTx[] = $tx;
        }
        $counts['transactions'] = count($filteredTx);

        // Filter final rows matching active tab
        $tabRows = array_values(array_filter($baseFiltered, static function (array $r) use ($tab): bool {
            return match ($tab) {
                'unpaid'     => $r['is_open'],
                'today'      => $r['is_open'] && $r['is_order_today'],
                'upcoming'   => $r['is_upcoming'],
                'due_today'  => $r['is_due_today'],
                'overdue'    => $r['is_overdue'],
                'partial'    => $r['is_partial'],
                'promised'   => $r['is_promised'],
                'paid'       => !$r['is_open'],
                'konsinyasi' => ($r['bill_type'] ?? '') === 'konsinyasi',
                default      => true,
            };
        }));

        // Active resellers & collectors for quick create modal / filters
        $resellerOptions = $this->db->query(
            "SELECT id, code, name, phone, area, balance, credit_limit, pop_id
             FROM resellers WHERE status = 'active' "
             . ($popId ? 'AND pop_id = :pid ' : '')
             . "ORDER BY name ASC",
            $popId ? [':pid' => $popId] : []
        );

        $areas = array_keys($areasMap);
        sort($areas);

        return [
            'rows'         => $tabRows,
            'transactions' => $filteredTx,
            'payments'     => $payRows,
            'counts'       => $counts,
            'summary'      => $summary,
            'areas'        => $areas,
            'resellers'    => $resellerOptions,
        ];
    }

    /**
     * Create a new manual Kasbon / Konsinyasi Reseller Bill (or link to agent balance credit).
     */
    public function createBill(array $in, array $actor, ?int $popScope = null): array
    {
        $resellerId = !empty($in['reseller_id']) ? (int) $in['reseller_id'] : null;
        $ag = $resellerId ? $this->db->queryOne('SELECT * FROM resellers WHERE id = :id', [':id' => $resellerId]) : null;
        if ($popScope && $ag && (int) ($ag['pop_id'] ?? 1) !== $popScope) {
            throw new \RuntimeException('Akses ditolak: Mitra berada di POP yang berbeda.');
        }

        $resellerName = $ag ? (string) $ag['name'] : mb_substr(trim((string) ($in['reseller_name'] ?? '')), 0, 140);
        if ($resellerName === '') {
            throw new \RuntimeException('Pilih Reseller atau masukkan nama reseller.');
        }

        $total = round((float) ($in['total_amount'] ?? 0), 2);
        if ($total <= 0) {
            throw new \RuntimeException('Nominal tagihan harus lebih besar dari Rp 0.');
        }

        $billType = strtolower(trim((string) ($in['bill_type'] ?? 'kasbon')));
        if (!in_array($billType, ['kasbon', 'konsinyasi', 'topup_credit'], true)) {
            $billType = 'kasbon';
        }

        $orderDate = trim((string) ($in['order_date'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $orderDate)) {
            $orderDate = date('Y-m-d');
        }
        $dueDate = trim((string) ($in['due_date'] ?? date('Y-m-d', strtotime($orderDate . ' +2 days'))));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) {
            $dueDate = date('Y-m-d', strtotime($orderDate . ' +2 days'));
        }

        $billNo = $this->nextBillNo();
        $now = date('Y-m-d H:i:s');
        $popId = $ag ? (int) ($ag['pop_id'] ?? 1) : ($popScope ?: 1);
        $collector = mb_substr(trim((string) ($in['collector_name'] ?? ($actor['full_name'] ?? 'Admin'))), 0, 120);
        $area = mb_substr(trim((string) ($in['area'] ?? ($ag['area'] ?? ''))), 0, 100);
        $phone = mb_substr(trim((string) ($in['reseller_phone'] ?? ($ag['phone'] ?? ''))), 0, 40);
        $pkgName = mb_substr(trim((string) ($in['package_name'] ?? 'Deposit / Voucher Reseller')), 0, 140);
        $notes = mb_substr(trim((string) ($in['notes'] ?? '')), 0, 500);
        $voucherCount = max(0, (int) ($in['voucher_count'] ?? 0));

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $id = $this->db->insert('reseller_bills', [
                'bill_no'        => $billNo,
                'reseller_id'    => $ag ? (int) $ag['id'] : null,
                'reseller_name'  => $resellerName,
                'reseller_phone' => $phone,
                'collector_name' => $collector,
                'area'           => $area,
                'pop_id'         => $popId,
                'bill_type'      => $billType,
                'batch_code'     => '',
                'voucher_count'  => $voucherCount,
                'package_name'   => $pkgName,
                'total_amount'   => $total,
                'paid_amount'    => 0,
                'due_date'       => $dueDate,
                'order_date'     => $orderDate,
                'status'         => 'unpaid',
                'notes'          => $notes,
                'created_by'     => $actor['full_name'] ?? 'Admin',
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);

            if ($ag) {
                $bal = (float) ($ag['balance'] ?? 0);
                // If topup_credit: credit reseller deposit immediately as kasbon loan!
                $balAfter = $billType === 'topup_credit' ? round($bal + $total, 2) : $bal;
                if ($billType === 'topup_credit') {
                    $this->db->update('resellers', [
                        'balance'    => $balAfter,
                        'last_tx_at' => $now,
                        'updated_at' => $now,
                    ], 'id = :id', [':id' => (int) $ag['id']]);
                }
                $this->db->insert('reseller_transactions', [
                    'tx_no'           => 'RTX-' . date('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4)),
                    'reseller_id'     => (int) $ag['id'],
                    'pop_id'          => $popId,
                    'tx_type'         => $billType === 'topup_credit' ? 'topup' : 'voucher_purchase',
                    'direction'       => $billType === 'topup_credit' ? 'credit' : 'debit',
                    'gross_amount'    => $total,
                    'commission_amount' => 0,
                    'net_amount'      => $total,
                    'balance_before'  => $bal,
                    'balance_after'   => $balAfter,
                    'reference_type'  => 'reseller_bill',
                    'reference_id'    => $id,
                    'reference_code'  => $billNo,
                    'payment_method'  => $billType === 'konsinyasi' ? 'Konsinyasi' : 'Kasbon / Tempo',
                    'status'          => 'unpaid',
                    'notes'           => $notes !== '' ? $notes : "Tagihan {$billNo} ({$pkgName})",
                    'created_by'      => $actor['full_name'] ?? 'Admin',
                    'created_at'      => $now,
                ]);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'RESELLER_BILL_CREATE', "Buat tagihan reseller {$billNo} a.n {$resellerName} Rp " . number_format($total, 0, ',', '.'));
        return $this->db->queryOne('SELECT * FROM reseller_bills WHERE id = :id', [':id' => $id]) ?: [];
    }

    /**
     * Receive full or partial payment for a Reseller Bill.
     * Supports either two-stage collector submission ('pending' -> validated in Pelunasan Reseller)
     * or immediate settlement ('validated' -> straight to Buku Kas Umum).
     */
    public function receivePayment(int $billId, float $amount, string $method, string $collectorName, string $notes, array $actor, string $validationMode = 'validated'): array
    {
        $bill = $this->db->queryOne('SELECT * FROM reseller_bills WHERE id = :id', [':id' => $billId]);
        if (!$bill || $bill['status'] === 'void') {
            throw new \RuntimeException('Tagihan kasbon reseller tidak ditemukan.');
        }

        $total = round((float) $bill['total_amount'], 2);
        $alreadyPaid = round((float) $bill['paid_amount'], 2);
        $pendingRow = $this->db->queryOne(
            "SELECT COALESCE(SUM(amount), 0) AS s FROM reseller_bill_payments WHERE bill_id = :id AND validation_status = 'pending'",
            [':id' => $billId]
        );
        $alreadyPending = round((float) ($pendingRow['s'] ?? 0), 2);
        $remaining = max(0.0, round($total - $alreadyPaid, 2));
        $claimable = max(0.0, round($remaining - $alreadyPending, 2));

        if ($bill['status'] === 'paid' || $remaining <= 0.01) {
            throw new \RuntimeException("Tagihan {$bill['bill_no']} sudah berstatus LUNAS.");
        }
        if ($claimable <= 0.01) {
            throw new \RuntimeException("Tagihan {$bill['bill_no']} sudah memiliki setoran menunggu validasi sebesar Rp " . number_format($alreadyPending, 0, ',', '.') . '. Validasi atau batalkan terlebih dahulu di menu Pelunasan Reseller.');
        }

        $payAmt = round($amount, 2);
        if ($payAmt <= 0) {
            throw new \RuntimeException('Nominal pembayaran yang diterima harus lebih dari Rp 0.');
        }
        if ($payAmt > $claimable + 0.01) {
            throw new \RuntimeException('Nominal pembayaran (Rp ' . number_format($payAmt, 0, ',', '.') . ') melebihi sisa tagihan yang tersedia (Rp ' . number_format($claimable, 0, ',', '.') . ').');
        }
        $payAmt = min($payAmt, $claimable);

        $isPendingMode = $validationMode === 'pending';
        $methodClean = mb_substr(trim($method) ?: 'Tunai', 0, 50);
        $collector = mb_substr(trim($collectorName) ?: ($actor['full_name'] ?? 'Admin'), 0, 120);
        $now = date('Y-m-d H:i:s');
        $payNo = 'RBP-' . date('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 3));

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $ag = !empty($bill['reseller_id'])
                ? $this->db->queryOne('SELECT * FROM resellers WHERE id = :id', [':id' => (int) $bill['reseller_id']])
                : null;
            if ($methodClean === 'Saldo Deposit') {
                if (!$ag) {
                    throw new \RuntimeException('Reseller belum terdaftar di dompet saldo mitra untuk potong saldo.');
                }
                $avail = round((float) $ag['balance'] + (float) ($ag['credit_limit'] ?? 0) - ($isPendingMode ? 0.0 : 0.0), 2);
                if ($payAmt > $avail + 0.01) {
                    throw new \RuntimeException("Saldo {$ag['name']} tidak mencukupi untuk pelunasan potong saldo.");
                }
            }

            $paymentId = $this->db->insert('reseller_bill_payments', [
                'payment_no'        => $payNo,
                'bill_id'           => $billId,
                'reseller_id'       => $ag ? (int) $ag['id'] : null,
                'pop_id'            => (int) ($bill['pop_id'] ?? 1),
                'amount'            => $payAmt,
                'payment_method'    => $methodClean,
                'collector_name'    => $collector,
                'notes'             => mb_substr(trim($notes), 0, 500),
                'paid_at'           => $now,
                'validation_status' => $isPendingMode ? 'pending' : 'validated',
                'validated_by'      => $isPendingMode ? null : ($actor['full_name'] ?? 'Admin'),
                'validated_at'      => $isPendingMode ? null : $now,
                'created_by'        => $actor['full_name'] ?? 'Admin',
                'created_at'        => $now,
            ]);

            if ($isPendingMode) {
                $pdo->commit();
                $this->auth->audit(
                    (int) ($actor['id'] ?? 0),
                    $actor['full_name'] ?? 'Admin',
                    'RESELLER_SETTLEMENT_SUBMIT',
                    "Ajukan setoran {$payNo} untuk {$bill['bill_no']} ({$bill['reseller_name']}) Rp " . number_format($payAmt, 0, ',', '.') . ' [menunggu validasi]'
                );
                return [
                    'payment_id'        => $paymentId,
                    'bill_id'           => $billId,
                    'bill_no'           => $bill['bill_no'],
                    'payment_no'        => $payNo,
                    'amount_paid'       => $payAmt,
                    'total_paid'        => $alreadyPaid,
                    'pending_amount'    => round($alreadyPending + $payAmt, 2),
                    'remaining_amount'  => $remaining,
                    'status'            => $bill['status'],
                    'validation_status' => 'pending',
                    'paid_at'           => $now,
                ];
            }

            $applied = $this->applyValidatedPaymentEffects($bill, $ag, [
                'id'             => $paymentId,
                'payment_no'     => $payNo,
                'amount'         => $payAmt,
                'payment_method' => $methodClean,
                'collector_name' => $collector,
                'notes'          => mb_substr(trim($notes), 0, 500),
            ], $actor, $now);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'RESELLER_BILL_PAY',
            "Terima & validasi {$payNo} untuk {$bill['bill_no']} ({$bill['reseller_name']}) Rp " . number_format($payAmt, 0, ',', '.') . " [{$applied['status']}]"
        );

        return [
            'payment_id'        => $paymentId,
            'bill_id'           => $billId,
            'bill_no'           => $bill['bill_no'],
            'payment_no'        => $payNo,
            'amount_paid'       => $payAmt,
            'total_paid'        => $applied['total_paid'],
            'remaining_amount'  => $applied['remaining_amount'],
            'status'            => $applied['status'],
            'validation_status' => 'validated',
            'paid_at'           => $now,
        ];
    }

    /**
     * Validate a pending reseller remittance -> marks bill paid/partial, updates vouchers & reseller ledger, enters Buku Kas Umum.
     */
    public function validateSettlement(int $paymentId, array $actor): array
    {
        $now = date('Y-m-d H:i:s');
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $pm = $this->db->queryOne('SELECT * FROM reseller_bill_payments WHERE id = :id', [':id' => $paymentId]);
            if (!$pm) {
                throw new \RuntimeException('Data setoran reseller tidak ditemukan.');
            }
            $curSt = (string) ($pm['validation_status'] ?? 'validated');
            if ($curSt === 'validated') {
                throw new \RuntimeException("Setoran {$pm['payment_no']} sudah divalidasi sebelumnya.");
            }
            if ($curSt === 'cancelled') {
                throw new \RuntimeException("Setoran {$pm['payment_no']} sudah dibatalkan dan tidak bisa divalidasi.");
            }

            $bill = $this->db->queryOne('SELECT * FROM reseller_bills WHERE id = :id', [':id' => (int) $pm['bill_id']]);
            if (!$bill || $bill['status'] === 'void') {
                throw new \RuntimeException('Tagihan kasbon reseller terkait tidak ditemukan.');
            }
            $ag = !empty($bill['reseller_id'])
                ? $this->db->queryOne('SELECT * FROM resellers WHERE id = :id', [':id' => (int) $bill['reseller_id']])
                : null;

            $applied = $this->applyValidatedPaymentEffects($bill, $ag, $pm, $actor, $now);

            $this->db->update('reseller_bill_payments', [
                'validation_status' => 'validated',
                'validated_by'      => $actor['full_name'] ?? 'Admin',
                'validated_at'      => $now,
            ], 'id = :id', [':id' => $paymentId]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'RESELLER_SETTLEMENT_VALIDATE',
            "Validasi masuk kas {$pm['payment_no']} ({$bill['bill_no']} • {$bill['reseller_name']}) Rp " . number_format((float) $pm['amount'], 0, ',', '.')
        );

        return [
            'payment_id'        => $paymentId,
            'payment_no'        => $pm['payment_no'],
            'bill_id'           => (int) $bill['id'],
            'bill_no'           => $bill['bill_no'],
            'reseller_name'     => $bill['reseller_name'],
            'amount'            => (float) $pm['amount'],
            'status'            => $applied['status'],
            'validation_status' => 'validated',
            'validated_at'      => $now,
        ];
    }

    /**
     * Batch validate multiple pending reseller settlements.
     */
    public function validateBatchSettlements(array $paymentIds, array $actor): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $paymentIds), static fn (int $x): bool => $x > 0)));
        if (empty($ids)) {
            throw new \RuntimeException('Pilih minimal 1 setoran untuk divalidasi.');
        }
        $ok = 0;
        $total = 0.0;
        $errors = [];
        foreach ($ids as $pid) {
            try {
                $res = $this->validateSettlement($pid, $actor);
                $ok++;
                $total += (float) ($res['amount'] ?? 0);
            } catch (\Throwable $e) {
                $errors[] = "#{$pid}: " . $e->getMessage();
            }
        }
        if ($ok === 0 && !empty($errors)) {
            throw new \RuntimeException($errors[0]);
        }
        return [
            'validated_count'  => $ok,
            'validated_amount' => round($total, 2),
            'errors'           => $errors,
        ];
    }

    /**
     * Cancel a pending reseller remittance safely before it enters Buku Kas Umum.
     */
    public function cancelSettlement(int $paymentId, string $reason, array $actor): array
    {
        $now = date('Y-m-d H:i:s');
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $pm = $this->db->queryOne('SELECT * FROM reseller_bill_payments WHERE id = :id', [':id' => $paymentId]);
            if (!$pm) {
                throw new \RuntimeException('Data setoran reseller tidak ditemukan.');
            }
            $curSt = (string) ($pm['validation_status'] ?? 'validated');
            if ($curSt === 'validated') {
                throw new \RuntimeException("Setoran {$pm['payment_no']} sudah divalidasi masuk kas dan tidak boleh dibatalkan.");
            }
            if ($curSt === 'cancelled') {
                throw new \RuntimeException("Setoran {$pm['payment_no']} sudah dibatalkan sebelumnya.");
            }
            $bill = $this->db->queryOne('SELECT bill_no, reseller_name FROM reseller_bills WHERE id = :id', [':id' => (int) $pm['bill_id']]);

            $this->db->update('reseller_bill_payments', [
                'validation_status' => 'cancelled',
                'cancelled_by'      => $actor['full_name'] ?? 'Admin',
                'cancelled_at'      => $now,
                'cancel_reason'     => mb_substr(trim($reason) ?: 'Dibatalkan admin saat verifikasi kas', 0, 500),
            ], 'id = :id', [':id' => $paymentId]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'RESELLER_SETTLEMENT_CANCEL',
            "Batalkan setoran {$pm['payment_no']} ({$bill['bill_no']} • {$bill['reseller_name']}) Rp " . number_format((float) $pm['amount'], 0, ',', '.')
        );

        return [
            'payment_id'        => $paymentId,
            'payment_no'        => $pm['payment_no'],
            'validation_status' => 'cancelled',
            'cancelled_at'      => $now,
        ];
    }

    /**
     * List all reseller settlements (Menunggu Validasi, Sudah Tervalidasi, Dibatalkan) with KPI cards & rich filters.
     */
    public function listSettlements(?int $popId = null, array $filters = []): array
    {
        $this->syncVoucherBatchesToBills();

        $tab = trim((string) ($filters['tab'] ?? 'pending'));
        if (!in_array($tab, ['pending', 'validated', 'cancelled'], true)) {
            $tab = 'pending';
        }
        $q = strtolower(trim((string) ($filters['q'] ?? '')));
        $areaFilter = trim((string) ($filters['area'] ?? 'all'));
        $collectorFilter = trim((string) ($filters['collector'] ?? 'all'));
        $methodFilter = trim((string) ($filters['method'] ?? 'all'));
        $billTypeFilter = trim((string) ($filters['bill_type'] ?? 'all'));
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        $dateTo = trim((string) ($filters['date_to'] ?? ''));

        $wherePop = $popId ? ' WHERE p.pop_id = :pid' : '';
        $rows = $this->db->query(
            "SELECT p.*,
                    rb.bill_no, rb.reseller_name, rb.reseller_phone, rb.area AS bill_area,
                    rb.bill_type, rb.batch_code, rb.voucher_count, rb.package_name,
                    rb.total_amount AS bill_total_amount, rb.paid_amount AS bill_paid_amount,
                    rb.status AS bill_status,
                    r.code AS reseller_code, r.phone AS ag_phone, r.area AS ag_area,
                    pop.name AS pop_name, pop.code AS pop_code
             FROM reseller_bill_payments p
             JOIN reseller_bills rb ON rb.id = p.bill_id
             LEFT JOIN resellers r ON r.id = p.reseller_id
             LEFT JOIN pops pop ON pop.id = p.pop_id{$wherePop}
             ORDER BY p.id DESC",
            $popId ? [':pid' => $popId] : []
        );

        $today = date('Y-m-d');
        $month = date('Y-m');

        $summary = [
            'pending_total'            => 0.0,
            'pending_count'            => 0,
            'pending_kasbon_count'     => 0,
            'pending_konsinyasi_count' => 0,
            'validated_today_total'    => 0.0,
            'validated_today_count'    => 0,
            'validated_month_total'    => 0.0,
            'validated_month_count'    => 0,
            'validated_all_total'      => 0.0,
            'validated_all_count'      => 0,
            'validated_kasbon_count'   => 0,
            'validated_konsinyasi_count' => 0,
            'cancelled_count'          => 0,
        ];
        $tabCounts = ['pending' => 0, 'validated' => 0, 'cancelled' => 0];
        $areasMap = [];
        $collectorsMap = [];
        $methodsMap = [];

        // Batch sold voucher counts for konsinyasi context
        $batchSoldMap = [];
        $vSoldRows = $this->db->query(
            "SELECT batch_code, COUNT(*) AS tot, SUM(CASE WHEN status IN ('active', 'used') THEN 1 ELSE 0 END) AS sold_cnt
             FROM vouchers WHERE COALESCE(batch_code, '') != '' GROUP BY batch_code"
        );
        foreach ($vSoldRows as $vs) {
            $batchSoldMap[(string) $vs['batch_code']] = [
                'tot' => (int) ($vs['tot'] ?? 0),
                'sold' => (int) ($vs['sold_cnt'] ?? 0),
            ];
        }

        $filtered = [];
        foreach ($rows as $row) {
            $vSt = (string) ($row['validation_status'] ?? 'validated');
            $bType = (string) ($row['bill_type'] ?? 'kasbon');
            $amt = round((float) ($row['amount'] ?? 0), 2);
            $effArea = trim((string) ($row['bill_area'] ?: ($row['ag_area'] ?: ($row['pop_name'] ?? ''))));
            $effPhone = trim((string) ($row['reseller_phone'] ?: ($row['ag_phone'] ?? '')));
            $effCollector = trim((string) ($row['collector_name'] ?: ($row['created_by'] ?? 'Admin')));
            $effMethod = trim((string) ($row['payment_method'] ?? 'Tunai'));

            if ($effArea !== '') {
                $areasMap[$effArea] = true;
            }
            if ($effCollector !== '') {
                $collectorsMap[$effCollector] = true;
            }
            if ($effMethod !== '') {
                $methodsMap[$effMethod] = true;
            }

            // Global KPI sums (unaffected by active view tab, scoped by POP)
            if ($vSt === 'pending') {
                $summary['pending_total'] += $amt;
                $summary['pending_count']++;
                if ($bType === 'konsinyasi') {
                    $summary['pending_konsinyasi_count']++;
                } else {
                    $summary['pending_kasbon_count']++;
                }
            } elseif ($vSt === 'validated') {
                $valDate = substr((string) ($row['validated_at'] ?: ($row['paid_at'] ?? '')), 0, 10);
                $valMonth = substr($valDate, 0, 7);
                $summary['validated_all_total'] += $amt;
                $summary['validated_all_count']++;
                if ($bType === 'konsinyasi') {
                    $summary['validated_konsinyasi_count']++;
                } else {
                    $summary['validated_kasbon_count']++;
                }
                if ($valDate === $today) {
                    $summary['validated_today_total'] += $amt;
                    $summary['validated_today_count']++;
                }
                if ($valMonth === $month) {
                    $summary['validated_month_total'] += $amt;
                    $summary['validated_month_count']++;
                }
            } elseif ($vSt === 'cancelled') {
                $summary['cancelled_count']++;
            }

            // Filter matches (ignoring tab so tabCounts reflect current search/date/area filters)
            if ($areaFilter !== '' && $areaFilter !== 'all' && strcasecmp($effArea, $areaFilter) !== 0) {
                continue;
            }
            if ($collectorFilter !== '' && $collectorFilter !== 'all' && strcasecmp($effCollector, $collectorFilter) !== 0) {
                continue;
            }
            if ($methodFilter !== '' && $methodFilter !== 'all' && strcasecmp($effMethod, $methodFilter) !== 0) {
                continue;
            }
            if ($billTypeFilter !== '' && $billTypeFilter !== 'all' && $bType !== $billTypeFilter) {
                continue;
            }
            $rowDate = substr((string) ($row['paid_at'] ?? ''), 0, 10);
            if ($dateFrom !== '' && $rowDate < $dateFrom) {
                continue;
            }
            if ($dateTo !== '' && $rowDate > $dateTo) {
                continue;
            }
            if ($q !== '') {
                $hay = strtolower(implode(' ', [
                    $row['payment_no'] ?? '',
                    $row['bill_no'] ?? '',
                    $row['reseller_name'] ?? '',
                    $row['reseller_code'] ?? '',
                    $effPhone,
                    $effCollector,
                    $row['batch_code'] ?? '',
                    $row['package_name'] ?? '',
                    $effArea,
                ]));
                if (!str_contains($hay, $q)) {
                    continue;
                }
            }

            if (isset($tabCounts[$vSt])) {
                $tabCounts[$vSt]++;
            }
            if ($vSt !== $tab) {
                continue;
            }

            $billTotal = round((float) ($row['bill_total_amount'] ?? 0), 2);
            $billPaid = round((float) ($row['bill_paid_amount'] ?? 0), 2);
            $remAfter = $vSt === 'pending'
                ? max(0.0, round($billTotal - $billPaid - $amt, 2))
                : max(0.0, round($billTotal - $billPaid, 2));

            $batchInfo = (!empty($row['batch_code']) && isset($batchSoldMap[$row['batch_code']]))
                ? $batchSoldMap[$row['batch_code']]
                : null;

            $row['validation_status'] = $vSt;
            $row['effective_area'] = $effArea;
            $row['effective_phone'] = $effPhone;
            $row['effective_collector'] = $effCollector;
            $row['will_settle_bill'] = $remAfter <= 0.01;
            $row['remaining_after_validate'] = $remAfter;
            $row['batch_sold_count'] = $batchInfo['sold'] ?? 0;
            $row['batch_total_vouchers'] = $batchInfo['tot'] ?? (int) ($row['voucher_count'] ?? 0);
            $filtered[] = $row;
        }

        // Open bills for "+ Input Setoran Reseller" modal
        $dash = $this->listDashboard($popId, ['tab' => 'unpaid']);
        $openBills = array_values(array_filter(
            $dash['rows'] ?? [],
            static fn (array $b): bool => (float) ($b['claimable_remaining'] ?? 0) > 0.01
        ));

        $areas = array_keys($areasMap);
        sort($areas);
        $collectors = array_keys($collectorsMap);
        sort($collectors);
        $methods = array_keys($methodsMap);
        sort($methods);

        return [
            'rows'         => $filtered,
            'summary'      => $summary,
            'tab_counts'   => $tabCounts,
            'areas'        => $areas,
            'collectors'   => $collectors,
            'methods'      => $methods,
            'open_bills'   => $openBills,
        ];
    }

    /**
     * Apply validated payment accounting effects onto reseller_bills, vouchers, resellers balance & ledger.
     */
    private function applyValidatedPaymentEffects(array $bill, ?array $ag, array $paymentRow, array $actor, string $now): array
    {
        $billId = (int) $bill['id'];
        $total = round((float) $bill['total_amount'], 2);
        $alreadyPaid = round((float) $bill['paid_amount'], 2);
        $remaining = max(0.0, round($total - $alreadyPaid, 2));
        $payAmt = round((float) ($paymentRow['amount'] ?? 0), 2);
        if ($payAmt > $remaining + 0.01) {
            throw new \RuntimeException("Nominal setoran Rp " . number_format($payAmt, 0, ',', '.') . " melebihi sisa tagihan {$bill['bill_no']} (Rp " . number_format($remaining, 0, ',', '.') . ').');
        }
        $payAmt = min($payAmt, $remaining);
        $methodClean = (string) ($paymentRow['payment_method'] ?? 'Tunai');
        $collector = (string) ($paymentRow['collector_name'] ?? ($actor['full_name'] ?? 'Admin'));
        $notes = (string) ($paymentRow['notes'] ?? '');

        $balBefore = $ag ? (float) $ag['balance'] : 0.0;
        $balAfter = $balBefore;
        if ($methodClean === 'Saldo Deposit') {
            if (!$ag) {
                throw new \RuntimeException('Reseller belum terdaftar di dompet saldo mitra untuk potong saldo.');
            }
            $avail = round($balBefore + (float) ($ag['credit_limit'] ?? 0), 2);
            if ($payAmt > $avail + 0.01) {
                throw new \RuntimeException("Saldo {$ag['name']} tidak mencukupi saat validasi potong saldo.");
            }
            $balAfter = round($balBefore - $payAmt, 2);
            $this->db->update('resellers', [
                'balance'    => $balAfter,
                'last_tx_at' => $now,
                'updated_at' => $now,
            ], 'id = :id', [':id' => (int) $ag['id']]);
        }

        $newPaid = round($alreadyPaid + $payAmt, 2);
        $isFullyPaid = ($total - $newPaid) <= 0.01;
        if ($isFullyPaid) {
            $newPaid = $total;
        }
        $newStatus = $isFullyPaid ? 'paid' : 'partial';

        $billUpdate = [
            'paid_amount'    => $newPaid,
            'status'         => $newStatus,
            'collector_name' => $collector,
            'updated_at'     => $now,
        ];
        if ($isFullyPaid) {
            $billUpdate['paid_at'] = $now;
            $billUpdate['promised_date'] = null;
        }
        $this->db->update('reseller_bills', $billUpdate, 'id = :id', [':id' => $billId]);

        if ($isFullyPaid && !empty($bill['batch_code'])) {
            $this->db->execute(
                "UPDATE vouchers SET kasbon_status = 'paid', kasbon_paid_at = :at WHERE batch_code = :b AND COALESCE(is_kasbon, 0) = 1",
                [':at' => $now, ':b' => $bill['batch_code']]
            );
            $this->db->execute(
                "UPDATE reseller_transactions SET status = 'completed' WHERE reference_code = :b AND status = 'unpaid'",
                [':b' => $bill['batch_code']]
            );
        }
        if ($isFullyPaid) {
            $this->db->execute(
                "UPDATE reseller_transactions SET status = 'completed' WHERE reference_code = :bno AND status = 'unpaid'",
                [':bno' => $bill['bill_no']]
            );
        }

        if ($ag) {
            $this->db->insert('reseller_transactions', [
                'tx_no'             => 'RTX-' . date('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4)),
                'reseller_id'       => (int) $ag['id'],
                'pop_id'            => (int) ($bill['pop_id'] ?? 1),
                'tx_type'           => 'bill_settlement',
                'direction'         => $methodClean === 'Saldo Deposit' ? 'debit' : 'credit_note',
                'gross_amount'      => $payAmt,
                'commission_amount' => 0,
                'net_amount'        => $payAmt,
                'balance_before'    => $balBefore,
                'balance_after'     => $balAfter,
                'reference_type'    => 'reseller_bill_payment',
                'reference_id'      => $billId,
                'reference_code'    => $bill['bill_no'],
                'payment_method'    => $methodClean,
                'status'            => 'completed',
                'notes'             => ($isFullyPaid ? 'Pelunasan ' : 'Cicilan ') . $bill['bill_no'] . ($notes !== '' ? " — {$notes}" : ''),
                'created_by'        => $actor['full_name'] ?? 'Admin',
                'created_at'        => $now,
            ]);
        }

        return [
            'total_paid'       => $newPaid,
            'remaining_amount' => max(0.0, round($total - $newPaid, 2)),
            'status'           => $newStatus,
        ];
    }

    /**
     * Set or clear promise-to-pay date on an unpaid/partial Reseller Bill.
     */
    public function setPromise(int $billId, ?string $promisedDate, string $note, array $actor): array
    {
        $bill = $this->db->queryOne('SELECT * FROM reseller_bills WHERE id = :id', [':id' => $billId]);
        if (!$bill || $bill['status'] === 'void') {
            throw new \RuntimeException('Tagihan reseller tidak ditemukan.');
        }
        if ($bill['status'] === 'paid') {
            throw new \RuntimeException('Tagihan sudah berstatus Lunas dan tidak perlu Janji Bayar.');
        }
        $dateVal = trim((string) $promisedDate);
        if ($dateVal !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateVal)) {
            throw new \RuntimeException('Format tanggal Janji Bayar harus YYYY-MM-DD.');
        }
        $now = date('Y-m-d H:i:s');
        $this->db->update('reseller_bills', [
            'promised_date' => $dateVal !== '' ? $dateVal : null,
            'promise_note'  => mb_substr(trim($note), 0, 500),
            'updated_at'    => $now,
        ], 'id = :id', [':id' => $billId]);

        $this->auth->audit(
            (int) $actor['id'],
            $actor['full_name'],
            'RESELLER_BILL_PROMISE',
            $dateVal !== '' ? "Set Janji Bayar {$bill['bill_no']} ke {$dateVal}" : "Hapus Janji Bayar {$bill['bill_no']}"
        );

        return $this->db->queryOne('SELECT * FROM reseller_bills WHERE id = :id', [':id' => $billId]) ?: [];
    }

    /**
     * Safely delete an unpaid bill (blocks deleting settled or partially-paid accounting records).
     */
    public function deleteBill(int $billId, array $actor): array
    {
        $bill = $this->db->queryOne('SELECT * FROM reseller_bills WHERE id = :id', [':id' => $billId]);
        if (!$bill) {
            throw new \RuntimeException('Tagihan reseller tidak ditemukan.');
        }
        if ((float) ($bill['paid_amount'] ?? 0) > 0.01 || $bill['status'] === 'paid') {
            throw new \RuntimeException("Tagihan {$bill['bill_no']} sudah memiliki catatan pembayaran masuk dan tidak boleh dihapus demi integritas pembukuan.");
        }
        $pendRow = $this->db->queryOne(
            "SELECT COUNT(*) AS c FROM reseller_bill_payments WHERE bill_id = :id AND validation_status = 'pending'",
            [':id' => $billId]
        );
        if ((int) ($pendRow['c'] ?? 0) > 0) {
            throw new \RuntimeException("Tagihan {$bill['bill_no']} sedang memiliki setoran menunggu validasi di Pelunasan Reseller.");
        }

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $deletedUnusedVouchers = 0;
            if (!empty($bill['batch_code'])) {
                $usedRow = $this->db->queryOne(
                    "SELECT COUNT(*) AS c FROM vouchers WHERE batch_code = :b AND status IN ('active', 'used')",
                    [':b' => $bill['batch_code']]
                );
                if ((int) ($usedRow['c'] ?? 0) > 0) {
                    throw new \RuntimeException("Batch voucher {$bill['batch_code']} sudah ada voucher terjual/aktif sehingga tagihan tidak dapat dihapus.");
                }
                $unused = $this->db->query(
                    "SELECT id, code FROM vouchers WHERE batch_code = :b AND status = 'unused'",
                    [':b' => $bill['batch_code']]
                );
                foreach ($unused as $uv) {
                    $this->db->execute('DELETE FROM radcheck WHERE username = :u', [':u' => $uv['code']]);
                    $this->db->execute('DELETE FROM radreply WHERE username = :u', [':u' => $uv['code']]);
                    $this->db->execute('DELETE FROM radusergroup WHERE username = :u', [':u' => $uv['code']]);
                    $this->db->execute('DELETE FROM vouchers WHERE id = :id', [':id' => (int) $uv['id']]);
                    $deletedUnusedVouchers++;
                }
                $this->db->execute(
                    "DELETE FROM reseller_transactions WHERE reference_code = :b AND status = 'unpaid'",
                    [':b' => $bill['batch_code']]
                );
            }

            $reversedCredit = 0.0;
            if (($bill['bill_type'] ?? '') === 'topup_credit' && !empty($bill['reseller_id'])) {
                $ag = $this->db->queryOne(
                    'SELECT id, balance FROM resellers WHERE id = :id',
                    [':id' => (int) $bill['reseller_id']]
                );
                $billAmt = round((float) ($bill['total_amount'] ?? 0), 2);
                if ($ag && $billAmt > 0) {
                    $curBal = round((float) ($ag['balance'] ?? 0), 2);
                    if ($curBal + 0.01 < $billAmt) {
                        throw new \RuntimeException(
                            "Tagihan Isi Saldo Kasbon {$bill['bill_no']} tidak dapat dihapus karena saldo mitra tersisa (Rp "
                            . number_format($curBal, 0, ',', '.')
                            . ") lebih kecil dari nilai kasbon (Rp "
                            . number_format($billAmt, 0, ',', '.')
                            . "). Sebagian saldo sudah terpakai untuk transaksi!"
                        );
                    }
                    $newBal = round($curBal - $billAmt, 2);
                    $this->db->update('resellers', [
                        'balance'    => $newBal,
                        'updated_at' => date('Y-m-d H:i:s'),
                    ], 'id = :id', [':id' => (int) $ag['id']]);
                    $reversedCredit = $billAmt;
                }
            }

            $this->db->execute(
                "DELETE FROM reseller_transactions WHERE reference_code = :bno AND status = 'unpaid'",
                [':bno' => $bill['bill_no']]
            );
            $this->db->execute('DELETE FROM reseller_bills WHERE id = :id', [':id' => $billId]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->auth->audit(
            (int) $actor['id'],
            $actor['full_name'],
            'RESELLER_BILL_DELETE',
            "Hapus tagihan reseller {$bill['bill_no']} ({$bill['reseller_name']})"
                . ($deletedUnusedVouchers > 0 ? " + {$deletedUnusedVouchers} voucher unused" : '')
                . ($reversedCredit > 0 ? ' + tarik balik saldo kasbon Rp ' . number_format($reversedCredit, 0, ',', '.') : '')
        );

        return [
            'deleted_bill_no' => $bill['bill_no'],
            'deleted_vouchers' => $deletedUnusedVouchers,
        ];
    }

    public function getBillDetail(int $billId): ?array
    {
        $bill = $this->db->queryOne(
            "SELECT rb.*, r.code AS reseller_code, r.owner_name, r.address AS reseller_address, pop.name AS pop_name
             FROM reseller_bills rb
             LEFT JOIN resellers r ON r.id = rb.reseller_id
             LEFT JOIN pops pop ON pop.id = rb.pop_id
             WHERE rb.id = :id",
            [':id' => $billId]
        );
        if (!$bill) {
            return null;
        }
        $bill['payments'] = $this->db->query(
            'SELECT * FROM reseller_bill_payments WHERE bill_id = :id ORDER BY id DESC',
            [':id' => $billId]
        );
        return $bill;
    }
}
