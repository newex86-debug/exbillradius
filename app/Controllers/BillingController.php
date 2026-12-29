<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;
use App\Services\BillingService;
use App\Services\GlobalCashbookService;
use App\Services\TaxComplianceService;

class BillingController
{
    private Database $db;
    private Auth $auth;
    private BillingService $billing;
    private GlobalCashbookService $cashbook;
    private TaxComplianceService $tax;

    public function __construct(
        Database $db,
        Auth $auth,
        BillingService $billing,
        ?GlobalCashbookService $cashbook = null,
        ?TaxComplianceService $tax = null
    ) {
        $this->db = $db;
        $this->auth = $auth;
        $this->billing = $billing;
        $this->cashbook = $cashbook ?? new GlobalCashbookService($db, $auth);
        $this->tax = $tax ?? new TaxComplianceService($db, $auth, null, $this->cashbook);
    }

    private function sanitizeDate(string $val): string
    {
        $val = trim($val);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $val) ? $val : '';
    }

    private function applyDateFilter(array &$where, array &$params, string $dateField, string $dateFrom, string $dateTo, string $prefix = 'df'): void
    {
        if ($dateFrom === '' && $dateTo === '') {
            return;
        }
        $colExpr = match ($dateField) {
            'issue_date'    => 'i.issue_date',
            'paid_at'       => "SUBSTR(COALESCE(i.paid_at, ''), 1, 10)",
            'promised_date' => "(SELECT pp2.promised_date FROM payment_promises pp2 WHERE pp2.invoice_id = i.id ORDER BY pp2.id DESC LIMIT 1)",
            default         => 'i.due_date',
        };
        if ($dateField === 'paid_at') {
            $where[] = "i.paid_at IS NOT NULL AND i.paid_at != ''";
        } elseif ($dateField === 'promised_date') {
            $where[] = "EXISTS (SELECT 1 FROM payment_promises pp3 WHERE pp3.invoice_id = i.id)";
        }
        if ($dateFrom !== '') {
            $where[] = "{$colExpr} >= :{$prefix}_from";
            $params[":{$prefix}_from"] = $dateFrom;
        }
        if ($dateTo !== '') {
            $where[] = "{$colExpr} <= :{$prefix}_to";
            $params[":{$prefix}_to"] = $dateTo;
        }
    }

    public function listInvoices(?int $popId = null): never
    {
        $status = trim((string) ($_GET['status'] ?? ''));
        $tab = trim((string) ($_GET['tab'] ?? 'all'));
        $period = trim((string) ($_GET['period'] ?? ''));
        $area = trim((string) ($_GET['area'] ?? ''));
        $dateField = trim((string) ($_GET['date_field'] ?? 'due_date'));
        if (!in_array($dateField, ['due_date', 'issue_date', 'paid_at', 'promised_date'], true)) {
            $dateField = 'due_date';
        }
        $dateFrom = $this->sanitizeDate((string) ($_GET['date_from'] ?? ''));
        $dateTo = $this->sanitizeDate((string) ($_GET['date_to'] ?? ''));
        $q = trim((string) ($_GET['q'] ?? ''));

        $today = date('Y-m-d');
        $curYm = date('Y-m');
        $monthStart = date('Y-m-01');
        // Auto-sync overdue status & expired active promises (Wanprestasi)
        $this->db->execute("UPDATE invoices SET status = 'overdue' WHERE status = 'unpaid' AND due_date < :today", [':today' => $today]);
        $this->db->execute("UPDATE payment_promises SET status = 'breached' WHERE status = 'active' AND promised_date < :today", [':today' => $today]);

        $where = ['1=1'];
        $params = [];

        if ($popId) {
            $where[] = 'c.pop_id = :pid';
            $params[':pid'] = $popId;
        }

        if ($tab === 'paid') {
            $where[] = "i.status = 'paid'";
        } elseif ($tab === 'unpaid') {
            $where[] = "i.status = 'unpaid'";
        } elseif ($tab === 'unpaid_all') {
            $where[] = "i.status IN ('unpaid', 'overdue', 'partial') AND COALESCE(c.status, '') != 'terminated'";
        } elseif ($tab === 'overdue') {
            $where[] = "i.status = 'overdue'";
        } elseif ($tab === 'overdue_prev') {
            $where[] = "i.status = 'overdue' AND (i.billing_period < :op_ym OR (COALESCE(i.billing_period, '') = '' AND i.due_date < :op_ms))";
            $params[':op_ym'] = $curYm;
            $params[':op_ms'] = $monthStart;
        } elseif ($tab === 'overdue_current') {
            $where[] = "i.status = 'overdue' AND NOT (i.billing_period < :oc_ym OR (COALESCE(i.billing_period, '') = '' AND i.due_date < :oc_ms))";
            $params[':oc_ym'] = $curYm;
            $params[':oc_ms'] = $monthStart;
        } elseif ($tab === 'partial') {
            $where[] = "i.status = 'partial'";
        } elseif ($tab === 'promise') {
            $where[] = "EXISTS (SELECT 1 FROM payment_promises pp WHERE pp.invoice_id = i.id AND pp.status IN ('active','breached'))";
        } elseif ($tab === 'terminated') {
            $where[] = "(c.status = 'terminated' OR i.status IN ('written_off', 'cancelled', 'void'))";
        } elseif ($status !== '' && $status !== 'all') {
            $where[] = 'i.status = :st';
            $params[':st'] = $status;
        }
        if ($period !== '' && $period !== 'all') {
            $where[] = 'i.billing_period = :per';
            $params[':per'] = $period;
        }
        if ($area !== '' && $area !== 'all') {
            $where[] = 'c.area = :area';
            $params[':area'] = $area;
        }
        $this->applyDateFilter($where, $params, $dateField, $dateFrom, $dateTo, 'inv');
        if ($q !== '') {
            $where[] = '(i.invoice_no LIKE :q OR c.full_name LIKE :q2 OR c.customer_code LIKE :q3 OR c.area LIKE :q4 OR c.phone LIKE :q5)';
            $like = '%' . $q . '%';
            $params[':q'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
            $params[':q5'] = $like;
        }

        $rows = $this->db->query(
            "SELECT i.*, c.full_name, c.customer_code, c.phone, c.area, c.status AS customer_status,
                    c.terminated_at, c.suspend_reason AS customer_stop_reason, c.device_return_status, c.credit_balance,
                    c.billing_cycle_type, c.payment_mode, c.default_payment_method,
                    p.name AS package_name,
                    (SELECT COUNT(*) FROM invoices i2 WHERE i2.customer_id = i.customer_id AND i2.status = 'overdue') AS customer_overdue_months,
                    (SELECT pp.id FROM payment_promises pp WHERE pp.invoice_id = i.id AND pp.status IN ('active','breached') ORDER BY pp.id DESC LIMIT 1) AS active_promise_id,
                    (SELECT pp.letter_no FROM payment_promises pp WHERE pp.invoice_id = i.id AND pp.status IN ('active','breached') ORDER BY pp.id DESC LIMIT 1) AS active_promise_letter,
                    (SELECT pp.promised_date FROM payment_promises pp WHERE pp.invoice_id = i.id AND pp.status IN ('active','breached') ORDER BY pp.id DESC LIMIT 1) AS active_promise_date,
                    (SELECT pp.status FROM payment_promises pp WHERE pp.invoice_id = i.id AND pp.status IN ('active','breached') ORDER BY pp.id DESC LIMIT 1) AS active_promise_status,
                    COALESCE((SELECT SUM(COALESCE(pay.amount, 0) + COALESCE(pay.discount_amount, 0)) FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'pending'), 0) AS pending_amount,
                    (SELECT COUNT(*) FROM payments pay WHERE pay.customer_id = i.customer_id AND COALESCE(pay.validation_status, 'validated') = 'pending' AND COALESCE(pay.source_type, 'collector') = 'collector') AS customer_pending_collector_cnt,
                    COALESCE((SELECT SUM(COALESCE(pay.amount, 0) + COALESCE(pay.discount_amount, 0)) FROM payments pay WHERE pay.customer_id = i.customer_id AND COALESCE(pay.validation_status, 'validated') = 'pending' AND COALESCE(pay.source_type, 'collector') = 'collector'), 0) AS customer_pending_collector_amount,
                    (SELECT pay.receipt_no FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC, pay.id DESC LIMIT 1) AS last_receipt_no,
                    (SELECT pay.id FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' AND COALESCE(pay.method, '') NOT IN ('Auto-Deduct Saldo Deposit', 'Saldo Deposit') ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC, pay.id DESC LIMIT 1) AS last_rollback_payment_id,
                    (SELECT COUNT(*) FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' AND COALESCE(pay.method, '') NOT IN ('Auto-Deduct Saldo Deposit', 'Saldo Deposit')) AS validated_rollbackable_cnt,
                    (SELECT pay.validated_by FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC, pay.id DESC LIMIT 1) AS last_validated_by,
                    (SELECT pay.validated_at FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC, pay.id DESC LIMIT 1) AS last_validated_at,
                    (SELECT ca.name FROM payments pay LEFT JOIN cash_accounts ca ON ca.id = pay.cash_account_id WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC, pay.id DESC LIMIT 1) AS last_cash_account_name
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id
             LEFT JOIN packages p ON p.id = i.package_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY " . (in_array($tab, ['overdue', 'overdue_prev', 'overdue_current'], true) ? 'i.due_date ASC, i.id DESC' : "i.billing_period DESC, CASE WHEN i.status = 'overdue' THEN 0 WHEN i.status = 'partial' THEN 1 WHEN i.status = 'unpaid' THEN 2 ELSE 3 END, i.id DESC") . "
             LIMIT 200",
            $params
        );
        $cycleRules = $this->db->query("SELECT setting_key, setting_value FROM settings WHERE setting_group = 'cycle'");
        $ruleMap = [];
        foreach ($cycleRules as $cr) {
            $ruleMap[$cr['setting_key']] = $cr['setting_value'];
        }
        $defCycleType = (($ruleMap['cycle_default_type'] ?? 'fixed_date') === 'fixed') ? 'fixed_date' : (string) ($ruleMap['cycle_default_type'] ?? 'fixed_date');
        $defPayMode = (string) ($ruleMap['cycle_default_payment_mode'] ?? 'prepaid');
        $defPayMethod = (string) ($ruleMap['cycle_default_payment_method'] ?? 'gateway_qris');
        $todayTs = strtotime($today);
        foreach ($rows as &$r) {
            $tot = (float) $r['total_amount'];
            $paid = (float) ($r['paid_amount'] ?? 0);
            $pend = round((float) ($r['pending_amount'] ?? 0), 2);
            $r['remaining_amount'] = max(0, round($tot - $paid, 2));
            $r['pending_amount'] = $pend;
            $r['claimable_remaining'] = max(0, round($r['remaining_amount'] - $pend, 2));
            $r['paid_pct'] = $tot > 0 ? min(100, round(($paid / $tot) * 100)) : 0;
            $dueTs = !empty($r['due_date']) ? strtotime((string) $r['due_date']) : $todayTs;
            $r['overdue_days'] = (in_array((string) $r['status'], ['unpaid', 'overdue', 'partial'], true) && $dueTs < $todayTs)
                ? (int) floor(($todayTs - $dueTs) / 86400)
                : 0;
            $bp = (string) ($r['billing_period'] ?? '');
            $isOverduePrevRow = ((string) $r['status'] === 'overdue') && (($bp !== '' && $bp < $curYm) || ($bp === '' && (string) ($r['due_date'] ?? '') < $monthStart));
            $r['overdue_bucket'] = ((string) $r['status'] === 'overdue') ? ($isOverduePrevRow ? 'prev' : 'current') : null;
            $r['customer_overdue_months'] = (int) ($r['customer_overdue_months'] ?? 0);
            $r['customer_pending_collector_cnt'] = (int) ($r['customer_pending_collector_cnt'] ?? 0);
            $r['customer_pending_collector_amount'] = round((float) ($r['customer_pending_collector_amount'] ?? 0), 2);
            $effCyc = (!empty($r['billing_cycle_type']) && $r['billing_cycle_type'] !== 'inherit') ? (string) $r['billing_cycle_type'] : $defCycleType;
            $effMode = (!empty($r['payment_mode']) && $r['payment_mode'] !== 'inherit') ? (string) $r['payment_mode'] : $defPayMode;
            $effMeth = (!empty($r['default_payment_method']) && $r['default_payment_method'] !== 'inherit') ? (string) $r['default_payment_method'] : $defPayMethod;
            $r['effective_cycle_type'] = $effCyc;
            $r['effective_payment_mode'] = $effMode;
            $r['effective_payment_method'] = $effMeth;
            $r['effective_payment_method_label'] = \App\Services\SmartBillingCycleService::paymentMethodLabel($effMeth);
        }

        $periods = array_column($this->db->query('SELECT DISTINCT billing_period FROM invoices ORDER BY billing_period DESC'), 'billing_period');

        // Area breakdown (filtered by POP, period, and date range, but NOT locked to single area so chips stay clickable)
        $areaWhere = ["c.area IS NOT NULL AND c.area != ''"];
        $areaParams = [];
        if ($popId) {
            $areaWhere[] = 'c.pop_id = :apid';
            $areaParams[':apid'] = $popId;
        }
        if ($period !== '' && $period !== 'all') {
            $areaWhere[] = 'i.billing_period = :aper';
            $areaParams[':aper'] = $period;
        }
        $this->applyDateFilter($areaWhere, $areaParams, $dateField, $dateFrom, $dateTo, 'ab');
        $areaStats = $this->db->query(
            "SELECT c.area,
                    COUNT(*) AS total_cnt,
                    SUM(CASE WHEN i.status IN ('unpaid','overdue','partial') THEN 1 ELSE 0 END) AS unpaid_cnt,
                    COALESCE(SUM(CASE WHEN i.status IN ('unpaid','overdue','partial') THEN (i.total_amount - i.paid_amount) ELSE 0 END), 0) AS unpaid_amount,
                    COALESCE(SUM(CASE WHEN i.status = 'paid' THEN i.total_amount ELSE i.paid_amount END), 0) AS paid_amount
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id
             WHERE " . implode(' AND ', $areaWhere) . "
             GROUP BY c.area
             ORDER BY unpaid_cnt DESC, total_cnt DESC, c.area ASC",
            $areaParams
        );

        // Also ensure any customer area without invoices in the date slice still appears in dropdown
        $allAreasRows = $this->db->query(
            "SELECT DISTINCT area FROM customers WHERE area IS NOT NULL AND area != ''" . ($popId ? ' AND pop_id = :pid' : '') . " ORDER BY area ASC",
            $popId ? [':pid' => $popId] : []
        );
        $areaMap = [];
        foreach ($areaStats as $as) {
            $areaMap[$as['area']] = [
                'area'          => $as['area'],
                'total_cnt'     => (int) $as['total_cnt'],
                'unpaid_cnt'    => (int) $as['unpaid_cnt'],
                'unpaid_amount' => round((float) $as['unpaid_amount']),
                'paid_amount'   => round((float) $as['paid_amount']),
            ];
        }
        foreach ($allAreasRows as $ar) {
            $aName = (string) $ar['area'];
            if (!isset($areaMap[$aName])) {
                $areaMap[$aName] = [
                    'area'          => $aName,
                    'total_cnt'     => 0,
                    'unpaid_cnt'    => 0,
                    'unpaid_amount' => 0,
                    'paid_amount'   => 0,
                ];
            }
        }
        $areas = array_values($areaMap);

        // Summary KPIs & Tab Counters (respect POP, period, area, date range & search)
        $sumWhere = ['1=1'];
        $sumParams = [];
        if ($period !== '' && $period !== 'all') {
            $sumWhere[] = 'i.billing_period = :p';
            $sumParams[':p'] = $period;
        }
        if ($popId) {
            $sumWhere[] = 'c.pop_id = :pid';
            $sumParams[':pid'] = $popId;
        }
        if ($area !== '' && $area !== 'all') {
            $sumWhere[] = 'c.area = :sarea';
            $sumParams[':sarea'] = $area;
        }
        $this->applyDateFilter($sumWhere, $sumParams, $dateField, $dateFrom, $dateTo, 'sum');
        if ($q !== '') {
            $sumWhere[] = '(i.invoice_no LIKE :sq OR c.full_name LIKE :sq2 OR c.customer_code LIKE :sq3 OR c.area LIKE :sq4 OR c.phone LIKE :sq5)';
            $like = '%' . $q . '%';
            $sumParams[':sq'] = $like;
            $sumParams[':sq2'] = $like;
            $sumParams[':sq3'] = $like;
            $sumParams[':sq4'] = $like;
            $sumParams[':sq5'] = $like;
        }
        $sumParams[':sum_ym'] = $curYm;
        $sumParams[':sum_ms'] = $monthStart;
        $summary = $this->db->queryOne(
            "SELECT
                COALESCE(SUM(CASE WHEN i.status = 'paid' THEN i.total_amount ELSE i.paid_amount END), 0) AS total_paid,
                COALESCE(SUM(CASE WHEN i.status = 'unpaid' THEN (i.total_amount - i.paid_amount) ELSE 0 END), 0) AS total_unpaid,
                COALESCE(SUM(CASE WHEN i.status = 'overdue' THEN (i.total_amount - i.paid_amount) ELSE 0 END), 0) AS total_overdue,
                COALESCE(SUM(CASE WHEN i.status = 'overdue' AND (i.billing_period < :sum_ym OR (COALESCE(i.billing_period, '') = '' AND i.due_date < :sum_ms)) THEN (i.total_amount - i.paid_amount) ELSE 0 END), 0) AS total_overdue_prev,
                COALESCE(SUM(CASE WHEN i.status = 'overdue' AND NOT (i.billing_period < :sum_ym OR (COALESCE(i.billing_period, '') = '' AND i.due_date < :sum_ms)) THEN (i.total_amount - i.paid_amount) ELSE 0 END), 0) AS total_overdue_current,
                COALESCE(SUM(CASE WHEN i.status = 'partial' THEN (i.total_amount - i.paid_amount) ELSE 0 END), 0) AS total_partial_remaining,
                COALESCE(SUM(CASE WHEN i.status = 'written_off' THEN (i.total_amount - i.paid_amount) ELSE 0 END), 0) AS total_written_off,
                COALESCE(SUM(COALESCE(i.discount_amount, 0)), 0) AS total_discount,
                COUNT(*) AS cnt_all,
                SUM(CASE WHEN i.status = 'paid' THEN 1 ELSE 0 END) AS cnt_paid,
                SUM(CASE WHEN COALESCE(i.discount_amount, 0) > 0 THEN 1 ELSE 0 END) AS cnt_discounted,
                SUM(CASE WHEN i.status = 'unpaid' THEN 1 ELSE 0 END) AS cnt_unpaid,
                SUM(CASE WHEN i.status = 'overdue' THEN 1 ELSE 0 END) AS cnt_overdue,
                SUM(CASE WHEN i.status = 'overdue' AND (i.billing_period < :sum_ym OR (COALESCE(i.billing_period, '') = '' AND i.due_date < :sum_ms)) THEN 1 ELSE 0 END) AS cnt_overdue_prev,
                SUM(CASE WHEN i.status = 'overdue' AND NOT (i.billing_period < :sum_ym OR (COALESCE(i.billing_period, '') = '' AND i.due_date < :sum_ms)) THEN 1 ELSE 0 END) AS cnt_overdue_current,
                SUM(CASE WHEN i.status IN ('unpaid','overdue') THEN 1 ELSE 0 END) AS cnt_unpaid_all,
                SUM(CASE WHEN i.status = 'partial' THEN 1 ELSE 0 END) AS cnt_partial,
                SUM(CASE WHEN c.status = 'terminated' OR i.status IN ('written_off','cancelled','void') THEN 1 ELSE 0 END) AS cnt_terminated
             FROM invoices i JOIN customers c ON c.id = i.customer_id
             WHERE " . implode(' AND ', $sumWhere),
            $sumParams
        );

        // Payment Promises (also respect POP, area, period, date range & search!)
        $prWhere = ['1=1'];
        $prParams = [];
        if ($popId) {
            $prWhere[] = 'c.pop_id = :ppid';
            $prParams[':ppid'] = $popId;
        }
        if ($area !== '' && $area !== 'all') {
            $prWhere[] = 'c.area = :parea';
            $prParams[':parea'] = $area;
        }
        if ($period !== '' && $period !== 'all') {
            $prWhere[] = 'i.billing_period = :pper';
            $prParams[':pper'] = $period;
        }
        if ($dateFrom !== '' || $dateTo !== '') {
            $prDateCol = match ($dateField) {
                'issue_date' => 'i.issue_date',
                'paid_at'    => "SUBSTR(COALESCE(i.paid_at, ''), 1, 10)",
                'due_date'   => 'i.due_date',
                default      => 'pp.promised_date',
            };
            if ($dateFrom !== '') {
                $prWhere[] = "{$prDateCol} >= :pr_from";
                $prParams[':pr_from'] = $dateFrom;
            }
            if ($dateTo !== '') {
                $prWhere[] = "{$prDateCol} <= :pr_to";
                $prParams[':pr_to'] = $dateTo;
            }
        }
        if ($q !== '') {
            $prWhere[] = '(pp.letter_no LIKE :pq OR i.invoice_no LIKE :pq2 OR c.full_name LIKE :pq3 OR c.area LIKE :pq4)';
            $like = '%' . $q . '%';
            $prParams[':pq'] = $like;
            $prParams[':pq2'] = $like;
            $prParams[':pq3'] = $like;
            $prParams[':pq4'] = $like;
        }

        $promises = $this->db->query(
            "SELECT pp.*, i.invoice_no, i.billing_period, i.total_amount, i.paid_amount, i.status AS invoice_status,
                    i.subtotal, i.installation_fee, i.tax_amount, i.unique_code, i.is_prorata, i.discount_amount,
                    c.full_name, c.customer_code, c.phone, c.area, c.status AS customer_status,
                    c.billing_cycle_type, c.payment_mode, c.default_payment_method, p.name AS package_name,
                    COALESCE((SELECT SUM(COALESCE(pay.amount, 0) + COALESCE(pay.discount_amount, 0)) FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'pending'), 0) AS pending_amount,
                    (SELECT COUNT(*) FROM payments pay WHERE pay.customer_id = i.customer_id AND COALESCE(pay.validation_status, 'validated') = 'pending' AND COALESCE(pay.source_type, 'collector') = 'collector') AS customer_pending_collector_cnt,
                    COALESCE((SELECT SUM(COALESCE(pay.amount, 0) + COALESCE(pay.discount_amount, 0)) FROM payments pay WHERE pay.customer_id = i.customer_id AND COALESCE(pay.validation_status, 'validated') = 'pending' AND COALESCE(pay.source_type, 'collector') = 'collector'), 0) AS customer_pending_collector_amount
             FROM payment_promises pp
             JOIN invoices i ON i.id = pp.invoice_id
             JOIN customers c ON c.id = pp.customer_id
             LEFT JOIN packages p ON p.id = i.package_id
             WHERE " . implode(' AND ', $prWhere) . "
             ORDER BY CASE WHEN pp.status = 'active' THEN 0 WHEN pp.status = 'breached' THEN 1 ELSE 2 END, pp.id DESC LIMIT 80",
            $prParams
        );
        foreach ($promises as &$prRow) {
            $prTot = (float) ($prRow['total_amount'] ?? 0);
            $prPaid = (float) ($prRow['paid_amount'] ?? 0);
            $prPend = round((float) ($prRow['pending_amount'] ?? 0), 2);
            $prRow['pending_amount'] = $prPend;
            $prRow['customer_pending_collector_cnt'] = (int) ($prRow['customer_pending_collector_cnt'] ?? 0);
            $prRow['customer_pending_collector_amount'] = round((float) ($prRow['customer_pending_collector_amount'] ?? 0), 2);
            $prRow['claimable_remaining'] = max(0, round(max(0, $prTot - $prPaid) - $prPend, 2));
            $prCyc = (!empty($prRow['billing_cycle_type']) && $prRow['billing_cycle_type'] !== 'inherit') ? (string) $prRow['billing_cycle_type'] : $defCycleType;
            $prMode = (!empty($prRow['payment_mode']) && $prRow['payment_mode'] !== 'inherit') ? (string) $prRow['payment_mode'] : $defPayMode;
            $prMeth = (!empty($prRow['default_payment_method']) && $prRow['default_payment_method'] !== 'inherit') ? (string) $prRow['default_payment_method'] : $defPayMethod;
            $prRow['effective_cycle_type'] = $prCyc;
            $prRow['effective_payment_mode'] = $prMode;
            $prRow['effective_payment_method'] = $prMeth;
            $prRow['effective_payment_method_label'] = \App\Services\SmartBillingCycleService::paymentMethodLabel($prMeth);
        }
        unset($prRow);
        $summary['cnt_promise'] = count(array_filter($promises, fn($x) => in_array($x['status'], ['active', 'breached'], true)));

        [$cashAccounts, $companyBanks] = $this->getCashAccountsAndCompanyBanks();

        Response::ok([
            'items'         => $rows,
            'promises'      => $promises,
            'periods'       => $periods,
            'areas'         => $areas,
            'summary'       => $summary,
            'cash_accounts' => $cashAccounts,
            'company_banks' => $companyBanks,
        ]);
    }

    /**
     * Load active cash_accounts + company bank accounts configured in Settings & Buku Kas Global.
     */
    private function getCashAccountsAndCompanyBanks(): array
    {
        $cashAccounts = $this->db->query(
            'SELECT id, code, name, account_type, bank_name, account_number, is_default, pop_id
             FROM cash_accounts
             WHERE COALESCE(is_active, 1) = 1
             ORDER BY is_default DESC, id ASC'
        );

        $settingRows = $this->db->query(
            "SELECT setting_key, setting_value
             FROM settings
             WHERE setting_key IN ('bank_primary', 'bank_secondary', 'isp_legal_name', 'isp_name')"
        );
        $stMap = [];
        foreach ($settingRows as $sr) {
            $stMap[(string) $sr['setting_key']] = trim((string) ($sr['setting_value'] ?? ''));
        }

        $firstByType = [];
        foreach ($cashAccounts as $ca) {
            $t = strtolower(trim((string) ($ca['account_type'] ?? 'cash')));
            if (!isset($firstByType[$t])) {
                $firstByType[$t] = (int) $ca['id'];
            }
        }
        $defaultBankAccId = $firstByType['bank'] ?? ($firstByType['cash'] ?? (int) ($cashAccounts[0]['id'] ?? 0));

        $matchBankAccountId = static function (string $bankHint) use ($cashAccounts, $defaultBankAccId): int {
            $needle = strtolower(trim($bankHint));
            if ($needle !== '') {
                foreach ($cashAccounts as $ca) {
                    if (strtolower((string) ($ca['account_type'] ?? '')) !== 'bank') {
                        continue;
                    }
                    $hay = strtolower(trim((string) ($ca['bank_name'] ?? '') . ' ' . (string) ($ca['name'] ?? '')));
                    if (!str_contains($hay, '/') && str_contains($hay, $needle)) {
                        return (int) $ca['id'];
                    }
                }
            }
            return $defaultBankAccId;
        };

        $extractShortBank = static function (string $raw): string {
            $s = trim($raw);
            if ($s === '') {
                return '';
            }
            $parts = preg_split('/[\s\-\/(:]+/', $s);
            return mb_substr(trim((string) ($parts[0] ?? $s)), 0, 40);
        };

        $extractAccNo = static function (string $raw): string {
            if (preg_match('/\b(\d[\d\-]{4,24}\d)\b/', $raw, $m)) {
                return $m[1];
            }
            return '';
        };

        $companyBanks = [];
        $seenLabels = [];

        foreach (['bank_primary' => 'Utama', 'bank_secondary' => 'Alternatif'] as $sKey => $badge) {
            $val = $stMap[$sKey] ?? '';
            if ($val === '') {
                continue;
            }
            $short = $extractShortBank($val);
            $accNo = $extractAccNo($val);
            $seenLabels[strtolower($val)] = true;
            $companyBanks[] = [
                'key'             => $sKey,
                'label'           => $val,
                'short_name'      => $short ?: 'Bank',
                'account_number'  => $accNo,
                'badge'           => $badge,
                'account_type'    => 'bank',
                'cash_account_id' => $matchBankAccountId($short),
                'source'          => 'settings',
            ];
        }

        foreach ($cashAccounts as $ca) {
            $t = strtolower(trim((string) ($ca['account_type'] ?? 'cash')));
            if (!in_array($t, ['bank', 'gateway', 'ewallet'], true)) {
                continue;
            }
            $bName = trim((string) ($ca['bank_name'] ?? ''));
            $bNo = trim((string) ($ca['account_number'] ?? ''));
            $caName = trim((string) ($ca['name'] ?? ''));

            // Skip generic placeholder if specific company banks from settings already exist
            if ($t === 'bank' && count($companyBanks) > 0 && $bNo === '' && ($bName === '' || str_contains($bName, '/'))) {
                continue;
            }

            $disp = $bName !== '' ? $bName : $caName;
            if ($bNo !== '') {
                $disp .= " {$bNo}";
            }
            if ($caName !== '' && stripos($disp, $caName) === false) {
                $disp .= " ({$caName})";
            }
            $norm = strtolower($disp);
            if (isset($seenLabels[$norm])) {
                continue;
            }
            $seenLabels[$norm] = true;

            $companyBanks[] = [
                'key'             => 'acc_' . (int) $ca['id'],
                'label'           => $disp,
                'short_name'      => $bName !== '' ? $bName : $caName,
                'account_number'  => $bNo,
                'badge'           => $t === 'gateway' ? 'Gateway' : ($t === 'ewallet' ? 'E-Wallet' : 'Buku Kas'),
                'account_type'    => $t,
                'cash_account_id' => (int) $ca['id'],
                'source'          => 'cash_account',
            ];
        }

        if (empty($companyBanks) && $defaultBankAccId > 0) {
            foreach ($cashAccounts as $ca) {
                if ((int) $ca['id'] === $defaultBankAccId) {
                    $bName = trim((string) ($ca['bank_name'] ?? '')) ?: (string) $ca['name'];
                    $companyBanks[] = [
                        'key'             => 'acc_' . (int) $ca['id'],
                        'label'           => $bName,
                        'short_name'      => $bName,
                        'account_number'  => (string) ($ca['account_number'] ?? ''),
                        'badge'           => 'Bank',
                        'account_type'    => (string) ($ca['account_type'] ?? 'bank'),
                        'cash_account_id' => (int) $ca['id'],
                        'source'          => 'cash_account',
                    ];
                    break;
                }
            }
        }

        return [$cashAccounts, $companyBanks];
    }

    public function generateInvoices(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $period = trim((string) ($in['period'] ?? date('Y-m')));
        $notifyWa = !empty($in['notify_wa']);
        try {
            $res = $this->billing->generateMonthlyInvoices($period, $actor, $notifyWa, $popScope);
            Response::ok($res, "Berhasil menerbitkan {$res['created']} invoice periode {$period}.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function payInvoice(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $invoiceId = (int) ($in['invoice_id'] ?? 0);
        if ($invoiceId <= 0) {
            Response::error('ID Invoice tidak valid.');
        }
        $method = trim((string) ($in['method'] ?? 'QRIS Otomatis'));
        $channel = trim((string) ($in['channel'] ?? 'Admin Console'));
        $receivedBy = trim((string) ($in['collector_name'] ?? '')) ?: (string) ($actor['full_name'] ?? 'Admin');
        $notes = trim((string) ($in['notes'] ?? ''));
        $payMode = trim((string) ($in['pay_mode'] ?? 'full'));
        $payAmount = ($payMode === 'partial' && isset($in['pay_amount']) && (float) $in['pay_amount'] > 0)
            ? (float) $in['pay_amount']
            : null;
        if ($payAmount === null && isset($in['amount']) && (float) $in['amount'] > 0) {
            $payAmount = (float) $in['amount'];
        }
        $reqSource = trim((string) ($in['source_type'] ?? 'collector')) ?: 'collector';
        $reqValMode = trim((string) ($in['validation_mode'] ?? 'pending'));
        $actorRole = strtolower(trim((string) ($actor['role'] ?? '')));
        $canDirectOffice = in_array($actorRole, ['superadmin', 'admin', 'finance'], true);

        // Two-stage policy for field collectors; Direct Office Cash/TF settlement allowed strictly for Admin/Finance/Superadmin
        $validationMode = 'pending';
        if ($reqValMode === 'validated') {
            if (!$canDirectOffice || $reqSource === 'collector') {
                Response::error('Penagih lapangan wajib melalui antrean validasi di menu Validasi Setoran.', 403);
            }
            $validationMode = 'validated';
            $reqSource = 'admin';
        }

        $reqServiceAction = strtolower(trim((string) ($in['service_action'] ?? 'keep')));
        if (!in_array($reqServiceAction, ['on', 'off', 'keep'], true)) {
            $reqServiceAction = 'keep';
        }
        $serviceShieldUntil = trim((string) ($in['service_shield_until'] ?? ''));
        $discAmount = max(0.0, round((float) ($in['discount_amount'] ?? 0), 2));
        $discReason = mb_substr(trim((string) ($in['discount_reason'] ?? '')), 0, 200);

        $meta = [
            'source_type'          => $reqSource,
            'sender_name'          => trim((string) ($in['sender_name'] ?? '')),
            'transfer_bank'        => trim((string) ($in['transfer_bank'] ?? '')),
            'proof_url'            => trim((string) ($in['proof_url'] ?? '')),
            'cash_account_id'      => !empty($in['cash_account_id']) ? (int) $in['cash_account_id'] : null,
            'pop_scope'            => $popScope,
            'service_action'       => $payMode === 'partial' ? $reqServiceAction : 'keep',
            'service_shield_until' => ($payMode === 'partial' && $reqServiceAction === 'on') ? $serviceShieldUntil : null,
            'discount_amount'      => $discAmount,
            'discount_reason'      => $discReason,
        ];

        try {
            $res = $this->billing->payInvoice($invoiceId, $method, $channel, $receivedBy, $notes, (int) ($actor['id'] ?? 0), $payAmount, $validationMode, $meta);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }

        $discSuffix = !empty($res['discount_amount']) && (float) $res['discount_amount'] > 0
            ? ' (Diskon Rp ' . number_format((float) $res['discount_amount'], 0, ',', '.') . ')'
            : '';

        if (($res['validation_status'] ?? 'validated') === 'pending') {
            $msg = "Setoran {$res['receipt_no']} sebesar Rp " . number_format((float) $res['amount'], 0, ',', '.') . "{$discSuffix} dikirim ke antrean Validasi Setoran (Menunggu Validasi).";
        } elseif (!empty($res['is_partial'])) {
            $accLabel = $res['cash_account_name'] ?? 'Buku Kas Global';
            $msg = "Pembayaran kantor (sebagian) {$res['receipt_no']} Rp " . number_format((float) $res['amount'], 0, ',', '.') . "{$discSuffix} masuk {$accLabel}! Sisa tagihan: Rp " . number_format((float) $res['remaining'], 0, ',', '.') . '.';
            if (!empty($res['auto_reactivated'])) {
                $msg .= ' Internet diaktifkan / dibuka dari isolir!';
            } elseif (!empty($res['auto_isolated'])) {
                $msg .= ' Internet dimatikan / diisolir hingga pelunasan!';
            }
        } else {
            $accLabel = $res['cash_account_name'] ?? 'Buku Kas Global';
            $msg = "Pelunasan {$res['receipt_no']} LUNAS (Kas Rp " . number_format((float) $res['amount'], 0, ',', '.') . "){$discSuffix} & langsung masuk {$accLabel}!";
            if ($res['auto_reactivated']) {
                $msg .= ' Layanan pelanggan otomatis aktif kembali (Auto Un-Isolir)!';
            }
        }
        Response::ok($res, $msg);
    }

    public function createPromise(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $invoiceId = (int) ($in['invoice_id'] ?? 0);
        $promisedDate = trim((string) ($in['promised_date'] ?? ''));
        $reason = trim((string) ($in['reason'] ?? ''));
        $rawSvc = strtolower(trim((string) ($in['service_action'] ?? '')));
        if (in_array($rawSvc, ['on', 'off'], true)) {
            $serviceAction = $rawSvc;
            $autoUnisolir = $rawSvc === 'on';
        } else {
            $autoUnisolir = !empty($in['auto_unisolir']);
            $serviceAction = $autoUnisolir ? 'on' : 'off';
        }

        if ($invoiceId <= 0 || $promisedDate === '') {
            Response::error('Invoice dan tanggal janji bayar wajib diisi.');
        }
        try {
            $res = $this->billing->createPaymentPromise($invoiceId, $promisedDate, $reason, $autoUnisolir, $actor, $popScope, $serviceAction);
            $netMsg = !empty($res['auto_unisolated'])
                ? ' Internet dinyalakan sementara (Auto Un-Isolir)!'
                : (!empty($res['auto_isolated'])
                    ? ' Internet dimatikan (Diisolir hingga lunas)!'
                    : ($serviceAction === 'off' ? ' Internet tetap mati/terisolir hingga lunas.' : ' Internet tetap menyala (dilindungi s/d tanggal janji).'));
            $msg = "Surat Janji Bayar {$res['letter_no']} diterbitkan s/d {$res['promised_date']}." . $netMsg;
            Response::ok($res, $msg);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function cancelPromise(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? 0);
        if ($id <= 0) {
            Response::error('ID Surat Janji tidak valid.');
        }
        try {
            $res = $this->billing->cancelPaymentPromise($id, $actor, $popScope);
            Response::ok($res, "Surat Janji Bayar {$res['letter_no']} dibatalkan.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function runAutoIsolir(array $actor, ?int $popScope = null): never
    {
        try {
            $res = $this->billing->runAutoIsolirBatch($actor, $popScope);
            Response::ok($res, "Auto-Isolir selesai: {$res['isolated_count']} pelanggan diisolir.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function stopPreview(?int $popScope = null): never
    {
        $customerId = (int) ($_GET['customer_id'] ?? $_GET['id'] ?? 0);
        if ($customerId <= 0) {
            Response::error('ID Pelanggan tidak valid.', 400);
        }
        try {
            $data = $this->billing->getCustomerTerminationPreview($customerId, $popScope);
            Response::ok($data);
        } catch (\Throwable $e) {
            $code = str_contains(strtolower($e->getMessage()), 'tidak ditemukan') ? 404 : 400;
            Response::error($e->getMessage(), $code);
        }
    }

    public function executeStopPermanen(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance', 'noc', 'cs']);
        $in = Response::input();
        $customerId = (int) ($in['customer_id'] ?? $in['id'] ?? 0);
        if ($customerId <= 0) {
            Response::error('ID Pelanggan tidak valid.', 400);
        }
        $sourceCtx = trim((string) ($in['source_context'] ?? 'Billing & Auto-Isolir')) ?: 'Billing & Auto-Isolir';
        try {
            $res = $this->billing->terminateCustomer($customerId, $in, $actor, $popScope, $sourceCtx);
            $extras = [];
            if (!empty($res['deposit_offset_total'])) $extras[] = 'Kompensasi deposit Rp ' . number_format((float) $res['deposit_offset_total'], 0, ',', '.');
            if (!empty($res['deposit_refunded_total'])) $extras[] = 'Refund ke kas Rp ' . number_format((float) $res['deposit_refunded_total'], 0, ',', '.');
            if (!empty($res['written_off_count'])) $extras[] = "{$res['written_off_count']} inv dihapus buku";
            if (!empty($res['kept_arrears_count'])) $extras[] = "{$res['kept_arrears_count']} inv tetap ditagih";
            if (!empty($res['odp_released'])) $extras[] = 'Port ODP dilepas';
            if (!empty($res['ont_restocked_serial'])) $extras[] = "ONT {$res['ont_restocked_serial']} masuk stok siap pakai";
            if (!empty($res['ticket_no'])) $extras[] = "Tiket {$res['ticket_no']}";
            $extraStr = $extras ? ' (' . implode(', ', $extras) . ')' : '';
            Response::ok($res, "Stop Permanen {$res['customer_name']} berhasil & tersinkron menyeluruh{$extraStr}.");
        } catch (\Throwable $e) {
            $code = str_contains(strtolower($e->getMessage()), 'tidak ditemukan') ? 404 : 400;
            Response::error($e->getMessage(), $code);
        }
    }

    public function financeOverview(?int $popId = null): never
    {
        $period = trim((string) ($_GET['period'] ?? date('Y-m')));
        $cAnd = $popId ? ' AND c.pop_id = :pid' : '';
        $eWhere = $popId ? ' WHERE pop_id = :pid' : '';
        $pArg = $popId ? [':pid' => $popId] : [];

        $rAnd = $popId ? ' AND rbp.pop_id = :pid' : '';
        $custPayments = $this->db->query(
            "SELECT pay.id, pay.receipt_no, pay.amount, pay.method, COALESCE(pay.validated_at, pay.paid_at) AS paid_at, c.full_name, c.customer_code, i.invoice_no, i.billing_period, 'customer' AS source_type
             FROM payments pay
             JOIN customers c ON c.id = pay.customer_id
             JOIN invoices i ON i.id = pay.invoice_id
             WHERE COALESCE(pay.validation_status, 'validated') = 'validated'
               AND COALESCE(pay.method, '') NOT IN ('Auto-Deduct Saldo Deposit', 'Saldo Deposit'){$cAnd}
             ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC LIMIT 60",
            $pArg
        );
        $resellerPayments = $this->db->query(
            "SELECT rbp.id, rbp.payment_no AS receipt_no, rbp.amount, rbp.payment_method AS method, COALESCE(rbp.validated_at, rbp.paid_at) AS paid_at,
                    COALESCE(rb.reseller_name, 'Mitra') AS full_name,
                    COALESCE(r.code, rb.bill_no) AS customer_code,
                    rb.bill_no AS invoice_no,
                    SUBSTR(COALESCE(rbp.validated_at, rbp.paid_at), 1, 7) AS billing_period,
                    'reseller' AS source_type
             FROM reseller_bill_payments rbp
             JOIN reseller_bills rb ON rb.id = rbp.bill_id
             LEFT JOIN resellers r ON r.id = rbp.reseller_id
             WHERE COALESCE(rbp.validation_status, 'validated') = 'validated'
               AND rbp.payment_method != 'Saldo Deposit'{$rAnd}
             ORDER BY COALESCE(rbp.validated_at, rbp.paid_at) DESC LIMIT 40",
            $pArg
        );
        foreach ($resellerPayments as &$rp) {
            $rp['full_name'] = 'Reseller: ' . $rp['full_name'];
        }
        unset($rp);
        $payments = array_merge($custPayments, $resellerPayments);
        usort($payments, static fn (array $a, array $b): int => strcmp((string) ($b['paid_at'] ?? ''), (string) ($a['paid_at'] ?? '')));
        $payments = array_slice($payments, 0, 60);

        $expenses = $this->db->query(
            "SELECT e.*, pop.code AS pop_code FROM expenses e LEFT JOIN pops pop ON pop.id = e.pop_id" . ($popId ? ' WHERE e.pop_id = :pid' : '') . " ORDER BY e.expense_date DESC, e.id DESC LIMIT 60",
            $pArg
        );

        $revCustMonth = (float) ($this->db->queryOne(
            "SELECT COALESCE(SUM(pay.amount), 0) AS s FROM payments pay JOIN customers c ON c.id = pay.customer_id WHERE COALESCE(pay.validation_status, 'validated') = 'validated' AND COALESCE(pay.method, '') NOT IN ('Auto-Deduct Saldo Deposit', 'Saldo Deposit') AND COALESCE(pay.validated_at, pay.paid_at) LIKE :p{$cAnd}",
            array_merge([':p' => $period . '%'], $pArg)
        )['s'] ?? 0);
        $revResMonth = (float) ($this->db->queryOne(
            "SELECT COALESCE(SUM(rbp.amount), 0) AS s FROM reseller_bill_payments rbp
             WHERE COALESCE(rbp.validation_status, 'validated') = 'validated'
               AND rbp.payment_method != 'Saldo Deposit'
               AND COALESCE(rbp.validated_at, rbp.paid_at) LIKE :p{$rAnd}",
            array_merge([':p' => $period . '%'], $pArg)
        )['s'] ?? 0);
        $revMonth = $revCustMonth + $revResMonth;
        $expMonth = (float) ($this->db->queryOne(
            "SELECT COALESCE(SUM(amount), 0) AS s FROM expenses WHERE expense_date LIKE :p" . ($popId ? ' AND pop_id = :pid' : ''),
            array_merge([':p' => $period . '%'], $pArg)
        )['s'] ?? 0);

        $revCustAll = (float) ($this->db->queryOne(
            "SELECT COALESCE(SUM(pay.amount), 0) AS s FROM payments pay JOIN customers c ON c.id = pay.customer_id WHERE COALESCE(pay.validation_status, 'validated') = 'validated' AND COALESCE(pay.method, '') NOT IN ('Auto-Deduct Saldo Deposit', 'Saldo Deposit'){$cAnd}",
            $pArg
        )['s'] ?? 0);
        $revResAll = (float) ($this->db->queryOne(
            "SELECT COALESCE(SUM(rbp.amount), 0) AS s FROM reseller_bill_payments rbp
             WHERE COALESCE(rbp.validation_status, 'validated') = 'validated'
               AND rbp.payment_method != 'Saldo Deposit'{$rAnd}",
            $pArg
        )['s'] ?? 0);
        $revAll = $revCustAll + $revResAll;
        $expAll = (float) ($this->db->queryOne("SELECT COALESCE(SUM(amount), 0) AS s FROM expenses{$eWhere}", $pArg)['s'] ?? 0);

        $byMethod = $this->db->query(
            "SELECT pay.method, COUNT(*) AS cnt, COALESCE(SUM(pay.amount), 0) AS total
             FROM payments pay JOIN customers c ON c.id = pay.customer_id
             WHERE COALESCE(pay.validation_status, 'validated') = 'validated'
               AND COALESCE(pay.method, '') NOT IN ('Auto-Deduct Saldo Deposit', 'Saldo Deposit'){$cAnd}
             GROUP BY pay.method ORDER BY total DESC",
            $pArg
        );
        $byExpCat = $this->db->query(
            "SELECT category, COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total
             FROM expenses{$eWhere}
             GROUP BY category ORDER BY total DESC",
            $pArg
        );

        Response::ok([
            'period' => $period,
            'summary' => [
                'revenue_month' => round($revMonth),
                'expense_month' => round($expMonth),
                'net_profit_month' => round($revMonth - $expMonth),
                'profit_margin_pct' => $revMonth > 0 ? round((($revMonth - $expMonth) / $revMonth) * 100, 1) : 0,
                'revenue_total' => round($revAll),
                'expense_total' => round($expAll),
                'net_profit_total' => round($revAll - $expAll),
            ],
            'payments' => $payments,
            'expenses' => $expenses,
            'by_method' => $byMethod,
            'by_expense_category' => $byExpCat,
        ]);
    }

    public function addExpense(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $title = trim((string) ($in['title'] ?? ''));
        $amount = (float) ($in['amount'] ?? 0);
        if ($title === '' || $amount <= 0) {
            Response::error('Nama pengeluaran dan nominal valid wajib diisi.');
        }

        $cashAccId = !empty($in['cash_account_id']) ? (int) $in['cash_account_id'] : null;
        $payMethod = trim((string) ($in['payment_method'] ?? ''));
        if ($cashAccId) {
            $accRow = $this->db->queryOne('SELECT id, name, account_type FROM cash_accounts WHERE id = :id', [':id' => $cashAccId]);
            if (!$accRow) {
                Response::error('Akun Kas / Bank pembayar tidak ditemukan.', 400);
            }
            if ($payMethod === '') {
                $payMethod = match (strtolower((string) ($accRow['account_type'] ?? 'bank'))) {
                    'cash'    => 'Kas Tunai',
                    'gateway' => 'QRIS / Gateway',
                    'ewallet' => 'E-Wallet',
                    default   => 'Transfer Bank',
                };
            }
        }
        if ($payMethod === '') {
            $payMethod = 'Transfer Bank';
        }

        $seq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM expenses')['m'] ?? 0)) + 101;
        $expNo = 'EXP-' . date('Ym') . '-' . $seq;
        while ($this->db->queryOne('SELECT id FROM expenses WHERE expense_no = :n', [':n' => $expNo])) {
            $seq++;
            $expNo = 'EXP-' . date('Ym') . '-' . $seq;
        }
        $id = $this->db->insert('expenses', [
            'expense_no'      => $expNo,
            'category'        => trim((string) ($in['category'] ?? 'Operasional & Teknisi')),
            'title'           => $title,
            'amount'          => $amount,
            'expense_date'    => trim((string) ($in['expense_date'] ?? date('Y-m-d'))),
            'vendor'          => trim((string) ($in['vendor'] ?? '-')),
            'payment_method'  => $payMethod,
            'cash_account_id' => $cashAccId,
            'pop_id'          => $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : 1),
            'notes'           => trim((string) ($in['notes'] ?? '')),
            'created_by'      => $actor['full_name'],
            'created_at'      => date('Y-m-d H:i:s'),
        ]);

        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'EXPENSE_CREATE', "Pengeluaran {$expNo}: {$title} Rp " . number_format($amount, 0, ',', '.'), 'expense', $id);
        Response::ok(['id' => $id, 'expense_no' => $expNo], 'Pengeluaran operasional berhasil dicatat.');
    }

    public function exportCsv(string $type, ?int $popId = null): never
    {
        if ($type === 'customers') {
            $q = trim((string) ($_GET['q'] ?? ''));
            $status = trim((string) ($_GET['status'] ?? ''));
            $area = trim((string) ($_GET['area'] ?? ''));
            $serviceType = trim((string) ($_GET['service_type'] ?? ''));
            $freeOnly = trim((string) ($_GET['free_only'] ?? ''));
            $onlineOnly = trim((string) ($_GET['online_only'] ?? ''));
            $unpaidOnly = trim((string) ($_GET['unpaid_only'] ?? ''));

            $where = ['1=1'];
            $params = [];
            if ($popId) {
                $where[] = 'c.pop_id = :pid';
                $params[':pid'] = $popId;
            }
            if ($q !== '') {
                $where[] = '(c.full_name LIKE :q OR c.customer_code LIKE :q2 OR c.phone LIKE :q3 OR c.pppoe_username LIKE :q4 OR c.address LIKE :q5 OR c.static_ip LIKE :q6 OR c.mac_address LIKE :q7)';
                $like = '%' . $q . '%';
                $params[':q'] = $like;
                $params[':q2'] = $like;
                $params[':q3'] = $like;
                $params[':q4'] = $like;
                $params[':q5'] = $like;
                $params[':q6'] = $like;
                $params[':q7'] = $like;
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
            if ($onlineOnly === '1') {
                $where[] = "c.is_online = 1 AND c.status = 'active'";
            }
            if ($unpaidOnly === '1') {
                $where[] = "EXISTS (SELECT 1 FROM invoices iv WHERE iv.customer_id = c.id AND iv.status IN ('unpaid','overdue','partial'))";
            } elseif ($unpaidOnly === 'overdue_prev') {
                $where[] = "EXISTS (SELECT 1 FROM invoices iv WHERE iv.customer_id = c.id AND iv.status = 'overdue' AND (iv.billing_period < :uop_ym OR (COALESCE(iv.billing_period, '') = '' AND iv.due_date < :uop_ms)))";
                $params[':uop_ym'] = date('Y-m');
                $params[':uop_ms'] = date('Y-m-01');
            } elseif ($unpaidOnly === 'overdue_current') {
                $where[] = "EXISTS (SELECT 1 FROM invoices iv WHERE iv.customer_id = c.id AND iv.status = 'overdue' AND NOT (iv.billing_period < :uoc_ym OR (COALESCE(iv.billing_period, '') = '' AND iv.due_date < :uoc_ms)))";
                $params[':uoc_ym'] = date('Y-m');
                $params[':uoc_ms'] = date('Y-m-01');
            }

            $rows = $this->db->query(
                "SELECT c.customer_code, c.full_name, c.phone, c.area, c.service_type, p.name AS pkg, p.price, c.pppoe_username, c.rx_power_dbm, c.status, c.join_date
                 FROM customers c LEFT JOIN packages p ON p.id = c.package_id
                 WHERE " . implode(' AND ', $where) . " ORDER BY c.id ASC",
                $params
            );
            Response::csv('exradius_pelanggan_' . date('Ymd') . '.csv', ['Kode', 'Nama', 'Telepon', 'Area', 'Mode', 'Paket', 'Harga', 'PPPoE/User', 'Rx dBm', 'Status', 'Tgl Gabung'], $rows);
        }

        if ($type === 'invoices') {
            $tab = trim((string) ($_GET['tab'] ?? 'all'));
            $period = trim((string) ($_GET['period'] ?? ''));
            $area = trim((string) ($_GET['area'] ?? ''));
            $dateField = trim((string) ($_GET['date_field'] ?? 'due_date'));
            $dateFrom = $this->sanitizeDate((string) ($_GET['date_from'] ?? ''));
            $dateTo = $this->sanitizeDate((string) ($_GET['date_to'] ?? ''));
            $q = trim((string) ($_GET['q'] ?? ''));

            $where = ['1=1'];
            $params = [];
            if ($popId) {
                $where[] = 'c.pop_id = :pid';
                $params[':pid'] = $popId;
            }
            $curYmCsv = date('Y-m');
            $monthStartCsv = date('Y-m-01');
            if ($tab === 'paid') {
                $where[] = "i.status = 'paid'";
            } elseif ($tab === 'unpaid') {
                $where[] = "i.status = 'unpaid'";
            } elseif ($tab === 'unpaid_all') {
                $where[] = "i.status IN ('unpaid', 'overdue', 'partial') AND COALESCE(c.status, '') != 'terminated'";
            } elseif ($tab === 'overdue') {
                $where[] = "i.status = 'overdue'";
            } elseif ($tab === 'overdue_prev') {
                $where[] = "i.status = 'overdue' AND (i.billing_period < :cop_ym OR (COALESCE(i.billing_period, '') = '' AND i.due_date < :cop_ms))";
                $params[':cop_ym'] = $curYmCsv;
                $params[':cop_ms'] = $monthStartCsv;
            } elseif ($tab === 'overdue_current') {
                $where[] = "i.status = 'overdue' AND NOT (i.billing_period < :coc_ym OR (COALESCE(i.billing_period, '') = '' AND i.due_date < :coc_ms))";
                $params[':coc_ym'] = $curYmCsv;
                $params[':coc_ms'] = $monthStartCsv;
            } elseif ($tab === 'partial') {
                $where[] = "i.status = 'partial'";
            } elseif ($tab === 'promise') {
                $where[] = "EXISTS (SELECT 1 FROM payment_promises pp WHERE pp.invoice_id = i.id AND pp.status IN ('active','breached'))";
            } elseif ($tab === 'terminated') {
                $where[] = "(c.status = 'terminated' OR i.status IN ('written_off', 'cancelled', 'void'))";
            }
            if ($period !== '' && $period !== 'all') {
                $where[] = 'i.billing_period = :per';
                $params[':per'] = $period;
            }
            if ($area !== '' && $area !== 'all') {
                $where[] = 'c.area = :area';
                $params[':area'] = $area;
            }
            $this->applyDateFilter($where, $params, $dateField, $dateFrom, $dateTo, 'csv');
            if ($q !== '') {
                $where[] = '(i.invoice_no LIKE :q OR c.full_name LIKE :q2 OR c.customer_code LIKE :q3 OR c.area LIKE :q4 OR c.phone LIKE :q5)';
                $like = '%' . $q . '%';
                $params[':q'] = $like;
                $params[':q2'] = $like;
                $params[':q3'] = $like;
                $params[':q4'] = $like;
                $params[':q5'] = $like;
            }

            $rows = $this->db->query(
                "SELECT i.invoice_no, c.customer_code, c.full_name, c.phone, c.area, i.billing_period, i.issue_date, i.due_date, i.subtotal, i.tax_amount, i.late_fee, i.total_amount, i.paid_amount, (i.total_amount - COALESCE(i.paid_amount, 0)) AS remaining_amount, i.status, i.payment_method, i.paid_at
                 FROM invoices i JOIN customers c ON c.id = i.customer_id
                 WHERE " . implode(' AND ', $where) . "
                 ORDER BY " . (in_array($tab, ['overdue', 'overdue_prev', 'overdue_current'], true) ? 'i.due_date ASC, i.id DESC' : 'i.billing_period DESC, i.id DESC'),
                $params
            );
            $todayTs = strtotime(date('Y-m-d'));
            foreach ($rows as &$r) {
                $dueTs = !empty($r['due_date']) ? strtotime((string) $r['due_date']) : $todayTs;
                $r['overdue_days'] = (in_array((string) $r['status'], ['unpaid', 'overdue', 'partial'], true) && $dueTs < $todayTs) ? (int) floor(($todayTs - $dueTs) / 86400) : 0;
            }
            $baseName = match ($tab) {
                'overdue'         => 'vizbill_menunggak',
                'overdue_prev'    => 'vizbill_menunggak_bulan_lalu',
                'overdue_current' => 'vizbill_lewat_jt_bulan_ini',
                default           => 'vizbill_tagihan',
            };
            $suffix = $area !== '' && $area !== 'all' ? '_' . preg_replace('/[^a-zA-Z0-9]+/', '_', strtolower($area)) : '';
            Response::csv($baseName . $suffix . '_' . date('Ymd') . '.csv', ['No Invoice', 'Kode', 'Pelanggan', 'WhatsApp', 'Area', 'Periode', 'Tgl Terbit', 'Jatuh Tempo', 'Subtotal', 'PPN', 'Denda', 'Total', 'Terbayar', 'Sisa', 'Status', 'Metode', 'Tgl Bayar', 'Telat (Hari)'], $rows);
        }

        $rows = $this->db->query(
            "SELECT pay.receipt_no, i.invoice_no, c.full_name, c.area, pay.amount, pay.method, pay.channel, pay.received_by, COALESCE(pay.validated_at, pay.paid_at) AS paid_at
             FROM payments pay JOIN customers c ON c.id = pay.customer_id JOIN invoices i ON i.id = pay.invoice_id
             WHERE COALESCE(pay.validation_status, 'validated') = 'validated'"
            . ($popId ? ' AND c.pop_id = :pid' : '') . " ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC",
            $popId ? [':pid' => $popId] : []
        );
        Response::csv('vizbill_pembayaran_' . date('Ymd') . '.csv', ['No Kuitansi', 'No Invoice', 'Pelanggan', 'Area', 'Nominal', 'Metode', 'Channel', 'Diterima Oleh', 'Waktu Bayar'], $rows);
    }

    /**
     * Build Terima Setoran Collector Overview data (shared by API & Print Engine).
     */
    public function getCustomerBillingData(?int $popScope = null, array $actor = [], array $opts = []): array
    {
        $today = date('Y-m-d');
        $todayTs = strtotime($today);
        $curMonth = date('Y-m');
        $monthStart = date('Y-m-01');

        $this->db->execute("UPDATE invoices SET status = 'overdue' WHERE status = 'unpaid' AND due_date < :today", [':today' => $today]);
        $this->db->execute("UPDATE payment_promises SET status = 'breached' WHERE status = 'active' AND promised_date < :today", [':today' => $today]);

        $scope = ($opts['scope'] ?? 'global') === 'mine' ? 'mine' : 'global';
        $tab = trim((string) ($opts['tab'] ?? 'unpaid'));
        if (!in_array($tab, ['unpaid', 'partial', 'promise', 'overdue', 'overdue_prev', 'overdue_current', 'paid', 'unpaid_overdue'], true)) {
            $tab = 'unpaid';
        }
        $periodOpt = trim((string) ($opts['period'] ?? 'current'));
        $isCurrentPeriodMode = ($periodOpt === '' || $periodOpt === 'current');
        $targetPeriod = $isCurrentPeriodMode ? $curMonth : ($periodOpt === 'all' ? 'all' : $periodOpt);
        $areaFilter = trim((string) ($opts['area'] ?? 'all'));
        $popFilterRaw = trim((string) ($opts['pop_filter'] ?? 'all'));
        $effPop = $popScope ?: ($popFilterRaw !== '' && $popFilterRaw !== 'all' ? (int) $popFilterRaw : null);
        $dueFrom = $this->sanitizeDate((string) ($opts['due_from'] ?? ''));
        $dueTo = $this->sanitizeDate((string) ($opts['due_to'] ?? ''));
        $q = strtolower(trim((string) ($opts['q'] ?? '')));
        $actorName = trim((string) ($actor['full_name'] ?? 'Admin'));

        $where = ['1=1'];
        $params = [];
        if ($effPop) {
            $where[] = 'c.pop_id = :pid';
            $params[':pid'] = $effPop;
        }
        if ($areaFilter !== '' && $areaFilter !== 'all') {
            $where[] = 'c.area = :area';
            $params[':area'] = $areaFilter;
        }
        if ($dueFrom !== '') {
            $where[] = 'i.due_date >= :dfrom';
            $params[':dfrom'] = $dueFrom;
        }
        if ($dueTo !== '') {
            $where[] = 'i.due_date <= :dto';
            $params[':dto'] = $dueTo;
        }
        if ($q !== '') {
            $where[] = '(LOWER(i.invoice_no) LIKE :q OR LOWER(c.full_name) LIKE :q2 OR LOWER(c.phone) LIKE :q3 OR LOWER(COALESCE(c.address, \'\')) LIKE :q4 OR LOWER(COALESCE(c.area, \'\')) LIKE :q5 OR LOWER(c.customer_code) LIKE :q6)';
            $like = '%' . $q . '%';
            $params[':q'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
            $params[':q5'] = $like;
            $params[':q6'] = $like;
        }

        $allRows = $this->db->query(
            "SELECT i.*,
                    c.full_name, c.customer_code, c.phone, c.address, c.area, c.pop_id, c.status AS customer_status,
                    p.name AS package_name,
                    pop.code AS pop_code, pop.name AS pop_name, pop.city AS pop_city,
                    (SELECT pp.id FROM payment_promises pp WHERE pp.invoice_id = i.id AND pp.status IN ('active','breached') ORDER BY pp.id DESC LIMIT 1) AS active_promise_id,
                    (SELECT pp.promised_date FROM payment_promises pp WHERE pp.invoice_id = i.id AND pp.status IN ('active','breached') ORDER BY pp.id DESC LIMIT 1) AS active_promise_date,
                    (SELECT pp.status FROM payment_promises pp WHERE pp.invoice_id = i.id AND pp.status IN ('active','breached') ORDER BY pp.id DESC LIMIT 1) AS active_promise_status,
                    (SELECT pp.reason FROM payment_promises pp WHERE pp.invoice_id = i.id AND pp.status IN ('active','breached') ORDER BY pp.id DESC LIMIT 1) AS active_promise_reason,
                    (SELECT pay.received_by FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' ORDER BY pay.id DESC LIMIT 1) AS last_received_by,
                    COALESCE((SELECT SUM(COALESCE(pay.amount, 0) + COALESCE(pay.discount_amount, 0)) FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'pending'), 0) AS pending_amount,
                    (SELECT COUNT(*) FROM payments pay WHERE pay.customer_id = i.customer_id AND COALESCE(pay.validation_status, 'validated') = 'pending' AND COALESCE(pay.source_type, 'collector') = 'collector') AS customer_pending_collector_cnt,
                    COALESCE((SELECT SUM(COALESCE(pay.amount, 0) + COALESCE(pay.discount_amount, 0)) FROM payments pay WHERE pay.customer_id = i.customer_id AND COALESCE(pay.validation_status, 'validated') = 'pending' AND COALESCE(pay.source_type, 'collector') = 'collector'), 0) AS customer_pending_collector_amount,
                    (SELECT pay.receipt_no FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC, pay.id DESC LIMIT 1) AS last_receipt_no,
                    (SELECT pay.id FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' AND COALESCE(pay.method, '') NOT IN ('Auto-Deduct Saldo Deposit', 'Saldo Deposit') ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC, pay.id DESC LIMIT 1) AS last_rollback_payment_id,
                    (SELECT COUNT(*) FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' AND COALESCE(pay.method, '') NOT IN ('Auto-Deduct Saldo Deposit', 'Saldo Deposit')) AS validated_rollbackable_cnt,
                    (SELECT pay.validated_by FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC, pay.id DESC LIMIT 1) AS last_validated_by,
                    (SELECT pay.validated_at FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC, pay.id DESC LIMIT 1) AS last_validated_at,
                    (SELECT ca.name FROM payments pay LEFT JOIN cash_accounts ca ON ca.id = pay.cash_account_id WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC, pay.id DESC LIMIT 1) AS last_cash_account_name
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id
             LEFT JOIN packages p ON p.id = i.package_id
             LEFT JOIN pops pop ON pop.id = c.pop_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY CASE WHEN i.status = 'overdue' THEN 0 WHEN i.status = 'partial' THEN 1 WHEN i.status = 'unpaid' THEN 2 ELSE 3 END, i.due_date ASC, i.id DESC",
            $params
        );

        $summary = [
            'total_unpaid'           => 0.0,
            'cnt_unpaid_open'        => 0,
            'total_partial'          => 0.0,
            'cnt_partial'            => 0,
            'total_promise'          => 0.0,
            'cnt_promise'            => 0,
            'total_overdue'          => 0.0,
            'cnt_overdue'            => 0,
            'total_overdue_prev'     => 0.0,
            'cnt_overdue_prev'       => 0,
            'total_overdue_current'  => 0.0,
            'cnt_overdue_current'    => 0,
            'total_paid'             => 0.0,
            'cnt_paid'               => 0,
            'today_collected_amount' => 0.0,
            'today_collected_count'  => 0,
        ];
        $tabCounts = ['unpaid' => 0, 'partial' => 0, 'promise' => 0, 'overdue' => 0, 'overdue_prev' => 0, 'overdue_current' => 0, 'paid' => 0];
        $promiseCustIds = [];
        $items = [];

        foreach ($allRows as $r) {
            $st = (string) ($r['status'] ?? 'unpaid');
            if (in_array($st, ['written_off', 'cancelled', 'void'], true)) {
                continue;
            }
            $tot = round((float) ($r['total_amount'] ?? 0), 2);
            $paid = round((float) ($r['paid_amount'] ?? 0), 2);
            $rem = max(0.0, round($tot - $paid, 2));
            $dueTs = !empty($r['due_date']) ? (strtotime((string) $r['due_date']) ?: $todayTs) : $todayTs;
            $daysDiff = (int) round(($dueTs - $todayTs) / 86400);

            $isPaid = $st === 'paid' || $rem <= 0.01;
            $isOpen = !$isPaid;
            $isPartial = $st === 'partial' && $rem > 0.01;
            $isOverdue = $st === 'overdue' && $rem > 0.01;
            $bp = (string) ($r['billing_period'] ?? '');
            $isOverduePrev = $isOverdue && (($bp !== '' && $bp < $curMonth) || ($bp === '' && (string) ($r['due_date'] ?? '') < $monthStart));
            $isOverdueCurr = $isOverdue && !$isOverduePrev;
            $hasPromise = $isOpen && !empty($r['active_promise_id']);

            // Period filter semantics:
            // - 'all': keep everything
            // - 'current': open arrears from ANY month remain collectible, while Paid counts current month!
            // - specific 'YYYY-MM': filter strictly to that billing_period
            if ($targetPeriod !== 'all') {
                if ($isCurrentPeriodMode) {
                    $paidYm = substr((string) ($r['last_validated_at'] ?: ($r['paid_at'] ?? '')), 0, 7);
                    if ($isPaid && (string) ($r['billing_period'] ?? '') !== $targetPeriod && $paidYm !== $targetPeriod) {
                        continue;
                    }
                } else {
                    if ((string) ($r['billing_period'] ?? '') !== $targetPeriod) {
                        continue;
                    }
                }
            }

            // "Setoran Saya" scope filters Paid items by collector ($actorName) while keeping collectible bills visible
            $collectedByMe = strcasecmp(trim((string) ($r['last_received_by'] ?? '')), $actorName) === 0;
            if ($isPaid && $scope === 'mine' && !$collectedByMe) {
                continue;
            }

            $pendingAmt = round((float) ($r['pending_amount'] ?? 0), 2);
            $r['remaining_amount'] = $rem;
            $r['pending_amount'] = $pendingAmt;
            $r['claimable_remaining'] = max(0.0, round($rem - $pendingAmt, 2));
            $r['paid_pct'] = $tot > 0 ? min(100, (int) round(($paid / $tot) * 100)) : 0;
            $r['days_diff'] = $daysDiff;
            $r['overdue_days'] = ($isOpen && $daysDiff < 0) ? abs($daysDiff) : 0;
            $r['overdue_bucket'] = $isOverdue ? ($isOverduePrev ? 'prev' : 'current') : null;

            if ($isOpen) {
                $summary['total_unpaid'] += $rem;
                $summary['cnt_unpaid_open']++;
                $tabCounts['unpaid']++;
                if ($isPartial) {
                    $summary['total_partial'] += $rem;
                    $summary['cnt_partial']++;
                    $tabCounts['partial']++;
                }
                if ($isOverdue) {
                    $summary['total_overdue'] += $rem;
                    $summary['cnt_overdue']++;
                    $tabCounts['overdue']++;
                    if ($isOverduePrev) {
                        $summary['total_overdue_prev'] += $rem;
                        $summary['cnt_overdue_prev']++;
                        $tabCounts['overdue_prev']++;
                    } else {
                        $summary['total_overdue_current'] += $rem;
                        $summary['cnt_overdue_current']++;
                        $tabCounts['overdue_current']++;
                    }
                }
                if ($hasPromise) {
                    $summary['total_promise'] += $rem;
                    $promiseCustIds[(int) $r['customer_id']] = true;
                    $tabCounts['promise']++;
                }
            } else {
                $summary['total_paid'] += $tot;
                $summary['cnt_paid']++;
                $tabCounts['paid']++;
            }

            $matchTab = match ($tab) {
                'unpaid'          => $isOpen,
                'partial'         => $isPartial,
                'promise'         => $hasPromise,
                'overdue'         => $isOverdue,
                'overdue_prev'    => $isOverduePrev,
                'overdue_current' => $isOverdueCurr,
                'paid'            => $isPaid,
                'unpaid_overdue'  => $isOpen,
                default           => true,
            };
            if ($matchTab) {
                $items[] = $r;
            }
        }
        $summary['cnt_promise'] = count($promiseCustIds);

        // Today's collection KPI directly from validated payments table (respecting POP & global/mine scope)
        $payWhere = [
            "COALESCE(pay.validation_status, 'validated') = 'validated'",
            'SUBSTR(COALESCE(pay.validated_at, pay.paid_at), 1, 10) = :today',
        ];
        $payParams = [':today' => $today];
        if ($effPop) {
            $payWhere[] = 'c.pop_id = :ppid';
            $payParams[':ppid'] = $effPop;
        }
        if ($scope === 'mine') {
            $payWhere[] = 'LOWER(TRIM(COALESCE(pay.received_by, \'\'))) = LOWER(:actor)';
            $payParams[':actor'] = $actorName;
        }
        $todayRow = $this->db->queryOne(
            'SELECT COALESCE(SUM(pay.amount), 0) AS amt, COUNT(*) AS cnt
             FROM payments pay
             JOIN customers c ON c.id = pay.customer_id
             WHERE ' . implode(' AND ', $payWhere),
            $payParams
        );
        $summary['today_collected_amount'] = round((float) ($todayRow['amt'] ?? 0), 2);
        $summary['today_collected_count'] = (int) ($todayRow['cnt'] ?? 0);

        $pendQueueWhere = ["COALESCE(pay.validation_status, 'validated') = 'pending'"];
        $pendQueueParams = [];
        if ($effPop) {
            $pendQueueWhere[] = 'c.pop_id = :pqpid';
            $pendQueueParams[':pqpid'] = $effPop;
        }
        if ($scope === 'mine') {
            $pendQueueWhere[] = 'LOWER(TRIM(COALESCE(pay.received_by, \'\'))) = LOWER(:pqactor)';
            $pendQueueParams[':pqactor'] = $actorName;
        }
        $pendQueueRow = $this->db->queryOne(
            'SELECT COALESCE(SUM(pay.amount), 0) AS amt, COUNT(*) AS cnt
             FROM payments pay
             JOIN customers c ON c.id = pay.customer_id
             WHERE ' . implode(' AND ', $pendQueueWhere),
            $pendQueueParams
        );
        $summary['pending_settlement_amount'] = round((float) ($pendQueueRow['amt'] ?? 0), 2);
        $summary['pending_settlement_count'] = (int) ($pendQueueRow['cnt'] ?? 0);

        $custAreas = array_column(
            $this->db->query(
                "SELECT DISTINCT area FROM customers WHERE COALESCE(area, '') != ''" . ($popScope ? ' AND pop_id = :pid' : '') . ' ORDER BY area ASC',
                $popScope ? [':pid' => $popScope] : []
            ),
            'area'
        );
        $masterAreas = array_column(
            $this->db->query(
                'SELECT name FROM areas WHERE is_active = 1' . ($popScope ? ' AND (pop_id = :pid OR pop_id IS NULL)' : '') . ' ORDER BY name ASC',
                $popScope ? [':pid' => $popScope] : []
            ),
            'name'
        );
        $areaSet = [];
        foreach (array_merge($masterAreas, $custAreas) as $an) {
            $trim = trim((string) $an);
            if ($trim !== '') {
                $areaSet[$trim] = true;
            }
        }
        $areas = array_keys($areaSet);
        sort($areas);
        $pops = $this->db->query(
            'SELECT id, code, name, city FROM pops' . ($popScope ? ' WHERE id = :pid' : '') . ' ORDER BY id ASC',
            $popScope ? [':pid' => $popScope] : []
        );
        $periods = array_column($this->db->query('SELECT DISTINCT billing_period FROM invoices ORDER BY billing_period DESC'), 'billing_period');
        if (!in_array($curMonth, $periods, true)) {
            array_unshift($periods, $curMonth);
        }

        return [
            'scope'        => $scope,
            'actor_name'   => $actorName,
            'items'        => array_slice($items, 0, 250),
            'total_items'  => count($items),
            'summary'      => $summary,
            'tab_counts'   => $tabCounts,
            'areas'        => $areas,
            'pops'         => $pops,
            'periods'      => $periods,
            'current_period' => $curMonth,
            'today'        => $today,
        ];
    }

    public function customerBilling(?int $popScope = null, array $actor = []): never
    {
        $data = $this->getCustomerBillingData($popScope, $actor, [
            'scope'      => $_GET['scope'] ?? 'global',
            'tab'        => $_GET['tab'] ?? 'unpaid',
            'period'     => $_GET['period'] ?? 'current',
            'area'       => $_GET['area'] ?? 'all',
            'pop_filter' => $_GET['pop_filter'] ?? 'all',
            'due_from'   => $_GET['due_from'] ?? '',
            'due_to'     => $_GET['due_to'] ?? '',
            'q'          => $_GET['q'] ?? '',
        ]);
        Response::ok($data);
    }

    /**
     * Build Validasi Setoran verification queue & ledger data (shared by API & Print Engine).
     */
    public function getCustomerSettlementsData(?int $popScope = null, array $opts = []): array
    {
        $today = date('Y-m-d');
        $curMonth = date('Y-m');

        $tab = trim((string) ($opts['tab'] ?? 'pending'));
        if (!in_array($tab, ['pending', 'validated', 'cancelled'], true)) {
            $tab = 'pending';
        }
        $q = strtolower(trim((string) ($opts['q'] ?? '')));
        $collector = trim((string) ($opts['collector'] ?? 'all'));
        $method = trim((string) ($opts['method'] ?? 'all'));
        $hasProof = trim((string) ($opts['has_proof'] ?? 'all'));
        if (!in_array($hasProof, ['all', 'with_proof', 'without_proof'], true)) {
            $hasProof = 'all';
        }
        $dateFrom = $this->sanitizeDate((string) ($opts['date_from'] ?? ''));
        $dateTo = $this->sanitizeDate((string) ($opts['date_to'] ?? ''));
        $popFilterRaw = trim((string) ($opts['pop_filter'] ?? 'all'));
        $effPop = $popScope ?: ($popFilterRaw !== '' && $popFilterRaw !== 'all' ? (int) $popFilterRaw : null);

        $where = ['1=1'];
        $params = [];
        if ($effPop) {
            $where[] = 'c.pop_id = :pid';
            $params[':pid'] = $effPop;
        }

        $rows = $this->db->query(
            "SELECT pay.*,
                    COALESCE(pay.validation_status, 'validated') AS validation_status,
                    COALESCE(pay.source_type, 'collector') AS source_type,
                    i.invoice_no, i.billing_period, i.total_amount AS invoice_total, i.paid_amount AS invoice_paid,
                    i.status AS invoice_status, i.due_date,
                    c.customer_code, c.full_name, c.phone, c.area, c.address, c.pop_id, c.status AS customer_status,
                    p.name AS package_name,
                    pop.code AS pop_code, pop.name AS pop_name,
                    ca.name AS cash_account_name, ca.account_type AS cash_account_type
             FROM payments pay
             JOIN invoices i ON i.id = pay.invoice_id
             JOIN customers c ON c.id = pay.customer_id
             LEFT JOIN packages p ON p.id = i.package_id
             LEFT JOIN pops pop ON pop.id = c.pop_id
             LEFT JOIN cash_accounts ca ON ca.id = pay.cash_account_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY CASE WHEN COALESCE(pay.validation_status, 'validated') = 'pending' THEN 0 ELSE 1 END,
                      COALESCE(pay.validated_at, pay.paid_at) DESC,
                      pay.id DESC
             LIMIT 3500",
            $params
        );

        $summary = [
            'pending_amount'            => 0.0,
            'pending_count'             => 0,
            'pending_collector_count'   => 0,
            'pending_client_count'      => 0,
            'validated_today_amount'    => 0.0,
            'validated_today_count'     => 0,
            'validated_month_amount'    => 0.0,
            'validated_month_count'     => 0,
            'validated_total_amount'    => 0.0,
            'validated_total_count'     => 0,
            'validated_collector_count' => 0,
            'validated_client_count'    => 0,
            'validated_gateway_count'   => 0,
            'cancelled_count'           => 0,
        ];
        $tabCounts = ['pending' => 0, 'validated' => 0, 'cancelled' => 0];
        $collectorSet = [];
        $methodSet = [];
        $items = [];

        foreach ($rows as $r) {
            $vSt = (string) ($r['validation_status'] ?? 'validated');
            $src = (string) ($r['source_type'] ?? 'collector');
            $amt = round((float) ($r['amount'] ?? 0), 2);
            $invTot = round((float) ($r['invoice_total'] ?? 0), 2);
            $invPaid = round((float) ($r['invoice_paid'] ?? 0), 2);
            $invRem = max(0.0, round($invTot - $invPaid, 2));
            $r['invoice_remaining'] = $invRem;

            $effDate = (string) ($vSt === 'validated' ? ($r['validated_at'] ?: $r['paid_at']) : $r['paid_at']);
            $effDay = substr($effDate, 0, 10);
            $effMon = substr($effDate, 0, 7);

            if ($vSt === 'pending') {
                $summary['pending_amount'] += $amt;
                $summary['pending_count']++;
                if ($src === 'client_area') {
                    $summary['pending_client_count']++;
                } else {
                    $summary['pending_collector_count']++;
                }
            } elseif ($vSt === 'validated') {
                $summary['validated_total_amount'] += $amt;
                $summary['validated_total_count']++;
                if ($effDay === $today) {
                    $summary['validated_today_amount'] += $amt;
                    $summary['validated_today_count']++;
                }
                if ($effMon === $curMonth) {
                    $summary['validated_month_amount'] += $amt;
                    $summary['validated_month_count']++;
                }
                if ($src === 'client_area') {
                    $summary['validated_client_count']++;
                } elseif ($src === 'gateway') {
                    $summary['validated_gateway_count']++;
                } else {
                    $summary['validated_collector_count']++;
                }
            } elseif ($vSt === 'cancelled') {
                $summary['cancelled_count']++;
            }

            $recBy = trim((string) ($r['received_by'] ?? ''));
            if ($recBy !== '') {
                $collectorSet[$recBy] = true;
            }
            $mth = trim((string) ($r['method'] ?? ''));
            if ($mth !== '') {
                $methodSet[$mth] = true;
            }

            // Apply user-selected filters for table & tab counts
            if ($collector !== '' && $collector !== 'all') {
                if ($collector === '__client_area__') {
                    if ($src !== 'client_area') {
                        continue;
                    }
                } elseif ($collector === '__gateway__') {
                    if ($src !== 'gateway') {
                        continue;
                    }
                } elseif (strcasecmp($recBy, $collector) !== 0) {
                    continue;
                }
            }
            if ($method !== '' && $method !== 'all' && strcasecmp($mth, $method) !== 0) {
                continue;
            }
            $hasProofFile = trim((string) ($r['proof_url'] ?? '')) !== '';
            if ($hasProof === 'with_proof' && !$hasProofFile) {
                continue;
            }
            if ($hasProof === 'without_proof' && $hasProofFile) {
                continue;
            }
            $rcvDay = substr((string) ($r['paid_at'] ?? ''), 0, 10);
            if ($dateFrom !== '' && $rcvDay < $dateFrom) {
                continue;
            }
            if ($dateTo !== '' && $rcvDay > $dateTo) {
                continue;
            }
            if ($q !== '') {
                $hay = strtolower(implode(' ', [
                    $r['receipt_no'] ?? '',
                    $r['invoice_no'] ?? '',
                    $r['full_name'] ?? '',
                    $r['customer_code'] ?? '',
                    $r['phone'] ?? '',
                    $r['received_by'] ?? '',
                    $r['sender_name'] ?? '',
                    $r['transfer_bank'] ?? '',
                    $r['reference_no'] ?? '',
                    $r['notes'] ?? '',
                    $r['area'] ?? '',
                ]));
                if (!str_contains($hay, $q)) {
                    continue;
                }
            }

            if (isset($tabCounts[$vSt])) {
                $tabCounts[$vSt]++;
            }
            if ($vSt === $tab) {
                $items[] = $r;
            }
        }

        // Open invoices with claimable balance for "+ Input Setoran" manual submission
        $invWhere = ["i.status IN ('unpaid', 'overdue', 'partial')"];
        $invParams = [];
        if ($effPop) {
            $invWhere[] = 'c.pop_id = :ipid';
            $invParams[':ipid'] = $effPop;
        }
        $openRows = $this->db->query(
            "SELECT i.id, i.invoice_no, i.billing_period, i.total_amount, i.paid_amount, i.due_date, i.status,
                    c.full_name, c.customer_code, c.phone, c.area,
                    COALESCE((SELECT SUM(COALESCE(pay.amount, 0) + COALESCE(pay.discount_amount, 0)) FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'pending'), 0) AS pending_amount,
                    (SELECT COUNT(*) FROM payments pay WHERE pay.customer_id = i.customer_id AND COALESCE(pay.validation_status, 'validated') = 'pending' AND COALESCE(pay.source_type, 'collector') = 'collector') AS customer_pending_collector_cnt,
                    COALESCE((SELECT SUM(COALESCE(pay.amount, 0) + COALESCE(pay.discount_amount, 0)) FROM payments pay WHERE pay.customer_id = i.customer_id AND COALESCE(pay.validation_status, 'validated') = 'pending' AND COALESCE(pay.source_type, 'collector') = 'collector'), 0) AS customer_pending_collector_amount,
                    (SELECT pay.receipt_no FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC, pay.id DESC LIMIT 1) AS last_receipt_no,
                    (SELECT pay.id FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' AND COALESCE(pay.method, '') NOT IN ('Auto-Deduct Saldo Deposit', 'Saldo Deposit') ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC, pay.id DESC LIMIT 1) AS last_rollback_payment_id,
                    (SELECT COUNT(*) FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' AND COALESCE(pay.method, '') NOT IN ('Auto-Deduct Saldo Deposit', 'Saldo Deposit')) AS validated_rollbackable_cnt,
                    (SELECT pay.validated_by FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC, pay.id DESC LIMIT 1) AS last_validated_by,
                    (SELECT pay.validated_at FROM payments pay WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC, pay.id DESC LIMIT 1) AS last_validated_at,
                    (SELECT ca.name FROM payments pay LEFT JOIN cash_accounts ca ON ca.id = pay.cash_account_id WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'validated' ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC, pay.id DESC LIMIT 1) AS last_cash_account_name
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id
             WHERE " . implode(' AND ', $invWhere) . "
             ORDER BY i.due_date ASC, i.id DESC
             LIMIT 300",
            $invParams
        );
        $openInvoices = [];
        foreach ($openRows as $or) {
            $rem = max(0.0, round((float) $or['total_amount'] - (float) ($or['paid_amount'] ?? 0), 2));
            $pend = round((float) ($or['pending_amount'] ?? 0), 2);
            $claimable = max(0.0, round($rem - $pend, 2));
            if ($claimable <= 0.01) {
                continue;
            }
            $or['remaining_amount'] = $rem;
            $or['pending_amount'] = $pend;
            $or['claimable_remaining'] = $claimable;
            $openInvoices[] = $or;
        }

        $collectors = array_keys($collectorSet);
        sort($collectors);
        $methods = array_keys($methodSet);
        sort($methods);

        [$cashAccounts, $companyBanks] = $this->getCashAccountsAndCompanyBanks();

        return [
            'items'         => $items,
            'total_items'   => count($items),
            'summary'       => $summary,
            'tab_counts'    => $tabCounts,
            'collectors'    => $collectors,
            'methods'       => $methods,
            'cash_accounts' => $cashAccounts,
            'company_banks' => $companyBanks,
            'open_invoices' => $openInvoices,
            'today'         => $today,
            'current_month' => $curMonth,
        ];
    }

    public function customerSettlements(?int $popScope = null, array $actor = []): never
    {
        $data = $this->getCustomerSettlementsData($popScope, [
            'tab'        => $_GET['tab'] ?? 'pending',
            'q'          => $_GET['q'] ?? '',
            'collector'  => $_GET['collector'] ?? 'all',
            'method'     => $_GET['method'] ?? 'all',
            'has_proof'  => $_GET['has_proof'] ?? 'all',
            'date_from'  => $_GET['date_from'] ?? '',
            'date_to'    => $_GET['date_to'] ?? '',
            'pop_filter' => $_GET['pop_filter'] ?? 'all',
        ]);
        Response::ok($data);
    }

    private function computeLiveBillingBadges(array $actor = []): array
    {
        $popId = $this->auth->resolvePopScope($actor, $_GET['pop_id'] ?? null);
        $popCondC = $popId ? ' AND c.pop_id = :pid' : '';
        $popParams = $popId ? [':pid' => $popId] : [];

        $pendCnt = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS cnt FROM payments pay JOIN customers c ON c.id = pay.customer_id WHERE COALESCE(pay.validation_status, 'validated') = 'pending'{$popCondC}",
            $popParams
        )['cnt'] ?? 0);
        $overdueCnt = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS cnt FROM invoices i JOIN customers c ON c.id = i.customer_id WHERE i.status = 'overdue'{$popCondC}",
            $popParams
        )['cnt'] ?? 0);
        $openCnt = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS cnt FROM invoices i JOIN customers c ON c.id = i.customer_id WHERE i.status IN ('unpaid', 'partial', 'overdue'){$popCondC}",
            $popParams
        )['cnt'] ?? 0);
        $onlineCnt = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS cnt FROM customers c WHERE c.is_online = 1 AND c.status = 'active'{$popCondC}",
            $popParams
        )['cnt'] ?? 0);

        return [
            'pending_settlements' => $pendCnt,
            'overdue_invoices'    => $overdueCnt,
            'open_unpaid'         => $openCnt,
            'online_customers'    => $onlineCnt,
        ];
    }

    public function validateCustomerSettlement(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        try {
            $in = Response::input();
            $id = (int) ($in['payment_id'] ?? ($in['id'] ?? 0));
            $cashAccId = !empty($in['cash_account_id']) ? (int) $in['cash_account_id'] : null;
            $res = $this->billing->validateCustomerPayment($id, $actor, $cashAccId);
            $badges = $this->computeLiveBillingBadges($actor);
            $res['pending_count'] = $badges['pending_settlements'];
            $res['_badges'] = $badges;
            $accLabel = $res['cash_account_name'] ?? 'Buku Kas Global';
            $msg = "Setoran {$res['receipt_no']} ({$res['customer_name']}) Rp " . number_format((float) $res['amount'], 0, ',', '.') . " tervalidasi -> Billing (" . strtoupper((string) ($res['status'] ?? 'paid')) . ") & Kas ({$accLabel})!";
            if (!empty($res['auto_reactivated'])) {
                $msg .= ' Layanan pelanggan otomatis aktif kembali (Auto Un-Isolir)!';
            }
            Response::ok($res, $msg);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function validateBatchCustomerSettlements(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        try {
            $in = Response::input();
            $ids = is_array($in['ids'] ?? null) ? $in['ids'] : [];
            $cashAccId = !empty($in['cash_account_id']) ? (int) $in['cash_account_id'] : null;
            $res = $this->billing->validateBatchCustomerPayments($ids, $actor, $cashAccId);
            $badges = $this->computeLiveBillingBadges($actor);
            $res['pending_count'] = $badges['pending_settlements'];
            $res['_badges'] = $badges;
            $msg = "{$res['validated_count']} setoran tervalidasi (Rp " . number_format((float) $res['total_amount'], 0, ',', '.') . ') -> Billing & Buku Kas Global!';
            if ((int) ($res['reactivated_count'] ?? 0) > 0) {
                $msg .= " ({$res['reactivated_count']} pelanggan Auto Un-Isolir)";
            }
            Response::ok($res, $msg);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function cancelCustomerSettlement(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        try {
            $in = Response::input();
            $id = (int) ($in['payment_id'] ?? ($in['id'] ?? 0));
            $reason = (string) ($in['reason'] ?? ($in['cancel_reason'] ?? ''));
            $res = $this->billing->cancelCustomerPayment($id, $reason, $actor);
            $badges = $this->computeLiveBillingBadges($actor);
            $res['pending_count'] = $badges['pending_settlements'];
            $res['_badges'] = $badges;
            Response::ok($res, "Setoran {$res['receipt_no']} ({$res['customer_name']}) berhasil dibatalkan.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function getInvoiceRollbackInfo(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        $invoiceId = (int) ($_GET['invoice_id'] ?? (Response::input()['invoice_id'] ?? 0));
        if ($invoiceId <= 0) {
            Response::error('ID Invoice tidak valid.');
        }

        $inv = $this->db->queryOne(
            "SELECT i.id, i.invoice_no, i.billing_period, i.status, i.total_amount, i.paid_amount, i.discount_amount,
                    i.due_date, i.customer_id, c.full_name, c.customer_code, c.area, c.status AS customer_status, c.pop_id
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id
             WHERE i.id = :id",
            [':id' => $invoiceId]
        );
        if (!$inv) {
            Response::error('Invoice tidak ditemukan.', 404);
        }
        $effPopScope = $popScope ?: (!empty($actor['pop_id']) && strtolower((string) ($actor['role'] ?? '')) !== 'superadmin' ? (int) $actor['pop_id'] : null);
        if ($effPopScope && (int) ($inv['pop_id'] ?? 0) !== $effPopScope) {
            Response::error('Anda tidak memiliki izin melihat / me-rollback tagihan cabang POP lain.', 403);
        }

        $payments = $this->db->query(
            "SELECT pay.id, pay.receipt_no, pay.amount, COALESCE(pay.discount_amount, 0) AS discount_amount, pay.discount_reason,
                    pay.method, pay.channel, pay.reference_no, pay.received_by, pay.validated_by, pay.validated_at, pay.paid_at,
                    pay.source_type, pay.transfer_bank, pay.sender_name, pay.cash_account_id,
                    ca.name AS cash_account_name
             FROM payments pay
             LEFT JOIN cash_accounts ca ON ca.id = pay.cash_account_id
             WHERE pay.invoice_id = :iid
               AND COALESCE(pay.validation_status, 'validated') = 'validated'
               AND COALESCE(pay.method, '') NOT IN ('Auto-Deduct Saldo Deposit', 'Saldo Deposit')
             ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC, pay.id DESC",
            [':iid' => $invoiceId]
        );

        $pendingPayments = $this->db->query(
            "SELECT pay.id, pay.receipt_no, pay.amount, COALESCE(pay.discount_amount, 0) AS discount_amount,
                    pay.method, pay.received_by, pay.paid_at, pay.source_type, pay.transfer_bank
             FROM payments pay
             WHERE pay.invoice_id = :iid AND COALESCE(pay.validation_status, 'validated') = 'pending'
             ORDER BY pay.id DESC",
            [':iid' => $invoiceId]
        );

        $targetWhere = [
            'i.id != :iid',
            "i.status IN ('unpaid', 'overdue', 'partial')",
            "COALESCE(c.status, '') != 'terminated'",
        ];
        $targetParams = [':iid' => $invoiceId];
        if ($effPopScope) {
            $targetWhere[] = 'c.pop_id = :pid';
            $targetParams[':pid'] = $effPopScope;
        }
        $openRows = $this->db->query(
            "SELECT i.id, i.invoice_no, i.billing_period, i.total_amount, i.paid_amount, i.status, i.due_date,
                    c.id AS customer_id, c.full_name, c.customer_code, c.area, c.status AS customer_status,
                    COALESCE((SELECT SUM(COALESCE(pay.amount, 0) + COALESCE(pay.discount_amount, 0))
                              FROM payments pay
                              WHERE pay.invoice_id = i.id AND COALESCE(pay.validation_status, 'validated') = 'pending'), 0) AS pending_amount
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id
             WHERE " . implode(' AND ', $targetWhere) . "
             ORDER BY c.full_name ASC, i.due_date ASC
             LIMIT 250",
            $targetParams
        );
        $targetInvoices = [];
        foreach ($openRows as $tr) {
            $rem = max(0.0, round((float) $tr['total_amount'] - (float) ($tr['paid_amount'] ?? 0), 2));
            $claim = max(0.0, round($rem - (float) ($tr['pending_amount'] ?? 0), 2));
            if ($claim > 0.01) {
                $tr['remaining_amount'] = $rem;
                $tr['claimable_remaining'] = $claim;
                $targetInvoices[] = $tr;
            }
        }

        Response::ok([
            'invoice'          => $inv,
            'payments'         => $payments,
            'pending_payments' => $pendingPayments,
            'target_invoices'  => $targetInvoices,
        ]);
    }

    public function reviseCustomerSettlement(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        try {
            $in = Response::input();
            $id = (int) ($in['payment_id'] ?? ($in['id'] ?? 0));
            $res = $this->billing->reviseValidatedCustomerPayment($id, $in, $actor);
            $badges = $this->computeLiveBillingBadges($actor);
            $res['pending_count'] = $badges['pending_settlements'];
            $res['_badges'] = $badges;
            if (($res['mode'] ?? 'void') === 'transfer') {
                $msg = "Revisi setoran {$res['old_receipt_no']} ({$res['wrong_customer_name']}) berhasil dipindah ke {$res['target_customer_name']} ({$res['target_invoice_no']}) -> {$res['new_receipt_no']} (Rp " . number_format((float) ($res['amount'] ?? 0), 0, ',', '.') . ")!";
                if (!empty($res['wrong_reisolated'])) {
                    $msg .= " Layanan {$res['wrong_customer_name']} dikembalikan ke status isolir.";
                }
                if (!empty($res['target_reactivated'])) {
                    $msg .= " Layanan {$res['target_customer_name']} otomatis aktif kembali (Auto Un-Isolir)!";
                }
            } else {
                $msg = "Revisi pembatalan setoran {$res['old_receipt_no']} ({$res['wrong_customer_name']}) berhasil diproses; tagihan & kas global telah dikembalikan.";
                if (!empty($res['wrong_reisolated'])) {
                    $msg .= " Layanan {$res['wrong_customer_name']} dikembalikan ke status isolir.";
                }
            }
            Response::ok($res, $msg);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function getGlobalCashbookData(?int $popScope = null, array $opts = []): array
    {
        return $this->cashbook->getOverview($popScope, $opts);
    }

    public function globalCashbook(?int $popScope = null): never
    {
        $data = $this->cashbook->getOverview($popScope, [
            'period'     => $_GET['period'] ?? date('Y-m'),
            'date_from'  => $_GET['date_from'] ?? '',
            'date_to'    => $_GET['date_to'] ?? '',
            'pop_filter' => $_GET['pop_filter'] ?? 'all',
            'account_id' => $_GET['account_id'] ?? 'all',
            'direction'  => $_GET['direction'] ?? 'all',
            'source'     => $_GET['source'] ?? 'all',
            'q'          => $_GET['q'] ?? '',
            'unlimited'  => true,
        ]);
        Response::ok($data);
    }

    public function saveCashAccount(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        try {
            $res = $this->cashbook->saveAccount(Response::input(), $actor);
            Response::ok($res, "Akun kas {$res['name']} ({$res['code']}) berhasil disimpan!");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function createCashbookEntry(array $actor, ?int $popScope = null): never
    {
        try {
            $res = $this->cashbook->createEntry(Response::input(), $actor, $popScope);
            Response::ok($res, "Transaksi Buku Kas {$res['entry_no']} (Rp " . number_format((float) $res['amount'], 0, ',', '.') . ') berhasil dicatat!');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function voidCashbookEntry(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        try {
            $in = Response::input();
            $id = (int) ($in['id'] ?? ($in['entry_id'] ?? 0));
            $res = $this->cashbook->voidEntry($id, $actor);
            Response::ok($res, "Entri {$res['entry_no']} berhasil dibatalkan.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function exportGlobalCashbookCsv(?int $popScope = null): never
    {
        $data = $this->cashbook->getOverview($popScope, [
            'period'     => $_GET['period'] ?? date('Y-m'),
            'date_from'  => $_GET['date_from'] ?? '',
            'date_to'    => $_GET['date_to'] ?? '',
            'pop_filter' => $_GET['pop_filter'] ?? 'all',
            'account_id' => $_GET['account_id'] ?? 'all',
            'direction'  => $_GET['direction'] ?? 'all',
            'source'     => $_GET['source'] ?? 'all',
            'q'          => $_GET['q'] ?? '',
            'unlimited'  => true,
        ]);
        $rows = array_map(static function (array $r): array {
            $d = (float) ($r['delta'] ?? 0);
            return [
                $r['tx_date'] ?? '',
                $r['ref_no'] ?? '',
                $r['source_label'] ?? '',
                $r['category'] ?? '',
                $r['title'] ?? '',
                $r['account_name'] ?? '',
                $r['method'] ?? '',
                $r['actor'] ?? '',
                $d > 0 ? $d : 0,
                $d < 0 ? abs($d) : 0,
                (float) ($r['running_balance'] ?? 0),
            ];
        }, $data['ledger'] ?? []);
        Response::csv(
            'vizbill_buku_kas_global_' . date('Ymd') . '.csv',
            ['Waktu', 'No Referensi', 'Sumber', 'Kategori', 'Uraian Transaksi', 'Akun Kas', 'Metode', 'Petugas', 'Debet (Masuk)', 'Kredit (Keluar)', 'Saldo Berjalan'],
            $rows
        );
    }

    public function getTaxReportData(?int $popScope = null, array $opts = []): array
    {
        return $this->tax->getOverview($popScope, $opts);
    }

    private function extractTaxFilters(): array
    {
        return [
            'scope'      => $_GET['scope'] ?? 'month',
            'period'     => $_GET['period'] ?? date('Y-m'),
            'year'       => $_GET['year'] ?? date('Y'),
            'quarter'    => $_GET['quarter'] ?? '',
            'date_from'  => $_GET['date_from'] ?? '',
            'date_to'    => $_GET['date_to'] ?? '',
            'basis'      => $_GET['basis'] ?? '',
            'pop_filter' => $_GET['pop_filter'] ?? 'all',
            'q'          => $_GET['q'] ?? '',
        ];
    }

    public function taxReport(?int $popScope = null): never
    {
        Response::ok($this->tax->getOverview($popScope, $this->extractTaxFilters()));
    }

    public function taxConfigSave(array $actor): never
    {
        try {
            $res = $this->tax->saveConfig(Response::input(), $actor);
            Response::ok($res, 'Tarif & aturan pajak PPN, BHP, dan USO berhasil disimpan.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function taxEntryAdd(array $actor, ?int $popScope = null): never
    {
        try {
            $res = $this->tax->addEntry(Response::input(), $actor, $popScope);
            Response::ok($res, 'Catatan pajak / setoran berhasil disimpan.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function taxEntryDelete(array $actor): never
    {
        try {
            $in = Response::input();
            $id = (int) ($in['id'] ?? ($_GET['id'] ?? 0));
            $this->tax->deleteEntry($id, $actor);
            Response::ok(null, 'Catatan pajak berhasil dihapus.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function exportTaxReportCsv(?int $popScope = null): never
    {
        $d = $this->tax->getOverview($popScope, $this->extractTaxFilters());
        $s = $d['summary'] ?? [];
        $cfg = $d['config'] ?? [];
        $win = $d['window'] ?? [];
        $rows = [
            ['RINGKASAN KEWAJIBAN', $win['label'] ?? '', 'Basis: ' . strtoupper((string) ($d['basis'] ?? 'cash')), '', '', ''],
            ['DPP Pelanggan Internet', $s['cust_dpp'] ?? 0, 'PPN Pelanggan', $s['cust_ppn'] ?? 0, '', ''],
            ['DPP Voucher Hotspot', $s['voucher_dpp'] ?? 0, 'PPN Voucher', $s['voucher_ppn'] ?? 0, '', ''],
            ['Total PPN Keluaran', $s['ppn_keluaran'] ?? 0, 'Total PPN Masukan', $s['ppn_masukan'] ?? 0, 'PPN Kurang/(Lebih) Bayar', $s['ppn_net_due'] ?? 0],
            ['Pendapatan Telekomunikasi (DPP)', $s['telekom_gross_dpp'] ?? 0, 'Pengurang BHP/USO', $s['bhp_deductions'] ?? 0, 'Dasar Pengenaan BHP/USO', $s['bhp_uso_base'] ?? 0],
            ['BHP Telekomunikasi (' . ($cfg['bhp_rate'] ?? 0.5) . '%)', $s['bhp_due'] ?? 0, 'Sudah Disetor', $s['bhp_paid'] ?? 0, 'Sisa BHP', $s['bhp_unpaid'] ?? 0],
            ['Kontribusi USO/KPU (' . ($cfg['uso_rate'] ?? 1.25) . '%)', $s['uso_due'] ?? 0, 'Sudah Disetor', $s['uso_paid'] ?? 0, 'Sisa USO', $s['uso_unpaid'] ?? 0],
            ['', '', '', '', '', ''],
            ['REKAP BULANAN ' . ($win['year'] ?? ''), 'Dasar BHP/USO (DPP)', 'PPN Keluaran', 'PPN Masukan', 'BHP', 'USO'],
        ];
        foreach ($d['monthly_series'] ?? [] as $m) {
            $rows[] = [$m['ym'], $m['bhp_base'], $m['ppn_keluaran'], $m['ppn_masukan'], $m['bhp_due'], $m['uso_due']];
        }
        Response::csv(
            'vizbill_laporan_ppn_bhp_uso_' . date('Ymd') . '.csv',
            ['Pos / Periode', 'Nilai / Dasar (Rp)', 'Keterangan 1', 'Nilai 1 (Rp)', 'Keterangan 2', 'Nilai 2 (Rp)'],
            $rows
        );
    }
}
