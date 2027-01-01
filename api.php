<?php
/**
 * VizBill ISP Pro — Modular RESTful JSON API Entrypoint
 */
@ini_set('display_errors', '0');
require_once __DIR__ . '/app/Core/Bootstrap.php';

use App\Core\Container;
use App\Core\Response;
use App\Core\Router;

try {
    $container = Container::bootDefault();
    $router = new Router();

    foreach (['public', 'crm', 'billing', 'network', 'operations', 'booking', 'saas'] as $group) {
        $loader = require __DIR__ . "/app/Routes/{$group}.php";
        $loader($router);
    }

    $action = trim((string) ($_GET['action'] ?? ''));
    $router->dispatch($action, $container);
} catch (\Throwable $e) {
    $logDir = __DIR__ . '/storage/logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
    }
    $logLine = '[' . date('Y-m-d H:i:s') . '] ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n";
    @file_put_contents($logDir . '/api_error.log', $logLine, FILE_APPEND | LOCK_EX);
    Response::error(Response::safeExceptionMessage($e), 500);
}
