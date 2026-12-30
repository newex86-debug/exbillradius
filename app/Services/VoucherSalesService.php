<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

class VoucherSalesService
{
    private Database $db;
    private Auth $auth;
    private NotificationService $notifier;
    private ?RadiusService $radius;

    public function __construct(
        Database $db,
        Auth $auth,
        NotificationService $notifier,
        ?RadiusService $radius = null
    ) {
        $this->db = $db;
        $this->auth = $auth;
        $this->notifier = $notifier;
        $this->radius = $radius;
    }

    private function sanitizeDate(string $val): string
    {
        $val = trim($val);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $val) ? $val : '';
    }

    private function matchesDateWindow(string $dt, string $period, string $dateFrom, string $dateTo): bool
    {
        $day = substr(trim($dt), 0, 10);
        if ($day === '') {
            return $period === 'all' && $dateFrom === '' && $dateTo === '';
        }
        if ($dateFrom !== '' && $day < $dateFrom) {
            return false;
        }
        if ($dateTo !== '' && $day > $dateTo) {
            return false;
        }
        if ($period !== 'all' && $period !== '' && substr($day, 0, 7) !== $period) {
            return false;
        }
        return true;
    }

    private function isRealReseller(array $v): bool
    {
        if (!empty($v['reseller_id'])) {
            return true;
        }
        $rn = trim((string) ($v['reseller_name'] ?? ''));
        if ($rn === '') {
            return false;
        }
        $sc = strtolower(trim((string) ($v['sale_channel'] ?? '')));
        $bc = strtoupper(trim((string) ($v['batch_code'] ?? '')));
        if ($sc === 'system_portal' || str_starts_with($bc, 'PORTAL-') || stripos($rn, 'Portal Mandiri') !== false || stripos($rn, 'Retail') !== false) {
            return false;
        }
        return true;
    }

    private function resolveChannelMeta(array $v): array
    {
        $hasRes = $this->isRealReseller($v);
        $pm = strtolower(trim((string) ($v['reseller_pay_method'] ?? '')));
        $sc = strtolower(trim((string) ($v['sale_channel'] ?? '')));
        $bc = strtoupper(trim((string) ($v['batch_code'] ?? '')));
        $rn = (string) ($v['reseller_name'] ?? '');
        $isKasbon = ((int) ($v['is_kasbon'] ?? 0) === 1);

        if ($hasRes) {
            if ($sc === 'reseller_konsinyasi' || $pm === 'konsinyasi') {
                return ['group' => 'reseller', 'channel' => 'reseller_konsinyasi', 'label' => 'Reseller • Konsinyasi'];
            }
            if ($sc === 'reseller_kasbon' || $pm === 'kasbon' || $isKasbon) {
                return ['group' => 'reseller', 'channel' => 'reseller_kasbon', 'label' => 'Reseller • Kasbon'];
            }
            if ($sc === 'reseller_tunai' || $pm === 'tunai') {
                return ['group' => 'reseller', 'channel' => 'reseller_tunai', 'label' => 'Reseller • Tunai Kasir'];
            }
            return ['group' => 'reseller', 'channel' => 'reseller_saldo', 'label' => 'Reseller • Saldo Deposit'];
        }

        if ($sc === 'kantor_cash') {
            return ['group' => 'office', 'channel' => 'kantor_cash', 'label' => 'Kantor • Kasir Tunai'];
        }
        if ($sc === 'kantor_transfer') {
            return ['group' => 'office', 'channel' => 'kantor_transfer', 'label' => 'Kantor • Transfer Bank'];
        }
        if ($sc === 'kantor_qris') {
            return ['group' => 'office', 'channel' => 'kantor_qris', 'label' => 'Kantor • QRIS Kantor'];
        }
        if ($sc === 'kasbon_kantor' || $isKasbon) {
            return ['group' => 'office', 'channel' => 'kasbon_kantor', 'label' => 'Kantor • Kasbon Internal'];
        }
        if ($sc === 'system_portal' || str_starts_with($bc, 'PORTAL-') || stripos($rn, 'Portal Mandiri') !== false) {
            return ['group' => 'office', 'channel' => 'system_portal', 'label' => 'System / Portal Mandiri'];
        }
        return ['group' => 'office', 'channel' => 'system_portal', 'label' => 'System / Portal Hotspot'];
    }

    public function getOverview(?int $popScope = null, array $filters = []): array
    {
        $today = date('Y-m-d');
        $curMonth = date('Y-m');
        $tab = strtolower(trim((string) ($filters['tab'] ?? 'all')));
        if (!in_array($tab, ['all', 'office', 'reseller'], true)) {
            $tab = 'all';
        }
        $period = trim((string) ($filters['period'] ?? $curMonth));
        if ($period === '') {
            $period = $curMonth;
        }
        $dateFrom = $this->sanitizeDate((string) ($filters['date_from'] ?? ''));
        $dateTo = $this->sanitizeDate((string) ($filters['date_to'] ?? ''));
        if (($dateFrom !== '' || $dateTo !== '') && !isset($filters['period'])) {
            $period = 'all';
        }

        $channelFilter = strtolower(trim((string) ($filters['channel'] ?? 'all')));
        $pkgFilter = trim((string) ($filters['package_id'] ?? 'all'));
        $resFilter = trim((string) ($filters['reseller_id'] ?? 'all'));
        $statusFilter = strtolower(trim((string) ($filters['status'] ?? 'all')));
        $q = strtolower(trim((string) ($filters['q'] ?? '')));

        $vouchers = $this->db->query(
            "SELECT v.*,
                    p.name AS package_name, p.reseller_margin AS pkg_reseller_margin,
                    r.name AS router_name, r.pop_id AS router_pop_id,
                    res.code AS reseller_code, res.phone AS reseller_phone, res.pop_id AS reseller_pop_id,
                    pop.code AS pop_code
             FROM vouchers v
             LEFT JOIN packages p ON p.id = v.package_id
             LEFT JOIN routers r ON r.id = v.router_id
             LEFT JOIN resellers res ON res.id = v.reseller_id
             LEFT JOIN pops pop ON pop.id = COALESCE(r.pop_id, res.pop_id, 1)
             WHERE v.price > 0 AND COALESCE(v.is_unlimited, 0) = 0
             ORDER BY v.id DESC"
        );

        // Linked reseller bills for accurate Kasbon / Konsinyasi settlement tracking
        $resellerBills = $this->db->query(
            "SELECT rb.*, COALESCE(r.phone, rb.reseller_phone) AS eff_phone
             FROM reseller_bills rb
             LEFT JOIN resellers r ON r.id = rb.reseller_id
             WHERE rb.bill_type IN ('kasbon', 'konsinyasi') AND rb.status != 'void'"
        );
        $billByBatch = [];
        foreach ($resellerBills as $rb) {
            $bc = trim((string) ($rb['batch_code'] ?? ''));
            if ($bc !== '') {
                $billByBatch[$bc] = $rb;
            }
        }

        // Open radacct sessions by code to surface live status per voucher
        $openAcctMap = [];
        $openAccts = $this->db->query('SELECT username FROM radacct WHERE acctstoptime IS NULL');
        foreach ($openAccts as $oa) {
            $uKey = strtolower(trim((string) ($oa['username'] ?? '')));
            if ($uKey !== '') {
                $openAcctMap[$uKey] = true;
            }
        }

        $periodSet = [$curMonth => true];
        $packageSet = [];
        $dailyMap = [];

        $summary = [
            'total_gross'          => 0.0,
            'total_commission'     => 0.0,
            'total_net_isp'        => 0.0,
            'total_cash_in'        => 0.0,
            'total_unpaid'         => 0.0,
            'total_qty_sold'       => 0,
            'office_gross'         => 0.0,
            'office_cash_in'       => 0.0,
            'office_kasbon_unpaid' => 0.0,
            'office_qty_sold'      => 0,
            'office_stock_ready'   => 0,
            'office_stock_value'   => 0.0,
            'reseller_batches'     => 0,
            'reseller_qty_total'   => 0,
            'reseller_qty_sold'    => 0,
            'reseller_gross'       => 0.0,
            'reseller_commission'  => 0.0,
            'reseller_net'         => 0.0,
            'reseller_cash_in'        => 0.0,
            'reseller_unpaid_debt'    => 0.0,
            'konsinyasi_unpaid_amt'   => 0.0,
            'konsinyasi_unpaid_qty'   => 0,
            'today_gross'             => 0.0,
            'today_count'             => 0,
        ];

        $officeItems = [];
        $officeStockBatches = [];
        $resellerBatches = [];
        $resellerScorecard = [];
        $pkgScorecard = [];

        foreach ($vouchers as $v) {
            $vPop = (int) ($v['router_pop_id'] ?: ($v['reseller_pop_id'] ?: 1));
            if ($popScope && $vPop !== $popScope) {
                continue;
            }

            if (!empty($v['package_id'])) {
                $packageSet[(int) $v['package_id']] = (string) ($v['package_name'] ?: ($v['profile_name'] ?: ('Paket #' . $v['package_id'])));
            }

            $meta = $this->resolveChannelMeta($v);
            $grp = $meta['group'];
            $ch = $meta['channel'];
            $rawSt = strtolower((string) ($v['status'] ?? 'unused'));
            $isActivated = in_array($rawSt, ['active', 'used', 'expired'], true);
            $isKasbon = ((int) ($v['is_kasbon'] ?? 0) === 1);
            $kasbonStatus = strtolower((string) ($v['kasbon_status'] ?? 'none'));

            $effDt = ($grp === 'office' && $isKasbon && $kasbonStatus === 'paid' && !empty($v['kasbon_paid_at']))
                ? (string) $v['kasbon_paid_at']
                : (($grp === 'office' && !empty($v['used_at'])) ? (string) $v['used_at'] : (string) ($v['created_at'] ?? ''));
            $ym = substr($effDt, 0, 7);
            if ($ym !== '') {
                $periodSet[$ym] = true;
            }

            $gross = round((float) ($v['price'] ?? 0), 2);
            $commPct = ($grp === 'reseller' && (float) ($v['reseller_commission_pct'] ?? 0) > 0)
                ? min(60.0, (float) $v['reseller_commission_pct'])
                : 0.0;
            $comm = round($gross * ($commPct / 100), 2);
            $netIsp = max(0.0, round($gross - $comm, 2));

            // Office available stock (unused, non-kasbon) always counted regardless of selected period so POS knows stock on hand
            if ($grp === 'office' && $rawSt === 'unused' && !$isKasbon) {
                $summary['office_stock_ready']++;
                $summary['office_stock_value'] += $gross;
                $bc = (string) ($v['batch_code'] ?? '');
                if ($bc !== '') {
                    if (!isset($officeStockBatches[$bc])) {
                        $officeStockBatches[$bc] = [
                            'batch_code'   => $bc,
                            'package_id'   => (int) ($v['package_id'] ?? 0),
                            'package_name' => (string) ($v['package_name'] ?: $v['profile_name']),
                            'price'        => $gross,
                            'unused_qty'   => 0,
                        ];
                    }
                    $officeStockBatches[$bc]['unused_qty']++;
                }
            }

            if ($pkgFilter !== 'all' && (int) ($v['package_id'] ?? 0) !== (int) $pkgFilter) {
                continue;
            }
            if ($channelFilter !== 'all' && $ch !== $channelFilter) {
                continue;
            }
            if ($resFilter !== 'all' && (int) ($v['reseller_id'] ?? 0) !== (int) $resFilter) {
                continue;
            }
            if (!$this->matchesDateWindow($effDt, $period, $dateFrom, $dateTo)) {
                continue;
            }

            $isUpfrontOffice = ($grp === 'office') && !$isKasbon && in_array($ch, ['kantor_cash', 'kantor_transfer', 'kantor_qris', 'system_portal'], true);
            $isSoldOffice = ($grp === 'office') && ($isActivated || trim((string) ($v['sale_channel'] ?? '')) !== '' || $isKasbon);
            $isPaidOffice = $grp === 'office' && ($isUpfrontOffice || ($isSoldOffice && (!$isKasbon || $kasbonStatus === 'paid')));

            if ($grp === 'office' && $isSoldOffice) {
                if ($q !== '') {
                    $hay = strtolower(implode(' ', [
                        $v['code'] ?? '',
                        $v['batch_code'] ?? '',
                        $v['package_name'] ?? '',
                        $v['profile_name'] ?? '',
                        $v['buyer_name'] ?? '',
                        $v['buyer_phone'] ?? '',
                        $v['sold_by'] ?? '',
                        $v['comment'] ?? '',
                    ]));
                    if (!str_contains($hay, $q)) {
                        goto skip_tally_or_item;
                    }
                }
                if ($statusFilter === 'unpaid' && $isPaidOffice) {
                    goto skip_tally_or_item;
                }
                if ($statusFilter === 'sold' && !$isActivated) {
                    goto skip_tally_or_item;
                }
                if ($statusFilter === 'unused' && $rawSt !== 'unused') {
                    goto skip_tally_or_item;
                }

                $summary['office_qty_sold']++;
                $summary['total_qty_sold']++;
                $summary['office_gross'] += $gross;
                $summary['total_gross'] += $gross;
                $summary['total_net_isp'] += $gross;
                if ($isPaidOffice) {
                    $summary['office_cash_in'] += $gross;
                    $summary['total_cash_in'] += $gross;
                } else {
                    $summary['office_kasbon_unpaid'] += $gross;
                    $summary['total_unpaid'] += $gross;
                }
                if (substr($effDt, 0, 10) === $today) {
                    $summary['today_gross'] += $gross;
                    $summary['today_count']++;
                }

                $dKey = substr($effDt, 0, 10);
                if ($dKey !== '') {
                    if (!isset($dailyMap[$dKey])) {
                        $dailyMap[$dKey] = ['date' => $dKey, 'office_gross' => 0.0, 'reseller_gross' => 0.0, 'cash_in' => 0.0];
                    }
                    $dailyMap[$dKey]['office_gross'] += $gross;
                    if ($isPaidOffice) {
                        $dailyMap[$dKey]['cash_in'] += $gross;
                    }
                }

                $uKey = strtolower(trim((string) ($v['code'] ?? '')));
                $v['sale_group'] = 'office';
                $v['channel_key'] = $ch;
                $v['channel_label'] = $meta['label'];
                $v['is_paid'] = $isPaidOffice;
                $v['is_live_session'] = isset($openAcctMap[$uKey]);
                $v['eff_date'] = $effDt;
                $officeItems[] = $v;
            } elseif ($grp === 'reseller') {
                if ($q !== '') {
                    $hay = strtolower(implode(' ', [
                        $v['code'] ?? '',
                        $v['batch_code'] ?? '',
                        $v['reseller_name'] ?? '',
                        $v['reseller_code'] ?? '',
                        $v['package_name'] ?? '',
                        $v['profile_name'] ?? '',
                        $v['comment'] ?? '',
                    ]));
                    if (!str_contains($hay, $q)) {
                        goto skip_tally_or_item;
                    }
                }

                $bc = (string) ($v['batch_code'] ?? ('RSL-' . $v['id']));
                if (!isset($resellerBatches[$bc])) {
                    $bill = $billByBatch[$bc] ?? null;
                    $resellerBatches[$bc] = [
                        'batch_code'       => $bc,
                        'reseller_id'      => $v['reseller_id'] ? (int) $v['reseller_id'] : null,
                        'reseller_name'    => (string) ($v['reseller_name'] ?: 'Reseller'),
                        'reseller_code'    => (string) ($v['reseller_code'] ?? ''),
                        'reseller_phone'   => (string) ($v['reseller_phone'] ?? ($bill['eff_phone'] ?? '')),
                        'package_id'       => (int) ($v['package_id'] ?? 0),
                        'package_name'     => (string) ($v['package_name'] ?: ($v['profile_name'] ?: 'Hotspot')),
                        'profile_name'     => (string) ($v['profile_name'] ?? '-'),
                        'router_name'      => (string) ($v['router_name'] ?: 'Semua NAS'),
                        'pop_code'         => (string) ($v['pop_code'] ?: 'PUSAT'),
                        'channel_key'      => $ch,
                        'channel_label'    => $meta['label'],
                        'pay_method'       => $v['reseller_pay_method'] ?: 'saldo',
                        'sold_by'          => (string) ($v['sold_by'] ?: 'Admin / Mitra'),
                        'created_at'       => (string) ($v['created_at'] ?? ''),
                        'qty_total'        => 0,
                        'qty_sold'         => 0,
                        'qty_unused'       => 0,
                        'unit_price'       => $gross,
                        'commission_pct'   => $commPct,
                        'gross_total'      => 0.0,
                        'commission_total' => 0.0,
                        'net_total'        => 0.0,
                        'bill_id'          => $bill ? (int) $bill['id'] : null,
                        'bill_no'          => $bill ? (string) $bill['bill_no'] : null,
                        'bill_status'      => $bill ? (string) $bill['status'] : ($isKasbon ? $kasbonStatus : 'paid'),
                        'bill_paid'        => $bill ? (float) $bill['paid_amount'] : 0.0,
                        'bill_total'       => $bill ? (float) $bill['total_amount'] : 0.0,
                        'due_date'         => $bill ? (string) ($bill['due_date'] ?? '') : '',
                    ];
                }
                $resellerBatches[$bc]['qty_total']++;
                if ($isActivated) {
                    $resellerBatches[$bc]['qty_sold']++;
                } else {
                    $resellerBatches[$bc]['qty_unused']++;
                }
                $resellerBatches[$bc]['gross_total'] += $gross;
                $resellerBatches[$bc]['commission_total'] += $comm;
                $resellerBatches[$bc]['net_total'] += $netIsp;

                $summary['reseller_qty_total']++;
                if ($isActivated) {
                    $summary['reseller_qty_sold']++;
                }
                $summary['total_qty_sold']++;
                $summary['reseller_gross'] += $gross;
                $summary['reseller_commission'] += $comm;
                $summary['reseller_net'] += $netIsp;
                $summary['total_gross'] += $gross;
                $summary['total_commission'] += $comm;
                $summary['total_net_isp'] += $netIsp;

                if (substr($effDt, 0, 10) === $today) {
                    $summary['today_gross'] += $gross;
                    $summary['today_count']++;
                }

                $dKey = substr($effDt, 0, 10);
                if ($dKey !== '') {
                    if (!isset($dailyMap[$dKey])) {
                        $dailyMap[$dKey] = ['date' => $dKey, 'office_gross' => 0.0, 'reseller_gross' => 0.0, 'cash_in' => 0.0];
                    }
                    $dailyMap[$dKey]['reseller_gross'] += $gross;
                }
            }

            // Aggregate Package Scorecard across generated & sold vouchers
            $pfKey = (string) ($v['package_id'] ?? ($v['profile_name'] ?: 'pkg'));
            if (!isset($pkgScorecard[$pfKey])) {
                $vh = (int) ($v['validity_hours'] ?? 0);
                $durLbl = $vh >= 24 && ($vh % 24 === 0) ? ((int) ($vh / 24) . 'd') : ($vh > 0 ? ($vh . 'h') : ((string) ($v['session_duration'] ?? '')));
                $pkgScorecard[$pfKey] = [
                    'package_id'       => (int) ($v['package_id'] ?? 0),
                    'package_name'     => (string) ($v['package_name'] ?: ($v['profile_name'] ?: 'Paket Hotspot')),
                    'duration_label'   => $durLbl,
                    'qty_generated'    => 0,
                    'qty_sold'         => 0,
                    'qty_activated'    => 0,
                    'qty_stock'        => 0,
                    'qty_office_stock' => 0,
                    'office_qty'       => 0,
                    'reseller_qty'     => 0,
                    'gross_total'      => 0.0,
                    'omzet_terjual'    => 0.0,
                    'modal_isp'        => 0.0,
                    'setor_isp'        => 0.0,
                    'laba_reseller'    => 0.0,
                    'commission_total' => 0.0,
                    'net_total'        => 0.0,
                ];
            }
            $pkgScorecard[$pfKey]['qty_generated']++;
            if ($isActivated) {
                $pkgScorecard[$pfKey]['qty_activated']++;
            } elseif ($rawSt === 'unused') {
                $pkgScorecard[$pfKey]['qty_stock']++;
            }
            if (($grp === 'office' && $isSoldOffice) || $grp === 'reseller') {
                $pkgScorecard[$pfKey]['qty_sold']++;
                if ($grp === 'office') {
                    $pkgScorecard[$pfKey]['office_qty']++;
                } else {
                    $pkgScorecard[$pfKey]['reseller_qty']++;
                }
                $pkgScorecard[$pfKey]['gross_total'] += $gross;
                $pkgScorecard[$pfKey]['omzet_terjual'] += $gross;
                $pkgScorecard[$pfKey]['commission_total'] += $comm;
                $pkgScorecard[$pfKey]['laba_reseller'] += $comm;
                $pkgScorecard[$pfKey]['net_total'] += $netIsp;
                $pkgScorecard[$pfKey]['modal_isp'] += $netIsp;
                $pkgScorecard[$pfKey]['setor_isp'] += $netIsp;
            } elseif ($grp === 'office' && $rawSt === 'unused') {
                $pkgScorecard[$pfKey]['qty_office_stock']++;
            }

            skip_tally_or_item:
        }

        // Compute batch cash_in vs unpaid_debt accurately from linked bills or upfront method
        $filteredResellerBatches = [];
        foreach ($resellerBatches as $rb) {
            $isUpfront = in_array($rb['channel_key'], ['reseller_saldo', 'reseller_tunai'], true);
            if ($isUpfront) {
                $paidAmt = $rb['net_total'];
                $debtAmt = 0.0;
                $isPaidBatch = true;
            } elseif ($rb['bill_id']) {
                $paidAmt = min($rb['bill_total'], (float) $rb['bill_paid']);
                $debtAmt = max(0.0, round($rb['bill_total'] - $paidAmt, 2));
                $isPaidBatch = $debtAmt <= 0.01;
            } else {
                $isPaidBatch = $rb['bill_status'] === 'paid';
                $paidAmt = $isPaidBatch ? $rb['net_total'] : 0.0;
                $debtAmt = $isPaidBatch ? 0.0 : $rb['net_total'];
            }
            $rb['paid_amount'] = round($paidAmt, 2);
            $rb['remaining_debt'] = round($debtAmt, 2);
            $rb['is_paid'] = $isPaidBatch;
            $rb['sell_through_pct'] = $rb['qty_total'] > 0 ? round(($rb['qty_sold'] / $rb['qty_total']) * 100, 1) : 0.0;

            if ($statusFilter === 'unpaid' && $isPaidBatch) {
                continue;
            }
            if ($statusFilter === 'sold' && $rb['qty_sold'] === 0) {
                continue;
            }
            if ($statusFilter === 'unused' && $rb['qty_unused'] === 0) {
                continue;
            }

            $summary['reseller_batches']++;
            $summary['reseller_cash_in'] += $paidAmt;
            $summary['reseller_unpaid_debt'] += $debtAmt;
            if ($rb['channel_key'] === 'reseller_konsinyasi' && !$isPaidBatch && $debtAmt > 0.01) {
                $summary['konsinyasi_unpaid_amt'] += $debtAmt;
                $summary['konsinyasi_unpaid_qty'] += (int) ($rb['qty_sold'] ?? 0);
            }
            $summary['total_cash_in'] += $paidAmt;
            $summary['total_unpaid'] += $debtAmt;

            $dKey = substr((string) $rb['created_at'], 0, 10);
            if ($isUpfront && $dKey !== '' && isset($dailyMap[$dKey])) {
                $dailyMap[$dKey]['cash_in'] += $paidAmt;
            }

            $rKey = strtolower($rb['reseller_name'] . '|' . ($rb['reseller_id'] ?? 0));
            if (!isset($resellerScorecard[$rKey])) {
                $resellerScorecard[$rKey] = [
                    'reseller_id'      => $rb['reseller_id'],
                    'reseller_name'    => $rb['reseller_name'],
                    'reseller_code'    => $rb['reseller_code'],
                    'batches'          => 0,
                    'qty_total'        => 0,
                    'qty_sold'         => 0,
                    'gross_total'      => 0.0,
                    'commission_total' => 0.0,
                    'net_total'        => 0.0,
                    'paid_total'       => 0.0,
                    'debt_total'       => 0.0,
                ];
            }
            $resellerScorecard[$rKey]['batches']++;
            $resellerScorecard[$rKey]['qty_total'] += $rb['qty_total'];
            $resellerScorecard[$rKey]['qty_sold'] += $rb['qty_sold'];
            $resellerScorecard[$rKey]['gross_total'] += $rb['gross_total'];
            $resellerScorecard[$rKey]['commission_total'] += $rb['commission_total'];
            $resellerScorecard[$rKey]['net_total'] += $rb['net_total'];
            $resellerScorecard[$rKey]['paid_total'] += $paidAmt;
            $resellerScorecard[$rKey]['debt_total'] += $debtAmt;

            $filteredResellerBatches[] = $rb;
        }

        usort($filteredResellerBatches, static fn (array $a, array $b): int => strcmp((string) $b['created_at'], (string) $a['created_at']));

        $scorecardList = array_values($resellerScorecard);
        usort($scorecardList, static fn (array $a, array $b): int => $b['gross_total'] <=> $a['gross_total']);

        $pkgList = array_values($pkgScorecard);
        usort($pkgList, static fn (array $a, array $b): int => $b['gross_total'] <=> $a['gross_total']);

        ksort($dailyMap);
        $dailySeries = array_values(array_slice($dailyMap, -14));

        // Reference catalogs for POS forms
        $hotspotPackages = $this->db->query(
            "SELECT id, name, code, price, mikrotik_profile, session_duration, validity_days, validity_unit, reseller_margin, rate_limit_str, shared_users, is_unlimited_free
             FROM packages
             WHERE is_active = 1 AND COALESCE(is_free_customer_profile, 0) = 0
               AND COALESCE(is_unlimited_free, 0) = 0 AND price > 0
               AND (category = 'hotspot' OR access_type = 'hotspot' OR category = 'voucher')
             ORDER BY price ASC, id ASC"
        );
        if (empty($hotspotPackages)) {
            $hotspotPackages = $this->db->query('SELECT id, name, code, price, mikrotik_profile, session_duration, validity_days, validity_unit, reseller_margin, rate_limit_str, shared_users, is_unlimited_free FROM packages WHERE is_active = 1 AND COALESCE(is_unlimited_free, 0) = 0 AND price > 0 ORDER BY price ASC LIMIT 25');
        }
        $resellerCatalog = $this->db->query(
            "SELECT id, code, name, owner_name, phone, area, pop_id, agent_type, balance, credit_limit, voucher_discount_pct, voucher_payment_scheme, allowed_package_ids, status
             FROM resellers
             WHERE status = 'active' AND agent_type IN ('both', 'voucher')"
            . ($popScope ? ' AND pop_id = :pid' : '')
            . ' ORDER BY name ASC',
            $popScope ? [':pid' => $popScope] : []
        );
        foreach ($resellerCatalog as &$rcRow) {
            $rcRow['voucher_payment_scheme'] = (($rcRow['voucher_payment_scheme'] ?? 'flexible') === 'konsinyasi') ? 'konsinyasi' : 'flexible';
            $decPkgs = is_array($rcRow['allowed_package_ids'] ?? null)
                ? $rcRow['allowed_package_ids']
                : (json_decode((string) ($rcRow['allowed_package_ids'] ?? ''), true) ?: []);
            $rcRow['allowed_package_ids'] = array_values(array_unique(array_filter(array_map('intval', is_array($decPkgs) ? $decPkgs : []), static fn ($id) => $id > 0)));
        }
        unset($rcRow);
        $routers = $this->db->query(
            'SELECT id, name, host, pop_id FROM routers' . ($popScope ? ' WHERE pop_id = :pid' : '') . ' ORDER BY id ASC',
            $popScope ? [':pid' => $popScope] : []
        );

        $periods = array_keys($periodSet);
        rsort($periods);
        $packagesDropdown = [];
        foreach ($packageSet as $pid => $pname) {
            $packagesDropdown[] = ['id' => $pid, 'name' => $pname];
        }

        return [
            'tab'                 => $tab,
            'period'              => $period,
            'periods'             => $periods,
            'summary'             => array_map(static fn ($v) => is_float($v) ? round($v, 2) : $v, $summary),
            'office_items'        => array_slice($officeItems, 0, 350),
            'office_items_total'  => count($officeItems),
            'office_stock_batches'=> array_values($officeStockBatches),
            'reseller_batches'    => array_slice($filteredResellerBatches, 0, 250),
            'reseller_scorecard'  => $scorecardList,
            'package_scorecard'   => $pkgList,
            'daily_series'        => $dailySeries,
            'packages_dropdown'   => $packagesDropdown,
            'hotspot_packages'    => $hotspotPackages,
            'resellers'           => $resellerCatalog,
            'routers'             => $routers,
        ];
    }

    public function sellOfficeVoucher(array $in, array $actor, ?int $popScope = null): array
    {
        $stockMode = (($in['stock_mode'] ?? 'generate') === 'from_stock') ? 'from_stock' : 'generate';
        $channel = strtolower(trim((string) ($in['sale_channel'] ?? 'kantor_cash')));
        if (!in_array($channel, ['kantor_cash', 'kantor_transfer', 'kantor_qris', 'system_portal', 'kasbon_kantor'], true)) {
            $channel = 'kantor_cash';
        }
        $isKasbon = $channel === 'kasbon_kantor' ? 1 : 0;
        $kasbonStatus = $isKasbon ? 'unpaid' : 'none';
        $activateNow = !isset($in['activate_now']) || !empty($in['activate_now']);

        $buyerName = mb_substr(trim((string) ($in['buyer_name'] ?? '')), 0, 100);
        $buyerPhone = preg_replace('/\D+/', '', trim((string) ($in['buyer_phone'] ?? '')));
        if (str_starts_with($buyerPhone, '0')) {
            $buyerPhone = '62' . substr($buyerPhone, 1);
        }
        $sendWa = !empty($in['send_wa']) && $buyerPhone !== '';
        $soldBy = (string) ($actor['full_name'] ?? ($channel === 'system_portal' ? 'Hotspot System' : 'Kasir Kantor'));
        $now = date('Y-m-d H:i:s');

        $soldRows = [];
        $batchCode = '';
        $pkgName = 'Hotspot';
        $dnsName = 'wifi.vizbill.net';

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            if ($stockMode === 'from_stock') {
                $qty = max(1, min(100, (int) ($in['qty'] ?? 1)));
                $srcBatch = trim((string) ($in['source_batch_code'] ?? ''));
                $srcPkgId = (int) ($in['package_id'] ?? 0);

                $sql = "SELECT v.*, p.name AS pkg_name
                        FROM vouchers v
                        LEFT JOIN packages p ON p.id = v.package_id
                        LEFT JOIN routers r ON r.id = v.router_id
                        WHERE v.status = 'unused' AND COALESCE(v.reseller_name, '') = '' AND v.reseller_id IS NULL AND COALESCE(v.is_kasbon, 0) = 0";
                $params = [];
                if ($popScope) {
                    $sql .= ' AND (r.pop_id = :pid OR v.router_id IS NULL)';
                    $params[':pid'] = $popScope;
                }
                if ($srcBatch !== '') {
                    $sql .= ' AND v.batch_code = :bc';
                    $params[':bc'] = $srcBatch;
                } elseif ($srcPkgId > 0) {
                    $sql .= ' AND v.package_id = :pid';
                    $params[':pid'] = $srcPkgId;
                }
                $sql .= ' ORDER BY v.id ASC LIMIT ' . $qty;
                $candidates = $this->db->query($sql, $params);
                if (count($candidates) < $qty) {
                    throw new \RuntimeException('Stok voucher Siap Jual tidak mencukupi (tersedia ' . count($candidates) . ', diminta ' . $qty . '). Pilih mode Generate & Jual Baru.');
                }

                foreach ($candidates as $cv) {
                    $isUnl = !empty($cv['is_unlimited']) || strtolower((string) ($cv['session_duration'] ?? '')) === 'unlimited';
                    $sec = !empty($cv['validity_seconds']) ? (int) $cv['validity_seconds'] : (max(1, (int) ($cv['validity_hours'] ?? 24)) * 3600);
                    $exp = ($activateNow && !$isUnl) ? date('Y-m-d H:i:s', time() + $sec) : null;
                    $upd = [
                        'status'       => $activateNow ? 'active' : 'unused',
                        'used_at'      => $activateNow ? $now : null,
                        'expires_at'   => $exp,
                        'sale_channel' => $channel,
                        'sold_by'      => $soldBy,
                        'buyer_name'   => $buyerName,
                        'buyer_phone'  => $buyerPhone,
                        'is_kasbon'    => $isKasbon,
                        'kasbon_status'=> $kasbonStatus,
                    ];
                    $this->db->update('vouchers', $upd, 'id = :id', [':id' => (int) $cv['id']]);
                    if ($this->radius) {
                        $this->radius->syncVoucher(array_merge($cv, $upd));
                    }
                    $soldRows[] = [
                        'id'       => (int) $cv['id'],
                        'code'     => (string) $cv['code'],
                        'password' => (string) $cv['password'],
                        'price'    => (float) $cv['price'],
                        'user_mode'=> (string) ($cv['user_mode'] ?? 'same'),
                    ];
                    $batchCode = (string) $cv['batch_code'];
                    $pkgName = (string) ($cv['pkg_name'] ?: $cv['profile_name']);
                    $dnsName = (string) ($cv['dns_name'] ?: $dnsName);
                }
            } else {
                $pkgId = (int) ($in['package_id'] ?? 0);
                $pkg = $pkgId > 0 ? $this->db->queryOne('SELECT * FROM packages WHERE id = :id', [':id' => $pkgId]) : null;
                if (!$pkg) {
                    throw new \RuntimeException('Pilih Paket Hotspot terlebih dahulu.');
                }
                $qty = max(1, min(100, (int) ($in['qty'] ?? 1)));
                \App\Core\TenantContext::checkQuota($this->db, 'vouchers', $qty);
                $routerId = !empty($in['router_id']) ? (int) $in['router_id'] : null;
                $unitPrice = isset($in['price']) && $in['price'] !== '' ? max(0.0, (float) $in['price']) : (float) ($pkg['price'] ?? 0);
                if ($unitPrice <= 0) {
                    throw new \RuntimeException('Harga jual voucher POS Kantor/System harus lebih dari Rp 0.');
                }
                $userMode = (($in['user_mode'] ?? 'same') === 'separate') ? 'separate' : 'same';
                $codeLen = max(4, min(10, (int) ($in['code_length'] ?? 6)));
                $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim((string) ($in['prefix'] ?? ($channel === 'system_portal' ? 'SYS' : 'KTR')))));
                $prefix = substr($prefix, 0, 6);
                $customCode = $qty === 1 ? trim((string) ($in['custom_code'] ?? '')) : '';
                if ($customCode !== '') {
                    if (!preg_match('/^[a-zA-Z0-9._@-]{3,40}$/', $customCode)) {
                        throw new \RuntimeException('Kode voucher harus 3-40 karakter tanpa spasi.');
                    }
                    if ($this->db->queryOne('SELECT id FROM vouchers WHERE LOWER(code) = LOWER(:c)', [':c' => $customCode])) {
                        throw new \RuntimeException("Kode '{$customCode}' sudah terdaftar.");
                    }
                }

                $valNum = max(1, (int) ($pkg['validity_days'] ?? 1));
                $defHours = (($pkg['validity_unit'] ?? 'days') === 'hours') ? $valNum : ($valNum * 24);
                $sessDur = (string) ($pkg['session_duration'] ?? '');
                $parsedSec = $sessDur !== '' ? RadiusService::parseMikrotikDurationToSeconds($sessDur) : null;
                $valSec = ($parsedSec && $parsedSec > 0) ? $parsedSec : ($defHours * 3600);
                $hours = max(1, (int) ceil($valSec / 3600));
                $profile = trim((string) ($pkg['mikrotik_profile'] ?? 'PROF-HS-24H')) ?: 'PROF-HS-24H';
                $pkgName = (string) $pkg['name'];

                $ispRow = $this->db->queryOne("SELECT setting_value FROM settings WHERE setting_key = 'isp_name'");
                $ispSlug = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string) ($ispRow['setting_value'] ?? 'vizbill'))) ?: 'vizbill';
                $dnsName = "wifi.{$ispSlug}.net";

                $batchCode = ($channel === 'system_portal' ? 'SYS-' : 'POS-') . date('Ymd-His') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 3));
                $charset = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
                $genRand = static function (string $set, int $len): string {
                    $out = '';
                    $max = strlen($set) - 1;
                    for ($k = 0; $k < $len; $k++) {
                        $out .= $set[random_int(0, $max)];
                    }
                    return $out;
                };

                for ($i = 0; $i < $qty; $i++) {
                    if ($customCode !== '' && $i === 0) {
                        $code = $customCode;
                    } else {
                        $code = '';
                        for ($t = 0; $t < 15; $t++) {
                            $cand = $prefix . $genRand($charset, $codeLen);
                            if (!$this->db->queryOne('SELECT id FROM vouchers WHERE LOWER(code) = LOWER(:c)', [':c' => $cand])) {
                                $code = $cand;
                                break;
                            }
                        }
                        if ($code === '') {
                            $code = $prefix . strtoupper(bin2hex(random_bytes(4)));
                        }
                    }
                    $pass = $userMode === 'separate' ? $genRand($charset, max(4, min(8, $codeLen))) : $code;
                    $exp = $activateNow ? date('Y-m-d H:i:s', time() + $valSec) : null;
                    $vData = [
                        'batch_code'       => $batchCode,
                        'code'             => $code,
                        'password'         => $pass,
                        'package_id'       => (int) $pkg['id'],
                        'router_id'        => $routerId,
                        'profile_name'     => $profile,
                        'price'            => $unitPrice,
                        'validity_hours'   => $hours,
                        'validity_seconds' => $valSec,
                        'session_duration' => $sessDur,
                        'rate_limit_str'   => (string) ($pkg['rate_limit_str'] ?? ''),
                        'is_unlimited'     => 0,
                        'is_kasbon'        => $isKasbon,
                        'kasbon_status'    => $kasbonStatus,
                        'shared_users'     => max(1, (int) ($pkg['shared_users'] ?? 1)),
                        'user_mode'        => $userMode,
                        'dns_name'         => $dnsName,
                        'sale_channel'     => $channel,
                        'sold_by'          => $soldBy,
                        'buyer_name'       => $buyerName,
                        'buyer_phone'      => $buyerPhone,
                        'comment'          => mb_substr(trim((string) ($in['notes'] ?? ($buyerName ? "Pembeli: {$buyerName}" : 'Penjualan POS Kantor'))), 0, 160),
                        'status'           => $activateNow ? 'active' : 'unused',
                        'used_at'          => $activateNow ? $now : null,
                        'expires_at'       => $exp,
                        'created_at'       => $now,
                    ];
                    $vid = (int) $this->db->insert('vouchers', $vData);
                    if ($this->radius) {
                        $this->radius->syncVoucher($vData);
                    }
                    $soldRows[] = [
                        'id'       => $vid,
                        'code'     => $code,
                        'password' => $pass,
                        'price'    => $unitPrice,
                        'user_mode'=> $userMode,
                    ];
                }
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $totalAmt = round(array_sum(array_column($soldRows, 'price')), 2);
        $waSent = false;
        if ($sendWa && !empty($soldRows)) {
            $lines = [];
            foreach (array_slice($soldRows, 0, 15) as $idx => $sr) {
                $n = $idx + 1;
                $lines[] = $sr['user_mode'] === 'separate'
                    ? "{$n}. User: `{$sr['code']}` | Pass: `{$sr['password']}`"
                    : "{$n}. Kode: *{$sr['code']}*";
            }
            $greet = $buyerName !== '' ? "Halo *{$buyerName}*,\n\n" : "Halo,\n\n";
            $msg = "{$greet}Terima kasih! Berikut voucher WiFi *{$pkgName}* (" . count($soldRows) . "x • Total Rp " . number_format($totalAmt, 0, ',', '.') . "):\n\n"
                . implode("\n", $lines)
                . "\n\nLogin Hotspot: http://{$dnsName}";
            $this->notifier->sendWhatsApp(null, $buyerName ?: 'Pembeli Voucher', $buyerPhone, $msg, 'VOUCHER_POS_SALE');
            $waSent = true;
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'VOUCHER_POS_OFFICE_SALE',
            "Penjualan POS [{$channel}] {$batchCode}: " . count($soldRows) . "x {$pkgName} (Rp " . number_format($totalAmt, 0, ',', '.') . ')',
            'voucher',
            $soldRows[0]['id'] ?? null
        );

        return [
            'batch_code'  => $batchCode,
            'channel'     => $channel,
            'count'       => count($soldRows),
            'total_amount'=> $totalAmt,
            'vouchers'    => $soldRows,
            'wa_sent'     => $waSent,
            'print_url'   => 'print.php?type=vouchers&batch=' . urlencode($batchCode),
        ];
    }

    public function sellToReseller(array $in, array $actor, ?int $popScope = null): array
    {
        $resellerId = (int) ($in['reseller_id'] ?? 0);
        if ($resellerId <= 0) {
            throw new \RuntimeException('Pilih Mitra Reseller terlebih dahulu.');
        }
        $ag = $this->db->queryOne('SELECT * FROM resellers WHERE id = :id', [':id' => $resellerId]);
        if (!$ag) {
            throw new \RuntimeException('Mitra Reseller tidak ditemukan.');
        }
        if ($ag['status'] !== 'active') {
            throw new \RuntimeException("Mitra {$ag['name']} berstatus SUSPENDED.");
        }
        if ($popScope && !empty($ag['pop_id']) && (int) $ag['pop_id'] !== $popScope) {
            throw new \RuntimeException("Mitra {$ag['name']} berada di POP berbeda dari akses admin Anda.");
        }
        if (!in_array($ag['agent_type'], ['both', 'voucher'], true)) {
            throw new \RuntimeException("Mitra {$ag['name']} hanya Loket Biller dan tidak dapat order voucher.");
        }

        $pkgId = (int) ($in['package_id'] ?? 0);
        $pkg = $pkgId > 0 ? $this->db->queryOne('SELECT * FROM packages WHERE id = :id', [':id' => $pkgId]) : null;
        if (!$pkg) {
            throw new \RuntimeException('Pilih Paket Hotspot terlebih dahulu.');
        }
        $qty = max(1, min(500, (int) ($in['qty'] ?? 12)));
        $payMethod = strtolower(trim((string) ($in['pay_method'] ?? 'saldo')));
        if (!in_array($payMethod, ['saldo', 'tunai', 'kasbon', 'konsinyasi'], true)) {
            throw new \RuntimeException("Metode bayar reseller harus 'saldo', 'tunai', 'kasbon', atau 'konsinyasi'.");
        }
        if (($ag['voucher_payment_scheme'] ?? 'flexible') === 'konsinyasi' && $payMethod !== 'konsinyasi') {
            throw new \RuntimeException("Mitra {$ag['name']} menggunakan skema Wajib Konsinyasi — metode bayar harus Konsinyasi.");
        }
        $agAllowed = json_decode((string) ($ag['allowed_package_ids'] ?? ''), true);
        if (is_array($agAllowed) && !empty($agAllowed) && !in_array((int) $pkg['id'], array_map('intval', $agAllowed), true)) {
            throw new \RuntimeException("Mitra {$ag['name']} tidak memiliki hak akses untuk profil paket '{$pkg['name']}'.");
        }

        $unitPrice = isset($in['price']) && $in['price'] !== '' ? max(0.0, (float) $in['price']) : (float) ($pkg['price'] ?? 0);
        if ($unitPrice <= 0) {
            throw new \RuntimeException('Harga jual voucher harus lebih dari Rp 0.');
        }

        if (isset($in['discount_pct']) && $in['discount_pct'] !== '') {
            $commPct = max(0.0, min(60.0, (float) $in['discount_pct']));
        } elseif ((float) ($pkg['reseller_margin'] ?? 0) > 0) {
            $commPct = min(60.0, round(min($unitPrice, (float) $pkg['reseller_margin']) / $unitPrice * 100, 2));
        } else {
            $commPct = max(0.0, min(60.0, (float) ($ag['voucher_discount_pct'] ?? 0)));
        }

        $grossTotal = round($unitPrice * $qty, 2);
        $commTotal = round($grossTotal * ($commPct / 100), 2);
        $netModal = max(0.0, round($grossTotal - $commTotal, 2));

        $balBefore = (float) ($ag['balance'] ?? 0);
        $credLimit = (float) ($ag['credit_limit'] ?? 0);
        $availFunds = round($balBefore + $credLimit, 2);
        if ($payMethod === 'saldo' && $netModal > $availFunds + 0.01) {
            $short = round($netModal - $availFunds);
            throw new \RuntimeException("Saldo {$ag['name']} tidak mencukupi (kurang Rp " . number_format($short, 0, ',', '.') . '). Pilih Tunai, Kasbon, atau Konsinyasi.');
        }

        $routerId = !empty($in['router_id']) ? (int) $in['router_id'] : null;
        $userMode = (($in['user_mode'] ?? 'same') === 'separate') ? 'separate' : 'same';
        $codeLen = max(4, min(10, (int) ($in['code_length'] ?? 6)));
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim((string) ($in['prefix'] ?? 'RSL'))));
        $prefix = substr($prefix, 0, 6);

        $valNum = max(1, (int) ($pkg['validity_days'] ?? 1));
        $defHours = (($pkg['validity_unit'] ?? 'days') === 'hours') ? $valNum : ($valNum * 24);
        $sessDur = (string) ($pkg['session_duration'] ?? '');
        $parsedSec = $sessDur !== '' ? RadiusService::parseMikrotikDurationToSeconds($sessDur) : null;
        $valSec = ($parsedSec && $parsedSec > 0) ? $parsedSec : ($defHours * 3600);
        $hours = max(1, (int) ceil($valSec / 3600));
        $profile = trim((string) ($pkg['mikrotik_profile'] ?? 'PROF-HS-24H')) ?: 'PROF-HS-24H';

        $ispRow = $this->db->queryOne("SELECT setting_value FROM settings WHERE setting_key = 'isp_name'");
        $ispSlug = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string) ($ispRow['setting_value'] ?? 'vizbill'))) ?: 'vizbill';
        $dnsName = "wifi.{$ispSlug}.net";

        $now = date('Y-m-d H:i:s');
        $batchCode = 'RSL-' . date('Ymd-His') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 3));
        $isKasbon = in_array($payMethod, ['kasbon', 'konsinyasi'], true) ? 1 : 0;
        $kasbonStatus = $isKasbon ? 'unpaid' : 'none';
        $saleChannel = 'reseller_' . $payMethod;
        $soldBy = (string) ($actor['full_name'] ?? 'Admin');

        $dueDateStr = date('Y-m-d', strtotime('+2 days'));
        if (!empty($in['due_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $in['due_date'])) {
            $dueDateStr = (string) $in['due_date'];
        }

        $charset = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $genRand = static function (string $set, int $len): string {
            $out = '';
            $max = strlen($set) - 1;
            for ($k = 0; $k < $len; $k++) {
                $out .= $set[random_int(0, $max)];
            }
            return $out;
        };

        $pdo = $this->db->pdo();
        \App\Core\TenantContext::checkQuota($this->db, 'vouchers', $qty);
        $pdo->beginTransaction();
        $codes = [];
        try {
            for ($i = 0; $i < $qty; $i++) {
                $code = '';
                for ($t = 0; $t < 15; $t++) {
                    $cand = $prefix . $genRand($charset, $codeLen);
                    if (!$this->db->queryOne('SELECT id FROM vouchers WHERE LOWER(code) = LOWER(:c)', [':c' => $cand])) {
                        $code = $cand;
                        break;
                    }
                }
                if ($code === '') {
                    $code = $prefix . strtoupper(bin2hex(random_bytes(4)));
                }
                $pass = $userMode === 'separate' ? $genRand($charset, max(4, min(8, $codeLen))) : $code;
                $vData = [
                    'batch_code'              => $batchCode,
                    'code'                    => $code,
                    'password'                => $pass,
                    'package_id'              => (int) $pkg['id'],
                    'router_id'               => $routerId,
                    'profile_name'            => $profile,
                    'price'                   => $unitPrice,
                    'validity_hours'          => $hours,
                    'validity_seconds'        => $valSec,
                    'session_duration'        => $sessDur,
                    'rate_limit_str'          => (string) ($pkg['rate_limit_str'] ?? ''),
                    'is_unlimited'            => 0,
                    'is_kasbon'               => $isKasbon,
                    'kasbon_status'           => $kasbonStatus,
                    'shared_users'            => max(1, (int) ($pkg['shared_users'] ?? 1)),
                    'user_mode'               => $userMode,
                    'reseller_id'             => $resellerId,
                    'reseller_name'           => (string) $ag['name'],
                    'reseller_pay_method'     => $payMethod,
                    'reseller_commission_pct' => $commPct,
                    'dns_name'                => $dnsName,
                    'sale_channel'            => $saleChannel,
                    'sold_by'                 => $soldBy,
                    'comment'                 => mb_substr(trim((string) ($in['notes'] ?? "Order Mitra {$ag['code']}")), 0, 160),
                    'status'                  => 'unused',
                    'created_at'              => $now,
                ];
                $this->db->insert('vouchers', $vData);
                if ($this->radius) {
                    $this->radius->syncVoucher($vData);
                }
                $codes[] = ['code' => $code, 'password' => $pass];
            }

            $balAfter = $payMethod === 'saldo' ? round($balBefore - $netModal, 2) : $balBefore;
            $commBalAfter = round(((float) ($ag['commission_balance'] ?? 0)) + $commTotal, 2);
            $this->db->update('resellers', [
                'balance'            => $balAfter,
                'commission_balance' => $commBalAfter,
                'last_tx_at'         => $now,
                'updated_at'         => $now,
            ], 'id = :id', [':id' => $resellerId]);

            $payLblMap = [
                'saldo'      => 'Saldo Deposit Mitra',
                'tunai'      => 'Tunai Kasir',
                'kasbon'     => 'Kasbon Reseller',
                'konsinyasi' => 'Konsinyasi Titip Jual',
            ];
            $txNo = 'RTX-' . date('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
            $this->db->insert('reseller_transactions', [
                'tx_no'             => $txNo,
                'reseller_id'       => $resellerId,
                'pop_id'            => (int) ($ag['pop_id'] ?? ($popScope ?: 1)),
                'tx_type'           => 'voucher_purchase',
                'direction'         => $payMethod === 'saldo' ? 'debit' : 'credit_note',
                'gross_amount'      => $grossTotal,
                'commission_amount' => $commTotal,
                'net_amount'        => $netModal,
                'balance_before'    => $balBefore,
                'balance_after'     => $balAfter,
                'reference_type'    => 'voucher_batch',
                'reference_code'    => $batchCode,
                'payment_method'    => $payLblMap[$payMethod] ?? 'Saldo Deposit Mitra',
                'status'            => $isKasbon ? 'unpaid' : 'completed',
                'notes'             => "Order {$qty}x {$pkg['name']} ({$payLblMap[$payMethod]})",
                'created_by'        => $soldBy,
                'created_at'        => $now,
            ]);

            $billNo = null;
            if ($isKasbon && $netModal > 0) {
                $ym = date('Ym');
                $billNo = 'INV-' . $ym . '-' . random_int(1000, 9999);
                while ($this->db->queryOne('SELECT id FROM reseller_bills WHERE bill_no = :n', [':n' => $billNo])) {
                    $billNo = 'INV-' . $ym . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
                }
                $this->db->insert('reseller_bills', [
                    'bill_no'        => $billNo,
                    'reseller_id'    => $resellerId,
                    'reseller_name'  => (string) $ag['name'],
                    'reseller_phone' => (string) ($ag['phone'] ?? ''),
                    'collector_name' => $soldBy,
                    'area'           => (string) ($ag['area'] ?? ''),
                    'pop_id'         => (int) ($ag['pop_id'] ?? ($popScope ?: 1)),
                    'bill_type'      => $payMethod === 'konsinyasi' ? 'konsinyasi' : 'kasbon',
                    'batch_code'     => $batchCode,
                    'voucher_count'  => $qty,
                    'package_name'   => (string) $pkg['name'],
                    'total_amount'   => $netModal,
                    'paid_amount'    => 0,
                    'order_date'     => substr($now, 0, 10),
                    'due_date'       => $dueDateStr,
                    'status'         => 'unpaid',
                    'notes'          => trim((string) ($in['notes'] ?? "Order {$qty}x {$pkg['name']} ({$payMethod})")),
                    'created_by'     => $soldBy,
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ]);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        if (!empty($in['send_wa']) && !empty($ag['phone'])) {
            $msg = "Halo Mitra *{$ag['name']}*,\n\nPesanan Batch Voucher *{$batchCode}* ({$qty} lbr • *{$pkg['name']}*) siap dijual:\n"
                . "• Total Nilai Jual: Rp " . number_format($grossTotal, 0, ',', '.') . "\n"
                . "• Komisi Mitra ({$commPct}%): Rp " . number_format($commTotal, 0, ',', '.') . "\n"
                . "• Modal Net ISP: *Rp " . number_format($netModal, 0, ',', '.') . "* ({$payMethod})\n"
                . "Portal Login WiFi: http://{$dnsName}";
            $this->notifier->sendWhatsApp(null, (string) $ag['name'], (string) $ag['phone'], $msg, 'RESELLER_VOUCHER_ORDER');
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'VOUCHER_POS_RESELLER_SALE',
            "Penjualan ke Reseller {$ag['name']} ({$batchCode}): {$qty}x {$pkg['name']} • Net Rp " . number_format($netModal, 0, ',', '.') . " [{$payMethod}]",
            'reseller',
            $resellerId
        );

        return [
            'batch_code'       => $batchCode,
            'bill_no'          => $billNo,
            'reseller_name'    => (string) $ag['name'],
            'pay_method'       => $payMethod,
            'count'            => $qty,
            'gross_total'      => $grossTotal,
            'commission_total' => $commTotal,
            'net_total'        => $netModal,
            'sample_codes'     => array_slice($codes, 0, 10),
            'print_url'        => 'print.php?type=vouchers&batch=' . urlencode($batchCode),
        ];
    }

    public function markVoucherSoldOrPaid(int $voucherId, array $in, array $actor): array
    {
        $v = $this->db->queryOne('SELECT * FROM vouchers WHERE id = :id', [':id' => $voucherId]);
        if (!$v) {
            throw new \RuntimeException('Voucher tidak ditemukan.');
        }
        $now = date('Y-m-d H:i:s');
        $upd = ['sold_by' => (string) ($actor['full_name'] ?? 'Kasir Kantor')];
        if (!empty($in['sale_channel']) && in_array($in['sale_channel'], ['kantor_cash', 'kantor_transfer', 'kantor_qris', 'system_portal'], true)) {
            $upd['sale_channel'] = (string) $in['sale_channel'];
        } elseif (empty($v['sale_channel'])) {
            $upd['sale_channel'] = 'kantor_cash';
        }
        if (array_key_exists('buyer_name', $in) && trim((string) $in['buyer_name']) !== '') {
            $upd['buyer_name'] = mb_substr(trim((string) $in['buyer_name']), 0, 100);
        }
        if (array_key_exists('buyer_phone', $in) && trim((string) $in['buyer_phone']) !== '') {
            $bp = preg_replace('/\D+/', '', trim((string) $in['buyer_phone']));
            $upd['buyer_phone'] = str_starts_with($bp, '0') ? ('62' . substr($bp, 1)) : $bp;
        }
        if ($v['status'] === 'unused') {
            $isUnl = !empty($v['is_unlimited']) || strtolower((string) ($v['session_duration'] ?? '')) === 'unlimited';
            $sec = !empty($v['validity_seconds']) ? (int) $v['validity_seconds'] : (max(1, (int) ($v['validity_hours'] ?? 24)) * 3600);
            $upd['status'] = 'active';
            $upd['used_at'] = $now;
            $upd['expires_at'] = $isUnl ? null : date('Y-m-d H:i:s', time() + $sec);
        }
        if ((int) ($v['is_kasbon'] ?? 0) === 1 && ($v['kasbon_status'] ?? 'unpaid') !== 'paid') {
            $upd['is_kasbon'] = 1;
            $upd['kasbon_status'] = 'paid';
            $upd['kasbon_paid_at'] = $now;
        }
        $this->db->update('vouchers', $upd, 'id = :id', [':id' => $voucherId]);
        if ($this->radius) {
            $fresh = $this->db->queryOne('SELECT * FROM vouchers WHERE id = :id', [':id' => $voucherId]);
            if ($fresh) {
                $this->radius->syncVoucher($fresh);
            }
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'VOUCHER_SALE_CONFIRM',
            "Konfirmasi penjualan/lunas voucher {$v['code']} ({$upd['sale_channel']})",
            'voucher',
            $voucherId
        );

        return ['id' => $voucherId, 'code' => $v['code'], 'channel' => $upd['sale_channel']];
    }

    public function voidOfficeSale(int $voucherId, string $reason, array $actor): array
    {
        $v = $this->db->queryOne('SELECT * FROM vouchers WHERE id = :id', [':id' => $voucherId]);
        if (!$v) {
            throw new \RuntimeException('Voucher tidak ditemukan.');
        }
        if ($this->isRealReseller($v)) {
            throw new \RuntimeException('Voucher reseller tidak dapat diretur melalui Retur Kasir Kantor. Kelola melalui Penagihan Reseller.');
        }
        $rawStatus = strtolower(trim((string) ($v['status'] ?? 'unused')));
        if (in_array($rawStatus, ['used', 'expired'], true)) {
            throw new \RuntimeException("Voucher {$v['code']} berstatus '{$rawStatus}' dan tidak dapat dikembalikan ke stok Siap Jual.");
        }
        if ($rawStatus === 'unused' && trim((string) ($v['sale_channel'] ?? '')) === '' && (int) ($v['is_kasbon'] ?? 0) === 0) {
            throw new \RuntimeException("Voucher {$v['code']} sudah berstatus Siap Jual di stok.");
        }
        $acctHit = $this->db->queryOne('SELECT radacctid FROM radacct WHERE LOWER(username) = LOWER(:u) LIMIT 1', [':u' => $v['code']]);
        if ($acctHit) {
            throw new \RuntimeException("Voucher {$v['code']} sudah pernah digunakan login di jaringan (radacct) dan tidak bisa dikembalikan ke stok.");
        }

        $cleanReason = mb_substr(trim($reason) ?: 'Retur / Batal Penjualan Kasir', 0, 120);
        $this->db->update('vouchers', [
            'status'       => 'unused',
            'used_at'      => null,
            'expires_at'   => null,
            'sale_channel' => '',
            'sold_by'      => '',
            'buyer_name'   => '',
            'buyer_phone'  => '',
            'is_kasbon'    => 0,
            'kasbon_status'=> 'none',
            'comment'      => trim(($v['comment'] ? $v['comment'] . ' | ' : '') . "Retur: {$cleanReason}"),
        ], 'id = :id', [':id' => $voucherId]);

        if ($this->radius) {
            $fresh = $this->db->queryOne('SELECT * FROM vouchers WHERE id = :id', [':id' => $voucherId]);
            if ($fresh) {
                $this->radius->syncVoucher($fresh);
            }
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'VOUCHER_SALE_VOID',
            "Retur/Batalkan penjualan voucher {$v['code']} ke stok Siap Jual — Alasan: {$cleanReason}",
            'voucher',
            $voucherId
        );

        return ['id' => $voucherId, 'code' => $v['code']];
    }

    public function sendVoucherWhatsapp(int $voucherId, string $phone, array $actor): array
    {
        $v = $this->db->queryOne(
            'SELECT v.*, p.name AS pkg_name FROM vouchers v LEFT JOIN packages p ON p.id = v.package_id WHERE v.id = :id',
            [':id' => $voucherId]
        );
        if (!$v) {
            throw new \RuntimeException('Voucher tidak ditemukan.');
        }
        $cleanPhone = preg_replace('/\D+/', '', trim($phone ?: (string) ($v['buyer_phone'] ?? '')));
        if (str_starts_with($cleanPhone, '0')) {
            $cleanPhone = '62' . substr($cleanPhone, 1);
        }
        if (strlen($cleanPhone) < 8) {
            throw new \RuntimeException('Nomor WhatsApp penerima tidak valid.');
        }
        $this->db->update('vouchers', ['buyer_phone' => $cleanPhone], 'id = :id', [':id' => $voucherId]);

        $cred = ($v['user_mode'] ?? 'same') === 'separate' && $v['password'] !== $v['code']
            ? "Username: *{$v['code']}*\nPassword: *{$v['password']}*"
            : "Kode Voucher: *{$v['code']}*";
        $dns = (string) ($v['dns_name'] ?: 'wifi.vizbill.net');
        $pkg = (string) ($v['pkg_name'] ?: $v['profile_name']);
        $msg = "Halo,\n\nBerikut kredensial WiFi Hotspot *{$pkg}*:\n\n{$cred}\nHarga: Rp " . number_format((float) $v['price'], 0, ',', '.') . "\nLogin Portal: http://{$dns}\n\nTerima kasih!";
        $this->notifier->sendWhatsApp(null, (string) ($v['buyer_name'] ?: 'Pembeli Hotspot'), $cleanPhone, $msg, 'VOUCHER_SALE_WA');

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'VOUCHER_SALE_WA',
            "Mengirim kredensial voucher {$v['code']} ke WA {$cleanPhone}",
            'voucher',
            $voucherId
        );

        return ['id' => $voucherId, 'code' => $v['code'], 'phone' => $cleanPhone];
    }

    public function getBatchDetail(string $batchCode): array
    {
        $bc = trim($batchCode);
        if ($bc === '') {
            throw new \RuntimeException('Kode batch wajib diisi.');
        }
        $rows = $this->db->query(
            "SELECT v.*, p.name AS package_name
             FROM vouchers v
             LEFT JOIN packages p ON p.id = v.package_id
             WHERE v.batch_code = :bc
             ORDER BY v.id ASC",
            [':bc' => $bc]
        );
        if (empty($rows)) {
            throw new \RuntimeException("Batch {$bc} tidak ditemukan.");
        }
        $bill = $this->db->queryOne("SELECT * FROM reseller_bills WHERE batch_code = :bc AND status != 'void' LIMIT 1", [':bc' => $bc]);
        return ['batch_code' => $bc, 'vouchers' => $rows, 'bill' => $bill];
    }

    public function exportCsv(?int $popScope = null, array $filters = []): string
    {
        $data = $this->getOverview($popScope, $filters);
        $tab = $data['tab'];
        $fh = fopen('php://temp', 'r+');
        fprintf($fh, chr(0xEF) . chr(0xBB) . chr(0xBF));

        if ($tab === 'reseller') {
            fputcsv($fh, ['Tanggal', 'Batch', 'Reseller', 'Paket', 'Channel', 'Qty Total', 'Terjual', 'Harga Jual', 'Komisi', 'Net Tagihan', 'Terbayar', 'Sisa Piutang', 'Status']);
            foreach ($data['reseller_batches'] as $r) {
                fputcsv($fh, [
                    $r['created_at'],
                    $r['batch_code'],
                    $r['reseller_name'],
                    $r['package_name'],
                    $r['channel_label'],
                    $r['qty_total'],
                    $r['qty_sold'],
                    $r['gross_total'],
                    $r['commission_total'],
                    $r['net_total'],
                    $r['paid_amount'],
                    $r['remaining_debt'],
                    $r['is_paid'] ? 'Lunas' : 'Belum Lunas',
                ]);
            }
        } else {
            fputcsv($fh, ['Tanggal', 'Kode Voucher', 'Batch', 'Paket', 'Channel', 'Kasir/System', 'Pembeli', 'Harga', 'Status Voucher', 'Pembayaran']);
            foreach ($data['office_items'] as $v) {
                fputcsv($fh, [
                    $v['eff_date'],
                    $v['code'],
                    $v['batch_code'],
                    $v['package_name'] ?: $v['profile_name'],
                    $v['channel_label'],
                    $v['sold_by'] ?: 'System',
                    trim(($v['buyer_name'] ?? '') . ($v['buyer_phone'] ? ' (' . $v['buyer_phone'] . ')' : '')),
                    $v['price'],
                    $v['status'],
                    $v['is_paid'] ? 'Lunas' : 'Kasbon Belum Lunas',
                ]);
            }
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);
        return (string) $csv;
    }
}
