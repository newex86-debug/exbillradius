<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;
use App\Services\PaymentGatewayService;

class PaymentGatewayController
{
    private Database $db;
    private Auth $auth;
    private PaymentGatewayService $pg;

    public function __construct(Database $db, Auth $auth, PaymentGatewayService $pg)
    {
        $this->db = $db;
        $this->auth = $auth;
        $this->pg = $pg;
    }

    public function overview(?int $popScope = null): never
    {
        Response::ok($this->pg->getOverview($popScope));
    }

    public function createTransaction(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $invoiceId = (int) ($in['invoice_id'] ?? 0);
        $channelCode = trim((string) ($in['channel_code'] ?? 'QRIS'));
        if ($invoiceId <= 0) {
            Response::error('Pilih invoice terlebih dahulu.');
        }
        if ($popScope) {
            $invPop = $this->db->queryOne('SELECT c.pop_id FROM invoices i JOIN customers c ON c.id = i.customer_id WHERE i.id = :id', [':id' => $invoiceId]);
            if ($invPop && (int) ($invPop['pop_id'] ?? 1) !== $popScope) {
                Response::error('Akses ditolak: invoice ini milik POP cabang lain.', 403);
            }
        }

        $tx = $this->pg->createTransaction($invoiceId, $channelCode, $in['provider'] ?? null);
        $this->auth->audit(
            (int) $actor['id'],
            $actor['full_name'],
            'PG_TX_CREATE',
            "Buat transaksi Payment Gateway {$tx['reference']} ({$tx['channel_name']}) untuk {$tx['invoice_no']}",
            'invoice',
            $invoiceId
        );
        Response::ok($tx, "Link pembayaran {$tx['channel_name']} berhasil dibuat ({$tx['reference']}).");
    }

    public function simulateWebhookPaid(array $actor, ?int $popScope = null): never
    {
        $st = $this->pg->getSettings();
        if (strtolower(trim((string) ($st['pg_mode'] ?? 'sandbox'))) !== 'sandbox') {
            Response::error('Simulasi pelunasan dilarang dalam mode Production. Gunakan Cek Status Real / Webhook provider.', 403);
        }
        $in = Response::input();
        $ref = trim((string) ($in['reference'] ?? ''));
        if ($ref === '') {
            Response::error('Reference transaksi tidak valid.');
        }
        $this->pg->expireStaleTransactions();
        $tx = $this->pg->getTransactionByReference($ref);
        if (!$tx) {
            Response::error('Transaksi Payment Gateway tidak ditemukan.', 404);
        }
        if ($popScope) {
            $txPop = $this->db->queryOne(
                'SELECT COALESCE(c.pop_id, r.pop_id, 1) AS pop_id FROM payment_gateway_transactions t LEFT JOIN customers c ON c.id = t.customer_id AND t.customer_id > 0 LEFT JOIN resellers r ON r.id = t.reseller_id WHERE t.id = :id',
                [':id' => (int) $tx['id']]
            );
            if ($txPop && (int) ($txPop['pop_id'] ?? 1) !== $popScope) {
                Response::error('Akses ditolak: transaksi ini milik POP cabang lain.', 403);
            }
        }

        $res = $this->pg->processWebhook($tx['provider'], [
            'reference' => $tx['reference'],
            'merchant_ref' => $tx['merchant_ref'],
            'status' => 'PAID',
            'total_amount' => $tx['total_pay'],
            'payment_method' => $tx['channel_code'],
        ], [], true);

        if (!$res['ok']) {
            Response::error($res['message'], $res['http_status']);
        }
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'PG_WEBHOOK_SIM', "Simulasi Webhook PAID {$ref}");
        Response::ok($res['data'], $res['message']);
    }

    public function checkStatus(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $ref = trim((string) ($in['reference'] ?? ($_GET['reference'] ?? '')));
        if ($ref === '') {
            Response::error('Reference transaksi wajib diisi.');
        }
        try {
            $res = $this->pg->syncTransactionStatus($ref);
            Response::ok($res, $res['message']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function saveChannel(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? 0);
        if ($id <= 0) {
            Response::error('ID Channel tidak valid.');
        }

        $rawBearer = strtolower(trim((string) ($in['fee_bearer'] ?? 'customer')));
        $data = [
            'fee_flat' => max(0, (float) ($in['fee_flat'] ?? 0)),
            'fee_percent' => max(0, (float) ($in['fee_percent'] ?? 0)),
            'fee_bearer' => in_array($rawBearer, ['customer', 'merchant', 'inherit'], true) ? $rawBearer : 'customer',
            'is_active' => !empty($in['is_active']) ? 1 : 0,
        ];
        $this->db->update('payment_gateway_channels', $data, 'id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'PG_CHANNEL_UPDATE', "Update channel pembayaran ID #{$id}");
        Response::ok(null, 'Konfigurasi channel pembayaran berhasil diperbarui.');
    }

    public function saveConfig(array $actor): never
    {
        $in = Response::input();
        $allowed = [
            'pg_active_provider', 'pg_mode', 'pg_expiry_hours', 'pg_fee_bearer',
            'pg_tripay_merchant_code', 'pg_tripay_api_key', 'pg_tripay_private_key',
            'pg_midtrans_merchant_id', 'pg_midtrans_client_key', 'pg_midtrans_server_key',
            'pg_xendit_secret_key', 'pg_xendit_callback_token',
            'pg_duitku_merchant_code', 'pg_duitku_api_key',
        ];
        $prevBearerRow = $this->db->queryOne("SELECT setting_value FROM settings WHERE setting_key = 'pg_fee_bearer' LIMIT 1");
        $prevBearer = strtolower(trim((string) ($prevBearerRow['setting_value'] ?? 'customer')));

        if (isset($in['pg_active_provider'])) {
            $p = strtolower(trim((string) $in['pg_active_provider']));
            if (!in_array($p, ['tripay', 'midtrans', 'xendit', 'duitku'], true)) {
                Response::error('Provider Payment Gateway tidak valid.');
            }
            $in['pg_active_provider'] = $p;
        }
        if (isset($in['pg_mode'])) {
            $m = strtolower(trim((string) $in['pg_mode']));
            if (!in_array($m, ['sandbox', 'production'], true)) {
                Response::error('Mode operasi Payment Gateway tidak valid.');
            }
            $in['pg_mode'] = $m;
        }
        if (isset($in['pg_expiry_hours'])) {
            $in['pg_expiry_hours'] = (string) max(1, min(720, (int) $in['pg_expiry_hours']));
        }
        if (isset($in['pg_fee_bearer'])) {
            $fb = strtolower(trim((string) $in['pg_fee_bearer']));
            $in['pg_fee_bearer'] = in_array($fb, ['customer', 'merchant'], true) ? $fb : 'customer';
        }

        $now = date('Y-m-d H:i:s');
        foreach ($allowed as $k) {
            if (!array_key_exists($k, $in)) {
                continue;
            }
            $val = trim((string) $in[$k]);
            $ex = $this->db->queryOne('SELECT setting_key FROM settings WHERE setting_key = :k', [':k' => $k]);
            if ($ex) {
                $this->db->update('settings', ['setting_value' => $val, 'updated_at' => $now], 'setting_key = :k', [':k' => $k]);
            } else {
                $this->db->insert('settings', ['setting_key' => $k, 'setting_value' => $val, 'setting_group' => 'gateway', 'updated_at' => $now]);
            }
        }

        $newBearer = strtolower(trim((string) ($in['pg_fee_bearer'] ?? $prevBearer)));
        if ($newBearer !== $prevBearer && in_array($newBearer, ['customer', 'merchant'], true)) {
            $this->db->execute(
                "UPDATE payment_gateway_channels SET fee_bearer = :nb WHERE fee_bearer = :ob OR fee_bearer = 'inherit'",
                [':nb' => $newBearer, ':ob' => $prevBearer]
            );
        }

        $diag = $this->pg->testGatewayConfig();
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'PG_CONFIG_SAVE', 'Update kredensial & provider Payment Gateway (' . ($in['pg_active_provider'] ?? '') . ')');
        Response::ok($diag, $diag['ok']
            ? 'Pengaturan Payment Gateway berhasil disimpan.'
            : ('Pengaturan disimpan dengan catatan: ' . $diag['message']));
    }

    public function testConfig(): never
    {
        $in = Response::input();
        $diag = $this->pg->testGatewayConfig(is_array($in) ? $in : []);
        Response::ok($diag, $diag['message']);
    }

    // --- PUBLIC CHECKOUT & PORTAL ENDPOINTS ---
    public function publicChannels(): never
    {
        Response::ok($this->pg->listChannels(true));
    }

    public function publicCreate(): never
    {
        $in = Response::input();
        $invoiceId = (int) ($in['invoice_id'] ?? 0);
        $channelCode = trim((string) ($in['channel_code'] ?? 'QRIS'));
        if ($invoiceId <= 0) {
            Response::error('ID Invoice tidak valid.');
        }
        $tx = $this->pg->createTransaction($invoiceId, $channelCode);
        Response::ok($tx, 'Kode pembayaran berhasil diterbitkan.');
    }

    public function publicStatus(): never
    {
        $ref = trim((string) ($_GET['ref'] ?? ''));
        if ($ref === '') {
            Response::error('Reference tidak ditemukan.');
        }
        $tx = $this->pg->getTransactionByReference($ref);
        if (!$tx) {
            Response::error('Transaksi tidak ditemukan.', 404);
        }
        Response::ok($tx);
    }

    public function publicSimulatePay(): never
    {
        $st = $this->pg->getSettings();
        if (strtolower(trim((string) ($st['pg_mode'] ?? 'sandbox'))) !== 'sandbox') {
            Response::error('Simulasi pembayaran lunas hanya tersedia pada mode Sandbox / Uji Coba.', 403);
        }
        $in = Response::input();
        $ref = trim((string) ($in['reference'] ?? ''));
        $tx = $this->pg->getTransactionByReference($ref);
        if (!$tx) {
            Response::error('Transaksi tidak ditemukan.', 404);
        }
        $res = $this->pg->processWebhook($tx['provider'], [
            'reference' => $tx['reference'],
            'merchant_ref' => $tx['merchant_ref'],
            'status' => 'PAID',
            'total_amount' => $tx['total_pay'],
            'payment_method' => $tx['channel_code'],
        ], [], true);
        if (!$res['ok']) {
            Response::error($res['message'], $res['http_status']);
        }
        Response::ok($res['data'], $res['message']);
    }
}
