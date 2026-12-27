<?php
/**
 * VizBill ISP Pro — Modular RESTful JSON API Entrypoint
 */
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
    Response::error($e->getMessage(), 500);
}
