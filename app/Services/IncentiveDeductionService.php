<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

class IncentiveDeductionService
{
    private Database $db;
    private Auth $auth;
    private PayrollService $payroll;

    public const TRIGGER_MODES = [
        'fixed_monthly',
        'per_psb',
        'per_sla_ticket',
        'collector_pct',
        'collector_count',
        'pop_uptime',
        'installment_loan',
    ];

    public const CALC_TYPES = [
        'fixed',
        'percent_base',
        'per_unit',
        'percent_metric',
    ];

    public function __construct(Database $db, Auth $auth, PayrollService $payroll)
    {
        $this->db = $db;
        $this->auth = $auth;
        $this->payroll = $payroll;
    }

    public function getOverview(string $period, ?int $popScope = null, array $filters = []): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
            $period = date('Y-m');
        }

        // Ensure current-month payroll drafts exist so slip status & employee matrix are populated
        $existingCnt = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM payrolls WHERE period = :per', [':per' => $period])['c'] ?? 0);
        if ($existingCnt === 0 && $period === date('Y-m')) {
            $this->payroll->generatePeriodPayroll($period, ['id' => 1, 'full_name' => 'VizBill AutoPayroll'], null);
        }

        $pWhere = $popScope ? ' AND e.pop_id = :pid' : '';
        $pArg = $popScope ? [':pid' => $popScope] : [];

        $employees = $this->db->query(
            "SELECT e.*, pop.code AS pop_code, pop.city AS pop_city, jp.name AS position_name
             FROM employees e
             LEFT JOIN pops pop ON pop.id = e.pop_id
             LEFT JOIN job_positions jp ON jp.id = e.position_id
             WHERE e.status = 'active'{$pWhere}
             ORDER BY e.full_name ASC",
            $pArg
        );
        $positions = $this->db->query('SELECT id, code, name, department FROM job_positions ORDER BY hierarchy_rank ASC, name ASC');
        $departments = array_values(array_unique(array_filter(array_map(fn($e) => (string) ($e['department'] ?? ''), $employees))));
        sort($departments);

        // Fetch all adjustments for period (unfiltered summary first)
        $allAdjs = $this->db->query(
            "SELECT a.*, e.full_name, e.employee_code, e.department, e.position, e.pop_id,
                    pop.code AS pop_code,
                    p.status AS slip_status, p.slip_no,
                    r.rule_code, r.name AS rule_name, r.trigger_mode AS rule_trigger_mode
             FROM payroll_adjustments a
             JOIN employees e ON e.id = a.employee_id
             LEFT JOIN pops pop ON pop.id = e.pop_id
             LEFT JOIN payrolls p ON p.employee_id = a.employee_id AND p.period = a.period
             LEFT JOIN payroll_auto_rules r ON r.id = a.rule_id
             WHERE a.period = :per{$pWhere}
             ORDER BY a.id DESC",
            array_merge([':per' => $period], $pArg)
        );

        $manualInc = 0.0;
        $autoInc = 0.0;
        $psbInc = 0.0;
        $manualDed = 0.0;
        $autoDed = 0.0;
        $empWithAdj = [];

        foreach ($allAdjs as $it) {
            $amt = (float) ($it['amount'] ?? 0);
            $sm = strtolower((string) ($it['source_mode'] ?? 'manual'));
            $empWithAdj[(int) $it['employee_id']] = true;
            if ($it['adj_type'] === 'incentive') {
                if ($sm === 'auto_rule') {
                    $autoInc += $amt;
                } elseif ($sm === 'psb_fee' || str_contains(strtolower((string) ($it['category'] ?? '')), 'fee booking') || str_contains(strtolower((string) ($it['category'] ?? '')), 'fee instalasi')) {
                    $psbInc += $amt;
                } else {
                    $manualInc += $amt;
                }
            } else {
                if ($sm === 'auto_rule') {
                    $autoDed += $amt;
                } else {
                    $manualDed += $amt;
                }
            }
        }

        $totalInc = $manualInc + $autoInc + $psbInc;
        $totalDed = $manualDed + $autoDed;

        // Filter items for display
        $fType = trim((string) ($filters['adj_type'] ?? 'all'));
        $fSource = trim((string) ($filters['source_mode'] ?? 'all'));
        $fEmpId = trim((string) ($filters['employee_id'] ?? 'all'));
        $fDept = trim((string) ($filters['department'] ?? 'all'));
        $fQ = strtolower(trim((string) ($filters['q'] ?? '')));

        $filteredItems = array_values(array_filter($allAdjs, function ($it) use ($fType, $fSource, $fEmpId, $fDept, $fQ): bool {
            if ($fType !== 'all' && $it['adj_type'] !== $fType) {
                return false;
            }
            $sm = (string) ($it['source_mode'] ?: 'manual');
            if ($fSource !== 'all' && $sm !== $fSource) {
                return false;
            }
            if ($fEmpId !== 'all' && (string) $it['employee_id'] !== $fEmpId) {
                return false;
            }
            if ($fDept !== 'all' && (string) ($it['department'] ?? '') !== $fDept) {
                return false;
            }
            if ($fQ !== '') {
                $hay = strtolower(($it['full_name'] ?? '') . ' ' . ($it['employee_code'] ?? '') . ' ' . ($it['title'] ?? '') . ' ' . ($it['category'] ?? '') . ' ' . ($it['notes'] ?? '') . ' ' . ($it['rule_code'] ?? ''));
                if (!str_contains($hay, $fQ)) {
                    return false;
                }
            }
            return true;
        }));

        // Rules list
        $rules = $this->db->query(
            "SELECT r.*, e.full_name AS target_employee_name, jp.name AS target_position_name, pop.code AS pop_code,
                    (SELECT COUNT(*) FROM payroll_adjustments a WHERE a.rule_id = r.id AND a.period = :per) AS synced_count,
                    (SELECT COALESCE(SUM(a.amount), 0) FROM payroll_adjustments a WHERE a.rule_id = r.id AND a.period = :per2) AS synced_amount
             FROM payroll_auto_rules r
             LEFT JOIN employees e ON e.id = r.target_employee_id
             LEFT JOIN job_positions jp ON jp.id = r.target_position_id
             LEFT JOIN pops pop ON pop.id = r.pop_id
             " . ($popScope ? 'WHERE (r.pop_id = :pid OR r.pop_id IS NULL)' : '') . '
             ORDER BY r.is_active DESC, r.adj_type ASC, r.id ASC',
            array_merge([':per' => $period, ':per2' => $period], $popScope ? [':pid' => $popScope] : [])
        );

        $activeRulesCnt = count(array_filter($rules, fn($r) => (int) ($r['is_active'] ?? 0) === 1));

        // Live preview of active auto rules
        $preview = $this->buildAutoPreview($period, $popScope, null);

        // Per-employee matrix summary
        $payrolls = $this->db->query(
            "SELECT p.*, e.employee_code, e.full_name, e.department, e.position, e.base_salary AS emp_base_salary
             FROM payrolls p
             JOIN employees e ON e.id = p.employee_id
             WHERE p.period = :per{$pWhere}",
            array_merge([':per' => $period], $pArg)
        );
        $slipMap = [];
        foreach ($payrolls as $sl) {
            $slipMap[(int) $sl['employee_id']] = $sl;
        }
        $empBreakdown = [];
        foreach ($employees as $emp) {
            $eid = (int) $emp['id'];
            $mInc = 0.0;
            $aInc = 0.0;
            $pInc = 0.0;
            $mDed = 0.0;
            $aDed = 0.0;
            $cnt = 0;
            foreach ($allAdjs as $it) {
                if ((int) $it['employee_id'] !== $eid) {
                    continue;
                }
                $cnt++;
                $amt = (float) $it['amount'];
                $sm = (string) ($it['source_mode'] ?: 'manual');
                if ($it['adj_type'] === 'incentive') {
                    if ($sm === 'auto_rule') $aInc += $amt;
                    elseif ($sm === 'psb_fee') $pInc += $amt;
                    else $mInc += $amt;
                } else {
                    if ($sm === 'auto_rule') $aDed += $amt;
                    else $mDed += $amt;
                }
            }
            $sl = $slipMap[$eid] ?? null;
            $empBreakdown[] = [
                'employee_id' => $eid,
                'employee_code' => $emp['employee_code'],
                'full_name' => $emp['full_name'],
                'department' => $emp['department'],
                'position' => $emp['position'],
                'pop_code' => $emp['pop_code'] ?? 'PUSAT',
                'base_plus_allowances' => $sl ? ((float) $sl['base_salary'] + (float) $sl['allowances_total']) : ((float) $emp['base_salary'] + (float) $emp['position_allowance'] + (float) $emp['transport_allowance'] + (float) $emp['meal_allowance']),
                'smart_isp_incentive' => $sl ? (float) $sl['smart_isp_incentive'] : 0.0,
                'manual_inc' => round($mInc),
                'auto_inc' => round($aInc),
                'psb_inc' => round($pInc),
                'manual_ded' => round($mDed),
                'auto_ded' => round($aDed),
                'statutory_ded' => $sl ? ((float) $sl['bpjs_deduction'] + (float) $sl['pph21_deduction']) : 0.0,
                'net_salary' => $sl ? (float) $sl['net_salary'] : 0.0,
                'slip_status' => $sl['status'] ?? 'draft',
                'slip_id' => $sl ? (int) $sl['id'] : null,
                'items_count' => $cnt,
            ];
        }

        return [
            'period' => $period,
            'summary' => [
                'total_incentives' => round($totalInc),
                'total_deductions' => round($totalDed),
                'net_adjustment' => round($totalInc - $totalDed),
                'manual_incentives' => round($manualInc),
                'auto_incentives' => round($autoInc),
                'psb_incentives' => round($psbInc),
                'manual_deductions' => round($manualDed),
                'auto_deductions' => round($autoDed),
                'active_rules_count' => $activeRulesCnt,
                'total_rules_count' => count($rules),
                'items_count' => count($allAdjs),
                'employees_with_adj' => count($empWithAdj),
                'preview_total_amount' => round(array_sum(array_map(fn($x) => (float) $x['amount'], $preview['items']))),
                'preview_ready_count' => count($preview['items']),
            ],
            'items' => $filteredItems,
            'rules' => $rules,
            'preview' => $preview,
            'employee_summary' => $empBreakdown,
            'employees' => $employees,
            'positions' => $positions,
            'departments' => $departments,
        ];
    }

    public function saveAdjustment(array $in, array $actor, ?int $popScope = null): array
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        $id = !empty($in['id']) ? (int) $in['id'] : null;
        $period = trim((string) ($in['period'] ?? date('Y-m')));
        if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
            throw new \InvalidArgumentException('Format periode harus YYYY-MM.');
        }

        $rawType = (string) ($in['adj_type'] ?? 'incentive');
        $adjType = in_array($rawType, ['incentive', 'deduction'], true) ? $rawType : 'incentive';
        $category = trim((string) ($in['category'] ?? ($adjType === 'incentive' ? 'Bonus / Insentif' : 'Potongan Lainnya')));
        $title = mb_substr(trim((string) ($in['title'] ?? '')), 0, 160);
        $notes = mb_substr(trim((string) ($in['notes'] ?? '')), 0, 400);

        $qty = max(0, (float) ($in['qty'] ?? 1));
        $unitRate = max(0, (float) ($in['unit_rate'] ?? 0));
        $rawAmount = max(0, (float) ($in['amount'] ?? 0));
        $amount = ($qty > 0 && $unitRate > 0) ? round($qty * $unitRate) : round($rawAmount);
        if ($qty <= 0) {
            $qty = 1;
        }
        if ($unitRate <= 0) {
            $unitRate = $amount;
        }

        if ($title === '' || $amount <= 0) {
            throw new \InvalidArgumentException('Judul/keterangan dan nominal valid (> Rp 0) wajib diisi.');
        }

        $now = date('Y-m-d H:i:s');

        // Edit existing adjustment
        if ($id) {
            $ex = $this->db->queryOne('SELECT * FROM payroll_adjustments WHERE id = :id', [':id' => $id]);
            if (!$ex) {
                throw new \RuntimeException('Item insentif/potongan tidak ditemukan.');
            }
            $empId = !empty($in['employee_id']) ? (int) $in['employee_id'] : (int) $ex['employee_id'];
            $this->assertSlipMutable((int) $ex['employee_id'], (string) $ex['period']);
            $this->assertSlipMutable($empId, $period);

            $this->db->update('payroll_adjustments', [
                'employee_id' => $empId,
                'period' => $period,
                'adj_type' => $adjType,
                'category' => $category,
                'title' => $title,
                'amount' => $amount,
                'qty' => $qty,
                'unit_rate' => $unitRate,
                'notes' => $notes,
                'updated_at' => $now,
            ], 'id = :id', [':id' => $id]);

            $this->payroll->generatePeriodPayroll($period, $actor, $popScope);
            if ($period !== $ex['period']) {
                $this->payroll->generatePeriodPayroll((string) $ex['period'], $actor, $popScope);
            }

            $lbl = $adjType === 'incentive' ? 'Insentif' : 'Potongan';
            $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'PAYROLL_ADJ_UPDATE', "Edit {$lbl} #{$id} ({$title}) Rp " . number_format($amount, 0, ',', '.'), 'payroll_adjustment', $id);
            return ['id' => $id, 'count' => 1, 'message' => "{$lbl} '{$title}' berhasil diperbarui & slip gaji draft dihitung ulang."];
        }

        // Create single or batch multi-employee adjustments
        $empIds = [];
        if (!empty($in['employee_ids']) && is_array($in['employee_ids'])) {
            foreach ($in['employee_ids'] as $eid) {
                if ((int) $eid > 0) {
                    $empIds[] = (int) $eid;
                }
            }
        } elseif (!empty($in['department_batch']) && is_string($in['department_batch'])) {
            $deptRows = $this->db->query(
                "SELECT id FROM employees WHERE status = 'active' AND department = :dep" . ($popScope ? ' AND pop_id = :pid' : ''),
                array_merge([':dep' => trim($in['department_batch'])], $popScope ? [':pid' => $popScope] : [])
            );
            foreach ($deptRows as $dr) {
                $empIds[] = (int) $dr['id'];
            }
        } elseif (!empty($in['employee_id'])) {
            $empIds[] = (int) $in['employee_id'];
        }
        $empIds = array_values(array_unique($empIds));
        if (empty($empIds)) {
            throw new \InvalidArgumentException('Pilih minimal 1 karyawan penerima.');
        }

        $inserted = 0;
        $skippedPaid = 0;
        $lastId = 0;
        $this->db->beginTransaction();
        try {
            foreach ($empIds as $eid) {
                $emp = $this->db->queryOne('SELECT id, full_name FROM employees WHERE id = :id', [':id' => $eid]);
                if (!$emp) {
                    continue;
                }
                if ($this->isSlipPaid($eid, $period)) {
                    $skippedPaid++;
                    continue;
                }
                $lastId = $this->db->insert('payroll_adjustments', [
                    'employee_id' => $eid,
                    'period' => $period,
                    'adj_type' => $adjType,
                    'category' => $category,
                    'title' => $title,
                    'amount' => $amount,
                    'qty' => $qty,
                    'unit_rate' => $unitRate,
                    'source_mode' => 'manual',
                    'rule_id' => null,
                    'rule_key' => '',
                    'notes' => $notes,
                    'created_by' => (string) ($actor['full_name'] ?? 'Admin'),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $inserted++;
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        if ($inserted === 0 && $skippedPaid > 0) {
            throw new \RuntimeException("Slip gaji periode {$period} untuk karyawan terpilih sudah LUNAS (Paid) dan terkunci.");
        }

        $this->payroll->generatePeriodPayroll($period, $actor, $popScope);

        $lbl = $adjType === 'incentive' ? 'Insentif' : 'Potongan';
        $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'PAYROLL_ADJ_ADD', "Tambah {$lbl} ({$category}) '{$title}' untuk {$inserted} karyawan @ Rp " . number_format($amount, 0, ',', '.'), 'payroll_adjustment', $lastId);

        $msg = "{$lbl} '{$title}' berhasil ditambahkan untuk {$inserted} karyawan" . ($skippedPaid > 0 ? " ({$skippedPaid} dilewati karena slip sudah lunas)" : '') . ' & slip draft diperbarui.';
        return ['id' => $lastId, 'count' => $inserted, 'skipped_paid' => $skippedPaid, 'message' => $msg];
    }

    public function deleteAdjustment(int $id, array $actor, ?int $popScope = null): array
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        $a = $this->db->queryOne('SELECT * FROM payroll_adjustments WHERE id = :id', [':id' => $id]);
        if (!$a) {
            throw new \RuntimeException('Item insentif/potongan tidak ditemukan.');
        }
        $this->assertSlipMutable((int) $a['employee_id'], (string) $a['period']);

        $this->db->execute('DELETE FROM payroll_adjustments WHERE id = :id', [':id' => $id]);
        $this->payroll->generatePeriodPayroll((string) $a['period'], $actor, $popScope);
        $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'PAYROLL_ADJ_DELETE', "Hapus item {$a['title']} (Rp " . number_format((float) $a['amount'], 0, ',', '.') . ')', 'payroll_adjustment', $id);
        return ['id' => $id, 'message' => "Item '{$a['title']}' dihapus & slip gaji draft dihitung ulang."];
    }

    public function saveAutoRule(array $in, array $actor, ?int $popScope = null): array
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        $id = !empty($in['id']) ? (int) $in['id'] : null;
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 160);
        if ($name === '') {
            throw new \InvalidArgumentException('Nama aturan otomatis wajib diisi.');
        }

        $rawAdj = (string) ($in['adj_type'] ?? 'incentive');
        $adjType = in_array($rawAdj, ['incentive', 'deduction'], true) ? $rawAdj : 'incentive';
        $category = trim((string) ($in['category'] ?? ($adjType === 'incentive' ? 'Bonus Otomatis' : 'Potongan Otomatis')));
        $rawTrig = (string) ($in['trigger_mode'] ?? 'fixed_monthly');
        $triggerMode = in_array($rawTrig, self::TRIGGER_MODES, true) ? $rawTrig : 'fixed_monthly';
        $rawCalc = (string) ($in['calc_type'] ?? 'fixed');
        $calcType = in_array($rawCalc, self::CALC_TYPES, true) ? $rawCalc : 'fixed';
        $amountOrRate = max(0, (float) ($in['amount_or_rate'] ?? 0));
        if ($amountOrRate <= 0) {
            throw new \InvalidArgumentException('Nominal atau persentase aturan harus lebih besar dari 0.');
        }
        $thresholdMin = max(0, (float) ($in['threshold_min'] ?? 0));
        $rawScope = (string) ($in['target_scope'] ?? 'all');
        $targetScope = in_array($rawScope, ['all', 'department', 'position', 'employee'], true) ? $rawScope : 'all';
        $targetDept = $targetScope === 'department' ? trim((string) ($in['target_department'] ?? '')) : '';
        $targetPosId = ($targetScope === 'position' && !empty($in['target_position_id'])) ? (int) $in['target_position_id'] : null;
        $targetEmpId = ($targetScope === 'employee' && !empty($in['target_employee_id'])) ? (int) $in['target_employee_id'] : null;
        $popId = $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : null);
        $remCycles = ($triggerMode === 'installment_loan' && isset($in['remaining_cycles']) && $in['remaining_cycles'] !== '') ? max(1, (int) $in['remaining_cycles']) : null;
        $isActive = array_key_exists('is_active', $in) ? (!empty($in['is_active']) ? 1 : 0) : 1;

        $code = strtoupper(trim((string) ($in['rule_code'] ?? '')));
        if ($code === '') {
            $seq = ((int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM payroll_auto_rules')['c'] ?? 0)) + 1;
            $code = ($adjType === 'incentive' ? 'RULE-INC-' : 'RULE-DED-') . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
        }
        $dup = $id
            ? $this->db->queryOne('SELECT id FROM payroll_auto_rules WHERE UPPER(rule_code) = :c AND id != :id', [':c' => $code, ':id' => $id])
            : $this->db->queryOne('SELECT id FROM payroll_auto_rules WHERE UPPER(rule_code) = :c', [':c' => $code]);
        if ($dup) {
            throw new \InvalidArgumentException("Kode aturan '{$code}' sudah digunakan.");
        }

        $now = date('Y-m-d H:i:s');
        $data = [
            'rule_code' => $code,
            'name' => $name,
            'adj_type' => $adjType,
            'category' => $category,
            'trigger_mode' => $triggerMode,
            'calc_type' => $calcType,
            'amount_or_rate' => $amountOrRate,
            'threshold_min' => $thresholdMin,
            'target_scope' => $targetScope,
            'target_department' => $targetDept,
            'target_position_id' => $targetPosId,
            'target_employee_id' => $targetEmpId,
            'pop_id' => $popId,
            'remaining_cycles' => $remCycles,
            'is_active' => $isActive,
            'notes' => mb_substr(trim((string) ($in['notes'] ?? '')), 0, 400),
            'updated_at' => $now,
        ];

        if ($id) {
            $ex = $this->db->queryOne('SELECT id FROM payroll_auto_rules WHERE id = :id', [':id' => $id]);
            if (!$ex) {
                throw new \RuntimeException('Aturan otomatis tidak ditemukan.');
            }
            $this->db->update('payroll_auto_rules', $data, 'id = :id', [':id' => $id]);
            $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'PAYROLL_RULE_UPDATE', "Update aturan auto {$code}: {$name}", 'payroll_auto_rule', $id);
            return ['id' => $id, 'rule_code' => $code, 'message' => "Aturan '{$name}' berhasil diperbarui."];
        }

        $data['created_by'] = (string) ($actor['full_name'] ?? 'Admin');
        $data['created_at'] = $now;
        $newId = $this->db->insert('payroll_auto_rules', $data);
        $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'PAYROLL_RULE_CREATE', "Buat aturan auto {$code}: {$name}", 'payroll_auto_rule', $newId);
        return ['id' => $newId, 'rule_code' => $code, 'message' => "Aturan otomatis '{$name}' berhasil ditambahkan."];
    }

    public function toggleAutoRule(int $id, array $actor): array
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        $r = $this->db->queryOne('SELECT * FROM payroll_auto_rules WHERE id = :id', [':id' => $id]);
        if (!$r) {
            throw new \RuntimeException('Aturan tidak ditemukan.');
        }
        $next = (int) ($r['is_active'] ?? 0) === 1 ? 0 : 1;
        $this->db->update('payroll_auto_rules', ['is_active' => $next, 'updated_at' => date('Y-m-d H:i:s')], 'id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'PAYROLL_RULE_TOGGLE', ($next ? 'Aktifkan' : 'Nonaktifkan') . " aturan {$r['rule_code']}", 'payroll_auto_rule', $id);
        return ['id' => $id, 'is_active' => $next, 'message' => "Aturan '{$r['name']}' " . ($next ? 'diaktifkan.' : 'dinonaktifkan.')];
    }

    public function deleteAutoRule(int $id, array $actor): array
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        $r = $this->db->queryOne('SELECT * FROM payroll_auto_rules WHERE id = :id', [':id' => $id]);
        if (!$r) {
            throw new \RuntimeException('Aturan tidak ditemukan.');
        }
        $this->db->execute('DELETE FROM payroll_auto_rules WHERE id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'PAYROLL_RULE_DELETE', "Hapus aturan {$r['rule_code']}", 'payroll_auto_rule', $id);
        return ['id' => $id, 'message' => "Aturan '{$r['name']}' dihapus (item periode lalu tetap tersimpan di histori)."];
    }

    public function buildAutoPreview(string $period, ?int $popScope = null, ?int $onlyRuleId = null): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
            $period = date('Y-m');
        }

        $rules = $this->db->query(
            'SELECT * FROM payroll_auto_rules WHERE is_active = 1'
            . ($onlyRuleId ? ' AND id = :rid' : '')
            . ($popScope ? ' AND (pop_id = :pid OR pop_id IS NULL)' : '')
            . ' ORDER BY id ASC',
            array_merge($onlyRuleId ? [':rid' => $onlyRuleId] : [], $popScope ? [':pid' => $popScope] : [])
        );
        $emps = $this->db->query(
            "SELECT * FROM employees WHERE status = 'active'" . ($popScope ? ' AND pop_id = :pid' : '') . ' ORDER BY id ASC',
            $popScope ? [':pid' => $popScope] : []
        );

        // Preload existing auto rows & paid slips for $period
        $existingAuto = [];
        foreach ($this->db->query("SELECT * FROM payroll_adjustments WHERE period = :per AND rule_key != ''", [':per' => $period]) as $er) {
            $existingAuto[(string) $er['rule_key']] = $er;
        }
        $paidMap = [];
        foreach ($this->db->query("SELECT employee_id FROM payrolls WHERE period = :per AND status = 'paid'", [':per' => $period]) as $pr) {
            $paidMap[(int) $pr['employee_id']] = true;
        }

        $items = [];
        foreach ($rules as $rule) {
            if ($rule['trigger_mode'] === 'installment_loan' && $rule['remaining_cycles'] !== null && (int) $rule['remaining_cycles'] <= 0) {
                continue;
            }
            foreach ($emps as $emp) {
                if (!$this->employeeMatchesRule($emp, $rule)) {
                    continue;
                }
                $eval = $this->evaluateRuleForEmployee($rule, $emp, $period);
                if ($eval['amount'] <= 0) {
                    continue;
                }
                $rKey = "rule:{$rule['id']}:emp:{$emp['id']}:per:{$period}";
                $ex = $existingAuto[$rKey] ?? null;
                $isPaid = !empty($paidMap[(int) $emp['id']]);
                $syncStatus = $isPaid ? 'locked_paid' : ($ex ? (abs((float) $ex['amount'] - $eval['amount']) < 1 ? 'synced' : 'update') : 'new');

                $items[] = [
                    'rule_id' => (int) $rule['id'],
                    'rule_code' => $rule['rule_code'],
                    'rule_name' => $rule['name'],
                    'rule_key' => $rKey,
                    'trigger_mode' => $rule['trigger_mode'],
                    'employee_id' => (int) $emp['id'],
                    'employee_code' => $emp['employee_code'],
                    'employee_name' => $emp['full_name'],
                    'department' => $emp['department'],
                    'adj_type' => $rule['adj_type'],
                    'category' => $rule['category'],
                    'title' => $eval['title'],
                    'qty' => $eval['qty'],
                    'unit_rate' => $eval['unit_rate'],
                    'amount' => $eval['amount'],
                    'notes' => $eval['notes'],
                    'sync_status' => $syncStatus,
                ];
            }
        }

        return [
            'period' => $period,
            'items' => $items,
        ];
    }

    public function syncAutoRules(string $period, array $actor, ?int $popScope = null, ?int $onlyRuleId = null): array
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
            throw new \InvalidArgumentException('Format periode harus YYYY-MM.');
        }

        $preview = $this->buildAutoPreview($period, $popScope, $onlyRuleId);
        $now = date('Y-m-d H:i:s');
        $created = 0;
        $updated = 0;
        $unchanged = 0;
        $skippedPaid = 0;
        $activeRuleIds = [];

        $this->db->beginTransaction();
        try {
            foreach ($preview['items'] as $item) {
                $activeRuleIds[(int) $item['rule_id']] = true;
                if ($item['sync_status'] === 'locked_paid') {
                    $skippedPaid++;
                    continue;
                }
                $ex = $this->db->queryOne(
                    'SELECT id, amount FROM payroll_adjustments WHERE rule_key = :rk LIMIT 1',
                    [':rk' => $item['rule_key']]
                );
                if ($ex) {
                    if (abs((float) $ex['amount'] - (float) $item['amount']) >= 1) {
                        $this->db->update('payroll_adjustments', [
                            'adj_type' => $item['adj_type'],
                            'category' => $item['category'],
                            'title' => $item['title'],
                            'amount' => $item['amount'],
                            'qty' => $item['qty'],
                            'unit_rate' => $item['unit_rate'],
                            'notes' => $item['notes'],
                            'updated_at' => $now,
                        ], 'id = :id', [':id' => $ex['id']]);
                        $updated++;
                    } else {
                        $unchanged++;
                    }
                } else {
                    $this->db->insert('payroll_adjustments', [
                        'employee_id' => $item['employee_id'],
                        'period' => $period,
                        'adj_type' => $item['adj_type'],
                        'category' => $item['category'],
                        'title' => $item['title'],
                        'amount' => $item['amount'],
                        'qty' => $item['qty'],
                        'unit_rate' => $item['unit_rate'],
                        'source_mode' => 'auto_rule',
                        'rule_id' => $item['rule_id'],
                        'rule_key' => $item['rule_key'],
                        'notes' => $item['notes'],
                        'created_by' => (string) ($actor['full_name'] ?? 'Auto Engine'),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $created++;

                    // Decrement remaining installment cycles ONLY on first creation for this period
                    if ($item['trigger_mode'] === 'installment_loan') {
                        $ruleRow = $this->db->queryOne('SELECT id, remaining_cycles FROM payroll_auto_rules WHERE id = :id', [':id' => $item['rule_id']]);
                        if ($ruleRow && $ruleRow['remaining_cycles'] !== null) {
                            $nextCycles = max(0, (int) $ruleRow['remaining_cycles'] - 1);
                            $this->db->update('payroll_auto_rules', [
                                'remaining_cycles' => $nextCycles,
                                'is_active' => $nextCycles > 0 ? 1 : 0,
                                'updated_at' => $now,
                            ], 'id = :id', [':id' => $item['rule_id']]);
                        }
                    }
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        $this->payroll->generatePeriodPayroll($period, $actor, $popScope);

        $this->auth->audit(
            (int) $actor['id'],
            (string) $actor['full_name'],
            'PAYROLL_AUTO_SYNC',
            "Auto-Sync Insentif & Potongan periode {$period}: {$created} baru, {$updated} update, {$unchanged} tetap, {$skippedPaid} slip lunas"
        );

        return [
            'period' => $period,
            'created' => $created,
            'updated' => $updated,
            'unchanged' => $unchanged,
            'skipped_paid' => $skippedPaid,
            'message' => "Auto-Sync periode {$period} selesai: {$created} item baru, {$updated} diperbarui" . ($skippedPaid > 0 ? ", {$skippedPaid} slip lunas dilewati" : '') . '.',
        ];
    }

    private function employeeMatchesRule(array $emp, array $rule): bool
    {
        if (!empty($rule['pop_id']) && (int) $rule['pop_id'] !== (int) ($emp['pop_id'] ?? 0)) {
            return false;
        }
        $scope = (string) ($rule['target_scope'] ?? 'all');
        return match ($scope) {
            'department' => trim((string) ($rule['target_department'] ?? '')) !== ''
                && strcasecmp(trim((string) $emp['department']), trim((string) $rule['target_department'])) === 0,
            'position' => !empty($rule['target_position_id']) && (int) ($emp['position_id'] ?? 0) === (int) $rule['target_position_id'],
            'employee' => !empty($rule['target_employee_id']) && (int) $emp['id'] === (int) $rule['target_employee_id'],
            default => true,
        };
    }

    private function evaluateRuleForEmployee(array $rule, array $emp, string $period): array
    {
        $trigger = (string) ($rule['trigger_mode'] ?? 'fixed_monthly');
        $calc = (string) ($rule['calc_type'] ?? 'fixed');
        $rate = (float) ($rule['amount_or_rate'] ?? 0);
        $minThresh = (float) ($rule['threshold_min'] ?? 0);
        $baseSal = (float) ($emp['base_salary'] ?? 0);

        $qty = 1.0;
        $unitRate = $rate;
        $amt = 0.0;
        $title = (string) $rule['name'];
        $notes = "Auto Rule {$rule['rule_code']}";

        if ($trigger === 'fixed_monthly' || $trigger === 'installment_loan') {
            if ($calc === 'percent_base') {
                $amt = round($baseSal * ($rate / 100));
                $unitRate = $amt;
                $notes = "{$rate}% dari Gaji Pokok Rp " . number_format($baseSal, 0, ',', '.');
            } else {
                $amt = round($rate);
            }
            if ($trigger === 'installment_loan' && $rule['remaining_cycles'] !== null) {
                $notes .= " • Sisa cicilan: {$rule['remaining_cycles']}x";
            }
        } elseif ($trigger === 'per_psb') {
            $cnt = (int) ($this->db->queryOne(
                "SELECT COUNT(*) AS c FROM installation_bookings WHERE technician_id = :eid AND status = 'activated' AND activated_at LIKE :per",
                [':eid' => $emp['id'], ':per' => $period . '%']
            )['c'] ?? 0);
            if ($cnt >= $minThresh && $cnt > 0) {
                $qty = (float) $cnt;
                $amt = round($cnt * $rate);
                $title = "{$rule['name']} ({$cnt} PSB)";
                $notes = "{$cnt} instalasi PSB aktif periode {$period} × Rp " . number_format($rate, 0, ',', '.');
            }
        } elseif ($trigger === 'per_sla_ticket') {
            $cnt = (int) ($this->db->queryOne(
                "SELECT COUNT(*) AS c FROM tickets WHERE assigned_to = :name AND status = 'resolved' AND (resolved_at LIKE :per1 OR (resolved_at IS NULL AND created_at LIKE :per2))",
                [':name' => $emp['full_name'], ':per1' => $period . '%', ':per2' => $period . '%']
            )['c'] ?? 0);
            if ($cnt >= $minThresh && $cnt > 0) {
                $qty = (float) $cnt;
                $amt = round($cnt * $rate);
                $title = "{$rule['name']} ({$cnt} Tiket)";
                $notes = "{$cnt} tiket SLA resolved periode {$period} × Rp " . number_format($rate, 0, ',', '.');
            }
        } elseif ($trigger === 'collector_pct' || $trigger === 'collector_count') {
            // Validated customer invoice collections by collector name (received_by) in $period
            $colRow = $this->db->queryOne(
                "SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS tot
                 FROM payments
                 WHERE (validation_status = 'validated' OR validation_status IS NULL OR validation_status = '')
                   AND paid_at LIKE :per
                   AND LOWER(COALESCE(received_by, '')) = LOWER(:n1)",
                [':per' => $period . '%', ':n1' => $emp['full_name']]
            );
            $cnt = (int) ($colRow['cnt'] ?? 0);
            $tot = (float) ($colRow['tot'] ?? 0);
            if ($trigger === 'collector_pct' && $tot > 0 && $tot >= $minThresh) {
                $qty = 1;
                $amt = round($tot * ($rate / 100));
                $unitRate = $amt;
                $title = "{$rule['name']} ({$cnt} Nota)";
                $notes = "{$rate}% dari total setoran tervalidasi Rp " . number_format($tot, 0, ',', '.');
            } elseif ($trigger === 'collector_count' && $cnt > 0 && $cnt >= $minThresh) {
                $qty = (float) $cnt;
                $amt = round($cnt * $rate);
                $title = "{$rule['name']} ({$cnt} Nota)";
                $notes = "{$cnt} nota tervalidasi × Rp " . number_format($rate, 0, ',', '.');
            }
        } elseif ($trigger === 'pop_uptime') {
            $pid = !empty($emp['pop_id']) ? (int) $emp['pop_id'] : 0;
            if ($pid > 0) {
                $stat = $this->db->queryOne(
                    "SELECT COUNT(*) AS tot, SUM(CASE WHEN is_online = 1 THEN 1 ELSE 0 END) AS onl FROM customers WHERE pop_id = :pid AND status = 'active'",
                    [':pid' => $pid]
                );
                $tot = (int) ($stat['tot'] ?? 0);
                $onl = (int) ($stat['onl'] ?? 0);
                $uptimePct = $tot > 0 ? round(($onl / $tot) * 100, 1) : 0;
                $reqPct = $minThresh > 0 ? $minThresh : 85.0;
                if ($tot > 0 && $uptimePct >= $reqPct) {
                    $amt = $calc === 'percent_base' ? round($baseSal * ($rate / 100)) : round($rate);
                    $unitRate = $amt;
                    $title = "{$rule['name']} ({$uptimePct}%)";
                    $notes = "Uptime POP {$uptimePct}% (>= {$reqPct}%)";
                }
            }
        }

        return [
            'qty' => $qty,
            'unit_rate' => $unitRate,
            'amount' => round($amt),
            'title' => mb_substr($title, 0, 160),
            'notes' => mb_substr($notes, 0, 350),
        ];
    }

    private function isSlipPaid(int $employeeId, string $period): bool
    {
        $row = $this->db->queryOne(
            'SELECT status FROM payrolls WHERE employee_id = :eid AND period = :per LIMIT 1',
            [':eid' => $employeeId, ':per' => $period]
        );
        return $row && ($row['status'] ?? '') === 'paid';
    }

    private function assertSlipMutable(int $employeeId, string $period): void
    {
        if ($this->isSlipPaid($employeeId, $period)) {
            throw new \RuntimeException("Slip gaji periode {$period} untuk karyawan ini sudah LUNAS (Paid) dan terkunci.");
        }
    }
}
