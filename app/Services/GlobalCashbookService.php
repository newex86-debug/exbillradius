<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

class GlobalCashbookService
{
    public const MANUAL_IN_CATEGORIES = [
        'Pemasukan Lain-lain',
        'Suntikan Modal / Investasi',
        'Penjualan Perangkat / ONT / Kabel',
        'Pengembalian Dana / Refund Vendor',
        'Penerimaan Setoran Kolektor Manual',
    ];

    public const MANUAL_OUT_CATEGORIES = [
        'Pengeluaran Kas Kecil (Petty Cash)',
        'Penarikan Prive / Dividen Owner',
        'Setoran Pajak / BPJS / Retribusi',
        'Pembelian Aset & Infrastruktur',
        'Operasional Kantor & Umum',
    ];

    private Database $db;
    private Auth $auth;

    public function __construct(Database $db, Auth $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
    }

    private function sanitizeDate(string $val): string
    {
        $val = trim($val);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $val) ? $val : '';
    }

    private function mapMethodToAccountId(string $method, array $roleAccounts, int $fallbackId): int
    {
        $m = strtolower(trim($method));
        if ($m !== '' && (str_contains($m, 'qris') || str_contains($m, 'virtual') || str_contains($m, 'gateway') || str_contains($m, 'tripay') || str_contains($m, 'midtrans') || str_contains($m, 'xendit') || str_contains($m, 'duitku') || str_contains($m, 'e-wallet') || str_contains($m, 'ovo') || str_contains($m, 'dana') || str_contains($m, 'gopay'))) {
            return $roleAccounts['gateway'] ?? ($roleAccounts['bank'] ?? $fallbackId);
        }
        if ($m !== '' && (str_contains($m, 'transfer') || str_contains($m, 'bank') || str_contains($m, 'bca') || str_contains($m, 'mandiri') || str_contains($m, 'bri') || str_contains($m, 'bni') || str_contains($m, 'bsi'))) {
            return $roleAccounts['bank'] ?? $fallbackId;
        }
        return $roleAccounts['cash'] ?? $fallbackId;
    }

    public function getOverview(?int $popScope = null, array $filters = []): array
    {
        $today = date('Y-m-d');
        $curMonth = date('Y-m');

        $period = trim((string) ($filters['period'] ?? $curMonth));
        if ($period === '') {
            $period = $curMonth;
        }
        $dateFrom = $this->sanitizeDate((string) ($filters['date_from'] ?? ''));
        $dateTo = $this->sanitizeDate((string) ($filters['date_to'] ?? ''));
        if (($dateFrom !== '' || $dateTo !== '') && empty($filters['keep_period'])) {
            $period = 'all';
        }
        $popFilterRaw = trim((string) ($filters['pop_filter'] ?? 'all'));
        $effPop = $popScope ?: ($popFilterRaw !== '' && $popFilterRaw !== 'all' ? (int) $popFilterRaw : null);

        $accountFilterRaw = trim((string) ($filters['account_id'] ?? 'all'));
        $accountFilter = ($accountFilterRaw !== '' && $accountFilterRaw !== 'all') ? (int) $accountFilterRaw : null;

        $directionFilter = strtolower(trim((string) ($filters['direction'] ?? 'all')));
        if (!in_array($directionFilter, ['all', 'in', 'out', 'transfer'], true)) {
            $directionFilter = 'all';
        }

        $sourceFilter = trim((string) ($filters['source'] ?? 'all'));
        $q = strtolower(trim((string) ($filters['q'] ?? '')));

        // 1. Load Cash & Bank Accounts
        $accountsRaw = $this->db->query(
            'SELECT a.*, pop.code AS pop_code FROM cash_accounts a LEFT JOIN pops pop ON pop.id = a.pop_id ORDER BY a.is_default DESC, a.id ASC'
        );
        $accountsById = [];
        $roleAccounts = [];
        $defaultAccId = 1;
        foreach ($accountsRaw as $acc) {
            $aid = (int) $acc['id'];
            $acc['live_balance'] = round((float) ($acc['opening_balance'] ?? 0), 2);
            $acc['total_in'] = 0.0;
            $acc['total_out'] = 0.0;
            $accountsById[$aid] = $acc;
            if (!empty($acc['is_default']) || $defaultAccId === 1) {
                if (!empty($acc['is_default'])) {
                    $defaultAccId = $aid;
                }
            }
            $aType = (string) ($acc['account_type'] ?? 'cash');
            if (!isset($roleAccounts[$aType])) {
                $roleAccounts[$aType] = $aid;
            }
        }
        if (!isset($accountsById[$defaultAccId]) && !empty($accountsById)) {
            $defaultAccId = (int) array_key_first($accountsById);
        }

        $periodSet = [$curMonth => true];
        $allEvents = [];

        // 2. Customer Payments (Validated only)
        $custRows = $this->db->query(
            "SELECT pay.id, pay.receipt_no, pay.amount, pay.method, pay.channel, pay.received_by, pay.notes,
                    pay.cash_account_id, pay.validated_by, pay.validated_at,
                    COALESCE(pay.source_type, 'collector') AS pay_source,
                    COALESCE(pay.validated_at, pay.paid_at) AS eff_dt,
                    c.full_name, c.customer_code, c.pop_id, i.invoice_no, pop.code AS pop_code
             FROM payments pay
             JOIN customers c ON c.id = pay.customer_id
             JOIN invoices i ON i.id = pay.invoice_id
             LEFT JOIN pops pop ON pop.id = c.pop_id
             WHERE COALESCE(pay.validation_status, 'validated') = 'validated'
               AND COALESCE(pay.method, '') NOT IN ('Auto-Deduct Saldo Deposit', 'Saldo Deposit')"
        );
        foreach ($custRows as $r) {
            $amt = round((float) ($r['amount'] ?? 0), 2);
            if ($amt <= 0) {
                continue;
            }
            $dt = (string) ($r['eff_dt'] ?? '');
            $ym = substr($dt, 0, 7);
            if ($ym !== '') {
                $periodSet[$ym] = true;
            }
            $explicitAccId = (int) ($r['cash_account_id'] ?? 0);
            $accId = ($explicitAccId > 0 && isset($accountsById[$explicitAccId]))
                ? $explicitAccId
                : $this->mapMethodToAccountId((string) ($r['method'] ?? ''), $roleAccounts, $defaultAccId);
            $popId = (int) ($r['pop_id'] ?: 1);
            $valBy = trim((string) ($r['validated_by'] ?? ''));
            $baseNotes = trim((string) ($r['notes'] ?? ''));
            $noteTxt = $valBy !== ''
                ? ($baseNotes !== '' ? "{$baseNotes} • Validasi Setoran: {$valBy}" : "Validasi Setoran oleh {$valBy}")
                : $baseNotes;
            $allEvents[] = [
                'uid'           => 'cust-' . $r['id'],
                'sort_seq'      => 100000 + (int) $r['id'],
                'tx_date'       => $dt,
                'tx_day'        => substr($dt, 0, 10),
                'ref_no'        => (string) ($r['receipt_no'] ?? ''),
                'direction'     => 'in',
                'source'        => 'customer_invoice',
                'source_label'  => 'Tagihan Pelanggan',
                'category'      => 'Tagihan Internet & PSB',
                'title'         => ($r['full_name'] ?? '-') . ' (' . ($r['invoice_no'] ?? '-') . ')',
                'notes'         => $noteTxt,
                'method'        => (string) ($r['method'] ?? 'Tunai'),
                'actor'         => (string) (($r['pay_source'] ?? '') === 'client_area' ? 'Client Area' : ($r['received_by'] ?: 'Sistem')),
                'amount'        => $amt,
                'account_id'    => $accId,
                'to_account_id' => null,
                'pop_id'        => $popId,
                'pop_code'      => (string) ($r['pop_code'] ?: 'PUSAT'),
                'is_manual'     => false,
                'manual_id'     => null,
            ];
        }

        // 3. Validated Reseller Bill Settlements (Kasbon & Konsinyasi, excluding Saldo Deposit)
        $resPayRows = $this->db->query(
            "SELECT rbp.id, rbp.payment_no, rbp.amount, rbp.payment_method, rbp.collector_name, rbp.notes, rbp.pop_id,
                    COALESCE(rbp.validated_at, rbp.paid_at) AS eff_dt,
                    rb.bill_no, rb.reseller_name, rb.bill_type, pop.code AS pop_code
             FROM reseller_bill_payments rbp
             JOIN reseller_bills rb ON rb.id = rbp.bill_id
             LEFT JOIN pops pop ON pop.id = rbp.pop_id
             WHERE COALESCE(rbp.validation_status, 'validated') = 'validated'
               AND rbp.payment_method != 'Saldo Deposit'"
        );
        foreach ($resPayRows as $r) {
            $amt = round((float) ($r['amount'] ?? 0), 2);
            if ($amt <= 0) {
                continue;
            }
            $dt = (string) ($r['eff_dt'] ?? '');
            $ym = substr($dt, 0, 7);
            if ($ym !== '') {
                $periodSet[$ym] = true;
            }
            $accId = $this->mapMethodToAccountId((string) ($r['payment_method'] ?? ''), $roleAccounts, $defaultAccId);
            $popId = (int) ($r['pop_id'] ?: 1);
            $allEvents[] = [
                'uid'           => 'rset-' . $r['id'],
                'sort_seq'      => 200000 + (int) $r['id'],
                'tx_date'       => $dt,
                'tx_day'        => substr($dt, 0, 10),
                'ref_no'        => (string) ($r['payment_no'] ?? ''),
                'direction'     => 'in',
                'source'        => 'reseller_settlement',
                'source_label'  => 'Pelunasan Reseller',
                'category'      => 'Setoran ' . ucfirst((string) ($r['bill_type'] ?? 'kasbon')) . ' Reseller',
                'title'         => ($r['reseller_name'] ?? 'Mitra') . ' (' . ($r['bill_no'] ?? '-') . ')',
                'notes'         => (string) ($r['notes'] ?? ''),
                'method'        => (string) ($r['payment_method'] ?? 'Tunai'),
                'actor'         => (string) ($r['collector_name'] ?: 'Admin'),
                'amount'        => $amt,
                'account_id'    => $accId,
                'to_account_id' => null,
                'pop_id'        => $popId,
                'pop_code'      => (string) ($r['pop_code'] ?: 'PUSAT'),
                'is_manual'     => false,
                'manual_id'     => null,
            ];
        }

        // 4. Reseller Deposit Top-Ups & Direct Balance Settlements (Completed cash inflows)
        $topupRows = $this->db->query(
            "SELECT rt.id, rt.tx_no, rt.tx_type, rt.net_amount, rt.payment_method, rt.notes, rt.created_by, rt.created_at, rt.pop_id,
                    r.name AS reseller_name, pop.code AS pop_code
             FROM reseller_transactions rt
             JOIN resellers r ON r.id = rt.reseller_id
             LEFT JOIN pops pop ON pop.id = rt.pop_id
             WHERE rt.tx_type IN ('topup', 'settlement') AND rt.status = 'completed' AND COALESCE(rt.reference_type, '') NOT IN ('reseller_bill_payment', 'reseller_bill')"
        );
        foreach ($topupRows as $r) {
            $amt = round((float) ($r['net_amount'] ?? 0), 2);
            if ($amt <= 0) {
                continue;
            }
            $dt = (string) ($r['created_at'] ?? '');
            $ym = substr($dt, 0, 7);
            if ($ym !== '') {
                $periodSet[$ym] = true;
            }
            $isSettleTx = ((string) ($r['tx_type'] ?? 'topup')) === 'settlement';
            $accId = $this->mapMethodToAccountId((string) ($r['payment_method'] ?? 'Transfer Bank'), $roleAccounts, $defaultAccId);
            $popId = (int) ($r['pop_id'] ?: 1);
            $allEvents[] = [
                'uid'           => ($isSettleTx ? 'rtset-' : 'topup-') . $r['id'],
                'sort_seq'      => ($isSettleTx ? 255000 : 250000) + (int) $r['id'],
                'tx_date'       => $dt,
                'tx_day'        => substr($dt, 0, 10),
                'ref_no'        => (string) ($r['tx_no'] ?? ''),
                'direction'     => 'in',
                'source'        => $isSettleTx ? 'reseller_settlement' : 'reseller_topup',
                'source_label'  => $isSettleTx ? 'Pelunasan Reseller' : 'Top-Up Reseller',
                'category'      => $isSettleTx ? 'Setoran Saldo Mitra' : 'Top-Up Saldo Deposit Mitra',
                'title'         => ($isSettleTx ? 'Setoran Saldo: ' : 'Top-Up Deposit: ') . ($r['reseller_name'] ?? 'Mitra'),
                'notes'         => (string) ($r['notes'] ?? ''),
                'method'        => (string) ($r['payment_method'] ?? 'Transfer Bank'),
                'actor'         => (string) ($r['created_by'] ?: 'Admin'),
                'amount'        => $amt,
                'account_id'    => $accId,
                'to_account_id' => null,
                'pop_id'        => $popId,
                'pop_code'      => (string) ($r['pop_code'] ?: 'PUSAT'),
                'is_manual'     => false,
                'manual_id'     => null,
            ];
        }

        // 4b. Customer Deposit Wallet Top-Ups (Direct cash received at top-up; auto_deduct excluded from #2 to prevent double-counting)
        $custTopRows = $this->db->query(
            "SELECT d.*, c.full_name, c.customer_code, c.pop_id, pop.code AS pop_code
             FROM customer_deposit_logs d
             JOIN customers c ON c.id = d.customer_id
             LEFT JOIN pops pop ON pop.id = c.pop_id
             WHERE d.tx_type = 'topup' AND d.amount > 0"
        );
        foreach ($custTopRows as $ct) {
            $amt = round((float) ($ct['amount'] ?? 0), 2);
            if ($amt <= 0) {
                continue;
            }
            $dt = (string) ($ct['created_at'] ?? '');
            $ym = substr($dt, 0, 7);
            if ($ym !== '') {
                $periodSet[$ym] = true;
            }
            $payMethod = trim((string) ($ct['payment_method'] ?? '')) ?: 'Transfer Bank';
            $accId = $this->mapMethodToAccountId($payMethod, $roleAccounts, $defaultAccId);
            $popId = (int) ($ct['pop_id'] ?: 1);
            $allEvents[] = [
                'uid'           => 'ctopup-' . $ct['id'],
                'sort_seq'      => 270000 + (int) $ct['id'],
                'tx_date'       => $dt,
                'tx_day'        => substr($dt, 0, 10),
                'ref_no'        => (string) ($ct['reference'] ?: ('DEP-' . $ct['id'])),
                'direction'     => 'in',
                'source'        => 'customer_topup',
                'source_label'  => 'Top-Up Saldo Pelanggan',
                'category'      => 'Deposit Saldo Pelanggan',
                'title'         => 'Deposit Pelanggan: ' . ($ct['full_name'] ?? 'Pelanggan'),
                'notes'         => (string) ($ct['notes'] ?? ''),
                'method'        => $payMethod,
                'actor'         => (string) ($ct['actor_name'] ?: 'Admin'),
                'amount'        => $amt,
                'account_id'    => $accId,
                'to_account_id' => null,
                'pop_id'        => $popId,
                'pop_code'      => (string) ($ct['pop_code'] ?: 'PUSAT'),
                'is_manual'     => false,
                'manual_id'     => null,
            ];
        }

        // 5. Direct Retail / Kantor / System Sold Vouchers, Paid Office Kasbon, & Upfront Reseller Tunai Voucher Batches (grouped by batch/day)
        $vcrRows = $this->db->query(
            "SELECT v.id, v.batch_code, v.package_id, v.profile_name, v.price, v.reseller_name, v.reseller_pay_method, v.reseller_commission_pct,
                    v.status, v.is_kasbon, v.kasbon_status, v.kasbon_paid_at, v.used_at, v.created_at, v.sale_channel, v.sold_by, p.name AS package_name,
                    COALESCE(rt.pop_id, res.pop_id, 1) AS eff_pop_id,
                    pop.code AS pop_code
             FROM vouchers v
             LEFT JOIN packages p ON p.id = v.package_id
             LEFT JOIN routers rt ON rt.id = v.router_id
             LEFT JOIN resellers res ON res.id = v.reseller_id
             LEFT JOIN pops pop ON pop.id = COALESCE(rt.pop_id, res.pop_id, 1)
             WHERE v.price > 0 AND COALESCE(v.is_unlimited, 0) = 0
               AND (
                    ((COALESCE(v.reseller_name, '') = '' OR (v.reseller_id IS NULL AND (v.reseller_name LIKE 'Portal Mandiri%' OR v.batch_code LIKE 'PORTAL-%'))) AND COALESCE(v.is_kasbon, 0) = 0 AND (v.status IN ('active', 'used', 'expired') OR LOWER(COALESCE(v.sale_channel, '')) IN ('kantor_cash', 'kantor_transfer', 'kantor_qris', 'system_portal')))
                    OR (COALESCE(v.reseller_name, '') = '' AND COALESCE(v.is_kasbon, 0) = 1 AND v.kasbon_status = 'paid')
                    OR LOWER(COALESCE(v.reseller_pay_method, '')) = 'tunai'
               )"
        );
        $vcrGroups = [];
        foreach ($vcrRows as $v) {
            $pm = strtolower(trim((string) ($v['reseller_pay_method'] ?? '')));
            $sc = strtolower(trim((string) ($v['sale_channel'] ?? '')));
            $isTunai = ($pm === 'tunai');
            if (!$isTunai && $sc === '' && (stripos((string) ($v['reseller_name'] ?? ''), 'Portal Mandiri') !== false || str_starts_with(strtoupper((string) ($v['batch_code'] ?? '')), 'PORTAL-'))) {
                $sc = 'system_portal';
            }
            $gross = round((float) ($v['price'] ?? 0), 2);
            $commPct = ($isTunai && (float) ($v['reseller_commission_pct'] ?? 0) > 0) ? min(60.0, (float) $v['reseller_commission_pct']) : 0.0;
            $net = max(0.0, round($gross * (1 - ($commPct / 100)), 2));
            if ($net <= 0) {
                continue;
            }
            $isPaidKasbonOffice = !$isTunai && (int) ($v['is_kasbon'] ?? 0) === 1 && (string) ($v['kasbon_status'] ?? '') === 'paid';
            $dt = $isPaidKasbonOffice && !empty($v['kasbon_paid_at'])
                ? (string) $v['kasbon_paid_at']
                : ((!$isTunai && !empty($v['used_at'])) ? (string) $v['used_at'] : (string) ($v['created_at'] ?? ''));
            $day = substr($dt, 0, 10);
            $ym = substr($dt, 0, 7);
            if ($ym !== '') {
                $periodSet[$ym] = true;
            }
            $popId = (int) ($v['eff_pop_id'] ?: 1);
            $methodLabel = match (true) {
                $isTunai                   => 'Tunai Kasir',
                $sc === 'kantor_qris'      => 'QRIS Kantor',
                $sc === 'system_portal'    => 'Payment Gateway / Portal',
                $sc === 'kantor_transfer'  => 'Transfer Bank Kantor',
                $sc === 'kantor_cash'      => 'Tunai Kasir Kantor',
                default                    => 'Portal / Retail',
            };
            $accId = $this->mapMethodToAccountId($methodLabel, $roleAccounts, $roleAccounts['cash'] ?? $defaultAccId);
            $gKey = ($isTunai ? 'TUN|' . $v['batch_code'] : 'RET|' . $day . '|' . ($v['package_id'] ?? $v['profile_name']) . '|' . $popId . '|' . ($sc ?: 'ret'));
            if (!isset($vcrGroups[$gKey])) {
                $vcrGroups[$gKey] = [
                    'uid'           => 'vcr-' . md5($gKey),
                    'sort_seq'      => 300000 + (int) $v['id'],
                    'tx_date'       => $dt,
                    'tx_day'        => $day,
                    'ref_no'        => (string) ($v['batch_code'] ?: ('VCR-' . str_replace('-', '', $day))),
                    'direction'     => 'in',
                    'source'        => 'voucher_sale',
                    'source_label'  => 'Penjualan Voucher',
                    'category'      => $isTunai ? 'Voucher Reseller Tunai' : ($sc === 'system_portal' ? 'Voucher System / Portal' : 'Voucher Kantor / Retail'),
                    'title'         => ($isTunai ? ($v['reseller_name'] ?: 'Mitra') . ' — ' : ($sc !== '' ? 'Kantor/Sys ' : 'Retail ')) . ($v['package_name'] ?: $v['profile_name']),
                    'notes'         => '',
                    'method'        => $methodLabel,
                    'actor'         => $isTunai ? ($v['reseller_name'] ?: 'Kasir') : ($v['sold_by'] ?: 'Hotspot Portal'),
                    'amount'        => 0.0,
                    'qty'           => 0,
                    'account_id'    => $accId,
                    'to_account_id' => null,
                    'pop_id'        => $popId,
                    'pop_code'      => (string) ($v['pop_code'] ?: 'PUSAT'),
                    'is_manual'     => false,
                    'manual_id'     => null,
                ];
            }
            $vcrGroups[$gKey]['amount'] += $net;
            $vcrGroups[$gKey]['qty']++;
        }
        foreach ($vcrGroups as $vg) {
            $vg['title'] .= ' (' . $vg['qty'] . ' vcr)';
            unset($vg['qty']);
            $allEvents[] = $vg;
        }

        // 6. Operational Expenses (includes Payroll, instant PSB fees, & Voucher costs automatically!)
        $expRows = $this->db->query(
            'SELECT e.*, pop.code AS pop_code FROM expenses e LEFT JOIN pops pop ON pop.id = e.pop_id'
        );
        foreach ($expRows as $ex) {
            $amt = round((float) ($ex['amount'] ?? 0), 2);
            if ($amt <= 0) {
                continue;
            }
            $dt = (string) ($ex['expense_date'] ?? substr((string) ($ex['created_at'] ?? ''), 0, 10));
            $fullDt = strlen($dt) === 10 ? ($dt . ' ' . substr((string) ($ex['created_at'] ?? '12:00:00'), 11, 8)) : $dt;
            $ym = substr($dt, 0, 7);
            if ($ym !== '') {
                $periodSet[$ym] = true;
            }
            $cat = (string) ($ex['category'] ?? 'Operasional');
            $srcKey = match (true) {
                $cat === 'Gaji & Payroll Karyawan' || $cat === 'Insentif & Bonus Karyawan' => 'payroll',
                $cat === 'Komisi & Fee PSB Karyawan' => 'psb_fee',
                str_contains(strtolower($cat), 'voucher') || str_contains(strtolower($cat), 'hotspot') => 'voucher_expense',
                default => 'expense',
            };
            $srcLbl = match ($srcKey) {
                'payroll' => 'Payroll Gaji',
                'psb_fee' => 'Fee PSB Karyawan',
                'voucher_expense' => 'Biaya Voucher',
                default => 'Pengeluaran Ops',
            };
            $explicitAccId = (int) ($ex['cash_account_id'] ?? 0);
            $accId = ($explicitAccId > 0 && isset($accountsById[$explicitAccId]))
                ? $explicitAccId
                : $this->mapMethodToAccountId((string) ($ex['payment_method'] ?? ''), $roleAccounts, $defaultAccId);
            $popId = (int) ($ex['pop_id'] ?: 1);
            $allEvents[] = [
                'uid'           => 'exp-' . $ex['id'],
                'sort_seq'      => 400000 + (int) $ex['id'],
                'tx_date'       => $fullDt,
                'tx_day'        => substr($dt, 0, 10),
                'ref_no'        => (string) ($ex['expense_no'] ?? ''),
                'direction'     => 'out',
                'source'        => $srcKey,
                'source_label'  => $srcLbl,
                'category'      => $cat,
                'title'         => (string) ($ex['title'] ?? '-'),
                'notes'         => trim(($ex['vendor'] && $ex['vendor'] !== '-' ? $ex['vendor'] . ' • ' : '') . ($ex['notes'] ?? '')),
                'method'        => (string) ($ex['payment_method'] ?? 'Kas Tunai'),
                'actor'         => (string) ($ex['created_by'] ?: 'Admin'),
                'amount'        => $amt,
                'account_id'    => $accId,
                'to_account_id' => null,
                'pop_id'        => $popId,
                'pop_code'      => (string) ($ex['pop_code'] ?: 'PUSAT'),
                'is_manual'     => false,
                'manual_id'     => null,
            ];
        }

        // 7. Manual Cashbook Entries (Pemasukan Lain, Pengeluaran Manual, Transfer Antar Akun)
        $manualRows = $this->db->query(
            "SELECT cb.*, pop.code AS pop_code
             FROM cashbook_entries cb
             LEFT JOIN pops pop ON pop.id = cb.pop_id
             WHERE COALESCE(cb.status, 'posted') = 'posted'"
        );
        foreach ($manualRows as $cb) {
            $amt = round((float) ($cb['amount'] ?? 0), 2);
            if ($amt <= 0) {
                continue;
            }
            $dt = (string) ($cb['entry_date'] ?? substr((string) ($cb['created_at'] ?? ''), 0, 10));
            $fullDt = strlen($dt) === 10 ? ($dt . ' ' . substr((string) ($cb['created_at'] ?? '12:00:00'), 11, 8)) : $dt;
            $ym = substr($dt, 0, 7);
            if ($ym !== '') {
                $periodSet[$ym] = true;
            }
            $eType = (string) ($cb['entry_type'] ?? 'in');
            $accId = (int) ($cb['account_id'] ?? $defaultAccId);
            $toAccId = !empty($cb['to_account_id']) ? (int) $cb['to_account_id'] : null;
            $popId = (int) ($cb['pop_id'] ?: 1);
            $srcLbl = $eType === 'transfer' ? 'Mutasi Antar Kas' : ($eType === 'in' ? 'Kas Masuk Manual' : 'Kas Keluar Manual');
            $allEvents[] = [
                'uid'           => 'man-' . $cb['id'],
                'sort_seq'      => 500000 + (int) $cb['id'],
                'tx_date'       => $fullDt,
                'tx_day'        => substr($dt, 0, 10),
                'ref_no'        => (string) ($cb['entry_no'] ?? ''),
                'direction'     => $eType,
                'source'        => $eType === 'transfer' ? 'transfer' : ($eType === 'in' ? 'manual_in' : 'manual_out'),
                'source_label'  => $srcLbl,
                'category'      => (string) ($cb['category'] ?? $srcLbl),
                'title'         => (string) ($cb['title'] ?? '-'),
                'notes'         => (string) ($cb['notes'] ?? ''),
                'method'        => (string) ($cb['payment_method'] ?? 'Kas Tunai'),
                'actor'         => (string) ($cb['created_by'] ?: 'Admin'),
                'amount'        => $amt,
                'account_id'    => $accId,
                'to_account_id' => $toAccId,
                'pop_id'        => $popId,
                'pop_code'      => (string) ($cb['pop_code'] ?: 'PUSAT'),
                'is_manual'     => true,
                'manual_id'     => (int) $cb['id'],
            ];
        }

        // Sort strictly chronologically ASC for exact balance propagation
        usort($allEvents, static function (array $a, array $b): int {
            $cmp = strcmp((string) $a['tx_date'], (string) $b['tx_date']);
            return $cmp !== 0 ? $cmp : ($a['sort_seq'] <=> $b['sort_seq']);
        });

        // Calculate live balances per account (respecting POP scope)
        foreach ($allEvents as $ev) {
            if ($effPop && (int) $ev['pop_id'] !== $effPop) {
                continue;
            }
            $amt = (float) $ev['amount'];
            $aid = (int) $ev['account_id'];
            if ($ev['direction'] === 'in') {
                if (isset($accountsById[$aid])) {
                    $accountsById[$aid]['total_in'] += $amt;
                    $accountsById[$aid]['live_balance'] += $amt;
                }
            } elseif ($ev['direction'] === 'out') {
                if (isset($accountsById[$aid])) {
                    $accountsById[$aid]['total_out'] += $amt;
                    $accountsById[$aid]['live_balance'] -= $amt;
                }
            } elseif ($ev['direction'] === 'transfer') {
                $tid = (int) ($ev['to_account_id'] ?? 0);
                if (isset($accountsById[$aid])) {
                    $accountsById[$aid]['total_out'] += $amt;
                    $accountsById[$aid]['live_balance'] -= $amt;
                }
                if ($tid > 0 && isset($accountsById[$tid])) {
                    $accountsById[$tid]['total_in'] += $amt;
                    $accountsById[$tid]['live_balance'] += $amt;
                }
            }
        }

        // Determine active window start/end dates for Saldo Awal + Mutasi Berjalan
        $winStart = '';
        $winEnd = '';
        if ($dateFrom !== '') {
            $winStart = $dateFrom;
        } elseif ($period !== '' && $period !== 'all') {
            $winStart = $period . '-01';
        }
        if ($dateTo !== '') {
            $winEnd = $dateTo;
        } elseif ($period !== '' && $period !== 'all') {
            $winEnd = date('Y-m-t', strtotime($period . '-01') ?: time());
        }

        // Opening Balance from cash_accounts
        $baseOpening = 0.0;
        if ($sourceFilter === 'all' && $directionFilter === 'all' && $q === '') {
            foreach ($accountsById as $acc) {
                if ($accountFilter !== null && (int) $acc['id'] !== $accountFilter) {
                    continue;
                }
                $baseOpening += (float) ($acc['opening_balance'] ?? 0);
            }
        }

        $computeEventDelta = static function (array $ev) use ($accountFilter): ?float {
            $amt = (float) $ev['amount'];
            $dir = (string) $ev['direction'];
            if ($accountFilter === null) {
                return match ($dir) {
                    'in'       => $amt,
                    'out'      => -$amt,
                    'transfer' => 0.0,
                    default    => 0.0,
                };
            }
            $aid = (int) $ev['account_id'];
            $tid = (int) ($ev['to_account_id'] ?? 0);
            if ($dir === 'transfer') {
                if ($aid === $accountFilter && $tid === $accountFilter) {
                    return 0.0;
                }
                if ($aid === $accountFilter) {
                    return -$amt;
                }
                if ($tid === $accountFilter) {
                    return $amt;
                }
                return null;
            }
            if ($aid !== $accountFilter) {
                return null;
            }
            return $dir === 'in' ? $amt : -$amt;
        };

        $openingBalance = $baseOpening;
        $ledgerAsc = [];
        $dailyMap = [];
        $inBySource = [];
        $outByCategory = [];

        $summary = [
            'opening_balance' => 0.0,
            'total_in'        => 0.0,
            'total_out'       => 0.0,
            'transfer_volume' => 0.0,
            'net_cashflow'    => 0.0,
            'closing_balance' => 0.0,
            'global_cash_now' => 0.0,
            'today_in'        => 0.0,
            'today_out'       => 0.0,
            'pending_in_cash' => 0.0,
            'pending_in_cnt'  => 0,
            'tx_count'        => 0,
        ];

        foreach ($accountsById as $acc) {
            if ($accountFilter === null || (int) $acc['id'] === $accountFilter) {
                $summary['global_cash_now'] += (float) $acc['live_balance'];
            }
        }

        foreach ($allEvents as $ev) {
            if ($effPop && (int) $ev['pop_id'] !== $effPop) {
                continue;
            }
            $delta = $computeEventDelta($ev);
            if ($delta === null) {
                continue;
            }

            $day = (string) $ev['tx_day'];
            if ($winStart !== '' && $day !== '' && $day < $winStart) {
                // Historical balance roll-forward before selected period window
                if ($sourceFilter === 'all' && $directionFilter === 'all' && $q === '') {
                    $openingBalance += $delta;
                }
                continue;
            }
            if ($winEnd !== '' && $day !== '' && $day > $winEnd) {
                continue;
            }

            // Determine display direction relative to selected account filter
            $effDir = (string) $ev['direction'];
            if ($accountFilter !== null && $effDir === 'transfer') {
                $effDir = ($delta >= 0) ? 'in' : 'out';
            }

            if ($directionFilter !== 'all' && $ev['direction'] !== $directionFilter) {
                if (!($accountFilter !== null && $ev['direction'] === 'transfer' && $effDir === $directionFilter)) {
                    continue;
                }
            }
            if ($sourceFilter !== 'all' && $ev['source'] !== $sourceFilter) {
                continue;
            }
            if ($q !== '') {
                $hay = strtolower(implode(' ', [
                    $ev['ref_no'],
                    $ev['title'],
                    $ev['category'],
                    $ev['source_label'],
                    $ev['notes'],
                    $ev['actor'],
                    $ev['method'],
                ]));
                if (!str_contains($hay, $q)) {
                    continue;
                }
            }

            // Daily & Breakdown stats
            $amt = (float) $ev['amount'];
            if ($delta > 0) {
                $summary['total_in'] += $delta;
                $sLbl = (string) $ev['source_label'];
                $inBySource[$sLbl] = ($inBySource[$sLbl] ?? 0.0) + $delta;
                if ($day === $today) {
                    $summary['today_in'] += $delta;
                }
            } elseif ($delta < 0) {
                $absOut = abs($delta);
                $summary['total_out'] += $absOut;
                $cLbl = (string) $ev['category'];
                $outByCategory[$cLbl] = ($outByCategory[$cLbl] ?? 0.0) + $absOut;
                if ($day === $today) {
                    $summary['today_out'] += $absOut;
                }
            } elseif ($ev['direction'] === 'transfer') {
                $summary['transfer_volume'] += $amt;
            }

            if ($day !== '') {
                if (!isset($dailyMap[$day])) {
                    $dailyMap[$day] = ['date' => $day, 'label' => substr($day, 5), 'in' => 0.0, 'out' => 0.0];
                }
                if ($delta > 0) {
                    $dailyMap[$day]['in'] += $delta;
                } elseif ($delta < 0) {
                    $dailyMap[$day]['out'] += abs($delta);
                }
            }

            $ev['delta'] = round($delta, 2);
            $ev['account_name'] = (string) ($accountsById[(int) $ev['account_id']]['name'] ?? 'Kas');
            $ev['to_account_name'] = $ev['to_account_id'] ? (string) ($accountsById[(int) $ev['to_account_id']]['name'] ?? '-') : '';
            $ledgerAsc[] = $ev;
        }

        // Compute running balance chronologically ASC, then flip DESC for display
        $running = round($openingBalance, 2);
        foreach ($ledgerAsc as &$row) {
            $running = round($running + (float) $row['delta'], 2);
            $row['running_balance'] = $running;
        }
        unset($row);

        $summary['opening_balance'] = round($openingBalance, 2);
        $summary['net_cashflow'] = round($summary['total_in'] - $summary['total_out'], 2);
        $summary['margin_pct'] = $summary['total_in'] > 0
            ? round((($summary['total_in'] - $summary['total_out']) / $summary['total_in']) * 100, 1)
            : 0.0;
        $summary['closing_balance'] = round($running, 2);
        $summary['global_cash_now'] = round($summary['global_cash_now'], 2);
        $summary['total_in'] = round($summary['total_in'], 2);
        $summary['total_out'] = round($summary['total_out'], 2);
        $summary['today_in'] = round($summary['today_in'], 2);
        $summary['today_out'] = round($summary['today_out'], 2);
        $summary['transfer_volume'] = round($summary['transfer_volume'], 2);
        $summary['tx_count'] = count($ledgerAsc);

        // Pending funds awaiting validation (Pelanggan + Reseller + Topup)
        $popCust = $effPop ? ' AND c.pop_id = :pid' : '';
        $popRes = $effPop ? ' AND rbp.pop_id = :pid' : '';
        $popTop = $effPop ? ' AND r.pop_id = :pid' : '';
        $pArg = $effPop ? [':pid' => $effPop] : [];

        $pendCust = $this->db->queryOne(
            "SELECT COALESCE(SUM(pay.amount), 0) AS amt, COUNT(*) AS cnt FROM payments pay JOIN customers c ON c.id = pay.customer_id WHERE COALESCE(pay.validation_status, 'validated') = 'pending'{$popCust}",
            $pArg
        );
        $pendRes = $this->db->queryOne(
            "SELECT COALESCE(SUM(rbp.amount), 0) AS amt, COUNT(*) AS cnt FROM reseller_bill_payments rbp WHERE COALESCE(rbp.validation_status, 'validated') = 'pending'{$popRes}",
            $pArg
        );
        $pendTop = $this->db->queryOne(
            "SELECT COALESCE(SUM(q.amount), 0) AS amt, COUNT(*) AS cnt FROM reseller_topup_requests q JOIN resellers r ON r.id = q.reseller_id WHERE q.status = 'pending'{$popTop}",
            $pArg
        );
        $summary['pending_in_cash'] = round((float) ($pendCust['amt'] ?? 0) + (float) ($pendRes['amt'] ?? 0) + (float) ($pendTop['amt'] ?? 0), 2);
        $summary['pending_in_cnt'] = (int) ($pendCust['cnt'] ?? 0) + (int) ($pendRes['cnt'] ?? 0) + (int) ($pendTop['cnt'] ?? 0);

        $ledgerDesc = array_reverse($ledgerAsc);
        ksort($dailyMap);

        arsort($inBySource);
        arsort($outByCategory);
        $inBreakdown = [];
        foreach ($inBySource as $k => $v) {
            $inBreakdown[] = ['label' => $k, 'total' => round($v, 2), 'pct' => $summary['total_in'] > 0 ? round(($v / $summary['total_in']) * 100, 1) : 0.0];
        }
        $outBreakdown = [];
        foreach ($outByCategory as $k => $v) {
            $outBreakdown[] = ['label' => $k, 'total' => round($v, 2), 'pct' => $summary['total_out'] > 0 ? round(($v / $summary['total_out']) * 100, 1) : 0.0];
        }

        $periods = array_keys($periodSet);
        rsort($periods);
        $pops = $this->db->query(
            'SELECT id, code, name, city FROM pops' . ($popScope ? ' WHERE id = :pid' : '') . ' ORDER BY id ASC',
            $popScope ? [':pid' => $popScope] : []
        );

        $activeAccounts = array_values(array_filter(
            $accountsById,
            static fn (array $a): bool => (int) ($a['is_active'] ?? 1) === 1
        ));
        if (empty($activeAccounts)) {
            $activeAccounts = array_values($accountsById);
        }
        $unlimited = !empty($filters['unlimited']);

        return [
            'period'          => $period,
            'today'           => $today,
            'accounts'        => $activeAccounts,
            'summary'         => $summary,
            'ledger'          => $unlimited ? $ledgerDesc : array_slice($ledgerDesc, 0, 350),
            'total_ledger'    => count($ledgerDesc),
            'daily_series'    => array_values(array_slice($dailyMap, -21, null, true)),
            'in_breakdown'    => $inBreakdown,
            'out_breakdown'   => $outBreakdown,
            'pending_detail'  => [
                'customer_amt' => round((float) ($pendCust['amt'] ?? 0), 2),
                'customer_cnt' => (int) ($pendCust['cnt'] ?? 0),
                'reseller_amt' => round((float) ($pendRes['amt'] ?? 0), 2),
                'reseller_cnt' => (int) ($pendRes['cnt'] ?? 0),
                'topup_amt'    => round((float) ($pendTop['amt'] ?? 0), 2),
                'topup_cnt'    => (int) ($pendTop['cnt'] ?? 0),
            ],
            'periods'         => $periods,
            'pops'            => $pops,
            'manual_in_cats'  => self::MANUAL_IN_CATEGORIES,
            'manual_out_cats' => self::MANUAL_OUT_CATEGORIES,
        ];
    }

    public function saveAccount(array $in, array $actor): array
    {
        $id = !empty($in['id']) ? (int) $in['id'] : null;
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new \RuntimeException('Nama Akun Kas / Rekening Bank wajib diisi.');
        }
        $type = strtolower(trim((string) ($in['account_type'] ?? 'bank')));
        if (!in_array($type, ['cash', 'bank', 'ewallet', 'gateway'], true)) {
            $type = 'bank';
        }
        $code = strtoupper(preg_replace('/[^A-Z0-9_-]/', '', trim((string) ($in['code'] ?? ''))));
        if ($code === '') {
            $code = 'KAS-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
        }
        $opening = round((float) ($in['opening_balance'] ?? 0), 2);
        $now = date('Y-m-d H:i:s');

        $payload = [
            'code'            => $code,
            'name'            => mb_substr($name, 0, 120),
            'account_type'    => $type,
            'bank_name'       => mb_substr(trim((string) ($in['bank_name'] ?? '')), 0, 100),
            'account_number'  => mb_substr(trim((string) ($in['account_number'] ?? '')), 0, 60),
            'opening_balance' => $opening,
            'pop_id'          => !empty($in['pop_id']) ? (int) $in['pop_id'] : null,
            'is_active'       => isset($in['is_active']) ? (int) ((bool) $in['is_active']) : 1,
            'notes'           => mb_substr(trim((string) ($in['notes'] ?? '')), 0, 300),
            'updated_at'      => $now,
        ];

        if ($id) {
            $dup = $this->db->queryOne('SELECT id FROM cash_accounts WHERE code = :c AND id != :id', [':c' => $code, ':id' => $id]);
            if ($dup) {
                throw new \RuntimeException("Kode akun {$code} sudah dipakai akun kas lain.");
            }
            $this->db->update('cash_accounts', $payload, 'id = :id', [':id' => $id]);
        } else {
            if ($this->db->queryOne('SELECT id FROM cash_accounts WHERE code = :c', [':c' => $code])) {
                $code .= '-' . random_int(10, 99);
                $payload['code'] = $code;
            }
            $payload['created_at'] = $now;
            $id = $this->db->insert('cash_accounts', $payload);
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'CASH_ACCOUNT_SAVE',
            "Simpan akun kas {$code} ({$name}) saldo awal Rp " . number_format($opening, 0, ',', '.'),
            'cash_account',
            $id
        );

        return ['id' => $id, 'code' => $code, 'name' => $name];
    }

    public function createEntry(array $in, array $actor, ?int $popScope = null): array
    {
        $type = strtolower(trim((string) ($in['entry_type'] ?? 'in')));
        if (!in_array($type, ['in', 'out', 'transfer'], true)) {
            throw new \RuntimeException('Jenis transaksi harus Pemasukan (in), Pengeluaran (out), atau Mutasi Antar Kas (transfer).');
        }
        $amount = round((float) ($in['amount'] ?? 0), 2);
        if ($amount <= 0) {
            throw new \RuntimeException('Nominal transaksi harus lebih dari Rp 0.');
        }
        $accountId = (int) ($in['account_id'] ?? 0);
        if ($accountId <= 0 || !$this->db->queryOne('SELECT id FROM cash_accounts WHERE id = :id', [':id' => $accountId])) {
            throw new \RuntimeException('Pilih Akun Kas / Rekening Bank yang valid.');
        }
        $toAccountId = !empty($in['to_account_id']) ? (int) $in['to_account_id'] : null;
        if ($type === 'transfer') {
            if (!$toAccountId || !$this->db->queryOne('SELECT id FROM cash_accounts WHERE id = :id', [':id' => $toAccountId])) {
                throw new \RuntimeException('Pilih Akun Tujuan transfer yang valid.');
            }
            if ($toAccountId === $accountId) {
                throw new \RuntimeException('Akun asal dan akun tujuan transfer harus berbeda.');
            }
        } else {
            $toAccountId = null;
        }

        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '') {
            throw new \RuntimeException('Keterangan transaksi kas wajib diisi.');
        }
        $category = trim((string) ($in['category'] ?? ($type === 'transfer' ? 'Mutasi Antar Akun Kas' : ($type === 'in' ? 'Pemasukan Lain-lain' : 'Pengeluaran Kas'))));
        $entryDate = $this->sanitizeDate((string) ($in['entry_date'] ?? date('Y-m-d'))) ?: date('Y-m-d');
        $method = trim((string) ($in['payment_method'] ?? ($type === 'transfer' ? 'Transfer Internal' : 'Kas Tunai'))) ?: 'Kas Tunai';
        $refNo = trim((string) ($in['reference_no'] ?? ''));
        $notes = trim((string) ($in['notes'] ?? ''));
        $popId = $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : 1);

        $pfx = $type === 'transfer' ? 'TRF' : ($type === 'in' ? 'KSM' : 'KSK');
        $seq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM cashbook_entries')['m'] ?? 0)) + 101;
        $entryNo = "{$pfx}-" . date('Ym') . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        $now = date('Y-m-d H:i:s');

        $id = $this->db->insert('cashbook_entries', [
            'entry_no'       => $entryNo,
            'entry_type'     => $type,
            'account_id'     => $accountId,
            'to_account_id'  => $toAccountId,
            'category'       => mb_substr($category, 0, 100),
            'title'          => mb_substr($title, 0, 180),
            'amount'         => $amount,
            'entry_date'     => $entryDate,
            'payment_method' => mb_substr($method, 0, 60),
            'reference_no'   => mb_substr($refNo, 0, 100),
            'pop_id'         => $popId,
            'notes'          => $notes,
            'status'         => 'posted',
            'created_by'     => $actor['full_name'] ?? 'Admin',
            'created_at'     => $now,
        ]);

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'CASHBOOK_ENTRY_CREATE',
            "Catat Buku Kas {$entryNo} ({$type}): {$title} Rp " . number_format($amount, 0, ',', '.'),
            'cashbook_entry',
            $id
        );

        return ['id' => $id, 'entry_no' => $entryNo, 'entry_type' => $type, 'amount' => $amount];
    }

    public function voidEntry(int $entryId, array $actor): array
    {
        $row = $this->db->queryOne('SELECT * FROM cashbook_entries WHERE id = :id', [':id' => $entryId]);
        if (!$row) {
            throw new \RuntimeException('Entri Buku Kas tidak ditemukan.');
        }
        if ((string) ($row['status'] ?? 'posted') === 'void') {
            throw new \RuntimeException("Entri {$row['entry_no']} sudah dibatalkan sebelumnya.");
        }
        $this->db->update('cashbook_entries', ['status' => 'void'], 'id = :id', [':id' => $entryId]);
        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'CASHBOOK_ENTRY_VOID',
            "Batalkan entri Buku Kas {$row['entry_no']} ({$row['title']}) Rp " . number_format((float) $row['amount'], 0, ',', '.'),
            'cashbook_entry',
            $entryId
        );
        return ['id' => $entryId, 'entry_no' => $row['entry_no']];
    }
}
