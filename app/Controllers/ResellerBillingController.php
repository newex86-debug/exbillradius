<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Response;
use App\Services\ResellerBillingService;

class ResellerBillingController
{
    private ResellerBillingService $service;
    private ?Auth $auth;

    public function __construct(ResellerBillingService $service, ?Auth $auth = null)
    {
        $this->service = $service;
        $this->auth = $auth;
    }

    public function dashboard(?int $popScope = null): never
    {
        $filters = [
            'area'     => $_GET['area'] ?? 'all',
            'due_from' => $_GET['due_from'] ?? '',
            'due_to'   => $_GET['due_to'] ?? '',
            'q'        => $_GET['q'] ?? '',
            'tab'      => $_GET['tab'] ?? 'unpaid',
        ];
        Response::ok($this->service->listDashboard($popScope, $filters));
    }

    public function create(array $actor, ?int $popScope = null): never
    {
        try {
            $bill = $this->service->createBill(Response::input(), $actor, $popScope);
            Response::ok($bill, "Tagihan kasbon {$bill['bill_no']} ({$bill['reseller_name']}) berhasil dibuat!");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function receivePayment(array $actor): never
    {
        try {
            $in = Response::input();
            $id = (int) ($in['bill_id'] ?? ($in['id'] ?? 0));
            $amount = (float) ($in['amount'] ?? 0);
            $method = (string) ($in['payment_method'] ?? 'Tunai');
            $collector = (string) ($in['collector_name'] ?? ($actor['full_name'] ?? 'Admin'));
            $notes = (string) ($in['notes'] ?? '');
            $valMode = in_array((string) ($in['validation_mode'] ?? 'validated'), ['pending', 'validated'], true)
                ? (string) ($in['validation_mode'] ?? 'validated')
                : 'validated';
            $res = $this->service->receivePayment($id, $amount, $method, $collector, $notes, $actor, $valMode);
            if (($res['validation_status'] ?? 'validated') === 'pending') {
                Response::ok(
                    $res,
                    "Setoran {$res['payment_no']} sebesar Rp " . number_format($res['amount_paid'], 0, ',', '.') . ' masuk ke Pelunasan Reseller (Menunggu Validasi).'
                );
            }
            $label = $res['status'] === 'paid' ? 'LUNAS' : 'CICILAN DITERIMA';
            Response::ok(
                $res,
                "{$label}! {$res['bill_no']} — Diterima Rp " . number_format($res['amount_paid'], 0, ',', '.')
            );
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function settlements(?int $popScope = null): never
    {
        $filters = [
            'tab'       => $_GET['tab'] ?? 'pending',
            'q'         => $_GET['q'] ?? '',
            'area'      => $_GET['area'] ?? 'all',
            'collector' => $_GET['collector'] ?? 'all',
            'method'    => $_GET['method'] ?? 'all',
            'bill_type' => $_GET['bill_type'] ?? 'all',
            'date_from' => $_GET['date_from'] ?? '',
            'date_to'   => $_GET['date_to'] ?? '',
        ];
        Response::ok($this->service->listSettlements($popScope, $filters));
    }

    public function validateSettlement(array $actor): never
    {
        if ($this->auth) {
            $this->auth->requireRole($actor, ['superadmin', 'admin']);
        }
        try {
            $in = Response::input();
            $id = (int) ($in['payment_id'] ?? ($in['id'] ?? 0));
            $res = $this->service->validateSettlement($id, $actor);
            Response::ok(
                $res,
                "Setoran {$res['payment_no']} ({$res['reseller_name']}) Rp " . number_format($res['amount'], 0, ',', '.') . ' tervalidasi & masuk Buku Kas Umum!'
            );
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function validateBatchSettlements(array $actor): never
    {
        if ($this->auth) {
            $this->auth->requireRole($actor, ['superadmin', 'admin']);
        }
        try {
            $in = Response::input();
            $ids = is_array($in['ids'] ?? null) ? $in['ids'] : [];
            $res = $this->service->validateBatchSettlements($ids, $actor);
            Response::ok(
                $res,
                "{$res['validated_count']} setoran tervalidasi (Rp " . number_format($res['validated_amount'], 0, ',', '.') . ') & masuk Buku Kas Umum!'
            );
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function cancelSettlement(array $actor): never
    {
        if ($this->auth) {
            $this->auth->requireRole($actor, ['superadmin', 'admin']);
        }
        try {
            $in = Response::input();
            $id = (int) ($in['payment_id'] ?? ($in['id'] ?? 0));
            $reason = (string) ($in['reason'] ?? ($in['cancel_reason'] ?? ''));
            $res = $this->service->cancelSettlement($id, $reason, $actor);
            Response::ok($res, "Setoran {$res['payment_no']} berhasil dibatalkan.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function setPromise(array $actor): never
    {
        try {
            $in = Response::input();
            $id = (int) ($in['bill_id'] ?? ($in['id'] ?? 0));
            $date = (string) ($in['promised_date'] ?? '');
            $note = (string) ($in['promise_note'] ?? '');
            $res = $this->service->setPromise($id, $date, $note, $actor);
            $msg = !empty($res['promised_date'])
                ? "Janji bayar {$res['bill_no']} ditetapkan ke {$res['promised_date']}."
                : "Janji bayar {$res['bill_no']} dihapus.";
            Response::ok($res, $msg);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function deleteBill(int $id, array $actor): never
    {
        try {
            $res = $this->service->deleteBill($id, $actor);
            Response::ok($res, "Tagihan {$res['deleted_bill_no']} berhasil dihapus.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function detail(int $id): never
    {
        $bill = $this->service->getBillDetail($id);
        if (!$bill) {
            Response::error('Tagihan kasbon reseller tidak ditemukan.', 404);
        }
        Response::ok($bill);
    }
}
