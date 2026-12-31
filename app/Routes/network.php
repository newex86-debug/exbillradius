<?php
declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $router): void {
    // MikroTik NOC Live Monitor, Session Control & FTTH ODP Map
    $router->authRoute('noc', fn (Container $c, array $actor, ?int $popScope) => $c->get('netCtrl')->nocOverview($popScope));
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

    // Tickets & NOC SLA
    $router->authRoute('tickets', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->listTickets($popScope));
    $router->authRoute('ticket_create', fn (Container $c, array $actor) => $c->get('opsCtrl')->createTicket($actor));
    $router->authRoute('ticket_update', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->updateTicket($actor, $popScope));
    $router->authRoute('ticket_ont_pickup', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->completeOntPickupTicket($actor, $popScope));
};
