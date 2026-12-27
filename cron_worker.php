<?php
/**
 * VizBill — Database-Backed Background Job Worker (CLI)
 *
 * Usage:
 *   php cron_worker.php --once
 *   php cron_worker.php --limit=50
 *   php cron_worker.php --daemon --sleep=3
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

require_once __DIR__ . '/app/Core/Bootstrap.php';

use App\Core\Container;

$daemon = in_array('--daemon', $argv ?? [], true);
$once = in_array('--once', $argv ?? [], true) || !$daemon;
$limit = 25;
$sleepSec = 3;
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        $limit = max(1, min(200, (int) substr($arg, 8)));
    } elseif (str_starts_with($arg, '--sleep=')) {
        $sleepSec = max(1, min(60, (int) substr($arg, 8)));
    }
}

$container = Container::bootDefault();
$queue = $container->get('queue');

if ($once) {
    $res = $queue->processBatch($limit);
    echo "[Worker] processed={$res['processed']} completed={$res['completed']} retrying={$res['retrying']} failed={$res['failed']}\n";
    exit(0);
}

echo "[Worker] Daemon started (sleep={$sleepSec}s, batch={$limit})\n";
while (true) {
    try {
        $res = $queue->processBatch($limit);
        if ($res['processed'] > 0) {
            echo '[' . date('Y-m-d H:i:s') . "] processed={$res['processed']} completed={$res['completed']} retrying={$res['retrying']} failed={$res['failed']}\n";
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] ERROR: ' . $e->getMessage() . "\n");
    }
    sleep($sleepSec);
}
