<?php
namespace App\Controllers;

use App\Core\Response;
use App\Services\ResellerBillingService;
use App\Services\ResellerService;

class ResellerController
{
    private ResellerService $service;
    private ?ResellerBillingService $billingService;

    public function __construct(ResellerService $service, ?ResellerBillingService $billingService = null)
    {
        $this->service = $service;
        $this->billingService = $billingService;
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

    public function topup(array $actor, ?int $popScope = null): never
    {
        try {
            $in = Response::input();
            $rid = (int) ($in['reseller_id'] ?? 0);
            $amount = (float) ($in['amount'] ?? 0);
            $txType = strtolower(trim((string) ($in['tx_type'] ?? 'topup')));
            $notes = trim((string) ($in['notes'] ?? ''));
            if (in_array($txType, ['topup_kasbon', 'topup_credit'], true)) {
                if (!$this->billingService) {
                    throw new \RuntimeException('Layanan Penagihan Reseller belum terkonfigurasi.');
                }
                if ($rid <= 0) {
                    throw new \RuntimeException('Pilih Mitra Reseller / Biller yang valid.');
                }
                $dueDate = trim((string) ($in['due_date'] ?? date('Y-m-d', strtotime('+2 days'))));
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) {
                    $dueDate = date('Y-m-d', strtotime('+2 days'));
                }
                $collector = trim((string) ($actor['full_name'] ?? 'Admin')) ?: 'Admin';
                $area = trim((string) ($in['area'] ?? ''));
                $billRes = $this->billingService->createBill([
                    'reseller_id'    => $rid,
                    'bill_type'      => 'topup_credit',
                    'total_amount'   => $amount,
                    'due_date'       => $dueDate,
                    'collector_name' => $collector,
                    'area'           => $area,
                    'package_name'   => 'Isi Saldo Kasbon Mitra',
                    'notes'          => $notes,
                ], $actor, $popScope);
                $msg = "Isi Saldo Kasbon berhasil! Saldo mitra bertambah Rp "
                    . number_format((float) ($billRes['total_amount'] ?? $amount), 0, ',', '.')
                    . " & Tagihan {$billRes['bill_no']} masuk Penagihan Reseller (Jatuh tempo {$billRes['due_date']}).";
                Response::ok($billRes, $msg);
            }

            $method = trim((string) ($in['payment_method'] ?? 'Transfer Bank'));
            $res = $this->service->topupOrAdjust($rid, $amount, $txType, $method, $notes, $actor, null, $popScope);
            Response::ok(
                $res,
                "Mutasi {$res['tx_no']} berhasil! Saldo {$res['reseller_name']} kini Rp " . number_format($res['balance_after'], 0, ',', '.')
            );
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function reviewTopup(array $actor, ?int $popScope = null): never
    {
        try {
            $in = Response::input();
            $reqId = (int) ($in['id'] ?? 0);
            $decision = (string) ($in['decision'] ?? 'reject');
            $rejectReason = trim((string) ($in['reject_reason'] ?? ''));
            $res = $this->service->reviewTopupRequest($reqId, $decision, $actor, $popScope, $rejectReason);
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

    public function payBill(array $actor, ?int $popScope = null): never
    {
        try {
            $in = Response::input();
            $rid = (int) ($in['reseller_id'] ?? 0);
            $invId = (int) ($in['invoice_id'] ?? 0);
            $payAmt = (isset($in['pay_amount']) && $in['pay_amount'] !== '') ? (float) $in['pay_amount'] : null;
            $notes = trim((string) ($in['notes'] ?? ''));
            $res = $this->service->collectBillPayment($rid, $invId, $payAmt, $notes, $actor, $popScope);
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

    public function partnersOverview(?int $popScope = null): never
    {
        Response::ok($this->service->getPartnersOverview($popScope, [
            'type'   => $_GET['type'] ?? 'all',
            'tier'   => $_GET['tier'] ?? 'all',
            'status' => $_GET['status'] ?? 'all',
            'q'      => $_GET['q'] ?? '',
        ]));
    }

    public function billerMasterOverview(?int $popScope = null): never
    {
        Response::ok($this->service->getBillerMasterOverview($popScope, [
            'reseller_id' => $_GET['reseller_id'] ?? '',
            'status'      => $_GET['status'] ?? 'all',
            'q'           => $_GET['q'] ?? '',
        ]));
    }

    public function saveBillerPackageFee(array $actor): never
    {
        try {
            $in = Response::input();
            $res = $this->service->saveBillerPackageFee((int) ($in['package_id'] ?? 0), (float) ($in['biller_fee'] ?? 0), $actor);
            Response::ok($res, "Fee Biller paket {$res['name']} disimpan (Rp " . number_format((float) $res['biller_fee'], 0, ',', '.') . ').');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function topupHistory(?int $popScope = null): never
    {
        Response::ok($this->service->getTopupHistoryOverview($popScope, [
            'reseller_id' => $_GET['reseller_id'] ?? '',
            'tx_type'     => $_GET['tx_type'] ?? 'topup_only',
            'date_from'   => $_GET['date_from'] ?? '',
            'date_to'     => $_GET['date_to'] ?? '',
            'q'           => $_GET['q'] ?? '',
        ]));
    }

    public function deleteTx(int $id, array $actor, ?int $popScope = null): never
    {
        try {
            $res = $this->service->deleteManualTx($id, $actor, $popScope);
            Response::ok($res, $res['message'] ?? 'Mutasi saldo berhasil dihapus & dikoreksi.');
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function exportTopupsCsv(?int $popScope = null): never
    {
        $csv = $this->service->exportTopupHistoryCsv($popScope, $_GET);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="riwayat-isi-saldo-mitra-' . date('Y-m-d') . '.csv"');
        echo $csv;
        exit;
    }
}
