<?php
declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $router): void {
    // Multi-POP Management
    $router->authRoute('pops', fn (Container $c, array $actor) => $c->get('popCtrl')->listPops($actor));
    $router->authRoute('pop_save', fn (Container $c, array $actor) => $c->get('popCtrl')->savePop($actor));
    $router->authRoute('pop_delete', fn (Container $c, array $actor) => $c->get('popCtrl')->deletePop(Router::idParam(), $actor));

    // Dashboard
    $router->authRoute('dashboard', fn (Container $c, array $actor, ?int $popScope) => $c->get('dashCtrl')->overview($popScope, $c->get('auth')->canViewMoney($actor)));
    $router->authRoute('nav_badges', fn (Container $c, array $actor, ?int $popScope) => $c->get('dashCtrl')->navBadges($popScope));

    // Customers & Packages
    $router->authRoute('customers', fn (Container $c, array $actor, ?int $popScope) => $c->get('custCtrl')->listCustomers($popScope));
    $router->authRoute('customer_detail', fn (Container $c) => $c->get('custCtrl')->getCustomer((int) ($_GET['id'] ?? 0)));
    $router->authRoute('customer_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('custCtrl')->saveCustomer($actor, $popScope));
    $router->authRoute('customer_delete', fn (Container $c, array $actor) => $c->get('custCtrl')->deleteCustomer(Router::idParam(), $actor));
    $router->authRoute('customer_isolate', fn (Container $c, array $actor) => $c->get('custCtrl')->isolate(Router::idParam(), $actor));
    $router->authRoute('customer_activate', fn (Container $c, array $actor) => $c->get('custCtrl')->activate(Router::idParam(), $actor));
    $router->authRoute('customer_suspend', fn (Container $c, array $actor) => $c->get('custCtrl')->suspendCustomer(Router::idParam(), $actor));
    $router->authRoute('customer_terminate', fn (Container $c, array $actor) => $c->get('custCtrl')->terminateCustomer(Router::idParam(), $actor));
    $router->authRoute('customer_replace_ont', fn (Container $c, array $actor, ?int $popScope) => $c->get('custCtrl')->replaceCustomerOnt($actor, $popScope));
    $router->authRoute('customer_set_free', fn (Container $c, array $actor) => $c->get('custCtrl')->setFreeStatus(Router::idParam(), $actor));

    $router->authRoute('packages', fn (Container $c) => $c->get('custCtrl')->listPackages());
    $router->authRoute('package_save', fn (Container $c, array $actor) => $c->get('custCtrl')->savePackage($actor));
    $router->authRoute('package_sync_network', fn (Container $c, array $actor, ?int $popScope) => $c->get('custCtrl')->syncPackageNetwork($actor, $popScope));
    $router->authRoute('package_delete', fn (Container $c, array $actor) => $c->get('custCtrl')->deletePackage(Router::idParam(), $actor));

    // Customer Online / Offline Monitor (PPPoE & Hotspot/Member)
    $router->authRoute('customer_monitor', fn (Container $c, array $actor, ?int $popScope) => $c->get('custCtrl')->customerMonitor($popScope));
    $router->authRoute('customer_monitor_detail', fn (Container $c) => $c->get('custCtrl')->customerMonitorDetail());
    $router->authRoute('customer_monitor_kick', fn (Container $c, array $actor) => $c->get('custCtrl')->customerMonitorKick($actor));
    $router->authRoute('customer_monitor_connect', fn (Container $c, array $actor) => $c->get('custCtrl')->customerMonitorConnect($actor));
    $router->authRoute('customer_monitor_isolate', fn (Container $c, array $actor) => $c->get('custCtrl')->customerMonitorIsolate($actor));
    $router->authRoute('customer_monitor_activate', fn (Container $c, array $actor) => $c->get('custCtrl')->customerMonitorActivate($actor));
    $router->authRoute('customer_monitor_suspend', fn (Container $c, array $actor) => $c->get('custCtrl')->customerMonitorSuspend($actor));
    $router->authRoute('customer_monitor_reset_mac', fn (Container $c, array $actor) => $c->get('custCtrl')->customerMonitorResetMac($actor));
    $router->authRoute('customer_monitor_update', fn (Container $c, array $actor) => $c->get('custCtrl')->customerMonitorUpdateService($actor));
    $router->authRoute('customer_monitor_cleanup_stale', fn (Container $c, array $actor) => $c->get('custCtrl')->customerMonitorCleanupStale($actor));
    $router->authRoute('customer_monitor_batch', fn (Container $c, array $actor) => $c->get('custCtrl')->customerMonitorBatch($actor));
};
