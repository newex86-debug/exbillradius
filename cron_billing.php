<?php
/**
 * VizBill — Automated Daily Smart Billing Cycle Cron Runner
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
use App\Services\BillingService;
use App\Services\MikroTikService;
use App\Services\NotificationService;
use App\Services\RadiusService;
use App\Services\SmartBillingCycleService;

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
$mt = new MikroTikService($db);
$notif = new NotificationService($db);
$radius = new RadiusService($db);
$billing = new BillingService($db, $mt, $notif, $auth, $radius);
$cycle = new SmartBillingCycleService($db, $billing, $notif, $radius, $auth);

$cronActor = ['id' => 1, 'full_name' => 'VizBill Cron Scheduler', 'role' => 'superadmin'];
$res = $cycle->runDailyCycle($period, $cronActor, $dryRun, null, 'cron');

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
echo "------------------------------------------------------\n";
foreach ($res['details'] ?? [] as $d) {
    echo "[{$d['stage']}] {$d['msg']}\n";
}
echo "DONE at " . date('Y-m-d H:i:s') . "\n";
