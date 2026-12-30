<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

class VoucherFinanceService
{
    public const EXPENSE_CATEGORIES = [
        'Operasional Voucher & Hotspot',
        'Komisi Reseller Voucher',
        'Kertas & Cetak Voucher',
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

    private function matchesDateWindow(string $dt, string $period, string $dateFrom, string $dateTo): bool
    {
        $day = substr(trim($dt), 0, 10);
        if ($dateFrom !== '' && ($day === '' || $day < $dateFrom)) {
            return false;
        }
        if ($dateTo !== '' && ($day === '' || $day > $dateTo)) {
            return false;
        }
        if ($period !== '' && $period !== 'all') {
            return substr(trim($dt), 0, 7) === $period;
        }
        return true;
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
        // If explicit custom date range is provided, don't unnecessarily lock to curMonth unless user chose specific month
        if (($dateFrom !== '' || $dateTo !== '') && !isset($filters['period'])) {
            $period = 'all';
        }
        $popFilterRaw = trim((string) ($filters['pop_filter'] ?? 'all'));
        $effPop = $popScope ?: ($popFilterRaw !== '' && $popFilterRaw !== 'all' ? (int) $popFilterRaw : null);

        $channelFilter = strtolower(trim((string) ($filters['channel'] ?? 'all')));
        if (!in_array($channelFilter, ['all', 'retail', 'tunai', 'saldo', 'kasbon', 'konsinyasi'], true)) {
            $channelFilter = 'all';
        }
        $resellerFilter = trim((string) ($filters['reseller'] ?? 'all'));
        $packageFilter = trim((string) ($filters['package_id'] ?? 'all'));
        $q = strtolower(trim((string) ($filters['q'] ?? '')));

        // 1. Load all paid vouchers (exclude free/unlimited staff profiles)
        $allVouchers = $this->db->query(
            "SELECT v.*,
                    p.name AS package_name, p.reseller_margin AS pkg_reseller_margin,
                    r.name AS router_name, r.pop_id AS router_pop_id,
                    res.pop_id AS reseller_pop_id, res.phone AS reseller_phone
             FROM vouchers v
             LEFT JOIN packages p ON p.id = v.package_id
             LEFT JOIN routers r ON r.id = v.router_id
             LEFT JOIN resellers res ON res.id = v.reseller_id
             WHERE v.price > 0 AND COALESCE(v.is_unlimited, 0) = 0
             ORDER BY v.id DESC"
        );

        // 2. Load reseller bills (Kasbon, Konsinyasi & Isi Saldo Kasbon) so receivables & wallet totals stay complete
        $resellerBills = $this->db->query(
            "SELECT rb.*, COALESCE(r.phone, rb.reseller_phone) AS eff_phone
             FROM reseller_bills rb
             LEFT JOIN resellers r ON r.id = rb.reseller_id
             WHERE rb.bill_type IN ('kasbon', 'konsinyasi', 'topup_credit') AND rb.status != 'void'
             ORDER BY rb.id DESC"
        );
        $billedBatches = [];
        foreach ($resellerBills as $rb) {
            $bc = trim((string) ($rb['batch_code'] ?? ''));
            if ($bc !== '') {
                $billedBatches[$bc] = $rb;
            }
        }

        // 3. Load reseller_bill_payments (validated & pending) for Kasbon, Konsinyasi & Topup Kasbon
        $billPayments = $this->db->query(
            "SELECT rbp.*, rb.bill_no, rb.reseller_name, rb.bill_type, rb.batch_code, rb.area,
                    COALESCE(rbp.validation_status, 'validated') AS validation_status
             FROM reseller_bill_payments rbp
             JOIN reseller_bills rb ON rb.id = rbp.bill_id
             WHERE rb.bill_type IN ('kasbon', 'konsinyasi', 'topup_credit') AND rb.status != 'void'
             ORDER BY COALESCE(rbp.validated_at, rbp.paid_at) DESC, rbp.id DESC"
        );

        // Collect dropdown options & build channel/profile/reseller aggregations
        $periodSet = [$curMonth => true];
        $resellerSet = [];
        $packageSet = [];

        $channelDefs = [
            'retail'     => ['key' => 'retail',     'label' => 'Retail / Portal Mandiri',  'badge' => 'badge-info',    'qty_total' => 0, 'qty_sold' => 0, 'qty_unused' => 0, 'gross' => 0.0, 'commission' => 0.0, 'net_isp' => 0.0, 'collected' => 0.0, 'outstanding' => 0.0],
            'tunai'      => ['key' => 'tunai',      'label' => 'Reseller Tunai Kasir',     'badge' => 'badge-success', 'qty_total' => 0, 'qty_sold' => 0, 'qty_unused' => 0, 'gross' => 0.0, 'commission' => 0.0, 'net_isp' => 0.0, 'collected' => 0.0, 'outstanding' => 0.0],
            'saldo'      => ['key' => 'saldo',      'label' => 'Potong Saldo Deposit',     'badge' => 'badge-purple',  'qty_total' => 0, 'qty_sold' => 0, 'qty_unused' => 0, 'gross' => 0.0, 'commission' => 0.0, 'net_isp' => 0.0, 'collected' => 0.0, 'outstanding' => 0.0],
            'kasbon'     => ['key' => 'kasbon',     'label' => 'Kasbon Reseller',          'badge' => 'badge-warning', 'qty_total' => 0, 'qty_sold' => 0, 'qty_unused' => 0, 'gross' => 0.0, 'commission' => 0.0, 'net_isp' => 0.0, 'collected' => 0.0, 'outstanding' => 0.0],
            'konsinyasi' => ['key' => 'konsinyasi', 'label' => 'Konsinyasi Titip Jual',    'badge' => 'badge-gold',    'qty_total' => 0, 'qty_sold' => 0, 'qty_unused' => 0, 'gross' => 0.0, 'commission' => 0.0, 'net_isp' => 0.0, 'collected' => 0.0, 'outstanding' => 0.0],
        ];

        $profileMap = [];
        $resellerMap = [];
        $dailyMap = [];
        $batchCashSummary = [];
        $ledger = [];

        $summary = [
            'gross_omzet'              => 0.0,
            'commission_total'         => 0.0,
            'net_isp_value'            => 0.0,
            'confirmed_cash_in'        => 0.0,
            'retail_cash_in'           => 0.0,
            'reseller_upfront_cash_in' => 0.0,
            'kasbon_collected_in'      => 0.0,
            'pending_validation_cash'  => 0.0,
            'pending_validation_count' => 0,
            'unpaid_receivable'        => 0.0,
            'unpaid_receivable_count'  => 0,
            'overdue_receivable'       => 0.0,
            'voucher_expense'          => 0.0,
            'net_profit'               => 0.0,
            'profit_margin_pct'        => 0.0,
            'potential_stock_gross'    => 0.0,
            'potential_stock_net'      => 0.0,
            'unused_count'             => 0,
            'sold_count'               => 0,
            'total_issued_count'       => 0,
            'sell_through_pct'         => 0.0,
            'collection_rate_pct'      => 100.0,
        ];

        foreach ($allVouchers as $v) {
            $ymCreated = substr((string) ($v['created_at'] ?? ''), 0, 7);
            if ($ymCreated !== '') {
                $periodSet[$ymCreated] = true;
            }
            if (!empty($v['used_at'])) {
                $ymUsed = substr((string) $v['used_at'], 0, 7);
                if ($ymUsed !== '') {
                    $periodSet[$ymUsed] = true;
                }
            }
            $rName = trim((string) ($v['reseller_name'] ?? ''));
            $isVirtualPortal = empty($v['reseller_id']) && ($rName === '' || stripos($rName, 'Portal Mandiri') !== false || stripos($rName, 'Retail') !== false || strtolower(trim((string) ($v['sale_channel'] ?? ''))) === 'system_portal' || str_starts_with(strtoupper((string) ($v['batch_code'] ?? '')), 'PORTAL-'));
            $hasRes = !$isVirtualPortal;
            if ($hasRes && $rName !== '') {
                $resellerSet[$rName] = true;
            }
            if (!empty($v['package_id'])) {
                $packageSet[(int) $v['package_id']] = (string) ($v['package_name'] ?: ($v['profile_name'] ?: ('Paket #' . $v['package_id'])));
            }

            // POP check
            $vPop = (int) ($v['router_pop_id'] ?: ($v['reseller_pop_id'] ?: 1));
            if ($effPop && $vPop !== $effPop) {
                continue;
            }

            $pm = strtolower(trim((string) ($v['reseller_pay_method'] ?? '')));
            $scLow = strtolower(trim((string) ($v['sale_channel'] ?? '')));
            $isKasbon = ((int) ($v['is_kasbon'] ?? 0) === 1) || in_array($pm, ['kasbon', 'konsinyasi'], true);
            $ch = match (true) {
                $hasRes && $pm === 'konsinyasi' => 'konsinyasi',
                $hasRes && ($pm === 'kasbon' || $isKasbon) => 'kasbon',
                $hasRes && ($pm === 'saldo' || $scLow === 'reseller_saldo') => 'saldo',
                $hasRes && $pm === 'tunai' => 'tunai',
                $hasRes => 'saldo',
                default => 'retail',
            };

            if ($channelFilter !== 'all' && $ch !== $channelFilter) {
                continue;
            }
            if ($resellerFilter !== 'all') {
                if ($resellerFilter === '__retail__') {
                    if ($hasRes) {
                        continue;
                    }
                } elseif (strcasecmp($rName, $resellerFilter) !== 0) {
                    continue;
                }
            }
            if ($packageFilter !== 'all' && (int) ($v['package_id'] ?? 0) !== (int) $packageFilter) {
                continue;
            }
            if ($q !== '') {
                $hay = strtolower(implode(' ', [
                    $v['code'] ?? '',
                    $v['batch_code'] ?? '',
                    $rName,
                    $v['profile_name'] ?? '',
                    $v['package_name'] ?? '',
                    $v['comment'] ?? '',
                ]));
                if (!str_contains($hay, $q)) {
                    continue;
                }
            }

            $gross = round((float) ($v['price'] ?? 0), 2);
            $commPct = ($hasRes && (float) ($v['reseller_commission_pct'] ?? 0) > 0)
                ? min(60.0, (float) $v['reseller_commission_pct'])
                : 0.0;
            $comm = round($gross * ($commPct / 100), 2);
            $netIsp = max(0.0, round($gross - $comm, 2));

            $isSold = in_array((string) ($v['status'] ?? 'unused'), ['active', 'used', 'expired'], true);
            $isUpfrontOffice = ($ch === 'retail') && empty($v['is_kasbon']) && in_array($scLow, ['kantor_cash', 'kantor_transfer', 'kantor_qris', 'system_portal'], true);
            $isPaidOfficeKasbon = ($ch === 'retail') && !empty($v['is_kasbon']) && ((string) ($v['kasbon_status'] ?? '') === 'paid');
            $isRetailCashEligible = $isUpfrontOffice || ($ch === 'retail' && empty($v['is_kasbon']) && $isSold) || $isPaidOfficeKasbon;
            $isUnused = !$isSold && !$isUpfrontOffice;

            // Stock potential reflects currently unsold retail/direct inventory (regardless of period, respecting POP/filters)
            if ($isUnused && $ch === 'retail' && empty($v['is_kasbon'])) {
                $summary['unused_count']++;
                $summary['potential_stock_gross'] += $gross;
                $summary['potential_stock_net'] += $netIsp;
            }

            $effActivityDt = $isPaidOfficeKasbon && !empty($v['kasbon_paid_at'])
                ? (string) $v['kasbon_paid_at']
                : (($ch === 'retail' && ($isSold || $isUpfrontOffice) && !empty($v['used_at']))
                    ? (string) $v['used_at']
                    : (string) ($v['created_at'] ?? ''));

            if (!$this->matchesDateWindow($effActivityDt, $period, $dateFrom, $dateTo)) {
                continue;
            }

            $summary['total_issued_count']++;
            $channelDefs[$ch]['qty_total']++;
            if ($isSold || $isUpfrontOffice) {
                $summary['sold_count']++;
                $channelDefs[$ch]['qty_sold']++;
            } else {
                $channelDefs[$ch]['qty_unused']++;
            }

            // Economic Omzet Value:
            // - For retail: counted upon sale/activation/upfront office POS
            // - For reseller batches (tunai/saldo/kasbon/konsinyasi): counted when issued to partner
            $countAsEconomicOmzet = ($ch !== 'retail') || $isSold || $isUpfrontOffice || $isPaidOfficeKasbon;
            if ($countAsEconomicOmzet) {
                $summary['gross_omzet'] += $gross;
                $summary['commission_total'] += $comm;
                $summary['net_isp_value'] += $netIsp;

                $channelDefs[$ch]['gross'] += $gross;
                $channelDefs[$ch]['commission'] += $comm;
                $channelDefs[$ch]['net_isp'] += $netIsp;

                $dayKey = substr($effActivityDt, 0, 10);
                if ($dayKey !== '') {
                    if (!isset($dailyMap[$dayKey])) {
                        $dailyMap[$dayKey] = ['date' => $dayKey, 'gross' => 0.0, 'net_isp' => 0.0, 'commission' => 0.0, 'cash_in' => 0.0];
                    }
                    $dailyMap[$dayKey]['gross'] += $gross;
                    $dailyMap[$dayKey]['net_isp'] += $netIsp;
                    $dailyMap[$dayKey]['commission'] += $comm;
                }
            }

            // Realized Cash from Retail/Office Sold + Reseller Tunai (Saldo Deposit cash enters at Top-Up, not here)
            $batchCode = (string) ($v['batch_code'] ?? '');
            if ($ch === 'retail' && $isRetailCashEligible) {
                $summary['retail_cash_in'] += $netIsp;
                $summary['confirmed_cash_in'] += $netIsp;
                $channelDefs['retail']['collected'] += $netIsp;
                $dayKey = substr($effActivityDt, 0, 10);
                if ($dayKey !== '' && isset($dailyMap[$dayKey])) {
                    $dailyMap[$dayKey]['cash_in'] += $netIsp;
                }
                $bKey = 'RETAIL|' . $dayKey . '|' . ($v['package_id'] ?? $v['profile_name']) . '|' . ($scLow ?: 'ret');
                if (!isset($batchCashSummary[$bKey])) {
                    $batchCashSummary[$bKey] = [
                        'id'             => 'ret-' . md5($bKey),
                        'tx_date'        => $effActivityDt,
                        'ref_no'         => $batchCode ?: ('RETAIL-' . str_replace('-', '', $dayKey)),
                        'title'          => 'Penjualan Retail/Kantor: ' . ($v['package_name'] ?: $v['profile_name']),
                        'partner'        => $scLow !== '' && str_starts_with($scLow, 'kantor_') ? 'Kasir Kantor' : 'Retail / Portal Mandiri',
                        'channel'        => 'retail',
                        'channel_label'  => 'Retail / Kantor',
                        'qty'            => 0,
                        'gross'          => 0.0,
                        'commission'     => 0.0,
                        'net_amount'     => 0.0,
                        'status'         => 'confirmed',
                        'status_label'   => 'Kas Masuk',
                    ];
                }
                $batchCashSummary[$bKey]['qty']++;
                $batchCashSummary[$bKey]['gross'] += $gross;
                $batchCashSummary[$bKey]['net_amount'] += $netIsp;
            } elseif ($ch === 'retail' && !empty($v['is_kasbon']) && ((string) ($v['kasbon_status'] ?? '') !== 'paid')) {
                $summary['unpaid_receivable'] += $netIsp;
                $summary['unpaid_receivable_count']++;
                $channelDefs['retail']['outstanding'] += $netIsp;
            } elseif ($ch === 'tunai') {
                $summary['reseller_upfront_cash_in'] += $netIsp;
                $summary['confirmed_cash_in'] += $netIsp;
                $channelDefs[$ch]['collected'] += $netIsp;
                $dayKey = substr($effActivityDt, 0, 10);
                if ($dayKey !== '' && isset($dailyMap[$dayKey])) {
                    $dailyMap[$dayKey]['cash_in'] += $netIsp;
                }
                $bKey = 'TUNAI|' . $batchCode;
                if (!isset($batchCashSummary[$bKey])) {
                    $batchCashSummary[$bKey] = [
                        'id'             => 'upf-' . md5($bKey),
                        'tx_date'        => $effActivityDt,
                        'ref_no'         => $batchCode,
                        'title'          => 'Order Batch ' . ($v['package_name'] ?: $v['profile_name']),
                        'partner'        => $rName ?: 'Reseller',
                        'channel'        => $ch,
                        'channel_label'  => 'Reseller Tunai Kasir',
                        'qty'            => 0,
                        'gross'          => 0.0,
                        'commission'     => 0.0,
                        'net_amount'     => 0.0,
                        'status'         => 'confirmed',
                        'status_label'   => 'Tunai Kasir',
                    ];
                }
                $batchCashSummary[$bKey]['qty']++;
                $batchCashSummary[$bKey]['gross'] += $gross;
                $batchCashSummary[$bKey]['commission'] += $comm;
                $batchCashSummary[$bKey]['net_amount'] += $netIsp;
            } elseif ($ch === 'saldo') {
                $channelDefs['saldo']['collected'] += $netIsp;
                $bKey = 'SALDO|' . $batchCode;
                if (!isset($batchCashSummary[$bKey])) {
                    $batchCashSummary[$bKey] = [
                        'id'             => 'sld-' . md5($bKey),
                        'tx_date'        => $effActivityDt,
                        'ref_no'         => $batchCode,
                        'title'          => 'Order Potong Saldo ' . ($v['package_name'] ?: $v['profile_name']),
                        'partner'        => $rName ?: 'Reseller',
                        'channel'        => 'saldo',
                        'channel_label'  => 'Potong Saldo Deposit (Non-Kas)',
                        'qty'            => 0,
                        'gross'          => 0.0,
                        'commission'     => 0.0,
                        'net_amount'     => 0.0,
                        'status'         => 'confirmed',
                        'status_label'   => 'Potong Saldo',
                    ];
                }
                $batchCashSummary[$bKey]['qty']++;
                $batchCashSummary[$bKey]['gross'] += $gross;
                $batchCashSummary[$bKey]['commission'] += $comm;
                $batchCashSummary[$bKey]['net_amount'] += $netIsp;
            } elseif ($isKasbon && !isset($billedBatches[$batchCode])) {
                // Legacy kasbon voucher batch without reseller_bills row
                if ((string) ($v['kasbon_status'] ?? '') === 'paid') {
                    $paidDt = (string) ($v['kasbon_paid_at'] ?: $v['created_at']);
                    if ($this->matchesDateWindow($paidDt, $period, $dateFrom, $dateTo)) {
                        $summary['kasbon_collected_in'] += $netIsp;
                        $summary['confirmed_cash_in'] += $netIsp;
                        $channelDefs[$ch]['collected'] += $netIsp;
                    }
                } elseif ((string) ($v['kasbon_status'] ?? '') === 'unpaid') {
                    $summary['unpaid_receivable'] += $netIsp;
                    $summary['unpaid_receivable_count']++;
                    $channelDefs[$ch]['outstanding'] += $netIsp;
                }
            }

            // Profile ranking
            $pfKey = (string) ($v['package_id'] ?? $v['profile_name'] ?? 'other');
            if (!isset($profileMap[$pfKey])) {
                $profileMap[$pfKey] = [
                    'package_id'   => (int) ($v['package_id'] ?? 0),
                    'package_name' => (string) ($v['package_name'] ?: $v['profile_name'] ?: 'Profil Hotspot'),
                    'profile_name' => (string) ($v['profile_name'] ?? '-'),
                    'unit_price'   => $gross,
                    'qty_total'    => 0,
                    'qty_sold'     => 0,
                    'qty_unused'   => 0,
                    'gross_value'  => 0.0,
                    'commission'   => 0.0,
                    'net_isp'      => 0.0,
                ];
            }
            $profileMap[$pfKey]['qty_total']++;
            if ($isSold) {
                $profileMap[$pfKey]['qty_sold']++;
            } else {
                $profileMap[$pfKey]['qty_unused']++;
            }
            if ($countAsEconomicOmzet) {
                $profileMap[$pfKey]['gross_value'] += $gross;
                $profileMap[$pfKey]['commission'] += $comm;
                $profileMap[$pfKey]['net_isp'] += $netIsp;
            }

            // Reseller financial scorecard
            if ($hasRes) {
                $rKey = strtolower($rName ?: ('res_' . $v['reseller_id']));
                if (!isset($resellerMap[$rKey])) {
                    $resellerMap[$rKey] = [
                        'reseller_id'       => $v['reseller_id'] ? (int) $v['reseller_id'] : null,
                        'reseller_name'     => $rName ?: 'Reseller',
                        'phone'             => (string) ($v['reseller_phone'] ?? ''),
                        'qty_total'         => 0,
                        'qty_sold'          => 0,
                        'gross_value'       => 0.0,
                        'commission_earned' => 0.0,
                        'net_billable'      => 0.0,
                        'paid_cash'         => 0.0,
                        'outstanding_debt'  => 0.0,
                        'overdue_debt'      => 0.0,
                    ];
                }
                $resellerMap[$rKey]['qty_total']++;
                if ($isSold) {
                    $resellerMap[$rKey]['qty_sold']++;
                }
                $resellerMap[$rKey]['gross_value'] += $gross;
                $resellerMap[$rKey]['commission_earned'] += $comm;
                $resellerMap[$rKey]['net_billable'] += $netIsp;
                if (in_array($ch, ['tunai', 'saldo'], true)) {
                    $resellerMap[$rKey]['paid_cash'] += $netIsp;
                }
            }
        }

        // 4. Process Kasbon / Konsinyasi Receivables from reseller_bills
        foreach ($resellerBills as $rb) {
            $ymBill = substr((string) ($rb['order_date'] ?? $rb['created_at']), 0, 7);
            if ($ymBill !== '') {
                $periodSet[$ymBill] = true;
            }
            if ($effPop && (int) ($rb['pop_id'] ?? 1) !== $effPop) {
                continue;
            }
            $bType = (string) ($rb['bill_type'] ?? 'kasbon');
            if ($channelFilter !== 'all' && $channelFilter !== $bType) {
                continue;
            }
            $rName = trim((string) ($rb['reseller_name'] ?? ''));
            if ($resellerFilter !== 'all' && strcasecmp($rName, $resellerFilter) !== 0) {
                continue;
            }
            if ($q !== '') {
                $hay = strtolower(implode(' ', [$rb['bill_no'] ?? '', $rName, $rb['batch_code'] ?? '', $rb['package_name'] ?? '']));
                if (!str_contains($hay, $q)) {
                    continue;
                }
            }

            $rem = max(0.0, round((float) $rb['total_amount'] - (float) ($rb['paid_amount'] ?? 0), 2));
            $isOpen = $rb['status'] !== 'paid' && $rem > 0.01;
            if ($isOpen) {
                $summary['unpaid_receivable'] += $rem;
                $summary['unpaid_receivable_count']++;
                if (isset($channelDefs[$bType])) {
                    $channelDefs[$bType]['outstanding'] += $rem;
                }
                if (!empty($rb['due_date']) && (string) $rb['due_date'] < $today) {
                    $summary['overdue_receivable'] += $rem;
                }
                $rKey = strtolower($rName ?: ('res_' . $rb['reseller_id']));
                if (!isset($resellerMap[$rKey])) {
                    $resellerMap[$rKey] = [
                        'reseller_id'       => $rb['reseller_id'] ? (int) $rb['reseller_id'] : null,
                        'reseller_name'     => $rName ?: 'Reseller',
                        'phone'             => (string) ($rb['eff_phone'] ?? ''),
                        'qty_total'         => (int) ($rb['voucher_count'] ?? 0),
                        'qty_sold'          => 0,
                        'gross_value'       => (float) $rb['total_amount'],
                        'commission_earned' => 0.0,
                        'net_billable'      => (float) $rb['total_amount'],
                        'paid_cash'         => (float) ($rb['paid_amount'] ?? 0),
                        'outstanding_debt'  => 0.0,
                        'overdue_debt'      => 0.0,
                    ];
                }
                $resellerMap[$rKey]['outstanding_debt'] += $rem;
                if (!empty($rb['due_date']) && (string) $rb['due_date'] < $today) {
                    $resellerMap[$rKey]['overdue_debt'] += $rem;
                }
            }
        }

        // 5. Process Validated & Pending Kasbon/Konsinyasi Cash Settlements from reseller_bill_payments
        foreach ($billPayments as $bp) {
            if ($effPop && (int) ($bp['pop_id'] ?? 1) !== $effPop) {
                continue;
            }
            $bType = (string) ($bp['bill_type'] ?? 'kasbon');
            if ($channelFilter !== 'all' && $channelFilter !== $bType) {
                continue;
            }
            $rName = trim((string) ($bp['reseller_name'] ?? ''));
            if ($resellerFilter !== 'all' && strcasecmp($rName, $resellerFilter) !== 0) {
                continue;
            }
            if ($q !== '') {
                $hay = strtolower(implode(' ', [$bp['payment_no'] ?? '', $bp['bill_no'] ?? '', $rName, $bp['batch_code'] ?? '', $bp['collector_name'] ?? '']));
                if (!str_contains($hay, $q)) {
                    continue;
                }
            }

            $vSt = (string) ($bp['validation_status'] ?? 'validated');
            if ($vSt === 'cancelled') {
                continue;
            }
            $amt = round((float) ($bp['amount'] ?? 0), 2);
            if ($vSt === 'pending') {
                $summary['pending_validation_cash'] += $amt;
                $summary['pending_validation_count']++;
                $ledger[] = [
                    'id'            => 'rbp-' . $bp['id'],
                    'tx_date'       => (string) ($bp['paid_at'] ?? ''),
                    'ref_no'        => (string) ($bp['payment_no'] ?? ''),
                    'title'         => 'Setoran ' . strtoupper($bType) . ' (' . ($bp['bill_no'] ?? '-') . ')',
                    'partner'       => $rName ?: 'Reseller',
                    'channel'       => $bType,
                    'channel_label' => ($bType === 'konsinyasi' ? 'Konsinyasi' : 'Kasbon') . ' • ' . ($bp['payment_method'] ?? 'Tunai'),
                    'qty'           => 0,
                    'gross'         => $amt,
                    'commission'    => 0.0,
                    'net_amount'    => $amt,
                    'status'        => 'pending',
                    'status_label'  => 'Menunggu Validasi',
                ];
                continue;
            }

            // Validated payment
            $effDt = (string) ($bp['validated_at'] ?: $bp['paid_at']);
            if (!$this->matchesDateWindow($effDt, $period, $dateFrom, $dateTo)) {
                continue;
            }
            // Exclude Saldo Deposit re-settlement to avoid counting deposit balance twice if already topped up
            $isNonDepositCash = ((string) ($bp['payment_method'] ?? '')) !== 'Saldo Deposit';
            if ($isNonDepositCash) {
                $summary['kasbon_collected_in'] += $amt;
                $summary['confirmed_cash_in'] += $amt;
                if (isset($channelDefs[$bType])) {
                    $channelDefs[$bType]['collected'] += $amt;
                }
                $dayKey = substr($effDt, 0, 10);
                if ($dayKey !== '') {
                    if (!isset($dailyMap[$dayKey])) {
                        $dailyMap[$dayKey] = ['date' => $dayKey, 'gross' => 0.0, 'net_isp' => 0.0, 'commission' => 0.0, 'cash_in' => 0.0];
                    }
                    $dailyMap[$dayKey]['cash_in'] += $amt;
                }
            }

            $rKey = strtolower($rName ?: ('res_' . $bp['reseller_id']));
            if (!isset($resellerMap[$rKey])) {
                $resellerMap[$rKey] = [
                    'reseller_id'       => $bp['reseller_id'] ? (int) $bp['reseller_id'] : null,
                    'reseller_name'     => $rName ?: 'Reseller',
                    'phone'             => '',
                    'qty_total'         => 0,
                    'qty_sold'          => 0,
                    'gross_value'       => 0.0,
                    'commission_earned' => 0.0,
                    'net_billable'      => 0.0,
                    'paid_cash'         => 0.0,
                    'outstanding_debt'  => 0.0,
                    'overdue_debt'      => 0.0,
                ];
            }
            if ($isNonDepositCash) {
                $resellerMap[$rKey]['paid_cash'] += $amt;
            }

            $ledger[] = [
                'id'            => 'rbp-' . $bp['id'],
                'tx_date'       => $effDt,
                'ref_no'        => (string) ($bp['payment_no'] ?? ''),
                'title'         => 'Pelunasan ' . ucfirst($bType) . ' (' . ($bp['bill_no'] ?? '-') . ')',
                'partner'       => $rName ?: 'Reseller',
                'channel'       => $bType,
                'channel_label' => ucfirst($bType) . ' • ' . ($bp['payment_method'] ?? 'Tunai'),
                'qty'           => 0,
                'gross'         => $amt,
                'commission'    => 0.0,
                'net_amount'    => $amt,
                'status'        => 'confirmed',
                'status_label'  => 'Tervalidasi Kas',
            ];
        }

        // 6. Voucher Operational Expenses
        $expWhere = [
            "(LOWER(category) LIKE '%voucher%' OR LOWER(category) LIKE '%hotspot%' OR LOWER(title) LIKE '%voucher%' OR LOWER(title) LIKE '%hotspot%')",
        ];
        $expParams = [];
        if ($effPop) {
            $expWhere[] = 'pop_id = :epid';
            $expParams[':epid'] = $effPop;
        }
        $expRows = $this->db->query(
            'SELECT * FROM expenses WHERE ' . implode(' AND ', $expWhere) . ' ORDER BY expense_date DESC, id DESC',
            $expParams
        );
        $voucherExpenses = [];
        foreach ($expRows as $ex) {
            $exDate = (string) ($ex['expense_date'] ?? '');
            if (!$this->matchesDateWindow($exDate, $period, $dateFrom, $dateTo)) {
                continue;
            }
            $amt = round((float) ($ex['amount'] ?? 0), 2);
            $summary['voucher_expense'] += $amt;
            $voucherExpenses[] = $ex;
            $ledger[] = [
                'id'            => 'exp-' . $ex['id'],
                'tx_date'       => $exDate . ' 00:00:00',
                'ref_no'        => (string) ($ex['expense_no'] ?? ''),
                'title'         => (string) ($ex['title'] ?? ''),
                'partner'       => (string) ($ex['vendor'] ?: '-'),
                'channel'       => 'expense',
                'channel_label' => (string) ($ex['category'] ?? 'Pengeluaran Voucher'),
                'qty'           => 0,
                'gross'         => $amt,
                'commission'    => 0.0,
                'net_amount'    => -$amt,
                'status'        => 'expense',
                'status_label'  => 'Biaya Voucher',
            ];
        }

        // 6b. Realized Cash from Reseller Deposit Top-Ups & Direct Settlements (aligned with GlobalCashbook #4)
        $topupCashRows = $this->db->query(
            "SELECT rt.*, r.name AS r_name
             FROM reseller_transactions rt
             JOIN resellers r ON r.id = rt.reseller_id
             WHERE rt.tx_type IN ('topup', 'settlement') AND rt.status = 'completed'
               AND COALESCE(rt.reference_type, '') NOT IN ('reseller_bill_payment', 'reseller_bill')
             ORDER BY rt.id DESC"
        );
        foreach ($topupCashRows as $tr) {
            $dt = (string) ($tr['created_at'] ?? '');
            $ymT = substr($dt, 0, 7);
            if ($ymT !== '') {
                $periodSet[$ymT] = true;
            }
            if ($effPop && (int) ($tr['pop_id'] ?? 1) !== $effPop) {
                continue;
            }
            if ($channelFilter !== 'all' && !in_array($channelFilter, ['saldo', 'tunai'], true)) {
                continue;
            }
            $rNameT = trim((string) ($tr['r_name'] ?? 'Mitra'));
            if ($resellerFilter !== 'all' && strcasecmp($rNameT, $resellerFilter) !== 0) {
                continue;
            }
            if ($packageFilter !== 'all') {
                continue;
            }
            if (!$this->matchesDateWindow($dt, $period, $dateFrom, $dateTo)) {
                continue;
            }
            $amtT = round((float) ($tr['net_amount'] ?? 0), 2);
            if ($amtT <= 0) {
                continue;
            }
            if ($q !== '') {
                $hayT = strtolower(implode(' ', [$tr['tx_no'] ?? '', $rNameT, $tr['payment_method'] ?? '', $tr['notes'] ?? '']));
                if (!str_contains($hayT, $q)) {
                    continue;
                }
            }
            $isSettleT = ((string) ($tr['tx_type'] ?? 'topup')) === 'settlement';
            $summary['reseller_upfront_cash_in'] += $amtT;
            $summary['confirmed_cash_in'] += $amtT;
            $dayKey = substr($dt, 0, 10);
            if ($dayKey !== '') {
                if (!isset($dailyMap[$dayKey])) {
                    $dailyMap[$dayKey] = ['date' => $dayKey, 'gross' => 0.0, 'net_isp' => 0.0, 'commission' => 0.0, 'cash_in' => 0.0];
                }
                $dailyMap[$dayKey]['cash_in'] += $amtT;
            }
            $ledger[] = [
                'id'            => ($isSettleT ? 'rtset-' : 'rttop-') . $tr['id'],
                'tx_date'       => $dt,
                'ref_no'        => (string) ($tr['tx_no'] ?? ''),
                'title'         => ($isSettleT ? 'Setoran Saldo: ' : 'Top-Up Deposit: ') . $rNameT,
                'partner'       => $rNameT,
                'channel'       => $isSettleT ? 'tunai' : 'saldo',
                'channel_label' => ($isSettleT ? 'Setoran Saldo' : 'Top-Up Deposit') . ' • ' . ($tr['payment_method'] ?? 'Transfer'),
                'qty'           => 0,
                'gross'         => $amtT,
                'commission'    => 0.0,
                'net_amount'    => $amtT,
                'status'        => 'confirmed',
                'status_label'  => 'Kas Masuk',
            ];
        }

        // 6c. Archived Voucher Renewals (ARC- entries saved before Timer Reset 0, aligned with GlobalCashbook #7)
        $arcRows = $this->db->query(
            "SELECT * FROM cashbook_entries WHERE COALESCE(status, 'posted') = 'posted' AND (entry_no LIKE 'ARC-%' OR category = 'Penjualan Voucher (Siklus Sebelum Perpanjang)') ORDER BY id DESC"
        );
        foreach ($arcRows as $ar) {
            $dt = (string) ($ar['entry_date'] ?? substr((string) ($ar['created_at'] ?? ''), 0, 10));
            $fullDt = strlen($dt) === 10 ? ($dt . ' ' . substr((string) ($ar['created_at'] ?? '12:00:00'), 11, 8)) : $dt;
            $ymA = substr($dt, 0, 7);
            if ($ymA !== '') {
                $periodSet[$ymA] = true;
            }
            if ($effPop && (int) ($ar['pop_id'] ?? 1) !== $effPop) {
                continue;
            }
            if ($channelFilter !== 'all' || $resellerFilter !== 'all' || $packageFilter !== 'all') {
                continue;
            }
            if (!$this->matchesDateWindow($dt, $period, $dateFrom, $dateTo)) {
                continue;
            }
            $amtA = round((float) ($ar['amount'] ?? 0), 2);
            if ($amtA <= 0) {
                continue;
            }
            if ($q !== '') {
                $hayA = strtolower(implode(' ', [$ar['entry_no'] ?? '', $ar['title'] ?? '', $ar['notes'] ?? '', $ar['reference_no'] ?? '']));
                if (!str_contains($hayA, $q)) {
                    continue;
                }
            }
            $summary['retail_cash_in'] += $amtA;
            $summary['confirmed_cash_in'] += $amtA;
            $dayKey = substr($dt, 0, 10);
            if ($dayKey !== '') {
                if (!isset($dailyMap[$dayKey])) {
                    $dailyMap[$dayKey] = ['date' => $dayKey, 'gross' => 0.0, 'net_isp' => 0.0, 'commission' => 0.0, 'cash_in' => 0.0];
                }
                $dailyMap[$dayKey]['cash_in'] += $amtA;
            }
            $ledger[] = [
                'id'            => 'arc-' . $ar['id'],
                'tx_date'       => $fullDt,
                'ref_no'        => (string) ($ar['entry_no'] ?? ''),
                'title'         => (string) ($ar['title'] ?? 'Arsip Perpanjang Voucher'),
                'partner'       => 'Arsip Siklus Voucher',
                'channel'       => 'retail',
                'channel_label' => 'Perpanjang Voucher (Siklus Sebelumnya)',
                'qty'           => 1,
                'gross'         => $amtA,
                'commission'    => 0.0,
                'net_amount'    => $amtA,
                'status'        => 'confirmed',
                'status_label'  => 'Arsip Kas',
            ];
        }

        // Merge grouped Retail + Upfront batch ledger items and sort newest first
        foreach ($batchCashSummary as $bItem) {
            $ledger[] = $bItem;
        }
        usort($ledger, static fn (array $a, array $b): int => strcmp((string) ($b['tx_date'] ?? ''), (string) ($a['tx_date'] ?? '')));

        // Final derived KPIs
        $summary['net_profit'] = round($summary['confirmed_cash_in'] - $summary['voucher_expense'], 2);
        $summary['profit_margin_pct'] = $summary['confirmed_cash_in'] > 0
            ? round(($summary['net_profit'] / $summary['confirmed_cash_in']) * 100, 1)
            : 0.0;
        $summary['sell_through_pct'] = $summary['total_issued_count'] > 0
            ? round(($summary['sold_count'] / $summary['total_issued_count']) * 100, 1)
            : 0.0;
        $totKasbonDenom = $summary['kasbon_collected_in'] + $summary['unpaid_receivable'];
        $summary['collection_rate_pct'] = $totKasbonDenom > 0
            ? round(($summary['kasbon_collected_in'] / $totKasbonDenom) * 100, 1)
            : 100.0;

        foreach (['gross_omzet', 'commission_total', 'net_isp_value', 'confirmed_cash_in', 'retail_cash_in', 'reseller_upfront_cash_in', 'kasbon_collected_in', 'pending_validation_cash', 'unpaid_receivable', 'overdue_receivable', 'voucher_expense', 'potential_stock_gross', 'potential_stock_net'] as $k) {
            $summary[$k] = round((float) $summary[$k], 2);
        }

        // Format profile ranking
        $totProfileNet = max(1.0, array_sum(array_map(static fn (array $p): float => (float) $p['net_isp'], $profileMap)));
        $byProfile = [];
        foreach ($profileMap as $p) {
            $p['sell_through_pct'] = $p['qty_total'] > 0 ? round(($p['qty_sold'] / $p['qty_total']) * 100, 1) : 0.0;
            $p['share_pct'] = round(($p['net_isp'] / $totProfileNet) * 100, 1);
            $byProfile[] = $p;
        }
        usort($byProfile, static fn (array $a, array $b): int => $b['net_isp'] <=> $a['net_isp']);

        // Format reseller ranking
        $byReseller = array_values($resellerMap);
        usort($byReseller, static fn (array $a, array $b): int => $b['net_billable'] <=> $a['net_billable']);

        // Format daily chart series (fill missing days up to 14 recent days if sparse)
        ksort($dailyMap);
        $dailySeries = array_values(array_map(static function (array $d): array {
            $d['label'] = substr($d['date'], 5);
            return $d;
        }, array_slice($dailyMap, -21, null, true)));

        // Smart Alerts & Insights
        $smartAlerts = [];
        if ($summary['pending_validation_count'] > 0) {
            $smartAlerts[] = [
                'level'  => 'warning',
                'title'  => $summary['pending_validation_count'] . ' Setoran Kasbon/Konsinyasi Menunggu Validasi',
                'detail' => 'Sebesar Rp ' . number_format($summary['pending_validation_cash'], 0, ',', '.') . ' belum masuk Buku Kas Umum sebelum diverifikasi Admin.',
                'route'  => 'reseller_settlements',
                'cta'    => 'Validasi Sekarang →',
            ];
        }
        if ($summary['overdue_receivable'] > 0) {
            $smartAlerts[] = [
                'level'  => 'danger',
                'title'  => 'Piutang Voucher Melewati Jatuh Tempo',
                'detail' => 'Terdapat piutang kasbon/konsinyasi jatuh tempo senilai Rp ' . number_format($summary['overdue_receivable'], 0, ',', '.') . '.',
                'route'  => 'reseller_billing',
                'cta'    => 'Buka Penagihan Reseller →',
            ];
        }
        if (!empty($byProfile)) {
            $top = $byProfile[0];
            $smartAlerts[] = [
                'level'  => 'success',
                'title'  => "Profil Terlaris: {$top['package_name']}",
                'detail' => "Menyumbang {$top['share_pct']}% net ISP (Rp " . number_format((float) $top['net_isp'], 0, ',', '.') . " • Sell-through {$top['sell_through_pct']}%).",
                'route'  => 'vouchers',
                'cta'    => 'Kelola Voucher →',
            ];
        }

        $periods = array_keys($periodSet);
        rsort($periods);
        $resellerNames = array_keys($resellerSet);
        sort($resellerNames);
        $packagesList = [];
        foreach ($packageSet as $pid => $pName) {
            $packagesList[] = ['id' => $pid, 'name' => $pName];
        }
        usort($packagesList, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        $pops = $this->db->query(
            'SELECT id, code, name, city FROM pops' . ($popScope ? ' WHERE id = :pid' : '') . ' ORDER BY id ASC',
            $popScope ? [':pid' => $popScope] : []
        );

        // 7. Per-Reseller Wallet, Debt & Capital Summary (for Laporan Keuangan Reseller)
        $rwPopJoin = $effPop ? ' AND r.pop_id = :rpid' : '';
        $rwPopArg = $effPop ? [':rpid' => $effPop] : [];
        $allPartners = $this->db->query(
            "SELECT r.id, r.code, r.name, r.owner_name, r.phone, r.email, r.area, r.agent_type,
                    COALESCE(r.is_master_biller, 0) AS is_master_biller, r.balance, r.credit_limit, r.status
             FROM resellers r
             WHERE 1=1{$rwPopJoin}
             ORDER BY r.balance DESC, r.id DESC",
            $rwPopArg
        );
        $txAggRows = $this->db->query(
            "SELECT t.reseller_id,
                    COALESCE(SUM(CASE WHEN t.direction = 'debit' AND t.status = 'completed' THEN ABS(t.net_amount) ELSE 0 END), 0) AS saldo_terpakai,
                    COALESCE(SUM(CASE WHEN t.tx_type IN ('topup', 'bill_settlement', 'kasbon_repay') AND t.status = 'completed' AND COALESCE(t.reference_type, '') != 'reseller_bill' THEN ABS(t.net_amount) ELSE 0 END), 0) AS setoran_modal,
                    COUNT(*) AS tx_cnt
             FROM reseller_transactions t
             " . ($effPop ? 'WHERE t.pop_id = :tpid' : '') . "
             GROUP BY t.reseller_id",
            $effPop ? [':tpid' => $effPop] : []
        );
        $txByRes = [];
        foreach ($txAggRows as $tr) {
            $txByRes[(int) $tr['reseller_id']] = $tr;
        }
        $billByRes = [];
        $totalOpenKasbon = 0.0;
        foreach ($resellerBills as $rb) {
            $rem = max(0.0, round((float) $rb['total_amount'] - (float) ($rb['paid_amount'] ?? 0), 2));
            if ($rb['status'] !== 'paid' && $rem > 0.01) {
                $totalOpenKasbon += $rem;
            }
            $rid = (int) ($rb['reseller_id'] ?? 0);
            if ($rid > 0) {
                if (!isset($billByRes[$rid])) {
                    $billByRes[$rid] = ['total_kasbon' => 0.0, 'sisa_piutang' => 0.0];
                }
                $billByRes[$rid]['total_kasbon'] += (float) $rb['total_amount'];
                if ($rb['status'] !== 'paid' && $rem > 0.01) {
                    $billByRes[$rid]['sisa_piutang'] += $rem;
                }
            }
        }
        $rwSummary = [
            'saldo_beredar'       => 0.0,
            'piutang_kasbon'      => round($totalOpenKasbon, 2),
            'total_pemasukan'     => round($summary['confirmed_cash_in'], 2),
            'beban_mitra'         => round($summary['voucher_expense'], 2),
            'kas_bersih'          => 0.0,
            'total_mitra'         => count($allPartners),
            'active_mitra'        => 0,
            'with_balance_count'  => 0,
            'with_debt_count'     => 0,
            'setoran_modal_total' => 0.0,
        ];
        $rwRows = [];
        $sumSetoranModal = 0.0;
        foreach ($allPartners as $pt) {
            $rid = (int) $pt['id'];
            $bal = round((float) ($pt['balance'] ?? 0), 2);
            $txInfo = $txByRes[$rid] ?? ['saldo_terpakai' => 0, 'setoran_modal' => 0, 'tx_cnt' => 0];
            $bInfo = $billByRes[$rid] ?? ['total_kasbon' => 0, 'sisa_piutang' => 0];
            $terpakai = round((float) $txInfo['saldo_terpakai'], 2);
            $totKasbon = round((float) $bInfo['total_kasbon'], 2);
            $sisaPiutang = round((float) $bInfo['sisa_piutang'], 2);
            $setoranModal = round((float) $txInfo['setoran_modal'], 2);
            if ($bal > 0) {
                $rwSummary['saldo_beredar'] += $bal;
                $rwSummary['with_balance_count']++;
            }
            if ($sisaPiutang > 0.01) {
                $rwSummary['with_debt_count']++;
            }
            if (($pt['status'] ?? 'active') === 'active') {
                $rwSummary['active_mitra']++;
            }
            $sumSetoranModal += $setoranModal;
            $rwRows[] = [
                'id'                  => $rid,
                'code'                => (string) ($pt['code'] ?? ''),
                'name'                => (string) ($pt['name'] ?? ''),
                'owner_name'          => (string) ($pt['owner_name'] ?? ''),
                'phone'               => (string) ($pt['phone'] ?? ''),
                'email'               => (string) ($pt['email'] ?? ''),
                'area'                => (string) ($pt['area'] ?? ''),
                'agent_type'          => (string) ($pt['agent_type'] ?? 'voucher'),
                'is_master_biller'    => !empty($pt['is_master_biller']) ? 1 : 0,
                'status'              => (string) ($pt['status'] ?? 'active'),
                'saldo_tersisa'       => $bal,
                'saldo_terpakai'      => $terpakai,
                'total_kasbon'        => $totKasbon,
                'sisa_piutang'        => $sisaPiutang,
                'total_setoran_modal' => $setoranModal,
                'tx_count'            => (int) ($txInfo['tx_cnt'] ?? 0),
            ];
        }
        $rwSummary['saldo_beredar'] = round($rwSummary['saldo_beredar'], 2);
        $rwSummary['setoran_modal_total'] = round($sumSetoranModal, 2);
        $rwSummary['total_pemasukan'] = round($summary['confirmed_cash_in'], 2);
        $rwSummary['kas_bersih'] = round($rwSummary['total_pemasukan'] - $rwSummary['beban_mitra'], 2);

        // 8. Reseller Voucher Sales Monitoring (Paket Profile Cards + Per-Reseller Sales Scorecard)
        $openAcctRows = $this->db->query('SELECT DISTINCT LOWER(username) AS u FROM radacct WHERE acctstoptime IS NULL');
        $onlineUserSet = [];
        foreach ($openAcctRows as $oar) {
            if (!empty($oar['u'])) {
                $onlineUserSet[(string) $oar['u']] = true;
            }
        }
        $pkgMetaRows = $this->db->query('SELECT id, name, validity_days, validity_unit, price FROM packages');
        $pkgMetaMap = [];
        foreach ($pkgMetaRows as $pmr) {
            $vUnit = (string) ($pmr['validity_unit'] ?? 'days');
            $vDays = max(1, (int) ($pmr['validity_days'] ?? 1));
            $dTag = $vUnit === 'hours' ? ($vDays >= 24 && $vDays % 24 === 0 ? ($vDays / 24) . 'd' : $vDays . 'h') : ($vDays . 'd');
            $pkgMetaMap[(int) $pmr['id']] = ['name' => (string) $pmr['name'], 'dur_tag' => $dTag];
        }
        $partnerMetaById = [];
        $partnerMetaByName = [];
        foreach ($allPartners as $pt) {
            $ptId = (int) $pt['id'];
            $ptInfo = [
                'id'      => $ptId,
                'name'    => (string) $pt['name'],
                'code'    => (string) ($pt['code'] ?? ''),
                'area'    => (string) ($pt['area'] ?? ''),
                'phone'   => (string) ($pt['phone'] ?? ''),
                'tier'    => strtoupper((string) ($pt['tier'] ?? 'regular')),
                'balance' => round((float) ($pt['balance'] ?? 0), 2),
            ];
            $partnerMetaById[$ptId] = $ptInfo;
            $partnerMetaByName[strtolower(trim((string) $pt['name']))] = $ptInfo;
        }

        // Map open & paid reseller_bills per batch and per reseller
        $batchBillStatusMap = [];
        $resBillTotalsMap = [];
        $unpaidKonsinyasiAmt = 0.0;
        $unpaidKonsinyasiBatches = [];
        foreach ($resellerBills as $rb) {
            if ($effPop && (int) ($rb['pop_id'] ?? 1) !== $effPop) {
                continue;
            }
            $totB = round((float) ($rb['total_amount'] ?? 0), 2);
            $paidB = round((float) ($rb['paid_amount'] ?? 0), 2);
            $remB = max(0.0, round($totB - $paidB, 2));
            $bType = (string) ($rb['bill_type'] ?? 'kasbon');
            $bc = trim((string) ($rb['batch_code'] ?? ''));
            $isPaidB = ($rb['status'] === 'paid' || $remB <= 0.01);
            if ($bc !== '') {
                $batchBillStatusMap[$bc] = ['type' => $bType, 'total' => $totB, 'paid' => $paidB, 'rem' => $remB, 'is_paid' => $isPaidB];
            }
            if ($bType === 'konsinyasi' && !$isPaidB) {
                $unpaidKonsinyasiAmt += $remB;
                if ($bc !== '') {
                    $unpaidKonsinyasiBatches[$bc] = true;
                }
            }
            $rNameB = trim((string) ($rb['reseller_name'] ?? ''));
            $rk = !empty($rb['reseller_id']) ? ('id_' . (int) $rb['reseller_id']) : ('name_' . strtolower($rNameB));
            if (!isset($resBillTotalsMap[$rk])) {
                $resBillTotalsMap[$rk] = ['sisa_setor' => 0.0, 'paid_partial' => 0.0, 'konsinyasi_lunas' => 0.0];
            }
            if (!$isPaidB) {
                $resBillTotalsMap[$rk]['sisa_setor'] += $remB;
                if ($paidB > 0.01) {
                    $resBillTotalsMap[$rk]['paid_partial'] += $paidB;
                }
            } elseif ($bType === 'konsinyasi') {
                $resBillTotalsMap[$rk]['konsinyasi_lunas'] += $totB;
            }
        }

        $monKpis = [
            'qty_generated'           => 0,
            'qty_sold'                => 0,
            'qty_online'              => 0,
            'qty_stock'               => 0,
            'qty_expired'             => 0,
            'sell_through_pct'        => 0.0,
            'omzet_terjual'           => 0.0,
            'potensi_omzet'           => 0.0,
            'modal_isp'               => 0.0,
            'setor_isp'               => 0.0,
            'laba_reseller'           => 0.0,
            'sisa_stok_value'         => 0.0,
            'active_resellers_sold'   => 0,
            'total_resellers_count'   => 0,
            'unpaid_konsinyasi_amt'   => round($unpaidKonsinyasiAmt, 2),
            'unpaid_konsinyasi_qty'   => 0,
        ];
        $monPkgCards = [];
        $monResRows = [];

        foreach ($allVouchers as $v) {
            $vPop = (int) ($v['router_pop_id'] ?: ($v['reseller_pop_id'] ?: 1));
            if ($effPop && $vPop !== $effPop) {
                continue;
            }
            $rName = trim((string) ($v['reseller_name'] ?? ''));
            $isVirtualPortal = empty($v['reseller_id']) && ($rName === '' || stripos($rName, 'Portal Mandiri') !== false || stripos($rName, 'Retail') !== false || strtolower(trim((string) ($v['sale_channel'] ?? ''))) === 'system_portal' || str_starts_with(strtoupper((string) ($v['batch_code'] ?? '')), 'PORTAL-'));
            if ($isVirtualPortal) {
                continue; // Monitoring Penjualan Voucher Reseller focuses on Reseller partner stock & sales
            }
            $pm = strtolower(trim((string) ($v['reseller_pay_method'] ?? '')));
            $isKasbon = ((int) ($v['is_kasbon'] ?? 0) === 1) || in_array($pm, ['kasbon', 'konsinyasi'], true);
            $ch = match (true) {
                $pm === 'konsinyasi' => 'konsinyasi',
                $pm === 'kasbon' || $isKasbon => 'kasbon',
                $pm === 'saldo' => 'saldo',
                default => 'tunai',
            };
            if ($channelFilter !== 'all' && $ch !== $channelFilter) {
                continue;
            }
            if ($resellerFilter !== 'all' && strcasecmp($rName, $resellerFilter) !== 0) {
                continue;
            }
            if ($packageFilter !== 'all' && (int) ($v['package_id'] ?? 0) !== (int) $packageFilter) {
                continue;
            }
            $effDt = (string) ($v['created_at'] ?? '');
            if (!$this->matchesDateWindow($effDt, $period, $dateFrom, $dateTo)) {
                continue;
            }
            if ($q !== '') {
                $ptMetaQ = !empty($v['reseller_id']) ? ($partnerMetaById[(int) $v['reseller_id']] ?? null) : ($partnerMetaByName[strtolower($rName)] ?? null);
                $hay = strtolower(implode(' ', [$rName, $ptMetaQ['phone'] ?? '', $ptMetaQ['code'] ?? '', $v['code'] ?? '', $v['package_name'] ?? '']));
                if (!str_contains($hay, $q)) {
                    continue;
                }
            }

            $gross = round((float) ($v['price'] ?? 0), 2);
            $commPct = (float) ($v['reseller_commission_pct'] ?? 0) > 0 ? min(60.0, (float) $v['reseller_commission_pct']) : 0.0;
            $comm = round($gross * ($commPct / 100), 2);
            $netIsp = max(0.0, round($gross - $comm, 2));
            $rawSt = strtolower((string) ($v['status'] ?? 'unused'));
            $isSold = in_array($rawSt, ['active', 'used', 'expired'], true);
            $isExpired = $rawSt === 'expired' || (!empty($v['expires_at']) && (strtotime((string) $v['expires_at']) ?: 0) <= time() && $rawSt !== 'unused');
            $isOnline = isset($onlineUserSet[strtolower(trim((string) ($v['code'] ?? '')))]) || ($rawSt === 'active' && !$isExpired);

            $bc = trim((string) ($v['batch_code'] ?? ''));
            $vSetor = 0.0;
            if (in_array($ch, ['tunai', 'saldo'], true)) {
                $vSetor = $netIsp;
            } elseif ($bc !== '' && isset($batchBillStatusMap[$bc])) {
                $bb = $batchBillStatusMap[$bc];
                if ($bb['is_paid']) {
                    $vSetor = $netIsp;
                } elseif ($bb['total'] > 0 && $bb['paid'] > 0) {
                    $vSetor = round($netIsp * min(1.0, $bb['paid'] / $bb['total']), 2);
                }
            } elseif ((string) ($v['kasbon_status'] ?? '') === 'paid') {
                $vSetor = $netIsp;
            }
            if ($isSold && $ch === 'konsinyasi' && ($bc === '' || isset($unpaidKonsinyasiBatches[$bc])) && (string) ($v['kasbon_status'] ?? '') !== 'paid') {
                $monKpis['unpaid_konsinyasi_qty']++;
            }

            $monKpis['qty_generated']++;
            $monKpis['potensi_omzet'] += $gross;
            $monKpis['modal_isp'] += $netIsp;
            $monKpis['setor_isp'] += $vSetor;
            if ($isSold) {
                $monKpis['qty_sold']++;
                $monKpis['omzet_terjual'] += $gross;
                $monKpis['laba_reseller'] += $comm;
            } else {
                $monKpis['qty_stock']++;
                $monKpis['sisa_stok_value'] += $gross;
            }
            if ($isOnline) {
                $monKpis['qty_online']++;
            }
            if ($isExpired) {
                $monKpis['qty_expired']++;
            }

            // Package profile card aggregation
            $pid = (int) ($v['package_id'] ?? 0);
            $pName = (string) ($v['package_name'] ?: ($v['profile_name'] ?: 'Hotspot'));
            $pKey = $pid > 0 ? ('p_' . $pid) : ('n_' . strtolower($pName));
            if (!isset($monPkgCards[$pKey])) {
                $dTag = $pkgMetaMap[$pid]['dur_tag'] ?? (max(1, (int) ($v['validity_hours'] ?? 24)) . 'h');
                $monPkgCards[$pKey] = [
                    'package_id'    => $pid,
                    'name'          => $pName,
                    'dur_tag'       => $dTag,
                    'qty_gen'       => 0,
                    'qty_sold'      => 0,
                    'qty_stock'     => 0,
                    'omzet_terjual' => 0.0,
                    'modal_isp'     => 0.0,
                    'setor_isp'     => 0.0,
                    'laba_reseller' => 0.0,
                ];
            }
            $monPkgCards[$pKey]['qty_gen']++;
            $monPkgCards[$pKey]['modal_isp'] += $netIsp;
            $monPkgCards[$pKey]['setor_isp'] += $vSetor;
            if ($isSold) {
                $monPkgCards[$pKey]['qty_sold']++;
                $monPkgCards[$pKey]['omzet_terjual'] += $gross;
                $monPkgCards[$pKey]['laba_reseller'] += $comm;
            } else {
                $monPkgCards[$pKey]['qty_stock']++;
            }

            // Reseller scorecard row aggregation
            $rk = !empty($v['reseller_id']) ? ('id_' . (int) $v['reseller_id']) : ('name_' . strtolower($rName));
            if (!isset($monResRows[$rk])) {
                $ptM = !empty($v['reseller_id']) ? ($partnerMetaById[(int) $v['reseller_id']] ?? null) : ($partnerMetaByName[strtolower($rName)] ?? null);
                $rbInfo = $resBillTotalsMap[$rk] ?? ['sisa_setor' => 0.0, 'paid_partial' => 0.0, 'konsinyasi_lunas' => 0.0];
                $monResRows[$rk] = [
                    'reseller_id'          => $ptM['id'] ?? ($v['reseller_id'] ? (int) $v['reseller_id'] : null),
                    'reseller_name'        => $ptM['name'] ?? ($rName ?: 'Reseller'),
                    'code'                 => $ptM['code'] ?? '',
                    'tier'                 => $ptM['tier'] ?? 'REGULAR',
                    'area'                 => $ptM['area'] ?? '',
                    'phone'                => $ptM['phone'] ?? (string) ($v['reseller_phone'] ?? ''),
                    'wallet_balance'       => $ptM['balance'] ?? 0.0,
                    'qty_gen'              => 0,
                    'last_gen_at'          => '',
                    'qty_sold'             => 0,
                    'qty_online'           => 0,
                    'qty_expired'          => 0,
                    'qty_stock'            => 0,
                    'stock_value'          => 0.0,
                    'modal_isp'            => 0.0,
                    'setor_isp'            => 0.0,
                    'omzet_terjual'        => 0.0,
                    'laba_reseller'        => 0.0,
                    'sisa_setor'           => round((float) $rbInfo['sisa_setor'], 2),
                    'paid_partial'         => round((float) $rbInfo['paid_partial'], 2),
                    'konsinyasi_lunas_amt' => round((float) $rbInfo['konsinyasi_lunas'], 2),
                    'pkg_map'              => [],
                ];
            }
            $monResRows[$rk]['qty_gen']++;
            if ($effDt !== '' && ($monResRows[$rk]['last_gen_at'] === '' || $effDt > $monResRows[$rk]['last_gen_at'])) {
                $monResRows[$rk]['last_gen_at'] = $effDt;
            }
            $monResRows[$rk]['modal_isp'] += $netIsp;
            $monResRows[$rk]['setor_isp'] += $vSetor;
            if ($isSold) {
                $monResRows[$rk]['qty_sold']++;
                $monResRows[$rk]['omzet_terjual'] += $gross;
                $monResRows[$rk]['laba_reseller'] += $comm;
            } else {
                $monResRows[$rk]['qty_stock']++;
                $monResRows[$rk]['stock_value'] += $gross;
            }
            if ($isOnline) {
                $monResRows[$rk]['qty_online']++;
            }
            if ($isExpired) {
                $monResRows[$rk]['qty_expired']++;
            }
            if (!isset($monResRows[$rk]['pkg_map'][$pKey])) {
                $dTagPk = $pkgMetaMap[$pid]['dur_tag'] ?? (max(1, (int) ($v['validity_hours'] ?? 24)) . 'h');
                $monResRows[$rk]['pkg_map'][$pKey] = [
                    'name'        => $pName,
                    'dur_tag'     => $dTagPk,
                    'sold'        => 0,
                    'gen'         => 0,
                    'stock'       => 0,
                    'omzet'       => 0.0,
                    'modal'       => 0.0,
                    'setor_isp'   => 0.0,
                    'belum_setor' => 0.0,
                    'laba'        => 0.0,
                ];
            }
            $monResRows[$rk]['pkg_map'][$pKey]['gen']++;
            $monResRows[$rk]['pkg_map'][$pKey]['modal'] += $netIsp;
            $monResRows[$rk]['pkg_map'][$pKey]['setor_isp'] += $vSetor;
            if ($isSold) {
                $monResRows[$rk]['pkg_map'][$pKey]['sold']++;
                $monResRows[$rk]['pkg_map'][$pKey]['omzet'] += $gross;
                $monResRows[$rk]['pkg_map'][$pKey]['laba'] += $comm;
                if ($vSetor + 0.01 < $netIsp) {
                    $monResRows[$rk]['pkg_map'][$pKey]['belum_setor'] += max(0.0, round($netIsp - $vSetor, 2));
                }
            } else {
                $monResRows[$rk]['pkg_map'][$pKey]['stock']++;
            }
        }

        $monKpis['sell_through_pct'] = $monKpis['qty_generated'] > 0 ? round(($monKpis['qty_sold'] / $monKpis['qty_generated']) * 100, 1) : 0.0;
        $monKpis['total_resellers_count'] = count($monResRows);
        $monResList = [];
        foreach ($monResRows as $rr) {
            if ($rr['qty_sold'] > 0) {
                $monKpis['active_resellers_sold']++;
            }
            $rr['sell_pct'] = $rr['qty_gen'] > 0 ? round(($rr['qty_sold'] / $rr['qty_gen']) * 100, 1) : 0.0;
            $pkgsOut = array_values($rr['pkg_map']);
            usort($pkgsOut, static fn (array $a, array $b): int => $b['gen'] <=> $a['gen']);
            $rr['pkg_breakdown'] = $pkgsOut;
            unset($rr['pkg_map']);
            $monResList[] = $rr;
        }
        usort($monResList, static fn (array $a, array $b): int => ($b['omzet_terjual'] <=> $a['omzet_terjual']) ?: ($b['qty_gen'] <=> $a['qty_gen']));
        $monPkgList = array_values($monPkgCards);
        usort($monPkgList, static fn (array $a, array $b): int => ($b['omzet_terjual'] <=> $a['omzet_terjual']) ?: ($b['qty_gen'] <=> $a['qty_gen']));

        return [
            'period'              => $period,
            'today'               => $today,
            'summary'             => $summary,
            'channels'            => array_values($channelDefs),
            'by_profile'          => $byProfile,
            'by_reseller'         => $byReseller,
            'daily_series'        => $dailySeries,
            'ledger'              => array_slice($ledger, 0, 200),
            'open_bills'          => array_values(array_filter($resellerBills, static fn (array $rb): bool => $rb['status'] !== 'paid' && ((float) $rb['total_amount'] - (float) ($rb['paid_amount'] ?? 0)) > 0.01)),
            'expenses'            => $voucherExpenses,
            'smart_alerts'        => $smartAlerts,
            'periods'             => $periods,
            'resellers'           => $resellerNames,
            'packages'            => $packagesList,
            'pops'                => $pops,
            'expense_cats'        => self::EXPENSE_CATEGORIES,
            'reseller_wallets'    => [
                'summary' => $rwSummary,
                'rows'    => $rwRows,
            ],
            'reseller_monitoring' => [
                'kpis'             => $monKpis,
                'by_profile_cards' => $monPkgList,
                'rows'             => $monResList,
            ],
        ];
    }

    public function addVoucherExpense(array $in, array $actor, ?int $popScope = null): array
    {
        $title = trim((string) ($in['title'] ?? ''));
        $amount = round((float) ($in['amount'] ?? 0), 2);
        if ($title === '' || $amount <= 0) {
            throw new \RuntimeException('Keterangan pengeluaran dan nominal valid wajib diisi.');
        }

        $cat = trim((string) ($in['category'] ?? self::EXPENSE_CATEGORIES[0]));
        if (!in_array($cat, self::EXPENSE_CATEGORIES, true)) {
            $cat = self::EXPENSE_CATEGORIES[0];
        }
        $expDate = $this->sanitizeDate((string) ($in['expense_date'] ?? date('Y-m-d'))) ?: date('Y-m-d');
        $vendor = trim((string) ($in['vendor'] ?? '-')) ?: '-';
        $method = trim((string) ($in['payment_method'] ?? 'Kas Tunai')) ?: 'Kas Tunai';
        $notes = trim((string) ($in['notes'] ?? ''));
        $popId = $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : 1);

        $seq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM expenses')['m'] ?? 0)) + 101;
        $expNo = 'EXP-VCR-' . date('Ym') . '-' . $seq;
        $id = $this->db->insert('expenses', [
            'expense_no'     => $expNo,
            'category'       => $cat,
            'title'          => $title,
            'amount'         => $amount,
            'expense_date'   => $expDate,
            'vendor'         => $vendor,
            'payment_method' => $method,
            'pop_id'         => $popId,
            'notes'          => $notes,
            'created_by'     => $actor['full_name'] ?? 'Admin',
            'created_at'     => date('Y-m-d H:i:s'),
        ]);

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'VOUCHER_EXPENSE_CREATE',
            "Biaya Voucher {$expNo}: {$title} Rp " . number_format($amount, 0, ',', '.'),
            'expense',
            $id
        );

        return ['id' => $id, 'expense_no' => $expNo, 'amount' => $amount, 'title' => $title];
    }

    public function getResellerVouchersDetail(?int $popScope, int $resellerId, string $resellerName = ''): array
    {
        if ($resellerId <= 0 && trim($resellerName) === '') {
            throw new \InvalidArgumentException('Identitas reseller wajib disertakan.');
        }
        $partner = $resellerId > 0
            ? $this->db->queryOne('SELECT id, code, name, owner_name, phone, area, tier, balance, pop_id FROM resellers WHERE id = :id', [':id' => $resellerId])
            : $this->db->queryOne('SELECT id, code, name, owner_name, phone, area, tier, balance, pop_id FROM resellers WHERE LOWER(name) = LOWER(:nm) LIMIT 1', [':nm' => trim($resellerName)]);
        if ($popScope && $partner && !empty($partner['pop_id']) && (int) $partner['pop_id'] !== $popScope) {
            throw new \RuntimeException('Mitra berada di luar POP akses Anda.');
        }

        $where = ['v.price > 0', 'COALESCE(v.is_unlimited, 0) = 0'];
        $params = [];
        if ($resellerId > 0) {
            if ($partner && !empty($partner['name'])) {
                $where[] = '(v.reseller_id = :rid OR (v.reseller_id IS NULL AND LOWER(v.reseller_name) = LOWER(:rnm)))';
                $params[':rid'] = $resellerId;
                $params[':rnm'] = (string) $partner['name'];
            } else {
                $where[] = 'v.reseller_id = :rid';
                $params[':rid'] = $resellerId;
            }
        } else {
            $where[] = 'LOWER(v.reseller_name) = LOWER(:rnm)';
            $params[':rnm'] = trim($resellerName);
        }
        if ($popScope) {
            $where[] = 'COALESCE(rt.pop_id, res.pop_id, 1) = :pid';
            $params[':pid'] = $popScope;
        }

        $rows = $this->db->query(
            "SELECT v.*, p.name AS package_name, p.validity_days, p.validity_unit
             FROM vouchers v
             LEFT JOIN packages p ON p.id = v.package_id
             LEFT JOIN routers rt ON rt.id = v.router_id
             LEFT JOIN resellers res ON res.id = v.reseller_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY v.id DESC
             LIMIT 1500",
            $params
        );

        $bills = $this->db->query(
            "SELECT batch_code, bill_type, total_amount, paid_amount, status FROM reseller_bills WHERE status != 'void'"
        );
        $billMap = [];
        foreach ($bills as $b) {
            $bc = trim((string) ($b['batch_code'] ?? ''));
            if ($bc !== '') {
                $billMap[$bc] = $b;
            }
        }

        $nowTs = time();
        $items = [];
        foreach ($rows as $v) {
            $price = round((float) ($v['price'] ?? 0), 2);
            $commPct = (float) ($v['reseller_commission_pct'] ?? 0) > 0 ? min(60.0, (float) $v['reseller_commission_pct']) : 0.0;
            $laba = round($price * ($commPct / 100), 2);
            $modalIsp = max(0.0, round($price - $laba, 2));
            $rawSt = strtolower((string) ($v['status'] ?? 'unused'));
            $isSold = in_array($rawSt, ['active', 'used', 'expired'], true);
            $expTs = !empty($v['expires_at']) ? (strtotime((string) $v['expires_at']) ?: 0) : 0;
            $isExpired = $rawSt === 'expired' || ($expTs > 0 && $expTs <= $nowTs && $rawSt !== 'unused');
            $pm = strtolower(trim((string) ($v['reseller_pay_method'] ?? '')));
            $bc = trim((string) ($v['batch_code'] ?? ''));

            $isDisetor = false;
            $setorAmt = 0.0;
            if (in_array($pm, ['saldo', 'tunai'], true)) {
                $isDisetor = true;
                $setorAmt = $modalIsp;
            } elseif ($bc !== '' && isset($billMap[$bc])) {
                $bb = $billMap[$bc];
                $totB = round((float) ($bb['total_amount'] ?? 0), 2);
                $paidB = round((float) ($bb['paid_amount'] ?? 0), 2);
                if ($bb['status'] === 'paid' || ($totB > 0 && $paidB >= $totB - 0.01)) {
                    $isDisetor = true;
                    $setorAmt = $modalIsp;
                } elseif ($totB > 0 && $paidB > 0) {
                    $setorAmt = round($modalIsp * min(1.0, $paidB / $totB), 2);
                }
            } elseif ((string) ($v['kasbon_status'] ?? '') === 'paid') {
                $isDisetor = true;
                $setorAmt = $modalIsp;
            }

            $vUnit = (string) ($v['validity_unit'] ?? 'days');
            $vDays = max(1, (int) ($v['validity_days'] ?? 1));
            $durTag = !empty($v['validity_unit'])
                ? ($vUnit === 'hours' ? ($vDays >= 24 && $vDays % 24 === 0 ? ($vDays / 24) . 'd' : $vDays . 'h') : ($vDays . 'd'))
                : (max(1, (int) ($v['validity_hours'] ?? 24)) . 'h');

            $items[] = [
                'id'           => (int) $v['id'],
                'code'         => (string) $v['code'],
                'password'     => (string) ($v['password'] ?? $v['code']),
                'package_name' => (string) ($v['package_name'] ?: ($v['profile_name'] ?: 'Hotspot')),
                'dur_tag'      => $durTag,
                'status'       => $rawSt,
                'is_sold'      => $isSold,
                'is_expired'   => $isExpired,
                'is_disetor'   => $isDisetor,
                'setor_amt'    => $setorAmt,
                'modal_isp'    => $modalIsp,
                'price'        => $price,
                'laba'         => $laba,
                'pay_method'   => $pm ?: 'tunai',
                'buyer_name'   => (string) ($v['buyer_name'] ?? ''),
                'created_at'   => (string) ($v['created_at'] ?? ''),
                'used_at'      => (string) ($v['used_at'] ?? ''),
                'expires_at'   => (string) ($v['expires_at'] ?? ''),
            ];
        }

        return [
            'reseller' => [
                'id'      => (int) ($partner['id'] ?? $resellerId),
                'code'    => (string) ($partner['code'] ?? ''),
                'name'    => (string) ($partner['name'] ?? ($resellerName ?: 'Reseller')),
                'area'    => (string) ($partner['area'] ?? ''),
                'phone'   => (string) ($partner['phone'] ?? ''),
                'balance' => round((float) ($partner['balance'] ?? 0), 2),
            ],
            'items' => $items,
        ];
    }
}
