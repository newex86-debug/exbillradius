<?php
/**
 * EXRadius — Live Payment Gateway Webhook Receiver
 * Endpoints:
 *   POST /webhook.php?provider=tripay
 *   POST /webhook.php?provider=midtrans
 *   POST /webhook.php?provider=xendit
 *   POST /webhook.php?provider=duitku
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
    $raw = (string) file_get_contents('php://input');
    $payload = json_decode($raw, true);
    if (!is_array($payload)) {
        $payload = $_POST;
    }

    $headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
    foreach (['HTTP_X_CALLBACK_SIGNATURE' => 'X-Callback-Signature', 'HTTP_X_CALLBACK_TOKEN' => 'X-Callback-Token'] as $srvKey => $hdrName) {
        if (!empty($_SERVER[$srvKey])) {
            $headers[$hdrName] = (string) $_SERVER[$srvKey];
        }
    }

    $result = $pg->processWebhook($provider, $payload, $headers, false, $raw);

    Response::json([
        'success' => $result['ok'],
        'message' => $result['message'],
        'data'    => $result['data'] ?? null,
    ], $result['http_status'] ?? 200);
} catch (\Throwable $e) {
    Response::json(['success' => false, 'message' => $e->getMessage()], 500);
}
