<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;
use App\Services\BandwidthHelper;
use App\Services\BillingService;
use App\Services\BrandingService;
use App\Services\NotificationService;
use App\Services\SystemGuideService;
use App\Services\VoucherFinanceService;
use App\Services\VoucherMonitorService;
use App\Services\VoucherSalesService;

class OperationsController
{
    private Database $db;
    private Auth $auth;
    private NotificationService $notifier;
    private BillingService $billing;
    private BrandingService $branding;
    private VoucherFinanceService $voucherFinance;
    private VoucherMonitorService $voucherMonitor;
    private VoucherSalesService $voucherSales;

    public function __construct(
        Database $db,
        Auth $auth,
        NotificationService $notifier,
        BillingService $billing,
        ?BrandingService $branding = null,
        ?VoucherFinanceService $voucherFinance = null,
        ?VoucherMonitorService $voucherMonitor = null,
        ?VoucherSalesService $voucherSales = null
    ) {
        $this->db = $db;
        $this->auth = $auth;
        $this->notifier = $notifier;
        $this->billing = $billing;
        $this->branding = $branding ?? new BrandingService($db);
        $this->voucherFinance = $voucherFinance ?? new VoucherFinanceService($db, $auth);
        $this->voucherMonitor = $voucherMonitor ?? new VoucherMonitorService($db, $auth);
        $this->voucherSales = $voucherSales ?? new VoucherSalesService($db, $auth, $notifier);
    }

    // --- HOTSPOT VOUCHERS (SMART ENGINE) ---
    public function listVouchers(?int $popId = null): never
    {
        // Keep status synchronized with expires_at so Data Voucher matches Monitor & Expired tabs
        $nowExp = date('Y-m-d H:i:s');
        $this->db->execute(
            "UPDATE vouchers SET status = 'expired'
             WHERE status IN ('active', 'used')
               AND COALESCE(is_unlimited, 0) = 0
               AND expires_at IS NOT NULL AND expires_at != '' AND expires_at <= :now",
            [':now' => $nowExp]
        );

        $batch = trim((string) ($_GET['batch'] ?? ''));
        $status = trim((string) ($_GET['status'] ?? ''));
        $reseller = trim((string) ($_GET['reseller'] ?? ''));
        $channel = strtolower(trim((string) ($_GET['channel'] ?? 'all')));
        $packageId = trim((string) ($_GET['package_id'] ?? 'all'));
        $freeOnly = !empty($_GET['free_only']);
        $q = trim((string) ($_GET['q'] ?? ''));

        $where = ['1=1'];
        $params = [];
        if ($popId) {
            $where[] = '(r.pop_id = :pid OR v.router_id IS NULL)';
            $params[':pid'] = $popId;
        }
        if ($batch !== '' && $batch !== 'all') {
            $where[] = 'v.batch_code = :batch';
            $params[':batch'] = $batch;
        }
        if ($packageId !== '' && $packageId !== 'all') {
            $where[] = 'v.package_id = :pkgid';
            $params[':pkgid'] = (int) $packageId;
        }
        if ($freeOnly) {
            $where[] = '(v.price <= 0 OR COALESCE(v.is_unlimited, 0) = 1)';
        }
        if ($status !== '' && $status !== 'all') {
            if ($status === 'in_use') {
                $where[] = "v.status IN ('active', 'used')";
            } elseif ($status === 'live_online' || $status === 'online') {
                $where[] = "(v.status NOT IN ('expired', 'blocked', 'disabled') AND (v.status = 'active' OR EXISTS (SELECT 1 FROM radacct oa WHERE LOWER(oa.username) = LOWER(v.code) AND oa.acctstoptime IS NULL)))";
            } elseif ($status === 'live_offline' || $status === 'offline') {
                $where[] = "(v.status IN ('active', 'used') AND NOT (v.status != 'expired' AND (v.status = 'active' OR EXISTS (SELECT 1 FROM radacct oa WHERE LOWER(oa.username) = LOWER(v.code) AND oa.acctstoptime IS NULL))))";
            } else {
                $where[] = 'v.status = :st';
                $params[':st'] = $status;
            }
        }
        if ($reseller !== '' && $reseller !== 'all') {
            $where[] = 'v.reseller_name = :res';
            $params[':res'] = $reseller;
        }
        if ($channel === 'konsinyasi') {
            $where[] = "LOWER(COALESCE(v.reseller_pay_method, '')) = 'konsinyasi'";
        } elseif ($channel === 'reseller') {
            $where[] = "(LOWER(COALESCE(v.reseller_pay_method, '')) != 'konsinyasi' AND (v.reseller_id IS NOT NULL OR (COALESCE(v.reseller_name, '') != '' AND LOWER(v.reseller_name) NOT LIKE '%portal mandiri%')))";
        } elseif ($channel === 'office') {
            $where[] = "(v.reseller_id IS NULL AND (COALESCE(v.reseller_name, '') = '' OR LOWER(v.reseller_name) LIKE '%portal mandiri%') AND LOWER(COALESCE(v.reseller_pay_method, '')) != 'konsinyasi')";
        }
        if ($q !== '') {
            $where[] = '(v.code LIKE :q OR v.batch_code LIKE :q2 OR v.reseller_name LIKE :q3 OR v.comment LIKE :q4 OR v.buyer_name LIKE :q5 OR v.buyer_phone LIKE :q6 OR v.sold_by LIKE :q7)';
            $like = '%' . $q . '%';
            $params[':q'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
            $params[':q5'] = $like;
            $params[':q6'] = $like;
            $params[':q7'] = $like;
        }

        $rows = $this->db->query(
            "SELECT v.*, p.name AS package_name, p.speed_down_mbps, p.speed_up_mbps, r.name AS router_name, res.area AS reseller_area
             FROM vouchers v
             LEFT JOIN packages p ON p.id = v.package_id
             LEFT JOIN routers r ON r.id = v.router_id
             LEFT JOIN resellers res ON res.id = v.reseller_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY v.id DESC LIMIT 2000",
            $params
        );
        // Attach live session flag, real usage duration & normalized channel_group
        $openAcctSet = [];
        $acctSecMap = [];
        foreach ($this->db->query(
            'SELECT LOWER(username) AS u, MAX(CASE WHEN acctstoptime IS NULL THEN 1 ELSE 0 END) AS is_open, COALESCE(SUM(acctsessiontime), 0) AS total_sec
             FROM radacct GROUP BY LOWER(username)'
        ) as $oa) {
            if (!empty($oa['u'])) {
                if ((int) ($oa['is_open'] ?? 0) === 1) {
                    $openAcctSet[$oa['u']] = true;
                }
                $acctSecMap[$oa['u']] = (int) ($oa['total_sec'] ?? 0);
            }
        }
        $nowTs = time();
        foreach ($rows as &$vr) {
            $uKey = strtolower(trim((string) ($vr['code'] ?? '')));
            $rawSt = (string) ($vr['status'] ?? 'unused');
            $isUnl = !empty($vr['is_unlimited']) || strtolower((string) ($vr['session_duration'] ?? '')) === 'unlimited';
            $expTs = !empty($vr['expires_at']) ? (strtotime((string) $vr['expires_at']) ?: 0) : 0;
            $isExp = ($rawSt === 'expired') || (!$isUnl && $expTs > 0 && $expTs <= $nowTs && $rawSt !== 'unused');
            $isBlocked = in_array($rawSt, ['blocked', 'disabled'], true);
            $vr['is_live_session'] = !$isExp && !$isBlocked && (isset($openAcctSet[$uKey]) || $rawSt === 'active');
            $radSec = (int) ($acctSecMap[$uKey] ?? 0);
            $elapsedSec = (!empty($vr['used_at']) && $vr['is_live_session'])
                ? max(0, $nowTs - (strtotime((string) $vr['used_at']) ?: $nowTs))
                : 0;
            $vr['used_seconds'] = max($radSec, $elapsedSec);
            $pm = strtolower(trim((string) ($vr['reseller_pay_method'] ?? '')));
            $rn = trim((string) ($vr['reseller_name'] ?? ''));
            $isPortal = empty($vr['reseller_id']) && ($rn === '' || stripos($rn, 'Portal Mandiri') !== false);
            $vr['channel_group'] = $pm === 'konsinyasi' ? 'konsinyasi' : (!$isPortal && $rn !== '' ? 'reseller' : 'office');
        }
        unset($vr);
        $cntRow = $this->db->queryOne(
            "SELECT COUNT(*) AS cnt
             FROM vouchers v
             LEFT JOIN routers r ON r.id = v.router_id
             WHERE " . implode(' AND ', $where),
            $params
        );
        $totalMatching = (int) ($cntRow['cnt'] ?? count($rows));

        $popWhere = $popId ? ' WHERE (r.pop_id = :pid OR v.router_id IS NULL)' : '';
        $popArg = $popId ? [':pid' => $popId] : [];
        $statsSelectCols = "COUNT(*) AS total,
                    SUM(CASE WHEN v.status = 'unused' THEN 1 ELSE 0 END) AS unused_cnt,
                    SUM(CASE WHEN v.status = 'active' THEN 1 ELSE 0 END) AS active_cnt,
                    SUM(CASE WHEN v.status = 'used' THEN 1 ELSE 0 END) AS used_only_cnt,
                    SUM(CASE WHEN v.status = 'expired' THEN 1 ELSE 0 END) AS expired_cnt,
                    SUM(CASE WHEN v.status IN ('used', 'expired') THEN 1 ELSE 0 END) AS used_cnt,
                    SUM(CASE WHEN v.status IN ('active', 'used') THEN 1 ELSE 0 END) AS in_use_cnt,
                    SUM(CASE WHEN v.status NOT IN ('expired', 'blocked', 'disabled') AND (v.status = 'active' OR EXISTS (SELECT 1 FROM radacct oa WHERE LOWER(oa.username) = LOWER(v.code) AND oa.acctstoptime IS NULL)) THEN 1 ELSE 0 END) AS live_online_cnt,
                    SUM(CASE WHEN v.status IN ('active', 'used') AND NOT (v.status != 'expired' AND (v.status = 'active' OR EXISTS (SELECT 1 FROM radacct oa WHERE LOWER(oa.username) = LOWER(v.code) AND oa.acctstoptime IS NULL))) THEN 1 ELSE 0 END) AS live_offline_cnt,
                    SUM(CASE WHEN v.status IN ('blocked', 'disabled') THEN 1 ELSE 0 END) AS blocked_cnt,
                    SUM(CASE WHEN LOWER(COALESCE(v.reseller_pay_method, '')) = 'konsinyasi' THEN 1 ELSE 0 END) AS ch_konsinyasi_cnt,
                    SUM(CASE WHEN LOWER(COALESCE(v.reseller_pay_method, '')) != 'konsinyasi' AND (v.reseller_id IS NOT NULL OR (COALESCE(v.reseller_name, '') != '' AND LOWER(v.reseller_name) NOT LIKE '%portal mandiri%')) THEN 1 ELSE 0 END) AS ch_reseller_cnt,
                    SUM(CASE WHEN v.reseller_id IS NULL AND (COALESCE(v.reseller_name, '') = '' OR LOWER(v.reseller_name) LIKE '%portal mandiri%') AND LOWER(COALESCE(v.reseller_pay_method, '')) != 'konsinyasi' THEN 1 ELSE 0 END) AS ch_office_cnt,
                    COALESCE(SUM(CASE WHEN v.status IN ('active', 'used', 'expired') THEN v.price ELSE 0 END), 0) AS sold_revenue,
                    COALESCE(SUM(CASE WHEN v.status = 'unused' THEN v.price ELSE 0 END), 0) AS potential_revenue,
                    COALESCE(SUM(CASE WHEN v.status IN ('active', 'used', 'expired') THEN (v.price * COALESCE(v.reseller_commission_pct, 0) / 100.0) ELSE 0 END), 0) AS commission_total";
        $stats = $this->db->queryOne(
            "SELECT {$statsSelectCols} FROM vouchers v LEFT JOIN routers r ON r.id = v.router_id{$popWhere}",
            $popArg
        ) ?: [];

        $chClause = match ($channel) {
            'konsinyasi' => "LOWER(COALESCE(v.reseller_pay_method, '')) = 'konsinyasi'",
            'reseller'   => "(LOWER(COALESCE(v.reseller_pay_method, '')) != 'konsinyasi' AND (v.reseller_id IS NOT NULL OR (COALESCE(v.reseller_name, '') != '' AND LOWER(v.reseller_name) NOT LIKE '%portal mandiri%')))",
            'office'     => "(v.reseller_id IS NULL AND (COALESCE(v.reseller_name, '') = '' OR LOWER(v.reseller_name) LIKE '%portal mandiri%') AND LOWER(COALESCE(v.reseller_pay_method, '')) != 'konsinyasi')",
            default      => '',
        };
        if ($chClause !== '') {
            $chWhereSql = ' WHERE ' . ($popId ? '(r.pop_id = :pid OR v.router_id IS NULL) AND ' : '') . $chClause;
            $channelStats = $this->db->queryOne(
                "SELECT {$statsSelectCols} FROM vouchers v LEFT JOIN routers r ON r.id = v.router_id{$chWhereSql}",
                $popArg
            ) ?: $stats;
        } else {
            $channelStats = $stats;
        }

        $freeStats = $this->db->queryOne(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN v.status = 'unused' THEN 1 ELSE 0 END) AS unused_cnt,
                    SUM(CASE WHEN v.status IN ('active', 'used') THEN 1 ELSE 0 END) AS used_cnt,
                    SUM(CASE WHEN v.status = 'expired' THEN 1 ELSE 0 END) AS expired_cnt
             FROM vouchers v LEFT JOIN routers r ON r.id = v.router_id
             WHERE (v.price <= 0 OR COALESCE(v.is_unlimited, 0) = 1)" . ($popId ? ' AND (r.pop_id = :pid OR v.router_id IS NULL)' : ''),
            $popArg
        ) ?: [];
        $freeHotspotCustomers = $this->db->query(
            "SELECT c.id, c.customer_code, c.full_name, c.phone, c.area, c.status,
                    c.bonus_hotspot_username, c.bonus_hotspot_password, c.bonus_hotspot_package_id,
                    p.name AS package_name, p.mikrotik_profile
             FROM customers c
             LEFT JOIN packages p ON p.id = c.bonus_hotspot_package_id
             WHERE COALESCE(c.bonus_hotspot_enabled, 0) = 1 AND COALESCE(c.bonus_hotspot_username, '') != ''"
             . ($popId ? ' AND c.pop_id = :pid' : '')
             . ' ORDER BY c.id DESC LIMIT 200',
            $popArg
        );
        foreach ($freeHotspotCustomers as &$fhc) {
            $uKey = strtolower(trim((string) ($fhc['bonus_hotspot_username'] ?? '')));
            $fhc['is_online'] = isset($openAcctSet[$uKey]);
        }
        unset($fhc);

        $resellerBillAlerts = $this->db->queryOne(
            "SELECT SUM(CASE WHEN bill_type = 'kasbon' AND status != 'paid' AND status != 'void' THEN 1 ELSE 0 END) AS kasbon_cnt,
                    COALESCE(SUM(CASE WHEN bill_type = 'kasbon' AND status != 'paid' AND status != 'void' THEN (total_amount - COALESCE(paid_amount, 0)) ELSE 0 END), 0) AS kasbon_amt,
                    SUM(CASE WHEN bill_type = 'konsinyasi' AND status != 'paid' AND status != 'void' THEN 1 ELSE 0 END) AS konsinyasi_cnt,
                    COALESCE(SUM(CASE WHEN bill_type = 'konsinyasi' AND status != 'paid' AND status != 'void' THEN (total_amount - COALESCE(paid_amount, 0)) ELSE 0 END), 0) AS konsinyasi_amt
             FROM reseller_bills WHERE 1=1" . ($popId ? ' AND pop_id = :pid' : ''),
            $popArg
        ) ?: [];

        $batches = $this->db->query(
            "SELECT v.batch_code,
                    MAX(p.name) AS package_name,
                    MAX(r.name) AS router_name,
                    MAX(v.profile_name) AS profile_name,
                    MAX(v.reseller_name) AS reseller_name,
                    MAX(v.reseller_pay_method) AS reseller_pay_method,
                    MAX(v.reseller_commission_pct) AS reseller_commission_pct,
                    MAX(v.is_kasbon) AS is_kasbon,
                    MAX(v.kasbon_status) AS kasbon_status,
                    MAX(v.user_mode) AS user_mode,
                    MAX(v.validity_hours) AS validity_hours,
                    MAX(v.price) AS unit_price,
                    MAX(v.created_at) AS created_at,
                    COUNT(*) AS total_cnt,
                    SUM(CASE WHEN v.status = 'unused' THEN 1 ELSE 0 END) AS unused_cnt,
                    SUM(CASE WHEN v.status = 'active' THEN 1 ELSE 0 END) AS active_cnt,
                    SUM(CASE WHEN v.status IN ('used', 'expired') THEN 1 ELSE 0 END) AS used_cnt,
                    COALESCE(SUM(v.price), 0) AS total_value
             FROM vouchers v
             LEFT JOIN packages p ON p.id = v.package_id
             LEFT JOIN routers r ON r.id = v.router_id{$popWhere}
             GROUP BY v.batch_code
             ORDER BY MAX(v.id) DESC LIMIT 60",
            $popArg
        );
        foreach ($batches as &$b) {
            $totVal = (float) ($b['total_value'] ?? 0);
            $commPct = (float) ($b['reseller_commission_pct'] ?? 0);
            $b['commission_value'] = round($totVal * ($commPct / 100));
            $b['net_deposit'] = round($totVal - $b['commission_value']);
        }

        $resellers = array_column(
            $this->db->query(
                "SELECT DISTINCT v.reseller_name
                 FROM vouchers v
                 LEFT JOIN routers r ON r.id = v.router_id
                 WHERE v.reseller_name IS NOT NULL AND v.reseller_name != ''"
                 . ($popId ? ' AND (r.pop_id = :pid OR v.router_id IS NULL)' : '')
                 . ' ORDER BY v.reseller_name ASC',
                $popArg
            ),
            'reseller_name'
        );

        $profiles = $this->db->query(
            "SELECT p.*,
                    (SELECT COUNT(*) FROM vouchers v WHERE v.package_id = p.id) AS total_vouchers,
                    (SELECT COUNT(*) FROM vouchers v WHERE v.package_id = p.id AND v.status = 'unused') AS ready_vouchers
             FROM packages p
             WHERE p.category = 'hotspot'
             ORDER BY p.is_active DESC, COALESCE(p.is_unlimited_free, 0) ASC, COALESCE(p.is_free_customer_profile, 0) ASC, p.price ASC"
        );
        foreach ($profiles as &$pf) {
            $pf['reseller_margin'] = round((float) ($pf['reseller_margin'] ?? 0), 2);
            $pf['reseller_modal'] = max(0.0, round((float) $pf['price'] - $pf['reseller_margin'], 2));
            $pf['mikrotik_rate_limit'] = BandwidthHelper::buildRateLimitString($pf);
        }

        $kasbonBatches = $this->db->query(
            "SELECT v.batch_code,
                    MAX(p.name) AS package_name,
                    MAX(v.profile_name) AS profile_name,
                    MAX(v.reseller_name) AS reseller_name,
                    MAX(v.reseller_pay_method) AS reseller_pay_method,
                    MAX(v.reseller_commission_pct) AS reseller_commission_pct,
                    MAX(v.price) AS unit_price,
                    MAX(v.comment) AS comment,
                    MAX(v.kasbon_status) AS kasbon_status,
                    MAX(v.kasbon_paid_at) AS kasbon_paid_at,
                    MAX(v.created_at) AS created_at,
                    COUNT(*) AS total_cnt,
                    SUM(CASE WHEN v.status IN ('active', 'used', 'expired') THEN 1 ELSE 0 END) AS used_cnt,
                    SUM(CASE WHEN v.status = 'unused' THEN 1 ELSE 0 END) AS unused_cnt,
                    COALESCE(SUM(v.price), 0) AS total_amount
             FROM vouchers v
             LEFT JOIN packages p ON p.id = v.package_id
             LEFT JOIN routers r ON r.id = v.router_id
             WHERE COALESCE(v.is_kasbon, 0) = 1"
             . ($popId ? ' AND (r.pop_id = :pid OR v.router_id IS NULL)' : '')
             . "
             GROUP BY v.batch_code
             ORDER BY CASE WHEN MAX(v.kasbon_status) = 'unpaid' THEN 0 ELSE 1 END, MAX(v.id) DESC
             LIMIT 100",
            $popArg
        );
        foreach ($kasbonBatches as &$kb) {
            $totAmt = (float) ($kb['total_amount'] ?? 0);
            $cp = (float) ($kb['reseller_commission_pct'] ?? 0);
            $kb['net_billable'] = ($kb['reseller_name'] ?? '') !== '' && $cp > 0
                ? round($totAmt * (1 - ($cp / 100)))
                : $totAmt;
        }

        $resellerAgents = $this->db->query(
            "SELECT id, code, name, voucher_discount_pct, balance, credit_limit, status, voucher_payment_scheme, allowed_package_ids
             FROM resellers
             WHERE agent_type IN ('both', 'voucher') AND status = 'active'"
             . ($popId ? ' AND pop_id = :pid' : '')
             . ' ORDER BY name ASC',
            $popArg
        );
        foreach ($resellerAgents as &$ra) {
            $decAllow = json_decode((string) ($ra['allowed_package_ids'] ?? ''), true);
            $ra['allowed_package_ids'] = is_array($decAllow) ? array_values(array_map('intval', $decAllow)) : [];
            $ra['voucher_payment_scheme'] = (($ra['voucher_payment_scheme'] ?? 'flexible') === 'konsinyasi') ? 'konsinyasi' : 'flexible';
        }
        unset($ra);

        $openResellerBills = $this->db->query(
            "SELECT rb.*, r.area AS reseller_area, r.phone AS reseller_phone
             FROM reseller_bills rb
             LEFT JOIN resellers r ON r.id = rb.reseller_id
             WHERE rb.status NOT IN ('paid', 'void') AND rb.bill_type IN ('kasbon', 'konsinyasi')"
             . ($popId ? ' AND rb.pop_id = :pid' : '')
             . ' ORDER BY rb.due_date ASC, rb.id DESC LIMIT 100',
            $popArg
        );

        Response::ok([
            'items'                  => $rows,
            'total_matching'         => $totalMatching,
            'stats'                  => $stats,
            'channel_stats'          => $channelStats,
            'channel_counts'         => [
                'all'        => (int) ($stats['total'] ?? 0),
                'konsinyasi' => (int) ($stats['ch_konsinyasi_cnt'] ?? 0),
                'reseller'   => (int) ($stats['ch_reseller_cnt'] ?? 0),
                'office'     => (int) ($stats['ch_office_cnt'] ?? 0),
            ],
            'live_sessions_count'    => count($openAcctSet),
            'bill_alerts'            => $resellerBillAlerts,
            'open_reseller_bills'    => $openResellerBills,
            'free_stats'             => $freeStats,
            'free_hotspot_customers' => $freeHotspotCustomers,
            'batches'                => $batches,
            'resellers'              => $resellers,
            'reseller_agents'        => $resellerAgents,
            'profiles'               => $profiles,
            'kasbon_batches'         => $kasbonBatches,
        ]);
    }

    public function generateVouchers(array $actor): never
    {
        $in = Response::input();
        $genMode = ((string) ($in['gen_mode'] ?? 'batch')) === 'single' ? 'single' : 'batch';
        $qty = $genMode === 'single' ? 1 : max(1, min(500, (int) ($in['qty'] ?? 12)));
        try {
            \App\Core\TenantContext::checkQuota($this->db, 'vouchers', $qty);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 402);
        }
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim((string) ($in['prefix'] ?? ''))));
        $prefix = substr($prefix, 0, 6);

        $rawUserMode = (string) ($in['user_mode'] ?? 'same');
        $userMode = in_array($rawUserMode, ['same', 'separate'], true) ? $rawUserMode : 'same';

        $rawCharMode = (string) ($in['char_mode'] ?? 'alnum_upper');
        $charMode = in_array($rawCharMode, ['alnum_upper', 'digits_only', 'alpha_lower', 'alnum_lower'], true) ? $rawCharMode : 'alnum_upper';
        $codeLen = max(4, min(10, (int) ($in['code_length'] ?? 6)));

        $pkgId = (int) ($in['package_id'] ?? 0);
        $routerId = !empty($in['router_id']) ? (int) $in['router_id'] : null;

        $pkg = $pkgId > 0 ? $this->db->queryOne('SELECT * FROM packages WHERE id = :id', [':id' => $pkgId]) : null;
        if (!$pkg && $genMode === 'single') {
            Response::error('Pilih Profil Paket Hotspot terlebih dahulu.', 400);
        }
        if (!$pkg) {
            $pkg = $this->db->queryOne("SELECT * FROM packages WHERE category = 'hotspot' LIMIT 1");
        }
        if (!$pkg) {
            Response::error('Profil paket Hotspot belum tersedia.', 404);
        }

        $isUnlimitedFree = !empty($pkg['is_unlimited_free']) || !empty($in['is_unlimited']);
        $isFreeCustProf = !empty($pkg['is_free_customer_profile']);
        $tariffFree = ((string) ($in['tariff_mode'] ?? 'paid')) === 'free';

        $resellerId = !empty($in['reseller_id']) ? (int) $in['reseller_id'] : null;
        $resellerRow = $resellerId ? $this->db->queryOne('SELECT * FROM resellers WHERE id = :id', [':id' => $resellerId]) : null;
        $resellerName = $resellerRow ? (string) $resellerRow['name'] : mb_substr(trim((string) ($in['reseller_name'] ?? '')), 0, 100);

        if ($isUnlimitedFree || $isFreeCustProf || $tariffFree) {
            $price = 0.0;
            $commPct = 0.0;
            $resellerId = null;
            $resellerName = '';
            $resellerRow = null;
        } else {
            $price = isset($in['price']) && $in['price'] !== '' ? max(0, (float) $in['price']) : (float) ($pkg['price'] ?? 10000);
            if ($resellerName === '') {
                $commPct = 0.0;
            } elseif (!isset($in['reseller_commission_pct']) || $in['reseller_commission_pct'] === '') {
                if ((float) ($pkg['reseller_margin'] ?? 0) > 0 && $price > 0) {
                    $commPct = min(60.0, round(min($price, (float) $pkg['reseller_margin']) / $price * 100, 2));
                } elseif ($resellerRow) {
                    $commPct = max(0.0, min(60.0, (float) ($resellerRow['voucher_discount_pct'] ?? 0)));
                } else {
                    $commPct = 0.0;
                }
            } else {
                $commPct = max(0.0, min(60.0, (float) $in['reseller_commission_pct']));
            }
        }

        $valNum = max(1, (int) ($pkg['validity_days'] ?? 1));
        $defaultHours = (($pkg['validity_unit'] ?? 'days') === 'hours') ? $valNum : ($valNum * 24);
        $sessDurStr = (string) ($pkg['session_duration'] ?? '');
        if ($isUnlimitedFree) {
            $hours = 87600;
            $validitySeconds = 0;
            $sessDurStr = 'unlimited';
        } elseif (isset($in['validity_hours']) && (int) $in['validity_hours'] > 0) {
            $hours = max(1, min(8760, (int) $in['validity_hours']));
            $validitySeconds = $hours * 3600;
        } else {
            $parsedSec = $sessDurStr !== '' ? BandwidthHelper::parseMikrotikDurationToSeconds($sessDurStr) : null;
            $validitySeconds = ($parsedSec !== null && $parsedSec > 0) ? $parsedSec : ($defaultHours * 3600);
            $hours = max(1, (int) ceil($validitySeconds / 3600));
        }

        $rawOfficePay = (string) ($in['office_payment_status'] ?? '');
        $rawResPayMethod = strtolower(trim((string) ($in['reseller_pay_method'] ?? 'saldo')));
        $resellerPayMethod = '';
        if (!$isUnlimitedFree && !$isFreeCustProf && $price > 0) {
            if ($resellerName !== '') {
                if (!in_array($rawResPayMethod, ['saldo', 'tunai', 'kasbon', 'konsinyasi'], true)) {
                    Response::error("Metode pembayaran reseller harus 'saldo', 'tunai', 'kasbon', atau 'konsinyasi'.", 400);
                }
                if ($resellerRow) {
                    if (($resellerRow['voucher_payment_scheme'] ?? 'flexible') === 'konsinyasi' && $rawResPayMethod !== 'konsinyasi') {
                        Response::error("Mitra '{$resellerRow['name']}' menggunakan skema Wajib Konsinyasi — metode pembayaran harus Konsinyasi.", 400);
                    }
                    $allowDec = json_decode((string) ($resellerRow['allowed_package_ids'] ?? ''), true);
                    if (is_array($allowDec) && !empty($allowDec) && !in_array((int) $pkg['id'], array_map('intval', $allowDec), true)) {
                        Response::error("Mitra '{$resellerRow['name']}' tidak memiliki hak akses profil paket '{$pkg['name']}'.", 403);
                    }
                }
                $resellerPayMethod = $rawResPayMethod;
                $isKasbon = in_array($resellerPayMethod, ['kasbon', 'konsinyasi'], true) ? 1 : 0;
            } elseif ($rawOfficePay === 'kasbon') {
                $isKasbon = 1;
            } elseif ($rawOfficePay === 'paid') {
                $isKasbon = 0;
            } else {
                $isKasbon = !empty($pkg['require_kasbon']) ? 1 : 0;
            }
        } else {
            $isKasbon = 0;
        }
        $kasbonStatus = $isKasbon ? 'unpaid' : 'none';

        $grossOrderTotal = round($price * $qty, 2);
        $commOrderTotal = round($grossOrderTotal * ($commPct / 100), 2);
        $netOrderModal = max(0.0, round($grossOrderTotal - $commOrderTotal, 2));

        // Strict balance check if Reseller chooses 'saldo' method on paid voucher
        if ($resellerName !== '' && $resellerPayMethod === 'saldo' && $netOrderModal > 0) {
            if (!$resellerRow) {
                Response::error("Reseller '{$resellerName}' belum terdaftar di dompet saldo mitra. Pilih metode Tunai, Kasbon, atau Konsinyasi.", 400);
            }
            $balNow = (float) ($resellerRow['balance'] ?? 0);
            $credNow = (float) ($resellerRow['credit_limit'] ?? 0);
            $availNow = round($balNow + $credNow, 2);
            if ($netOrderModal > $availNow + 0.01) {
                $shortfall = round($netOrderModal - $availNow);
                Response::error(
                    "Saldo {$resellerRow['name']} (Rp " . number_format($balNow, 0, ',', '.')
                    . ") tidak mencukupi untuk modal Rp " . number_format($netOrderModal, 0, ',', '.')
                    . " (kurang Rp " . number_format($shortfall, 0, ',', '.')
                    . "). Pilih metode Tunai / Kasbon / Konsinyasi atau Top-up Saldo terlebih dahulu.",
                    400
                );
            }
        }

        $customCode = trim((string) ($in['custom_code'] ?? ''));
        $customPassword = trim((string) ($in['custom_password'] ?? ''));
        if ($genMode === 'single' && $customCode !== '') {
            if (!preg_match('/^[a-zA-Z0-9._@-]{3,40}$/', $customCode)) {
                Response::error('Username / Kode Login harus 3–40 karakter (huruf, angka, ., _, @, - tanpa spasi).', 400);
            }
            if ($this->db->queryOne('SELECT id FROM vouchers WHERE LOWER(code) = LOWER(:c)', [':c' => $customCode])) {
                Response::error("Kode voucher '{$customCode}' sudah digunakan. Klik Acak atau pilih kode lain.", 400);
            }
            if ($this->db->queryOne('SELECT id FROM customers WHERE LOWER(pppoe_username) = LOWER(:c)', [':c' => $customCode])) {
                Response::error("Username '{$customCode}' bentrok dengan akun pelanggan aktif.", 400);
            }
            if ($this->db->queryOne("SELECT id FROM radcheck WHERE LOWER(username) = LOWER(:c) AND attribute = 'Cleartext-Password'", [':c' => $customCode])) {
                Response::error("Username '{$customCode}' sudah terdaftar di EXRadius.", 400);
            }
            if ($userMode === 'separate' && $customPassword !== '' && strlen($customPassword) < 3) {
                Response::error('Password voucher minimal 3 karakter.', 400);
            }
        }

        $buyerName = mb_substr(trim((string) ($in['buyer_name'] ?? '')), 0, 80);
        $buyerPhone = preg_replace('/\D+/', '', trim((string) ($in['buyer_phone'] ?? '')));
        if (str_starts_with($buyerPhone, '0')) {
            $buyerPhone = '62' . substr($buyerPhone, 1);
        }

        $rateLimitStr = (string) ($pkg['rate_limit_str'] ?? '');
        $quotaMb = max(0, (int) ($in['quota_mb'] ?? 0));
        $sharedUsers = max(1, min(50, (int) ($in['shared_users'] ?? ($pkg['shared_users'] ?? 1))));
        $profile = trim((string) ($pkg['mikrotik_profile'] ?? 'PROF-HS-24H')) ?: 'PROF-HS-24H';
        $ispRow = $this->db->queryOne("SELECT setting_value FROM settings WHERE setting_key = 'isp_name'");
        $ispSlug = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string) ($ispRow['setting_value'] ?? 'vizbill'))) ?: 'vizbill';
        $dnsDefault = "wifi.{$ispSlug}.net";
        $dnsName = mb_substr(trim((string) ($in['dns_name'] ?? $dnsDefault)), 0, 120) ?: $dnsDefault;
        $comment = mb_substr(trim((string) ($in['comment'] ?? '')), 0, 160);
        if ($comment === '' && ($buyerName !== '' || $buyerPhone !== '')) {
            $comment = trim("Pembeli: " . ($buyerName ?: '-') . ($buyerPhone ? " ({$buyerPhone})" : ''));
        }

        $batchCode = ($genMode === 'single' ? 'SINGLE-' : 'BATCH-') . date('Ymd-His') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 3));
        $charset = match ($charMode) {
            'digits_only' => '0123456789',
            'alpha_lower' => 'abcdefghjkmnpqrstuvwxyz',
            'alnum_lower' => 'abcdefghjkmnpqrstuvwxyz23456789',
            default       => 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789',
        };
        $passCharset = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $now = date('Y-m-d H:i:s');

        $genRand = static function (string $set, int $len): string {
            $out = '';
            $max = strlen($set) - 1;
            for ($k = 0; $k < $len; $k++) {
                $out .= $set[random_int(0, $max)];
            }
            return $out;
        };

        $created = [];
        $createdDetails = [];
        $usedCodes = [];
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            for ($i = 0; $i < $qty; $i++) {
                if ($genMode === 'single' && $customCode !== '' && $i === 0) {
                    $code = $customCode;
                } else {
                    $code = '';
                    for ($try = 0; $try < 15; $try++) {
                        $cand = $prefix . $genRand($charset, $codeLen);
                        if (isset($usedCodes[$cand])) {
                            continue;
                        }
                        $exists = $this->db->queryOne('SELECT id FROM vouchers WHERE code = :c', [':c' => $cand]);
                        if (!$exists) {
                            $code = $cand;
                            break;
                        }
                    }
                    if ($code === '') {
                        $code = $prefix . strtoupper(bin2hex(random_bytes(4)));
                    }
                }
                $usedCodes[$code] = true;
                if ($userMode === 'separate') {
                    $password = ($genMode === 'single' && $customPassword !== '')
                        ? $customPassword
                        : $genRand($passCharset, max(4, min(8, $codeLen)));
                } else {
                    $password = $code;
                }

                $voucherData = [
                    'batch_code'              => $batchCode,
                    'code'                    => $code,
                    'password'                => $password,
                    'package_id'              => $pkg['id'] ?? null,
                    'router_id'               => $routerId,
                    'profile_name'            => $profile,
                    'price'                   => $price,
                    'validity_hours'          => $hours,
                    'validity_seconds'        => $validitySeconds,
                    'session_duration'        => $sessDurStr,
                    'rate_limit_str'          => $rateLimitStr,
                    'is_unlimited'            => $isUnlimitedFree ? 1 : 0,
                    'is_kasbon'               => $isKasbon,
                    'kasbon_status'           => $kasbonStatus,
                    'quota_mb'                => $quotaMb,
                    'shared_users'            => $sharedUsers,
                    'user_mode'               => $userMode,
                    'reseller_id'             => $resellerId,
                    'reseller_name'           => $resellerName,
                    'reseller_pay_method'     => $resellerPayMethod,
                    'sale_channel'            => $resellerName !== ''
                        ? ('reseller_' . $resellerPayMethod)
                        : ($isKasbon === 1 ? 'kasbon_kantor' : ''),
                    'reseller_commission_pct' => $commPct,
                    'dns_name'                => $dnsName,
                    'comment'                 => $comment,
                    'status'                  => 'unused',
                    'created_at'              => $now,
                ];
                $this->db->insert('vouchers', $voucherData);
                $created[] = $code;
                $createdDetails[] = ['code' => $code, 'password' => $password];
            }

            // Record Reseller balance/ledger update when issued for registered Reseller agent
            if ($resellerRow && $price > 0) {
                $balBefore = (float) ($resellerRow['balance'] ?? 0);
                $balAfter = $resellerPayMethod === 'saldo' ? round($balBefore - $netOrderModal, 2) : $balBefore;
                $commBalAfter = round(((float) ($resellerRow['commission_balance'] ?? 0)) + $commOrderTotal, 2);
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
                    'pop_id'            => $resellerRow['pop_id'] ?? 1,
                    'tx_type'           => 'voucher_purchase',
                    'direction'         => $resellerPayMethod === 'saldo' ? 'debit' : 'credit_note',
                    'gross_amount'      => $grossOrderTotal,
                    'commission_amount' => $commOrderTotal,
                    'net_amount'        => $netOrderModal,
                    'balance_before'    => $balBefore,
                    'balance_after'     => $balAfter,
                    'reference_type'    => 'voucher_batch',
                    'reference_code'    => $batchCode,
                    'payment_method'    => $payLblMap[$resellerPayMethod] ?? 'Saldo Deposit Mitra',
                    'status'            => in_array($resellerPayMethod, ['kasbon', 'konsinyasi'], true) ? 'unpaid' : 'completed',
                    'notes'             => "Generate {$qty}x {$pkg['name']} (" . ($payLblMap[$resellerPayMethod] ?? $resellerPayMethod) . ')',
                    'created_by'        => $actor['full_name'] ?? 'Admin',
                    'created_at'        => $now,
                ]);
            }

            // Auto-create Penagihan Reseller bill when issued as Kasbon or Konsinyasi
            if ($isKasbon === 1 && $resellerName !== '' && $netOrderModal > 0) {
                $ym = date('Ym');
                $billNo = 'INV-' . $ym . '-' . random_int(1000, 9999);
                for ($bnTry = 0; $bnTry < 10; $bnTry++) {
                    if (!$this->db->queryOne('SELECT id FROM reseller_bills WHERE bill_no = :n', [':n' => $billNo])) {
                        break;
                    }
                    $billNo = 'INV-' . $ym . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
                }
                $dueDateStr = date('Y-m-d', strtotime('+2 days'));
                if (!empty($in['due_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $in['due_date'])) {
                    $dueDateStr = (string) $in['due_date'];
                }
                $this->db->insert('reseller_bills', [
                    'bill_no'        => $billNo,
                    'reseller_id'    => $resellerId,
                    'reseller_name'  => $resellerName,
                    'reseller_phone' => (string) ($resellerRow['phone'] ?? ''),
                    'collector_name' => $actor['full_name'] ?? 'Admin',
                    'area'           => (string) ($resellerRow['area'] ?? ''),
                    'pop_id'         => (int) ($resellerRow['pop_id'] ?? ($pkg['pop_id'] ?? 1)),
                    'bill_type'      => $resellerPayMethod === 'konsinyasi' ? 'konsinyasi' : 'kasbon',
                    'batch_code'     => $batchCode,
                    'voucher_count'  => count($created),
                    'package_name'   => (string) ($pkg['name'] ?? 'Hotspot Voucher'),
                    'total_amount'   => $netOrderModal,
                    'paid_amount'    => 0,
                    'due_date'       => $dueDateStr,
                    'order_date'     => substr($now, 0, 10),
                    'status'         => 'unpaid',
                    'notes'          => $comment !== '' ? $comment : "Order {$qty}x {$pkg['name']} ({$resellerPayMethod})",
                    'created_by'     => $actor['full_name'] ?? 'Admin',
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ]);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Response::error('Gagal membuat batch voucher: ' . $e->getMessage(), 500);
        }

        $buyerWaSent = false;
        if ($buyerPhone !== '' && !empty($createdDetails)) {
            $durTxt = $isUnlimitedFree ? 'Unlimited / Selamanya' : ($sessDurStr ?: "{$hours} Jam");
            $greet = $buyerName !== '' ? "Halo *{$buyerName}*,\n\n" : "Halo,\n\n";
            $priceTxt = $price > 0 ? 'Rp ' . number_format($price, 0, ',', '.') : 'GRATIS';
            if ($genMode === 'single') {
                $sv = $createdDetails[0];
                $credTxt = $userMode === 'separate'
                    ? "Username: *{$sv['code']}*\nPassword: *{$sv['password']}*"
                    : "Kode Voucher: *{$sv['code']}*";
                $msg = "{$greet}Berikut voucher WiFi *{$pkg['name']}* ({$priceTxt} • {$durTxt}):\n\n{$credTxt}\nLogin Hotspot: http://{$dnsName}\n\nSelamat menikmati koneksi internet cepat!";
                $this->notifier->sendWhatsApp(null, $buyerName ?: 'Pembeli Hotspot', $buyerPhone, $msg, 'VOUCHER_SINGLE_SEND');
            } else {
                $previewLines = [];
                foreach (array_slice($createdDetails, 0, 15) as $idx => $item) {
                    $num = $idx + 1;
                    $previewLines[] = $userMode === 'separate'
                        ? "{$num}. User: `{$item['code']}` | Pass: `{$item['password']}`"
                        : "{$num}. Kode: *{$item['code']}*";
                }
                $extraNote = count($createdDetails) > 15 ? ("\n...dan " . (count($createdDetails) - 15) . ' voucher lainnya.') : '';
                $msg = "{$greet}Batch Voucher WiFi *{$batchCode}* (" . count($createdDetails) . " lbr • *{$pkg['name']}* • {$priceTxt}/lbr • {$durTxt}):\n\n"
                    . implode("\n", $previewLines) . "{$extraNote}\n\nLogin Hotspot: http://{$dnsName}";
                $this->notifier->sendWhatsApp(null, $buyerName ?: 'Pemesan Batch Voucher', $buyerPhone, $msg, 'VOUCHER_BATCH_SEND');
            }
            $buyerWaSent = true;
        }

        $totalGross = round($price * count($created));
        $commTotal = round($totalGross * ($commPct / 100));
        $netDeposit = round($totalGross - $commTotal);
        $resInfo = $resellerName !== '' ? " untuk Reseller {$resellerName} (Komisi {$commPct}%)" : ($isKasbon ? ' [KASBON SYSTEM]' : '');

        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'VOUCHER_GENERATE', "Generate {$qty} voucher Hotspot ({$genMode}) {$batchCode} ({$profile}){$resInfo}");
        Response::ok([
            'gen_mode'         => $genMode,
            'batch_code'       => $batchCode,
            'count'            => count($created),
            'codes'            => array_slice($created, 0, 20),
            'wa_sent'          => $buyerWaSent,
            'single_voucher'   => $genMode === 'single' ? [
                'code' => $createdDetails[0]['code'] ?? '',
                'password' => $createdDetails[0]['password'] ?? '',
                'user_mode' => $userMode,
                'package_name' => $pkg['name'] ?? $profile,
                'price' => $price,
                'duration' => $isUnlimitedFree ? '∞ Unlimited' : ($sessDurStr ?: "{$hours} Jam"),
                'dns_name' => $dnsName,
                'buyer_name' => $buyerName,
                'buyer_phone' => $buyerPhone,
                'wa_sent' => $buyerWaSent,
            ] : null,
            'total_gross'      => $totalGross,
            'commission_total' => $commTotal,
            'net_deposit'      => $netDeposit,
            'is_kasbon'        => $isKasbon === 1,
            'kasbon_status'    => $kasbonStatus,
            'is_unlimited'     => $isUnlimitedFree,
            'print_url'        => 'print.php?type=vouchers&batch=' . urlencode($batchCode),
        ], $genMode === 'single'
            ? ("Voucher {$created[0]} berhasil dibuat & disinkronkan ke EXRadius!" . ($buyerWaSent ? ' (Terkirim ke WA pembeli)' : ''))
            : ("{$qty} voucher Hotspot berhasil dibuat (Batch {$batchCode})" . ($isKasbon ? ' & dicatat ke Penagihan Kasbon!' : ' & disinkronkan ke EXRadius!')));
    }

    public function markVoucherSold(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? 0);
        $v = $this->db->queryOne('SELECT * FROM vouchers WHERE id = :id', [':id' => $id]);
        if (!$v) {
            Response::error('Voucher tidak ditemukan.', 404);
        }
        if ($v['status'] !== 'unused') {
            Response::error('Voucher ini sudah berstatus ' . $v['status'] . '.', 400);
        }
        $now = date('Y-m-d H:i:s');
        $isUnl = !empty($v['is_unlimited']) || strtolower((string) ($v['session_duration'] ?? '')) === 'unlimited';
        $sec = !empty($v['validity_seconds']) ? (int) $v['validity_seconds'] : (max(1, (int) ($v['validity_hours'] ?? 24)) * 3600);
        $exp = $isUnl ? null : date('Y-m-d H:i:s', time() + $sec);
        $this->db->update('vouchers', [
            'status'     => 'active',
            'used_at'    => $now,
            'expires_at' => $exp,
        ], 'id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'VOUCHER_SOLD', "Menandai voucher {$v['code']} terjual/aktif (Rp " . number_format((float) $v['price'], 0, ',', '.') . ')', 'voucher', $id);
        Response::ok(['id' => $id], "Voucher {$v['code']} ditandai terjual & aktif!");
    }

    public function deleteVoucherBatch(array $actor): never
    {
        $in = Response::input();
        $batch = trim((string) ($in['batch_code'] ?? ''));
        if ($batch === '') {
            Response::error('Kode batch wajib diisi.', 400);
        }
        $unused = $this->db->query(
            "SELECT id, code, price, reseller_id, is_kasbon, kasbon_status, reseller_commission_pct FROM vouchers WHERE batch_code = :b AND status = 'unused'",
            [':b' => $batch]
        );
        if (empty($unused)) {
            Response::error("Tidak ada voucher 'Siap Jual' (unused) yang dapat dihapus/diretur pada batch {$batch}.", 400);
        }

        $openBill = $this->db->queryOne(
            "SELECT id, paid_amount, status FROM reseller_bills WHERE batch_code = :b AND status IN ('unpaid', 'partial', 'overdue', 'promised') LIMIT 1",
            [':b' => $batch]
        );
        $remCnt = 0;
        $remNet = 0.0;
        if ($openBill) {
            $pendRow = $this->db->queryOne(
                "SELECT COUNT(*) AS cnt FROM reseller_bill_payments WHERE bill_id = :bid AND validation_status = 'pending'",
                [':bid' => (int) $openBill['id']]
            );
            if ((int) ($pendRow['cnt'] ?? 0) > 0) {
                Response::error("Tagihan batch {$batch} memiliki setoran menunggu Validasi Setoran. Validasi atau batalkan setoran terlebih dahulu.", 409);
            }
            $rem = $this->db->queryOne(
                "SELECT COUNT(*) AS cnt, COALESCE(SUM(ROUND(price * (1 - COALESCE(reseller_commission_pct, 0) / 100.0))), 0) AS net_amt FROM vouchers WHERE batch_code = :b AND status != 'unused'",
                [':b' => $batch]
            );
            $remCnt = (int) ($rem['cnt'] ?? 0);
            $remNet = round((float) ($rem['net_amt'] ?? 0), 2);
            $paidNow = round((float) ($openBill['paid_amount'] ?? 0), 2);
            if ($paidNow > 0 && $remNet + 0.01 < $paidNow) {
                Response::error("Tidak dapat meretur semua sisa voucher karena nilai voucher terjual (Rp " . number_format($remNet, 0, ',', '.') . ") lebih kecil dari setoran yang sudah masuk (Rp " . number_format($paidNow, 0, ',', '.') . ').', 409);
            }
        }

        $now = date('Y-m-d H:i:s');
        $this->db->execute("DELETE FROM vouchers WHERE batch_code = :b AND status = 'unused'", [':b' => $batch]);

        // Reverse unpaid reseller commission balance proportionally for returned konsinyasi/kasbon stock
        $commRollbackByReseller = [];
        foreach ($unused as $u) {
            if (!empty($u['reseller_id']) && !empty($u['is_kasbon']) && ($u['kasbon_status'] ?? '') === 'unpaid') {
                $rid = (int) $u['reseller_id'];
                $c = round((float) ($u['price'] ?? 0) * (max(0.0, min(60.0, (float) ($u['reseller_commission_pct'] ?? 0))) / 100.0), 2);
                if ($c > 0) {
                    $commRollbackByReseller[$rid] = ($commRollbackByReseller[$rid] ?? 0.0) + $c;
                }
            }
        }
        foreach ($commRollbackByReseller as $rid => $cAmt) {
            $rRow = $this->db->queryOne('SELECT COALESCE(commission_balance, 0) AS cb FROM resellers WHERE id = :rid', [':rid' => $rid]);
            if ($rRow) {
                $newComm = max(0.0, round(((float) ($rRow['cb'] ?? 0)) - $cAmt, 2));
                $this->db->update('resellers', [
                    'commission_balance' => $newComm,
                    'updated_at' => $now,
                ], 'id = :rid', [':rid' => $rid]);
            }
        }

        if ($openBill) {
            $paidNow = round((float) ($openBill['paid_amount'] ?? 0), 2);
            if ($remCnt <= 0 && $paidNow <= 0) {
                $this->db->update('reseller_bills', [
                    'voucher_count' => 0,
                    'total_amount'  => 0,
                    'status'        => 'void',
                    'updated_at'    => $now,
                ], 'id = :id', [':id' => (int) $openBill['id']]);
                $this->db->execute(
                    "UPDATE reseller_transactions SET status = 'cancelled' WHERE reference_code = :b AND status = 'unpaid'",
                    [':b' => $batch]
                );
            } elseif ($paidNow > 0 && $remNet <= $paidNow + 0.01) {
                $this->db->update('reseller_bills', [
                    'voucher_count' => $remCnt,
                    'total_amount'  => $remNet,
                    'paid_amount'   => $remNet,
                    'status'        => 'paid',
                    'paid_at'       => $now,
                    'promised_date' => null,
                    'updated_at'    => $now,
                ], 'id = :id', [':id' => (int) $openBill['id']]);
                $this->db->execute(
                    "UPDATE vouchers SET kasbon_status = 'paid', kasbon_paid_at = :at WHERE batch_code = :b AND COALESCE(is_kasbon, 0) = 1",
                    [':at' => $now, ':b' => $batch]
                );
                $this->db->execute(
                    "UPDATE reseller_transactions SET status = 'completed' WHERE reference_code = :b AND status = 'unpaid'",
                    [':b' => $batch]
                );
            } else {
                $this->db->update('reseller_bills', [
                    'voucher_count' => $remCnt,
                    'total_amount'  => $remNet,
                    'updated_at'    => $now,
                ], 'id = :id', [':id' => (int) $openBill['id']]);
            }
        }
        $cnt = count($unused);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'VOUCHER_BATCH_DELETE', "Menghapus/retur {$cnt} voucher unused pada batch {$batch} + cleanup RADIUS");
        Response::ok(['deleted' => $cnt], "{$cnt} voucher belum terpakai di batch {$batch} berhasil dihapus/diretur beserta data RADIUS & tagihannya.");
    }

    public function payKasbonBatch(array $actor): never
    {
        $in = Response::input();
        $batch = trim((string) ($in['batch_code'] ?? ''));
        if ($batch === '') {
            Response::error('Kode batch kasbon wajib diisi.', 400);
        }
        $rows = $this->db->query(
            "SELECT id, price, reseller_id, reseller_name, reseller_commission_pct FROM vouchers WHERE batch_code = :b AND COALESCE(is_kasbon, 0) = 1 AND kasbon_status = 'unpaid'",
            [':b' => $batch]
        );
        if (empty($rows)) {
            Response::error("Tidak ada tagihan kasbon / konsinyasi belum lunas untuk batch {$batch}.", 404);
        }

        $openBills = $this->db->query(
            "SELECT * FROM reseller_bills WHERE batch_code = :b AND status NOT IN ('paid', 'void')",
            [':b' => $batch]
        );
        foreach ($openBills as $bill) {
            $pend = $this->db->queryOne(
                "SELECT COUNT(*) AS cnt FROM reseller_bill_payments WHERE bill_id = :bid AND validation_status = 'pending'",
                [':bid' => (int) $bill['id']]
            );
            if ((int) ($pend['cnt'] ?? 0) > 0) {
                Response::error("Batch {$batch} memiliki setoran menunggu Validasi Setoran di menu Reseller & Penagihan. Silakan validasi setoran tersebut agar tidak tercatat ganda.", 409);
            }
        }

        $netTotal = 0.0;
        foreach ($rows as $r) {
            $p = (float) ($r['price'] ?? 0);
            $cp = ((string) ($r['reseller_name'] ?? '') !== '' && (float) ($r['reseller_commission_pct'] ?? 0) > 0)
                ? min(60.0, (float) $r['reseller_commission_pct'])
                : 0.0;
            $netTotal += round($p * (1 - ($cp / 100)), 2);
        }
        $netTotal = round($netTotal);
        $actualPaidCash = 0.0;
        $now = date('Y-m-d H:i:s');
        $payMethod = trim((string) ($in['payment_method'] ?? 'Tunai')) ?: 'Tunai';

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $this->db->execute(
                "UPDATE vouchers SET kasbon_status = 'paid', kasbon_paid_at = :at WHERE batch_code = :b AND COALESCE(is_kasbon, 0) = 1 AND kasbon_status = 'unpaid'",
                [':at' => $now, ':b' => $batch]
            );
            $this->db->execute(
                "UPDATE reseller_transactions SET status = 'completed' WHERE reference_code = :b AND status = 'unpaid'",
                [':b' => $batch]
            );

            foreach ($openBills as $bill) {
                $rem = max(0.0, round((float) ($bill['total_amount'] ?? 0) - (float) ($bill['paid_amount'] ?? 0), 2));
                $payNo = 'RBP-' . date('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
                if ($rem > 0) {
                    $actualPaidCash += $rem;
                    $this->db->insert('reseller_bill_payments', [
                        'payment_no'        => $payNo,
                        'bill_id'           => (int) $bill['id'],
                        'reseller_id'       => !empty($bill['reseller_id']) ? (int) $bill['reseller_id'] : null,
                        'pop_id'            => (int) ($bill['pop_id'] ?: 1),
                        'amount'            => $rem,
                        'payment_method'    => $payMethod,
                        'collector_name'    => $actor['full_name'] ?? 'Admin',
                        'notes'             => "Pelunasan langsung " . (($bill['bill_type'] ?? '') === 'konsinyasi' ? 'Konsinyasi' : 'Kasbon') . " Batch {$batch}",
                        'paid_at'           => $now,
                        'validation_status' => 'validated',
                        'validated_by'      => $actor['full_name'] ?? 'Admin',
                        'validated_at'      => $now,
                        'created_by'        => $actor['full_name'] ?? 'Admin',
                        'created_at'        => $now,
                    ]);
                }
                $this->db->update('reseller_bills', [
                    'paid_amount'   => (float) ($bill['total_amount'] ?? 0),
                    'status'        => 'paid',
                    'paid_at'       => $now,
                    'promised_date' => null,
                    'updated_at'    => $now,
                ], 'id = :id', [':id' => (int) $bill['id']]);
            }
            if (empty($openBills)) {
                $actualPaidCash = $netTotal;
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Response::error('Gagal melunasi kasbon: ' . $e->getMessage(), 500);
        }

        $this->auth->audit(
            (int) $actor['id'],
            $actor['full_name'],
            'VOUCHER_KASBON_PAY',
            "Melunasi Kasbon/Konsinyasi Batch {$batch} (" . count($rows) . ' voucher • Net Rp ' . number_format($actualPaidCash, 0, ',', '.') . ')'
        );
        Response::ok([
            'batch_code' => $batch,
            'count'      => count($rows),
            'total_paid' => $actualPaidCash,
            'paid_at'    => $now,
        ], "Batch {$batch} (Rp " . number_format($actualPaidCash, 0, ',', '.') . ") berhasil dilunasi & tercatat ke Buku Kas!");
    }

    public function hotspotPortalCatalog(): never
    {
        $profiles = $this->db->query(
            "SELECT id, code, name, price, session_duration, validity_days, validity_unit, rate_limit_str,
                    speed_down_mbps, speed_up_mbps, shared_users, description, mikrotik_profile
             FROM packages
             WHERE category = 'hotspot'
               AND is_active = 1
               AND COALESCE(show_in_portal, 1) = 1
               AND COALESCE(is_unlimited_free, 0) = 0
               AND COALESCE(is_free_customer_profile, 0) = 0
               AND price > 0
             ORDER BY price ASC"
        );
        foreach ($profiles as &$p) {
            $p['mikrotik_rate_limit'] = BandwidthHelper::buildRateLimitString($p);
        }
        $settings = $this->notifier->getSettings();
        Response::ok([
            'profiles' => $profiles,
            'branding' => $this->branding->getConfig(),
            'isp_name' => (string) ($settings['isp_name'] ?? 'VizBill'),
        ]);
    }

    public function hotspotPortalBuy(): never
    {
        $in = Response::input();
        $pkgId = (int) ($in['package_id'] ?? 0);
        $phone = preg_replace('/\D+/', '', trim((string) ($in['phone'] ?? '')));
        if ($pkgId <= 0) {
            Response::error('Pilih paket voucher terlebih dahulu.', 400);
        }
        $pkg = $this->db->queryOne(
            "SELECT * FROM packages
             WHERE id = :id AND category = 'hotspot' AND is_active = 1
               AND COALESCE(show_in_portal, 1) = 1
               AND COALESCE(is_unlimited_free, 0) = 0
               AND COALESCE(is_free_customer_profile, 0) = 0
               AND price > 0",
            [':id' => $pkgId]
        );
        if (!$pkg) {
            Response::error('Paket voucher tidak tersedia di portal beli mandiri.', 404);
        }
        try {
            \App\Core\TenantContext::checkQuota($this->db, 'vouchers', 1);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 402);
        }

        $settings = $this->notifier->getSettings();
        $ispSlug = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string) ($settings['isp_name'] ?? 'vizbill'))) ?: 'vizbill';
        $dnsName = "wifi.{$ispSlug}.net";
        $sessDur = (string) ($pkg['session_duration'] ?? '');
        $valNum = max(1, (int) ($pkg['validity_days'] ?? 1));
        $defHrs = (($pkg['validity_unit'] ?? 'days') === 'hours') ? $valNum : ($valNum * 24);
        $valSec = $sessDur !== '' ? (BandwidthHelper::parseMikrotikDurationToSeconds($sessDur) ?: ($defHrs * 3600)) : ($defHrs * 3600);
        $hours = max(1, (int) ceil($valSec / 3600));
        $batchCode = 'PORTAL-' . date('Ymd');
        $charset = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($t = 0; $t < 15; $t++) {
            $c = 'HS';
            for ($k = 0; $k < 6; $k++) {
                $c .= $charset[random_int(0, strlen($charset) - 1)];
            }
            if (!$this->db->queryOne('SELECT id FROM vouchers WHERE code = :c', [':c' => $c])) {
                $code = $c;
                break;
            }
        }
        if ($code === '') {
            $code = 'HS' . strtoupper(bin2hex(random_bytes(3)));
        }
        $now = date('Y-m-d H:i:s');
        $vData = [
            'batch_code' => $batchCode,
            'code' => $code,
            'password' => $code,
            'package_id' => $pkg['id'],
            'router_id' => null,
            'profile_name' => $pkg['mikrotik_profile'] ?: ('PROF-' . $pkg['code']),
            'price' => (float) $pkg['price'],
            'validity_hours' => $hours,
            'validity_seconds' => $valSec,
            'session_duration' => $sessDur,
            'rate_limit_str' => (string) ($pkg['rate_limit_str'] ?? ''),
            'is_unlimited' => 0,
            'is_kasbon' => 0,
            'kasbon_status' => 'none',
            'quota_mb' => 0,
            'shared_users' => max(1, (int) ($pkg['shared_users'] ?? 1)),
            'user_mode' => 'same',
            'reseller_name' => null,
            'sale_channel' => 'system_portal',
            'sold_by' => 'Portal Mandiri (/hotspot/beli)',
            'reseller_commission_pct' => 0,
            'dns_name' => $dnsName,
            'comment' => $phone ? "Pembelian mandiri WA {$phone}" : 'Pembelian mandiri /hotspot/beli',
            'status' => 'active',
            'used_at' => $now,
            'expires_at' => date('Y-m-d H:i:s', time() + $valSec),
            'created_at' => $now,
        ];
        $this->db->insert('vouchers', $vData);
        if ($phone !== '') {
            $msg = "Terima kasih telah membeli Voucher WiFi *{$pkg['name']}* (Rp " . number_format((float) $pkg['price'], 0, ',', '.') . ").\n\nKode Login Anda: *{$code}*\nLogin: http://{$dnsName}";
            $this->notifier->sendWhatsApp(null, 'Pembeli Hotspot', $phone, $msg, 'HOTSPOT_PORTAL_BUY');
        }
        Response::ok([
            'code' => $code,
            'package_name' => $pkg['name'],
            'price' => (float) $pkg['price'],
            'duration_label' => $sessDur ?: "{$hours} Jam",
            'dns_name' => $dnsName,
        ], "Voucher {$code} berhasil diterbitkan & aktif!");
    }

    // --- SUPPORT TICKETS ---
    public function listTickets(?int $popId = null): never
    {
        $rows = $this->db->query(
            "SELECT t.*, c.full_name, c.customer_code, c.phone, c.area, c.rx_power_dbm,
                    c.ont_serial, c.ont_name, c.mac_address, c.device_return_status,
                    c.static_ip, c.odp_id, c.odp_port, c.status AS customer_status,
                    p.code AS pop_code
             FROM tickets t
             JOIN customers c ON c.id = t.customer_id
             LEFT JOIN pops p ON p.id = c.pop_id"
             . ($popId ? ' WHERE c.pop_id = :pid' : '') . "
             ORDER BY CASE WHEN t.status = 'open' THEN 0 WHEN t.status = 'in_progress' THEN 1 ELSE 2 END, t.id DESC",
            $popId ? [':pid' => $popId] : []
        );
        Response::ok($rows);
    }

    public function createTicket(array $actor): never
    {
        $in = Response::input();
        $cid = (int) ($in['customer_id'] ?? 0);
        $subject = trim((string) ($in['subject'] ?? ''));
        if ($cid <= 0 || $subject === '') {
            Response::error('Pelanggan dan judul gangguan wajib diisi.');
        }

        $seq = ((int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM tickets')['c'] ?? 0)) + 1;
        $tktNo = 'TKT-' . date('Ymd') . '-' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
        $rawPrio = (string) ($in['priority'] ?? 'normal');
        $priority = in_array($rawPrio, ['low', 'normal', 'high', 'urgent'], true) ? $rawPrio : 'normal';
        $slaHours = match ($priority) {
            'urgent' => 4,
            'high' => 8,
            'normal' => 24,
            default => 48,
        };

        $id = $this->db->insert('tickets', [
            'ticket_no' => $tktNo,
            'customer_id' => $cid,
            'category' => trim((string) ($in['category'] ?? 'Gangguan Koneksi')),
            'subject' => $subject,
            'description' => trim((string) ($in['description'] ?? '')),
            'priority' => $priority,
            'status' => 'open',
            'assigned_to' => trim((string) ($in['assigned_to'] ?? 'Budi Santoso')),
            'sla_deadline' => date('Y-m-d H:i:s', strtotime("+{$slaHours} hours")),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'TICKET_CREATE', "Tiket baru {$tktNo}: {$subject}", 'ticket', $id);
        Response::ok(['id' => $id, 'ticket_no' => $tktNo], "Tiket {$tktNo} berhasil dibuat dengan target SLA {$slaHours} jam.");
    }

    public function updateTicket(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? 0);
        if ($id <= 0) {
            Response::error('ID Tiket tidak valid.');
        }
        $tkt = $this->db->queryOne(
            'SELECT t.*, c.pop_id, c.ont_serial, c.device_return_status FROM tickets t JOIN customers c ON c.id = t.customer_id WHERE t.id = :id',
            [':id' => $id]
        );
        if (!$tkt) {
            Response::error('Tiket tidak ditemukan.', 404);
        }
        if ($popScope && !empty($tkt['pop_id']) && (int) $tkt['pop_id'] !== $popScope) {
            Response::error('Akses ditolak: tiket berada di cabang POP lain.', 403);
        }
        $rawSt = (string) ($in['status'] ?? 'open');
        $status = in_array($rawSt, ['open', 'in_progress', 'resolved', 'closed'], true) ? $rawSt : 'open';

        if (
            in_array($status, ['resolved', 'closed'], true)
            && (string) ($tkt['category'] ?? '') === 'Penarikan Perangkat'
            && (trim((string) ($tkt['ont_serial'] ?? '')) !== '' || (string) ($tkt['device_return_status'] ?? '') === 'pending_pickup')
        ) {
            try {
                $ontSvc = new \App\Services\OntStockService($this->db, $this->auth);
                $res = $ontSvc->recoverFromCustomer((int) $tkt['customer_id'], [
                    'ticket_id'         => $id,
                    'condition_grade'   => (string) ($in['condition_grade'] ?? 'good'),
                    'release_odp'       => !isset($in['release_odp']) || !empty($in['release_odp']),
                    'release_static_ip' => !isset($in['release_static_ip']) || !empty($in['release_static_ip']),
                    'notes'             => trim((string) ($in['resolution_notes'] ?? '')),
                ], $actor, $popScope);
                $msg = 'Tiket penarikan selesai — ' . ($res['ont_serial'] !== '' ? "ONT {$res['ont_serial']} masuk Stok ({$res['stock_status']})" : 'perangkat ditandai sudah ditarik') . '!';
                Response::ok($res, $msg);
            } catch (\Throwable $e) {
                Response::error($e->getMessage(), 422);
            }
        }

        $data = [
            'status' => $status,
            'assigned_to' => trim((string) ($in['assigned_to'] ?? 'Budi Santoso')),
            'resolution_notes' => trim((string) ($in['resolution_notes'] ?? '')),
        ];
        if ($status === 'resolved' || $status === 'closed') {
            $data['resolved_at'] = date('Y-m-d H:i:s');
        }
        $this->db->update('tickets', $data, 'id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'TICKET_UPDATE', "Update status tiket #{$id} → {$status}", 'ticket', $id);
        Response::ok(['id' => $id], 'Status tiket berhasil diperbarui.');
    }

    public function completeOntPickupTicket(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $ticketId = (int) ($in['ticket_id'] ?? ($in['id'] ?? 0));
        $customerId = (int) ($in['customer_id'] ?? 0);
        if ($ticketId > 0 && $customerId <= 0) {
            $row = $this->db->queryOne('SELECT customer_id FROM tickets WHERE id = :id', [':id' => $ticketId]);
            if ($row) {
                $customerId = (int) $row['customer_id'];
            }
        }
        if ($customerId <= 0) {
            Response::error('ID Tiket atau Pelanggan tidak valid.', 400);
        }
        try {
            $ontSvc = new \App\Services\OntStockService($this->db, $this->auth);
            $res = $ontSvc->recoverFromCustomer($customerId, [
                'ticket_id'         => $ticketId ?: null,
                'ont_serial'        => trim((string) ($in['ont_serial'] ?? '')),
                'ont_name'          => trim((string) ($in['ont_name'] ?? '')),
                'mac_address'       => trim((string) ($in['mac_address'] ?? '')),
                'condition_grade'   => trim((string) ($in['condition_grade'] ?? 'good')),
                'release_odp'       => !isset($in['release_odp']) || !empty($in['release_odp']),
                'release_static_ip' => !isset($in['release_static_ip']) || !empty($in['release_static_ip']),
                'notes'             => trim((string) ($in['notes'] ?? '')),
            ], $actor, $popScope);

            $parts = [];
            if ($res['ont_serial'] !== '') {
                $parts[] = $res['stock_status'] === 'ready'
                    ? "ONT SN {$res['ont_serial']} masuk Stok Siap Pakai"
                    : "ONT SN {$res['ont_serial']} dicatat Rusak/Afkir";
            }
            if (!empty($res['odp_released'])) $parts[] = 'Port ODP dilepas';
            if (!empty($res['ip_released'])) $parts[] = 'IP Static dilepas';
            $extra = $parts ? ' (' . implode(' • ', $parts) . ')' : '';
            Response::ok($res, "Penarikan perangkat {$res['customer_name']} selesai{$extra}.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    // --- WHATSAPP BROADCAST / HELPER ---
    public function sendWhatsapp(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'finance', 'collector']);
        $in = Response::input();
        $mode = $in['mode'] ?? 'single';

        if (in_array($mode, ['broadcast_unpaid', 'broadcast_overdue', 'broadcast_overdue_prev', 'broadcast_overdue_current'], true)) {
            $area = trim((string) ($in['area'] ?? ''));
            $curYm = date('Y-m');
            $monthStart = date('Y-m-01');
            $params = [];
            if ($mode === 'broadcast_overdue') {
                $where = ["i.status = 'overdue'"];
            } elseif ($mode === 'broadcast_overdue_prev') {
                $where = ["i.status = 'overdue' AND (i.billing_period < :curYm OR (COALESCE(i.billing_period, '') = '' AND i.due_date < :mStart))"];
                $params[':curYm'] = $curYm;
                $params[':mStart'] = $monthStart;
            } elseif ($mode === 'broadcast_overdue_current') {
                $where = ["i.status = 'overdue' AND NOT (i.billing_period < :curYm OR (COALESCE(i.billing_period, '') = '' AND i.due_date < :mStart))"];
                $params[':curYm'] = $curYm;
                $params[':mStart'] = $monthStart;
            } else {
                $where = ["i.status IN ('unpaid', 'overdue')"];
            }
            if ($popScope) {
                $where[] = 'c.pop_id = :pid';
                $params[':pid'] = $popScope;
            }
            if ($area !== '' && $area !== 'all') {
                $where[] = 'c.area = :area';
                $params[':area'] = $area;
            }

            $targets = $this->db->query(
                "SELECT i.invoice_no, i.billing_period, i.due_date, i.total_amount, i.paid_amount,
                        c.id AS customer_id, c.full_name, c.phone, c.area, p.name AS package_name
                 FROM invoices i
                 JOIN customers c ON c.id = i.customer_id
                 LEFT JOIN packages p ON p.id = i.package_id
                 WHERE " . implode(' AND ', $where),
                $params
            );
            $sent = 0;
            $todayTs = strtotime(date('Y-m-d'));
            foreach ($targets as $t) {
                $rem = max(0, (float) $t['total_amount'] - (float) ($t['paid_amount'] ?? 0));
                $daysLate = max(0, (int) floor(($todayTs - strtotime((string) $t['due_date'])) / 86400));
                if ($mode !== 'broadcast_unpaid') {
                    $prefixLbl = $mode === 'broadcast_overdue_prev' ? 'TUNGGAKAN BULAN LALU' : ($mode === 'broadcast_overdue_current' ? 'LEWAT JATUH TEMPO BULAN INI' : 'PERINGATAN TUNGGAKAN');
                    $msg = "Halo {$t['full_name']}, {$prefixLbl} tagihan internet {$t['invoice_no']} (Periode {$t['billing_period']}) telah melewati jatuh tempo {$t['due_date']} (Telat {$daysLate} hari). Sisa tagihan: Rp " . number_format($rem, 0, ',', '.') . ". Mohon segera lunasi agar layanan tidak diisolir otomatis. Terima kasih.";
                    $tplCode = 'OVERDUE_WARNING';
                } else {
                    $msg = $this->notifier->renderTemplate('REMINDER_DUE', [
                        'nama' => $t['full_name'],
                        'invoice_no' => $t['invoice_no'],
                        'periode' => $t['billing_period'],
                        'paket' => $t['package_name'] ?? 'Internet Fiber',
                        'total' => number_format($rem, 0, ',', '.'),
                        'jatuh_tempo' => $t['due_date'],
                    ]);
                    $tplCode = 'REMINDER_DUE';
                }
                $rWa = $this->notifier->sendWhatsApp((int) $t['customer_id'], $t['full_name'], $t['phone'], $msg, $tplCode);
                if (($rWa['status'] ?? '') === 'delivered') {
                    $sent++;
                } else {
                    $failed++;
                }
            }
            $scopeLbl = ($area !== '' && $area !== 'all') ? " (Area {$area})" : '';
            $typeLbl = match ($mode) {
                'broadcast_overdue_prev'    => 'menunggak dari bulan lalu',
                'broadcast_overdue_current' => 'lewat jatuh tempo bulan ini',
                'broadcast_overdue'         => 'menunggak',
                default                     => 'belum bayar',
            };
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'WA_BROADCAST', "Broadcast pengingat tagihan: {$sent} terkirim, {$failed} gagal ({$typeLbl}{$scopeLbl})");
            Response::ok(['sent' => $sent, 'failed' => $failed], "Broadcast WhatsApp selesai: {$sent} terkirim, {$failed} gagal ({$typeLbl}{$scopeLbl}).");
        }

        $phone = trim((string) ($in['phone'] ?? ''));
        $message = trim((string) ($in['message'] ?? ''));
        $recipient = trim((string) ($in['recipient_name'] ?? 'Pelanggan'));
        $customerId = !empty($in['customer_id']) ? (int) $in['customer_id'] : null;

        if ($phone === '' || $message === '') {
            Response::error('Nomor WhatsApp dan isi pesan wajib diisi.');
        }

        $res = $this->notifier->sendWhatsApp($customerId, $recipient, $phone, $message, $in['template_code'] ?? 'CUSTOM');
        if (($res['status'] ?? '') !== 'delivered') {
            Response::error('Gagal mengirim WhatsApp: ' . ($res['error'] ?: 'Provider gateway menolak / belum dikonfigurasi.'), 422);
        }
        Response::ok($res, "Pesan WhatsApp berhasil dikirim ke {$res['phone']}.");
    }

    // --- SETTINGS, BRANDING, STAFF & AUDIT ---
    public function getSettings(array $actor = [], ?int $popScope = null): never
    {
        $settings = $this->notifier->getSettings();
        $isAdmin = in_array((string) ($actor['role'] ?? ''), ['superadmin', 'admin'], true);
        $isGlobalSuper = (($actor['role'] ?? '') === 'superadmin' && empty($actor['pop_id']));
        if (!$isAdmin) {
            foreach (['wa_gateway_token', 'payment_gateway_api_key', 'tripay_private_key', 'tripay_api_key', 'midtrans_server_key', 'xendit_secret_key', 'duitku_api_key'] as $sk) {
                if (!empty($settings[$sk])) {
                    $settings[$sk] = '••••••••';
                }
            }
        }
        $branding = $this->branding->getConfig();
        $sampleInv = $this->db->queryOne('SELECT id, invoice_no FROM invoices ORDER BY id DESC LIMIT 1');
        $samplePromise = $this->db->queryOne('SELECT id, letter_no FROM payment_promises ORDER BY id DESC LIMIT 1');

        $uWhere = '';
        $uParams = [];
        if (!$isGlobalSuper && !empty($actor['pop_id'])) {
            $uWhere = ' WHERE u.pop_id = :upid';
            $uParams[':upid'] = (int) $actor['pop_id'];
        } elseif ($popScope) {
            $uWhere = ' WHERE (u.pop_id = :upid OR u.pop_id IS NULL)';
            $uParams[':upid'] = $popScope;
        }
        $users = $this->db->query(
            "SELECT u.id, u.username, u.full_name, u.email, u.role, u.phone, u.avatar_color, u.pop_id, u.is_active, u.last_login, u.created_at,
                    p.code AS pop_code, p.name AS pop_name,
                    e.id AS employee_id, e.employee_code, e.position AS employee_position, e.base_salary AS employee_base_salary
             FROM users u
             LEFT JOIN pops p ON p.id = u.pop_id
             LEFT JOIN employees e ON e.user_id = u.id{$uWhere}
             ORDER BY u.id ASC",
            $uParams
        );
        $empWhere = (!$isGlobalSuper && !empty($actor['pop_id']))
            ? ' AND pop_id = :epid'
            : ($popScope ? ' AND (pop_id = :epid OR pop_id IS NULL)' : '');
        $empParams = (!$isGlobalSuper && !empty($actor['pop_id']))
            ? [':epid' => (int) $actor['pop_id']]
            : ($popScope ? [':epid' => $popScope] : []);
        $unlinkedEmployees = $this->db->query(
            "SELECT id, employee_code, full_name, position, department, phone, email, pop_id
             FROM employees
             WHERE (user_id IS NULL OR user_id = 0) AND COALESCE(status, 'active') != 'terminated'{$empWhere}
             ORDER BY full_name ASC",
            $empParams
        );
        $audits = $this->db->query('SELECT * FROM audit_logs ORDER BY id DESC LIMIT 60');
        Response::ok([
            'settings' => $settings,
            'branding' => $branding,
            'can_edit_settings' => $isAdmin,
            'can_create_superadmin' => $isGlobalSuper,
            'sample_invoice_id' => (int) ($sampleInv['id'] ?? 0),
            'sample_invoice_no' => $sampleInv['invoice_no'] ?? '',
            'sample_promise_id' => (int) ($samplePromise['id'] ?? 0),
            'users' => $users,
            'unlinked_employees' => $unlinkedEmployees,
            'roles_matrix' => $this->auth->getRoleMatrix(),
            'module_catalog' => \App\Core\Auth::MODULE_CATALOG,
            'audits' => $audits,
            'system' => [
                'php_version' => PHP_VERSION,
                'db_driver' => strtoupper($this->db->driver()),
                'server_time' => date('Y-m-d H:i:s'),
            ],
        ]);
    }

    public function systemGuide(?int $popScope = null): never
    {
        $force = !empty($_GET['refresh']) && $_GET['refresh'] === '1';
        $guide = new SystemGuideService($this->db);
        Response::ok($guide->getGuidePayload($popScope, $force));
    }

    public function getBranding(): never
    {
        Response::ok($this->branding->getConfig());
    }

    public function saveBranding(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        $in = Response::input();
        $payload = is_array($in['branding'] ?? null) ? $in['branding'] : $in;
        $cfg = $this->branding->saveStyleSettings($payload);
        $this->auth->audit(
            (int) $actor['id'],
            $actor['full_name'],
            'BRANDING_UPDATE',
            "Memperbarui gaya Logo (App: {$cfg['app_logo_height']}px [{$cfg['app_logo_mode']}], Dokumen/Invoice: {$cfg['invoice_logo_height']}px [Posisi: {$cfg['invoice_logo_position']}])"
        );
        Response::ok($cfg, 'Pengaturan Logo Aplikasi & Logo Invoice berhasil disimpan!');
    }

    public function uploadBrandingLogo(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        $slot = trim((string) ($_POST['slot'] ?? $_GET['slot'] ?? ''));
        $dataUri = null;
        $fileName = null;
        $file = null;

        if (!empty($_FILES['logo'])) {
            $file = $_FILES['logo'];
            $fileName = (string) ($file['name'] ?? '');
        } else {
            $in = Response::input();
            if ($slot === '') {
                $slot = trim((string) ($in['slot'] ?? ''));
            }
            $dataUri = isset($in['data_uri']) ? (string) $in['data_uri'] : null;
            $fileName = isset($in['filename']) ? (string) $in['filename'] : null;
        }

        try {
            $res = $this->branding->uploadLogo($slot, $file, $dataUri, $fileName);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }

        $label = match ($slot) {
            'app_logo'     => 'Logo Aplikasi',
            'invoice_logo' => 'Logo Invoice & Dokumen Cetak',
            'app_favicon'  => 'Favicon Browser',
            default        => $slot,
        };
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'BRANDING_LOGO_UPLOAD', "Mengunggah {$label} ({$res['url']})");
        Response::ok($res, "{$label} berhasil diunggah dan langsung aktif!");
    }

    public function deleteBrandingLogo(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        $in = Response::input();
        $slot = trim((string) ($in['slot'] ?? $_GET['slot'] ?? ''));
        try {
            $res = $this->branding->deleteLogo($slot);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'BRANDING_LOGO_RESET', "Mereset logo slot {$slot} ke default");
        Response::ok($res, 'Logo berhasil direset ke tampilan default.');
    }

    public function copyAppLogoToInvoice(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        try {
            $res = $this->branding->copyAppLogoToInvoice();
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'BRANDING_LOGO_COPY', 'Menyalin Logo Aplikasi ke slot Logo Invoice');
        Response::ok($res, 'Logo Aplikasi berhasil disalin ke Logo Invoice!');
    }

    public function saveSettings(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        $in = Response::input();
        $items = $in['settings'] ?? $in;
        if (!is_array($items)) {
            Response::error('Format pengaturan tidak valid.');
        }

        $now = date('Y-m-d H:i:s');
        foreach ($items as $k => $v) {
            if (!is_string($k) || is_array($v)) {
                continue;
            }
            $val = (string) $v;
            if ($k === 'ppn_rate') {
                $val = (string) max(0, min(100, (float) $val));
            }
            $exists = $this->db->queryOne('SELECT setting_key FROM settings WHERE setting_key = :k', [':k' => $k]);
            if ($exists) {
                $this->db->update('settings', ['setting_value' => $val, 'updated_at' => $now], 'setting_key = :k', [':k' => $k]);
            } else {
                $group = str_starts_with($k, 'wa_') ? 'whatsapp' : 'general';
                $this->db->insert('settings', ['setting_key' => $k, 'setting_value' => $val, 'setting_group' => $group, 'updated_at' => $now]);
            }
        }
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SETTINGS_UPDATE', 'Memperbarui konfigurasi sistem & billing ISP');
        Response::ok(null, 'Pengaturan sistem berhasil disimpan.');
    }

    public function createUser(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        $in = Response::input();
        $username = trim((string) ($in['username'] ?? ''));
        $fullName = trim((string) ($in['full_name'] ?? ''));
        $email = trim((string) ($in['email'] ?? ''));
        $password = (string) ($in['password'] ?? '');
        if ($username === '' || $fullName === '' || $email === '' || strlen($password) < 6) {
            Response::error('Username, nama, email, dan password minimal 6 karakter wajib diisi.', 400);
        }
        $dupUser = $this->db->queryOne('SELECT id FROM users WHERE LOWER(username) = LOWER(:u) OR LOWER(email) = LOWER(:e)', [':u' => $username, ':e' => $email]);
        if ($dupUser) {
            Response::error("Username '{$username}' atau email '{$email}' sudah terdaftar.", 400);
        }
        try {
            \App\Core\TenantContext::checkQuota($this->db, 'users');
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 402);
        }

        $isGlobalSuper = (($actor['role'] ?? '') === 'superadmin' && empty($actor['pop_id']));
        $rawRole = (string) ($in['role'] ?? 'admin');
        if ($rawRole === 'superadmin' && !$isGlobalSuper) {
            Response::error('Hanya Superadmin Pusat yang dapat membuat akun Superadmin.', 403);
        }
        $allRoles = array_keys(\App\Core\Auth::DEFAULT_ROLES);
        $allowedRoles = $isGlobalSuper
            ? $allRoles
            : array_values(array_diff($allRoles, ['superadmin']));
        $role = in_array($rawRole, $allowedRoles, true) ? $rawRole : 'admin';

        $popId = (!empty($actor['pop_id']) && ($actor['role'] ?? '') !== 'superadmin')
            ? (int) $actor['pop_id']
            : (!empty($in['pop_id']) ? (int) $in['pop_id'] : null);

        $phone = trim((string) ($in['phone'] ?? ''));
        $id = $this->db->insert('users', [
            'username' => $username,
            'full_name' => $fullName,
            'email' => $email,
            'password_hash' => password_hash($password, PASSWORD_BCRYPT),
            'role' => $role,
            'phone' => $phone,
            'pop_id' => $popId,
            'avatar_color' => '#00d4ff',
            'is_active' => 1,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        // 2-way sync with Payroll (employees table): link existing employee OR auto-register when sync_payroll is set
        $linkedEmployeeId = null;
        $linkEmpId = !empty($in['link_employee_id']) ? (int) $in['link_employee_id'] : 0;
        if ($linkEmpId > 0) {
            $empRow = $this->db->queryOne('SELECT id, pop_id, user_id FROM employees WHERE id = :id', [':id' => $linkEmpId]);
            if ($empRow && empty($empRow['user_id'])) {
                $this->db->update('employees', [
                    'user_id' => $id,
                    'email' => $email,
                    'phone' => $phone !== '' ? $phone : null,
                ], 'id = :id', [':id' => $linkEmpId]);
                $linkedEmployeeId = $linkEmpId;
            }
        } elseif (!empty($in['sync_payroll'])) {
            $roleMeta = match ($role) {
                'superadmin' => ['Pimpinan / Owner', 'Manajemen'],
                'admin' => ['Admin Billing', 'Administrasi & Billing'],
                'noc' => ['NOC Engineer', 'Jaringan & NOC'],
                'finance' => ['Finance / Kasir', 'Keuangan'],
                'collector' => ['Collector / Penagih', 'Penagihan'],
                'sales' => ['Sales / Marketing', 'Sales & Marketing'],
                'cs' => ['Customer Service', 'Layanan Pelanggan'],
                'technician' => ['Teknisi Lapangan', 'Teknisi Lapangan'],
                'koordinator' => ['Koordinator Wilayah', 'Operasional & Wilayah'],
                default => ['Teknisi Lapangan', 'Teknisi Lapangan'],
            };
            $position = trim((string) ($in['position'] ?? '')) ?: $roleMeta[0];
            $department = trim((string) ($in['department'] ?? '')) ?: $roleMeta[1];
            $baseSalary = max(0.0, (float) ($in['base_salary'] ?? 0));
            $seq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM employees')['m'] ?? 0)) + 1;
            $empCode = 'EMP-' . date('Y') . '-' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
            while ($this->db->queryOne('SELECT id FROM employees WHERE employee_code = :c', [':c' => $empCode])) {
                $seq++;
                $empCode = 'EMP-' . date('Y') . '-' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
            }
            $linkedEmployeeId = $this->db->insert('employees', [
                'employee_code' => $empCode,
                'user_id' => $id,
                'full_name' => $fullName,
                'email' => $email,
                'phone' => $phone,
                'department' => $department,
                'position' => $position,
                'employment_type' => 'Tetap',
                'pop_id' => $popId ?: 1,
                'bank_name' => strtoupper(trim((string) ($in['bank_name'] ?? 'BCA'))) ?: 'BCA',
                'bank_account' => trim((string) ($in['bank_account'] ?? '')),
                'bank_holder' => $fullName,
                'base_salary' => $baseSalary,
                'join_date' => date('Y-m-d'),
                'status' => 'active',
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'USER_CREATE', "Menambah akun login {$username} ({$fullName})" . ($linkedEmployeeId ? ' + Sinkron Payroll' : ''), 'user', $id);
        $msg = $linkedEmployeeId
            ? 'Akun login staff berhasil dibuat dan otomatis tersinkron ke Daftar Gaji.'
            : 'Akun login staff baru berhasil dibuat.';
        Response::ok(['id' => $id, 'employee_id' => $linkedEmployeeId], $msg);
    }

    public function toggleUserActive(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        $in = Response::input();
        $id = (int) ($in['id'] ?? 0);
        if ($id <= 0) {
            Response::error('ID akun staff tidak valid.', 400);
        }
        if ($id === (int) $actor['id']) {
            Response::error('Tidak dapat menonaktifkan akun yang sedang Anda gunakan.', 422);
        }
        $target = $this->db->queryOne('SELECT id, username, full_name, role, pop_id, is_active FROM users WHERE id = :id', [':id' => $id]);
        if (!$target) {
            Response::error('Akun staff tidak ditemukan.', 404);
        }
        $isGlobalSuper = (($actor['role'] ?? '') === 'superadmin' && empty($actor['pop_id']));
        if (($target['role'] ?? '') === 'superadmin' && !$isGlobalSuper) {
            Response::error('Hanya Superadmin Pusat yang dapat mengubah status akun Superadmin.', 403);
        }
        if (!$isGlobalSuper && !empty($actor['pop_id']) && (int) ($target['pop_id'] ?? 0) !== (int) $actor['pop_id']) {
            Response::error('Anda hanya dapat mengelola akun staff pada POP Anda.', 403);
        }
        $nextActive = ((int) ($target['is_active'] ?? 1)) === 1 ? 0 : 1;
        $this->db->update('users', ['is_active' => $nextActive], 'id = :id', [':id' => $id]);
        $statusLabel = $nextActive === 1 ? 'diaktifkan kembali' : 'dinonaktifkan';
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'USER_STATUS', "Akun staff {$target['username']} ({$target['full_name']}) {$statusLabel}", 'user', $id);
        Response::ok(['id' => $id, 'is_active' => $nextActive], "Akun staff {$target['username']} berhasil {$statusLabel}.");
    }

    public function updateUserRole(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        $in = Response::input();
        $id = (int) ($in['id'] ?? 0);
        if ($id <= 0) {
            Response::error('ID akun staff tidak valid.', 400);
        }
        if ($id === (int) $actor['id']) {
            Response::error('Tidak dapat mengubah role akun yang sedang Anda gunakan sendiri.', 422);
        }
        $target = $this->db->queryOne('SELECT id, username, full_name, role, pop_id FROM users WHERE id = :id', [':id' => $id]);
        if (!$target) {
            Response::error('Akun staff tidak ditemukan.', 404);
        }
        $isGlobalSuper = (($actor['role'] ?? '') === 'superadmin' && empty($actor['pop_id']));
        $rawRole = trim((string) ($in['role'] ?? ''));
        $allowedRoles = $isGlobalSuper
            ? array_keys(\App\Core\Auth::DEFAULT_ROLES)
            : array_values(array_diff(array_keys(\App\Core\Auth::DEFAULT_ROLES), ['superadmin']));
        if (!in_array($rawRole, $allowedRoles, true)) {
            Response::error('Role akses tidak valid atau memerlukan wewenang Superadmin Pusat.', 403);
        }
        if (($target['role'] ?? '') === 'superadmin' && !$isGlobalSuper) {
            Response::error('Hanya Superadmin Pusat yang dapat mengubah role akun Superadmin.', 403);
        }
        if (!$isGlobalSuper && !empty($actor['pop_id']) && (int) ($target['pop_id'] ?? 0) !== (int) $actor['pop_id']) {
            Response::error('Anda hanya dapat mengelola akun staff pada POP Anda.', 403);
        }

        $upd = ['role' => $rawRole];
        if (array_key_exists('pop_id', $in) && ($isGlobalSuper || empty($actor['pop_id']))) {
            $upd['pop_id'] = !empty($in['pop_id']) ? (int) $in['pop_id'] : null;
        }
        $this->db->update('users', $upd, 'id = :id', [':id' => $id]);
        $this->auth->audit(
            (int) $actor['id'],
            $actor['full_name'],
            'USER_ROLE_UPDATE',
            "Mengubah role @{$target['username']} ({$target['full_name']}) dari " . strtoupper((string) $target['role']) . ' → ' . strtoupper($rawRole),
            'user',
            $id
        );
        Response::ok(['id' => $id, 'role' => $rawRole], "Role akses @{$target['username']} diperbarui ke " . strtoupper($rawRole) . '.');
    }

    public function getRolesMatrix(): never
    {
        Response::ok([
            'roles_matrix'   => $this->auth->getRoleMatrix(),
            'module_catalog' => \App\Core\Auth::MODULE_CATALOG,
        ]);
    }

    public function saveRolesMatrix(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        $in = Response::input();
        $reset = !empty($in['reset_default']);
        $matrix = is_array($in['matrix'] ?? null) ? $in['matrix'] : [];
        $updated = $this->auth->saveRoleMatrix($matrix, $reset);
        $this->auth->audit(
            (int) $actor['id'],
            $actor['full_name'],
            'RBAC_MATRIX_UPDATE',
            $reset ? 'Mereset matriks izin role akses ke pengaturan default pabrik' : 'Memperbarui matriks izin modul pada Role Akses Default'
        );
        Response::ok([
            'roles_matrix'   => $updated,
            'module_catalog' => \App\Core\Auth::MODULE_CATALOG,
        ], $reset ? 'Role akses berhasil direset ke konfigurasi default.' : 'Matriks izin role akses berhasil disimpan!');
    }

    // --- CUSTOMER SELF-SERVICE PORTAL API ---
    public function portalLogin(): never
    {
        $in = Response::input();
        $identifier = trim((string) ($in['identifier'] ?? ''));
        $pin = trim((string) ($in['pin'] ?? ''));
        if ($identifier === '' || $pin === '') {
            Response::error('Masukkan ID Pelanggan / No HP dan PIN Portal Anda.');
        }

        $rateKey = \App\Core\RateLimiter::clientIp() . '|' . strtolower($identifier);
        $retry = \App\Core\RateLimiter::retryAfter('portal_login', $rateKey, 10, 300);
        if ($retry > 0) {
            Response::error("Terlalu banyak percobaan masuk gagal. Silakan tunggu {$retry} detik.", 429);
        }

        $cleanPhone = preg_replace('/[^0-9]/', '', $identifier);
        if (str_starts_with($cleanPhone, '0')) {
            $cleanPhone = '62' . substr($cleanPhone, 1);
        }

        $cust = $this->db->queryOne(
            'SELECT * FROM customers WHERE (customer_code = :id OR phone = :ph OR email = :em) AND portal_pin = :pin LIMIT 1',
            [':id' => $identifier, ':ph' => $cleanPhone ?: $identifier, ':em' => $identifier, ':pin' => $pin]
        );
        if (!$cust) {
            \App\Core\RateLimiter::hit('portal_login', $rateKey, 300);
            Response::error('ID Pelanggan / Nomor HP atau PIN tidak cocok.', 401);
        }

        \App\Core\RateLimiter::clear('portal_login', $rateKey);
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            @session_regenerate_id(true);
        }
        $_SESSION['portal_customer_id'] = (int) $cust['id'];
        Response::ok(['customer_id' => (int) $cust['id'], 'full_name' => $cust['full_name']], 'Selamat datang di Portal Pelanggan!');
    }

    public function portalDashboard(): never
    {
        $cid = (int) ($_SESSION['portal_customer_id'] ?? 0);
        if ($cid <= 0) {
            Response::error('Silakan login ke Portal Pelanggan terlebih dahulu.', 401);
        }

        $customer = $this->db->queryOne(
            "SELECT c.*, p.name AS package_name, p.speed_down_mbps, p.speed_up_mbps, p.price AS package_price,
                    o.code AS odp_code, o.area AS odp_area
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id
             LEFT JOIN odp_nodes o ON o.id = c.odp_id
             WHERE c.id = :id",
            [':id' => $cid]
        );
        $invoices = $this->db->query(
            "SELECT i.*,
                    COALESCE((SELECT SUM(pay.amount) FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'pending'), 0) AS pending_amount
             FROM invoices i
             WHERE i.customer_id = :id
             ORDER BY i.billing_period DESC, i.id DESC LIMIT 12",
            [':id' => $cid]
        );
        foreach ($invoices as &$invRow) {
            $tot = (float) ($invRow['total_amount'] ?? 0);
            $paid = (float) ($invRow['paid_amount'] ?? 0);
            $pend = round((float) ($invRow['pending_amount'] ?? 0), 2);
            $rem = max(0.0, round($tot - $paid, 2));
            $invRow['remaining_amount'] = $rem;
            $invRow['pending_amount'] = $pend;
            $invRow['claimable_remaining'] = max(0.0, round($rem - $pend, 2));
        }
        unset($invRow);
        $paymentSubmissions = $this->db->query(
            "SELECT pay.id, pay.receipt_no, pay.invoice_id, pay.amount, pay.method, pay.proof_url, pay.sender_name, pay.transfer_bank,
                    COALESCE(pay.validation_status, 'validated') AS validation_status,
                    COALESCE(pay.source_type, 'collector') AS source_type,
                    pay.cancel_reason, pay.paid_at, pay.validated_at, i.invoice_no
             FROM payments pay
             JOIN invoices i ON i.id = pay.invoice_id
             WHERE pay.customer_id = :id
             ORDER BY pay.id DESC LIMIT 15",
            [':id' => $cid]
        );
        $tickets = $this->db->query('SELECT * FROM tickets WHERE customer_id = :id ORDER BY id DESC LIMIT 10', [':id' => $cid]);
        $settings = $this->notifier->getSettings();
        $effPayMode = (!empty($customer['payment_mode']) && $customer['payment_mode'] !== 'inherit')
            ? (string) $customer['payment_mode']
            : (string) ($settings['cycle_default_payment_mode'] ?? 'prepaid');
        $effCycleType = (!empty($customer['billing_cycle_type']) && $customer['billing_cycle_type'] !== 'inherit')
            ? (string) $customer['billing_cycle_type']
            : (string) ($settings['cycle_default_type'] ?? 'fixed_date');
        $effPayMethod = (!empty($customer['default_payment_method']) && $customer['default_payment_method'] !== 'inherit')
            ? (string) $customer['default_payment_method']
            : (string) ($settings['cycle_default_payment_method'] ?? 'gateway_qris');
        $effIsolirTime = !empty($customer['isolir_time']) ? (string) $customer['isolir_time'] : (string) ($settings['cycle_isolir_time'] ?? '23:59');

        Response::ok([
            'customer' => $customer,
            'invoices' => $invoices,
            'payment_submissions' => $paymentSubmissions,
            'tickets' => $tickets,
            'billing_rule' => [
                'cycle_type' => $effCycleType,
                'payment_mode' => $effPayMode,
                'payment_method' => $effPayMethod,
                'payment_method_label' => \App\Services\SmartBillingCycleService::paymentMethodLabel($effPayMethod),
                'preferred_gateway_channel' => \App\Services\SmartBillingCycleService::defaultGatewayChannelForMethod($effPayMethod),
                'isolir_time' => $effIsolirTime,
            ],
            'isp' => [
                'name' => $settings['isp_name'] ?? 'VizBill',
                'phone' => $settings['isp_phone'] ?? '',
                'whatsapp' => $settings['isp_whatsapp'] ?? '',
                'bank_primary' => $settings['bank_primary'] ?? '',
                'bank_secondary' => $settings['bank_secondary'] ?? '',
            ],
            'branding' => $this->branding->getConfig(),
        ]);
    }

    public function portalPay(): never
    {
        $cid = (int) ($_SESSION['portal_customer_id'] ?? 0);
        if ($cid <= 0) {
            Response::error('Unauthorized', 401);
        }
        $in = Response::input();
        $invId = (int) ($in['invoice_id'] ?? 0);
        $inv = $this->db->queryOne('SELECT * FROM invoices WHERE id = :id AND customer_id = :cid', [':id' => $invId, ':cid' => $cid]);
        if (!$inv) {
            Response::error('Tagihan tidak ditemukan.', 404);
        }
        if (in_array((string) ($inv['status'] ?? ''), ['written_off', 'cancelled', 'void'], true)) {
            Response::error('Tagihan ini sudah ditutup/dihapus buku karena layanan berhenti permanen.', 422);
        }
        $method = trim((string) ($in['method'] ?? 'QRIS Otomatis'));
        $res = $this->billing->payInvoice($invId, $method, 'Portal Pelanggan Self-Service', 'Auto Payment Gateway', 'Dibayar mandiri via Portal Pelanggan', null, null, 'validated', ['source_type' => 'gateway']);
        Response::ok($res, 'Pembayaran berhasil diverifikasi otomatis! ' . ($res['auto_reactivated'] ? 'Layanan internet Anda telah aktif kembali!' : 'Terima kasih.'));
    }

    public function portalUploadProof(): never
    {
        $cid = (int) ($_SESSION['portal_customer_id'] ?? 0);
        if ($cid <= 0) {
            Response::error('Sesi Portal Pelanggan berakhir. Silakan login kembali.', 401);
        }

        $in = !empty($_POST) ? $_POST : Response::input();
        $invId = (int) ($in['invoice_id'] ?? 0);
        if ($invId <= 0) {
            Response::error('Pilih invoice yang ingin dikonfirmasi.', 422);
        }
        $inv = $this->db->queryOne(
            'SELECT i.*, c.full_name FROM invoices i JOIN customers c ON c.id = i.customer_id WHERE i.id = :id AND i.customer_id = :cid',
            [':id' => $invId, ':cid' => $cid]
        );
        if (!$inv) {
            Response::error('Tagihan tidak ditemukan pada akun Anda.', 404);
        }
        if (($inv['status'] ?? '') === 'paid') {
            Response::error('Tagihan ini sudah berstatus LUNAS.', 422);
        }
        if (in_array((string) ($inv['status'] ?? ''), ['written_off', 'cancelled', 'void'], true)) {
            Response::error('Tagihan ini sudah ditutup/dihapus buku karena layanan berhenti permanen.', 422);
        }

        $amount = isset($in['amount']) && (float) $in['amount'] > 0 ? (float) $in['amount'] : null;
        $method = trim((string) ($in['method'] ?? 'Transfer Bank')) ?: 'Transfer Bank';
        $senderName = trim((string) ($in['sender_name'] ?? ''));
        $transferBank = trim((string) ($in['transfer_bank'] ?? ''));
        $refNo = trim((string) ($in['payment_ref'] ?? ''));
        $notes = trim((string) ($in['notes'] ?? ''));
        if ($transferBank === '' || $senderName === '') {
            Response::error('Bank / E-Wallet pengirim dan Nama pengirim rekening wajib diisi.', 422);
        }

        $fullNotes = $notes ?: ("Konfirmasi transfer {$transferBank} a.n {$senderName}" . ($refNo !== '' ? " (Ref: {$refNo})" : ''));
        try {
            $res = $this->billing->payInvoice(
                $invId,
                $method,
                'Client Area (Konfirmasi)',
                $refNo !== '' ? mb_substr($refNo, 0, 100) : 'Client Area',
                $fullNotes,
                null,
                $amount,
                'pending',
                [
                    'source_type'   => 'client_area',
                    'proof_url'     => '',
                    'sender_name'   => $senderName,
                    'transfer_bank' => $transferBank,
                ]
            );
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }

        Response::ok($res, "Konfirmasi transfer {$res['receipt_no']} sebesar Rp " . number_format((float) $res['amount'], 0, ',', '.') . ' berhasil dikirim dan menunggu validasi Admin!');
    }

    public function portalCreateTicket(): never
    {
        $cid = (int) ($_SESSION['portal_customer_id'] ?? 0);
        if ($cid <= 0) {
            Response::error('Unauthorized', 401);
        }
        $cust = $this->db->queryOne('SELECT status FROM customers WHERE id = :id', [':id' => $cid]);
        if ($cust && ($cust['status'] ?? '') === 'terminated') {
            Response::error('Akun Anda berstatus Stop Permanen. Hubungi Admin/CS jika ingin mengajukan aktivasi ulang.', 422);
        }
        $in = Response::input();
        $subject = trim((string) ($in['subject'] ?? ''));
        if ($subject === '') {
            Response::error('Judul keluhan wajib diisi.');
        }
        $seq = ((int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM tickets')['c'] ?? 0)) + 1;
        $tktNo = 'TKT-' . date('Ymd') . '-' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
        $id = $this->db->insert('tickets', [
            'ticket_no' => $tktNo,
            'customer_id' => $cid,
            'category' => trim((string) ($in['category'] ?? 'Gangguan Koneksi')),
            'subject' => $subject,
            'description' => trim((string) ($in['description'] ?? '')),
            'priority' => 'high',
            'status' => 'open',
            'assigned_to' => 'NOC Helpdesk',
            'sla_deadline' => date('Y-m-d H:i:s', strtotime('+6 hours')),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        Response::ok(['id' => $id, 'ticket_no' => $tktNo], "Laporan gangguan {$tktNo} telah diterima tim NOC kami.");
    }

    public function getVoucherFinanceData(?int $popScope = null, array $opts = []): array
    {
        return $this->voucherFinance->getOverview($popScope, $opts);
    }

    public function voucherFinance(?int $popScope = null): never
    {
        $data = $this->voucherFinance->getOverview($popScope, [
            'period'     => $_GET['period'] ?? date('Y-m'),
            'date_from'  => $_GET['date_from'] ?? '',
            'date_to'    => $_GET['date_to'] ?? '',
            'pop_filter' => $_GET['pop_filter'] ?? 'all',
            'channel'    => $_GET['channel'] ?? 'all',
            'reseller'   => $_GET['reseller'] ?? 'all',
            'package_id' => $_GET['package_id'] ?? 'all',
            'q'          => $_GET['q'] ?? '',
        ]);
        Response::ok($data);
    }

    public function voucherFinanceResellerVouchers(?int $popScope = null): never
    {
        $rid = (int) ($_GET['reseller_id'] ?? 0);
        $rname = trim((string) ($_GET['reseller_name'] ?? ''));
        try {
            Response::ok($this->voucherFinance->getResellerVouchersDetail($popScope, $rid, $rname));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function addVoucherExpense(array $actor, ?int $popScope = null): never
    {
        try {
            $res = $this->voucherFinance->addVoucherExpense(Response::input(), $actor, $popScope);
            Response::ok($res, "Pengeluaran voucher {$res['expense_no']} (Rp " . number_format((float) $res['amount'], 0, ',', '.') . ') berhasil dicatat.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function exportVoucherFinanceCsv(?int $popScope = null): never
    {
        $data = $this->voucherFinance->getOverview($popScope, [
            'period'     => $_GET['period'] ?? date('Y-m'),
            'date_from'  => $_GET['date_from'] ?? '',
            'date_to'    => $_GET['date_to'] ?? '',
            'pop_filter' => $_GET['pop_filter'] ?? 'all',
            'channel'    => $_GET['channel'] ?? 'all',
            'reseller'   => $_GET['reseller'] ?? 'all',
            'package_id' => $_GET['package_id'] ?? 'all',
            'q'          => $_GET['q'] ?? '',
        ]);
        $rows = array_map(static fn (array $r): array => [
            $r['tx_date'] ?? '',
            $r['ref_no'] ?? '',
            $r['title'] ?? '',
            $r['partner'] ?? '',
            $r['channel_label'] ?? '',
            (int) ($r['qty'] ?? 0),
            (float) ($r['gross'] ?? 0),
            (float) ($r['commission'] ?? 0),
            (float) ($r['net_amount'] ?? 0),
            $r['status_label'] ?? '',
        ], $data['ledger'] ?? []);
        Response::csv(
            'vizbill_keuangan_voucher_' . date('Ymd') . '.csv',
            ['Tanggal', 'Referensi', 'Keterangan', 'Mitra / Kanal', 'Metode', 'Qty Voucher', 'Bruto', 'Komisi Mitra', 'Net Kas ISP', 'Status'],
            $rows
        );
    }

    public function voucherMonitor(?int $popScope = null): never
    {
        $data = $this->voucherMonitor->getMonitorData($popScope, [
            'tab'        => $_GET['tab'] ?? 'online',
            'channel'    => $_GET['channel'] ?? 'all',
            'router_id'  => $_GET['router_id'] ?? 'all',
            'batch'      => $_GET['batch'] ?? 'all',
            'package_id' => $_GET['package_id'] ?? 'all',
            'reseller'   => $_GET['reseller'] ?? 'all',
            'q'          => $_GET['q'] ?? '',
        ]);
        Response::ok($data);
    }

    public function voucherDetail(): never
    {
        $id = (int) ($_GET['id'] ?? 0);
        try {
            Response::ok($this->voucherMonitor->getVoucherDetail($id));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function voucherKick(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? ($in['voucher_id'] ?? 0));
        $reason = trim((string) ($in['reason'] ?? 'Admin-Kick')) ?: 'Admin-Kick';
        try {
            $res = $this->voucherMonitor->kickVoucher($id, $actor, $reason);
            Response::ok($res, "Sesi voucher {$res['code']} berhasil diputus (CoA Disconnect)!");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function voucherConnect(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? ($in['voucher_id'] ?? 0));
        try {
            $res = $this->voucherMonitor->simulateConnectVoucher($id, $actor);
            $msg = !empty($res['online'])
                ? "Voucher {$res['code']} aktif & online pada MikroTik (IP {$res['ip']})!"
                : "Voucher {$res['code']}: {$res['note']}";
            Response::ok($res, $msg);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function voucherBlock(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? ($in['voucher_id'] ?? 0));
        $reason = trim((string) ($in['reason'] ?? 'Diblokir Admin'));
        try {
            $res = $this->voucherMonitor->blockVoucher($id, $reason, $actor);
            Response::ok($res, "Voucher {$res['code']} telah diblokir & diputus dari jaringan.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function voucherUnblock(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? ($in['voucher_id'] ?? 0));
        try {
            $res = $this->voucherMonitor->unblockVoucher($id, $actor);
            Response::ok($res, "Blokir voucher {$res['code']} dibuka!");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function voucherResetMac(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? ($in['voucher_id'] ?? 0));
        try {
            $res = $this->voucherMonitor->resetMacBinding($id, $actor);
            Response::ok($res, "MAC binding voucher {$res['code']} direset.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function voucherExtend(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? ($in['voucher_id'] ?? 0));
        try {
            $res = $this->voucherMonitor->extendVoucher($id, $in, $actor);
            Response::ok($res, "Voucher {$res['code']} berhasil diperbarui & disinkronkan ke RADIUS!");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function voucherDelete(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? ($in['voucher_id'] ?? 0));
        try {
            $res = $this->voucherMonitor->deleteVoucher($id, $actor);
            Response::ok($res, "Voucher {$res['code']} berhasil dihapus.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function voucherCleanupExpired(array $actor): never
    {
        $res = $this->voucherMonitor->cleanupExpiredSessions($actor);
        Response::ok($res, "Berhasil membersihkan & memutus {$res['cleaned_count']} sesi voucher kadaluarsa.");
    }

    public function voucherBatchAction(array $actor): never
    {
        $in = Response::input();
        $ids = is_array($in['ids'] ?? null) ? $in['ids'] : [];
        $action = (string) ($in['action'] ?? '');
        $reason = (string) ($in['reason'] ?? '');
        try {
            $res = $this->voucherMonitor->batchAction($ids, $action, $actor, $reason);
            Response::ok($res, "Aksi massal ({$res['action']}) berhasil pada {$res['processed']} voucher!");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    // ================= PENJUALAN VOUCHER (RESELLER & KANTOR / SYSTEM) =================

    public function voucherSalesOverview(?int $popScope = null): never
    {
        Response::ok($this->voucherSales->getOverview($popScope, $_GET));
    }

    public function voucherSalesOfficeSell(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        try {
            $res = $this->voucherSales->sellOfficeVoucher($in, $actor, $popScope);
            Response::ok($res, "Berhasil menjual {$res['count']} voucher Kantor/System (Total Rp " . number_format((float) $res['total_amount'], 0, ',', '.') . ').');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function voucherSalesResellerSell(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        try {
            $res = $this->voucherSales->sellToReseller($in, $actor, $popScope);
            Response::ok($res, "Penjualan ke Reseller {$res['reseller_name']} ({$res['batch_code']} • {$res['count']} voucher) berhasil dicatat!");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function voucherSalesConfirm(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? $_GET['id'] ?? 0);
        try {
            $res = $this->voucherSales->markVoucherSoldOrPaid($id, $in, $actor);
            Response::ok($res, "Voucher {$res['code']} berhasil dikonfirmasi Terjual & Lunas!");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function voucherSalesVoid(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? $_GET['id'] ?? 0);
        try {
            $res = $this->voucherSales->voidOfficeSale($id, (string) ($in['reason'] ?? ''), $actor);
            Response::ok($res, "Penjualan voucher {$res['code']} dibatalkan & dikembalikan ke stok Siap Jual.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function voucherSalesSendWa(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? $_GET['id'] ?? 0);
        try {
            $res = $this->voucherSales->sendVoucherWhatsapp($id, (string) ($in['phone'] ?? ''), $actor);
            Response::ok($res, "Kredensial voucher {$res['code']} terkirim ke WA {$res['phone']}.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function voucherSalesBatchDetail(): never
    {
        $bc = trim((string) ($_GET['batch_code'] ?? ''));
        try {
            Response::ok($this->voucherSales->getBatchDetail($bc));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function voucherSalesCsv(?int $popScope = null): never
    {
        $csv = $this->voucherSales->exportCsv($popScope, $_GET);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="penjualan-voucher-' . date('Y-m-d') . '.csv"');
        echo $csv;
        exit;
    }
}
