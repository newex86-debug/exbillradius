<?php
namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

/**
 * VizBill Smart HR & ISP Payroll Engine
 * - Employee Master (Multi-POP aware)
 * - Smart ISP Performance Incentives (auto-linked to resolved SLA tickets & POP collections)
 * - Manual Incentives (PSB, Bonus, Lembur, THR) & Deductions (Kasbon, Absensi, Alat)
 * - Automatic BPJS Kesehatan (1%), BPJS Ketenagakerjaan (2%), & Indonesian TER PPh 21
 * - Auto-Sync Paid Payroll -> Finance Operational Expenses (per POP) + WhatsApp Payslip Notice
 */
class PayrollService
{
    private Database $db;
    private NotificationService $notifier;
    private Auth $auth;

    public function __construct(Database $db, NotificationService $notifier, Auth $auth)
    {
        $this->db = $db;
        $this->notifier = $notifier;
        $this->auth = $auth;
    }

    public function estimatePph21Ter(float $grossSalary, string $ptkp = 'TK/0'): float
    {
        $catB = in_array($ptkp, ['K/1', 'K/2', 'TK/2', 'TK/3'], true);
        $catC = $ptkp === 'K/3';
        $threshold = $catC ? 6600000 : ($catB ? 6200000 : 5400000);

        if ($grossSalary <= $threshold) {
            return 0.0;
        }
        if ($grossSalary <= 7500000) {
            $rate = $catC ? 0.0025 : ($catB ? 0.005 : 0.0075);
        } elseif ($grossSalary <= 10000000) {
            $rate = $catC ? 0.01 : ($catB ? 0.015 : 0.02);
        } elseif ($grossSalary <= 15000000) {
            $rate = $catC ? 0.025 : ($catB ? 0.035 : 0.045);
        } elseif ($grossSalary <= 22000000) {
            $rate = $catC ? 0.05 : ($catB ? 0.06 : 0.07);
        } else {
            $rate = 0.09;
        }
        return round($grossSalary * $rate);
    }

    public function computeSmartIspIncentive(array $emp, string $period): array
    {
        $bonus = 0.0;
        $reasons = [];

        // Fetch position-specific smart bonus rates if linked to Master Jabatan (or fallback by position name)
        $pos = !empty($emp['position_id'])
            ? $this->db->queryOne('SELECT * FROM job_positions WHERE id = :id', [':id' => $emp['position_id']])
            : (!empty($emp['position'])
                ? $this->db->queryOne('SELECT * FROM job_positions WHERE name = :n LIMIT 1', [':n' => $emp['position']])
                : null);
        $ticketRate = $pos ? (float) ($pos['sla_ticket_bonus'] ?? 0) : 50000;
        $psbRate = $pos ? (float) ($pos['psb_install_bonus'] ?? 0) : 0;
        $uptimeBonus = $pos ? (float) ($pos['pop_uptime_bonus'] ?? 0) : 150000;

        // Prevent double-counting when Auto Engine rules already posted SLA/PSB/Uptime incentives into payroll_adjustments
        $autoSyncedTriggers = [];
        $syncedRows = $this->db->query(
            "SELECT DISTINCT r.trigger_mode
             FROM payroll_adjustments a
             JOIN payroll_auto_rules r ON r.id = a.rule_id
             WHERE a.employee_id = :eid AND a.period = :per AND a.source_mode = 'auto_rule'",
            [':eid' => $emp['id'], ':per' => $period]
        );
        foreach ($syncedRows as $sr) {
            $autoSyncedTriggers[(string) ($sr['trigger_mode'] ?? '')] = true;
        }

        // 1. Resolved SLA tickets assigned to employee
        if ($ticketRate > 0 && empty($autoSyncedTriggers['per_sla_ticket'])) {
            $tkt = (int) ($this->db->queryOne(
                "SELECT COUNT(*) AS c FROM tickets WHERE assigned_to = :name AND status = 'resolved'",
                [':name' => $emp['full_name']]
            )['c'] ?? 0);
            if ($tkt > 0) {
                $val = $tkt * $ticketRate;
                $bonus += $val;
                $reasons[] = "{$tkt} Tiket SLA × Rp " . number_format($ticketRate, 0, ',', '.');
            }
        }

        // 2. Activated PSB installations completed by technician in this period
        if ($psbRate > 0 && empty($autoSyncedTriggers['per_psb'])) {
            $psbCnt = (int) ($this->db->queryOne(
                "SELECT COUNT(*) AS c FROM installation_bookings WHERE technician_id = :eid AND status = 'activated' AND activated_at LIKE :per",
                [':eid' => $emp['id'], ':per' => $period . '%']
            )['c'] ?? 0);
            if ($psbCnt > 0) {
                $val = $psbCnt * $psbRate;
                $bonus += $val;
                $reasons[] = "{$psbCnt} Instalasi PSB × Rp " . number_format($psbRate, 0, ',', '.');
            }
        }

        // 3. Active customers online ratio bonus for POP
        if ($uptimeBonus > 0 && !empty($emp['pop_id']) && empty($autoSyncedTriggers['pop_uptime'])) {
            $popStat = $this->db->queryOne(
                "SELECT COUNT(*) AS tot, SUM(CASE WHEN is_online = 1 THEN 1 ELSE 0 END) AS onl FROM customers WHERE pop_id = :pid AND status = 'active'",
                [':pid' => $emp['pop_id']]
            );
            $tot = (int) ($popStat['tot'] ?? 0);
            $onl = (int) ($popStat['onl'] ?? 0);
            if ($tot > 0 && ($onl / $tot) >= 0.85) {
                $bonus += $uptimeBonus;
                $reasons[] = 'Uptime POP > 85% (Rp ' . number_format($uptimeBonus, 0, ',', '.') . ')';
            }
        }

        return [
            'amount' => round($bonus),
            'reason' => empty($reasons) ? 'Tidak ada bonus otomatis periode ini' : implode(' + ', $reasons),
        ];
    }

    public function generatePeriodPayroll(string $period, array $actor, ?int $popId = null): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
            throw new \InvalidArgumentException('Format periode harus YYYY-MM.');
        }

        $emps = $this->db->query(
            "SELECT * FROM employees WHERE status = 'active'" . ($popId ? ' AND pop_id = :pid' : '') . ' ORDER BY id ASC',
            $popId ? [':pid' => $popId] : []
        );

        $created = 0;
        $updated = 0;
        $skippedPaid = 0;
        $totalNet = 0.0;
        $ymCompact = str_replace('-', '', $period);
        $now = date('Y-m-d H:i:s');

        foreach ($emps as $idx => $e) {
            $existing = $this->db->queryOne(
                'SELECT * FROM payrolls WHERE employee_id = :eid AND period = :per LIMIT 1',
                [':eid' => $e['id'], ':per' => $period]
            );
            if ($existing && $existing['status'] === 'paid') {
                $skippedPaid++;
                $totalNet += (float) $existing['net_salary'];
                continue;
            }

            $base = (float) $e['base_salary'];
            $posAllow = (float) ($e['position_allowance'] ?? 0);
            $transAllow = (float) ($e['transport_allowance'] ?? 0);
            $mealAllow = (float) ($e['meal_allowance'] ?? 0);
            $allowances = $posAllow + $transAllow + $mealAllow;

            $smartInc = $this->computeSmartIspIncentive($e, $period);

            $adjs = $this->db->query(
                'SELECT * FROM payroll_adjustments WHERE employee_id = :eid AND period = :per ORDER BY id ASC',
                [':eid' => $e['id'], ':per' => $period]
            );
            $incItems = [];
            $dedItems = [];
            $manualInc = 0.0;
            $manualDed = 0.0;
            foreach ($adjs as $a) {
                if ($a['adj_type'] === 'incentive') {
                    $manualInc += (float) $a['amount'];
                    $incItems[] = ['category' => $a['category'], 'title' => $a['title'], 'amount' => (float) $a['amount']];
                } else {
                    $manualDed += (float) $a['amount'];
                    $dedItems[] = ['category' => $a['category'], 'title' => $a['title'], 'amount' => (float) $a['amount']];
                }
            }

            $gross = $base + $allowances + $smartInc['amount'] + $manualInc;

            // BPJS Kesehatan (1% capped at 12jt base) + BPJS TK (2% base)
            $bpjsBase = min(12000000, $base);
            $bpjsKes = round($bpjsBase * (((float) ($e['bpjs_kesehatan_pct'] ?? 1.0)) / 100));
            $bpjsTk = round($base * (((float) ($e['bpjs_tk_pct'] ?? 2.0)) / 100));
            $bpjsTotal = $bpjsKes + $bpjsTk;

            $pph21 = $this->estimatePph21Ter($gross, (string) ($e['ptkp_status'] ?? 'TK/0'));
            $totalDed = $bpjsTotal + $pph21 + $manualDed;
            $net = max(0, $gross - $totalDed);

            $breakdown = [
                'position_allowance' => $posAllow,
                'transport_allowance' => $transAllow,
                'meal_allowance' => $mealAllow,
                'smart_isp_reason' => $smartInc['reason'],
                'incentives' => $incItems,
                'bpjs_kesehatan' => $bpjsKes,
                'bpjs_tk' => $bpjsTk,
                'pph21_ter' => $pph21,
                'deductions' => $dedItems,
            ];

            $payload = [
                'pop_id' => $e['pop_id'] ?: 1,
                'base_salary' => $base,
                'allowances_total' => $allowances,
                'smart_isp_incentive' => $smartInc['amount'],
                'manual_incentives_total' => $manualInc,
                'gross_salary' => $gross,
                'bpjs_deduction' => $bpjsTotal,
                'pph21_deduction' => $pph21,
                'manual_deductions_total' => $manualDed,
                'total_deductions' => $totalDed,
                'net_salary' => $net,
                'breakdown_json' => json_encode($breakdown, JSON_UNESCAPED_UNICODE),
            ];

            if ($existing) {
                $this->db->update('payrolls', $payload, 'id = :id', [':id' => $existing['id']]);
                $updated++;
            } else {
                $seq = ((int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM payrolls')['c'] ?? 0)) + 1;
                $payload['slip_no'] = "PAY/{$ymCompact}/" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
                $payload['employee_id'] = $e['id'];
                $payload['period'] = $period;
                $payload['working_days'] = 22;
                $payload['present_days'] = 22;
                $payload['overtime_hours'] = 0;
                $payload['status'] = 'draft';
                $payload['created_by'] = $actor['full_name'] ?? 'Admin';
                $payload['created_at'] = $now;
                $this->db->insert('payrolls', $payload);
                $created++;
            }
            $totalNet += $net;
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 1),
            $actor['full_name'] ?? 'Admin',
            'PAYROLL_GENERATE',
            "Generate Payroll {$period}: {$created} baru, {$updated} diperbarui, {$skippedPaid} sudah lunas (Total Net Rp " . number_format($totalNet, 0, ',', '.') . ')'
        );

        return [
            'period' => $period,
            'created' => $created,
            'updated' => $updated,
            'skipped_paid' => $skippedPaid,
            'total_net' => round($totalNet),
        ];
    }

    /**
     * Recalculate an existing draft payroll slip for a single employee when new payroll adjustments
     * (e.g., Fee Booking / Fee Instalasi from PSB Activation) are posted. Leaves paid/approved slips untouched.
     */
    public function syncEmployeeDraftSlip(int $employeeId, string $period): bool
    {
        $existing = $this->db->queryOne(
            'SELECT * FROM payrolls WHERE employee_id = :eid AND period = :per LIMIT 1',
            [':eid' => $employeeId, ':per' => $period]
        );
        if (!$existing || $existing['status'] !== 'draft') {
            return false;
        }
        $e = $this->db->queryOne('SELECT * FROM employees WHERE id = :id', [':id' => $employeeId]);
        if (!$e) {
            return false;
        }
        $adjs = $this->db->query(
            'SELECT * FROM payroll_adjustments WHERE employee_id = :eid AND period = :per ORDER BY id ASC',
            [':eid' => $employeeId, ':per' => $period]
        );
        $incItems = [];
        $dedItems = [];
        $manualInc = 0.0;
        $manualDed = 0.0;
        foreach ($adjs as $a) {
            if ($a['adj_type'] === 'incentive') {
                $manualInc += (float) $a['amount'];
                $incItems[] = ['category' => $a['category'], 'title' => $a['title'], 'amount' => (float) $a['amount']];
            } else {
                $manualDed += (float) $a['amount'];
                $dedItems[] = ['category' => $a['category'], 'title' => $a['title'], 'amount' => (float) $a['amount']];
            }
        }
        $gross = (float) $existing['base_salary'] + (float) $existing['allowances_total'] + (float) $existing['smart_isp_incentive'] + $manualInc;
        $pph21 = $this->estimatePph21Ter($gross, (string) ($e['ptkp_status'] ?? 'TK/0'));
        $totalDed = (float) $existing['bpjs_deduction'] + $pph21 + $manualDed;
        $net = max(0, $gross - $totalDed);
        $breakdown = json_decode((string) ($existing['breakdown_json'] ?? '{}'), true) ?: [];
        $breakdown['incentives'] = $incItems;
        $breakdown['deductions'] = $dedItems;
        $breakdown['pph21_ter'] = $pph21;

        $this->db->update('payrolls', [
            'manual_incentives_total' => $manualInc,
            'gross_salary' => $gross,
            'pph21_deduction' => $pph21,
            'manual_deductions_total' => $manualDed,
            'total_deductions' => $totalDed,
            'net_salary' => $net,
            'breakdown_json' => json_encode($breakdown, JSON_UNESCAPED_UNICODE),
        ], 'id = :id', [':id' => $existing['id']]);
        return true;
    }

    public function approvePayroll(int $payrollId, array $actor): array
    {
        $p = $this->db->queryOne('SELECT * FROM payrolls WHERE id = :id', [':id' => $payrollId]);
        if (!$p) {
            throw new \RuntimeException('Slip gaji tidak ditemukan.');
        }
        if ($p['status'] === 'paid') {
            throw new \RuntimeException('Slip gaji ini sudah dibayarkan.');
        }
        $this->db->update('payrolls', ['status' => 'approved'], 'id = :id', [':id' => $payrollId]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'PAYROLL_APPROVE', "Menyetujui slip gaji {$p['slip_no']}", 'payroll', $payrollId);
        return ['id' => $payrollId, 'slip_no' => $p['slip_no']];
    }

    public function payPayroll(int $payrollId, array $actor): array
    {
        $p = $this->db->queryOne(
            'SELECT p.*, e.full_name, e.phone, e.bank_name, e.bank_account, e.position
             FROM payrolls p JOIN employees e ON e.id = p.employee_id
             WHERE p.id = :id',
            [':id' => $payrollId]
        );
        if (!$p) {
            throw new \RuntimeException('Slip gaji tidak ditemukan.');
        }
        if ($p['status'] === 'paid') {
            throw new \RuntimeException('Slip gaji sudah berstatus DIBAYAR.');
        }

        $now = date('Y-m-d H:i:s');
        $this->db->beginTransaction();
        try {
            // Auto-record payroll disbursement into Finance Operational Expenses (per POP!)
            $expSeq = ((int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM expenses')['c'] ?? 0)) + 101;
            $expNo = 'EXP-PAY-' . date('Ym') . '-' . $expSeq;
            $expenseId = $this->db->insert('expenses', [
                'expense_no' => $expNo,
                'category' => 'Gaji & Payroll Karyawan',
                'title' => "Gaji {$p['full_name']} ({$p['position']}) — Periode {$p['period']}",
                'amount' => $p['net_salary'],
                'expense_date' => date('Y-m-d'),
                'vendor' => "{$p['bank_name']} {$p['bank_account']}",
                'payment_method' => 'Transfer Payroll',
                'pop_id' => $p['pop_id'] ?: 1,
                'notes' => "Auto-sync dari Slip Gaji {$p['slip_no']}",
                'created_by' => $actor['full_name'],
                'created_at' => $now,
            ]);

            $this->db->update('payrolls', [
                'status' => 'paid',
                'paid_at' => $now,
                'expense_id' => $expenseId,
            ], 'id = :id', [':id' => $payrollId]);

            $this->db->commit();

            // Send WhatsApp Payslip Notification
            if (!empty($p['phone'])) {
                $host = $_SERVER['HTTP_HOST'] ?? '10.44.180.61';
                $msg = "Halo *{$p['full_name']}*,\n\nGaji periode *{$p['period']}* ({$p['slip_no']}) sebesar *Rp " . number_format((float) $p['net_salary'], 0, ',', '.') . "* telah ditransfer ke rekening *{$p['bank_name']} {$p['bank_account']}*.\n\nLihat/unduh Slip Gaji A4:\nhttp://{$host}/billing/print.php?type=payslip&payroll_id={$payrollId}\n\nTerima kasih atas dedikasi Anda di VizBill!";
                $this->notifier->sendWhatsApp(null, $p['full_name'], $p['phone'], $msg, 'PAYROLL_SLIP');
            }

            $this->auth->audit(
                (int) $actor['id'],
                $actor['full_name'],
                'PAYROLL_PAY',
                "Pembayaran gaji {$p['full_name']} ({$p['slip_no']}) Rp " . number_format((float) $p['net_salary'], 0, ',', '.') . " + otomatis masuk Buku Kas ({$expNo})",
                'payroll',
                $payrollId
            );

            return [
                'id' => $payrollId,
                'slip_no' => $p['slip_no'],
                'expense_no' => $expNo,
                'net_salary' => (float) $p['net_salary'],
            ];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function getOverview(string $period, ?int $popId = null): array
    {
        // Auto-generate draft payroll for current period if empty so dashboard is immediately rich
        $existingCnt = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM payrolls WHERE period = :per', [':per' => $period])['c'] ?? 0);
        if ($existingCnt === 0 && $period === date('Y-m')) {
            $this->generatePeriodPayroll($period, ['id' => 1, 'full_name' => 'VizBill AutoPayroll'], null);
        }

        $pWhere = $popId ? ' AND e.pop_id = :pid' : '';
        $pArg = $popId ? [':pid' => $popId] : [];

        $employees = $this->db->query(
            "SELECT e.*, pop.code AS pop_code, pop.city AS pop_city,
                    jp.code AS position_code, jp.level_grade, jp.sla_ticket_bonus, jp.psb_install_bonus, jp.overtime_hourly_rate
             FROM employees e
             LEFT JOIN pops pop ON pop.id = e.pop_id
             LEFT JOIN job_positions jp ON jp.id = e.position_id
             WHERE 1=1{$pWhere} ORDER BY e.status ASC, e.id ASC",
            $pArg
        );

        $positions = $this->db->query(
            "SELECT jp.*,
                    (SELECT COUNT(*) FROM employees e WHERE e.position_id = jp.id AND e.status = 'active') AS headcount
             FROM job_positions jp
             ORDER BY jp.hierarchy_rank ASC, jp.default_base_salary DESC"
        );

        $payrolls = $this->db->query(
            "SELECT p.*, e.employee_code, e.full_name, e.department, e.position, e.bank_name, e.bank_account, e.ptkp_status,
                    pop.code AS pop_code
             FROM payrolls p
             JOIN employees e ON e.id = p.employee_id
             LEFT JOIN pops pop ON pop.id = p.pop_id
             WHERE p.period = :per{$pWhere}
             ORDER BY p.id ASC",
            array_merge([':per' => $period], $pArg)
        );
        foreach ($payrolls as &$pr) {
            $pr['breakdown'] = json_decode((string) ($pr['breakdown_json'] ?? '{}'), true) ?: [];
        }

        $adjustments = $this->db->query(
            "SELECT a.*, e.full_name, e.employee_code, e.department
             FROM payroll_adjustments a
             JOIN employees e ON e.id = a.employee_id
             WHERE a.period = :per{$pWhere}
             ORDER BY a.id DESC",
            array_merge([':per' => $period], $pArg)
        );

        $activeEmps = count(array_filter($employees, fn($e) => $e['status'] === 'active'));
        $totalGross = array_sum(array_map(fn($p) => (float) $p['gross_salary'], $payrolls));
        $totalNet = array_sum(array_map(fn($p) => (float) $p['net_salary'], $payrolls));
        $totalInc = array_sum(array_map(fn($p) => (float) $p['smart_isp_incentive'] + (float) $p['manual_incentives_total'], $payrolls));
        $totalDed = array_sum(array_map(fn($p) => (float) $p['total_deductions'], $payrolls));
        $paidCnt = count(array_filter($payrolls, fn($p) => $p['status'] === 'paid'));

        $mrr = (float) ($this->db->queryOne(
            "SELECT COALESCE(SUM(pkg.price - c.monthly_discount), 0) AS mrr
             FROM customers c JOIN packages pkg ON pkg.id = c.package_id
             WHERE c.status IN ('active','isolated')" . ($popId ? ' AND c.pop_id = :pid' : ''),
            $pArg
        )['mrr'] ?? 0);

        // Department breakdown
        $deptMap = [];
        foreach ($payrolls as $pr) {
            $d = $pr['department'] ?: 'Lainnya';
            if (!isset($deptMap[$d])) {
                $deptMap[$d] = ['department' => $d, 'headcount' => 0, 'gross' => 0, 'incentives' => 0, 'deductions' => 0, 'net' => 0];
            }
            $deptMap[$d]['headcount']++;
            $deptMap[$d]['gross'] += (float) $pr['gross_salary'];
            $deptMap[$d]['incentives'] += (float) $pr['smart_isp_incentive'] + (float) $pr['manual_incentives_total'];
            $deptMap[$d]['deductions'] += (float) $pr['total_deductions'];
            $deptMap[$d]['net'] += (float) $pr['net_salary'];
        }

        return [
            'period' => $period,
            'summary' => [
                'active_employees' => $activeEmps,
                'total_employees' => count($employees),
                'total_gross' => round($totalGross),
                'total_net' => round($totalNet),
                'total_incentives' => round($totalInc),
                'total_deductions' => round($totalDed),
                'paid_count' => $paidCnt,
                'total_slips' => count($payrolls),
                'payroll_to_mrr_pct' => $mrr > 0 ? round(($totalNet / $mrr) * 100, 1) : 0,
            ],
            'employees' => $employees,
            'positions' => $positions,
            'payrolls' => $payrolls,
            'adjustments' => $adjustments,
            'by_department' => array_values($deptMap),
        ];
    }
}
