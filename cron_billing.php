<?php
/**
 * VizBill — Automated Multi-Tenant Smart Billing Cycle, Voucher Expiry & SaaS Cron Runner
 * Usage:
 *   php c:\xampp\htdocs\billing\cron_billing.php
 *   php c:\xampp\htdocs\billing\cron_billing.php --dry-run
 *   php c:\xampp\htdocs\billing\cron_billing.php --period=2026-12
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

require_once __DIR__ . '/app/Core/Bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Schema;
use App\Core\TenantContext;
use App\Services\BillingService;
use App\Services\NotificationService;
use App\Services\SaasService;
use App\Services\SmartBillingCycleService;
use App\Services\VoucherMonitorService;

$dryRun = in_array('--dry-run', $argv ?? [], true);
$period = date('Y-m');
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--period=')) {
        $period = substr($arg, 9);
    }
}

$lockFile = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'exradius_cron_billing.lock';
$lockFp = @fopen($lockFile, 'c+');
if ($lockFp && !@flock($lockFp, LOCK_EX | LOCK_NB)) {
    echo "Skipped: previous cron_billing process still running.\n";
    exit(0);
}

$db = Database::getInstance();
$auth = new Auth($db);
$notif = new NotificationService($db);
$billing = new BillingService($db, $notif, $auth);
$cycle = new SmartBillingCycleService($db, $billing, $notif, $auth);

$cronActor = ['id' => 1, 'full_name' => 'VizBill Cron Scheduler', 'role' => 'superadmin'];
$res = $cycle->runDailyCycle($period, $cronActor, $dryRun, null, 'cron');

$vouchCleaned = 0;
if (!$dryRun) {
    try {
        $vm = new VoucherMonitorService($db, $auth);
        $vRes = $vm->cleanupExpiredSessions($cronActor);
        $vouchCleaned = (int) ($vRes['cleaned_count'] ?? 0);
    } catch (\Throwable $e) {
        echo "[VOUCHER_CLEANUP_ERR] {$e->getMessage()}\n";
    }
}

$saasSummary = 'skipped';
if (!$dryRun) {
    try {
        $saasSvc = new SaasService();
        $sRes = $saasSvc->runBillingCycleAutomation();
        $saasSummary = "{$sRes['invoices_generated']} inv, {$sRes['late_fees_applied']} denda, {$sRes['tenants_suspended']} auto-suspend";
    } catch (\Throwable $e) {
        $saasSummary = 'err: ' . $e->getMessage();
    }
}

// Multi-tenant isolated databases: execute billing cycle, expired voucher cleanup & online quota enforcement
$tenantStats = ['tenants_run' => 0, 'isolated' => 0, 'vouchers_expired' => 0, 'online_trimmed' => 0];
if (!$dryRun) {
    try {
        $cfg = require __DIR__ . '/config/config.php';
        $landlord = TenantContext::landlordDb($cfg['db']);
        Schema::ensureLandlordTables($landlord, $cfg['db']);
        $tenants = $landlord->query(
            "SELECT t.*, p.max_routers, p.max_pppoe, p.max_vouchers, p.max_online_users, p.max_storage_accounts
             FROM saas_tenants t
             LEFT JOIN saas_plans p ON p.id = t.plan_id
             WHERE t.status IN ('active', 'trial')"
        );
        foreach ($tenants as $t) {
            $slug = (string) ($t['slug'] ?? '');
            if ($slug === '' || $slug === 'default') continue;
            try {
                $tDbCfg = TenantContext::buildTenantDbConfig($cfg['db'], $slug, $t);
                $tDb = Database::createIsolatedConnection($tDbCfg, false);
                $tAuth = new Auth($tDb);
                $tNotif = new NotificationService($tDb);
                $tBill = new BillingService($tDb, $tNotif, $tAuth);
                $tCyc = new SmartBillingCycleService($tDb, $tBill, $tNotif, $tAuth);
                $tRes = $tCyc->runDailyCycle($period, $cronActor, false, null, 'cron');
                $tVm = new VoucherMonitorService($tDb, $tAuth);
                $tVRes = $tVm->cleanupExpiredSessions($cronActor);
                $qRes = $saasSvc->enforceTenantOnlineQuota($t);
                $tenantStats['tenants_run']++;
                $tenantStats['isolated'] += (int) ($tRes['customers_isolated'] ?? 0);
                $tenantStats['vouchers_expired'] += (int) ($tVRes['cleaned_count'] ?? 0);
                $tenantStats['online_trimmed'] += (int) ($qRes['disconnected'] ?? 0);
            } catch (\Throwable $te) {
                echo "[TENANT:{$slug}] ERR: {$te->getMessage()}\n";
            }
        }
    } catch (\Throwable $e) {
        echo "[SAAS_TENANT_LOOP_ERR] {$e->getMessage()}\n";
    }
}

echo "======================================================\n";
echo " VizBill Smart Billing Cycle — " . ($dryRun ? 'DRY-RUN SIMULATION' : 'LIVE EXECUTION') . "\n";
echo "======================================================\n";
echo "Run Code           : {$res['run_code']}\n";
echo "Period             : {$res['period']}\n";
echo "Invoices Generated : {$res['invoices_generated']}\n";
echo "Auto-Paid Deposit  : {$res['auto_paid_deposit']}\n";
echo "WA Reminders Sent  : {$res['reminders_sent']}\n";
echo "Late Fees Applied  : {$res['late_fees_applied']}\n";
echo "Customers Isolated : {$res['customers_isolated']}\n";
echo "Skipped (VIP/P2P)  : {$res['skipped_promise_vip']}\n";
echo "Auto-Suspended     : {$res['customers_suspended']}\n";
echo "Vouchers Expired   : {$vouchCleaned}\n";
echo "SaaS Cycle         : {$saasSummary}\n";
echo "Tenant DBs Synced  : {$tenantStats['tenants_run']} (isolir={$tenantStats['isolated']}, vch={$tenantStats['vouchers_expired']}, online_cap={$tenantStats['online_trimmed']})\n";
echo "------------------------------------------------------\n";
foreach ($res['details'] ?? [] as $d) {
    echo "[{$d['stage']}] {$d['msg']}\n";
}
echo "DONE at " . date('Y-m-d H:i:s') . "\n";
