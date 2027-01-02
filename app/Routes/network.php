<?php
declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $router): void {
    // EXRadius Core, NAS & Smart Script Generator
    $router->authRoute('radius_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('radCtrl')->overview($popScope));
    $router->authRoute('radius_config_save', fn (Container $c, array $actor) => $c->get('radCtrl')->saveConfig($actor));
    $router->authRoute('radius_sync_all', fn (Container $c, array $actor, ?int $popScope) => $c->get('radCtrl')->syncAll($actor, $popScope));
    $router->authRoute('radius_apply_nas', fn (Container $c, array $actor, ?int $popScope) => $c->get('radCtrl')->applyNas($actor, $popScope));
    $router->authRoute('radius_nas_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('radCtrl')->saveNas($actor, $popScope));
    $router->authRoute('radius_nas_delete', fn (Container $c, array $actor) => $c->get('radCtrl')->deleteNas(Router::idParam(), $actor));
    $router->authRoute('radius_nas_test', fn (Container $c, array $actor) => $c->get('radCtrl')->testNas(Router::idParam(), $actor));
    $router->authRoute('radius_nas_test_all', fn (Container $c, array $actor, ?int $popScope) => $c->get('radCtrl')->testAllNas($actor, $popScope));
    $router->authRoute('radius_script_preview', fn (Container $c) => $c->get('radCtrl')->scriptPreview());
    $router->authRoute('radius_script_download', fn (Container $c) => $c->get('radCtrl')->scriptDownload());
    $router->authRoute('radius_regenerate_secret', fn (Container $c, array $actor) => $c->get('radCtrl')->regenerateSecret($actor));
    $router->authRoute('radius_online', fn (Container $c, array $actor, ?int $popScope) => $c->get('radCtrl')->onlineUsers($popScope));
    $router->authRoute('radius_coa_disconnect', fn (Container $c, array $actor) => $c->get('radCtrl')->coaDisconnect($actor));
    $router->authRoute('radius_logs', fn (Container $c, array $actor, ?int $popScope) => $c->get('radCtrl')->authLogs($popScope));
    $router->authRoute('radius_logs_delete', fn (Container $c, array $actor) => $c->get('radCtrl')->deleteAuthLogs($actor));
    $router->authRoute('radius_logs_export_csv', fn (Container $c, array $actor, ?int $popScope) => $c->get('radCtrl')->exportAuthLogsCsv($popScope));

    // Data Router MikroTik & Failover
    $router->authRoute('routers_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->routersOverview($popScope));
    $router->authRoute('router_resources', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->routerResources($popScope));
    $router->authRoute('router_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->saveRouter($actor, $popScope));
    $router->authRoute('router_delete', fn (Container $c, array $actor) => $c->get('netCtrl')->deleteRouter(Router::idParam(), $actor));
    $router->authRoute('router_test', fn (Container $c, array $actor) => $c->get('netCtrl')->testRouter(Router::idParam(), $actor));
    $router->authRoute('router_test_all', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->testAllRouters($actor, $popScope));
    $router->authRoute('router_backup_sync', fn (Container $c, array $actor) => $c->get('netCtrl')->syncBackupSecrets(Router::idParam(), $actor));
    $router->authRoute('router_toggle_local_failover', fn (Container $c, array $actor) => $c->get('netCtrl')->toggleLocalFailover(Router::idParam(), $actor));
    $router->authRoute('router_toggle_auto_failover', fn (Container $c, array $actor) => $c->get('netCtrl')->toggleAutoFailover(Router::idParam(), $actor));

    // Remote OLT Multi-Brand (Hioso, Hisfocus, VSOL, HSGQ, ZTE, C-Data, Global)
    $router->authRoute('olt_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->oltsOverview($popScope));
    $router->authRoute('olt_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->oltSave($actor, $popScope));
    $router->authRoute('olt_delete', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->oltDelete(Router::idParam(), $actor, $popScope));
    $router->authRoute('olt_test', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->oltTest(Router::idParam(), $actor, $popScope));
    $router->authRoute('olt_detail', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->oltDetail($popScope));
    $router->authRoute('olt_nat_script', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->oltNatScript($popScope));
    $router->authRoute('olt_exec_cli', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->oltExecCli($actor, $popScope));
    $router->authRoute('olt_onu_reboot', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->oltOnuReboot($actor, $popScope));
    $router->authRoute('olt_onu_update_customer', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->oltOnuUpdateCustomer($actor, $popScope));
    $router->authRoute('olt_sync_optical', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->oltSyncOptical($actor, $popScope));
    $router->authRoute('olt_provision_script', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->oltProvisionScript($popScope));

    // FTTH ODP Map, Radar Tikor & Tickets
    $router->authRoute('odps', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->listOdps($popScope));
    $router->authRoute('odp_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->odpOverview($popScope));
    $router->authRoute('odp_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->saveOdp($actor, $popScope));
    $router->authRoute('odp_delete', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->deleteOdp(Router::idParam(), $actor, $popScope));
    $router->authRoute('odp_port_assign', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->assignOdpPort($actor, $popScope));
    $router->authRoute('odp_port_release', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->releaseOdpPort($actor, $popScope));
    $router->authRoute('radar_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->radarOverview($popScope));
    $router->authRoute('radar_coord_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->saveRadarCoordinate($actor, $popScope));
    $router->authRoute('ftth_map_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->ftthMapOverview($popScope));
    $router->authRoute('ftth_map_coord_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->saveFtthMapNodeCoord($actor, $popScope));
    $router->authRoute('ftth_map_link_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->saveFtthMapLink($actor, $popScope));

    // Tickets & NOC SLA
    $router->authRoute('tickets', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->listTickets($popScope));
    $router->authRoute('ticket_create', fn (Container $c, array $actor) => $c->get('opsCtrl')->createTicket($actor));
    $router->authRoute('ticket_update', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->updateTicket($actor, $popScope));
    $router->authRoute('ticket_ont_pickup', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->completeOntPickupTicket($actor, $popScope));
};
