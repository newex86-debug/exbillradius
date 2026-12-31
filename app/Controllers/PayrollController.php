<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;
use App\Services\IncentiveDeductionService;
use App\Services\PayrollService;

class PayrollController
{
    private Database $db;
    private Auth $auth;
    private PayrollService $payroll;
    private IncentiveDeductionService $incentiveSvc;

    public function __construct(
        Database $db,
        Auth $auth,
        PayrollService $payroll,
        ?IncentiveDeductionService $incentiveSvc = null
    ) {
        $this->db = $db;
        $this->auth = $auth;
        $this->payroll = $payroll;
        $this->incentiveSvc = $incentiveSvc ?? new IncentiveDeductionService($db, $auth, $payroll);
    }

    public function overview(?int $popScope = null): never
    {
        $period = trim((string) ($_GET['period'] ?? date('Y-m')));
        if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
            $period = date('Y-m');
        }
        Response::ok($this->payroll->getOverview($period, $popScope));
    }

    public function saveEmployee(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $id = isset($in['id']) && (int) $in['id'] > 0 ? (int) $in['id'] : null;
        $fullName = trim((string) ($in['full_name'] ?? ''));
        $positionId = !empty($in['position_id']) ? (int) $in['position_id'] : null;
        $posRow = $positionId ? $this->db->queryOne('SELECT * FROM job_positions WHERE id = :id', [':id' => $positionId]) : null;
        $position = trim((string) ($in['position'] ?? ($posRow['name'] ?? '')));
        if ($fullName === '' || $position === '') {
            Response::error('Nama lengkap dan jabatan karyawan wajib diisi.');
        }

        $data = [
            'full_name' => $fullName,
            'nik_ktp' => trim((string) ($in['nik_ktp'] ?? '')),
            'npwp' => trim((string) ($in['npwp'] ?? '')),
            'email' => trim((string) ($in['email'] ?? '')),
            'phone' => trim((string) ($in['phone'] ?? '')),
            'department' => trim((string) ($in['department'] ?? ($posRow['department'] ?? 'Teknisi Lapangan'))),
            'position_id' => $positionId,
            'position' => $position,
            'employment_type' => trim((string) ($in['employment_type'] ?? 'Tetap')),
            'pop_id' => $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : 1),
            'bank_name' => trim((string) ($in['bank_name'] ?? 'BCA')),
            'bank_account' => trim((string) ($in['bank_account'] ?? '')),
            'bank_holder' => trim((string) ($in['bank_holder'] ?? $fullName)),
            'base_salary' => max(0, (float) ($in['base_salary'] ?? 0)),
            'position_allowance' => max(0, (float) ($in['position_allowance'] ?? 0)),
            'transport_allowance' => max(0, (float) ($in['transport_allowance'] ?? 0)),
            'meal_allowance' => max(0, (float) ($in['meal_allowance'] ?? 0)),
            'bpjs_kesehatan_pct' => max(0, (float) ($in['bpjs_kesehatan_pct'] ?? 1.0)),
            'bpjs_tk_pct' => max(0, (float) ($in['bpjs_tk_pct'] ?? 2.0)),
            'ptkp_status' => trim((string) ($in['ptkp_status'] ?? 'TK/0')),
            'join_date' => trim((string) ($in['join_date'] ?? date('Y-m-d'))),
            'status' => in_array((string) ($in['status'] ?? 'active'), ['active', 'inactive'], true) ? (string) ($in['status'] ?? 'active') : 'active',
            'notes' => trim((string) ($in['notes'] ?? '')),
        ];

        if ($id) {
            $exEmp = $this->db->queryOne('SELECT id, pop_id FROM employees WHERE id = :id', [':id' => $id]);
            if (!$exEmp) {
                Response::error('Karyawan tidak ditemukan.', 404);
            }
            if ($popScope && (int) ($exEmp['pop_id'] ?? 1) !== $popScope) {
                Response::error('Akses ditolak: karyawan ini milik POP cabang lain.', 403);
            }
            $this->db->update('employees', $data, 'id = :id', [':id' => $id]);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'EMPLOYEE_UPDATE', "Update data karyawan {$fullName}", 'employee', $id);
            Response::ok(['id' => $id], "Data karyawan {$fullName} berhasil diperbarui.");
        }

        $seq = ((int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM employees')['c'] ?? 0)) + 1;
        $data['employee_code'] = 'EMP-' . date('Y') . '-' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
        $data['created_at'] = date('Y-m-d H:i:s');
        $newId = $this->db->insert('employees', $data);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'EMPLOYEE_CREATE', "Menambah karyawan baru {$fullName} ({$data['employee_code']})", 'employee', $newId);
        Response::ok(['id' => $newId, 'employee_code' => $data['employee_code']], "Karyawan baru {$fullName} berhasil didaftarkan.");
    }

    public function deleteEmployee(int $id, array $actor, ?int $popScope = null): never
    {
        $e = $this->db->queryOne('SELECT full_name, pop_id FROM employees WHERE id = :id', [':id' => $id]);
        if (!$e) {
            Response::error('Karyawan tidak ditemukan.', 404);
        }
        if ($popScope && (int) ($e['pop_id'] ?? 1) !== $popScope) {
            Response::error('Akses ditolak: karyawan ini milik POP cabang lain.', 403);
        }
        $this->db->execute('DELETE FROM employees WHERE id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'EMPLOYEE_DELETE', "Menghapus karyawan {$e['full_name']}", 'employee', $id);
        Response::ok(null, 'Data karyawan berhasil dihapus.');
    }

    public function addAdjustment(array $actor, ?int $popScope = null): never
    {
        try {
            $in = Response::input();
            $res = $this->incentiveSvc->saveAdjustment($in, $actor, $popScope);
            Response::ok($res, (string) ($res['message'] ?? 'Penyesuaian payroll tersimpan.'));
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function deleteAdjustment(int $id, array $actor, ?int $popScope = null): never
    {
        try {
            $res = $this->incentiveSvc->deleteAdjustment($id, $actor, $popScope);
            Response::ok($res, (string) ($res['message'] ?? 'Item insentif/potongan dihapus.'));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function incentivesOverview(?int $popScope = null): never
    {
        $period = trim((string) ($_GET['period'] ?? date('Y-m')));
        if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
            $period = date('Y-m');
        }
        Response::ok($this->incentiveSvc->getOverview($period, $popScope, $_GET));
    }

    public function saveAdjustment(array $actor, ?int $popScope = null): never
    {
        $this->addAdjustment($actor, $popScope);
    }

    public function saveAutoRule(array $actor, ?int $popScope = null): never
    {
        try {
            $res = $this->incentiveSvc->saveAutoRule(Response::input(), $actor, $popScope);
            Response::ok($res, (string) ($res['message'] ?? 'Aturan otomatis tersimpan.'));
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function toggleAutoRule(array $actor): never
    {
        try {
            $in = Response::input();
            $id = (int) ($in['id'] ?? $_GET['id'] ?? 0);
            $res = $this->incentiveSvc->toggleAutoRule($id, $actor);
            Response::ok($res, (string) ($res['message'] ?? 'Status aturan diperbarui.'));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function deleteAutoRule(int $id, array $actor): never
    {
        try {
            $res = $this->incentiveSvc->deleteAutoRule($id, $actor);
            Response::ok($res, (string) ($res['message'] ?? 'Aturan dihapus.'));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function syncAutoRules(array $actor, ?int $popScope = null): never
    {
        try {
            $in = Response::input();
            $period = trim((string) ($in['period'] ?? date('Y-m')));
            $ruleId = !empty($in['rule_id']) ? (int) $in['rule_id'] : null;
            $res = $this->incentiveSvc->syncAutoRules($period, $actor, $popScope, $ruleId);
            Response::ok($res, (string) ($res['message'] ?? 'Auto-Sync selesai.'));
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function generate(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $period = trim((string) ($in['period'] ?? date('Y-m')));
        $res = $this->payroll->generatePeriodPayroll($period, $actor, $popScope);
        Response::ok($res, "Payroll periode {$period} selesai dihitung ({$res['created']} baru, {$res['updated']} diperbarui).");
    }

    public function approve(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? 0);
        if ($popScope && $id > 0) {
            $slip = $this->db->queryOne('SELECT pop_id FROM payrolls WHERE id = :id', [':id' => $id]);
            if ($slip && (int) ($slip['pop_id'] ?? 1) !== $popScope) {
                Response::error('Akses ditolak: slip gaji milik POP cabang lain.', 403);
            }
        }
        $res = $this->payroll->approvePayroll($id, $actor);
        Response::ok($res, "Slip gaji {$res['slip_no']} telah disetujui (Approved).");
    }

    public function pay(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? 0);
        if ($popScope && $id > 0) {
            $slip = $this->db->queryOne('SELECT pop_id FROM payrolls WHERE id = :id', [':id' => $id]);
            if ($slip && (int) ($slip['pop_id'] ?? 1) !== $popScope) {
                Response::error('Akses ditolak: slip gaji milik POP cabang lain.', 403);
            }
        }
        $res = $this->payroll->payPayroll($id, $actor);
        Response::ok($res, "Gaji {$res['slip_no']} telah dibayar, masuk Buku Kas ({$res['expense_no']}) & notifikasi WA terkirim!");
    }

    public function payAll(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $period = trim((string) ($in['period'] ?? date('Y-m')));
        $rows = $this->db->query(
            "SELECT id FROM payrolls WHERE period = :per AND status IN ('approved', 'draft')" . ($popScope ? ' AND pop_id = :pid' : ''),
            array_merge([':per' => $period], $popScope ? [':pid' => $popScope] : [])
        );
        $paid = 0;
        foreach ($rows as $r) {
            $this->payroll->payPayroll((int) $r['id'], $actor);
            $paid++;
        }
        Response::ok(['paid_count' => $paid], "{$paid} slip gaji periode {$period} berhasil dibayarkan & otomatis dicatat ke Keuangan!");
    }

    public function exportCsv(?int $popScope = null): never
    {
        $period = trim((string) ($_GET['period'] ?? date('Y-m')));
        $rows = $this->db->query(
            "SELECT p.slip_no, e.employee_code, e.full_name, e.department, e.bank_name, e.bank_account, e.bank_holder,
                    p.base_salary, p.allowances_total, (p.smart_isp_incentive + p.manual_incentives_total) AS incentives,
                    p.bpjs_deduction, p.pph21_deduction, p.manual_deductions_total, p.net_salary, p.status
             FROM payrolls p JOIN employees e ON e.id = p.employee_id
             WHERE p.period = :per" . ($popScope ? ' AND p.pop_id = :pid' : '') . ' ORDER BY e.id ASC',
            array_merge([':per' => $period], $popScope ? [':pid' => $popScope] : [])
        );
        Response::csv("vizbill_payroll_{$period}.csv", ['No Slip', 'NIK Emp', 'Nama Karyawan', 'Departemen', 'Bank', 'No Rekening', 'Atas Nama', 'Gaji Pokok', 'Tunjangan', 'Total Insentif', 'BPJS', 'PPh 21', 'Potongan Lain', 'Take Home Pay', 'Status'], $rows);
    }

    public function savePosition(array $actor): never
    {
        $in = Response::input();
        $id = isset($in['id']) && (int) $in['id'] > 0 ? (int) $in['id'] : null;
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        $name = trim((string) ($in['name'] ?? ''));
        if ($code === '' || $name === '') {
            Response::error('Kode jabatan dan nama jabatan wajib diisi.');
        }

        $dupPos = $id
            ? $this->db->queryOne('SELECT id, name FROM job_positions WHERE UPPER(code) = :c AND id != :id', [':c' => $code, ':id' => $id])
            : $this->db->queryOne('SELECT id, name FROM job_positions WHERE UPPER(code) = :c', [':c' => $code]);
        if ($dupPos) {
            Response::error("Kode jabatan '{$code}' sudah digunakan oleh '{$dupPos['name']}'.", 400);
        }

        $grade = trim((string) ($in['level_grade'] ?? 'Staff'));
        $rankMap = ['Executive' => 1, 'Manager' => 2, 'Supervisor' => 3, 'Senior Staff' => 3, 'Staff' => 4, 'Junior' => 5];
        $rawAppRole = (string) ($in['default_app_role'] ?? 'technician');

        $data = [
            'code' => $code,
            'name' => $name,
            'department' => trim((string) ($in['department'] ?? 'Teknisi Lapangan')),
            'level_grade' => $grade,
            'hierarchy_rank' => (int) ($in['hierarchy_rank'] ?? ($rankMap[$grade] ?? 4)),
            'default_base_salary' => max(0, (float) ($in['default_base_salary'] ?? 5000000)),
            'default_position_allowance' => max(0, (float) ($in['default_position_allowance'] ?? 0)),
            'default_transport_allowance' => max(0, (float) ($in['default_transport_allowance'] ?? 500000)),
            'default_meal_allowance' => max(0, (float) ($in['default_meal_allowance'] ?? 500000)),
            'sla_ticket_bonus' => max(0, (float) ($in['sla_ticket_bonus'] ?? 0)),
            'psb_install_bonus' => max(0, (float) ($in['psb_install_bonus'] ?? 0)),
            'overtime_hourly_rate' => max(0, (float) ($in['overtime_hourly_rate'] ?? 35000)),
            'pop_uptime_bonus' => max(0, (float) ($in['pop_uptime_bonus'] ?? 0)),
            'default_app_role' => in_array($rawAppRole, ['superadmin', 'admin', 'noc', 'finance', 'technician'], true) ? $rawAppRole : 'technician',
            'kpi_target' => trim((string) ($in['kpi_target'] ?? '')),
            'description' => trim((string) ($in['description'] ?? '')),
            'is_active' => 1,
        ];

        $syncedCount = 0;
        if ($id) {
            $this->db->update('job_positions', $data, 'id = :id', [':id' => $id]);
            if (!empty($in['sync_existing_employees'])) {
                $syncedCount = $this->db->update('employees', [
                    'position' => $name,
                    'department' => $data['department'],
                    'base_salary' => $data['default_base_salary'],
                    'position_allowance' => $data['default_position_allowance'],
                    'transport_allowance' => $data['default_transport_allowance'],
                    'meal_allowance' => $data['default_meal_allowance'],
                ], 'position_id = :pid', [':pid' => $id]);
            }
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'POSITION_UPDATE', "Update Master Jabatan {$code} ({$name})" . ($syncedCount > 0 ? " + sync {$syncedCount} karyawan" : ''), 'job_position', $id);
            Response::ok(['id' => $id, 'synced_employees' => $syncedCount], "Jabatan {$name} diperbarui" . ($syncedCount > 0 ? " & standar gaji disinkronkan ke {$syncedCount} karyawan!" : '.'));
        }

        $data['created_at'] = date('Y-m-d H:i:s');
        $newId = $this->db->insert('job_positions', $data);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'POSITION_CREATE', "Tambah Master Jabatan {$code} ({$name})", 'job_position', $newId);
        Response::ok(['id' => $newId], "Jabatan baru {$name} berhasil ditambahkan ke Master Jabatan.");
    }

    public function deletePosition(int $id, array $actor): never
    {
        $used = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM employees WHERE position_id = :id', [':id' => $id])['c'] ?? 0);
        if ($used > 0) {
            Response::error("Jabatan tidak dapat dihapus karena masih digunakan oleh {$used} karyawan aktif.");
        }
        $this->db->execute('DELETE FROM job_positions WHERE id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'POSITION_DELETE', "Menghapus Master Jabatan ID #{$id}", 'job_position', $id);
        Response::ok(null, 'Jabatan berhasil dihapus.');
    }
}
