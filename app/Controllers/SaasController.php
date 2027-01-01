<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;
use App\Core\TenantContext;
use App\Services\SaasService;

class SaasController
{
    private Database $db;
    private Auth $auth;
    private SaasService $saas;

    public function __construct(Database $db, Auth $auth, SaasService $saas)
    {
        $this->db = $db;
        $this->auth = $auth;
        $this->saas = $saas;
    }

    private function requireLandlordOwner(array $actor): void
    {
        $this->auth->requireRole($actor, ['superadmin']);
        $ctx = TenantContext::current();
        if (empty($ctx['is_landlord'])) {
            Response::error('Akses ditolak: Hanya Admin Owner Platform SaaS yang dapat mengelola semua penyewa.', 403);
        }
    }

    public function publicPlans(): never
    {
        Response::ok([
            'plans' => $this->saas->listPlans(true),
        ]);
    }

    public function submitRegistration(): never
    {
        $ipKey = \App\Core\RateLimiter::clientIp();
        $retry = \App\Core\RateLimiter::retryAfter('saas_registration_submit', $ipKey, 6, 900);
        if ($retry > 0) {
            Response::error("Terlalu banyak pengajuan dari jaringan Anda. Coba lagi dalam {$retry} detik.", 429);
        }
        try {
            $res = $this->saas->submitRegistrationRequest(Response::input(), $ipKey);
            \App\Core\RateLimiter::hit('saas_registration_submit', $ipKey, 900);
            Response::ok($res, "Pengajuan {$res['reg_code']} berhasil dikirim dan menunggu persetujuan Admin Owner.");
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error(Response::safeExceptionMessage($e), 400);
        }
    }

    public function registrationStatus(): never
    {
        $ipKey = \App\Core\RateLimiter::clientIp();
        $retry = \App\Core\RateLimiter::retryAfter('saas_registration_status', $ipKey, 45, 300);
        if ($retry > 0) {
            Response::error("Terlalu banyak pemeriksaan status. Coba lagi dalam {$retry} detik.", 429);
        }
        try {
            $in = array_merge($_GET, Response::input());
            $res = $this->saas->checkRegistrationStatus($in);
            \App\Core\RateLimiter::hit('saas_registration_status', $ipKey, 300);
            Response::ok($res);
        } catch (\InvalidArgumentException $e) {
            \App\Core\RateLimiter::hit('saas_registration_status', $ipKey, 300);
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error(Response::safeExceptionMessage($e), 400);
        }
    }

    public function publicRegister(): never
    {
        $ipKey = \App\Core\RateLimiter::clientIp();
        $retry = \App\Core\RateLimiter::retryAfter('saas_public_register', $ipKey, 5, 900);
        if ($retry > 0) {
            Response::error("Terlalu banyak percobaan aktivasi dari jaringan Anda. Coba lagi dalam {$retry} detik.", 429);
        }
        try {
            $raw = Response::input();
            $allowed = ['approval_token', 'plan_id', 'company_name', 'slug', 'owner_name', 'phone', 'email', 'billing_cycle', 'admin_username', 'admin_password'];
            $in = [];
            foreach ($allowed as $key) {
                if (array_key_exists($key, $raw)) {
                    $in[$key] = $raw[$key];
                }
            }
            $in['id'] = 0;
            $in['status'] = 'trial';
            $res = $this->saas->completeApprovedRegistration($in);
            \App\Core\RateLimiter::hit('saas_public_register', $ipKey, 900);
            Response::ok($res, "Workspace '{$res['slug']}' berhasil diaktifkan! Siap digunakan.");
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error(Response::safeExceptionMessage($e), 400);
        }
    }

    public function approveRegistration(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $in = Response::input();
            $id = (int) ($in['id'] ?? 0);
            $res = $this->saas->approveRegistration($id, $in, (string) ($actor['full_name'] ?? 'Admin Owner'));
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_REG_APPROVE', "Menyetujui pengajuan pendaftaran {$res['reg_code']} ({$res['company_name']})", 'saas_registrations', $id);
            Response::ok($res, $res['message']);
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function rejectRegistration(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $in = Response::input();
            $id = (int) ($in['id'] ?? 0);
            $res = $this->saas->rejectRegistration($id, (string) ($in['reason'] ?? ''), (string) ($actor['full_name'] ?? 'Admin Owner'));
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_REG_REJECT', "Menolak pengajuan pendaftaran {$res['reg_code']}", 'saas_registrations', $id);
            Response::ok($res, $res['message']);
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function deleteRegistration(int $id, array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $this->saas->deleteRegistration($id);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_REG_DELETE', "Menghapus antrean pendaftaran #{$id}", 'saas_registrations', $id);
            Response::ok(['id' => $id], 'Data pengajuan pendaftaran dihapus.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function overview(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        Response::ok($this->saas->getOverview());
    }

    public function saveTenant(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $res = $this->saas->saveTenant(Response::input());
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_TENANT_SAVE', "Simpan penyewa SaaS {$res['slug']}");
            Response::ok($res, 'Penyewa SaaS & database terisolasi berhasil disimpan.');
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function setTenantStatus(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $in = Response::input();
            $id = (int) ($in['id'] ?? 0);
            $act = (string) ($in['status_action'] ?? 'activate');
            $days = (int) ($in['days'] ?? 30);
            $res = $this->saas->setTenantStatus($id, $act, $days);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_TENANT_STATUS', $res['message'], 'saas_tenant', $id);
            Response::ok($res, $res['message']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function deleteTenant(int $id, array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $this->saas->deleteTenant($id);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_TENANT_DELETE', "Menghapus tenant SaaS #{$id}", 'saas_tenant', $id);
            Response::ok(null, 'Penyewa SaaS berhasil dihapus.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function savePlan(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $res = $this->saas->savePlan(Response::input());
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_PLAN_SAVE', "Update paket sewa SaaS #{$res['id']}");
            Response::ok($res, 'Paket sewa SaaS berhasil disimpan.');
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function deletePlan(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $in = Response::input();
            $id = (int) ($in['id'] ?? 0);
            $this->saas->deletePlan($id);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_PLAN_DELETE', "Menghapus paket sewa SaaS #{$id}", 'saas_plan', $id);
            Response::ok(null, 'Paket sewa SaaS berhasil dihapus.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function createInvoice(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $res = $this->saas->createInvoice(Response::input());
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_INVOICE_CREATE', "Terbitkan tagihan sewa SaaS {$res['invoice_no']}");
            Response::ok($res, "Tagihan sewa {$res['invoice_no']} berhasil dibuat.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function payInvoice(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $in = Response::input();
            $id = (int) ($in['id'] ?? 0);
            $res = $this->saas->markInvoicePaid($id, trim((string) ($in['payment_method'] ?? 'Transfer Bank')), trim((string) ($in['payment_ref'] ?? '')));
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_INVOICE_PAY', $res['message'] ?? "Pelunasan tagihan SaaS #{$id}");
            Response::ok($res, $res['message'] ?? 'Tagihan SaaS dilunasi.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function cancelInvoice(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        $in = Response::input();
        $id = (int) ($in['id'] ?? 0);
        $this->saas->cancelInvoice($id);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_INVOICE_CANCEL', "Membatalkan tagihan SaaS #{$id}");
        Response::ok(null, 'Tagihan sewa SaaS dibatalkan.');
    }

    public function rejectInvoice(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $in = Response::input();
            $id = (int) ($in['id'] ?? 0);
            $res = $this->saas->rejectManualTransfer($id, (string) ($in['reason'] ?? ''));
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_INVOICE_REJECT', "Menolak konfirmasi transfer tagihan SaaS #{$id}");
            Response::ok($res, 'Konfirmasi transfer ditolak. Tenant diminta mengirim ulang konfirmasi.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function infraGuide(int $id, array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            Response::ok($this->saas->generateInfraGuide($id));
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function saveCalculatorConfig(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        $saved = $this->saas->saveCalculatorConfig(Response::input());
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_CALC_SAVE', 'Menyimpan konfigurasi kalkulator modal & margin SaaS');
        Response::ok($saved, 'Konfigurasi modal & simulasi margin berhasil disimpan.');
    }

    public function saveDomainConfig(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $saved = $this->saas->saveDomainConfig(Response::input());
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_DOMAIN_SAVE', 'Menyimpan pengaturan Domain & Auto-Subdomain SaaS');
            Response::ok($saved, 'Pengaturan Domain & Auto-Subdomain berhasil disimpan.');
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function testDomainConnection(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $res = $this->saas->testDomainConnection(Response::input());
            Response::ok($res, $res['message'] ?? 'Tes koneksi domain selesai.');
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function syncTenantDns(int $id, array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $res = $this->saas->syncTenantDns($id);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_TENANT_DNS_SYNC', "Sinkronisasi DNS subdomain tenant #{$id}", 'saas_tenant', $id);
            $msg = ($res['dns_status'] ?? '') === 'failed'
                ? ('Gagal sync DNS: ' . ($res['dns_error'] ?? 'Unknown error'))
                : ("Subdomain '{$res['fqdn']}' berhasil disinkronkan ({$res['dns_status']}).");
            Response::ok($res, $msg);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function financeOverview(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        Response::ok($this->saas->getFinanceOverview([
            'period'    => $_GET['period'] ?? date('Y-m'),
            'year'      => $_GET['year'] ?? date('Y'),
            'direction' => $_GET['direction'] ?? 'all',
            'category'  => $_GET['category'] ?? 'all',
            'q'         => $_GET['q'] ?? '',
        ]));
    }

    public function addFinanceEntry(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $res = $this->saas->addFinanceEntry(Response::input(), $actor);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_FINANCE_ADD', "Catat mutasi keuangan SaaS {$res['entry_no']} (Rp " . number_format((float) ($res['amount'] ?? 0), 0, ',', '.') . ')');
            Response::ok($res, "Transaksi keuangan SaaS {$res['entry_no']} berhasil dicatat.");
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function voidFinanceEntry(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $in = Response::input();
            $id = (int) ($in['id'] ?? ($_GET['id'] ?? 0));
            $res = $this->saas->voidFinanceEntry($id, $actor);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_FINANCE_VOID', "Batalkan catatan kas SaaS {$res['entry_no']}", 'saas_finance_entries', $id);
            Response::ok($res, "Catatan {$res['entry_no']} dibatalkan.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function exportFinanceCsv(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        $d = $this->saas->getFinanceOverview([
            'period'    => $_GET['period'] ?? date('Y-m'),
            'year'      => $_GET['year'] ?? date('Y'),
            'direction' => $_GET['direction'] ?? 'all',
            'category'  => $_GET['category'] ?? 'all',
            'q'         => $_GET['q'] ?? '',
        ]);
        $rows = array_map(static function (array $r): array {
            $amt = (float) ($r['amount'] ?? 0);
            $isIn = ($r['direction'] ?? 'in') === 'in';
            return [
                $r['tx_date'] ?? '',
                $r['entry_no'] ?? '',
                $r['category'] ?? '',
                $r['title'] ?? '',
                $r['method'] ?? '',
                $r['reference_no'] ?? '',
                $isIn ? $amt : 0,
                !$isIn ? $amt : 0,
                (float) ($r['running_balance'] ?? 0),
                $r['created_by'] ?? '',
            ];
        }, $d['ledger'] ?? []);
        Response::csv(
            'vizbill_keuangan_sewa_saas_' . date('Ymd') . '.csv',
            ['Tanggal', 'No. Entri', 'Kategori', 'Uraian Transaksi', 'Metode', 'Referensi', 'Masuk (Rp)', 'Keluar (Rp)', 'Saldo Berjalan (Rp)', 'Petugas'],
            $rows
        );
    }

    public function subscriptionStatus(): never
    {
        Response::ok($this->saas->getTenantSubscriptionStatus($this->db));
    }

    public function tenantPlanChange(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        try {
            $res = $this->saas->requestTenantPlanChange($this->db, Response::input());
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_TENANT_PLAN_CHANGE', $res['message'] ?? 'Permintaan ubah paket SaaS');
            Response::ok($res, $res['message'] ?? 'Permintaan perubahan paket diproses.');
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function tenantPgCreate(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        try {
            $in = Response::input();
            $invId = (int) ($in['invoice_id'] ?? 0);
            $ch = (string) ($in['channel'] ?? 'QRIS');
            $res = $this->saas->createTenantPgTransaction($invId, $ch);
            Response::ok($res, 'Kode pembayaran Payment Gateway siap.');
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function tenantPgConfirm(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        try {
            $in = Response::input();
            $invId = (int) ($in['invoice_id'] ?? 0);
            $res = $this->saas->confirmTenantPgSandboxPayment($invId);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_TENANT_PG_PAID', $res['message'] ?? "Pelunasan PG SaaS #{$invId}");
            Response::ok($res, $res['message'] ?? 'Pembayaran Payment Gateway berhasil & paket aktif!');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function tenantManualTransfer(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        try {
            $in = Response::input();
            $invId = (int) ($in['invoice_id'] ?? 0);
            $res = $this->saas->submitTenantManualTransfer($invId, $in);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_TENANT_MANUAL_TRF', $res['message'] ?? "Konfirmasi transfer #{$invId}");
            Response::ok($res, $res['message'] ?? 'Konfirmasi transfer berhasil dikirim.');
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function saveBillingCycleConfig(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $res = $this->saas->saveBillingCycleConfig(Response::input());
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_BILLING_CYCLE_SAVE', "Perbarui siklus penagihan SaaS (mode {$res['billing_mode']}, JT +{$res['due_days_after_issue']} hr, grace {$res['grace_period_days']} hr)");
            Response::ok($res, 'Pengaturan siklus penagihan ke penyewa berhasil disimpan.');
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function runBillingCycleAutomation(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $res = $this->saas->runBillingCycleAutomation();
            $msg = "Siklus Tagih Selesai: {$res['invoices_generated']} invoice terbit, {$res['late_fees_applied']} denda, {$res['tenants_suspended']} auto-suspend.";
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_BILLING_CYCLE_RUN', $msg);
            Response::ok($res, $msg);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function savePaymentGatewayConfig(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $res = $this->saas->savePaymentGatewayConfig(Response::input());
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'SAAS_PG_CONFIG_SAVE', "Perbarui Payment Gateway SaaS (" . strtoupper((string) $res['pg_provider']) . " / {$res['pg_mode']})");
            Response::ok($res, 'Pengaturan Payment Gateway & metode pembayaran penyewa berhasil disimpan.');
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function testPaymentGatewayConfig(array $actor): never
    {
        $this->requireLandlordOwner($actor);
        try {
            $res = $this->saas->testPaymentGatewayConfig(Response::input());
            Response::ok($res, $res['message'] ?? 'Diagnostik Payment Gateway selesai.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function pgWebhook(): never
    {
        try {
            $provider = trim((string) ($_GET['provider'] ?? ''));
            $rawBody = (string) file_get_contents('php://input');
            $headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
            $res = $this->saas->handleSaasPgWebhook($provider, $rawBody, $headers);
            Response::ok($res, $res['message'] ?? 'Webhook SaaS berhasil diproses.');
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\RuntimeException $e) {
            $code = (int) $e->getCode();
            Response::error($e->getMessage(), $code >= 400 && $code < 500 ? $code : 400);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }
}
