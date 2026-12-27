<?php
declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $router): void {
    // Booking, Installation & Activation (PSB Pipeline)
    $router->authRoute('bookings', fn (Container $c, array $actor, ?int $popScope) => $c->get('bookCtrl')->listBookings($popScope));
    $router->authRoute('booking_detail', fn (Container $c) => $c->get('bookCtrl')->detail((int) ($_GET['id'] ?? 0)));
    $router->authRoute('booking_odp_ports', fn (Container $c) => $c->get('bookCtrl')->odpPorts());
    $router->authRoute('booking_technicians', fn (Container $c, array $actor, ?int $popScope) => $c->get('bookCtrl')->technicians($popScope));
    $router->authRoute('booking_create', fn (Container $c, array $actor, ?int $popScope) => $c->get('bookCtrl')->create($actor, $popScope));
    $router->authRoute('booking_schedule', fn (Container $c, array $actor) => $c->get('bookCtrl')->schedule($actor));
    $router->authRoute('booking_install_start', fn (Container $c, array $actor) => $c->get('bookCtrl')->startInstall($actor));
    $router->authRoute('booking_install_complete', fn (Container $c, array $actor) => $c->get('bookCtrl')->completeInstall($actor));
    $router->authRoute('booking_billing_preview', fn (Container $c) => $c->get('bookCtrl')->billingPreview());
    $router->authRoute('booking_suggest_creds', fn (Container $c) => $c->get('bookCtrl')->suggestCreds());
    $router->authRoute('booking_check_creds', fn (Container $c) => $c->get('bookCtrl')->checkCreds());
    $router->authRoute('booking_activate', fn (Container $c, array $actor) => $c->get('bookCtrl')->activate($actor));
    $router->authRoute('booking_cancel', fn (Container $c, array $actor) => $c->get('bookCtrl')->cancel($actor));
    $router->authRoute('booking_reopen', fn (Container $c, array $actor) => $c->get('bookCtrl')->reopen($actor));
};
