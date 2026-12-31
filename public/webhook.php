<?php
/**
 * VizBill — Live Payment Gateway Webhook Receiver
 * Endpoints:
 *   POST /billing/webhook.php?provider=tripay
 *   POST /billing/webhook.php?provider=midtrans
 *   POST /billing/webhook.php?provider=xendit
 *   POST /billing/webhook.php?provider=duitku
 */
require_once file_exists(__DIR__ . '/app/Core/Bootstrap.php')
    ? __DIR__ . '/app/Core/Bootstrap.php'
    : __DIR__ . '/../app/Core/Bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;
use App\Services\BillingService;
use App\Services\NotificationService;
use App\Services\PaymentGatewayService;
use App\Services\ResellerService;

try {
    $db = Database::getInstance();
    $auth = new Auth($db);
    $notifier = new NotificationService($db);
    $billing = new BillingService($db, $notifier, $auth);
    $resellerSvc = new ResellerService($db, $auth, $billing);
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
