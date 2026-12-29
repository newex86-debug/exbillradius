<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;
use App\Services\SmartBillingCycleService;

class BillingCycleController
{
    private Database $db;
    private Auth $auth;
    private SmartBillingCycleService $cycle;

    public function __construct(Database $db, Auth $auth, SmartBillingCycleService $cycle)
    {
        $this->db = $db;
        $this->auth = $auth;
        $this->cycle = $cycle;
    }

    public function overview(?int $popScope = null): never
    {
        Response::ok($this->cycle->getOverview($popScope));
    }

    public function runCycle(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        $period = trim((string) ($in['period'] ?? date('Y-m')));
        $dryRun = !empty($in['dry_run']);

        $res = $this->cycle->runDailyCycle($period, $actor, $dryRun, $popScope, 'manual');
        $prefix = $dryRun ? '[SIMULASI DRY-RUN] ' : '[EKSEKUSI LIVE] ';
        $msg = $prefix . "Siklus {$period} selesai: {$res['invoices_generated']} terbit, {$res['auto_paid_deposit']} auto-deposit, {$res['reminders_sent']} WA, {$res['late_fees_applied']} denda, {$res['customers_isolated']} isolir, {$res['skipped_promise_vip']} dilindungi.";
        Response::ok($res, $msg);
    }

    public function saveRules(array $actor): never
    {
        $in = Response::input();

        if (isset($in['cycle_issue_day'])) {
            $d = (int) $in['cycle_issue_day'];
            if ($d < 1 || $d > 28) {
                Response::error('Tanggal terbit invoice serentak harus antara 1 sampai 28.', 400);
            }
        }
        if (isset($in['cycle_due_day'])) {
            $d = (int) $in['cycle_due_day'];
            if ($d < 1 || $d > 31) {
                Response::error('Tanggal tetap jatuh tempo harus antara 1 sampai 31.', 400);
            }
        }
        if (isset($in['cycle_due_days_after'])) {
            $h = (int) $in['cycle_due_days_after'];
            if ($h < 1 || $h > 60) {
                Response::error('Batas bayar H+Hari harus antara 1 sampai 60 hari.', 400);
            }
        }
        if (isset($in['cycle_isolir_time']) && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim((string) $in['cycle_isolir_time']))) {
            Response::error('Format Jam Isolir WIB harus HH:MM (contoh: 23:59).', 400);
        }
        if (isset($in['cycle_cron_time']) && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim((string) $in['cycle_cron_time']))) {
            Response::error('Format Jam Eksekusi Cron harus HH:MM (contoh: 06:00).', 400);
        }
        if (isset($in['cycle_default_payment_mode']) && !in_array((string) $in['cycle_default_payment_mode'], ['prepaid', 'postpaid'], true)) {
            Response::error('Metode pembayaran harus Prabayar atau Pasca Bayar.', 400);
        }
        if (isset($in['cycle_due_mode']) && !in_array((string) $in['cycle_due_mode'], ['fixed_day', 'relative_days'], true)) {
            Response::error('Mode jatuh tempo tidak valid.', 400);
        }

        $allowed = [
            'cycle_default_type', 'cycle_default_payment_mode', 'cycle_default_payment_method',
            'cycle_prorata_mode', 'cycle_prorata_cutoff_day',
            'cycle_issue_day', 'cycle_due_mode', 'cycle_due_day', 'cycle_due_days_after', 'cycle_isolir_time',
            'cycle_reminder_h3', 'cycle_grace_days', 'cycle_late_fee_type', 'cycle_late_fee_value', 'cycle_suspend_after_days',
            'cycle_prorata_enabled', 'cycle_auto_deposit_enabled', 'cycle_auto_reminder_enabled',
            'cycle_auto_isolir_enabled', 'cycle_auto_suspend_enabled', 'cycle_cron_time',
        ];
        $now = date('Y-m-d H:i:s');
        foreach ($allowed as $k) {
            if (!array_key_exists($k, $in)) {
                continue;
            }
            $val = is_bool($in[$k]) ? ($in[$k] ? '1' : '0') : trim((string) $in[$k]);
            $ex = $this->db->queryOne('SELECT setting_key FROM settings WHERE setting_key = :k', [':k' => $k]);
            if ($ex) {
                $this->db->update('settings', ['setting_value' => $val, 'updated_at' => $now], 'setting_key = :k', [':k' => $k]);
            } else {
                $this->db->insert('settings', ['setting_key' => $k, 'setting_value' => $val, 'setting_group' => 'cycle', 'updated_at' => $now]);
            }
        }
        // Sinkronkan grace period & toggle isolir antara Siklus Penagihan dan Batch Auto-Isolir
        $mirrorKeys = [
            'cycle_grace_days' => 'auto_isolir_grace_days',
            'cycle_auto_isolir_enabled' => 'auto_isolir_enabled',
        ];
        foreach ($mirrorKeys as $srcKey => $dstKey) {
            if (!array_key_exists($srcKey, $in)) {
                continue;
            }
            $mVal = is_bool($in[$srcKey]) ? ($in[$srcKey] ? '1' : '0') : trim((string) $in[$srcKey]);
            $exDst = $this->db->queryOne('SELECT setting_key FROM settings WHERE setting_key = :k', [':k' => $dstKey]);
            if ($exDst) {
                $this->db->update('settings', ['setting_value' => $mVal, 'updated_at' => $now], 'setting_key = :k', [':k' => $dstKey]);
            } else {
                $this->db->insert('settings', ['setting_key' => $dstKey, 'setting_value' => $mVal, 'setting_group' => 'billing', 'updated_at' => $now]);
            }
        }
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'CYCLE_RULES_UPDATE', 'Memperbarui aturan Pengaturan Invoice & Siklus Penagihan');
        Response::ok($this->cycle->getRules(), 'Pengaturan Invoice & Siklus Penagihan berhasil disimpan.');
    }

    public function calcProrata(): never
    {
        $in = Response::input();
        $price = (float) ($in['monthly_price'] ?? ($_GET['monthly_price'] ?? 350000));
        $startDate = trim((string) ($in['start_date'] ?? ($_GET['start_date'] ?? date('Y-m-d'))));
        $ppn = (float) ($in['ppn_rate'] ?? ($_GET['ppn_rate'] ?? 11));
        $mode = trim((string) ($in['mode'] ?? ($_GET['mode'] ?? 'daily_exact')));
        $cutoff = (int) ($in['cutoff_day'] ?? ($_GET['cutoff_day'] ?? 25));

        Response::ok([
            'selected' => $this->cycle->calculateProrata($price, $startDate, $ppn, $mode, $cutoff),
            'comparison' => $this->cycle->compareAllProrataModes($price, $startDate, $ppn, $cutoff),
        ]);
    }

    public function topupDeposit(array $actor): never
    {
        $in = Response::input();
        $cid = (int) ($in['customer_id'] ?? 0);
        $amount = (float) ($in['amount'] ?? 0);
        $notes = trim((string) ($in['notes'] ?? ''));
        $method = trim((string) ($in['payment_method'] ?? 'Transfer Bank'));
        if ($cid <= 0 || $amount <= 0) {
            Response::error('Pelanggan dan nominal top-up deposit wajib diisi.');
        }
        $res = $this->cycle->topupDeposit($cid, $amount, $notes, $actor, $method);
        Response::ok($res, "Saldo deposit {$res['customer']} bertambah → Rp " . number_format($res['balance_after'], 0, ',', '.'));
    }

    public function setPromise(array $actor): never
    {
        $in = Response::input();
        $cid = (int) ($in['customer_id'] ?? 0);
        if ($cid <= 0) {
            Response::error('ID Pelanggan tidak valid.');
        }
        $until = isset($in['promise_to_pay_until']) ? trim((string) $in['promise_to_pay_until']) : null;
        $serviceAction = strtolower(trim((string) ($in['service_action'] ?? 'keep')));
        if (!in_array($serviceAction, ['on', 'off', 'keep'], true)) {
            $serviceAction = 'keep';
        }
        $res = $this->cycle->setPromiseToPay($cid, $until, $actor, $serviceAction);
        if (($res['service_action'] ?? '') === 'off') {
            $msg = "Janji Bayar {$res['customer']} diset Internet Mati (Terisolir s/d Pelunasan).";
        } else {
            $msg = $res['promise_to_pay_until']
                ? "Janji Bayar {$res['customer']} aktif s/d {$res['promise_to_pay_until']} (Internet Nyala / bebas isolir sementara)."
                : "Janji Bayar {$res['customer']} dihapus.";
        }
        Response::ok($res, $msg);
    }

    public function toggleVip(array $actor): never
    {
        $in = Response::input();
        $cid = (int) ($in['customer_id'] ?? 0);
        if ($cid <= 0) {
            Response::error('ID Pelanggan tidak valid.');
        }
        $exempt = !empty($in['exempt']);
        $res = $this->cycle->toggleVipExempt($cid, $exempt, $actor);
        Response::ok($res, ($exempt ? 'VIP Bebas Isolir diaktifkan' : 'VIP Bebas Isolir dinonaktifkan') . " untuk {$res['customer']}.");
    }
}
