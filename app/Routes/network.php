<?php
declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $router): void {
    // Network, MikroTik NOC & FTTH ODP Map
    $router->authRoute('noc', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->nocOverview($popScope));
    $router->authRoute('routers_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->routersOverview($popScope));
    $router->authRoute('router_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->saveRouter($actor, $popScope));
    $router->authRoute('router_delete', fn (Container $c, array $actor) => $c->get('netCtrl')->deleteRouter(Router::idParam(), $actor));
    $router->authRoute('router_test', fn (Container $c, array $actor) => $c->get('netCtrl')->testRouter(Router::idParam(), $actor));
    $router->authRoute('router_test_all', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->testAllRouters($actor, $popScope));
    $router->authRoute('router_backup_sync', fn (Container $c, array $actor) => $c->get('netCtrl')->syncBackupSecrets(Router::idParam(), $actor));
    $router->authRoute('router_toggle_local_failover', fn (Container $c, array $actor) => $c->get('netCtrl')->toggleLocalFailover(Router::idParam(), $actor));
    $router->authRoute('router_toggle_auto_failover', fn (Container $c, array $actor) => $c->get('netCtrl')->toggleAutoFailover(Router::idParam(), $actor));
    $router->authRoute('router_script', fn (Container $c) => $c->get('netCtrl')->routerIntegrationScript(Router::idParam()));
    $router->authRoute('router_resources', fn (Container $c) => $c->get('netCtrl')->routerResources());
    $router->authRoute('session_kick', fn (Container $c, array $actor) => $c->get('netCtrl')->kickSession(Router::idParam(), $actor));
    $router->authRoute('session_reconnect', fn (Container $c, array $actor) => $c->get('netCtrl')->reconnectSession(Router::idParam(), $actor));
    $router->authRoute('odps', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->listOdps($popScope));
    $router->authRoute('odp_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->odpOverview($popScope));
    $router->authRoute('odp_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->saveOdp($actor, $popScope));
    $router->authRoute('odp_delete', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->deleteOdp(Router::idParam(), $actor, $popScope));
    $router->authRoute('odp_port_assign', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->assignOdpPort($actor, $popScope));
    $router->authRoute('odp_port_release', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->releaseOdpPort($actor, $popScope));
    $router->authRoute('radar_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->radarOverview($popScope));
    $router->authRoute('radar_coord_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->saveRadarCoordinate($actor, $popScope));

    // Remote ONT via IP (Probe, MikroTik Ping/DST-NAT Tunnel & Reverse Proxy)
    $router->authRoute('remote_ont_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->remoteOntOverview($popScope));
    $router->authRoute('remote_ont_resolve_ip', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->remoteOntResolveIp($popScope));
    $router->authRoute('remote_ont_probe', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->remoteOntProbe($actor, $popScope));
    $router->authRoute('remote_ont_ping', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->remoteOntPing($actor, $popScope));
    $router->authRoute('remote_ont_tunnel_create', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->remoteOntTunnelCreate($actor, $popScope));
    $router->authRoute('remote_ont_tunnel_close', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->remoteOntTunnelClose($actor, $popScope));
    $router->authRoute('remote_ont_save_target', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->remoteOntSaveTarget($actor, $popScope));
    $router->authRoute('remote_ont_proxy_session', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->remoteOntProxySession($actor, $popScope));

    // Full FreeRADIUS & NAS Server (Multi-POP Scoped)
    $router->authRoute('radius_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('radCtrl')->overview($popScope));
    $router->authRoute('radius_config_save', fn (Container $c, array $actor) => $c->get('radCtrl')->saveConfig($actor));
    $router->authRoute('radius_sync_all', fn (Container $c, array $actor, ?int $popScope) => $c->get('radCtrl')->syncAll($actor, $popScope));
    $router->authRoute('radius_nas_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('radCtrl')->saveNas($actor, $popScope));
    $router->authRoute('radius_nas_test', fn (Container $c, array $actor) => $c->get('radCtrl')->testNas(Router::idParam(), $actor));
    $router->authRoute('radius_pop_lock', fn (Container $c, array $actor) => $c->get('radCtrl')->setPopLock($actor));
    $router->authRoute('radius_nas_delete', fn (Container $c, array $actor) => $c->get('radCtrl')->deleteNas(Router::idParam(), $actor));
    $router->authRoute('radius_coa_disconnect', fn (Container $c, array $actor) => $c->get('radCtrl')->coaDisconnect($actor));
    $router->authRoute('radius_coa_rate', fn (Container $c, array $actor) => $c->get('radCtrl')->coaRateChange($actor));
    $router->authRoute('radius_attr_save', fn (Container $c, array $actor) => $c->get('radCtrl')->saveGroupAttribute($actor));
    $router->authRoute('radius_attr_delete', fn (Container $c, array $actor) => $c->get('radCtrl')->deleteGroupAttribute(Router::idParam(), $actor));
    $router->authRoute('radius_export_sql', fn (Container $c) => $c->get('radCtrl')->exportSql());

    // Tickets & NOC SLA
    $router->authRoute('tickets', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->listTickets($popScope));
    $router->authRoute('ticket_create', fn (Container $c, array $actor) => $c->get('opsCtrl')->createTicket($actor));
    $router->authRoute('ticket_update', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->updateTicket($actor, $popScope));
    $router->authRoute('ticket_ont_pickup', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->completeOntPickupTicket($actor, $popScope));
};
