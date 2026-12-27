<?php
namespace App\Controllers;

use App\Core\Response;
use App\Services\ResellerService;

class ResellerController
{
    private ResellerService $service;

    public function __construct(ResellerService $service)
    {
        $this->service = $service;
    }

    public function dashboard(?int $popId = null): never
    {
        $filters = [
            'type' => $_GET['type'] ?? 'all',
            'tier' => $_GET['tier'] ?? 'all',
            'status' => $_GET['status'] ?? 'all',
            'q' => $_GET['q'] ?? '',
            'ledger_reseller_id' => $_GET['ledger_reseller_id'] ?? '',
            'ledger_type' => $_GET['ledger_type'] ?? 'all',
            'ledger_q' => $_GET['ledger_q'] ?? '',
        ];
        Response::ok($this->service->getDashboard($popId, $filters));
    }

    public function save(array $actor, ?int $popScope = null): never
    {
        try {
            $saved = $this->service->saveReseller(Response::input(), $actor, $popScope);
            $isNew = !empty($saved['initial_pin']);
            $msg = $isNew
                ? "Mitra {$saved['code']} ({$saved['name']}) berhasil didaftarkan! PIN Portal: {$saved['initial_pin']}"
                : "Profil Mitra {$saved['code']} ({$saved['name']}) berhasil diperbarui.";
            Response::ok($saved, $msg);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function toggleStatus(array $actor): never
    {
        try {
            $in = Response::input();
            $id = (int) ($in['id'] ?? 0);
            $res = $this->service->toggleStatus($id, $actor);
            $lbl = $res['status'] === 'active' ? 'DIAKTIFKAN' : 'DISUSPEND';
            Response::ok($res, "Status mitra {$res['name']} berhasil {$lbl}.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function topup(array $actor): never
    {
        try {
            $in = Response::input();
            $rid = (int) ($in['reseller_id'] ?? 0);
            $amount = (float) ($in['amount'] ?? 0);
            $txType = (string) ($in['tx_type'] ?? 'topup');
            $method = trim((string) ($in['payment_method'] ?? 'Transfer Bank'));
            $notes = trim((string) ($in['notes'] ?? ''));
            $res = $this->service->topupOrAdjust($rid, $amount, $txType, $method, $notes, $actor);
            Response::ok(
                $res,
                "Mutasi {$res['tx_no']} berhasil! Saldo {$res['reseller_name']} kini Rp " . number_format($res['balance_after'], 0, ',', '.')
            );
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function reviewTopup(array $actor): never
    {
        try {
            $in = Response::input();
            $reqId = (int) ($in['id'] ?? 0);
            $decision = (string) ($in['decision'] ?? 'reject');
            $res = $this->service->reviewTopupRequest($reqId, $decision, $actor);
            $msg = $res['status'] === 'approved'
                ? "Top-up {$res['request_no']} disetujui & saldo mitra langsung bertambah!"
                : "Pengajuan top-up {$res['request_no']} ditolak.";
            Response::ok($res, $msg);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function buyVoucher(array $actor): never
    {
        try {
            $in = Response::input();
            $rid = (int) ($in['reseller_id'] ?? 0);
            $res = $this->service->purchaseVoucherBatch($rid, $in, $actor);
            Response::ok(
                $res,
                "{$res['count']} voucher ({$res['batch_code']}) berhasil diproses! Modal terpotong Rp "
                . number_format($res['net_debit'], 0, ',', '.')
                . ' • Komisi Mitra Rp ' . number_format($res['commission_earned'], 0, ',', '.')
            );
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function searchBills(?int $popId = null): never
    {
        $q = trim((string) ($_GET['q'] ?? ''));
        Response::ok($this->service->searchPayableInvoices($q, $popId));
    }

    public function payBill(array $actor): never
    {
        try {
            $in = Response::input();
            $rid = (int) ($in['reseller_id'] ?? 0);
            $invId = (int) ($in['invoice_id'] ?? 0);
            $payAmt = (isset($in['pay_amount']) && $in['pay_amount'] !== '') ? (float) $in['pay_amount'] : null;
            $notes = trim((string) ($in['notes'] ?? ''));
            $res = $this->service->collectBillPayment($rid, $invId, $payAmt, $notes, $actor);
            $uniso = $res['unisolated'] ? ' • Layanan pelanggan otomatis UN-ISOLIR!' : '';
            Response::ok(
                $res,
                "Pembayaran Loket {$res['receipt_no']} berhasil! Fee Biller Rp "
                . number_format($res['fee_earned'], 0, ',', '.') . $uniso
            );
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function ledger(?int $popId = null): never
    {
        $rows = $this->service->getLedger($popId, [
            'reseller_id' => $_GET['reseller_id'] ?? '',
            'tx_type' => $_GET['tx_type'] ?? 'all',
            'q' => $_GET['q'] ?? '',
            'limit' => (int) ($_GET['limit'] ?? 200),
        ]);
        Response::ok($rows);
    }
}
