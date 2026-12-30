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

        // 2. Load reseller bills for Kasbon/Konsinyasi (used to avoid any double counting)
        $resellerBills = $this->db->query(
            "SELECT rb.*, COALESCE(r.phone, rb.reseller_phone) AS eff_phone
             FROM reseller_bills rb
             LEFT JOIN resellers r ON r.id = rb.reseller_id
             WHERE rb.bill_type IN ('kasbon', 'konsinyasi') AND rb.status != 'void'
             ORDER BY rb.id DESC"
        );
        $billedBatches = [];
        foreach ($resellerBills as $rb) {
            $bc = trim((string) ($rb['batch_code'] ?? ''));
            if ($bc !== '') {
                $billedBatches[$bc] = $rb;
            }
        }

        // 3. Load reseller_bill_payments (validated & pending) for Kasbon/Konsinyasi
        $billPayments = $this->db->query(
            "SELECT rbp.*, rb.bill_no, rb.reseller_name, rb.bill_type, rb.batch_code, rb.area,
                    COALESCE(rbp.validation_status, 'validated') AS validation_status
             FROM reseller_bill_payments rbp
             JOIN reseller_bills rb ON rb.id = rbp.bill_id
             WHERE rb.bill_type IN ('kasbon', 'konsinyasi') AND rb.status != 'void'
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
            $isKasbon = ((int) ($v['is_kasbon'] ?? 0) === 1) || in_array($pm, ['kasbon', 'konsinyasi'], true);
            $ch = match (true) {
                $pm === 'konsinyasi' => 'konsinyasi',
                $pm === 'kasbon' || $isKasbon => 'kasbon',
                $pm === 'saldo' => 'saldo',
                $pm === 'tunai' || $hasRes => 'tunai',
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
            $isUnused = !$isSold;

            // Stock potential reflects currently unsold retail/direct inventory (regardless of period, respecting POP/filters)
            if ($isUnused && $ch === 'retail') {
                $summary['unused_count']++;
                $summary['potential_stock_gross'] += $gross;
                $summary['potential_stock_net'] += $netIsp;
            }

            $effActivityDt = ($ch === 'retail' && $isSold && !empty($v['used_at']))
                ? (string) $v['used_at']
                : (string) ($v['created_at'] ?? '');

            if (!$this->matchesDateWindow($effActivityDt, $period, $dateFrom, $dateTo)) {
                continue;
            }

            $summary['total_issued_count']++;
            $channelDefs[$ch]['qty_total']++;
            if ($isSold) {
                $summary['sold_count']++;
                $channelDefs[$ch]['qty_sold']++;
            } else {
                $channelDefs[$ch]['qty_unused']++;
            }

            // Economic Omzet Value:
            // - For retail: counted upon sale/activation (active/used)
            // - For reseller batches (tunai/saldo/kasbon/konsinyasi): counted when issued to partner
            $countAsEconomicOmzet = ($ch !== 'retail') || $isSold;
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

            // Realized Cash from Retail Sold OR Reseller Upfront (Tunai / Saldo)
            $batchCode = (string) ($v['batch_code'] ?? '');
            if ($ch === 'retail' && $isSold) {
                $summary['retail_cash_in'] += $netIsp;
                $summary['confirmed_cash_in'] += $netIsp;
                $channelDefs['retail']['collected'] += $netIsp;
                $dayKey = substr($effActivityDt, 0, 10);
                if ($dayKey !== '' && isset($dailyMap[$dayKey])) {
                    $dailyMap[$dayKey]['cash_in'] += $netIsp;
                }
                $bKey = 'RETAIL|' . $dayKey . '|' . ($v['package_id'] ?? $v['profile_name']);
                if (!isset($batchCashSummary[$bKey])) {
                    $batchCashSummary[$bKey] = [
                        'id'             => 'ret-' . md5($bKey),
                        'tx_date'        => $effActivityDt,
                        'ref_no'         => $batchCode ?: ('RETAIL-' . str_replace('-', '', $dayKey)),
                        'title'          => 'Penjualan Retail: ' . ($v['package_name'] ?: $v['profile_name']),
                        'partner'        => 'Retail / Portal Mandiri',
                        'channel'        => 'retail',
                        'channel_label'  => 'Retail / Portal Mandiri',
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
            } elseif (in_array($ch, ['tunai', 'saldo'], true)) {
                $summary['reseller_upfront_cash_in'] += $netIsp;
                $summary['confirmed_cash_in'] += $netIsp;
                $channelDefs[$ch]['collected'] += $netIsp;
                $dayKey = substr($effActivityDt, 0, 10);
                if ($dayKey !== '' && isset($dailyMap[$dayKey])) {
                    $dailyMap[$dayKey]['cash_in'] += $netIsp;
                }
                $bKey = strtoupper($ch) . '|' . $batchCode;
                if (!isset($batchCashSummary[$bKey])) {
                    $batchCashSummary[$bKey] = [
                        'id'             => 'upf-' . md5($bKey),
                        'tx_date'        => $effActivityDt,
                        'ref_no'         => $batchCode,
                        'title'          => 'Order Batch ' . ($v['package_name'] ?: $v['profile_name']),
                        'partner'        => $rName ?: 'Reseller',
                        'channel'        => $ch,
                        'channel_label'  => $ch === 'saldo' ? 'Potong Saldo Deposit' : 'Reseller Tunai Kasir',
                        'qty'            => 0,
                        'gross'          => 0.0,
                        'commission'     => 0.0,
                        'net_amount'     => 0.0,
                        'status'         => 'confirmed',
                        'status_label'   => $ch === 'saldo' ? 'Potong Saldo' : 'Tunai Kasir',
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
            $resellerMap[$rKey]['paid_cash'] += $amt;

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
        $rwSummary['total_pemasukan'] = round(max($summary['confirmed_cash_in'], $sumSetoranModal), 2);
        $rwSummary['kas_bersih'] = round($rwSummary['total_pemasukan'] - $rwSummary['beban_mitra'], 2);

        return [
            'period'          => $period,
            'today'           => $today,
            'summary'         => $summary,
            'channels'        => array_values($channelDefs),
            'by_profile'      => $byProfile,
            'by_reseller'     => $byReseller,
            'daily_series'    => $dailySeries,
            'ledger'          => array_slice($ledger, 0, 200),
            'open_bills'      => array_values(array_filter($resellerBills, static fn (array $rb): bool => $rb['status'] !== 'paid' && ((float) $rb['total_amount'] - (float) ($rb['paid_amount'] ?? 0)) > 0.01)),
            'expenses'        => $voucherExpenses,
            'smart_alerts'    => $smartAlerts,
            'periods'         => $periods,
            'resellers'       => $resellerNames,
            'packages'        => $packagesList,
            'pops'            => $pops,
            'expense_cats'    => self::EXPENSE_CATEGORIES,
            'reseller_wallets'=> [
                'summary' => $rwSummary,
                'rows'    => $rwRows,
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
}
