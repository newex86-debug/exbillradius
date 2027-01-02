<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;
use App\Services\BookingService;

class BookingController
{
    private Database $db;
    private Auth $auth;
    private BookingService $svc;

    public function __construct(Database $db, Auth $auth, BookingService $svc)
    {
        $this->db = $db;
        $this->auth = $auth;
        $this->svc = $svc;
    }

    // ================= PUBLIC PORTAL ENDPOINTS =================
    public function publicCatalog(): never
    {
        $pops = $this->db->query("SELECT id, code, name, city FROM pops WHERE status = 'online' ORDER BY id ASC");
        if (empty($pops)) {
            $pops = $this->db->query('SELECT id, code, name, city FROM pops ORDER BY id ASC');
        }
        $packages = $this->db->query(
            "SELECT id, code, name, category, access_type, accent_color, speed_down_mbps, speed_up_mbps, price, ppn_included,
                    validity_days, validity_value, validity_unit,
                    installation_fee, free_installation, promo_badge, ratio_label, sla_percent, description,
                    mitra_sales_fee, biller_fee, reseller_margin
             FROM packages
             WHERE is_active = 1
               AND COALESCE(show_in_portal, 1) = 1
               AND COALESCE(is_free_customer_profile, 0) = 0
               AND COALESCE(is_unlimited_free, 0) = 0
               AND COALESCE(NULLIF(access_type, ''), category) != 'voucher'
               AND UPPER(code) NOT LIKE 'VCR%'
             ORDER BY price ASC"
        );
        foreach ($packages as &$pkg) {
            $unit = strtolower((string) ($pkg['validity_unit'] ?? 'days')) ?: 'days';
            $val = (int) ($pkg['validity_value'] ?? 0);
            $days = max(1, (int) ($pkg['validity_days'] ?? 30));
            if ($val <= 0 || ($unit === 'days' && $val <= 1 && $days > 1)) {
                if ($days >= 360 && ($days % 365) <= 5) {
                    $unit = 'years';
                    $val = max(1, (int) round($days / 365));
                } elseif ($days >= 28 && ($days % 30) <= 2) {
                    $unit = 'months';
                    $val = max(1, (int) round($days / 30));
                } else {
                    $unit = 'days';
                    $val = $days;
                }
            }
            $pkg['validity_unit'] = $unit;
            $pkg['validity_value'] = $val;
        }
        unset($pkg);
        $slots = [];
        foreach (BookingService::SLOTS as $k => $lbl) {
            $slots[] = ['code' => $k, 'label' => $lbl];
        }
        Response::ok([
            'pops' => $pops,
            'packages' => $packages,
            'slots' => $slots,
        ]);
    }

    public function publicCreate(): never
    {
        $in = Response::input();
        try {
            $res = $this->svc->createBooking($in, null, true);
            Response::ok($res, "Booking {$res['booking_code']} berhasil dibuat! Simpan Token Lacak: {$res['tracking_token']}");
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 409);
        }
    }

    public function publicTrack(): never
    {
        $q = trim((string) ($_GET['q'] ?? (Response::input()['q'] ?? '')));
        try {
            $res = $this->svc->trackPublic($q);
            Response::ok($res);
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    // ================= AUTHENTICATED STAFF ENDPOINTS =================
    private function redactBookingMoneyFields(array $row): array
    {
        foreach (['package_price', 'installation_fee', 'booking_fee', 'tech_install_fee', 'monthly_discount', 'psb_fee', 'psb_fee_input', 'suggested_psb_fee', 'suggested_installation_fee', 'installation_fee_input', 'booking_fee_input', 'suggested_booking_fee', 'tech_install_fee_input', 'suggested_tech_install_fee', 'employee_fee_instant_total', 'employee_fee_payroll_total', 'employee_fee_total', 'package_subtotal', 'psb_fee_on_invoice', 'tax_amount', 'total_before_unique', 'total_amount', 'next_routine_amount_est'] as $k) {
            if (array_key_exists($k, $row)) {
                $row[$k] = null;
            }
        }
        return $row;
    }

    public function listBookings(?int $popScope = null): never
    {
        $filters = [
            'status' => $_GET['status'] ?? '',
            'technician_id' => $_GET['technician_id'] ?? '',
            'source_channel' => $_GET['source_channel'] ?? '',
            'service_type' => $_GET['service_type'] ?? '',
            'q' => $_GET['q'] ?? '',
        ];
        $res = $this->svc->listBookings($filters, $popScope);
        if (!$this->auth->canViewMoney() && !empty($res['items']) && is_array($res['items'])) {
            $res['items'] = array_map(fn ($r) => is_array($r) ? $this->redactBookingMoneyFields($r) : $r, $res['items']);
        }
        Response::ok($res);
    }

    public function detail(int $id): never
    {
        try {
            $res = $this->svc->getBookingDetail($id);
            if (!$this->auth->canViewMoney()) {
                if (!empty($res['booking']) && is_array($res['booking'])) {
                    $res['booking'] = $this->redactBookingMoneyFields($res['booking']);
                }
                if (!empty($res['billing_preview']) && is_array($res['billing_preview'])) {
                    $res['billing_preview'] = $this->redactBookingMoneyFields($res['billing_preview']);
                }
            }
            Response::ok($res);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function odpPorts(): never
    {
        $odpId = (int) ($_GET['odp_id'] ?? 0);
        $bookingId = !empty($_GET['booking_id']) ? (int) $_GET['booking_id'] : null;
        $customerId = !empty($_GET['customer_id']) ? (int) $_GET['customer_id'] : null;
        if ($odpId <= 0) {
            Response::error('Parameter odp_id wajib diisi.', 400);
        }
        try {
            Response::ok($this->svc->getOdpPortMatrix($odpId, $bookingId, $customerId));
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function technicians(?int $popScope = null): never
    {
        $popId = !empty($_GET['pop_id']) ? (int) $_GET['pop_id'] : $popScope;
        $date = trim((string) ($_GET['date'] ?? date('Y-m-d')));
        Response::ok($this->svc->listTechnicians($popId, $date));
    }

    public function create(array $actor, ?int $popScope = null): never
    {
        $in = Response::input();
        if (!empty($actor['pop_id'])) {
            $in['pop_id'] = (int) $actor['pop_id'];
        } elseif ($popScope && empty($in['pop_id'])) {
            $in['pop_id'] = $popScope;
        }
        try {
            $res = $this->svc->createBooking($in, $actor, false);
            Response::ok($res, "Booking {$res['booking_code']} berhasil dibuat.");
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 409);
        }
    }

    public function schedule(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? ($_GET['id'] ?? 0));
        if ($id <= 0) {
            Response::error('ID booking wajib diisi.', 400);
        }
        try {
            $res = $this->svc->scheduleBooking($id, $in, $actor);
            $msg = 'Jadwal teknisi & reservasi ODP berhasil disimpan.';
            if (!empty($res['warnings'])) {
                $msg .= ' Catatan: ' . implode(' ', $res['warnings']);
            }
            Response::ok($res, $msg);
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 409);
        }
    }

    public function startInstall(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? ($_GET['id'] ?? 0));
        if ($id <= 0) {
            Response::error('ID booking wajib diisi.', 400);
        }
        try {
            $res = $this->svc->startInstallation($id, $in, $actor);
            Response::ok($res, 'Status diubah ke Proses Instalasi (Teknisi On-Site).');
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 409);
        }
    }

    public function completeInstall(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? ($_GET['id'] ?? 0));
        if ($id <= 0) {
            Response::error('ID booking wajib diisi.', 400);
        }
        try {
            $res = $this->svc->completeInstallation($id, $in, $actor);
            $ontParts = array_filter([$res['ont_name'] ?? '', $res['ont_serial'] ?? '']);
            $ontInfo = $ontParts ? ' (' . implode(' • ', $ontParts) . ')' : '';
            $msg = "Instalasi fisik selesai{$ontInfo}. Siap diaktivasi!";
            if (!empty($res['warnings'])) {
                $msg .= ' ⚠️ ' . implode(' ', $res['warnings']);
            }
            Response::ok($res, $msg);
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 409);
        }
    }

    public function billingPreview(): never
    {
        $in = Response::input();
        $id = (int) ($_GET['id'] ?? ($in['id'] ?? 0));
        if ($id <= 0) {
            Response::error('ID booking wajib diisi.', 400);
        }
        $mode = trim((string) ($_GET['prorata_mode'] ?? ($in['prorata_mode'] ?? '')));
        $date = trim((string) ($_GET['activation_date'] ?? ($in['activation_date'] ?? date('Y-m-d'))));

        $feeOverrides = [];
        foreach (['psb_fee_enabled', 'installation_fee_enabled', 'booking_fee_enabled', 'tech_install_fee_enabled', 'prorata_enabled', 'psb_defer_to_cycle', 'ppn_enabled'] as $flag) {
            if (isset($_GET[$flag]) || array_key_exists($flag, $in)) {
                $raw = $_GET[$flag] ?? $in[$flag];
                $feeOverrides[$flag] = !empty($raw) && $raw !== '0' && $raw !== 'false';
            }
        }
        foreach (['psb_fee', 'installation_fee', 'booking_fee', 'booking_fee_employee_id', 'booking_fee_payout_mode', 'booking_fee_payout_method', 'tech_install_fee', 'tech_install_fee_employee_id', 'tech_install_fee_payout_mode', 'tech_install_fee_payout_method', 'fee_payout_mode', 'fee_payout_method', 'invoice_model_scope', 'billing_cycle_type', 'payment_mode', 'default_payment_method', 'due_mode', 'billing_day', 'invoice_issue_day', 'due_days_after', 'isolir_time', 'ppn_mode', 'ppn_rate'] as $numKey) {
            if (isset($_GET[$numKey]) || array_key_exists($numKey, $in)) {
                $feeOverrides[$numKey] = $_GET[$numKey] ?? $in[$numKey];
            }
        }

        try {
            $preview = $this->svc->previewActivationBilling($id, $date, $mode ?: null, $feeOverrides);
            if (!$this->auth->canViewMoney()) {
                $preview = $this->redactBookingMoneyFields($preview);
            }
            Response::ok($preview);
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function suggestCreds(): never
    {
        $id = (int) ($_GET['id'] ?? (Response::input()['id'] ?? 0));
        if ($id <= 0) {
            Response::error('ID booking wajib diisi.', 400);
        }
        try {
            Response::ok($this->svc->suggestCredentials($id));
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 404);
        }
    }

    public function checkCreds(): never
    {
        $id = (int) ($_GET['id'] ?? (Response::input()['id'] ?? 0));
        $username = trim((string) ($_GET['username'] ?? (Response::input()['username'] ?? '')));
        $staticIp = trim((string) ($_GET['static_ip'] ?? (Response::input()['static_ip'] ?? '')));
        $bonusUser = trim((string) ($_GET['bonus_username'] ?? (Response::input()['bonus_username'] ?? '')));
        if ($id <= 0) {
            Response::error('ID booking wajib diisi.', 400);
        }
        Response::ok($this->svc->checkCredentialAvailability($id, $username, $staticIp, $bonusUser));
    }

    public function activate(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? ($_GET['id'] ?? 0));
        if ($id <= 0) {
            Response::error('ID booking wajib diisi.', 400);
        }
        try {
            $res = $this->svc->activateBooking($id, $in, $actor);
            $statusLbl = $res['customer_status'] === 'isolated' ? 'TERISOLIR (Menunggu Pelunasan Tagihan Awal)' : 'AKTIF & ONLINE';
            Response::ok($res, "Pelanggan {$res['customer_code']} berhasil dibuat ({$statusLbl}) & disinkronkan ke EXRadius!");
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 409);
        }
    }

    public function cancel(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? ($_GET['id'] ?? 0));
        if ($id <= 0) {
            Response::error('ID booking wajib diisi.', 400);
        }
        $reason = (string) ($in['reason'] ?? 'Dibatalkan oleh admin');
        try {
            $res = $this->svc->cancelBooking($id, $reason, $actor);
            Response::ok($res, 'Booking dibatalkan & reservasi port ODP (jika ada) dilepas otomatis.');
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 409);
        }
    }

    public function reopen(array $actor): never
    {
        $in = Response::input();
        $id = (int) ($in['id'] ?? ($_GET['id'] ?? 0));
        if ($id <= 0) {
            Response::error('ID booking wajib diisi.', 400);
        }
        try {
            $res = $this->svc->reopenBooking($id, $actor);
            Response::ok($res, 'Booking dibuka kembali ke antrean awal.');
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 409);
        }
    }
}
