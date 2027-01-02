<?php
namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\TenantContext;

/**
 * EXRadius Multi-Provider Indonesian Payment Gateway Engine
 * Supports: Tripay, Midtrans, Xendit, Duitku
 * - Real HTTP API calls in Production mode + Authentic Sandbox/Simulator mode
 * - Cryptographic Webhook Signature Verification (HMAC-SHA256, SHA-512, X-Callback-Token, MD5)
 * - Automatic Invoice Settlement + Auto Un-Isolir + EXRadius CoA + WhatsApp Receipt
 */
class PaymentGatewayService
{
    private Database $db;
    private BillingService $billing;
    private Auth $auth;
    private ?ResellerService $reseller;

    public function __construct(Database $db, BillingService $billing, Auth $auth, ?ResellerService $reseller = null)
    {
        $this->db = $db;
        $this->billing = $billing;
        $this->auth = $auth;
        $this->reseller = $reseller;
    }

    public function setResellerService(ResellerService $reseller): void
    {
        $this->reseller = $reseller;
    }

    public function getSettings(): array
    {
        $rows = $this->db->query('SELECT setting_key, setting_value FROM settings');
        $map = [];
        foreach ($rows as $r) {
            $map[$r['setting_key']] = $r['setting_value'];
        }
        return $map;
    }

    public function listChannels(bool $onlyActive = false): array
    {
        $sql = 'SELECT * FROM payment_gateway_channels' . ($onlyActive ? ' WHERE is_active = 1' : '') . ' ORDER BY sort_order ASC, id ASC';
        return $this->db->query($sql);
    }

    public function calculateFee(array $channel, float $amount, ?string $defaultBearer = null): array
    {
        $flat = (float) ($channel['fee_flat'] ?? 0);
        $pct = (float) ($channel['fee_percent'] ?? 0);
        $fee = round($flat + ($amount * ($pct / 100)));
        $chBearer = strtolower(trim((string) ($channel['fee_bearer'] ?? 'inherit')));
        $def = in_array(strtolower((string) $defaultBearer), ['customer', 'merchant'], true) ? strtolower((string) $defaultBearer) : 'customer';
        $bearer = ($chBearer === '' || $chBearer === 'inherit')
            ? $def
            : (in_array($chBearer, ['customer', 'merchant'], true) ? $chBearer : $def);
        $totalPay = $bearer === 'customer' ? ($amount + $fee) : $amount;

        return [
            'fee_amount' => $fee,
            'fee_bearer' => $bearer,
            'total_pay' => $totalPay,
        ];
    }

    private static function isPlaceholderCredential(string $val): bool
    {
        $v = trim($val);
        if ($v === '') {
            return true;
        }
        $lower = strtolower($v);
        return str_starts_with($lower, 'dev-nxb')
            || str_starts_with($lower, 'dev-exr')
            || str_starts_with($lower, 'nxb-private-secret')
            || str_contains($lower, 'nexabill')
            || str_contains($lower, 'demo-key');
    }

    public function createTransaction(int $invoiceId, string $channelCode, ?string $providerOverride = null): array
    {
        $inv = $this->db->queryOne(
            'SELECT i.*, c.full_name, c.email, c.phone, c.customer_code, p.name AS package_name
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id
             LEFT JOIN packages p ON p.id = i.package_id
             WHERE i.id = :id',
            [':id' => $invoiceId]
        );
        if (!$inv) {
            throw new \RuntimeException('Invoice tidak ditemukan.');
        }
        if ($inv['status'] === 'paid') {
            throw new \RuntimeException('Invoice ini sudah berstatus LUNAS.');
        }

        $channel = $this->db->queryOne(
            'SELECT * FROM payment_gateway_channels WHERE code = :c AND is_active = 1',
            [':c' => strtoupper(trim($channelCode))]
        );
        if (!$channel) {
            throw new \RuntimeException("Channel pembayaran {$channelCode} tidak ditemukan atau sedang nonaktif.");
        }

        $st = $this->getSettings();
        $provider = strtolower($providerOverride ?: ($st['pg_active_provider'] ?? 'tripay'));
        $mode = strtolower($st['pg_mode'] ?? 'sandbox');
        $expiryHours = max(1, (int) ($st['pg_expiry_hours'] ?? 24));

        $amount = max(0, round((float) $inv['total_amount'] - (float) ($inv['paid_amount'] ?? 0), 2));
        if ($amount <= 0) {
            throw new \RuntimeException('Sisa tagihan invoice ini sudah Rp 0 (Lunas).');
        }
        $feeCalc = $this->calculateFee($channel, $amount, $st['pg_fee_bearer'] ?? 'customer');
        $fee = $feeCalc['fee_amount'];
        $totalPay = $feeCalc['total_pay'];

        $reference = 'NXPG-' . date('YmdHis') . '-' . strtoupper(substr(md5($inv['invoice_no'] . microtime(true)), 0, 5));
        $merchantRef = $inv['invoice_no'];
        $expiredTs = time() + ($expiryHours * 3600);
        $expiredAt = date('Y-m-d H:i:s', $expiredTs);

        $payCode = $this->generatePayCode($channel['code'], (int) $inv['customer_id']);
        $qrString = $channel['code'] === 'QRIS'
            ? $this->generateQrisPayload($reference, $totalPay, $st['isp_name'] ?? 'EXRADIUS ISP')
            : null;
        $checkoutUrl = "pay.php?ref={$reference}";

        // Attempt live provider API call when mode === 'production'
        if ($mode === 'production') {
            $live = $this->callLiveProviderApi($provider, $st, $inv, $channel, $merchantRef, $totalPay, $expiredTs, $expiryHours, $reference);
            if (!$live['ok']) {
                throw new \RuntimeException((string) ($live['error'] ?? ('Gagal membuat transaksi pada API Production ' . strtoupper($provider))));
            }
            $reference = $live['reference'] ?: $reference;
            $payCode = $live['pay_code'] ?: $payCode;
            $qrString = $live['qr_string'] ?: $qrString;
            $checkoutUrl = $live['checkout_url'] ?: "pay.php?ref={$reference}";
        }

        $txId = $this->db->insert('payment_gateway_transactions', [
            'reference' => $reference,
            'merchant_ref' => $merchantRef,
            'invoice_id' => $invoiceId,
            'customer_id' => $inv['customer_id'],
            'tx_purpose' => 'invoice',
            'reseller_id' => null,
            'topup_request_id' => null,
            'provider' => $provider,
            'channel_code' => $channel['code'],
            'channel_name' => $channel['name'],
            'amount' => $amount,
            'fee_amount' => $fee,
            'total_pay' => $totalPay,
            'pay_code' => $payCode,
            'qr_string' => $qrString,
            'checkout_url' => $checkoutUrl,
            'status' => 'PENDING',
            'expired_at' => $expiredAt,
            'paid_at' => null,
            'callback_payload' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->getTransactionByReference($reference);
    }

    public function createResellerTopupTransaction(int $resellerId, float $amount, string $channelCode, ?string $providerOverride = null): array
    {
        $agent = $this->db->queryOne('SELECT * FROM resellers WHERE id = :id', [':id' => $resellerId]);
        if (!$agent || $agent['status'] !== 'active') {
            throw new \RuntimeException('Akun mitra tidak ditemukan atau sedang nonaktif.');
        }
        $amount = round($amount, 2);
        if ($amount < 10000 || $amount > 100000000) {
            throw new \InvalidArgumentException('Nominal top-up otomatis harus antara Rp 10.000 hingga Rp 100.000.000.');
        }
        $minFirst = (float) ($agent['min_first_topup'] ?? 0);
        if ($minFirst > 0 && (float) ($agent['balance'] ?? 0) <= 0) {
            $hasTopup = $this->db->queryOne(
                "SELECT id FROM reseller_transactions WHERE reseller_id = :id AND tx_type = 'topup' AND status = 'completed' LIMIT 1",
                [':id' => $resellerId]
            );
            if (!$hasTopup && $amount + 0.01 < $minFirst) {
                throw new \InvalidArgumentException('Top-up pertama akun ini wajib minimal Rp ' . number_format($minFirst, 0, ',', '.') . '.');
            }
        }

        $channel = $this->db->queryOne(
            'SELECT * FROM payment_gateway_channels WHERE code = :c AND is_active = 1',
            [':c' => strtoupper(trim($channelCode))]
        );
        if (!$channel) {
            throw new \RuntimeException("Channel pembayaran {$channelCode} tidak ditemukan atau sedang nonaktif.");
        }

        $st = $this->getSettings();
        $provider = strtolower($providerOverride ?: ($st['pg_active_provider'] ?? 'tripay'));
        $mode = strtolower($st['pg_mode'] ?? 'sandbox');
        $expiryHours = max(1, (int) ($st['pg_expiry_hours'] ?? 24));

        $feeCalc = $this->calculateFee($channel, $amount, $st['pg_fee_bearer'] ?? 'customer');
        $fee = $feeCalc['fee_amount'];
        $totalPay = $feeCalc['total_pay'];

        $ym = date('Ym');
        $reqSeq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM reseller_topup_requests')['m'] ?? 0)) + 1;
        $merchantRef = "TOPPG/{$ym}/" . str_pad((string) $reqSeq, 4, '0', STR_PAD_LEFT);
        $reference = 'VBTOP-' . date('YmdHis') . '-' . strtoupper(substr(md5($agent['code'] . microtime(true)), 0, 5));
        $expiredTs = time() + ($expiryHours * 3600);
        $expiredAt = date('Y-m-d H:i:s', $expiredTs);

        $payCode = $this->generatePayCode($channel['code'], $resellerId + 9000);
        $qrString = $channel['code'] === 'QRIS'
            ? $this->generateQrisPayload($reference, $totalPay, $st['isp_name'] ?? 'EXRADIUS')
            : null;
        $checkoutUrl = "pay.php?ref={$reference}";

        if ($mode === 'production') {
            $pseudoInv = [
                'full_name' => $agent['name'] . ' (' . $agent['owner_name'] . ')',
                'email' => $agent['email'] ?: 'mitra@ex-radius.com',
                'phone' => $agent['phone'],
                'package_name' => "Top-up Saldo Deposit ({$agent['code']})",
            ];
            $live = $this->callLiveProviderApi($provider, $st, $pseudoInv, $channel, $merchantRef, $totalPay, $expiredTs, $expiryHours, $reference);
            if (!$live['ok']) {
                throw new \RuntimeException((string) ($live['error'] ?? ('Gagal membuat transaksi top-up pada API Production ' . strtoupper($provider))));
            }
            $reference = $live['reference'] ?: $reference;
            $payCode = $live['pay_code'] ?: $payCode;
            $qrString = $live['qr_string'] ?: $qrString;
            $checkoutUrl = $live['checkout_url'] ?: "pay.php?ref={$reference}";
        }

        $now = date('Y-m-d H:i:s');
        $topupReqId = $this->db->insert('reseller_topup_requests', [
            'request_no' => $merchantRef,
            'reseller_id' => $resellerId,
            'amount' => $amount,
            'bank_channel' => strtoupper($provider) . ' — ' . $channel['name'],
            'sender_name' => $agent['owner_name'],
            'transfer_note' => "Otomatis PG Ref: {$reference}",
            'status' => 'pending',
            'created_at' => $now,
        ]);

        $this->db->insert('payment_gateway_transactions', [
            'reference' => $reference,
            'merchant_ref' => $merchantRef,
            'invoice_id' => 0,
            'customer_id' => 0,
            'tx_purpose' => 'reseller_topup',
            'reseller_id' => $resellerId,
            'topup_request_id' => $topupReqId,
            'provider' => $provider,
            'channel_code' => $channel['code'],
            'channel_name' => $channel['name'],
            'amount' => $amount,
            'fee_amount' => $fee,
            'total_pay' => $totalPay,
            'pay_code' => $payCode,
            'qr_string' => $qrString,
            'checkout_url' => $checkoutUrl,
            'status' => 'PENDING',
            'expired_at' => $expiredAt,
            'paid_at' => null,
            'callback_payload' => null,
            'created_at' => $now,
        ]);

        return $this->getTransactionByReference($reference);
    }

    public function getTransactionByReference(string $reference): ?array
    {
        $tx = $this->db->queryOne(
            'SELECT t.*, i.invoice_no, i.billing_period, i.due_date, i.status AS invoice_status,
                    c.full_name, c.customer_code, c.phone, c.area, c.status AS customer_status,
                    p.name AS package_name,
                    r.code AS reseller_code, r.name AS reseller_name, r.owner_name AS reseller_owner, r.phone AS reseller_phone
             FROM payment_gateway_transactions t
             LEFT JOIN invoices i ON i.id = t.invoice_id AND t.invoice_id > 0
             LEFT JOIN customers c ON c.id = t.customer_id AND t.customer_id > 0
             LEFT JOIN packages p ON p.id = i.package_id
             LEFT JOIN resellers r ON r.id = t.reseller_id
             WHERE t.reference = :ref LIMIT 1',
            [':ref' => $reference]
        );
        if (!$tx) {
            return null;
        }
        $isResellerTopup = (($tx['tx_purpose'] ?? 'invoice') === 'reseller_topup') || ((int) ($tx['reseller_id'] ?? 0) > 0 && (int) ($tx['invoice_id'] ?? 0) === 0);
        $tx['is_reseller_topup'] = $isResellerTopup;
        if ($isResellerTopup) {
            $tx['full_name'] = $tx['reseller_name'] ?: 'Mitra Reseller';
            $tx['customer_code'] = $tx['reseller_code'] ?: '-';
            $tx['phone'] = $tx['reseller_phone'] ?: '';
            $tx['invoice_no'] = $tx['merchant_ref'];
            $tx['package_name'] = 'Top-up Saldo Deposit Mitra (' . ($tx['reseller_code'] ?: '-') . ')';
        }
        $tx['instructions'] = $this->buildInstructions($tx['channel_code'], $tx['channel_name'], (string) $tx['pay_code'], (float) $tx['total_pay']);
        return $tx;
    }

    /**
     * Process incoming webhook callback from Tripay / Midtrans / Xendit / Duitku OR Admin/Portal Sandbox Simulation
     */
    public function processWebhook(string $provider, array $payload, array $headers = [], bool $isSimulation = false, ?string $rawBody = null): array
    {
        $provider = strtolower(trim($provider ?: 'tripay'));
        $st = $this->getSettings();
        $rawLogBody = ($rawBody !== null && $rawBody !== '') ? $rawBody : (string) json_encode($payload, JSON_UNESCAPED_UNICODE);

        // Extract reference & status per provider format (do NOT default missing status to PAID on live webhook!)
        $reference = trim((string) ($payload['reference'] ?? $payload['order_id'] ?? $payload['external_id'] ?? $payload['merchantOrderId'] ?? $payload['id'] ?? ''));
        $merchantRef = trim((string) ($payload['merchant_ref'] ?? $payload['order_id'] ?? $payload['external_id'] ?? $payload['merchantOrderId'] ?? ''));
        $statusRaw = strtoupper(trim((string) ($payload['status'] ?? $payload['transaction_status'] ?? $payload['resultCode'] ?? ($isSimulation ? 'PAID' : ''))));
        $fraudStatus = strtolower(trim((string) ($payload['fraud_status'] ?? '')));

        // Signature Verification
        $sigValid = true;
        if (!$isSimulation) {
            $sigValid = $this->verifyProviderSignature($provider, $payload, $headers, $st, $rawLogBody);
        }

        if (!$sigValid) {
            $this->db->insert('payment_webhook_logs', [
                'provider' => $provider,
                'reference' => $reference ?: $merchantRef,
                'event' => 'signature.INVALID',
                'signature_valid' => 0,
                'http_status' => 403,
                'payload' => $rawLogBody,
                'response' => json_encode(['success' => false, 'message' => 'Invalid Webhook Signature']),
                'received_at' => date('Y-m-d H:i:s'),
            ]);
            return ['ok' => false, 'http_status' => 403, 'message' => 'Invalid Webhook Signature'];
        }

        $tx = $reference !== ''
            ? $this->db->queryOne('SELECT * FROM payment_gateway_transactions WHERE reference = :ref LIMIT 1', [':ref' => $reference])
            : null;
        if (!$tx && ($merchantRef !== '' || $reference !== '')) {
            $lookupMref = $merchantRef !== '' ? $merchantRef : $reference;
            $tx = $this->db->queryOne(
                "SELECT * FROM payment_gateway_transactions WHERE merchant_ref = :mref ORDER BY CASE WHEN status = 'PENDING' THEN 0 ELSE 1 END, id DESC LIMIT 1",
                [':mref' => $lookupMref]
            );
        }
        if (!$tx) {
            $this->db->insert('payment_webhook_logs', [
                'provider' => $provider,
                'reference' => $reference ?: $merchantRef,
                'event' => 'transaction.NOT_FOUND',
                'signature_valid' => 1,
                'http_status' => 404,
                'payload' => $rawLogBody,
                'response' => json_encode(['success' => false, 'message' => 'Transaction not found']),
                'received_at' => date('Y-m-d H:i:s'),
            ]);
            return ['ok' => false, 'http_status' => 404, 'message' => "Transaksi {$reference} tidak ditemukan."];
        }

        $isPaid = in_array($statusRaw, ['PAID', 'SETTLEMENT', 'SETTLED', 'COMPLETED', 'SUCCEEDED', '00', 'SUCCESS'], true)
            || ($statusRaw === 'CAPTURE' && ($fraudStatus === '' || $fraudStatus === 'accept'));
        $isExpired = in_array($statusRaw, ['EXPIRED', 'EXPIRE', 'CANCEL', 'CANCELLED', 'FAILED', 'FAILURE', 'DENY', '01'], true)
            || ($statusRaw === 'CAPTURE' && $fraudStatus === 'deny');

        // Protect against callback underpayment spoofing when provider sends settled amount
        if (!$isSimulation && $isPaid) {
            $cbAmt = $payload['total_amount'] ?? $payload['gross_amount'] ?? $payload['paid_amount'] ?? $payload['amount'] ?? null;
            if ($cbAmt !== null && is_numeric($cbAmt) && (float) $cbAmt > 0) {
                $expectedMin = min((float) $tx['amount'], (float) $tx['total_pay']);
                if ((float) $cbAmt + 1.0 < $expectedMin) {
                    $this->db->insert('payment_webhook_logs', [
                        'provider' => $provider,
                        'reference' => $tx['reference'],
                        'event' => 'amount.MISMATCH',
                        'signature_valid' => 1,
                        'http_status' => 422,
                        'payload' => $rawLogBody,
                        'response' => json_encode(['success' => false, 'message' => 'Callback amount less than expected']),
                        'received_at' => date('Y-m-d H:i:s'),
                    ]);
                    return ['ok' => false, 'http_status' => 422, 'message' => 'Nominal pembayaran webhook lebih kecil dari nominal tagihan.'];
                }
            }
        }

        $now = date('Y-m-d H:i:s');
        $settlementInfo = null;
        $isResellerTopup = (($tx['tx_purpose'] ?? 'invoice') === 'reseller_topup') || ((int) ($tx['reseller_id'] ?? 0) > 0 && (int) ($tx['invoice_id'] ?? 0) === 0);

        if ($isPaid && $tx['status'] === 'EXPIRED') {
            return ['ok' => false, 'http_status' => 410, 'message' => "Transaksi {$tx['reference']} sudah kedaluwarsa (Expired). Buat link bayar baru."];
        }
        if ($isPaid && $tx['status'] !== 'PAID') {
            $this->db->update('payment_gateway_transactions', [
                'status' => 'PAID',
                'paid_at' => $now,
                'callback_payload' => $rawLogBody,
            ], 'id = :id', [':id' => $tx['id']]);

            if ($isResellerTopup) {
                $rSvc = $this->reseller ?? new ResellerService($this->db, $this->auth, $this->billing);
                $settlementInfo = $rSvc->topupOrAdjust(
                    (int) $tx['reseller_id'],
                    (float) $tx['amount'],
                    'topup',
                    strtoupper($provider) . ' — ' . $tx['channel_name'],
                    "Auto Top-up Payment Gateway Ref: {$tx['reference']}" . ($isSimulation ? ' (Sandbox)' : ' (Webhook)'),
                    ['id' => 0, 'full_name' => 'Auto Payment Gateway'],
                    (string) $tx['reference']
                );
                if (!empty($tx['topup_request_id'])) {
                    $this->db->update('reseller_topup_requests', [
                        'status' => 'approved',
                        'reviewed_by' => 'Payment Gateway Auto' . ($isSimulation ? ' (Sandbox)' : ''),
                        'reviewed_at' => $now,
                    ], 'id = :id', [':id' => (int) $tx['topup_request_id']]);
                }
            } else {
                // Settle Invoice via BillingService (automatically runs Auto Un-Isolir + EXRadius + MikroTik + WA!)
                $inv = $this->db->queryOne('SELECT status FROM invoices WHERE id = :id', [':id' => $tx['invoice_id']]);
                if ($inv && $inv['status'] !== 'paid') {
                    $settlementInfo = $this->billing->payInvoice(
                        (int) $tx['invoice_id'],
                        $tx['channel_name'],
                        strtoupper($provider) . ' Payment Gateway' . ($isSimulation ? ' (Sandbox)' : ' (Webhook)'),
                        'Auto Payment Gateway',
                        "Auto-settle via {$provider} Ref: {$tx['reference']}",
                        null
                    );
                }
            }
        } elseif ($isExpired && $tx['status'] === 'PENDING') {
            $this->db->update('payment_gateway_transactions', [
                'status' => 'EXPIRED',
                'callback_payload' => $rawLogBody,
            ], 'id = :id', [':id' => $tx['id']]);
            if ($isResellerTopup && !empty($tx['topup_request_id'])) {
                $this->db->update('reseller_topup_requests', [
                    'status' => 'rejected',
                    'reviewed_by' => 'Payment Gateway Expired',
                    'reviewed_at' => $now,
                ], 'id = :id', [':id' => (int) $tx['topup_request_id']]);
            }
        }

        $respPayload = [
            'success' => true,
            'reference' => $tx['reference'],
            'tx_purpose' => $isResellerTopup ? 'reseller_topup' : 'invoice',
            'status' => $isPaid ? 'PAID' : ($isExpired ? 'EXPIRED' : $tx['status']),
            'auto_reactivated' => $settlementInfo['auto_reactivated'] ?? false,
            'balance_after' => $settlementInfo['balance_after'] ?? null,
        ];

        $this->db->insert('payment_webhook_logs', [
            'provider' => $provider,
            'reference' => $tx['reference'],
            'event' => ($isResellerTopup ? 'reseller_topup.' : 'payment_status.') . $respPayload['status'] . ($isSimulation ? ' (SIM)' : ''),
            'signature_valid' => 1,
            'http_status' => 200,
            'payload' => $rawLogBody,
            'response' => json_encode($respPayload),
            'received_at' => $now,
        ]);

        $msg = 'Webhook diproses.';
        if ($isPaid) {
            if ($isResellerTopup) {
                $balTxt = isset($settlementInfo['balance_after']) ? ' • Saldo kini Rp ' . number_format((float) $settlementInfo['balance_after'], 0, ',', '.') : '';
                $msg = 'Top-up Deposit Otomatis BERHASIL! +Rp ' . number_format((float) $tx['amount'], 0, ',', '.') . $balTxt;
            } else {
                $msg = 'Webhook PAID terverifikasi! Invoice ' . $tx['merchant_ref'] . ' LUNAS' . (!empty($settlementInfo['auto_reactivated']) ? ' + Layanan Otomatis Aktif (Auto Un-Isolir & EXRadius)!' : '.');
            }
        }

        return [
            'ok' => true,
            'http_status' => 200,
            'data' => $respPayload,
            'message' => $msg,
        ];
    }

    public function expireStaleTransactions(): int
    {
        $now = date('Y-m-d H:i:s');
        $stale = $this->db->query(
            "SELECT id, tx_purpose, reseller_id, topup_request_id
             FROM payment_gateway_transactions
             WHERE status = 'PENDING' AND expired_at IS NOT NULL AND expired_at != '' AND expired_at < :now",
            [':now' => $now]
        );
        if (!$stale) {
            return 0;
        }
        $cnt = $this->db->execute(
            "UPDATE payment_gateway_transactions
             SET status = 'EXPIRED'
             WHERE status = 'PENDING' AND expired_at IS NOT NULL AND expired_at != '' AND expired_at < :now",
            [':now' => $now]
        );
        foreach ($stale as $row) {
            if (!empty($row['topup_request_id'])) {
                $this->db->update('reseller_topup_requests', [
                    'status' => 'rejected',
                    'reviewed_by' => 'Payment Gateway Expired',
                    'reviewed_at' => $now,
                ], "id = :id AND status = 'pending'", [':id' => (int) $row['topup_request_id']]);
            }
        }
        return $cnt;
    }

    public function getOverview(?int $popScope = null): array
    {
        $this->expireStaleTransactions();
        $st = $this->getSettings();
        $channels = $this->listChannels(false);
        $popFilter = $popScope ? ' AND COALESCE(c.pop_id, r.pop_id, 1) = CAST(:pid AS SIGNED)' : '';
        $popArg = $popScope ? [':pid' => $popScope] : [];

        $transactions = $this->db->query(
            "SELECT t.*,
                    COALESCE(c.full_name, r.name, 'Pelanggan') AS full_name,
                    COALESCE(c.customer_code, r.code, '-') AS customer_code,
                    COALESCE(c.phone, r.phone, '') AS phone,
                    COALESCE(i.billing_period, 'TOP-UP') AS billing_period
             FROM payment_gateway_transactions t
             LEFT JOIN customers c ON c.id = t.customer_id AND t.customer_id > 0
             LEFT JOIN invoices i ON i.id = t.invoice_id AND t.invoice_id > 0
             LEFT JOIN resellers r ON r.id = t.reseller_id
             WHERE 1=1{$popFilter}
             ORDER BY t.id DESC LIMIT 100",
            $popArg
        );
        $webhooks = $this->db->query('SELECT * FROM payment_webhook_logs ORDER BY id DESC LIMIT 60');

        $statsRow = $this->db->queryOne(
            "SELECT COUNT(*) AS total_tx,
                    SUM(CASE WHEN t.status = 'PAID' THEN 1 ELSE 0 END) AS paid_cnt,
                    SUM(CASE WHEN t.status = 'PENDING' THEN 1 ELSE 0 END) AS pending_cnt,
                    COALESCE(SUM(CASE WHEN t.status = 'PAID' THEN t.total_pay ELSE 0 END), 0) AS paid_volume,
                    COALESCE(SUM(CASE WHEN t.status = 'PENDING' THEN t.total_pay ELSE 0 END), 0) AS pending_volume
             FROM payment_gateway_transactions t
             LEFT JOIN customers c ON c.id = t.customer_id AND t.customer_id > 0
             LEFT JOIN resellers r ON r.id = t.reseller_id
             WHERE 1=1{$popFilter}",
            $popArg
        );

        $unpaidInvoices = $this->db->query(
            "SELECT i.id, i.invoice_no, i.billing_period, i.total_amount, i.paid_amount,
                    (i.total_amount - COALESCE(i.paid_amount, 0)) AS remaining_amount,
                    i.status, c.full_name, c.customer_code
             FROM invoices i JOIN customers c ON c.id = i.customer_id
             WHERE i.status IN ('overdue', 'unpaid', 'partial')" . ($popScope ? ' AND c.pop_id = :pid' : '') . "
             ORDER BY CASE WHEN i.status = 'overdue' THEN 0 WHEN i.status = 'partial' THEN 1 ELSE 2 END, i.id DESC LIMIT 40",
            $popArg
        );

        $baseUrl = app_base_url();
        $tenantQ = '';
        $ctx = TenantContext::current();
        if (empty($ctx['is_landlord']) && !empty($ctx['slug']) && !TenantContext::isSubdomainHost()) {
            $tenantQ = '&tenant=' . rawurlencode((string) $ctx['slug']);
        }
        $totalTx = (int) ($statsRow['total_tx'] ?? 0);
        $paidCnt = (int) ($statsRow['paid_cnt'] ?? 0);

        return [
            'stats' => [
                'active_provider' => strtoupper($st['pg_active_provider'] ?? 'tripay'),
                'mode' => strtoupper($st['pg_mode'] ?? 'sandbox'),
                'total_tx' => $totalTx,
                'paid_cnt' => $paidCnt,
                'pending_cnt' => (int) ($statsRow['pending_cnt'] ?? 0),
                'paid_volume' => round((float) ($statsRow['paid_volume'] ?? 0)),
                'pending_volume' => round((float) ($statsRow['pending_volume'] ?? 0)),
                'success_rate' => $totalTx > 0 ? round(($paidCnt / $totalTx) * 100, 1) : 100,
                'active_channels' => count(array_filter($channels, fn($c) => (int) $c['is_active'] === 1)),
            ],
            'config' => [
                'pg_active_provider' => $st['pg_active_provider'] ?? 'tripay',
                'pg_mode' => $st['pg_mode'] ?? 'sandbox',
                'pg_expiry_hours' => $st['pg_expiry_hours'] ?? '24',
                'pg_fee_bearer' => $st['pg_fee_bearer'] ?? 'customer',
                'pg_tripay_merchant_code' => $st['pg_tripay_merchant_code'] ?? '',
                'pg_tripay_api_key' => $st['pg_tripay_api_key'] ?? '',
                'pg_tripay_private_key' => $st['pg_tripay_private_key'] ?? '',
                'pg_midtrans_merchant_id' => $st['pg_midtrans_merchant_id'] ?? '',
                'pg_midtrans_client_key' => $st['pg_midtrans_client_key'] ?? '',
                'pg_midtrans_server_key' => $st['pg_midtrans_server_key'] ?? '',
                'pg_xendit_secret_key' => $st['pg_xendit_secret_key'] ?? '',
                'pg_xendit_callback_token' => $st['pg_xendit_callback_token'] ?? '',
                'pg_duitku_merchant_code' => $st['pg_duitku_merchant_code'] ?? '',
                'pg_duitku_api_key' => $st['pg_duitku_api_key'] ?? '',
            ],
            'webhook_urls' => [
                'tripay' => "{$baseUrl}/webhook.php?provider=tripay{$tenantQ}",
                'midtrans' => "{$baseUrl}/webhook.php?provider=midtrans{$tenantQ}",
                'xendit' => "{$baseUrl}/webhook.php?provider=xendit{$tenantQ}",
                'duitku' => "{$baseUrl}/webhook.php?provider=duitku{$tenantQ}",
            ],
            'channels' => $channels,
            'transactions' => $transactions,
            'webhooks' => $webhooks,
            'unpaid_invoices' => $unpaidInvoices,
        ];
    }

    private function verifyProviderSignature(string $provider, array $payload, array $headers, array $st, string $rawBody = ''): bool
    {
        $h = array_change_key_case($headers, CASE_LOWER);
        if (empty($h['x-callback-signature']) && !empty($_SERVER['HTTP_X_CALLBACK_SIGNATURE'])) {
            $h['x-callback-signature'] = (string) $_SERVER['HTTP_X_CALLBACK_SIGNATURE'];
        }
        if (empty($h['x-callback-token']) && !empty($_SERVER['HTTP_X_CALLBACK_TOKEN'])) {
            $h['x-callback-token'] = (string) $_SERVER['HTTP_X_CALLBACK_TOKEN'];
        }

        if ($provider === 'tripay') {
            $sig = strtolower(trim((string) ($h['x-callback-signature'] ?? '')));
            $msg = $rawBody !== '' ? $rawBody : (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
            $expected = strtolower(hash_hmac('sha256', $msg, (string) ($st['pg_tripay_private_key'] ?? '')));
            return $sig !== '' && hash_equals($expected, $sig);
        }
        if ($provider === 'midtrans') {
            $sig = strtolower(trim((string) ($payload['signature_key'] ?? '')));
            $expected = strtolower(hash('sha512', ($payload['order_id'] ?? '') . ($payload['status_code'] ?? '') . ($payload['gross_amount'] ?? '') . ($st['pg_midtrans_server_key'] ?? '')));
            return $sig !== '' && hash_equals($expected, $sig);
        }
        if ($provider === 'xendit') {
            $token = trim((string) ($h['x-callback-token'] ?? ''));
            $expected = trim((string) ($st['pg_xendit_callback_token'] ?? ''));
            return $expected !== '' && $token !== '' && hash_equals($expected, $token);
        }
        if ($provider === 'duitku') {
            $sig = strtolower(trim((string) ($payload['signature'] ?? '')));
            $expected = strtolower(md5(($st['pg_duitku_merchant_code'] ?? '') . ($payload['amount'] ?? '') . ($payload['merchantOrderId'] ?? '') . ($st['pg_duitku_api_key'] ?? '')));
            return $sig !== '' && hash_equals($expected, $sig);
        }
        return false;
    }

    public function testGatewayConfig(array $override = []): array
    {
        $st = array_merge($this->getSettings(), $override);
        $prov = strtolower(trim((string) ($st['pg_active_provider'] ?? 'tripay')));
        $mode = strtolower(trim((string) ($st['pg_mode'] ?? 'sandbox')));
        $issues = [];
        $usingDemo = false;

        if ($prov === 'tripay') {
            $mc = trim((string) ($st['pg_tripay_merchant_code'] ?? ''));
            $ak = trim((string) ($st['pg_tripay_api_key'] ?? ''));
            $pk = trim((string) ($st['pg_tripay_private_key'] ?? ''));
            if ($mc === '' || $ak === '' || $pk === '') $issues[] = 'Merchant Code, API Key, dan Private Key Tripay wajib diisi.';
            if (self::isPlaceholderCredential($ak) || self::isPlaceholderCredential($pk)) $usingDemo = true;
        } elseif ($prov === 'midtrans') {
            $mi = trim((string) ($st['pg_midtrans_merchant_id'] ?? ''));
            $ck = trim((string) ($st['pg_midtrans_client_key'] ?? ''));
            $sk = trim((string) ($st['pg_midtrans_server_key'] ?? ''));
            if ($mi === '' || $ck === '' || $sk === '') $issues[] = 'Merchant ID, Client Key, dan Server Key Midtrans wajib diisi.';
            if (self::isPlaceholderCredential($ck) || self::isPlaceholderCredential($sk)) $usingDemo = true;
        } elseif ($prov === 'xendit') {
            $sk = trim((string) ($st['pg_xendit_secret_key'] ?? ''));
            $ct = trim((string) ($st['pg_xendit_callback_token'] ?? ''));
            if ($sk === '' || $ct === '') $issues[] = 'Secret API Key dan Webhook Verification Token Xendit wajib diisi.';
            if (self::isPlaceholderCredential($sk) || self::isPlaceholderCredential($ct)) $usingDemo = true;
        } elseif ($prov === 'duitku') {
            $mc = trim((string) ($st['pg_duitku_merchant_code'] ?? ''));
            $ak = trim((string) ($st['pg_duitku_api_key'] ?? ''));
            if ($mc === '' || $ak === '') $issues[] = 'Merchant Code dan API Key Duitku wajib diisi.';
            if (self::isPlaceholderCredential($ak)) $usingDemo = true;
        } else {
            $issues[] = "Provider '{$prov}' tidak dikenali.";
        }

        if ($mode === 'production' && $usingDemo) {
            $issues[] = 'Mode Production aktif tetapi kredensial masih menggunakan nilai demo/bawaan.';
        }

        $activeChannels = count($this->listChannels(true));
        if ($activeChannels === 0) {
            $issues[] = 'Belum ada channel pembayaran aktif pada tab Channel & Biaya.';
        }

        $ok = empty($issues);
        $liveProbeMsg = '';
        if ($ok && !$usingDemo && function_exists('curl_init')) {
            if ($prov === 'tripay') {
                $ep = ($mode === 'production')
                    ? 'https://tripay.co.id/api/merchant/payment-channel'
                    : 'https://tripay.co.id/api-sandbox/merchant/payment-channel';
                $ch = curl_init($ep);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 6,
                    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . trim((string) ($st['pg_tripay_api_key'] ?? ''))],
                ]);
                $resp = curl_exec($ch);
                $err = curl_error($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                $j = json_decode((string) $resp, true);
                if ($resp !== false && $code >= 200 && $code < 300 && !empty($j['success'])) {
                    $liveProbeMsg = ' • Koneksi API Tripay LIVE terverifikasi (' . count((array) ($j['data'] ?? [])) . ' channel provider).';
                } else {
                    $ok = false;
                    $issues[] = 'Koneksi API Tripay gagal: ' . ($j['message'] ?? ($err ?: "HTTP {$code}"));
                }
            } elseif ($prov === 'xendit') {
                $sk = trim((string) ($st['pg_xendit_secret_key'] ?? ''));
                $ch = curl_init('https://api.xendit.co/balance');
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 6,
                    CURLOPT_HTTPHEADER => ['Authorization: Basic ' . base64_encode($sk . ':')],
                ]);
                $resp = curl_exec($ch);
                $err = curl_error($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                $j = json_decode((string) $resp, true);
                if ($resp !== false && $code >= 200 && $code < 300 && isset($j['balance'])) {
                    $liveProbeMsg = ' • Koneksi API Xendit LIVE terverifikasi (Saldo: Rp ' . number_format((float) $j['balance'], 0, ',', '.') . ').';
                } else {
                    $ok = false;
                    $issues[] = 'Koneksi API Xendit gagal: ' . ($j['message'] ?? ($err ?: "HTTP {$code}"));
                }
            }
        }

        $baseUrl = app_base_url();
        return [
            'ok' => $ok,
            'provider' => strtoupper($prov),
            'mode' => strtoupper($mode),
            'using_demo_keys' => $usingDemo,
            'active_channels' => $activeChannels,
            'webhook_url' => "{$baseUrl}/webhook.php?provider={$prov}",
            'issues' => $issues,
            'message' => $ok
                ? "Konfigurasi " . strtoupper($prov) . " (" . strtoupper($mode) . ") VALID — {$activeChannels} channel aktif siap melayani pembayaran.{$liveProbeMsg}"
                : implode(' ', $issues),
        ];
    }

    /**
     * Query real settlement status of a PENDING transaction directly from the provider API.
     */
    public function syncTransactionStatus(string $reference): array
    {
        $tx = $this->getTransactionByReference($reference);
        if (!$tx) {
            throw new \RuntimeException('Transaksi Payment Gateway tidak ditemukan.');
        }
        if ($tx['status'] === 'PAID') {
            return ['status' => 'PAID', 'message' => "Transaksi {$reference} sudah berstatus LUNAS.", 'tx' => $tx];
        }
        $st = $this->getSettings();
        $prov = strtolower((string) ($tx['provider'] ?? ($st['pg_active_provider'] ?? 'tripay')));
        $mode = strtolower((string) ($st['pg_mode'] ?? 'sandbox'));
        if ($mode !== 'production') {
            throw new \RuntimeException('Pengecekan status API provider hanya tersedia jika kredensial Live & mode Production aktif.');
        }
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('Ekstensi PHP cURL tidak tersedia di server.');
        }

        $remoteStatus = '';
        $rawPayload = [];
        if ($prov === 'tripay') {
            $ak = trim((string) ($st['pg_tripay_api_key'] ?? ''));
            if (self::isPlaceholderCredential($ak)) throw new \RuntimeException('API Key Tripay masih placeholder/kosong.');
            $ch = curl_init('https://tripay.co.id/api/transaction/detail?reference=' . rawurlencode($tx['reference']));
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $ak]]);
            $resp = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
            $j = json_decode((string) $resp, true);
            if (empty($j['success'])) throw new \RuntimeException('Tripay API: ' . ($j['message'] ?? ($err ?: 'Gagal cek detail transaksi.')));
            $rawPayload = (array) ($j['data'] ?? []);
            $remoteStatus = strtoupper((string) ($rawPayload['status'] ?? 'UNPAID'));
        } elseif ($prov === 'midtrans') {
            $sk = trim((string) ($st['pg_midtrans_server_key'] ?? ''));
            if (self::isPlaceholderCredential($sk)) throw new \RuntimeException('Server Key Midtrans masih placeholder/kosong.');
            $ch = curl_init('https://api.midtrans.com/v2/' . rawurlencode($tx['merchant_ref']) . '/status');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => ['Authorization: Basic ' . base64_encode($sk . ':')]]);
            $resp = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
            $rawPayload = (array) json_decode((string) $resp, true);
            if (empty($rawPayload['transaction_status'])) throw new \RuntimeException('Midtrans API: ' . ($rawPayload['status_message'] ?? ($err ?: 'Gagal cek status.')));
            $remoteStatus = strtoupper((string) $rawPayload['transaction_status']);
        } elseif ($prov === 'xendit') {
            $sk = trim((string) ($st['pg_xendit_secret_key'] ?? ''));
            if (self::isPlaceholderCredential($sk)) throw new \RuntimeException('Secret Key Xendit masih placeholder/kosong.');
            $ch = curl_init('https://api.xendit.co/v2/invoices/' . rawurlencode($tx['reference']));
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => ['Authorization: Basic ' . base64_encode($sk . ':')]]);
            $resp = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
            $rawPayload = (array) json_decode((string) $resp, true);
            if (empty($rawPayload['status'])) throw new \RuntimeException('Xendit API: ' . ($rawPayload['message'] ?? ($err ?: 'Gagal cek invoice.')));
            $remoteStatus = strtoupper((string) $rawPayload['status']);
        } else {
            throw new \RuntimeException("Cek status langsung untuk {$prov} menggunakan webhook callback otomatis.");
        }

        if (in_array($remoteStatus, ['PAID', 'SETTLEMENT', 'SETTLED', 'COMPLETED', 'CAPTURE'], true)) {
            $proc = $this->processWebhook($prov, [
                'reference' => $tx['reference'],
                'merchant_ref' => $tx['merchant_ref'],
                'status' => $remoteStatus,
                'total_amount' => $tx['total_pay'],
                'payment_method' => $tx['channel_code'],
            ], [], true, json_encode($rawPayload));
            return ['status' => 'PAID', 'message' => $proc['message'], 'tx' => $this->getTransactionByReference($reference)];
        }
        return ['status' => $remoteStatus ?: $tx['status'], 'message' => "Status di {$prov}: {$remoteStatus}.", 'tx' => $tx];
    }

    private function callLiveProviderApi(string $provider, array $st, array $inv, array $channel, string $merchantRef, float $totalPay, int $expiredTs, int $expiryHours = 24, string $localRef = ''): array
    {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'error' => 'Ekstensi PHP cURL belum aktif di server untuk memanggil API Production.'];
        }
        $baseUrl = app_base_url();
        $returnUrl = "{$baseUrl}/pay.php?ref=" . rawurlencode($localRef ?: $merchantRef);
        $chCode = strtoupper((string) ($channel['code'] ?? 'QRIS'));
        $amtInt = (int) round($totalPay);

        try {
            if ($provider === 'tripay') {
                $mc = trim((string) ($st['pg_tripay_merchant_code'] ?? ''));
                $ak = trim((string) ($st['pg_tripay_api_key'] ?? ''));
                $pk = trim((string) ($st['pg_tripay_private_key'] ?? ''));
                if (self::isPlaceholderCredential($ak) || self::isPlaceholderCredential($pk) || $mc === '') {
                    return ['ok' => false, 'error' => 'Kredensial Tripay Production belum diisi (masih menggunakan key demo/kosong).'];
                }
                $sig = hash_hmac('sha256', $mc . $merchantRef . $amtInt, $pk);
                $ch = curl_init('https://tripay.co.id/api/transaction/create');
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 12,
                    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $ak],
                    CURLOPT_POSTFIELDS => http_build_query([
                        'method' => $chCode,
                        'merchant_ref' => $merchantRef,
                        'amount' => $amtInt,
                        'customer_name' => $inv['full_name'] ?: 'Pelanggan ISP',
                        'customer_email' => $inv['email'] ?: 'billing@ex-radius.com',
                        'customer_phone' => $inv['phone'] ?: '08123456789',
                        'order_items[0][name]' => $inv['package_name'] ?: 'Layanan Internet',
                        'order_items[0][price]' => $amtInt,
                        'order_items[0][quantity]' => 1,
                        'callback_url' => "{$baseUrl}/webhook.php?provider=tripay",
                        'return_url' => $returnUrl,
                        'expired_time' => $expiredTs,
                        'signature' => $sig,
                    ]),
                ]);
                $res = curl_exec($ch);
                $err = curl_error($ch);
                curl_close($ch);
                $j = json_decode((string) $res, true);
                if (!empty($j['success']) && !empty($j['data'])) {
                    return [
                        'ok' => true,
                        'reference' => (string) ($j['data']['reference'] ?? ''),
                        'pay_code' => (string) ($j['data']['pay_code'] ?? ''),
                        'qr_string' => $j['data']['qr_string'] ?? null,
                        'checkout_url' => (string) ($j['data']['checkout_url'] ?? ''),
                    ];
                }
                return ['ok' => false, 'error' => 'Tripay API: ' . ($j['message'] ?? ($err ?: 'Respons tidak valid.'))];
            }

            if ($provider === 'midtrans') {
                $sk = trim((string) ($st['pg_midtrans_server_key'] ?? ''));
                if (self::isPlaceholderCredential($sk)) {
                    return ['ok' => false, 'error' => 'Server Key Midtrans Production belum diisi (masih menggunakan key demo/kosong).'];
                }
                $midMap = [
                    'QRIS' => ['other_qris'], 'BCAVA' => ['bca_va'], 'MANDIRIVA' => ['echannel'],
                    'BRIVA' => ['bri_va'], 'BNIVA' => ['bni_va'], 'PERMATAVA' => ['permata_va'],
                    'DANA' => ['dana'], 'OVO' => ['gopay'], 'SHOPEEPAY' => ['shopeepay'],
                    'ALFAMART' => ['alfamart'], 'INDOMARET' => ['indomaret'],
                ];
                $payload = [
                    'transaction_details' => ['order_id' => $merchantRef, 'gross_amount' => $amtInt],
                    'enabled_payments' => $midMap[$chCode] ?? ['other_qris', 'bca_va', 'bni_va', 'bri_va'],
                    'customer_details' => [
                        'first_name' => $inv['full_name'] ?: 'Pelanggan ISP',
                        'email' => $inv['email'] ?: 'billing@ex-radius.com',
                        'phone' => $inv['phone'] ?: '08123456789',
                    ],
                    'expiry' => ['start_time' => date('Y-m-d H:i:s O'), 'unit' => 'hours', 'duration' => max(1, $expiryHours)],
                ];
                $ch = curl_init('https://app.midtrans.com/snap/v1/transactions');
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 12,
                    CURLOPT_HTTPHEADER => [
                        'Authorization: Basic ' . base64_encode($sk . ':'),
                        'Content-Type: application/json',
                        'Accept: application/json',
                    ],
                    CURLOPT_POSTFIELDS => json_encode($payload),
                ]);
                $res = curl_exec($ch);
                $err = curl_error($ch);
                curl_close($ch);
                $j = json_decode((string) $res, true);
                if (!empty($j['redirect_url']) || !empty($j['token'])) {
                    return [
                        'ok' => true,
                        'reference' => (string) ($localRef ?: $merchantRef),
                        'pay_code' => (string) ($j['token'] ?? $merchantRef),
                        'qr_string' => null,
                        'checkout_url' => (string) ($j['redirect_url'] ?? ''),
                    ];
                }
                $errMsg = !empty($j['error_messages']) && is_array($j['error_messages']) ? implode('; ', $j['error_messages']) : ($err ?: 'Respons Snap gagal.');
                return ['ok' => false, 'error' => 'Midtrans API: ' . $errMsg];
            }

            if ($provider === 'xendit') {
                $sk = trim((string) ($st['pg_xendit_secret_key'] ?? ''));
                if (self::isPlaceholderCredential($sk)) {
                    return ['ok' => false, 'error' => 'Secret API Key Xendit Production belum diisi (masih menggunakan key demo/kosong).'];
                }
                $xMap = [
                    'QRIS' => ['QRIS'], 'BCAVA' => ['BCA'], 'MANDIRIVA' => ['MANDIRI'],
                    'BRIVA' => ['BRI'], 'BNIVA' => ['BNI'], 'PERMATAVA' => ['PERMATA'],
                    'DANA' => ['DANA'], 'OVO' => ['OVO'], 'SHOPEEPAY' => ['SHOPEEPAY'],
                    'ALFAMART' => ['ALFAMART'], 'INDOMARET' => ['INDOMARET'],
                ];
                $payload = [
                    'external_id' => $merchantRef,
                    'amount' => $amtInt,
                    'payer_email' => $inv['email'] ?: 'billing@ex-radius.com',
                    'description' => ($inv['package_name'] ?: 'Tagihan Internet') . " ({$merchantRef})",
                    'invoice_duration' => max(3600, $expiryHours * 3600),
                    'currency' => 'IDR',
                    'payment_methods' => $xMap[$chCode] ?? ['QRIS', 'BCA', 'BRI', 'BNI', 'MANDIRI'],
                    'success_redirect_url' => $returnUrl,
                ];
                $ch = curl_init('https://api.xendit.co/v2/invoices');
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 12,
                    CURLOPT_HTTPHEADER => [
                        'Authorization: Basic ' . base64_encode($sk . ':'),
                        'Content-Type: application/json',
                    ],
                    CURLOPT_POSTFIELDS => json_encode($payload),
                ]);
                $res = curl_exec($ch);
                $err = curl_error($ch);
                curl_close($ch);
                $j = json_decode((string) $res, true);
                if (!empty($j['id']) && !empty($j['invoice_url'])) {
                    return [
                        'ok' => true,
                        'reference' => (string) $j['id'],
                        'pay_code' => (string) ($j['id']),
                        'qr_string' => null,
                        'checkout_url' => (string) $j['invoice_url'],
                    ];
                }
                return ['ok' => false, 'error' => 'Xendit API: ' . ($j['message'] ?? ($err ?: 'Respons invoice gagal.'))];
            }

            if ($provider === 'duitku') {
                $mc = trim((string) ($st['pg_duitku_merchant_code'] ?? ''));
                $ak = trim((string) ($st['pg_duitku_api_key'] ?? ''));
                if (self::isPlaceholderCredential($ak) || $mc === '') {
                    return ['ok' => false, 'error' => 'Merchant Code / API Key Duitku Production belum diisi (masih menggunakan key demo/kosong).'];
                }
                $dMap = [
                    'QRIS' => 'SP', 'BCAVA' => 'BC', 'MANDIRIVA' => 'M2',
                    'BRIVA' => 'BR', 'BNIVA' => 'I1', 'PERMATAVA' => 'BT',
                    'DANA' => 'DA', 'OVO' => 'OV', 'SHOPEEPAY' => 'SA',
                    'ALFAMART' => 'FT', 'INDOMARET' => 'IR',
                ];
                $sig = hash('sha256', $mc . $merchantRef . $amtInt . $ak);
                $payload = [
                    'merchantCode' => $mc,
                    'paymentAmount' => $amtInt,
                    'paymentMethod' => $dMap[$chCode] ?? 'SP',
                    'merchantOrderId' => $merchantRef,
                    'productDetails' => ($inv['package_name'] ?: 'Tagihan Internet') . " ({$merchantRef})",
                    'customerVaName' => $inv['full_name'] ?: 'Pelanggan ISP',
                    'email' => $inv['email'] ?: 'billing@ex-radius.com',
                    'phoneNumber' => $inv['phone'] ?: '08123456789',
                    'callbackUrl' => "{$baseUrl}/webhook.php?provider=duitku",
                    'returnUrl' => $returnUrl,
                    'signature' => $sig,
                    'expiryPeriod' => max(60, $expiryHours * 60),
                ];
                $ch = curl_init('https://passport.duitku.com/webapi/api/merchant/v2/inquiry');
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 12,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_POSTFIELDS => json_encode($payload),
                ]);
                $res = curl_exec($ch);
                $err = curl_error($ch);
                curl_close($ch);
                $j = json_decode((string) $res, true);
                if (!empty($j['statusCode']) && $j['statusCode'] === '00' && !empty($j['paymentUrl'])) {
                    return [
                        'ok' => true,
                        'reference' => (string) ($j['reference'] ?? $merchantRef),
                        'pay_code' => (string) ($j['vaNumber'] ?? $j['reference'] ?? ''),
                        'qr_string' => $j['qrString'] ?? null,
                        'checkout_url' => (string) $j['paymentUrl'],
                    ];
                }
                return ['ok' => false, 'error' => 'Duitku API: ' . ($j['statusMessage'] ?? ($j['Message'] ?? ($err ?: 'Respons inquiry gagal.')))];
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        return ['ok' => false, 'error' => "Provider {$provider} belum didukung untuk panggilan API Production."];
    }

    private function generatePayCode(string $channelCode, int $customerId): string
    {
        $suffix = str_pad((string) (($customerId * 7919) % 99999999), 8, '0', STR_PAD_LEFT) . rand(10, 99);
        return match ($channelCode) {
            'QRIS'      => 'QRIS-' . strtoupper(substr(md5($customerId . microtime(true)), 0, 10)),
            'BCAVA'     => '88209' . $suffix,
            'MANDIRIVA' => '88608' . $suffix,
            'BRIVA'     => '26215' . $suffix,
            'BNIVA'     => '8808' . $suffix,
            'PERMATAVA' => '8214' . $suffix,
            'ALFAMART'  => 'ALFA' . substr($suffix, 0, 10),
            'INDOMARET' => 'IDM' . substr($suffix, 0, 11),
            default     => 'EWALLET-' . substr($suffix, 0, 10),
        };
    }

    private function generateQrisPayload(string $ref, float $amount, string $merchantName): string
    {
        $m = strtoupper(substr(preg_replace('/[^A-Za-z0-9 ]/', '', $merchantName), 0, 20));
        $amt = (string) ((int) round($amount));
        return "00020101021226610014ID.CO.NEXANET.WWW0118936009143{$ref}52044814530336054" . str_pad((string) strlen($amt), 2, '0', STR_PAD_LEFT) . "{$amt}5802ID59" . str_pad((string) strlen($m), 2, '0', STR_PAD_LEFT) . "{$m}6007JAKARTA6304" . strtoupper(substr(md5($ref), 0, 4));
    }

    private function buildInstructions(string $code, string $name, string $payCode, float $totalPay): array
    {
        $rp = 'Rp ' . number_format($totalPay, 0, ',', '.');
        if ($code === 'QRIS') {
            return [
                'Buka aplikasi Mobile Banking (BCA, Mandiri, BRI, BNI) atau E-Wallet (GoPay, OVO, DANA, ShopeePay).',
                'Pilih menu Scan QRIS lalu arahkan kamera ke kode QR di layar.',
                "Pastikan nama merchant tertera benar dan nominal sebesar {$rp}.",
                'Konfirmasi PIN — pembayaran terverifikasi otomatis & layanan langsung aktif dalam < 15 detik.',
            ];
        }
        if (in_array($code, ['ALFAMART', 'INDOMARET'], true)) {
            return [
                "Datang ke gerai {$name} terdekat dan sampaikan ke kasir ingin membayar tagihan Payment Gateway.",
                "Tunjukkan kode pembayaran: {$payCode}.",
                "Lakukan pembayaran sebesar {$rp} dan simpan struk kasir.",
            ];
        }
        return [
            "Buka Mobile Banking / Internet Banking / ATM untuk {$name}.",
            'Pilih menu Transfer → Virtual Account Billing.',
            "Masukkan Nomor Virtual Account: {$payCode}.",
            "Periksa detail tagihan sebesar {$rp}, lalu konfirmasi pembayaran.",
        ];
    }
}
