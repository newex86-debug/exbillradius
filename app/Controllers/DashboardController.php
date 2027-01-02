<?php
namespace App\Controllers;

use App\Core\Database;
use App\Core\Response;

class DashboardController
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function overview(?int $popId = null, bool $canViewMoney = true): never
    {
        $period = date('Y-m');
        $cWhere = $popId ? ' WHERE pop_id = :pid' : '';
        $cAnd = $popId ? ' AND c.pop_id = :pid' : '';
        $pArg = $popId ? [':pid' => $popId] : [];

        $custStats = $this->db->queryOne(
            "SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_cnt,
                SUM(CASE WHEN status = 'isolated' THEN 1 ELSE 0 END) AS isolated_cnt,
                SUM(CASE WHEN status = 'suspended' THEN 1 ELSE 0 END) AS suspended_cnt,
                SUM(CASE WHEN COALESCE(is_free, 0) = 1 AND status != 'terminated' THEN 1 ELSE 0 END) AS free_cnt,
                SUM(CASE WHEN is_online = 1 THEN 1 ELSE 0 END) AS online_cnt
             FROM customers{$cWhere}",
            $pArg
        );

        $mrrRow = $this->db->queryOne(
            "SELECT COALESCE(SUM(p.price - c.monthly_discount), 0) AS mrr
             FROM customers c JOIN packages p ON p.id = c.package_id
             WHERE c.status IN ('active', 'isolated') AND COALESCE(c.is_free, 0) = 0{$cAnd}",
            $pArg
        );

        $invPeriod = $this->db->queryOne(
            "SELECT
                COALESCE(SUM(i.total_amount), 0) AS billed,
                COALESCE(SUM(CASE WHEN i.status = 'paid' THEN i.total_amount ELSE 0 END), 0) AS collected,
                COALESCE(SUM(CASE WHEN i.status IN ('unpaid','overdue') THEN i.total_amount ELSE 0 END), 0) AS outstanding,
                SUM(CASE WHEN i.status = 'paid' THEN 1 ELSE 0 END) AS paid_cnt,
                SUM(CASE WHEN i.status = 'unpaid' THEN 1 ELSE 0 END) AS unpaid_cnt,
                SUM(CASE WHEN i.status = 'overdue' THEN 1 ELSE 0 END) AS overdue_cnt
             FROM invoices i JOIN customers c ON c.id = i.customer_id
             WHERE i.billing_period = :p{$cAnd}",
            array_merge([':p' => $period], $pArg)
        );

        $monthStart = date('Y-m-01');
        $totalOverdueAll = $this->db->queryOne(
            "SELECT COUNT(*) AS cnt,
                    COALESCE(SUM(CASE WHEN (i.total_amount - COALESCE(i.paid_amount, 0)) > 0 THEN (i.total_amount - COALESCE(i.paid_amount, 0)) ELSE 0 END), 0) AS amt,
                    SUM(CASE WHEN i.billing_period < :curYm OR (COALESCE(i.billing_period, '') = '' AND i.due_date < :mStart) THEN 1 ELSE 0 END) AS prev_cnt,
                    COALESCE(SUM(CASE WHEN i.billing_period < :curYm OR (COALESCE(i.billing_period, '') = '' AND i.due_date < :mStart) THEN (CASE WHEN (i.total_amount - COALESCE(i.paid_amount, 0)) > 0 THEN (i.total_amount - COALESCE(i.paid_amount, 0)) ELSE 0 END) ELSE 0 END), 0) AS prev_amt,
                    SUM(CASE WHEN NOT (i.billing_period < :curYm OR (COALESCE(i.billing_period, '') = '' AND i.due_date < :mStart)) THEN 1 ELSE 0 END) AS curr_cnt,
                    COALESCE(SUM(CASE WHEN NOT (i.billing_period < :curYm OR (COALESCE(i.billing_period, '') = '' AND i.due_date < :mStart)) THEN (CASE WHEN (i.total_amount - COALESCE(i.paid_amount, 0)) > 0 THEN (i.total_amount - COALESCE(i.paid_amount, 0)) ELSE 0 END) ELSE 0 END), 0) AS curr_amt
             FROM invoices i JOIN customers c ON c.id = i.customer_id
             WHERE i.status = 'overdue'{$cAnd}",
            array_merge([':curYm' => $period, ':mStart' => $monthStart], $pArg)
        );

        $expMonth = (float) ($this->db->queryOne(
            "SELECT COALESCE(SUM(amount), 0) AS s FROM expenses WHERE expense_date LIKE :p" . ($popId ? ' AND pop_id = :pid' : ''),
            array_merge([':p' => $period . '%'], $pArg)
        )['s'] ?? 0);

        $openTickets = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS c FROM tickets t JOIN customers c ON c.id = t.customer_id
             WHERE t.status IN ('open', 'in_progress'){$cAnd}",
            $pArg
        )['c'] ?? 0);

        $bkRow = $this->db->queryOne(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN status = 'booked' THEN 1 ELSE 0 END) AS booked_cnt,
                    SUM(CASE WHEN status = 'survey_scheduled' THEN 1 ELSE 0 END) AS scheduled_cnt,
                    SUM(CASE WHEN status = 'installing' THEN 1 ELSE 0 END) AS installing_cnt,
                    SUM(CASE WHEN status = 'installed_pending_activation' THEN 1 ELSE 0 END) AS ready_cnt,
                    SUM(CASE WHEN status = 'activated' THEN 1 ELSE 0 END) AS activated_cnt,
                    SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_cnt,
                    SUM(CASE WHEN status IN ('booked','survey_scheduled','installing','installed_pending_activation') THEN 1 ELSE 0 END) AS open_pipeline_cnt
             FROM installation_bookings" . ($popId ? ' WHERE pop_id = :pid' : ''),
            $pArg
        );
        $bookingStats = [
            'total' => (int) ($bkRow['total'] ?? 0),
            'booked' => (int) ($bkRow['booked_cnt'] ?? 0),
            'survey_scheduled' => (int) ($bkRow['scheduled_cnt'] ?? 0),
            'installing' => (int) ($bkRow['installing_cnt'] ?? 0),
            'installed_pending_activation' => (int) ($bkRow['ready_cnt'] ?? 0),
            'activated' => (int) ($bkRow['activated_cnt'] ?? 0),
            'cancelled' => (int) ($bkRow['cancelled_cnt'] ?? 0),
            'open_pipeline' => (int) ($bkRow['open_pipeline_cnt'] ?? 0),
        ];
        $openBookings = $bookingStats['open_pipeline'];

        $packageDist = $this->db->query(
            "SELECT p.name, p.code, p.category, COUNT(c.id) AS total_customers,
                    COALESCE(SUM(p.price), 0) AS mrr_contribution
             FROM packages p
             LEFT JOIN customers c ON c.package_id = p.id AND c.status != 'terminated'{$cAnd}
             WHERE p.category != 'hotspot'
             GROUP BY p.id, p.name, p.code, p.category
             ORDER BY total_customers DESC",
            $pArg
        );

        $recentPayments = $this->db->query(
            "SELECT pay.*, c.full_name, c.customer_code, i.invoice_no
             FROM payments pay
             JOIN customers c ON c.id = pay.customer_id
             JOIN invoices i ON i.id = pay.invoice_id
             WHERE COALESCE(pay.validation_status, 'validated') = 'validated'{$cAnd}
             ORDER BY COALESCE(pay.validated_at, pay.paid_at) DESC LIMIT 8",
            $pArg
        );

        $trRow = $this->db->queryOne(
            "SELECT COALESCE(SUM(CASE WHEN is_online = 1 AND status != 'terminated' THEN current_rx_mbps ELSE 0 END), 0) AS total_rx,
                    COALESCE(SUM(CASE WHEN is_online = 1 AND status != 'terminated' THEN current_tx_mbps ELSE 0 END), 0) AS total_tx
             FROM customers" . ($popId ? ' WHERE pop_id = :pid' : ''),
            $pArg
        );
        $telemetry = [
            'timestamp' => date('H:i:s'),
            'total_rx_mbps' => round((float) ($trRow['total_rx'] ?? 0), 2),
            'total_tx_mbps' => round((float) ($trRow['total_tx'] ?? 0), 2),
            'routers' => [],
        ];
        $aiData = $this->buildDashboardAnalytics($popId);

        $billed = (float) ($invPeriod['billed'] ?? 0);
        $collected = (float) ($invPeriod['collected'] ?? 0);
        $collectionRate = $billed > 0 ? round(($collected / $billed) * 100, 1) : 100.0;

        $payload = [
            'can_view_money' => $canViewMoney,
            'period' => $period,
            'db_driver' => $this->db->driver(),
            'kpis' => [
                'mrr' => $canViewMoney ? round((float) ($mrrRow['mrr'] ?? 0)) : null,
                'arr' => $canViewMoney ? round((float) ($mrrRow['mrr'] ?? 0) * 12) : null,
                'collected_month' => $canViewMoney ? round($collected) : null,
                'billed_month' => $canViewMoney ? round($billed) : null,
                'outstanding_month' => $canViewMoney ? round((float) ($invPeriod['outstanding'] ?? 0)) : null,
                'collection_rate' => $canViewMoney ? $collectionRate : null,
                'expense_month' => $canViewMoney ? round($expMonth) : null,
                'net_profit_month' => $canViewMoney ? round($collected - $expMonth) : null,
                'customers_total' => (int) ($custStats['total'] ?? 0),
                'customers_active' => (int) ($custStats['active_cnt'] ?? 0),
                'customers_isolated' => (int) ($custStats['isolated_cnt'] ?? 0),
                'customers_suspended' => (int) ($custStats['suspended_cnt'] ?? 0),
                'customers_free' => (int) ($custStats['free_cnt'] ?? 0),
                'sessions_online' => (int) ($custStats['online_cnt'] ?? 0),
                'overdue_count'          => (int) ($totalOverdueAll['cnt'] ?? 0),
                'overdue_amount'         => $canViewMoney ? round((float) ($totalOverdueAll['amt'] ?? 0)) : null,
                'overdue_prev_count'     => (int) ($totalOverdueAll['prev_cnt'] ?? 0),
                'overdue_prev_amount'    => $canViewMoney ? round((float) ($totalOverdueAll['prev_amt'] ?? 0)) : null,
                'overdue_current_count'  => (int) ($totalOverdueAll['curr_cnt'] ?? 0),
                'overdue_current_amount' => $canViewMoney ? round((float) ($totalOverdueAll['curr_amt'] ?? 0)) : null,
                'open_tickets' => $openTickets,
                'open_bookings' => $openBookings,
                'booking_stats' => $bookingStats,
                'health_index' => $aiData['summary']['health_index'],
            ],
            'revenue_chart' => $canViewMoney ? $aiData['forecast']['history'] : [],
            'forecast_chart' => $canViewMoney ? $aiData['forecast']['projections'] : [],
            'package_distribution' => $canViewMoney
                ? $packageDist
                : array_map(static fn ($row) => array_merge($row, ['mrr_contribution' => null]), $packageDist),
            'recent_payments' => $canViewMoney ? $recentPayments : [],
            'telemetry' => $telemetry,
            'ai_highlights' => [
                'summary' => $canViewMoney
                    ? $aiData['summary']
                    : array_merge($aiData['summary'], [
                        'projected_next_month_revenue' => null,
                        'projected_3m_revenue' => null,
                        'avg_monthly_revenue' => null,
                    ]),
            ],
        ];

        Response::ok($payload);
    }

    public function navBadges(?int $popId = null): never
    {
        $cWhere = $popId ? ' WHERE pop_id = :pid' : '';
        $cAnd = $popId ? ' AND c.pop_id = :pid' : '';
        $pArg = $popId ? [':pid' => $popId] : [];

        $cust = $this->db->queryOne(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN COALESCE(is_free, 0) = 1 AND status != 'terminated' THEN 1 ELSE 0 END) AS free_cnt,
                    SUM(CASE WHEN is_online = 1 THEN 1 ELSE 0 END) AS online_cnt
             FROM customers{$cWhere}",
            $pArg
        ) ?: [];

        $bk = $this->db->queryOne(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN status = 'booked' THEN 1 ELSE 0 END) AS booked_cnt,
                    SUM(CASE WHEN status = 'survey_scheduled' THEN 1 ELSE 0 END) AS scheduled_cnt,
                    SUM(CASE WHEN status = 'installing' THEN 1 ELSE 0 END) AS installing_cnt,
                    SUM(CASE WHEN status = 'installed_pending_activation' THEN 1 ELSE 0 END) AS ready_cnt,
                    SUM(CASE WHEN status = 'activated' THEN 1 ELSE 0 END) AS activated_cnt,
                    SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_cnt,
                    SUM(CASE WHEN status IN ('booked','survey_scheduled','installing','installed_pending_activation') THEN 1 ELSE 0 END) AS open_pipeline_cnt
             FROM installation_bookings" . ($popId ? ' WHERE pop_id = :pid' : ''),
            $pArg
        ) ?: [];

        $openTickets = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS c FROM tickets t JOIN customers c ON c.id = t.customer_id WHERE t.status IN ('open', 'in_progress'){$cAnd}",
            $pArg
        )['c'] ?? 0);

        $overdueCount = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS c FROM invoices i JOIN customers c ON c.id = i.customer_id WHERE i.status = 'overdue'{$cAnd}",
            $pArg
        )['c'] ?? 0);

        $custPending = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS c FROM payments pay JOIN customers c ON c.id = pay.customer_id WHERE COALESCE(pay.validation_status, 'validated') = 'pending'{$cAnd}",
            $pArg
        )['c'] ?? 0);

        $vOnline = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS c FROM vouchers v LEFT JOIN routers r ON r.id = v.router_id
             WHERE v.status = 'active'" . ($popId ? ' AND (r.pop_id = :pid OR v.router_id IS NULL)' : ''),
            $pArg
        )['c'] ?? 0);

        $rbUnpaid = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS c FROM reseller_bills WHERE status IN ('unpaid', 'partial', 'overdue', 'promised')" . ($popId ? ' AND pop_id = :pid' : ''),
            $pArg
        )['c'] ?? 0);

        $rbPending = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS c FROM reseller_bill_payments WHERE COALESCE(validation_status, 'validated') = 'pending'" . ($popId ? ' AND pop_id = :pid' : ''),
            $pArg
        )['c'] ?? 0);

        $topupPending = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS c FROM reseller_topup_requests q JOIN resellers r ON r.id = q.reseller_id WHERE q.status = 'pending'" . ($popId ? ' AND r.pop_id = :pid' : ''),
            $pArg
        )['c'] ?? 0);

        Response::ok([
            'customers_total'         => (int) ($cust['total'] ?? 0),
            'customers_free'          => (int) ($cust['free_cnt'] ?? 0),
            'customers_online'        => (int) ($cust['online_cnt'] ?? 0),
            'open_tickets'            => $openTickets,
            'overdue_count'           => $overdueCount,
            'cust_pending_settle'     => $custPending,
            'voucher_online'          => $vOnline,
            'reseller_unpaid'         => $rbUnpaid,
            'reseller_pending_settle' => $rbPending,
            'topup_pending'           => $topupPending,
            'booking_stats' => [
                'total'                        => (int) ($bk['total'] ?? 0),
                'booked'                       => (int) ($bk['booked_cnt'] ?? 0),
                'survey_scheduled'             => (int) ($bk['scheduled_cnt'] ?? 0),
                'installing'                   => (int) ($bk['installing_cnt'] ?? 0),
                'installed_pending_activation' => (int) ($bk['ready_cnt'] ?? 0),
                'activated'                    => (int) ($bk['activated_cnt'] ?? 0),
                'cancelled'                    => (int) ($bk['cancelled_cnt'] ?? 0),
                'open_pipeline'                => (int) ($bk['open_pipeline_cnt'] ?? 0),
            ],
        ]);
    }

    /**
     * Self-contained revenue history, 3-month projection, and network/billing health score
     * for the Executive Command Center Dashboard.
     */
    private function buildDashboardAnalytics(?int $popScope = null): array
    {
        $history = [];
        for ($m = 5; $m >= 0; $m--) {
            $per = date('Y-m', strtotime("first day of -{$m} months"));
            $label = date('M Y', strtotime("first day of -{$m} months"));
            if ($popScope) {
                $rev = (float) ($this->db->queryOne(
                    "SELECT COALESCE(SUM(i.total_amount), 0) AS s FROM invoices i JOIN customers c ON c.id = i.customer_id WHERE i.billing_period = :p AND i.status = 'paid' AND c.pop_id = :pid",
                    [':p' => $per, ':pid' => $popScope]
                )['s'] ?? 0);
                $billed = (float) ($this->db->queryOne(
                    "SELECT COALESCE(SUM(i.total_amount), 0) AS s FROM invoices i JOIN customers c ON c.id = i.customer_id WHERE i.billing_period = :p AND c.pop_id = :pid",
                    [':p' => $per, ':pid' => $popScope]
                )['s'] ?? 0);
                $exp = (float) ($this->db->queryOne(
                    'SELECT COALESCE(SUM(amount), 0) AS s FROM expenses WHERE expense_date LIKE :p AND pop_id = :pid',
                    [':p' => $per . '%', ':pid' => $popScope]
                )['s'] ?? 0);
            } else {
                $rev = (float) ($this->db->queryOne(
                    "SELECT COALESCE(SUM(total_amount), 0) AS s FROM invoices WHERE billing_period = :p AND status = 'paid'",
                    [':p' => $per]
                )['s'] ?? 0);
                $billed = (float) ($this->db->queryOne(
                    'SELECT COALESCE(SUM(total_amount), 0) AS s FROM invoices WHERE billing_period = :p',
                    [':p' => $per]
                )['s'] ?? 0);
                $exp = (float) ($this->db->queryOne(
                    'SELECT COALESCE(SUM(amount), 0) AS s FROM expenses WHERE expense_date LIKE :p',
                    [':p' => $per . '%']
                )['s'] ?? 0);
            }
            $history[] = [
                'period' => $per,
                'label' => $label,
                'revenue' => round($rev),
                'billed' => round($billed),
                'expense' => round($exp),
                'profit' => round($rev - $exp),
            ];
        }

        $recentBilled = array_column(array_slice($history, -3), 'billed');
        $avgBase = !empty($recentBilled) ? array_sum($recentBilled) / count($recentBilled) : 0;
        $growthRate = 0.045;
        $projections = [];
        for ($f = 1; $f <= 3; $f++) {
            $ts = strtotime("first day of +{$f} months");
            $predicted = round($avgBase * pow(1 + $growthRate, $f));
            $projections[] = [
                'period' => date('Y-m', $ts),
                'label' => date('M Y', $ts),
                'predicted_revenue' => $predicted,
                'optimistic' => round($predicted * 1.08),
                'conservative' => round($predicted * 0.94),
                'confidence' => max(81, 95 - ($f * 4)),
            ];
        }

        $pArg = $popScope ? [':pid' => $popScope] : [];
        $riskCustCnt = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS cnt FROM customers WHERE status IN ('isolated', 'suspended')" . ($popScope ? ' AND pop_id = :pid' : ''),
            $pArg
        )['cnt'] ?? 0);
        $weakOpticCnt = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS cnt FROM customers WHERE status != 'terminated' AND rx_power_dbm <= -25.0" . ($popScope ? ' AND pop_id = :pid' : ''),
            $pArg
        )['cnt'] ?? 0);

        return [
            'summary' => [
                'projected_next_month_revenue' => $projections[0]['predicted_revenue'] ?? 0,
                'health_index' => max(50, min(99, 98 - ($riskCustCnt * 3) - ($weakOpticCnt * 2))),
            ],
            'forecast' => [
                'history' => $history,
                'projections' => $projections,
            ],
        ];
    }
}
