<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;
use App\Services\BandwidthHelper;
use App\Services\BillingService;
use App\Services\CustomerMonitorService;
use App\Services\SmartBillingCycleService;

class CustomerController
{
    private Database $db;
    private Auth $auth;
    private BillingService $billing;
    private ?SmartBillingCycleService $cycleSvc;
    private ?CustomerMonitorService $custMonitor;

    public function __construct(
        Database $db,
        Auth $auth,
        BillingService $billing,
        ?SmartBillingCycleService $cycleSvc = null,
        ?CustomerMonitorService $custMonitor = null
    ) {
        $this->db = $db;
        $this->auth = $auth;
        $this->billing = $billing;
        $this->cycleSvc = $cycleSvc;
        $this->custMonitor = $custMonitor;
    }

    public function listCustomers(?int $popId = null): never
    {
        $q = trim((string) ($_GET['q'] ?? ''));
        $status = trim((string) ($_GET['status'] ?? ''));
        $area = trim((string) ($_GET['area'] ?? ''));
        $serviceType = trim((string) ($_GET['service_type'] ?? ''));
        $freeOnly = trim((string) ($_GET['free_only'] ?? ''));
        $freeCategory = trim((string) ($_GET['free_category'] ?? ''));
        $onlineOnly = trim((string) ($_GET['online_only'] ?? ''));
        $unpaidOnly = trim((string) ($_GET['unpaid_only'] ?? ''));

        $where = ['1=1'];
        $params = [];

        if ($popId) {
            $where[] = 'c.pop_id = :pid';
            $params[':pid'] = $popId;
        }

        if ($q !== '') {
            $where[] = '(c.full_name LIKE :q OR c.customer_code LIKE :q2 OR c.phone LIKE :q3 OR c.pppoe_username LIKE :q4 OR c.address LIKE :q5 OR c.static_ip LIKE :q6 OR c.mac_address LIKE :q7 OR c.free_reason LIKE :q8 OR c.ont_name LIKE :q9 OR c.ont_serial LIKE :q10)';
            $like = '%' . $q . '%';
            $params[':q'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
            $params[':q5'] = $like;
            $params[':q6'] = $like;
            $params[':q7'] = $like;
            $params[':q8'] = $like;
            $params[':q9'] = $like;
            $params[':q10'] = $like;
        }
        if ($status !== '' && $status !== 'all') {
            if ($status === 'paused') {
                $where[] = "c.status IN ('suspended', 'terminated')";
            } else {
                $where[] = 'c.status = :status';
                $params[':status'] = $status;
            }
        }
        if ($area !== '' && $area !== 'all') {
            $where[] = 'c.area = :area';
            $params[':area'] = $area;
        }
        if ($serviceType !== '' && $serviceType !== 'all' && in_array($serviceType, ['pppoe', 'hotspot', 'dedicated'], true)) {
            $where[] = 'c.service_type = :stype';
            $params[':stype'] = $serviceType;
        }
        if ($freeOnly === '1') {
            $where[] = 'COALESCE(c.is_free, 0) = 1';
        } elseif ($freeOnly === '0') {
            $where[] = 'COALESCE(c.is_free, 0) = 0';
        }
        if ($freeCategory !== '' && $freeCategory !== 'all') {
            $where[] = 'c.free_category = :fcat';
            $params[':fcat'] = $freeCategory;
        }
        if ($onlineOnly === '1') {
            $where[] = "c.status = 'active' AND (EXISTS (SELECT 1 FROM radacct ra WHERE LOWER(ra.username) = LOWER(c.pppoe_username) AND ra.acctstoptime IS NULL) OR (COALESCE(c.bonus_hotspot_enabled, 0) = 1 AND c.bonus_hotspot_username != '' AND EXISTS (SELECT 1 FROM radacct rb WHERE LOWER(rb.username) = LOWER(c.bonus_hotspot_username) AND rb.acctstoptime IS NULL)))";
        }
        $curYm = date('Y-m');
        $monthStart = date('Y-m-01');
        if ($unpaidOnly === '1') {
            $where[] = "EXISTS (SELECT 1 FROM invoices iv WHERE iv.customer_id = c.id AND iv.status IN ('unpaid','overdue','partial'))";
        } elseif ($unpaidOnly === 'overdue_prev') {
            $where[] = "EXISTS (SELECT 1 FROM invoices iv WHERE iv.customer_id = c.id AND iv.status = 'overdue' AND (iv.billing_period < :uop_ym OR (COALESCE(iv.billing_period, '') = '' AND iv.due_date < :uop_ms)))";
            $params[':uop_ym'] = $curYm;
            $params[':uop_ms'] = $monthStart;
        } elseif ($unpaidOnly === 'overdue_current') {
            $where[] = "EXISTS (SELECT 1 FROM invoices iv WHERE iv.customer_id = c.id AND iv.status = 'overdue' AND NOT (iv.billing_period < :uoc_ym OR (COALESCE(iv.billing_period, '') = '' AND iv.due_date < :uoc_ms)))";
            $params[':uoc_ym'] = $curYm;
            $params[':uoc_ms'] = $monthStart;
        }

        $params[':cur_ym_row'] = $curYm;
        $params[':cur_ms_row'] = $monthStart;
        $sql = "SELECT c.*,
                       p.name AS package_name, p.code AS package_code, p.price AS package_price, p.speed_down_mbps, p.speed_up_mbps, p.category AS package_category,
                       r.name AS router_name,
                       o.code AS odp_code, o.name AS odp_name,
                       pop.code AS pop_code, pop.name AS pop_name,
                       (CASE WHEN c.status = 'active' AND (
                           EXISTS (SELECT 1 FROM radacct ra WHERE LOWER(ra.username) = LOWER(c.pppoe_username) AND ra.acctstoptime IS NULL)
                           OR (COALESCE(c.bonus_hotspot_enabled, 0) = 1 AND c.bonus_hotspot_username != '' AND EXISTS (SELECT 1 FROM radacct rb WHERE LOWER(rb.username) = LOWER(c.bonus_hotspot_username) AND rb.acctstoptime IS NULL))
                       ) THEN 1 ELSE 0 END) AS real_is_online,
                       (SELECT COALESCE(SUM(total_amount - paid_amount), 0) FROM invoices i WHERE i.customer_id = c.id AND i.status IN ('unpaid','overdue','partial')) AS unpaid_balance,
                       (SELECT COALESCE(SUM(total_amount - paid_amount), 0) FROM invoices i WHERE i.customer_id = c.id AND i.status = 'overdue' AND (i.billing_period < :cur_ym_row OR (COALESCE(i.billing_period, '') = '' AND i.due_date < :cur_ms_row))) AS overdue_prev_balance,
                       (SELECT COALESCE(SUM(total_amount - paid_amount), 0) FROM invoices i WHERE i.customer_id = c.id AND i.status = 'overdue' AND NOT (i.billing_period < :cur_ym_row OR (COALESCE(i.billing_period, '') = '' AND i.due_date < :cur_ms_row))) AS overdue_curr_balance
                FROM customers c
                LEFT JOIN packages p ON p.id = c.package_id
                LEFT JOIN routers r ON r.id = c.router_id
                LEFT JOIN odp_nodes o ON o.id = c.odp_id
                LEFT JOIN pops pop ON pop.id = c.pop_id
                WHERE " . implode(' AND ', $where) . "
                ORDER BY c.id DESC";

        $rows = $this->db->query($sql, $params);
        $canMoney = $this->auth->canViewMoney();
        foreach ($rows as &$cr) {
            $realOnline = (int) ($cr['real_is_online'] ?? 0) === 1;
            $cr['is_online'] = $realOnline ? 1 : 0;
            if (!$realOnline) {
                $cr['current_rx_mbps'] = 0.0;
                $cr['current_tx_mbps'] = 0.0;
            }
            $cr['has_unpaid'] = (float) ($cr['unpaid_balance'] ?? 0) > 0;
            $cr['has_overdue_prev'] = (float) ($cr['overdue_prev_balance'] ?? 0) > 0;
            $cr['has_overdue_curr'] = (float) ($cr['overdue_curr_balance'] ?? 0) > 0;
            if (!$canMoney) {
                $cr['package_price'] = null;
                $cr['unpaid_balance'] = null;
                $cr['overdue_prev_balance'] = null;
                $cr['overdue_curr_balance'] = null;
                $cr['installation_fee'] = null;
                $cr['booking_fee'] = null;
                $cr['monthly_discount'] = null;
            }
        }
        unset($cr);
        $areas = array_column($this->db->query(
            "SELECT DISTINCT area FROM customers WHERE area IS NOT NULL AND area != ''" . ($popId ? ' AND pop_id = :pid' : '') . " ORDER BY area",
            $popId ? [':pid' => $popId] : []
        ), 'area');

        $modeCounts = $this->db->queryOne(
            "SELECT COUNT(*) AS all_cnt,
                    SUM(CASE WHEN c.service_type = 'pppoe' THEN 1 ELSE 0 END) AS pppoe_cnt,
                    SUM(CASE WHEN c.service_type = 'hotspot' THEN 1 ELSE 0 END) AS hotspot_cnt,
                    SUM(CASE WHEN c.service_type = 'dedicated' THEN 1 ELSE 0 END) AS dedicated_cnt,
                    SUM(CASE WHEN COALESCE(c.is_free, 0) = 1 AND c.status != 'terminated' THEN 1 ELSE 0 END) AS free_cnt,
                    SUM(CASE WHEN c.status = 'active' THEN 1 ELSE 0 END) AS active_cnt,
                    SUM(CASE WHEN c.status = 'active' AND (EXISTS (SELECT 1 FROM radacct ra WHERE LOWER(ra.username) = LOWER(c.pppoe_username) AND ra.acctstoptime IS NULL) OR (COALESCE(c.bonus_hotspot_enabled, 0) = 1 AND c.bonus_hotspot_username != '' AND EXISTS (SELECT 1 FROM radacct rb WHERE LOWER(rb.username) = LOWER(c.bonus_hotspot_username) AND rb.acctstoptime IS NULL))) THEN 1 ELSE 0 END) AS online_cnt,
                    SUM(CASE WHEN c.status = 'isolated' THEN 1 ELSE 0 END) AS isolated_cnt,
                    SUM(CASE WHEN c.status = 'suspended' THEN 1 ELSE 0 END) AS suspended_cnt,
                    SUM(CASE WHEN c.status = 'terminated' THEN 1 ELSE 0 END) AS terminated_cnt,
                    SUM(CASE WHEN c.status IN ('suspended','terminated') THEN 1 ELSE 0 END) AS paused_cnt,
                    SUM(CASE WHEN COALESCE(c.bonus_hotspot_enabled, 0) = 1 AND c.status != 'terminated' THEN 1 ELSE 0 END) AS bonus_hs_cnt,
                    SUM(CASE WHEN EXISTS (SELECT 1 FROM invoices iv WHERE iv.customer_id = c.id AND iv.status IN ('unpaid','overdue','partial')) THEN 1 ELSE 0 END) AS unpaid_cust_cnt,
                    SUM(CASE WHEN EXISTS (SELECT 1 FROM invoices iv WHERE iv.customer_id = c.id AND iv.status = 'overdue' AND (iv.billing_period < :mc_ym OR (COALESCE(iv.billing_period, '') = '' AND iv.due_date < :mc_ms))) THEN 1 ELSE 0 END) AS overdue_prev_cust_cnt,
                    SUM(CASE WHEN EXISTS (SELECT 1 FROM invoices iv WHERE iv.customer_id = c.id AND iv.status = 'overdue' AND NOT (iv.billing_period < :mc_ym OR (COALESCE(iv.billing_period, '') = '' AND iv.due_date < :mc_ms))) THEN 1 ELSE 0 END) AS overdue_curr_cust_cnt,
                    COALESCE(SUM(CASE WHEN c.status = 'active' AND COALESCE(c.is_free, 0) = 0 THEN p.price ELSE 0 END), 0) AS mrr_active
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id" . ($popId ? ' WHERE c.pop_id = :pid' : ''),
            array_merge([':mc_ym' => $curYm, ':mc_ms' => $monthStart], $popId ? [':pid' => $popId] : [])
        );

        $freeSummary = $this->db->queryOne(
            "SELECT COUNT(*) AS total_free,
                    SUM(CASE WHEN c.status = 'active' AND (EXISTS (SELECT 1 FROM radacct ra WHERE LOWER(ra.username) = LOWER(c.pppoe_username) AND ra.acctstoptime IS NULL) OR (COALESCE(c.bonus_hotspot_enabled, 0) = 1 AND c.bonus_hotspot_username != '' AND EXISTS (SELECT 1 FROM radacct rb WHERE LOWER(rb.username) = LOWER(c.bonus_hotspot_username) AND rb.acctstoptime IS NULL))) THEN 1 ELSE 0 END) AS online_free,
                    SUM(CASE WHEN c.free_until IS NULL OR c.free_until = '' THEN 1 ELSE 0 END) AS permanent_free,
                    SUM(CASE WHEN c.free_until IS NOT NULL AND c.free_until != '' THEN 1 ELSE 0 END) AS temporary_free,
                    COALESCE(SUM(CASE WHEN c.status != 'terminated' THEN p.price ELSE 0 END), 0) AS monthly_subsidy_value
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id
             WHERE COALESCE(c.is_free, 0) = 1 AND c.status != 'terminated'" . ($popId ? ' AND c.pop_id = :pid' : ''),
            $popId ? [':pid' => $popId] : []
        );

        Response::ok([
            'can_view_money' => $canMoney,
            'items' => $rows,
            'areas' => $areas,
            'mode_counts' => $canMoney ? $modeCounts : array_merge($modeCounts ?: [], ['mrr_active' => null]),
            'free_summary' => [
                'total_free' => (int) ($freeSummary['total_free'] ?? 0),
                'online_free' => (int) ($freeSummary['online_free'] ?? 0),
                'permanent_free' => (int) ($freeSummary['permanent_free'] ?? 0),
                'temporary_free' => (int) ($freeSummary['temporary_free'] ?? 0),
                'monthly_subsidy_value' => $canMoney ? round((float) ($freeSummary['monthly_subsidy_value'] ?? 0)) : null,
            ],
            'total' => count($rows),
        ]);
    }

    public function getCustomer(int $id): never
    {
        $customer = $this->db->queryOne(
            "SELECT c.*, p.name AS package_name, p.price AS package_price, p.speed_down_mbps, p.speed_up_mbps, p.mikrotik_profile,
                    bp.name AS bonus_hotspot_package_name, bp.mikrotik_profile AS bonus_hotspot_profile,
                    r.name AS router_name, r.host AS router_host, o.code AS odp_code, o.name AS odp_name, o.olt_name
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id
             LEFT JOIN packages bp ON bp.id = c.bonus_hotspot_package_id
             LEFT JOIN routers r ON r.id = c.router_id
             LEFT JOIN odp_nodes o ON o.id = c.odp_id
             WHERE c.id = :id",
            [':id' => $id]
        );
        if (!$customer) {
            Response::error('Pelanggan tidak ditemukan.', 404);
        }

        $invoices = $this->db->query(
            "SELECT i.*,
                    COALESCE((SELECT SUM(pay.amount) FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'pending'), 0) AS pending_amount,
                    (SELECT COUNT(*) FROM payments pay WHERE pay.customer_id = i.customer_id AND COALESCE(pay.validation_status, 'validated') = 'pending' AND COALESCE(pay.source_type, 'collector') = 'collector') AS customer_pending_collector_cnt,
                    COALESCE((SELECT SUM(pay.amount) FROM payments pay WHERE pay.customer_id = i.customer_id AND COALESCE(pay.validation_status, 'validated') = 'pending' AND COALESCE(pay.source_type, 'collector') = 'collector'), 0) AS customer_pending_collector_amount
             FROM invoices i
             WHERE i.customer_id = :id
             ORDER BY i.billing_period DESC, i.id DESC LIMIT 12",
            [':id' => $id]
        );
        $canMoney = $this->auth->canViewMoney();
        if (!$canMoney) {
            $customer['package_price'] = null;
            $customer['installation_fee'] = null;
            $customer['booking_fee'] = null;
            $customer['monthly_discount'] = null;
        }
        foreach ($invoices as &$ir) {
            $iRem = max(0.0, round((float) $ir['total_amount'] - (float) ($ir['paid_amount'] ?? 0), 2));
            $iPend = round((float) ($ir['pending_amount'] ?? 0), 2);
            $iClaim = max(0.0, round($iRem - $iPend, 2));
            $ir['has_installation_fee'] = (float) ($ir['installation_fee'] ?? 0) > 0;
            $ir['has_claimable'] = $iClaim > 0.01;
            $ir['has_pending'] = $iPend > 0.01;
            if ($canMoney) {
                $ir['remaining_amount'] = $iRem;
                $ir['pending_amount'] = $iPend;
                $ir['claimable_remaining'] = $iClaim;
                $ir['customer_pending_collector_cnt'] = (int) ($ir['customer_pending_collector_cnt'] ?? 0);
                $ir['customer_pending_collector_amount'] = round((float) ($ir['customer_pending_collector_amount'] ?? 0), 2);
            } else {
                $ir['subtotal'] = null;
                $ir['tax_amount'] = null;
                $ir['discount_amount'] = null;
                $ir['late_fee'] = null;
                $ir['unique_code'] = null;
                $ir['installation_fee'] = null;
                $ir['booking_fee'] = null;
                $ir['total_amount'] = null;
                $ir['paid_amount'] = null;
                $ir['remaining_amount'] = null;
                $ir['pending_amount'] = null;
                $ir['claimable_remaining'] = null;
                $ir['customer_pending_collector_cnt'] = (int) ($ir['customer_pending_collector_cnt'] ?? 0);
                $ir['customer_pending_collector_amount'] = null;
            }
        }
        unset($ir);
        $tickets = $this->db->query(
            'SELECT * FROM tickets WHERE customer_id = :id ORDER BY created_at DESC LIMIT 8',
            [':id' => $id]
        );
        $waLogs = $this->db->query(
            'SELECT * FROM wa_logs WHERE customer_id = :id ORDER BY sent_at DESC LIMIT 6',
            [':id' => $id]
        );

        Response::ok([
            'customer' => $customer,
            'invoices' => $invoices,
            'tickets' => $tickets,
            'wa_logs' => $waLogs,
        ]);
    }

    public function saveCustomer(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $id = isset($in['id']) && (int) $in['id'] > 0 ? (int) $in['id'] : null;
        $existing = $id ? $this->db->queryOne('SELECT * FROM customers WHERE id = :id', [':id' => $id]) : null;
        if ($id && !$existing) {
            Response::error('Pelanggan tidak ditemukan.', 404);
        }

        $fullName = trim((string) ($in['full_name'] ?? ''));
        $phone = trim((string) ($in['phone'] ?? ''));
        if ($fullName === '' || $phone === '') {
            Response::error('Nama lengkap dan nomor WhatsApp wajib diisi.', 400);
        }

        $serviceType = in_array($in['service_type'] ?? ($existing['service_type'] ?? 'pppoe'), ['pppoe', 'hotspot', 'dedicated'], true)
            ? (string) ($in['service_type'] ?? ($existing['service_type'] ?? 'pppoe'))
            : 'pppoe';
        $isHotspot = $serviceType === 'hotspot';

        $nextStatus = (string) ($in['status'] ?? ($existing['status'] ?? 'active'));
        $isCreate = !$id;
        $isReactivate = $id > 0 && ($existing['status'] ?? '') === 'terminated' && $nextStatus !== 'terminated';
        $isServiceSwitch = $id > 0 && (($existing['service_type'] ?? 'pppoe') !== $serviceType) && $nextStatus !== 'terminated';
        if ($isCreate || $isReactivate || $isServiceSwitch) {
            try {
                \App\Core\TenantContext::checkQuota($this->db, $isHotspot ? 'hotspot' : 'pppoe');
            } catch (\RuntimeException $e) {
                Response::error($e->getMessage(), 402);
            }
        }

        $packageId = (int) ($in['package_id'] ?? ($existing['package_id'] ?? 1));
        $routerId = !empty($in['router_id']) ? (int) $in['router_id'] : null;
        $odpId = !empty($in['odp_id']) ? (int) $in['odp_id'] : null;
        $popId = $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : null);
        if (!$popId && $routerId) {
            $rPop = $this->db->queryOne('SELECT pop_id FROM routers WHERE id = :id', [':id' => $routerId]);
            $popId = !empty($rPop['pop_id']) ? (int) $rPop['pop_id'] : 1;
        }
        $popId = $popId ?: 1;
        // Auto-resolve default POP router when left on Auto EXRadius mode
        if (!$routerId) {
            $defRt = $this->db->queryOne('SELECT id FROM routers WHERE pop_id = :pid ORDER BY id ASC LIMIT 1', [':pid' => $popId])
                ?: $this->db->queryOne('SELECT id FROM routers ORDER BY id ASC LIMIT 1');
            $routerId = $defRt ? (int) $defRt['id'] : null;
        }

        // Static IP validation & duplicate protection
        $staticIp = trim((string) ($in['static_ip'] ?? ($existing['static_ip'] ?? '')));
        if ($staticIp !== '') {
            if (!filter_var($staticIp, FILTER_VALIDATE_IP)) {
                Response::error("Format IP Static '{$staticIp}' tidak valid (contoh: 103.145.20.12 atau 10.10.20.5).", 400);
            }
            $dupIp = $id
                ? $this->db->queryOne("SELECT id, full_name FROM customers WHERE static_ip = :ip AND status != 'terminated' AND id != :id", [':ip' => $staticIp, ':id' => $id])
                : $this->db->queryOne("SELECT id, full_name FROM customers WHERE static_ip = :ip AND status != 'terminated'", [':ip' => $staticIp]);
            if ($dupIp) {
                Response::error("IP Static '{$staticIp}' sudah dipakai oleh pelanggan '{$dupIp['full_name']}'. Gunakan IP lain.", 400);
            }
        }

        $ontSnEnabled = array_key_exists('ont_serial_enabled', $in)
            ? (!empty($in['ont_serial_enabled']) && $in['ont_serial_enabled'] !== '0' && $in['ont_serial_enabled'] !== 'false' ? 1 : 0)
            : (int) ($existing['ont_serial_enabled'] ?? 1);
        $macEnabled = array_key_exists('mac_address_enabled', $in)
            ? (!empty($in['mac_address_enabled']) && $in['mac_address_enabled'] !== '0' && $in['mac_address_enabled'] !== 'false' ? 1 : 0)
            : (int) ($existing['mac_address_enabled'] ?? 1);

        // MAC Address normalization & validation (skipped and cleared when MAC toggle is OFF)
        $macRaw = $macEnabled === 1
            ? trim((string) (array_key_exists('mac_address', $in) ? $in['mac_address'] : ($existing['mac_address'] ?? '')))
            : '';
        $macClean = '';
        if ($macRaw !== '') {
            $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $macRaw));
            if (strlen($hex) !== 12) {
                Response::error("Format MAC Address '{$macRaw}' tidak valid (contoh: AA:BB:CC:11:22:33).", 400);
            }
            $macClean = implode(':', str_split($hex, 2));
        }

        // Username & Password smart auto-generation (handles empty string '' properly!)
        $slugBase = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $fullName));
        if ($slugBase === '') {
            $slugBase = 'user';
        }
        $slugBase = substr($slugBase, 0, 14);
        $userPrefix = match ($serviceType) {
            'hotspot'   => 'hs_',
            'dedicated' => 'biz_',
            default     => '',
        };
        $reqUsername = trim((string) ($in['pppoe_username'] ?? ''));
        if ($reqUsername === '') {
            $reqUsername = ($existing && !empty($existing['pppoe_username']))
                ? (string) $existing['pppoe_username']
                : ($userPrefix . $slugBase . rand(100, 999));
        }
        // Prevent duplicate RADIUS/PPPoE/Hotspot username across customers, bonus hotspot users, vouchers & open bookings
        $dupUser = $id
            ? $this->db->queryOne('SELECT id, full_name FROM customers WHERE (LOWER(pppoe_username) = LOWER(:u) OR LOWER(bonus_hotspot_username) = LOWER(:u2)) AND id != :id LIMIT 1', [':u' => $reqUsername, ':u2' => $reqUsername, ':id' => $id])
            : $this->db->queryOne('SELECT id, full_name FROM customers WHERE LOWER(pppoe_username) = LOWER(:u) OR LOWER(bonus_hotspot_username) = LOWER(:u2) LIMIT 1', [':u' => $reqUsername, ':u2' => $reqUsername]);
        if ($dupUser) {
            Response::error("Username '{$reqUsername}' sudah digunakan oleh pelanggan '{$dupUser['full_name']}'. Gunakan username lain atau kosongkan untuk auto-generate.", 400);
        }
        $dupVcrMain = $this->db->queryOne('SELECT code FROM vouchers WHERE LOWER(code) = LOWER(:u) LIMIT 1', [':u' => $reqUsername]);
        if ($dupVcrMain) {
            Response::error("Username '{$reqUsername}' sudah dipakai sebagai kode voucher '{$dupVcrMain['code']}'.", 400);
        }
        $dupBookMain = $this->db->queryOne(
            "SELECT booking_code, full_name FROM installation_bookings WHERE (LOWER(pppoe_username) = LOWER(:u) OR LOWER(bonus_hotspot_username) = LOWER(:u2)) AND status NOT IN ('activated','cancelled') LIMIT 1",
            [':u' => $reqUsername, ':u2' => $reqUsername]
        );
        if ($dupBookMain && (!$existing || empty($existing['id']))) {
            Response::error("Username '{$reqUsername}' sudah dipakai oleh booking PSB {$dupBookMain['booking_code']} ({$dupBookMain['full_name']}).", 400);
        }

        $reqPassword = trim((string) ($in['pppoe_password'] ?? ''));
        if ($reqPassword === '') {
            $reqPassword = ($existing && !empty($existing['pppoe_password']))
                ? (string) $existing['pppoe_password']
                : (($isHotspot ? 'HS#' : 'VB#') . rand(1000, 9999));
        }

        $ontName = mb_substr(trim((string) ($in['ont_name'] ?? ($existing['ont_name'] ?? ''))), 0, 120);
        $rawSn = array_key_exists('ont_serial', $in) ? trim((string) $in['ont_serial']) : trim((string) ($existing['ont_serial'] ?? ''));
        $ontSerial = $ontSnEnabled === 1
            ? ($rawSn !== '' ? $rawSn : ('ZTEGC' . strtoupper(substr(md5($fullName . microtime(true)), 0, 7))))
            : '';

        $pkgRow = $this->db->queryOne('SELECT * FROM packages WHERE id = :id', [':id' => $packageId]);
        $rawPsbMode = (string) ($in['installation_fee_mode'] ?? ($existing['installation_fee_mode'] ?? 'normal'));
        $psbMode = in_array($rawPsbMode, ['normal', 'free_promo', 'custom'], true) ? $rawPsbMode : 'normal';
        if ($psbMode === 'free_promo') {
            $psbFee = 0.0;
            $psbMode = 'free_promo';
        } elseif ($psbMode === 'custom') {
            $psbFee = max(0, (float) ($in['installation_fee'] ?? 0));
        } else {
            $psbFee = !empty($pkgRow['free_installation']) ? 0.0 : (float) ($pkgRow['installation_fee'] ?? 250000);
            if ($psbFee <= 0) {
                $psbMode = 'free_promo';
            }
        }

        $areaInput = trim((string) ($in['area'] ?? ''));
        if ($areaInput === '') {
            $popRowForArea = $this->db->queryOne('SELECT city, name FROM pops WHERE id = :id', [':id' => $popId ?: 1]);
            $areaInput = trim((string) ($popRowForArea['city'] ?? ($popRowForArea['name'] ?? 'Pusat'))) ?: 'Pusat';
        }

        $isFree = isset($in['is_free']) ? (!empty($in['is_free']) ? 1 : 0) : (int) ($existing['is_free'] ?? 0);
        $freeCategory = mb_substr(trim((string) ($in['free_category'] ?? ($existing['free_category'] ?? ''))), 0, 60);
        $freeReason = mb_substr(trim((string) ($in['free_reason'] ?? ($existing['free_reason'] ?? ''))), 0, 250);
        $freeUntil = trim((string) ($in['free_until'] ?? ($existing['free_until'] ?? '')));
        if ($freeUntil !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $freeUntil)) {
            Response::error('Format tanggal berakhir gratis harus YYYY-MM-DD.', 400);
        }
        if ($isFree === 1) {
            $psbMode = 'free_promo';
            $psbFee = 0.0;
            if ($freeCategory === '') {
                $freeCategory = 'Barter Lahan / ODP';
            }
        } else {
            $freeCategory = '';
            $freeReason = '';
            $freeUntil = '';
        }

        $modelScope = trim((string) ($in['invoice_model_scope'] ?? ''));
        $cycleTypeVal = trim((string) ($in['billing_cycle_type'] ?? ($existing['billing_cycle_type'] ?? 'inherit'))) ?: 'inherit';
        $payModeVal = in_array((string) ($in['payment_mode'] ?? ($existing['payment_mode'] ?? 'inherit')), ['inherit', 'prepaid', 'postpaid'], true)
            ? (string) ($in['payment_mode'] ?? ($existing['payment_mode'] ?? 'inherit'))
            : 'inherit';
        $prorataModeVal = trim((string) ($in['prorata_mode'] ?? ($existing['prorata_mode'] ?? 'inherit'))) ?: 'inherit';
        $dueModeVal = in_array((string) ($in['due_mode'] ?? ($existing['due_mode'] ?? 'inherit')), ['inherit', 'fixed_day', 'relative_days'], true)
            ? (string) ($in['due_mode'] ?? ($existing['due_mode'] ?? 'inherit'))
            : 'inherit';
        if ($modelScope === 'inherit') {
            $cycleTypeVal = 'inherit';
            $payModeVal = 'inherit';
            $prorataModeVal = 'inherit';
            $dueModeVal = 'inherit';
        }
        $prorataEnabledFlag = array_key_exists('prorata_enabled', $in)
            ? (!empty($in['prorata_enabled']) && $in['prorata_enabled'] !== '0' && $in['prorata_enabled'] !== 'false')
            : null;
        if ($cycleTypeVal === 'anniversary' || $prorataEnabledFlag === false) {
            $prorataModeVal = 'full_no_prorata';
        }
        $rawIsolirTime = trim((string) ($in['isolir_time'] ?? ''));
        if ($rawIsolirTime !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $rawIsolirTime)) {
            Response::error('Format Jam Isolir WIB harus HH:MM (contoh: 23:59).', 400);
        }
        $dueDaysAfterVal = ($dueModeVal === 'relative_days')
            ? max(1, min(60, (int) ($in['due_days_after'] ?? ($existing['due_days_after'] ?? 7))))
            : null;
        $issueDayVal = ($modelScope === 'inherit' || $cycleTypeVal === 'anniversary')
            ? null
            : (!empty($in['invoice_issue_day'])
                ? max(1, min(28, (int) $in['invoice_issue_day']))
                : (!empty($existing['invoice_issue_day']) ? max(1, min(28, (int) $existing['invoice_issue_day'])) : null));
        $isolirTimeVal = ($dueModeVal === 'inherit')
            ? null
            : ($rawIsolirTime !== '' ? $rawIsolirTime : ($existing['isolir_time'] ?? null));

        // Companion Bonus 1 User Hotspot (isolir synced to customer's primary status)
        $bonusEnabled = array_key_exists('bonus_hotspot_enabled', $in)
            ? (!empty($in['bonus_hotspot_enabled']) && $in['bonus_hotspot_enabled'] !== '0' ? 1 : 0)
            : (int) ($existing['bonus_hotspot_enabled'] ?? 0);
        $bonusUser = trim((string) ($in['bonus_hotspot_username'] ?? ($existing['bonus_hotspot_username'] ?? '')));
        $bonusPass = trim((string) ($in['bonus_hotspot_password'] ?? ($existing['bonus_hotspot_password'] ?? '')));
        $bonusPkgId = array_key_exists('bonus_hotspot_package_id', $in)
            ? (!empty($in['bonus_hotspot_package_id']) ? (int) $in['bonus_hotspot_package_id'] : null)
            : (!empty($existing['bonus_hotspot_package_id']) ? (int) $existing['bonus_hotspot_package_id'] : null);

        if ($bonusEnabled === 1) {
            if ($bonusUser === '') {
                $guard = 0;
                do {
                    $bonusUser = 'hs_' . $slugBase . rand(100, 9999);
                    $hitC = $this->db->queryOne('SELECT id FROM customers WHERE LOWER(pppoe_username) = LOWER(:u) OR LOWER(bonus_hotspot_username) = LOWER(:u2) LIMIT 1', [':u' => $bonusUser, ':u2' => $bonusUser]);
                    $hitV = $this->db->queryOne('SELECT id FROM vouchers WHERE LOWER(code) = LOWER(:u) LIMIT 1', [':u' => $bonusUser]);
                    $hitB = $this->db->queryOne("SELECT id FROM installation_bookings WHERE (LOWER(pppoe_username) = LOWER(:u) OR LOWER(bonus_hotspot_username) = LOWER(:u2)) AND status NOT IN ('activated','cancelled') LIMIT 1", [':u' => $bonusUser, ':u2' => $bonusUser]);
                    $guard++;
                } while ((strcasecmp($bonusUser, $reqUsername) === 0 || $hitC || $hitV || $hitB) && $guard < 15);
            }
            if (!preg_match('/^[a-zA-Z0-9._@-]{3,64}$/', $bonusUser)) {
                Response::error("Username Hotspot Bonus '{$bonusUser}' harus 3-64 karakter tanpa spasi.", 400);
            }
            if (strcasecmp($bonusUser, $reqUsername) === 0) {
                Response::error('Username Hotspot Bonus tidak boleh sama dengan Username utama pelanggan.', 400);
            }
            $dupBonus = $id
                ? $this->db->queryOne(
                    'SELECT id, full_name FROM customers WHERE (LOWER(pppoe_username) = LOWER(:u) OR LOWER(bonus_hotspot_username) = LOWER(:u2)) AND id != :id LIMIT 1',
                    [':u' => $bonusUser, ':u2' => $bonusUser, ':id' => $id]
                )
                : $this->db->queryOne(
                    'SELECT id, full_name FROM customers WHERE LOWER(pppoe_username) = LOWER(:u) OR LOWER(bonus_hotspot_username) = LOWER(:u2) LIMIT 1',
                    [':u' => $bonusUser, ':u2' => $bonusUser]
                );
            if ($dupBonus) {
                Response::error("Username Hotspot Bonus '{$bonusUser}' sudah digunakan oleh pelanggan '{$dupBonus['full_name']}'.", 400);
            }
            $dupVcrBonus = $this->db->queryOne('SELECT code FROM vouchers WHERE LOWER(code) = LOWER(:u) LIMIT 1', [':u' => $bonusUser]);
            if ($dupVcrBonus) {
                Response::error("Username Hotspot Bonus '{$bonusUser}' sudah digunakan oleh voucher '{$dupVcrBonus['code']}'.", 400);
            }
            $dupBookBonus = $this->db->queryOne(
                "SELECT booking_code, full_name FROM installation_bookings WHERE (LOWER(pppoe_username) = LOWER(:u) OR LOWER(bonus_hotspot_username) = LOWER(:u2)) AND status NOT IN ('activated','cancelled') LIMIT 1",
                [':u' => $bonusUser, ':u2' => $bonusUser]
            );
            if ($dupBookBonus) {
                Response::error("Username Hotspot Bonus '{$bonusUser}' sudah direservasi booking PSB {$dupBookBonus['booking_code']} ({$dupBookBonus['full_name']}).", 400);
            }
            if ($bonusPass === '') {
                $bonusPass = 'HS#' . rand(1000, 9999);
            } elseif (strlen($bonusPass) < 4) {
                Response::error('Password Hotspot Bonus minimal 4 karakter.', 400);
            }
            if ($bonusPkgId !== null) {
                $hpRow = $this->db->queryOne("SELECT id FROM packages WHERE id = :id AND (category = 'hotspot' OR access_type = 'hotspot') AND is_active = 1", [':id' => $bonusPkgId]);
                if (!$hpRow) {
                    $bonusPkgId = null;
                }
            }
        }

        // ODP port collision check & auto-pick free port for new CRM customers
        $targetOdpPort = $odpId ? (!empty($in['odp_port']) ? (int) $in['odp_port'] : (int) ($existing['odp_port'] ?? 1)) : 0;
        $targetStatus = in_array($in['status'] ?? ($existing['status'] ?? 'active'), ['active', 'isolated', 'suspended', 'terminated'], true)
            ? (string) ($in['status'] ?? ($existing['status'] ?? 'active'))
            : 'active';
        if ($odpId && $targetStatus !== 'terminated') {
            $odpRow = $this->db->queryOne('SELECT id, code, total_ports FROM odp_nodes WHERE id = :id', [':id' => $odpId]);
            if ($odpRow) {
                $maxP = max(1, (int) ($odpRow['total_ports'] ?? 8));
                if ($targetOdpPort < 1 || $targetOdpPort > $maxP) {
                    if (!$id) {
                        $targetOdpPort = 1;
                    } else {
                        Response::error("Port ODP harus antara 1 sampai {$maxP} untuk {$odpRow['code']}.", 400);
                    }
                }
                $portBusy = function (int $portNum) use ($odpId, $id): ?string {
                    $cHit = $this->db->queryOne(
                        "SELECT full_name, customer_code FROM customers WHERE odp_id = :oid AND odp_port = :p AND status != 'terminated'" . ($id ? ' AND id != :cid' : '') . ' LIMIT 1',
                        $id ? [':oid' => $odpId, ':p' => $portNum, ':cid' => $id] : [':oid' => $odpId, ':p' => $portNum]
                    );
                    if ($cHit) {
                        return "pelanggan {$cHit['full_name']} ({$cHit['customer_code']})";
                    }
                    $bHit = $this->db->queryOne(
                        "SELECT booking_code, full_name FROM installation_bookings WHERE odp_id = :oid AND odp_port = :p AND odp_port_reserved = 1 AND status NOT IN ('activated','cancelled') LIMIT 1",
                        [':oid' => $odpId, ':p' => $portNum]
                    );
                    return $bHit ? "reservasi booking {$bHit['booking_code']} ({$bHit['full_name']})" : null;
                };

                $busyOwner = $portBusy($targetOdpPort);
                if ($busyOwner !== null) {
                    if (!$id && empty($in['odp_port_strict'])) {
                        $picked = null;
                        for ($p = 1; $p <= $maxP; $p++) {
                            if ($portBusy($p) === null) {
                                $picked = $p;
                                break;
                            }
                        }
                        if ($picked === null) {
                            Response::error("Semua port ODP {$odpRow['code']} ({$maxP} port) sudah terpakai/direservasi.", 400);
                        }
                        $targetOdpPort = $picked;
                    } else {
                        Response::error("Port #{$targetOdpPort} pada ODP {$odpRow['code']} sudah dipakai oleh {$busyOwner}. Pilih port lain.", 400);
                    }
                }
            }
        }

        $latVal = array_key_exists('latitude', $in)
            ? (($in['latitude'] === '' || $in['latitude'] === null) ? null : (float) $in['latitude'])
            : (isset($existing['latitude']) && $existing['latitude'] !== '' ? (float) $existing['latitude'] : null);
        $lngVal = array_key_exists('longitude', $in)
            ? (($in['longitude'] === '' || $in['longitude'] === null) ? null : (float) $in['longitude'])
            : (isset($existing['longitude']) && $existing['longitude'] !== '' ? (float) $existing['longitude'] : null);
        if (($latVal !== null && ($latVal < -90.0 || $latVal > 90.0)) || ($lngVal !== null && ($lngVal < -180.0 || $lngVal > 180.0))) {
            Response::error('Koordinat GPS tidak valid. Latitude harus -90..90 dan Longitude -180..180.', 400);
        }
        if ($latVal !== null && $lngVal !== null && abs($latVal) < 0.00001 && abs($lngVal) < 0.00001) {
            $latVal = null;
            $lngVal = null;
        }

        $data = [
            'full_name' => $fullName,
            'email' => trim((string) ($in['email'] ?? '')),
            'phone' => $phone,
            'identity_no' => trim((string) ($in['identity_no'] ?? '')),
            'address' => trim((string) ($in['address'] ?? '')),
            'area' => $areaInput,
            'latitude' => $latVal,
            'longitude' => $lngVal,
            'service_type' => $serviceType,
            'package_id' => $packageId,
            'pop_id' => $popId ?: 1,
            'router_id' => $routerId,
            'odp_id' => $odpId,
            'odp_port' => $odpId ? $targetOdpPort : 0,
            'pppoe_username' => $reqUsername,
            'pppoe_password' => $reqPassword,
            'static_ip' => $staticIp,
            'ont_name' => $ontName,
            'ont_serial' => $ontSerial,
            'ont_serial_enabled' => $ontSnEnabled,
            'mac_address' => $macClean,
            'mac_address_enabled' => $macEnabled,
            'rx_power_dbm' => isset($in['rx_power_dbm']) && $in['rx_power_dbm'] !== '' ? (float) $in['rx_power_dbm'] : ($id ? ($existing['rx_power_dbm'] ?? null) : null),
            'billing_day' => max(1, min(31, (int) ($in['billing_day'] ?? ($existing['billing_day'] ?? 10)))),
            'invoice_issue_day' => $issueDayVal,
            'billing_cycle_type' => $cycleTypeVal,
            'payment_mode' => $payModeVal,
            'due_mode' => $dueModeVal,
            'due_days_after' => $dueDaysAfterVal,
            'isolir_time' => $isolirTimeVal,
            'default_payment_method' => trim((string) ($in['default_payment_method'] ?? ($existing['default_payment_method'] ?? 'inherit'))),
            'prorata_mode' => $prorataModeVal,
            'installation_fee_mode' => $psbMode,
            'installation_fee' => $psbFee,
            'monthly_discount' => max(0, (float) ($in['monthly_discount'] ?? 0)),
            'is_free' => $isFree,
            'free_category' => $freeCategory,
            'free_reason' => $freeReason,
            'free_until' => $freeUntil !== '' ? $freeUntil : null,
            'auto_isolir_exempt' => $isFree === 1 ? 1 : (int) ($existing['auto_isolir_exempt'] ?? 0),
            'status' => $targetStatus,
            'notes' => trim((string) ($in['notes'] ?? '')),
            'portal_pin' => trim((string) ($in['portal_pin'] ?? ($existing['portal_pin'] ?? '123456'))) ?: '123456',
            'bonus_hotspot_enabled' => $bonusEnabled,
            'bonus_hotspot_username' => $bonusEnabled ? $bonusUser : '',
            'bonus_hotspot_password' => $bonusEnabled ? $bonusPass : '',
            'bonus_hotspot_package_id' => $bonusEnabled ? $bonusPkgId : null,
        ];

        $modeLabel = match ($serviceType) {
            'hotspot'   => 'Hotspot',
            'dedicated' => 'Static IP / Dedicated',
            default     => 'PPPoE',
        };

        if ($id) {
            $activationAudit = '';
            if (array_key_exists('join_date', $in)) {
                $activationDate = is_string($in['join_date']) ? trim($in['join_date']) : '';
                $previousDate = (string) ($existing['join_date'] ?? '');
                if ($activationDate !== $previousDate) {
                    if ($popScope && (int) ($existing['pop_id'] ?? 0) !== $popScope) {
                        Response::error('Pelanggan berada di luar POP yang dapat Anda kelola.', 403);
                    }
                    $parsed = preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $activationDate)
                        ? \DateTimeImmutable::createFromFormat('!Y-m-d', $activationDate)
                        : false;
                    if (!$parsed || $parsed->format('Y-m-d') !== $activationDate || $activationDate > date('Y-m-d')) {
                        Response::error('Tanggal aktivasi harus valid dan tidak boleh melewati hari ini.', 422);
                    }
                    $data['join_date'] = $activationDate;
                    $activationAudit = ' • Tanggal aktivasi ' . ($previousDate ?: '-') . " → {$activationDate}";
                }
            }
            $oldOdpId = !empty($existing['odp_id']) ? (int) $existing['odp_id'] : null;
            $this->db->update('customers', $data, 'id = :id', [':id' => $id]);
            if ($oldOdpId !== $odpId) {
                if ($oldOdpId) {
                    $this->db->execute('UPDATE odp_nodes SET used_ports = CASE WHEN used_ports > 0 THEN used_ports - 1 ELSE 0 END WHERE id = :oid', [':oid' => $oldOdpId]);
                }
                if ($odpId) {
                    $this->db->execute('UPDATE odp_nodes SET used_ports = used_ports + 1 WHERE id = :oid AND used_ports < total_ports', [':oid' => $odpId]);
                }
            }
            try {
                $this->billing->syncCustomerRadiusState($id, (string) ($data['status'] ?? 'active'), 'Update data pelanggan', true);
            } catch (\Throwable $e) {
                // Keep saved customer even if CoA router unreachable
            }
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'CUSTOMER_UPDATE', "Update pelanggan {$fullName} [Mode: {$modeLabel}] ({$reqUsername}){$activationAudit}", 'customer', $id);
            Response::ok(['id' => $id, 'service_type' => $serviceType, 'username' => $reqUsername], "Data pelanggan [{$modeLabel}] berhasil diperbarui.");
        }

        $seq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM customers')['m'] ?? 0)) + 1;
        $candCode = 'VB-' . date('Y') . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        while ($this->db->queryOne('SELECT id FROM customers WHERE customer_code = :c', [':c' => $candCode])) {
            $seq++;
            $candCode = 'VB-' . date('Y') . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }
        $data['customer_code'] = $candCode;
        $data['is_online'] = 0;
        $data['current_rx_mbps'] = 0;
        $data['current_tx_mbps'] = 0;
        $data['join_date'] = date('Y-m-d');
        $data['installation_paid'] = $psbFee <= 0 ? 1 : 0;
        $data['created_at'] = date('Y-m-d H:i:s');

        $newId = $this->db->insert('customers', $data);
        if ($odpId) {
            $this->db->execute('UPDATE odp_nodes SET used_ports = used_ports + 1 WHERE id = :oid AND used_ports < total_ports', [':oid' => $odpId]);
        }
        // Sync new customer credentials directly to FreeRADIUS SQL
        try {
            $this->billing->syncCustomerRadiusState($newId, (string) ($data['status'] ?? 'active'), 'Pelanggan baru', false);
        } catch (\Throwable $e) {
            // Do not fail customer creation if RADIUS sync warns
        }

        // Optional: auto-generate First Invoice (Paket + Biaya Pasang Baru) honoring customer cycle & prorata rules
        $firstInvNo = null;
        if ($isFree === 0 && !empty($in['auto_create_psb_invoice']) && $pkgRow) {
            $today = date('Y-m-d');
            $period = date('Y-m');
            $ymCompact = date('Ym');
            $pkgPrice = max(0, (float) $pkgRow['price'] - $data['monthly_discount']);
            $ppnSetting = (float) (($this->db->queryOne("SELECT setting_value FROM settings WHERE setting_key = 'ppn_rate'")['setting_value'] ?? 11));
            $sub = $pkgPrice;
            $firstDueDate = date('Y-m-d', strtotime('+7 days'));
            $proPart = '';

            if ($this->cycleSvc) {
                $rules = $this->cycleSvc->getRules();
                $effCycle = ($cycleTypeVal === '' || $cycleTypeVal === 'inherit') ? (string) ($rules['cycle_default_type'] ?? 'fixed_date') : $cycleTypeVal;
                $effDueMode = ($dueModeVal === '' || $dueModeVal === 'inherit') ? (string) ($rules['cycle_due_mode'] ?? 'fixed_day') : $dueModeVal;
                $effDueDay = $data['billing_day'] ?: (int) ($rules['cycle_due_day'] ?? 12);
                $effDueAfter = $dueDaysAfterVal ?: (int) ($rules['cycle_due_days_after'] ?? 7);
                $effProMode = $prorataModeVal;
                if ($effCycle === 'anniversary') {
                    $effProMode = 'full_no_prorata';
                } elseif ($effProMode === '' || $effProMode === 'inherit') {
                    $effProMode = !empty($rules['cycle_prorata_enabled']) ? (string) ($rules['cycle_prorata_mode'] ?? 'daily_exact') : 'full_no_prorata';
                }
                if ($effDueMode === 'relative_days') {
                    $firstDueDate = date('Y-m-d', strtotime("+{$effDueAfter} days"));
                } else {
                    $firstDueDate = SmartBillingCycleService::computeFixedCalendarDueDate($period, (int) date('j'), $effDueDay);
                }
                $pro = $this->cycleSvc->calculateProrata($pkgPrice, $today, !empty($pkgRow['ppn_included']) ? 0.0 : $ppnSetting, $effProMode, (int) ($rules['cycle_prorata_cutoff_day'] ?? 25));
                $sub = (float) ($pro['prorata_subtotal'] ?? $pkgPrice);
                if (!empty($pro['formula_note']) && $effProMode !== 'full_no_prorata') {
                    $proPart = ' • ' . $pro['formula_note'];
                }
            }

            $effPayMethod = ($data['default_payment_method'] !== '' && $data['default_payment_method'] !== 'inherit')
                ? $data['default_payment_method']
                : (string) (($rules['cycle_default_payment_method'] ?? null) ?: 'gateway_qris');
            $tax = !empty($pkgRow['ppn_included']) ? 0 : round(($sub + $psbFee) * ($ppnSetting / 100));
            $unique = ($effPayMethod === 'manual_transfer' && ($sub + $psbFee) > 0) ? rand(101, 599) : 0;
            $total = $sub + $psbFee + $tax + $unique;
            $isProrataFlag = ($sub !== $pkgPrice) ? 1 : 0;
            $invSeq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM invoices')['m'] ?? 0)) + 1001;
            $firstInvNo = "INV/{$ymCompact}/" . str_pad((string) $invSeq, 4, '0', STR_PAD_LEFT);
            while ($this->db->queryOne('SELECT id FROM invoices WHERE invoice_no = :n', [':n' => $firstInvNo])) {
                $invSeq++;
                $firstInvNo = "INV/{$ymCompact}/" . str_pad((string) $invSeq, 4, '0', STR_PAD_LEFT);
            }
            $psbNote = $psbFee > 0 ? ' + Biaya Pasang Baru Rp ' . number_format($psbFee, 0, ',', '.') : ($isHotspot ? ' (Layanan Hotspot Bulanan)' : ' (Promo Gratis Biaya Pasang Baru)');

            $this->db->insert('invoices', [
                'invoice_no' => $firstInvNo,
                'customer_id' => $newId,
                'package_id' => $packageId,
                'billing_period' => $period,
                'issue_date' => $today,
                'due_date' => $firstDueDate,
                'subtotal' => $sub,
                'booking_fee' => 0.0,
                'installation_fee' => $psbFee,
                'is_prorata' => $isProrataFlag,
                'tax_amount' => $tax,
                'discount_amount' => $data['monthly_discount'],
                'late_fee' => 0,
                'unique_code' => $unique,
                'total_amount' => $total,
                'paid_amount' => 0,
                'status' => 'unpaid',
                'notes' => "Tagihan Awal {$pkgRow['name']}{$proPart}{$psbNote}",
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            if ($psbFee <= 0) {
                $this->db->update('customers', ['installation_paid' => 1], 'id = :id', [':id' => $newId]);
            }
        }

        $psbSummary = $isFree === 1
            ? "GRATIS ({$freeCategory})"
            : ($psbFee > 0 ? 'PSB Rp ' . number_format($psbFee, 0, ',', '.') : ($isHotspot ? 'Mode Hotspot' : 'Gratis PSB'));
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'CUSTOMER_CREATE', "Pelanggan baru {$fullName} ({$data['customer_code']}) [Mode: {$modeLabel} • User: {$reqUsername}] — {$psbSummary}" . ($firstInvNo ? " + Invoice {$firstInvNo}" : ''), 'customer', $newId);
        Response::ok([
            'id' => $newId,
            'customer_code' => $data['customer_code'],
            'service_type' => $serviceType,
            'username' => $reqUsername,
            'password' => $reqPassword,
            'installation_fee' => $psbFee,
            'first_invoice_no' => $firstInvNo,
        ], "Pelanggan [{$modeLabel}] berhasil didaftarkan (User: {$reqUsername} • {$psbSummary})" . ($firstInvNo ? " & Invoice {$firstInvNo} diterbitkan!" : '.'));
    }

    public function deleteCustomer(int $id, array $actor): never
    {
        $c = $this->db->queryOne('SELECT * FROM customers WHERE id = :id', [':id' => $id]);
        if (!$c) {
            Response::error('Pelanggan tidak ditemukan.', 404);
        }
        $this->db->execute('DELETE FROM customers WHERE id = :id', [':id' => $id]);
        if (!empty($c['odp_id'])) {
            $this->db->execute('UPDATE odp_nodes SET used_ports = CASE WHEN used_ports > 0 THEN used_ports - 1 ELSE 0 END WHERE id = :oid', [':oid' => (int) $c['odp_id']]);
        }
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'CUSTOMER_DELETE', "Menghapus pelanggan {$c['full_name']} ({$c['customer_code']})", 'customer', $id);
        Response::ok(null, 'Pelanggan berhasil dihapus.');
    }

    public function isolate(int $id, array $actor): never
    {
        $in = Response::input();
        $res = $this->billing->isolateCustomer($id, $actor, trim((string) ($in['reason'] ?? 'Isolir manual oleh admin')));
        Response::ok($res, 'Pelanggan berhasil diisolir & profile MikroTik diperbarui.');
    }

    public function activate(int $id, array $actor): never
    {
        $c = $this->db->queryOne('SELECT * FROM customers WHERE id = :id', [':id' => $id]);
        if (!$c) {
            Response::error('Pelanggan tidak ditemukan.', 404);
        }
        $prevStatus = (string) ($c['status'] ?? 'isolated');
        if ($prevStatus === 'isolated') {
            $res = $this->billing->activateCustomer($id, $actor);
            Response::ok($res, 'Layanan pelanggan berhasil dibuka isolir & diaktifkan kembali.');
        }

        if ($prevStatus === 'terminated') {
            try {
                $svcRes = (($c['service_type'] ?? 'pppoe') === 'hotspot') ? 'hotspot' : 'pppoe';
                \App\Core\TenantContext::checkQuota($this->db, $svcRes);
            } catch (\RuntimeException $e) {
                Response::error($e->getMessage(), 402);
            }
        }

        // Reactivate from suspended (Selesai Cuti) or terminated (Daftar Ulang)
        $this->db->update('customers', [
            'status' => 'active',
            'is_online' => 0,
            'current_rx_mbps' => 0,
            'current_tx_mbps' => 0,
            'isolated_at' => null,
            'suspended_at' => null,
            'resume_date' => null,
            'terminated_at' => null,
            'suspend_reason' => '',
        ], 'id = :id', [':id' => $id]);

        $this->billing->syncCustomerRadiusState($id, 'active', 'Re-aktivasi pelanggan', false);
        $lbl = $prevStatus === 'terminated' ? 'RE-AKTIVASI (DAFTAR ULANG)' : 'SELESAI CUTI / AKTIF KEMBALI';
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'CUSTOMER_REACTIVATE', "{$lbl}: {$c['full_name']} ({$c['customer_code']})", 'customer', $id);
        Response::ok(['id' => $id, 'status' => 'active'], "Pelanggan {$c['full_name']} berhasil diaktifkan kembali!");
    }

    public function suspendCustomer(int $id, array $actor): never
    {
        $c = $this->db->queryOne('SELECT * FROM customers WHERE id = :id', [':id' => $id]);
        if (!$c) {
            Response::error('Pelanggan tidak ditemukan.', 404);
        }
        if ($c['status'] === 'terminated') {
            Response::error('Pelanggan ini sudah berstatus Stop Permanen. Gunakan Re-Aktivasi jika ingin mengaktifkan kembali.', 400);
        }
        $in = Response::input();
        $reason = mb_substr(trim((string) ($in['reason'] ?? 'Cuti layanan / Stop sementara atas permintaan pelanggan')), 0, 250);
        $resumeDate = trim((string) ($in['resume_date'] ?? ''));
        if ($resumeDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $resumeDate)) {
            Response::error('Format tanggal aktif kembali harus YYYY-MM-DD.', 400);
        }
        $notifyWa = !empty($in['notify_wa']);
        $now = date('Y-m-d H:i:s');

        $this->db->update('customers', [
            'status' => 'suspended',
            'is_online' => 0,
            'current_rx_mbps' => 0,
            'current_tx_mbps' => 0,
            'suspend_reason' => $reason,
            'suspended_at' => $now,
            'resume_date' => $resumeDate !== '' ? $resumeDate : null,
        ], 'id = :id', [':id' => $id]);

        $podRes = $this->billing->syncCustomerRadiusState($id, 'suspended', $reason, true);

        if ($notifyWa && !empty($c['phone'])) {
            $notifier = new \App\Services\NotificationService($this->db);
            $resTxt = $resumeDate !== '' ? " dan dijadwalkan aktif kembali pada {$resumeDate}" : '';
            $msg = "Halo {$c['full_name']}, layanan internet Anda ({$c['customer_code']}) telah dihentikan SEMENTARA (Cuti){$resTxt}. Selama masa cuti, tagihan bulanan dihentikan & port jaringan Anda tetap kami simpan. Alasan: {$reason}.";
            $notifier->sendWhatsApp($id, $c['full_name'], $c['phone'], $msg, 'CUSTOMER_SUSPEND');
        }

        $this->auth->audit(
            (int) $actor['id'],
            $actor['full_name'],
            'CUSTOMER_SUSPEND',
            "Stop Sementara (Cuti) {$c['full_name']} ({$c['customer_code']}) — Alasan: {$reason}" . ($resumeDate ? " • Rencana aktif: {$resumeDate}" : ''),
            'customer',
            $id
        );
        Response::ok([
            'id' => $id,
            'status' => 'suspended',
            'resume_date' => $resumeDate ?: null,
            'pod' => $podRes,
        ], "Pelanggan {$c['full_name']} berhasil di-Stop Sementara (Cuti). Tagihan bulanan dijeda, Port ODP tetap tersimpan, & sesi RADIUS diputus.");
    }

    public function terminateCustomer(int $id, array $actor): never
    {
        $in = Response::input();
        try {
            $res = $this->billing->terminateCustomer($id, $in, $actor, null, 'CRM');
            $extras = [];
            if (!empty($res['odp_released'])) $extras[] = 'Port ODP dilepas';
            if (!empty($res['ip_released'])) $extras[] = 'IP Static dilepas';
            if (!empty($res['ont_restocked_serial'])) $extras[] = "ONT {$res['ont_restocked_serial']} masuk stok siap pakai";
            if (!empty($res['written_off_count'])) $extras[] = "{$res['written_off_count']} inv dihapus buku";
            if (!empty($res['deposit_offset_total'])) $extras[] = 'Kompensasi deposit Rp ' . number_format((float) $res['deposit_offset_total'], 0, ',', '.');
            if (!empty($res['deposit_refunded_total'])) $extras[] = 'Refund deposit Rp ' . number_format((float) $res['deposit_refunded_total'], 0, ',', '.');
            if (!empty($res['ticket_no'])) $extras[] = "Tiket Penarikan {$res['ticket_no']} dibuat";
            $extraStr = $extras ? ' (' . implode(', ', $extras) . ')' : '';
            Response::ok($res, "Pelanggan {$res['customer_name']} resmi di-Stop Permanen & tersinkron ke seluruh modul{$extraStr}.");
        } catch (\Throwable $e) {
            $code = str_contains(strtolower($e->getMessage()), 'tidak ditemukan') ? 404 : 400;
            Response::error($e->getMessage(), $code);
        }
    }

    public function setFreeStatus(int $id, array $actor): never
    {
        $c = $this->db->queryOne('SELECT * FROM customers WHERE id = :id', [':id' => $id]);
        if (!$c) {
            Response::error('Pelanggan tidak ditemukan.', 404);
        }
        $in = Response::input();
        $isFree = !empty($in['is_free']) ? 1 : 0;
        $category = mb_substr(trim((string) ($in['free_category'] ?? 'Barter Lahan / ODP')), 0, 60) ?: 'Barter Lahan / ODP';
        $reason = mb_substr(trim((string) ($in['free_reason'] ?? '')), 0, 250);
        $freeUntil = trim((string) ($in['free_until'] ?? ''));
        if ($isFree === 1 && $freeUntil !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $freeUntil)) {
            Response::error('Format tanggal berakhir gratis harus YYYY-MM-DD.', 400);
        }

        $update = [
            'is_free' => $isFree,
            'free_category' => $isFree === 1 ? $category : '',
            'free_reason' => $isFree === 1 ? $reason : '',
            'free_until' => ($isFree === 1 && $freeUntil !== '') ? $freeUntil : null,
            'auto_isolir_exempt' => $isFree === 1 ? 1 : 0,
        ];
        if ($isFree === 1) {
            $update['installation_paid'] = 1;
        }
        $this->db->update('customers', $update, 'id = :id', [':id' => $id]);

        // If customer was isolated and is now turned into Free Customer, auto-activate & sync EXRadius
        $autoActivated = false;
        if ($isFree === 1 && ($c['status'] ?? '') === 'isolated') {
            $this->billing->activateCustomer($id, $actor);
            $autoActivated = true;
        }

        if ($isFree === 1) {
            $untilTxt = $freeUntil !== '' ? " s/d {$freeUntil}" : ' (Permanen)';
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'CUSTOMER_FREE_SET', "Menetapkan {$c['full_name']} ({$c['customer_code']}) sebagai Pelanggan GRATIS [{$category}]{$untilTxt}" . ($reason ? " — {$reason}" : ''), 'customer', $id);
            Response::ok(['id' => $id, 'is_free' => 1, 'auto_activated' => $autoActivated], "Pelanggan {$c['full_name']} ditetapkan sebagai Pelanggan Gratis [{$category}]{$untilTxt}. Bebas invoice & bebas auto-isolir" . ($autoActivated ? ' (layanan langsung diaktifkan kembali).' : '.'));
        } else {
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'CUSTOMER_FREE_REVOKE', "Mengubah {$c['full_name']} ({$c['customer_code']}) kembali menjadi Pelanggan Berbayar (Normal)", 'customer', $id);
            Response::ok(['id' => $id, 'is_free' => 0], "Pelanggan {$c['full_name']} dikembalikan ke status Pelanggan Berbayar (akan ditagih pada siklus invoice berikutnya).");
        }
    }

    public function listPackages(): never
    {
        $rows = $this->db->query(
            "SELECT p.*,
                    (SELECT COUNT(*) FROM customers c WHERE c.package_id = p.id AND c.status != 'terminated') AS subscriber_count,
                    (SELECT COUNT(*) FROM customers c WHERE c.package_id = p.id AND c.status = 'active') AS active_subscriber_count
             FROM packages p ORDER BY p.is_active DESC, p.category ASC, p.price ASC"
        );
        $canMoney = $this->auth->canViewMoney();
        foreach ($rows as &$r) {
            $r['subscriber_count'] = (int) ($r['subscriber_count'] ?? 0);
            $r['active_subscriber_count'] = (int) ($r['active_subscriber_count'] ?? 0);
            $r['monthly_revenue_est'] = $canMoney
                ? (($r['category'] ?? 'pppoe') === 'hotspot' ? 0 : round((float) $r['price'] * $r['active_subscriber_count']))
                : null;
            $r['reseller_margin'] = $canMoney ? round((float) ($r['reseller_margin'] ?? 0), 2) : null;
            $r['biller_fee'] = $canMoney ? round((float) ($r['biller_fee'] ?? 0), 2) : null;
            $r['mitra_sales_fee'] = $canMoney ? round((float) ($r['mitra_sales_fee'] ?? 0), 2) : null;
            $r['reseller_modal'] = $canMoney ? max(0, round((float) $r['price'] - $r['reseller_margin'], 2)) : null;
            if (!$canMoney) {
                $r['price'] = null;
                $r['installation_fee'] = null;
            }
            $pkgCat = (string) ($r['category'] ?? 'pppoe');
            $rawAt = strtolower(trim((string) ($r['access_type'] ?? '')));
            if ($pkgCat === 'dedicated' && $rawAt !== 'static_ip') {
                $rawAt = 'static_ip';
            } elseif ($pkgCat === 'hotspot' && !in_array($rawAt, ['hotspot', 'voucher'], true)) {
                $isVcr = str_starts_with(strtoupper((string) ($r['code'] ?? '')), 'VCR')
                    || stripos((string) ($r['name'] ?? ''), 'voucher') !== false
                    || (float) ($r['reseller_margin'] ?? 0) > 0;
                $rawAt = $isVcr ? 'voucher' : 'hotspot';
            } elseif ($rawAt === '') {
                $rawAt = 'pppoe';
            }
            $r['access_type'] = $rawAt;
            $r['accent_color'] = ($r['accent_color'] ?? '') ?: '#4f46e5';
            $r['validity_unit'] = ($r['validity_unit'] ?? '') ?: 'days';
            $r['validity_value'] = (int) ($r['validity_value'] ?? 0);
            $rawDays = max(1, (int) ($r['validity_days'] ?? 30));
            if ($r['validity_value'] <= 0 || ($r['validity_unit'] === 'days' && $r['validity_value'] <= 1 && $rawDays > 1)) {
                if ($rawDays >= 360 && ($rawDays % 365) <= 5) {
                    $r['validity_unit'] = 'years';
                    $r['validity_value'] = max(1, (int) round($rawDays / 365));
                } elseif ($rawDays >= 28 && ($rawDays % 30) <= 2) {
                    $r['validity_unit'] = 'months';
                    $r['validity_value'] = max(1, (int) round($rawDays / 30));
                } else {
                    $r['validity_unit'] = 'days';
                    $r['validity_value'] = $rawDays;
                }
            }
            $r['mikrotik_rate_limit'] = BandwidthHelper::buildRateLimitString($r);
        }
        Response::ok($rows);
    }

    public function savePackage(array $actor): never
    {
        $in = Response::input();
        $id = isset($in['id']) && (int) $in['id'] > 0 ? (int) $in['id'] : null;
        $existing = $id ? $this->db->queryOne('SELECT * FROM packages WHERE id = :id', [':id' => $id]) : null;
        if ($id && !$existing) {
            Response::error('Paket / Profil tidak ditemukan.', 404);
        }

        $name = trim((string) ($in['name'] ?? ''));
        $allowedAccessTypes = ['pppoe', 'hotspot', 'voucher', 'static_ip', 'other'];
        $rawAccessType = strtolower(trim((string) ($in['access_type'] ?? '')));
        if ($rawAccessType === '' || !in_array($rawAccessType, $allowedAccessTypes, true)) {
            $fallbackCat = (string) ($in['category'] ?? (!empty($in['is_voucher_profile']) ? 'hotspot' : ($existing['access_type'] ?? $existing['category'] ?? 'pppoe')));
            $rawAccessType = match ($fallbackCat) {
                'dedicated' => 'static_ip',
                'hotspot'   => !empty($in['is_voucher_profile']) ? 'voucher' : 'hotspot',
                'voucher'   => 'voucher',
                'static_ip' => 'static_ip',
                'other'     => 'other',
                default     => 'pppoe',
            };
        }

        $derivedCat = match ($rawAccessType) {
            'hotspot', 'voucher' => 'hotspot',
            'static_ip'          => 'dedicated',
            default              => 'pppoe',
        };
        $rawCat = (string) ($in['category'] ?? '');
        $category = in_array($rawCat, ['pppoe', 'dedicated', 'hotspot'], true) ? $rawCat : $derivedCat;
        if (isset($in['access_type']) && $in['access_type'] !== '') {
            $category = $derivedCat;
        }

        $code = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', trim((string) ($in['code'] ?? ($existing['code'] ?? '')))));

        if ($name === '') {
            Response::error('Nama paket / profil wajib diisi.', 400);
        }
        if ($code === '') {
            $baseSlug = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '-', $name));
            $baseSlug = trim(substr($baseSlug, 0, 20), '-') ?: 'PKG';
            $prefix = match ($rawAccessType) {
                'hotspot'   => 'HS-',
                'voucher'   => 'VCH-',
                'static_ip' => 'BIZ-',
                'other'     => 'PKT-',
                default     => 'HOME-',
            };
            $code = $prefix . $baseSlug;
            $suf = 2;
            while ($this->db->queryOne('SELECT id FROM packages WHERE UPPER(code) = :c' . ($id ? ' AND id != :id' : ''), $id ? [':c' => $code, ':id' => $id] : [':c' => $code])) {
                $code = $prefix . substr($baseSlug, 0, 15) . '-' . $suf++;
            }
        }

        // Duplicate code check (prevents SQL UNIQUE constraint crash)
        $dup = $id
            ? $this->db->queryOne('SELECT id, name FROM packages WHERE UPPER(code) = :c AND id != :id', [':c' => $code, ':id' => $id])
            : $this->db->queryOne('SELECT id, name FROM packages WHERE UPPER(code) = :c', [':c' => $code]);
        if ($dup) {
            Response::error("Kode paket '{$code}' sudah digunakan oleh paket '{$dup['name']}'. Gunakan kode lain.", 400);
        }

        $isFreeCustProfile = ($category === 'hotspot' && !empty($in['is_free_customer_profile'])) ? 1 : 0;
        $isUnlimitedFree = ($category === 'hotspot' && !empty($in['is_unlimited_free']) && !$isFreeCustProfile) ? 1 : 0;

        $speedDown = max(1, min(100000, (int) ($in['speed_down_mbps'] ?? ($existing['speed_down_mbps'] ?? ($category === 'hotspot' ? 1 : 30)))));
        $speedUp = max(1, min(100000, (int) ($in['speed_up_mbps'] ?? ($existing['speed_up_mbps'] ?? ($category === 'hotspot' ? 1 : 15)))));

        $rateLimitStr = trim((string) ($in['rate_limit_str'] ?? ($existing['rate_limit_str'] ?? '')));
        $clearLegacyBurst = false;
        if (array_key_exists('rate_limit_str', $in) && !empty($in['is_voucher_profile'])) {
            $clearLegacyBurst = true;
        }
        if ($rateLimitStr !== '') {
            $parsedRate = BandwidthHelper::parseRateLimitPair($rateLimitStr);
            if (!$parsedRate) {
                Response::error("Format Rate Limit '{$rateLimitStr}' tidak valid. Contoh: 4M/4M atau 4M/4M 0/0 0/0 0/0 8 0/0.", 400);
            }
            $rateLimitStr = $parsedRate['normalized'];
            if (empty($in['speed_down_mbps'])) {
                $speedDown = $parsedRate['down_mbps'];
            }
            if (empty($in['speed_up_mbps'])) {
                $speedUp = $parsedRate['up_mbps'];
            }
        }

        $price = max(0.0, (float) ($in['price'] ?? ($existing['price'] ?? 0)));
        $resellerMargin = max(0.0, (float) ($in['reseller_margin'] ?? ($existing['reseller_margin'] ?? 0)));
        $billerFee = max(0.0, (float) ($in['biller_fee'] ?? ($existing['biller_fee'] ?? 0)));
        $mitraSalesFee = max(0.0, (float) ($in['mitra_sales_fee'] ?? ($existing['mitra_sales_fee'] ?? 0)));
        if ($isFreeCustProfile || $isUnlimitedFree) {
            $price = 0.0;
            $resellerMargin = 0.0;
            $billerFee = 0.0;
            $mitraSalesFee = 0.0;
        } else {
            if ($resellerMargin > $price) {
                Response::error('Fee Reseller / Margin Mitra tidak boleh melebihi Harga Jual Paket.', 400);
            }
            if ($price > 0 && $billerFee > $price) {
                Response::error('Fee Loket Biller tidak boleh melebihi Harga Jual Paket.', 400);
            }
        }

        $sessionDuration = trim((string) ($in['session_duration'] ?? ($existing['session_duration'] ?? '')));
        $rawUnit = strtolower(trim((string) ($in['validity_unit'] ?? ($existing['validity_unit'] ?? ($category === 'hotspot' ? 'days' : 'months')))));
        $allowedUnits = ['hours', 'days', 'weeks', 'months', 'years'];
        $validityUnit = in_array($rawUnit, $allowedUnits, true) ? $rawUnit : 'days';
        $validityValue = max(1, min(3650, (int) ($in['validity_value'] ?? ($in['validity_days'] ?? ($validityUnit === 'months' ? 1 : 30)))));
        $validityDays = match ($validityUnit) {
            'hours'  => $validityValue,
            'weeks'  => min(3650, $validityValue * 7),
            'months' => min(3650, $validityValue * 30),
            'years'  => min(3650, $validityValue * 365),
            default  => $validityValue,
        };

        if ($isUnlimitedFree) {
            $sessionDuration = 'unlimited';
            $validityDays = 3650;
            $validityValue = 3650;
            $validityUnit = 'days';
        } elseif ($category === 'hotspot' && $sessionDuration !== '') {
            $secs = BandwidthHelper::parseMikrotikDurationToSeconds($sessionDuration);
            if ($secs === null || ($secs <= 0 && !$isFreeCustProfile)) {
                Response::error("Format Durasi Sesi '{$sessionDuration}' tidak valid. Contoh valid: 30m, 1h, 3h, 1d, 7d, 30d.", 400);
            }
            if ($secs > 0) {
                if ($secs < 86400 || $secs % 86400 !== 0) {
                    $validityUnit = 'hours';
                    $validityDays = max(1, (int) ceil($secs / 3600));
                    $validityValue = $validityDays;
                } else {
                    $validityUnit = 'days';
                    $validityDays = max(1, (int) round($secs / 86400));
                    $validityValue = $validityDays;
                }
            }
        } elseif ($category === 'hotspot' && !empty($in['is_voucher_profile']) && !$isFreeCustProfile) {
            Response::error('Durasi Sesi (MikroTik Format) wajib dipilih.', 400);
        }

        $showInPortal = ($isFreeCustProfile || $isUnlimitedFree || $price <= 0) ? 0 : (array_key_exists('show_in_portal', $in) ? (!empty($in['show_in_portal']) ? 1 : 0) : (int) ($existing['show_in_portal'] ?? 1));
        $requireKasbon = (!$isFreeCustProfile && !$isUnlimitedFree && $price > 0 && (array_key_exists('require_kasbon', $in) ? !empty($in['require_kasbon']) : !empty($existing['require_kasbon']))) ? 1 : 0;

        $freePsb = ($category === 'hotspot') ? 1 : (!empty($in['free_installation']) ? 1 : 0);
        $psbFee = $freePsb ? 0 : max(0, (float) ($in['installation_fee'] ?? 250000));
        $fupQuota = max(0, (int) ($in['fup_quota_gb'] ?? 0));
        $fupDown = $fupQuota > 0 ? max(1, min($speedDown, (int) ($in['fup_speed_down_mbps'] ?? max(2, (int) round($speedDown * 0.25))))) : 0;
        $fupUp = $fupQuota > 0 ? max(1, min($speedUp, (int) ($in['fup_speed_up_mbps'] ?? max(1, (int) round($speedUp * 0.25))))) : 0;

        $defaultPool = match ($category) {
            'hotspot'   => 'POOL-HOTSPOT',
            'dedicated' => 'POOL-DEDICATED',
            default     => 'POOL-PPPOE',
        };
        $defaultPrio = $category === 'dedicated' ? 1 : 8;
        $defaultSla = $category === 'dedicated' ? 99.9 : ($category === 'hotspot' ? 98.5 : 99.0);
        $defaultRatio = $category === 'dedicated' ? '1:1 Dedicated' : ($category === 'hotspot' ? 'Shared WiFi' : 'Up to');

        $profile = trim((string) ($in['mikrotik_profile'] ?? ($existing['mikrotik_profile'] ?? '')));
        if ($profile === '') {
            $profile = 'PROF-' . $code;
        }
        $burstTime = trim((string) ($in['burst_time'] ?? '16/16'));
        if (!preg_match('/^\d+\/\d+$/', $burstTime)) {
            $burstTime = '16/16';
        }

        $useCustomProfile = array_key_exists('use_custom_profile', $in) ? (!empty($in['use_custom_profile']) ? 1 : 0) : (int) ($existing['use_custom_profile'] ?? 0);
        $useAddressList = array_key_exists('use_address_list', $in) ? (!empty($in['use_address_list']) ? 1 : 0) : (int) ($existing['use_address_list'] ?? 0);
        $addressList = $useAddressList ? mb_substr(trim((string) ($in['address_list'] ?? ($existing['address_list'] ?? ''))), 0, 80) : '';

        $rawAccent = trim((string) ($in['accent_color'] ?? ($existing['accent_color'] ?? '#4f46e5')));
        $accentColor = preg_match('/^#[0-9a-fA-F]{6}$/', $rawAccent) ? strtolower($rawAccent) : '#4f46e5';

        $data = [
            'code'                      => $code,
            'name'                      => $name,
            'category'                  => $category,
            'access_type'               => $rawAccessType,
            'accent_color'              => $accentColor,
            'speed_down_mbps'           => $speedDown,
            'speed_up_mbps'             => $speedUp,
            'burst_limit'               => $clearLegacyBurst ? '' : trim((string) ($in['burst_limit'] ?? ($existing['burst_limit'] ?? ''))),
            'burst_threshold'           => $clearLegacyBurst ? '' : trim((string) ($in['burst_threshold'] ?? ($existing['burst_threshold'] ?? ''))),
            'burst_time'                => $burstTime,
            'priority'                  => max(1, min(8, (int) ($in['priority'] ?? $defaultPrio))),
            'fup_quota_gb'              => $fupQuota,
            'fup_speed_down_mbps'       => $fupDown,
            'fup_speed_up_mbps'         => $fupUp,
            'price'                     => $price,
            'reseller_margin'           => $resellerMargin,
            'biller_fee'                => $billerFee,
            'mitra_sales_fee'           => $mitraSalesFee,
            'installation_fee'          => $psbFee,
            'free_installation'         => $freePsb,
            'ppn_included'              => !empty($in['ppn_included']) ? 1 : 0,
            'mikrotik_profile'          => $profile,
            'ip_pool'                   => trim((string) ($in['ip_pool'] ?? '')) ?: $defaultPool,
            'address_list'              => $addressList,
            'use_custom_profile'        => $useCustomProfile,
            'use_address_list'          => $useAddressList,
            'shared_users'              => max(1, min(50, (int) ($in['shared_users'] ?? ($existing['shared_users'] ?? 1)))),
            'validity_days'             => $validityDays,
            'validity_value'            => $validityValue,
            'validity_unit'             => $validityUnit,
            'session_duration'          => $sessionDuration,
            'rate_limit_str'            => $rateLimitStr,
            'is_free_customer_profile'  => $isFreeCustProfile,
            'is_unlimited_free'         => $isUnlimitedFree,
            'show_in_portal'            => $showInPortal,
            'require_kasbon'            => $requireKasbon,
            'sla_percent'               => max(90.0, min(100.0, (float) ($in['sla_percent'] ?? $defaultSla))),
            'ratio_label'               => mb_substr(trim((string) ($in['ratio_label'] ?? '')) ?: $defaultRatio, 0, 25),
            'promo_badge'               => mb_substr(trim((string) ($in['promo_badge'] ?? '')), 0, 60),
            'description'               => trim((string) ($in['description'] ?? '')),
            'is_active'                 => isset($in['is_active']) ? (!empty($in['is_active']) ? 1 : 0) : 1,
        ];

        $rateLimit = BandwidthHelper::buildRateLimitString($data);
        $oldGroupName = $existing ? \App\Services\ProfileSyncService::resolveGroupName($existing) : null;
        $pushRouters = !array_key_exists('sync_routers', $in) || !empty($in['sync_routers']);
        $profSync = new \App\Services\ProfileSyncService($this->db);

        if ($id) {
            $this->db->update('packages', $data, 'id = :id', [':id' => $id]);
            $savedPkg = $this->db->queryOne('SELECT * FROM packages WHERE id = :id', [':id' => $id]) ?: ($data + ['id' => $id]);
            $syncReport = $profSync->syncPackageReal($savedPkg, null, null, $oldGroupName, $pushRouters);
            $rSynced = (int) ($syncReport['mikrotik']['synced_count'] ?? 0);
            $rTotal = (int) ($syncReport['mikrotik']['routers_total'] ?? 0);
            $rNote = $pushRouters && $rTotal > 0 ? " & {$rSynced}/{$rTotal} Router MikroTik" : '';
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'PACKAGE_UPDATE', "Update paket {$name} ({$code}) • Rate: {$rateLimit} • Sync EXRadius{$rNote}", 'package', $id);
            Response::ok([
                'id' => $id,
                'mikrotik_rate_limit' => $rateLimit,
                'groupname' => $syncReport['radius']['groupname'] ?? $profile,
                'radius' => $syncReport['radius'],
                'mikrotik' => $syncReport['mikrotik'],
            ], "Paket '{$name}' diperbarui & tersinkron ke EXRadius SQL{$rNote} ({$rateLimit}).");
        }

        $data['created_at'] = date('Y-m-d H:i:s');
        $newId = $this->db->insert('packages', $data);
        $savedPkg = $this->db->queryOne('SELECT * FROM packages WHERE id = :id', [':id' => $newId]) ?: ($data + ['id' => $newId]);
        $syncReport = $profSync->syncPackageReal($savedPkg, null, null, null, $pushRouters);
        $rSynced = (int) ($syncReport['mikrotik']['synced_count'] ?? 0);
        $rTotal = (int) ($syncReport['mikrotik']['routers_total'] ?? 0);
        $rNote = $pushRouters && $rTotal > 0 ? " & {$rSynced}/{$rTotal} Router MikroTik" : '';
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'PACKAGE_CREATE', "Paket baru {$name} ({$code}) • Rate: {$rateLimit} • Sync EXRadius{$rNote}", 'package', $newId);
        Response::ok([
            'id' => $newId,
            'mikrotik_rate_limit' => $rateLimit,
            'groupname' => $syncReport['radius']['groupname'] ?? $profile,
            'radius' => $syncReport['radius'],
            'mikrotik' => $syncReport['mikrotik'],
        ], "Paket baru '{$name}' ditambahkan & tersinkron ke EXRadius SQL{$rNote} ({$rateLimit}).");
    }

    public function syncPackageNetwork(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? ($in['package_id'] ?? ($_GET['id'] ?? 0)));
        $routerId = !empty($in['router_id']) ? (int) $in['router_id'] : null;
        $profSync = new \App\Services\ProfileSyncService($this->db);

        if ($id > 0) {
            $pkg = $this->db->queryOne('SELECT * FROM packages WHERE id = :id', [':id' => $id]);
            if (!$pkg) {
                Response::error('Paket / Profil tidak ditemukan.', 404);
            }
            $res = $profSync->syncPackageReal($pkg, $popScope, $routerId, null, true);
            $rSynced = (int) ($res['mikrotik']['synced_count'] ?? 0);
            $rFail = (int) ($res['mikrotik']['failed_count'] ?? 0);
            $rTot = (int) ($res['mikrotik']['routers_total'] ?? 0);
            $this->auth->audit(
                (int) $actor['id'],
                $actor['full_name'],
                'PACKAGE_REAL_SYNC',
                "Sync real profil {$pkg['name']} ({$res['radius']['groupname']}) → EXRadius SQL & {$rSynced}/{$rTot} MikroTik (Gagal: {$rFail})",
                'package',
                $id
            );
            $msg = "Profil '{$pkg['name']}' disinkronkan ke EXRadius SQL"
                . ($rTot > 0 ? " & {$rSynced}/{$rTot} router MikroTik" . ($rFail > 0 ? " ({$rFail} gagal/unreachable)" : '') : ' (belum ada router aktif)')
                . '.';
            Response::ok($res, $msg);
        }

        $res = $profSync->syncAllPackages($popScope, true);
        $this->auth->audit(
            (int) $actor['id'],
            $actor['full_name'],
            'PACKAGE_REAL_SYNC_ALL',
            "Sync massal {$res['packages_count']} profil paket ke EXRadius SQL & {$res['router_profiles_synced']} profil router MikroTik",
            'package',
            0
        );
        Response::ok($res, "{$res['packages_count']} profil paket & hotspot berhasil disinkronkan ke EXRadius SQL & {$res['router_profiles_synced']} profil router MikroTik.");
    }

    public function deletePackage(int $id, array $actor): never
    {
        $pkg = $this->db->queryOne('SELECT * FROM packages WHERE id = :id', [':id' => $id]);
        if (!$pkg) {
            Response::error('Paket tidak ditemukan.', 404);
        }
        $usedCust = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM customers WHERE package_id = :id', [':id' => $id])['c'] ?? 0);
        if ($usedCust > 0) {
            Response::error("Paket '{$pkg['name']}' tidak dapat dihapus karena masih digunakan oleh {$usedCust} pelanggan. Nonaktifkan paket saja jika tidak ingin dijual lagi.", 400);
        }
        $usedInv = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM invoices WHERE package_id = :id', [':id' => $id])['c'] ?? 0);
        if ($usedInv > 0) {
            Response::error("Paket '{$pkg['name']}' memiliki {$usedInv} riwayat invoice. Ubah statusnya menjadi Nonaktif agar histori keuangan tetap utuh.", 400);
        }
        (new \App\Services\ProfileSyncService($this->db))->removePackageFromRadius($pkg);
        $this->db->execute('DELETE FROM packages WHERE id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'PACKAGE_DELETE', "Menghapus paket {$pkg['name']} ({$pkg['code']}) & grup EXRadius", 'package', $id);
        Response::ok(null, "Paket '{$pkg['name']}' & grup EXRadius berhasil dihapus.");
    }

    // ================= CUSTOMER ONLINE / OFFLINE MONITOR (PPPoE & HOTSPOT) =================

    public function customerMonitor(?int $popScope = null): never
    {
        if (!$this->custMonitor) {
            Response::error('Service Customer Monitor tidak tersedia.', 500);
        }
        Response::ok($this->custMonitor->getMonitorData($popScope, $_GET));
    }

    public function customerMonitorDetail(): never
    {
        if (!$this->custMonitor) {
            Response::error('Service Customer Monitor tidak tersedia.', 500);
        }
        $id = (int) ($_GET['id'] ?? $_GET['customer_id'] ?? 0);
        if ($id <= 0) {
            Response::error('ID pelanggan wajib diisi.', 400);
        }
        try {
            Response::ok($this->custMonitor->getCustomerSessionDetail($id));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function customerMonitorKick(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) {
            Response::error('ID pelanggan tidak valid.', 400);
        }
        try {
            $res = $this->custMonitor->kickCustomer($id, $actor, trim((string) ($in['reason'] ?? 'Admin-Kick')), trim((string) ($in['target'] ?? 'main')));
            Response::ok($res, 'Sesi pelanggan berhasil diputus via RADIUS CoA PoD & MikroTik.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function customerMonitorConnect(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) {
            Response::error('ID pelanggan tidak valid.', 400);
        }
        try {
            $res = $this->custMonitor->connectCustomer($id, $actor, trim((string) ($in['target'] ?? 'main')));
            Response::ok($res, 'Sesi pelanggan berhasil dihubungkan & disinkronkan ke EXRadius.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function customerMonitorIsolate(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) {
            Response::error('ID pelanggan tidak valid.', 400);
        }
        try {
            $res = $this->custMonitor->isolateCustomer($id, trim((string) ($in['reason'] ?? 'Isolir manual dari Monitor Sesi')), $actor);
            Response::ok($res, 'Pelanggan berhasil diisolir & diputus via CoA PoD.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function customerMonitorActivate(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) {
            Response::error('ID pelanggan tidak valid.', 400);
        }
        try {
            $res = $this->custMonitor->activateCustomer($id, $actor);
            Response::ok($res, 'Layanan pelanggan berhasil diaktifkan kembali.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function customerMonitorSuspend(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) {
            Response::error('ID pelanggan tidak valid.', 400);
        }
        try {
            $res = $this->custMonitor->suspendCustomer(
                $id,
                trim((string) ($in['reason'] ?? 'Cuti sementara')),
                trim((string) ($in['resume_date'] ?? '')),
                $actor
            );
            Response::ok($res, 'Pelanggan berhasil di-Suspend (Cuti) & sesi diputus.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function customerMonitorResetMac(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) {
            Response::error('ID pelanggan tidak valid.', 400);
        }
        try {
            $res = $this->custMonitor->resetMacBinding($id, $actor);
            Response::ok($res, 'MAC Address binding pelanggan berhasil direset.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function customerMonitorUpdateService(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) {
            Response::error('ID pelanggan tidak valid.', 400);
        }
        try {
            $res = $this->custMonitor->updateServiceAndCoa($id, $in, $actor);
            Response::ok($res, 'Profil layanan / CoA Speed & EXRadius pelanggan berhasil diperbarui.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function customerMonitorCleanupStale(array $actor): never
    {
        try {
            $res = $this->custMonitor->cleanupStaleBlockedSessions($actor);
            Response::ok($res, "{$res['cleaned_count']} sesi menggantung pada pelanggan terblokir berhasil diputus.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function customerMonitorBatch(array $actor): never
    {
        $in = Response::input();
        $ids = is_array($in['ids'] ?? null) ? $in['ids'] : [];
        $action = trim((string) ($in['action'] ?? ''));
        $reason = trim((string) ($in['reason'] ?? ''));
        try {
            $res = $this->custMonitor->batchAction($ids, $action, $actor, $reason);
            Response::ok($res, "Berhasil memproses {$res['processed']} pelanggan ({$action}).");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function replaceCustomerOnt(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? $in['customer_id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) {
            Response::error('ID pelanggan tidak valid.', 400);
        }
        try {
            $svc = new \App\Services\OntStockService($this->db, $this->auth);
            $res = $svc->replaceCustomerOnt($id, $in, $actor, $popScope);
            Response::ok(
                $res,
                "ONT {$res['customer_name']} diganti: " . ($res['old_ont_serial'] ?: '-') . " → {$res['new_ont_serial']}."
            );
        } catch (\Throwable $e) {
            $code = str_contains(strtolower($e->getMessage()), 'tidak ditemukan') ? 404 : 400;
            Response::error($e->getMessage(), $code);
        }
    }
}
