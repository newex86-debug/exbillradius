<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

/**
 * ISP Tax & Regulatory Compliance Engine (PPN, BHP Telekomunikasi & Kontribusi USO/KPU)
 * - Aggregates customer invoices, validated payments, and voucher sales without double counting
 * - Reconciles PPN Keluaran vs PPN Masukan (including PMK 131/2024 DPP Nilai Lain support)
 * - Computes BHP Telekomunikasi (0.5%) & USO (1.25%) from net telecom revenue after allowed deductions
 * - Tracks NTPN / Simfoni PNBP settlements with optional sync to Global Cashbook
 */
class TaxComplianceService
{
    public const ENTRY_TYPES = [
        'ppn_masukan',
        'bhp_deduction',
        'payment_ppn',
        'payment_bhp',
        'payment_uso',
    ];

    private Database $db;
    private Auth $auth;
    private VoucherFinanceService $voucherFinance;
    private GlobalCashbookService $cashbook;

    public function __construct(
        Database $db,
        Auth $auth,
        ?VoucherFinanceService $voucherFinance = null,
        ?GlobalCashbookService $cashbook = null
    ) {
        $this->db = $db;
        $this->auth = $auth;
        $this->voucherFinance = $voucherFinance ?? new VoucherFinanceService($db, $auth);
        $this->cashbook = $cashbook ?? new GlobalCashbookService($db, $auth);
    }

    public function getConfig(): array
    {
        $defaults = [
            'ppn_rate' => 11.0,
            'ppn_dpp_mode' => 'standard', // 'standard' | 'dpp_nilai_lain'
            'ppn_voucher_included' => true,
            'bhp_rate' => 0.5,
            'uso_rate' => 1.25,
            'bhp_basis' => 'cash', // 'cash' | 'accrual'
            'bhp_include_voucher' => true,
            'bhp_include_ppn' => false,
            'isp_legal_name' => 'PT VizBill Telekomunikasi Nusantara',
            'isp_npwp' => '',
        ];

        $rows = $this->db->query('SELECT setting_key, setting_value FROM settings');
        $map = [];
        foreach ($rows as $r) {
            $map[(string) $r['setting_key']] = (string) ($r['setting_value'] ?? '');
        }

        $ppnRate = isset($map['ppn_rate']) && is_numeric($map['ppn_rate']) ? (float) $map['ppn_rate'] : 11.0;
        $dppMode = (($map['ppn_dpp_mode'] ?? 'standard') === 'dpp_nilai_lain') ? 'dpp_nilai_lain' : 'standard';
        $effPpn = $dppMode === 'dpp_nilai_lain' ? round(($ppnRate * 11.0) / 12.0, 4) : $ppnRate;

        return [
            'ppn_rate' => round(max(0.0, min(30.0, $ppnRate)), 2),
            'effective_ppn_rate' => $effPpn,
            'ppn_dpp_mode' => $dppMode,
            'ppn_voucher_included' => !isset($map['ppn_voucher_included']) || $map['ppn_voucher_included'] === '1',
            'bhp_rate' => isset($map['bhp_rate']) && is_numeric($map['bhp_rate']) ? round((float) $map['bhp_rate'], 3) : 0.5,
            'uso_rate' => isset($map['uso_rate']) && is_numeric($map['uso_rate']) ? round((float) $map['uso_rate'], 3) : 1.25,
            'bhp_basis' => (($map['bhp_basis'] ?? 'cash') === 'accrual') ? 'accrual' : 'cash',
            'bhp_include_voucher' => !isset($map['bhp_include_voucher']) || $map['bhp_include_voucher'] === '1',
            'bhp_include_ppn' => isset($map['bhp_include_ppn']) && $map['bhp_include_ppn'] === '1',
            'isp_legal_name' => $map['isp_legal_name'] ?? $defaults['isp_legal_name'],
            'isp_npwp' => $map['isp_npwp'] ?? '',
            'isp_address' => $map['isp_address'] ?? '',
        ];
    }

    public function saveConfig(array $in, array $actor): array
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);

        $pairs = [];
        if (array_key_exists('ppn_rate', $in)) {
            $pairs['ppn_rate'] = [(string) round(max(0.0, min(30.0, (float) $in['ppn_rate'])), 2), 'billing'];
        }
        if (array_key_exists('ppn_dpp_mode', $in)) {
            $pairs['ppn_dpp_mode'] = [((string) $in['ppn_dpp_mode'] === 'dpp_nilai_lain') ? 'dpp_nilai_lain' : 'standard', 'tax'];
        }
        if (array_key_exists('ppn_voucher_included', $in)) {
            $pairs['ppn_voucher_included'] = [!empty($in['ppn_voucher_included']) ? '1' : '0', 'tax'];
        }
        if (array_key_exists('bhp_rate', $in)) {
            $pairs['bhp_rate'] = [(string) round(max(0.0, min(10.0, (float) $in['bhp_rate'])), 3), 'tax'];
        }
        if (array_key_exists('uso_rate', $in)) {
            $pairs['uso_rate'] = [(string) round(max(0.0, min(10.0, (float) $in['uso_rate'])), 3), 'tax'];
        }
        if (array_key_exists('bhp_basis', $in)) {
            $pairs['bhp_basis'] = [((string) $in['bhp_basis'] === 'accrual') ? 'accrual' : 'cash', 'tax'];
        }
        if (array_key_exists('bhp_include_voucher', $in)) {
            $pairs['bhp_include_voucher'] = [!empty($in['bhp_include_voucher']) ? '1' : '0', 'tax'];
        }
        if (array_key_exists('bhp_include_ppn', $in)) {
            $pairs['bhp_include_ppn'] = [!empty($in['bhp_include_ppn']) ? '1' : '0', 'tax'];
        }
        if (array_key_exists('isp_legal_name', $in)) {
            $pairs['isp_legal_name'] = [trim((string) $in['isp_legal_name']), 'company'];
        }
        if (array_key_exists('isp_npwp', $in)) {
            $pairs['isp_npwp'] = [trim((string) $in['isp_npwp']), 'company'];
        }

        $now = date('Y-m-d H:i:s');
        foreach ($pairs as $k => [$v, $grp]) {
            $ex = $this->db->queryOne('SELECT setting_key FROM settings WHERE setting_key = :k', [':k' => $k]);
            if ($ex) {
                $this->db->execute('UPDATE settings SET setting_value = :v, updated_at = :u WHERE setting_key = :k', [':v' => $v, ':u' => $now, ':k' => $k]);
            } else {
                $this->db->insert('settings', ['setting_key' => $k, 'setting_value' => $v, 'setting_group' => $grp, 'updated_at' => $now]);
            }
        }

        $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'TAX_CONFIG_SAVE', 'Update tarif & aturan PPN, BHP, dan USO ISP');
        return $this->getConfig();
    }

    public function resolveWindow(array $filters = []): array
    {
        $curMonth = date('Y-m');
        $curYear = date('Y');
        $scope = strtolower(trim((string) ($filters['scope'] ?? 'month')));
        if (!in_array($scope, ['month', 'quarter', 'year', 'custom'], true)) {
            $scope = 'month';
        }

        $year = preg_match('/^\d{4}$/', (string) ($filters['year'] ?? '')) ? (string) $filters['year'] : $curYear;
        $period = preg_match('/^\d{4}-\d{2}$/', (string) ($filters['period'] ?? '')) ? (string) $filters['period'] : $curMonth;
        $quarter = max(1, min(4, (int) ($filters['quarter'] ?? ceil((int) date('n') / 3))));

        $dateFrom = $this->sanitizeDate((string) ($filters['date_from'] ?? ''));
        $dateTo = $this->sanitizeDate((string) ($filters['date_to'] ?? ''));

        if ($scope === 'month') {
            $year = substr($period, 0, 4);
            $dateFrom = $period . '-01';
            $dateTo = date('Y-m-t', strtotime($dateFrom));
            $label = 'Bulan ' . date('M Y', strtotime($dateFrom));
        } elseif ($scope === 'quarter') {
            $mStart = ($quarter - 1) * 3 + 1;
            $mEnd = $mStart + 2;
            $dateFrom = sprintf('%s-%02d-01', $year, $mStart);
            $dateTo = date('Y-m-t', strtotime(sprintf('%s-%02d-01', $year, $mEnd)));
            $label = "Triwulan Q{$quarter} {$year}";
        } elseif ($scope === 'year') {
            $dateFrom = "{$year}-01-01";
            $dateTo = "{$year}-12-31";
            $label = "Tahun Pajak {$year}";
        } else {
            if ($dateFrom === '') {
                $dateFrom = $year . '-01-01';
            }
            if ($dateTo === '') {
                $dateTo = $year . '-12-31';
            }
            $year = substr($dateFrom, 0, 4);
            $label = "{$dateFrom} s/d {$dateTo}";
        }

        return [
            'scope' => $scope,
            'period' => $period,
            'year' => $year,
            'quarter' => $quarter,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'label' => $label,
        ];
    }

    public function getOverview(?int $popScope = null, array $filters = []): array
    {
        $cfg = $this->getConfig();
        $win = $this->resolveWindow($filters);
        $basis = in_array((string) ($filters['basis'] ?? ''), ['cash', 'accrual'], true)
            ? (string) $filters['basis']
            : $cfg['bhp_basis'];

        $popFilterRaw = trim((string) ($filters['pop_filter'] ?? 'all'));
        $effPop = $popScope ?: ($popFilterRaw !== '' && $popFilterRaw !== 'all' ? (int) $popFilterRaw : null);
        $q = strtolower(trim((string) ($filters['q'] ?? '')));

        $periodSlice = $this->computeSlice($win['date_from'], $win['date_to'], $effPop, $cfg, $basis, true, $q);

        // Build 12-month annual summary for the selected year
        $monthlySeries = [];
        for ($m = 1; $m <= 12; $m++) {
            $ym = sprintf('%s-%02d', $win['year'], $m);
            $df = $ym . '-01';
            $dt = date('Y-m-t', strtotime($df));
            $ms = $this->computeSlice($df, $dt, $effPop, $cfg, $basis, false, '');
            $sm = $ms['summary'];
            $monthlySeries[] = [
                'month' => $m,
                'ym' => $ym,
                'label' => date('M', strtotime($df)),
                'cust_dpp' => $sm['cust_dpp'],
                'voucher_dpp' => $sm['voucher_dpp'],
                'bhp_base' => $sm['bhp_uso_base'],
                'ppn_keluaran' => $sm['ppn_keluaran'],
                'ppn_masukan' => $sm['ppn_masukan'],
                'ppn_net_due' => $sm['ppn_net_due'],
                'bhp_due' => $sm['bhp_due'],
                'uso_due' => $sm['uso_due'],
                'total_tax_due' => $sm['total_all_obligations'],
                'total_paid' => $sm['total_paid_all'],
            ];
        }

        $pops = $this->db->query('SELECT id, code, name FROM pops ORDER BY id ASC');
        $cashAccounts = $this->db->query('SELECT id, code, name, account_type FROM cash_accounts WHERE is_active = 1 ORDER BY is_default DESC, id ASC');

        return [
            'config' => $cfg,
            'window' => $win,
            'basis' => $basis,
            'summary' => $periodSlice['summary'],
            'invoice_rows' => $periodSlice['invoice_rows'],
            'entries' => $periodSlice['entries'],
            'monthly_series' => $monthlySeries,
            'pops' => $pops,
            'cash_accounts' => $cashAccounts,
        ];
    }

    public function addEntry(array $in, array $actor, ?int $popScope = null): array
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        $type = trim((string) ($in['entry_type'] ?? ''));
        if (!in_array($type, self::ENTRY_TYPES, true)) {
            throw new \InvalidArgumentException('Tipe entri pajak tidak valid.');
        }

        $txDate = $this->sanitizeDate((string) ($in['tx_date'] ?? date('Y-m-d'))) ?: date('Y-m-d');
        $period = preg_match('/^\d{4}-\d{2}$/', (string) ($in['period'] ?? ''))
            ? (string) $in['period']
            : substr($txDate, 0, 7);

        $docNo = trim((string) ($in['doc_no'] ?? ''));
        $vendorName = trim((string) ($in['vendor_name'] ?? ''));
        $vendorNpwp = trim((string) ($in['vendor_npwp'] ?? ''));
        $dppAmount = round(max(0.0, (float) ($in['dpp_amount'] ?? 0)), 2);
        $taxAmount = round(max(0.0, (float) ($in['tax_amount'] ?? 0)), 2);
        $notes = trim((string) ($in['notes'] ?? ''));
        $popId = $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : 1);

        if ($type === 'ppn_masukan') {
            if ($vendorName === '') {
                throw new \InvalidArgumentException('Nama Supplier / Lawan Transaksi PKP wajib diisi.');
            }
            if ($taxAmount <= 0 && $dppAmount > 0) {
                $cfg = $this->getConfig();
                $taxAmount = round($dppAmount * ($cfg['effective_ppn_rate'] / 100), 2);
            }
            if ($taxAmount <= 0) {
                throw new \InvalidArgumentException('Nominal PPN Masukan harus lebih besar dari Rp 0.');
            }
        } elseif ($type === 'bhp_deduction') {
            if ($vendorName === '') {
                throw new \InvalidArgumentException('Uraian / Nama Operator Interkoneksi wajib diisi.');
            }
            if ($dppAmount <= 0) {
                throw new \InvalidArgumentException('Nilai pengurang BHP/USO harus lebih dari Rp 0.');
            }
            $taxAmount = 0.0;
        } else {
            // Tax/PNBP Payment
            if ($taxAmount <= 0) {
                throw new \InvalidArgumentException('Nominal setoran harus lebih dari Rp 0.');
            }
            if ($vendorName === '') {
                $vendorName = $type === 'payment_ppn' ? 'Kas Negara (e-Billing DJP)' : ($type === 'payment_bhp' ? 'PNBP Komdigi (Simfoni)' : 'Kontribusi USO (BAKTI Komdigi)');
            }
        }

        $cashbookEntryId = null;
        if (in_array($type, ['payment_ppn', 'payment_bhp', 'payment_uso'], true) && !empty($in['record_cashbook'])) {
            $accId = (int) ($in['account_id'] ?? 0);
            if ($accId <= 0) {
                $defAcc = $this->db->queryOne('SELECT id FROM cash_accounts WHERE is_active = 1 ORDER BY is_default DESC, id ASC LIMIT 1');
                $accId = (int) ($defAcc['id'] ?? 0);
            }
            if ($accId > 0) {
                $lbl = $type === 'payment_ppn' ? 'Setoran PPN DJP' : ($type === 'payment_bhp' ? 'Setoran BHP Telekomunikasi' : 'Setoran Kontribusi USO');
                $cb = $this->cashbook->createEntry([
                    'entry_type' => 'out',
                    'account_id' => $accId,
                    'category' => 'Pajak & PNBP ISP (PPN/BHP/USO)',
                    'title' => $lbl . ($docNo !== '' ? " [{$docNo}]" : '') . " ({$period})",
                    'amount' => $taxAmount,
                    'entry_date' => $txDate,
                    'payment_method' => trim((string) ($in['payment_method'] ?? 'Transfer Bank')),
                    'reference_no' => $docNo,
                    'notes' => $notes !== '' ? $notes : $vendorName,
                ], $actor, $popId);
                $cashbookEntryId = (int) ($cb['id'] ?? 0);
            }
        }

        $id = $this->db->insert('isp_tax_entries', [
            'period' => $period,
            'tx_date' => $txDate,
            'entry_type' => $type,
            'doc_no' => $docNo,
            'vendor_name' => $vendorName,
            'vendor_npwp' => $vendorNpwp,
            'dpp_amount' => $dppAmount,
            'tax_amount' => $taxAmount,
            'pop_id' => $popId,
            'cashbook_entry_id' => $cashbookEntryId,
            'notes' => $notes,
            'created_by' => (string) ($actor['full_name'] ?? 'Admin'),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'TAX_ENTRY_CREATE', "Catat {$type} ({$period}): {$vendorName}", 'isp_tax_entries', $id);
        return $this->db->queryOne('SELECT * FROM isp_tax_entries WHERE id = :id', [':id' => $id]) ?: ['id' => $id];
    }

    public function deleteEntry(int $id, array $actor): void
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        $row = $this->db->queryOne('SELECT * FROM isp_tax_entries WHERE id = :id', [':id' => $id]);
        if (!$row) {
            throw new \RuntimeException('Entri pajak tidak ditemukan.');
        }
        if (!empty($row['cashbook_entry_id'])) {
            try {
                $this->cashbook->voidEntry((int) $row['cashbook_entry_id'], $actor);
            } catch (\Throwable $e) {
                // Already voided
            }
        }
        $this->db->execute('DELETE FROM isp_tax_entries WHERE id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'TAX_ENTRY_DELETE', "Hapus entri pajak #{$id} ({$row['entry_type']})", 'isp_tax_entries', $id);
    }

    private function computeSlice(
        string $dateFrom,
        string $dateTo,
        ?int $popId,
        array $cfg,
        string $basis,
        bool $includeRows,
        string $q
    ): array {
        $effRate = (float) ($cfg['effective_ppn_rate'] ?? 11.0);
        $custDpp = 0.0;
        $custPpn = 0.0;
        $custNonPpnSales = 0.0;
        $custUniqueCodes = 0.0;
        $custGrossBilled = 0.0;
        $custCount = 0;
        $invoiceRows = [];

        if ($basis === 'accrual') {
            $where = ["i.status != 'cancelled'", 'i.issue_date >= :df', 'i.issue_date <= :dt'];
            $params = [':df' => $dateFrom, ':dt' => $dateTo];
            if ($popId) {
                $where[] = 'c.pop_id = :pid';
                $params[':pid'] = $popId;
            }
            $rows = $this->db->query(
                "SELECT i.id, i.invoice_no, i.issue_date, i.billing_period, i.subtotal, i.tax_amount,
                        i.discount_amount, i.late_fee, i.unique_code, i.total_amount, i.paid_amount, i.status,
                        c.full_name, c.customer_code, c.service_type, c.ppn_mode AS cust_ppn_mode, p.name AS package_name, p.ppn_included,
                        pop.code AS pop_code
                 FROM invoices i
                 JOIN customers c ON c.id = i.customer_id
                 LEFT JOIN packages p ON p.id = i.package_id
                 LEFT JOIN pops pop ON pop.id = c.pop_id
                 WHERE " . implode(' AND ', $where) . ' ORDER BY i.issue_date DESC, i.id DESC',
                $params
            );
            foreach ($rows as $r) {
                $base = max(0.0, (float) ($r['subtotal'] ?? 0) + (float) ($r['late_fee'] ?? 0));
                $taxCol = round((float) ($r['tax_amount'] ?? 0), 2);
                $ppnInc = (($r['cust_ppn_mode'] ?? 'inherit') === 'no_ppn') ? false : !empty($r['ppn_included']);
                [$dpp, $ppn, $modeLabel] = $this->splitTaxComponents($base, $taxCol, $ppnInc, $effRate);

                $custDpp += $dpp;
                $custPpn += $ppn;
                if ($ppn <= 0) {
                    $custNonPpnSales += $dpp;
                }
                $custUniqueCodes += (float) ($r['unique_code'] ?? 0);
                $custGrossBilled += ($dpp + $ppn);
                $custCount++;

                if ($includeRows) {
                    $hay = strtolower(($r['invoice_no'] ?? '') . ' ' . ($r['full_name'] ?? '') . ' ' . ($r['package_name'] ?? '') . ' ' . $modeLabel);
                    if ($q === '' || str_contains($hay, $q)) {
                        $invoiceRows[] = [
                            'date' => $r['issue_date'],
                            'doc_no' => $r['invoice_no'],
                            'customer' => $r['full_name'],
                            'customer_code' => $r['customer_code'],
                            'package_name' => $r['package_name'] ?: '-',
                            'pop_code' => $r['pop_code'] ?: 'PUSAT',
                            'tax_mode' => $modeLabel,
                            'dpp' => $dpp,
                            'ppn' => $ppn,
                            'total' => round($dpp + $ppn, 2),
                            'status' => $r['status'],
                        ];
                    }
                }
            }
        } else {
            // Cash basis: validated payments in date window, proportionally mapped to invoice DPP & PPN
            $where = [
                "COALESCE(pay.validation_status, 'validated') = 'validated'",
                "SUBSTR(COALESCE(pay.validated_at, pay.paid_at), 1, 10) >= :df",
                "SUBSTR(COALESCE(pay.validated_at, pay.paid_at), 1, 10) <= :dt",
            ];
            $params = [':df' => $dateFrom, ':dt' => $dateTo];
            if ($popId) {
                $where[] = 'c.pop_id = :pid';
                $params[':pid'] = $popId;
            }
            $rows = $this->db->query(
                "SELECT pay.id, pay.receipt_no, pay.amount AS paid_amt, COALESCE(pay.validated_at, pay.paid_at) AS eff_dt,
                        i.invoice_no, i.subtotal, i.tax_amount, i.late_fee, i.unique_code, i.total_amount, i.status,
                        c.full_name, c.customer_code, c.ppn_mode AS cust_ppn_mode, p.name AS package_name, p.ppn_included,
                        pop.code AS pop_code
                 FROM payments pay
                 JOIN invoices i ON i.id = pay.invoice_id
                 JOIN customers c ON c.id = pay.customer_id
                 LEFT JOIN packages p ON p.id = i.package_id
                 LEFT JOIN pops pop ON pop.id = c.pop_id
                 WHERE " . implode(' AND ', $where) . ' ORDER BY eff_dt DESC, pay.id DESC',
                $params
            );
            foreach ($rows as $r) {
                $paidAmt = round((float) ($r['paid_amt'] ?? 0), 2);
                if ($paidAmt <= 0) {
                    continue;
                }
                $base = max(0.0, (float) ($r['subtotal'] ?? 0) + (float) ($r['late_fee'] ?? 0));
                $taxCol = round((float) ($r['tax_amount'] ?? 0), 2);
                $ppnInc = (($r['cust_ppn_mode'] ?? 'inherit') === 'no_ppn') ? false : !empty($r['ppn_included']);
                [$invDpp, $invPpn, $modeLabel] = $this->splitTaxComponents($base, $taxCol, $ppnInc, $effRate);

                $invTotal = max(1.0, (float) ($r['total_amount'] ?? ($invDpp + $invPpn)));
                $ratio = min(1.0, $paidAmt / $invTotal);
                $dpp = round($invDpp * $ratio, 2);
                $ppn = round($invPpn * $ratio, 2);
                $uniqShare = round((float) ($r['unique_code'] ?? 0) * $ratio, 2);

                $custDpp += $dpp;
                $custPpn += $ppn;
                if ($ppn <= 0) {
                    $custNonPpnSales += $dpp;
                }
                $custUniqueCodes += $uniqShare;
                $custGrossBilled += ($dpp + $ppn);
                $custCount++;

                if ($includeRows) {
                    $hay = strtolower(($r['invoice_no'] ?? '') . ' ' . ($r['receipt_no'] ?? '') . ' ' . ($r['full_name'] ?? '') . ' ' . $modeLabel);
                    if ($q === '' || str_contains($hay, $q)) {
                        $invoiceRows[] = [
                            'date' => substr((string) $r['eff_dt'], 0, 10),
                            'doc_no' => $r['invoice_no'] . ' / ' . $r['receipt_no'],
                            'customer' => $r['full_name'],
                            'customer_code' => $r['customer_code'],
                            'package_name' => $r['package_name'] ?: '-',
                            'pop_code' => $r['pop_code'] ?: 'PUSAT',
                            'tax_mode' => $modeLabel,
                            'dpp' => $dpp,
                            'ppn' => $ppn,
                            'total' => round($dpp + $ppn, 2),
                            'status' => 'paid',
                        ];
                    }
                }
            }
        }

        // Voucher revenue from single source of truth VoucherFinanceService
        $vFin = $this->voucherFinance->getOverview($popId, [
            'period' => 'all',
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ]);
        $vSum = $vFin['summary'] ?? [];
        $vRaw = $basis === 'accrual'
            ? (float) ($vSum['net_isp_value'] ?? 0)
            : (float) ($vSum['confirmed_cash_in'] ?? 0);

        $vDpp = 0.0;
        $vPpn = 0.0;
        if (!empty($cfg['bhp_include_voucher']) && $vRaw > 0) {
            if (!empty($cfg['ppn_voucher_included']) && $effRate > 0) {
                $vDpp = round($vRaw / (1 + ($effRate / 100)), 2);
                $vPpn = round($vRaw - $vDpp, 2);
            } else {
                $vDpp = round($vRaw, 2);
                $vPpn = 0.0;
            }
        }

        // Tax ledger entries (PPN Masukan, Pengurang BHP/USO, & Setoran)
        $eWhere = ['tx_date >= :df', 'tx_date <= :dt'];
        $eParams = [':df' => $dateFrom, ':dt' => $dateTo];
        if ($popId) {
            $eWhere[] = 'pop_id = :pid';
            $eParams[':pid'] = $popId;
        }
        $entries = $this->db->query(
            'SELECT * FROM isp_tax_entries WHERE ' . implode(' AND ', $eWhere) . ' ORDER BY tx_date DESC, id DESC',
            $eParams
        );

        $ppnMasukan = 0.0;
        $ppnMasukanDpp = 0.0;
        $bhpDeductions = 0.0;
        $paidPpn = 0.0;
        $paidBhp = 0.0;
        $paidUso = 0.0;
        $filteredEntries = [];

        foreach ($entries as $e) {
            $tp = (string) $e['entry_type'];
            $dppA = (float) ($e['dpp_amount'] ?? 0);
            $taxA = (float) ($e['tax_amount'] ?? 0);
            if ($tp === 'ppn_masukan') {
                $ppnMasukan += $taxA;
                $ppnMasukanDpp += $dppA;
            } elseif ($tp === 'bhp_deduction') {
                $bhpDeductions += $dppA;
            } elseif ($tp === 'payment_ppn') {
                $paidPpn += $taxA;
            } elseif ($tp === 'payment_bhp') {
                $paidBhp += $taxA;
            } elseif ($tp === 'payment_uso') {
                $paidUso += $taxA;
            }

            if ($includeRows) {
                $hay = strtolower(($e['doc_no'] ?? '') . ' ' . ($e['vendor_name'] ?? '') . ' ' . ($e['notes'] ?? ''));
                if ($q === '' || str_contains($hay, $q)) {
                    $filteredEntries[] = $e;
                }
            }
        }

        $totalPpnKeluaran = round($custPpn + $vPpn, 2);
        $ppnMasukan = round($ppnMasukan, 2);
        $ppnNetDue = round($totalPpnKeluaran - $ppnMasukan, 2);
        $ppnUnpaid = round(max(0.0, max(0.0, $ppnNetDue) - $paidPpn), 2);
        $ppnCarryForward = $ppnNetDue < 0 ? abs($ppnNetDue) : 0.0;

        $telekomGrossDpp = round($custDpp + $vDpp + (!empty($cfg['bhp_include_ppn']) ? $totalPpnKeluaran : 0.0), 2);
        $bhpUsoBase = round(max(0.0, $telekomGrossDpp - $bhpDeductions), 2);
        $bhpDue = round($bhpUsoBase * ((float) $cfg['bhp_rate'] / 100), 2);
        $usoDue = round($bhpUsoBase * ((float) $cfg['uso_rate'] / 100), 2);
        $bhpUnpaid = round(max(0.0, $bhpDue - $paidBhp), 2);
        $usoUnpaid = round(max(0.0, $usoDue - $paidUso), 2);

        $totalAllObligations = round(max(0.0, $ppnNetDue) + $bhpDue + $usoDue, 2);
        $totalPaidAll = round($paidPpn + $paidBhp + $paidUso, 2);
        $totalRemaining = round($ppnUnpaid + $bhpUnpaid + $usoUnpaid, 2);

        return [
            'summary' => [
                'cust_count' => $custCount,
                'cust_dpp' => round($custDpp, 2),
                'cust_ppn' => round($custPpn, 2),
                'cust_non_ppn_dpp' => round($custNonPpnSales, 2),
                'cust_unique_codes' => round($custUniqueCodes, 2),
                'voucher_raw' => round($vRaw, 2),
                'voucher_dpp' => round($vDpp, 2),
                'voucher_ppn' => round($vPpn, 2),
                'ppn_keluaran' => $totalPpnKeluaran,
                'ppn_masukan_dpp' => round($ppnMasukanDpp, 2),
                'ppn_masukan' => $ppnMasukan,
                'ppn_net_due' => $ppnNetDue,
                'ppn_carry_forward' => $ppnCarryForward,
                'ppn_paid' => round($paidPpn, 2),
                'ppn_unpaid' => $ppnUnpaid,
                'telekom_gross_dpp' => $telekomGrossDpp,
                'bhp_deductions' => round($bhpDeductions, 2),
                'bhp_uso_base' => $bhpUsoBase,
                'bhp_due' => $bhpDue,
                'bhp_paid' => round($paidBhp, 2),
                'bhp_unpaid' => $bhpUnpaid,
                'uso_due' => $usoDue,
                'uso_paid' => round($paidUso, 2),
                'uso_unpaid' => $usoUnpaid,
                'total_pnbp_due' => round($bhpDue + $usoDue, 2),
                'total_all_obligations' => $totalAllObligations,
                'total_paid_all' => $totalPaidAll,
                'total_remaining_all' => $totalRemaining,
            ],
            'invoice_rows' => $invoiceRows,
            'entries' => $filteredEntries,
        ];
    }

    /** @return array{0: float, 1: float, 2: string} [dpp, ppn, label] */
    private function splitTaxComponents(float $baseSales, float $taxCol, bool $ppnIncluded, float $effRate): array
    {
        if ($taxCol > 0) {
            return [round($baseSales, 2), $taxCol, 'Exclude PPN'];
        }
        if ($ppnIncluded && $effRate > 0) {
            $dpp = round($baseSales / (1 + ($effRate / 100)), 2);
            $ppn = round($baseSales - $dpp, 2);
            return [$dpp, $ppn, 'Include PPN'];
        }
        return [round($baseSales, 2), 0.0, 'Non-PPN'];
    }

    private function sanitizeDate(string $val): string
    {
        $val = trim($val);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $val) ? $val : '';
    }
}
