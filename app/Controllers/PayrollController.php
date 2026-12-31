<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Response;
use App\Services\PayrollService;

final class PayrollController
{
    private Auth $auth;
    private PayrollService $payroll;

    public function __construct(Auth $auth, PayrollService $payroll)
    {
        $this->auth = $auth;
        $this->payroll = $payroll;
    }

    public function overview(?int $popScope = null): never
    {
        $period = (string) ($_GET['period'] ?? date('Y-m'));
        $filters = [
            'q' => (string) ($_GET['q'] ?? ''),
            'position' => (string) ($_GET['position'] ?? 'all'),
        ];
        Response::ok($this->payroll->getPayrollOverview($period, $popScope, $filters));
    }

    public function saveEmployeeConfig(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        try {
            $res = $this->payroll->saveEmployeeConfig(Response::input(), $actor, $popScope);
            Response::ok($res, 'Data gaji, rekening & BPJS karyawan berhasil disimpan.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function saveQuickBaseSalary(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        $in = Response::input();
        try {
            $res = $this->payroll->saveQuickBaseSalary((int) ($in['employee_id'] ?? 0), (float) ($in['base_salary'] ?? 0), $actor);
            Response::ok($res, 'Gaji pokok karyawan diperbarui.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function slipDetail(): never
    {
        $empId = (int) ($_GET['employee_id'] ?? 0);
        $period = (string) ($_GET['period'] ?? date('Y-m'));
        try {
            Response::ok($this->payroll->getSlipDetail($empId, $period));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function cleanupOrphanIncentives(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        $in = Response::input();
        try {
            $res = $this->payroll->cleanupOrphanIncentives($in['period'] ?? null, $popScope, $actor);
            $cnt = (int) ($res['removed'] ?? 0);
            $msg = $cnt > 0
                ? "Berhasil membersihkan {$cnt} insentif yatim tanpa pelanggan (Rp " . number_format((float) $res['removed_amount'], 0, ',', '.') . ').'
                : 'Semua insentif sudah memiliki relasi pelanggan valid (0 item dibersihkan).';
            Response::ok($res, $msg);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function disburseEmployee(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        $in = Response::input();
        try {
            $res = $this->payroll->disburseEmployee(
                (int) ($in['employee_id'] ?? 0),
                (string) ($in['period'] ?? date('Y-m')),
                $in,
                $actor
            );
            Response::ok($res, "Gaji {$res['employee_name']} dicairkan ({$res['slip_no']}) & tersinkron ke Buku Kas Global.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function disburseBatch(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        $in = Response::input();
        try {
            $res = $this->payroll->disburseBatch((string) ($in['period'] ?? date('Y-m')), $in, $actor, $popScope);
            Response::ok($res, "{$res['processed']} slip gaji periode {$res['period']} dicairkan (Rp " . number_format((float) $res['total_amount'], 0, ',', '.') . ') & tercatat ke Buku Kas.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function adjustmentsOverview(?int $popScope = null): never
    {
        $filters = [
            'all_time' => !empty($_GET['all_time']) && $_GET['all_time'] !== '0',
            'month' => (int) ($_GET['month'] ?? (int) date('n')),
            'year' => (int) ($_GET['year'] ?? (int) date('Y')),
            'employee_id' => (string) ($_GET['employee_id'] ?? 'all'),
            'area' => (string) ($_GET['area'] ?? 'all'),
            'adj_type' => (string) ($_GET['adj_type'] ?? 'all'),
            'source_mode' => (string) ($_GET['source_mode'] ?? 'all'),
            'payout_status' => (string) ($_GET['payout_status'] ?? 'all'),
            'category' => (string) ($_GET['category'] ?? 'all'),
            'q' => (string) ($_GET['q'] ?? ''),
        ];
        Response::ok($this->payroll->getAdjustmentsOverview($filters, $popScope));
    }

    public function saveAdjustment(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        try {
            $res = $this->payroll->saveAdjustment(Response::input(), $actor, $popScope);
            Response::ok($res, 'Data insentif / potongan berhasil disimpan & disinkronkan ke penggajian.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function disburseAdjustments(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        $in = Response::input();
        $ids = is_array($in['ids'] ?? null) ? $in['ids'] : (!empty($in['id']) ? [$in['id']] : []);
        try {
            $res = $this->payroll->disburseAdjustments($ids, $in, $actor, $popScope);
            Response::ok($res, "{$res['disbursed']} komponen insentif dicairkan ke Keuangan & Buku Kas (Rp " . number_format((float) $res['total_amount'], 0, ',', '.') . ').');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function deleteAdjustments(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        $in = Response::input();
        $ids = is_array($in['ids'] ?? null) ? $in['ids'] : (!empty($in['id']) ? [$in['id']] : []);
        try {
            $deleted = $this->payroll->deleteAdjustments($ids, $actor, $popScope);
            Response::ok(['deleted' => $deleted], "{$deleted} komponen insentif / potongan dihapus.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function categories(): never
    {
        $filters = [
            'adj_type' => (string) ($_GET['adj_type'] ?? 'all'),
            'q' => (string) ($_GET['q'] ?? ''),
        ];
        Response::ok($this->payroll->listCategories($filters));
    }

    public function saveCategory(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        try {
            $res = $this->payroll->saveCategory(Response::input(), $actor);
            Response::ok($res, "Kategori '{$res['name']}' berhasil disimpan.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function toggleCategory(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        $in = Response::input();
        try {
            $res = $this->payroll->toggleCategory((int) ($in['id'] ?? 0), $actor);
            Response::ok($res, 'Status kategori diperbarui.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function deleteCategory(int $id, array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        try {
            $this->payroll->deleteCategory($id, $actor);
            Response::ok(null, 'Kategori insentif/potongan dihapus.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function getSettings(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        Response::ok($this->payroll->getSettings());
    }

    public function saveSettings(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        try {
            $res = $this->payroll->saveSettings(Response::input(), $actor);
            Response::ok($res, 'Pengaturan sistem gaji, BPJS & Auto-Transfer berhasil disimpan.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function testProvider(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'finance']);
        $in = Response::input();
        try {
            $res = $this->payroll->testDisbursementProvider((string) ($in['provider'] ?? 'flip'));
            Response::ok($res, $res['message']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function disburseWebhook(): never
    {
        $provider = (string) ($_GET['provider'] ?? 'flip');
        $payload = Response::input();
        $headers = function_exists('getallheaders') ? (array) getallheaders() : [];
        try {
            $res = $this->payroll->handleDisbursementWebhook($provider, $payload, $headers);
            Response::ok($res, 'Callback disbursement payroll diterima.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 403);
        }
    }
}
