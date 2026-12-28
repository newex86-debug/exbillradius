<?php
/**
 * VizBill — Live Payment Gateway Webhook Receiver
 * Endpoints:
 *   POST /billing/webhook.php?provider=tripay
 *   POST /billing/webhook.php?provider=midtrans
 *   POST /billing/webhook.php?provider=xendit
 *   POST /billing/webhook.php?provider=duitku
 */
require_once __DIR__ . '/../app/Core/Bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;
use App\Services\BillingService;
use App\Services\MikroTikService;
use App\Services\NotificationService;
use App\Services\PaymentGatewayService;
use App\Services\RadiusService;
use App\Services\ResellerService;

try {
    $db = Database::getInstance();
    $auth = new Auth($db);
    $mikrotik = new MikroTikService($db);
    $notifier = new NotificationService($db);
    $radius = new RadiusService($db);
    $billing = new BillingService($db, $mikrotik, $notifier, $auth, $radius);
    $resellerSvc = new ResellerService($db, $auth, $billing, $radius);
    $pg = new PaymentGatewayService($db, $billing, $auth, $resellerSvc);

    $provider = strtolower(trim((string) ($_GET['provider'] ?? 'tripay')));
    $raw = file_get_contents('php://input');
    $payload = json_decode((string) $raw, true);
    if (!is_array($payload)) {
        $payload = $_POST;
    }

    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $result = $pg->processWebhook($provider, $payload, $headers, false);

    Response::json([
        'success' => $result['ok'],
        'message' => $result['message'],
        'data'    => $result['data'] ?? null,
    ], $result['http_status'] ?? 200);
} catch (\Throwable $e) {
    Response::json(['success' => false, 'message' => $e->getMessage()], 500);
}
