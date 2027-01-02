<?php
namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

/**
 * VizBill Smart Billing Cycle & 7-Stage Automation Engine
 * Stage 1: Auto-Issue Invoices (Fixed & Anniversary Cycles + Precision Pro-Rata)
 * Stage 2: Auto-Deduct Customer Deposit Wallet (Zero-Touch Auto-Pay)
 * Stage 3: Pre-Due WhatsApp Reminder (H-3) with Direct QRIS/VA Link
 * Stage 4: Due-Date Priority Warning (H-0)
 * Stage 5: Overdue Status & Smart Late Fee (Anti-Double-Charge)
 * Stage 6: Smart Auto-Isolir (EXRadius + CoA PoD + MikroTik) with Promise-to-Pay & VIP Shield
 * Stage 7: Auto-Suspend (H+30 Isolated) + EXRadius Auth-Type Reject
 */
class SmartBillingCycleService
{
    private Database $db;
    private BillingService $billing;
    private NotificationService $notifier;
    private Auth $auth;

    public function __construct(
        Database $db,
        BillingService $billing,
        NotificationService $notifier,
        Auth $auth
    ) {
        $this->db = $db;
        $this->billing = $billing;
        $this->notifier = $notifier;
        $this->auth = $auth;
    }

    public function getOptionsCatalog(): array
    {
        return [
            'billing_modes' => [
                ['code' => 'fixed_date',   'label' => 'Tanggal Tetap Bulanan (Fixed Date)',             'desc' => 'Semua pelanggan terbit & jatuh tempo pada tanggal tetap setiap bulan (misal tgl 1 & JT tgl 10).'],
                ['code' => 'anniversary',  'label' => 'Tanggal Pasang / Aktivasi (Anniversary)',        'desc' => 'Jatuh tempo mengikuti tanggal pemasangan awal masing-masing pelanggan (misal pasang tgl 17 → JT tgl 17).'],
                ['code' => 'rolling_30',   'label' => 'Rolling 30 Hari dari Bayar Terakhir (Prabayar)', 'desc' => 'Masa aktif tepat 30 hari dihitung sejak tanggal pembayaran lunas terakhir (populer RT/RW Net & FTTH).'],
                ['code' => 'end_of_month', 'label' => 'Akhir Bulan (End of Month / EOM)',               'desc' => 'Jatuh tempo otomatis di hari terakhir bulan berjalan (tgl 28/29/30/31).'],
                ['code' => 'custom_day',   'label' => 'Tanggal Custom per Pelanggan (1–28)',            'desc' => 'Setiap pelanggan memiliki tanggal jatuh tempo khusus sesuai kesepakatan kontrak.'],
                ['code' => 'bi_monthly',   'label' => 'Per 2 Bulan (Bi-Monthly / 2x Tarif)',            'desc' => 'Penagihan digabung setiap 2 bulan sekali dalam satu invoice.'],
                ['code' => 'quarterly',    'label' => 'Per 3 Bulan / Triwulan (Quarterly / 3x Tarif)',  'desc' => 'Siklus korporat atau paket hemat bayar per 3 bulan.'],
                ['code' => 'annual',       'label' => 'Tahunan (Annual / 12x Tarif)',                   'desc' => 'Tagihan 1 tahun penuh sekaligus untuk klien korporat / dedicated.'],
            ],
            'payment_schemes' => [
                ['code' => 'prepaid',  'label' => 'Prabayar (Bayar di Muka Sebelum Pakai)',      'desc' => 'Invoice terbit di awal siklus sebelum periode pemakaian berjalan.'],
                ['code' => 'postpaid', 'label' => 'Pascabayar (Pakai Dulu, Bayar Akhir Bulan)',  'desc' => 'Invoice terbit setelah pemakaian selesai (cocok untuk korporat/B2B).'],
            ],
            'payment_methods' => [
                ['code' => 'gateway_qris',       'label' => 'Payment Gateway — QRIS Instan (Otomatis)',  'desc' => 'Otomatis terbitkan QRIS dinamis + link bayar siap kirim WA.'],
                ['code' => 'gateway_va_bca',     'label' => 'Payment Gateway — BCA Virtual Account',     'desc' => 'Otomatis terbitkan nomor BCA VA untuk pelunasan otomatis.'],
                ['code' => 'gateway_va_mandiri', 'label' => 'Payment Gateway — Mandiri Virtual Account', 'desc' => 'Otomatis terbitkan nomor Mandiri VA untuk pelunasan otomatis.'],
                ['code' => 'gateway_va_bri',     'label' => 'Payment Gateway — BRI Virtual Account',     'desc' => 'Otomatis terbitkan nomor BRIVA untuk pelunasan otomatis.'],
                ['code' => 'gateway_va_bni',     'label' => 'Payment Gateway — BNI Virtual Account',     'desc' => 'Otomatis terbitkan nomor BNI VA untuk pelunasan otomatis.'],
                ['code' => 'gateway_ewallet',    'label' => 'Payment Gateway — E-Wallet (DANA/OVO/SPay)','desc' => 'Checkout otomatis ke kanal E-Wallet populer.'],
                ['code' => 'auto_deposit',       'label' => 'Auto-Potong Saldo Deposit Pelanggan',       'desc' => 'Langsung mendebet saldo dompet pelanggan saat tagihan terbit.'],
                ['code' => 'manual_transfer',    'label' => 'Transfer Bank Manual (+ Kode Unik 3 Digit)','desc' => 'Transfer ke rekening perusahaan dengan kode unik verifikasi mutasi.'],
                ['code' => 'collector_cash',     'label' => 'Tunai / Tagih Kolektor Lapangan (58mm)',    'desc' => 'Penagihan langsung oleh kolektor/teknisi + cetak struk thermal.'],
            ],
            'prorata_modes' => [
                ['code' => 'daily_exact',       'label' => 'Harian Presisi (Kalender Aktual 28/29/30/31)', 'desc' => '(Sisa hari aktif ÷ jumlah hari bulan aktual) × harga paket. Paling adil & presisi.'],
                ['code' => 'daily_30',          'label' => 'Harian Basis 30 Hari (Flat 30 Days)',          'desc' => '(Sisa hari aktif ÷ 30) × harga paket. Standar akuntansi korporat.'],
                ['code' => 'half_month',        'label' => 'Setengah Bulan / 2 Tier (Cut-Off Tgl 15)',     'desc' => 'Pasang tgl 1–15 bayar 100%, pasang tgl 16–31 bayar 50%.'],
                ['code' => 'weekly_tier',       'label' => 'Mingguan / 4 Tier (100% / 75% / 50% / 25%)',   'desc' => 'Tgl 1–7: 100% • Tgl 8–15: 75% • Tgl 16–23: 50% • Tgl 24–31: 25%.'],
                ['code' => 'cutoff_merge_next', 'label' => 'Gabung ke Bulan Depan (Pro-Rata + 1 Bln Penuh)','desc' => 'Tagihan pertama menggabungkan pro-rata bulan ini + 1 bulan penuh berikutnya.'],
                ['code' => 'round_up_5000',     'label' => 'Harian Presisi + Pembulatan Rp 5.000',         'desc' => 'Hasil pro-rata harian dibulatkan ke atas kelipatan Rp 5.000 (rapi untuk tunai).'],
                ['code' => 'round_up_10000',    'label' => 'Harian Presisi + Pembulatan Rp 10.000',        'desc' => 'Hasil pro-rata harian dibulatkan ke atas kelipatan Rp 10.000.'],
                ['code' => 'full_no_prorata',   'label' => 'Tanpa Pro-Rata (Tetap 100% Penuh)',            'desc' => 'Tidak dihitung pro-rata — pelanggan baru langsung ditagih 100% tarif bulanan.'],
            ],
        ];
    }

    public static function paymentMethodLabel(string $code): string
    {
        return match ($code) {
            'gateway_qris'       => 'QRIS Instan (Payment Gateway)',
            'gateway_va_bca'     => 'BCA Virtual Account',
            'gateway_va_mandiri' => 'Mandiri Virtual Account',
            'gateway_va_bri'     => 'BRI Virtual Account',
            'gateway_va_bni'     => 'BNI Virtual Account',
            'gateway_ewallet'    => 'E-Wallet (DANA/OVO/ShopeePay)',
            'auto_deposit'       => 'Auto-Potong Saldo Deposit',
            'manual_transfer'    => 'Transfer Bank Manual (+ Kode Unik)',
            'collector_cash'     => 'Tunai / Tagih Kolektor Lapangan',
            default              => 'QRIS Instan (Payment Gateway)',
        };
    }

    public static function defaultGatewayChannelForMethod(string $code): ?string
    {
        return match ($code) {
            'gateway_qris'       => 'QRIS',
            'gateway_va_bca'     => 'BCAVA',
            'gateway_va_mandiri' => 'MANDIRIVA',
            'gateway_va_bri'     => 'BRIVA',
            'gateway_va_bni'     => 'BNIVA',
            'gateway_ewallet'    => 'OVO',
            default              => null,
        };
    }

    public function getRules(): array
    {
        $rows = $this->db->query("SELECT setting_key, setting_value FROM settings WHERE setting_group IN ('cycle', 'billing')");
        $m = [];
        foreach ($rows as $r) {
            $m[$r['setting_key']] = $r['setting_value'];
        }
        $defType = $m['cycle_default_type'] ?? 'fixed_date';
        if ($defType === 'fixed') {
            $defType = 'fixed_date';
        }
        $rawDueMode = (string) ($m['cycle_due_mode'] ?? 'fixed_day');
        $dueMode = in_array($rawDueMode, ['fixed_day', 'relative_days'], true) ? $rawDueMode : 'fixed_day';
        $rawPayMode = (string) ($m['cycle_default_payment_mode'] ?? 'prepaid');
        $payMode = in_array($rawPayMode, ['prepaid', 'postpaid'], true) ? $rawPayMode : 'prepaid';
        $isolirTime = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($m['cycle_isolir_time'] ?? ''))
            ? (string) $m['cycle_isolir_time']
            : '23:59';
        $cronTime = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($m['cycle_cron_time'] ?? ''))
            ? (string) $m['cycle_cron_time']
            : '06:00';

        return [
            'cycle_default_type' => $defType,
            'cycle_default_payment_mode' => $payMode,
            'cycle_default_payment_method' => $m['cycle_default_payment_method'] ?? 'gateway_qris',
            'cycle_prorata_mode' => $m['cycle_prorata_mode'] ?? 'daily_exact',
            'cycle_prorata_cutoff_day' => max(1, min(31, (int) ($m['cycle_prorata_cutoff_day'] ?? 25))),
            'cycle_issue_day' => max(1, min(28, (int) ($m['cycle_issue_day'] ?? 1))),
            'cycle_due_mode' => $dueMode,
            'cycle_due_day' => max(1, min(31, (int) ($m['cycle_due_day'] ?? 12))),
            'cycle_due_days_after' => max(1, min(60, (int) ($m['cycle_due_days_after'] ?? 7))),
            'cycle_isolir_time' => $isolirTime,
            'cycle_reminder_h3' => max(1, min(14, (int) ($m['cycle_reminder_h3'] ?? 3))),
            'cycle_grace_days' => max(0, min(30, (int) ($m['cycle_grace_days'] ?? 3))),
            'cycle_late_fee_type' => $m['cycle_late_fee_type'] ?? 'flat',
            'cycle_late_fee_value' => max(0.0, (float) ($m['cycle_late_fee_value'] ?? 15000)),
            'cycle_suspend_after_days' => max(7, min(180, (int) ($m['cycle_suspend_after_days'] ?? 30))),
            'cycle_prorata_enabled' => ($m['cycle_prorata_enabled'] ?? '1') === '1',
            'cycle_auto_deposit_enabled' => ($m['cycle_auto_deposit_enabled'] ?? '1') === '1',
            'cycle_auto_reminder_enabled' => ($m['cycle_auto_reminder_enabled'] ?? '1') === '1',
            'cycle_auto_isolir_enabled' => ($m['cycle_auto_isolir_enabled'] ?? '1') === '1',
            'cycle_auto_suspend_enabled' => ($m['cycle_auto_suspend_enabled'] ?? '1') === '1',
            'cycle_cron_time' => $cronTime,
            'ppn_rate' => max(0.0, (float) ($m['ppn_rate'] ?? 11)),
        ];
    }

    /**
     * Resolve customer/booking PPN policy uniformly across Aktivasi, monthly invoices, and tax reporting.
     * Modes: 'add_ppn' (charge PPN %), 'no_ppn' (0%), or 'inherit' (follow package.ppn_included + global default).
     *
     * @return array{enabled: bool, mode: string, rate: float}
     */
    public static function resolveCustomerPpn(array $row, float $defaultRate = 11.0, ?string $overrideMode = null, ?float $overrideRate = null): array
    {
        $sysRate = round(max(0.0, min(30.0, $defaultRate)), 2);
        $rawMode = ($overrideMode !== null && in_array($overrideMode, ['add_ppn', 'no_ppn', 'inherit'], true))
            ? $overrideMode
            : strtolower(trim((string) ($row['ppn_mode'] ?? 'inherit')));

        if ($rawMode === 'no_ppn') {
            return ['enabled' => false, 'mode' => 'no_ppn', 'rate' => 0.0];
        }
        if ($rawMode === 'add_ppn') {
            $chosen = ($overrideRate !== null)
                ? $overrideRate
                : (isset($row['ppn_rate']) && $row['ppn_rate'] !== '' && $row['ppn_rate'] !== null ? (float) $row['ppn_rate'] : $sysRate);
            $rate = round(max(0.0, min(30.0, $chosen)), 2);
            return ['enabled' => $rate > 0, 'mode' => 'add_ppn', 'rate' => $rate];
        }
        if (!empty($row['ppn_included'])) {
            return ['enabled' => false, 'mode' => 'no_ppn', 'rate' => 0.0];
        }
        return ['enabled' => $sysRate > 0, 'mode' => $sysRate > 0 ? 'add_ppn' : 'no_ppn', 'rate' => $sysRate];
    }

    public function calculateProrata(float $monthlyPrice, string $startDate, float $ppnRate = 11.0, string $mode = 'daily_exact', int $cutoffDay = 25): array
    {
        $ts = strtotime($startDate) ?: time();
        $daysInMonth = (int) date('t', $ts);
        $startDay = (int) date('j', $ts);
        $activeDays = max(1, ($daysInMonth - $startDay) + 1);
        $formulaNote = '';

        switch ($mode) {
            case 'daily_30':
                $ratio = min(1.0, $activeDays / 30);
                $prorataSubtotal = round($monthlyPrice * $ratio);
                $formulaNote = "{$activeDays} hari ÷ 30 hari";
                break;

            case 'half_month':
                $ratio = $startDay <= 15 ? 1.0 : 0.5;
                $prorataSubtotal = round($monthlyPrice * $ratio);
                $formulaNote = $startDay <= 15 ? 'Tgl 1–15 (Tier 100%)' : 'Tgl 16–31 (Tier 50%)';
                break;

            case 'weekly_tier':
                $ratio = $startDay <= 7 ? 1.0 : ($startDay <= 15 ? 0.75 : ($startDay <= 23 ? 0.5 : 0.25));
                $prorataSubtotal = round($monthlyPrice * $ratio);
                $formulaNote = 'Tier Mingguan ' . round($ratio * 100) . '%';
                break;

            case 'cutoff_free_next':
                if ($startDay > $cutoffDay) {
                    $ratio = 0.0;
                    $prorataSubtotal = 0.0;
                    $formulaNote = "Lewat cut-off tgl {$cutoffDay} → Gratis bulan ini";
                } else {
                    $ratio = $activeDays / $daysInMonth;
                    $prorataSubtotal = round($monthlyPrice * $ratio);
                    $formulaNote = "Sebelum cut-off tgl {$cutoffDay} ({$activeDays}/{$daysInMonth}h)";
                }
                break;

            case 'cutoff_merge_next':
                $ratio = ($activeDays / $daysInMonth) + 1.0;
                $prorataSubtotal = round($monthlyPrice * $ratio);
                $formulaNote = "Pro-Rata {$activeDays}/{$daysInMonth}h + 1 Bulan Penuh Berikutnya";
                break;

            case 'round_up_5000':
                $ratio = $activeDays / $daysInMonth;
                $prorataSubtotal = ceil(($monthlyPrice * $ratio) / 5000) * 5000;
                $formulaNote = "{$activeDays}/{$daysInMonth}h dibulatkan ke atas Rp 5.000";
                break;

            case 'round_up_10000':
                $ratio = $activeDays / $daysInMonth;
                $prorataSubtotal = ceil(($monthlyPrice * $ratio) / 10000) * 10000;
                $formulaNote = "{$activeDays}/{$daysInMonth}h dibulatkan ke atas Rp 10.000";
                break;

            case 'full_no_prorata':
                $ratio = 1.0;
                $prorataSubtotal = round($monthlyPrice);
                $formulaNote = 'Tarif penuh 100% (tanpa pro-rata)';
                break;

            case 'daily_exact':
            default:
                $mode = 'daily_exact';
                $ratio = $activeDays / $daysInMonth;
                $prorataSubtotal = round($monthlyPrice * $ratio);
                $formulaNote = "{$activeDays} hari ÷ {$daysInMonth} hari aktual";
                break;
        }

        $tax = round($prorataSubtotal * ($ppnRate / 100));
        $total = $prorataSubtotal + $tax;

        return [
            'mode' => $mode,
            'start_date' => date('Y-m-d', $ts),
            'days_in_month' => $daysInMonth,
            'active_days' => $activeDays,
            'ratio_pct' => round($ratio * 100, 1),
            'formula_note' => $formulaNote,
            'monthly_price' => round($monthlyPrice),
            'prorata_subtotal' => $prorataSubtotal,
            'ppn_rate' => $ppnRate,
            'tax_amount' => $tax,
            'total_amount' => $total,
            'savings' => round($monthlyPrice - $prorataSubtotal),
        ];
    }

    public function compareAllProrataModes(float $monthlyPrice, string $startDate, float $ppnRate = 11.0, int $cutoffDay = 25): array
    {
        $catalog = $this->getOptionsCatalog()['prorata_modes'];
        $rows = [];
        foreach ($catalog as $opt) {
            $calc = $this->calculateProrata($monthlyPrice, $startDate, $ppnRate, $opt['code'], $cutoffDay);
            $calc['label'] = $opt['label'];
            $calc['desc'] = $opt['desc'];
            $rows[] = $calc;
        }
        return $rows;
    }

    /**
     * Compute fixed calendar due date:
     * - If dueDay < issueDay, rolls over into the next calendar month automatically.
     * - Days 29-31 automatically clamp to the last day of shorter months (e.g. Feb 28/29).
     */
    public static function computeFixedCalendarDueDate(string $period, int $issueDay, int $dueDay): string
    {
        $targetMonth = $dueDay < $issueDay
            ? date('Y-m', strtotime($period . '-01 +1 month'))
            : $period;
        $daysInTarget = (int) date('t', strtotime($targetMonth . '-01'));
        $clamped = min($daysInTarget, max(1, $dueDay));
        return $targetMonth . '-' . str_pad((string) $clamped, 2, '0', STR_PAD_LEFT);
    }

    public function resolveDueDateAndMultiplier(string $period, array $customer, array $rules): array
    {
        $mode = $customer['billing_cycle_type'] ?? '';
        if ($mode === '' || $mode === 'inherit' || $mode === 'fixed') {
            $mode = $rules['cycle_default_type'] ?? 'fixed_date';
        }
        $periodTs = strtotime($period . '-01') ?: time();
        $daysInMonth = (int) date('t', $periodTs);
        $globalIssueDay = max(1, min(28, (int) ($rules['cycle_issue_day'] ?? 1)));
        $issueDay = !empty($customer['invoice_issue_day'])
            ? max(1, min(28, (int) $customer['invoice_issue_day']))
            : $globalIssueDay;

        $custDueMode = (string) ($customer['due_mode'] ?? 'inherit');
        $dueMode = ($custDueMode !== '' && $custDueMode !== 'inherit' && in_array($custDueMode, ['fixed_day', 'relative_days'], true))
            ? $custDueMode
            : (string) ($rules['cycle_due_mode'] ?? 'fixed_day');

        $dueDaysAfter = !empty($customer['due_days_after'])
            ? max(1, min(60, (int) $customer['due_days_after']))
            : max(1, min(60, (int) ($rules['cycle_due_days_after'] ?? 7)));

        $globalDueDay = max(1, min(31, (int) ($rules['cycle_due_day'] ?? 12)));
        $custFixedDay = !empty($customer['billing_day'])
            ? max(1, min(31, (int) $customer['billing_day']))
            : $globalDueDay;
        $effectiveFixedDay = ($custDueMode === 'fixed_day' || $mode === 'custom_day') ? $custFixedDay : $globalDueDay;
        $multiplier = 1;

        switch ($mode) {
            case 'anniversary':
                $d = !empty($customer['join_date']) ? (int) date('j', strtotime($customer['join_date'])) : (!empty($customer['billing_day']) ? (int) $customer['billing_day'] : $issueDay);
                $baseIssue = $period . '-' . str_pad((string) min($daysInMonth, max(1, $d)), 2, '0', STR_PAD_LEFT);
                $dueDate = $dueMode === 'relative_days'
                    ? date('Y-m-d', strtotime($baseIssue . " +{$dueDaysAfter} days"))
                    : (($custDueMode === 'fixed_day') ? self::computeFixedCalendarDueDate($period, (int) date('j', strtotime($baseIssue)), $custFixedDay) : $baseIssue);
                break;
            case 'rolling_30':
                $dueDate = date('Y-m-d', strtotime('+30 days'));
                break;
            case 'end_of_month':
                $dueDate = $period . '-' . str_pad((string) $daysInMonth, 2, '0', STR_PAD_LEFT);
                break;
            case 'bi_monthly':
                $multiplier = 2;
                $dueDate = $dueMode === 'relative_days'
                    ? date('Y-m-d', strtotime($period . '-' . str_pad((string) $issueDay, 2, '0', STR_PAD_LEFT) . " +{$dueDaysAfter} days"))
                    : self::computeFixedCalendarDueDate($period, $issueDay, $custFixedDay);
                break;
            case 'quarterly':
                $multiplier = 3;
                $dueDate = $dueMode === 'relative_days'
                    ? date('Y-m-d', strtotime($period . '-' . str_pad((string) $issueDay, 2, '0', STR_PAD_LEFT) . " +{$dueDaysAfter} days"))
                    : self::computeFixedCalendarDueDate($period, $issueDay, $custFixedDay);
                break;
            case 'annual':
                $multiplier = 12;
                $dueDate = $dueMode === 'relative_days'
                    ? date('Y-m-d', strtotime($period . '-' . str_pad((string) $issueDay, 2, '0', STR_PAD_LEFT) . " +{$dueDaysAfter} days"))
                    : self::computeFixedCalendarDueDate($period, $issueDay, $custFixedDay);
                break;
            case 'custom_day':
                $dueDate = $dueMode === 'relative_days'
                    ? date('Y-m-d', strtotime($period . '-' . str_pad((string) $issueDay, 2, '0', STR_PAD_LEFT) . " +{$dueDaysAfter} days"))
                    : self::computeFixedCalendarDueDate($period, $issueDay, $custFixedDay);
                break;
            case 'fixed_date':
            default:
                if ($dueMode === 'relative_days') {
                    $baseIssue = $period . '-' . str_pad((string) min($daysInMonth, $issueDay), 2, '0', STR_PAD_LEFT);
                    $dueDate = date('Y-m-d', strtotime($baseIssue . " +{$dueDaysAfter} days"));
                } else {
                    $dueDate = self::computeFixedCalendarDueDate($period, $issueDay, $effectiveFixedDay);
                }
                break;
        }

        return ['mode' => $mode, 'due_date' => $dueDate, 'multiplier' => $multiplier];
    }

    public function getOverview(?int $popId = null): array
    {
        $rules = $this->getRules();
        $period = date('Y-m');
        $today = date('Y-m-d');
        $h3Date = date('Y-m-d', strtotime("+{$rules['cycle_reminder_h3']} days"));
        $isolirCutoff = date('Y-m-d', strtotime("-{$rules['cycle_grace_days']} days"));
        $suspendCutoff = date('Y-m-d H:i:s', strtotime("-{$rules['cycle_suspend_after_days']} days"));

        $cAnd = $popId ? ' AND c.pop_id = :pid' : '';
        $pArg = $popId ? [':pid' => $popId] : [];

        // Customers eligible to bill in current period who don't have invoice yet (exclude active Pelanggan Gratis)
        $needInvoice = $this->db->query(
            "SELECT c.id, c.customer_code, c.full_name, c.join_date, c.billing_day, c.billing_cycle_type, p.name AS package_name, p.price
             FROM customers c
             JOIN packages p ON p.id = c.package_id
             WHERE c.status IN ('active', 'isolated') AND c.service_type IN ('pppoe', 'hotspot', 'dedicated')
               AND NOT (COALESCE(c.is_free, 0) = 1 AND (c.free_until IS NULL OR c.free_until = '' OR c.free_until >= :td)){$cAnd}
               AND NOT EXISTS (
                 SELECT 1 FROM invoices i
                 WHERE i.customer_id = c.id
                   AND i.status NOT IN ('cancelled', 'void', 'written_off')
                   AND (i.billing_period = :per OR COALESCE(i.notes, '') LIKE :cover_tag)
               )",
            array_merge([':per' => $period, ':cover_tag' => "%[COVER_NEXT:{$period}]%", ':td' => $today], $pArg)
        );

        // Open invoices with customer cycle metadata
        $openInvoices = $this->db->query(
            "SELECT i.*, c.customer_code, c.full_name, c.phone, c.status AS customer_status,
                    c.credit_balance, c.promise_to_pay_until, c.auto_isolir_exempt, c.is_free, c.free_until, c.billing_cycle_type,
                    p.name AS package_name, pop.code AS pop_code
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id
             LEFT JOIN packages p ON p.id = i.package_id
             LEFT JOIN pops pop ON pop.id = c.pop_id
             WHERE i.status IN ('unpaid', 'overdue'){$cAnd}
             ORDER BY i.due_date ASC",
            $pArg
        );

        $queueDeposit = [];
        $queueReminder = [];
        $queueDueToday = [];
        $queueGrace = [];
        $queueIsolir = [];
        $queueShielded = [];

        foreach ($openInvoices as $inv) {
            $daysPastDue = (int) floor((strtotime($today) - strtotime($inv['due_date'])) / 86400);
            $inv['days_past_due'] = $daysPastDue;
            $hasPromise = !empty($inv['promise_to_pay_until']) && $inv['promise_to_pay_until'] >= $today;
            $isFreeActive = (int) ($inv['is_free'] ?? 0) === 1 && (empty($inv['free_until']) || $inv['free_until'] >= $today);
            $isVip = (int) ($inv['auto_isolir_exempt'] ?? 0) === 1 || $isFreeActive;
            $inv['shield_reason'] = $isFreeActive ? 'Pelanggan Gratis (Bebas Isolir)' : ($isVip ? 'VIP Bebas Isolir' : ($hasPromise ? 'Janji Bayar s/d ' . $inv['promise_to_pay_until'] : null));

            if ((float) ($inv['credit_balance'] ?? 0) >= (float) $inv['total_amount']) {
                $queueDeposit[] = $inv;
            }
            if ($inv['due_date'] > $today && $inv['due_date'] <= $h3Date) {
                $queueReminder[] = $inv;
            } elseif ($inv['due_date'] === $today) {
                $queueDueToday[] = $inv;
            } elseif ($daysPastDue > 0 && $inv['due_date'] > $isolirCutoff) {
                $queueGrace[] = $inv;
            } elseif ($inv['due_date'] <= $isolirCutoff && $inv['customer_status'] === 'active') {
                if ($isVip || $hasPromise) {
                    $queueShielded[] = $inv;
                } else {
                    $queueIsolir[] = $inv;
                }
            }
        }

        $isolatedList = $this->db->query(
            "SELECT c.id, c.customer_code, c.full_name, c.phone, c.isolated_at, c.promise_to_pay_until, c.auto_isolir_exempt, p.name AS package_name
             FROM customers c LEFT JOIN packages p ON p.id = c.package_id
             WHERE c.status = 'isolated'{$cAnd} ORDER BY c.isolated_at ASC",
            $pArg
        );
        $readySuspend = array_values(array_filter($isolatedList, fn($c) => !empty($c['isolated_at']) && $c['isolated_at'] <= $suspendCutoff));

        $customersWallet = $this->db->query(
            "SELECT c.id, c.customer_code, c.full_name, c.phone, c.status, c.credit_balance, c.promise_to_pay_until,
                    c.auto_isolir_exempt, c.billing_cycle_type, c.billing_day, p.name AS package_name, p.price
             FROM customers c LEFT JOIN packages p ON p.id = c.package_id
             WHERE c.status != 'terminated'{$cAnd}
             ORDER BY c.credit_balance DESC, c.auto_isolir_exempt DESC, c.promise_to_pay_until DESC, c.id ASC",
            $pArg
        );

        $depositLogs = $this->db->query(
            "SELECT d.*, c.full_name, c.customer_code
             FROM customer_deposit_logs d JOIN customers c ON c.id = d.customer_id
             WHERE 1=1{$cAnd} ORDER BY d.id DESC LIMIT 30",
            $pArg
        );

        $runs = $this->db->query('SELECT * FROM billing_cycle_runs ORDER BY id DESC LIMIT 25');
        foreach ($runs as &$r) {
            $r['details'] = json_decode((string) ($r['details_json'] ?? '[]'), true) ?: [];
        }

        $totalDeposit = array_sum(array_map(fn($c) => (float) ($c['credit_balance'] ?? 0), $customersWallet));
        $vipCount = count(array_filter($customersWallet, fn($c) => (int) ($c['auto_isolir_exempt'] ?? 0) === 1));
        $promiseCount = count(array_filter($customersWallet, fn($c) => !empty($c['promise_to_pay_until']) && $c['promise_to_pay_until'] >= $today));

        return [
            'period' => $period,
            'today' => $today,
            'rules' => $rules,
            'catalog' => $this->getOptionsCatalog(),
            'stages' => [
                ['step' => 1, 'key' => 'issue',    'label' => 'Terbit / Pro-Rata', 'count' => count($needInvoice),    'desc' => 'Pelanggan siap diterbitkan tagihan'],
                ['step' => 2, 'key' => 'deposit',  'label' => 'Auto-Deposit',      'count' => count($queueDeposit),   'desc' => 'Tagihan siap lunas otomatis dari saldo'],
                ['step' => 3, 'key' => 'h3',       'label' => 'Reminder H-3',      'count' => count($queueReminder),  'desc' => 'Jatuh tempo 1–3 hari lagi'],
                ['step' => 4, 'key' => 'h0',       'label' => 'Jatuh Tempo H-0',   'count' => count($queueDueToday),  'desc' => 'Batas bayar hari ini'],
                ['step' => 5, 'key' => 'grace',    'label' => 'Grace / Denda',     'count' => count($queueGrace),     'desc' => 'Masa tenggang & denda otomatis'],
                ['step' => 6, 'key' => 'isolir',   'label' => 'Siap Auto-Isolir',  'count' => count($queueIsolir),    'desc' => 'Melewati grace period (tanpa pelindung)'],
                ['step' => 7, 'key' => 'suspend',  'label' => 'Isolir / Suspend',  'count' => count($isolatedList),   'desc' => count($readySuspend) . ' siap auto-suspend (>30h)'],
            ],
            'summary' => [
                'open_invoices' => count($openInvoices),
                'total_deposit_wallet' => round($totalDeposit),
                'vip_exempt_count' => $vipCount,
                'active_promise_count' => $promiseCount,
                'ready_isolir_count' => count($queueIsolir),
                'shielded_count' => count($queueShielded),
            ],
            'queues' => [
                'need_invoice' => $needInvoice,
                'auto_deposit' => $queueDeposit,
                'reminders' => array_merge($queueReminder, $queueDueToday),
                'grace_and_isolir' => array_merge($queueIsolir, $queueGrace),
                'shielded' => $queueShielded,
                'isolated' => $isolatedList,
            ],
            'customers_wallet' => $customersWallet,
            'deposit_logs' => $depositLogs,
            'runs' => $runs,
            'cron_commands' => [
                'windows_schtasks' => 'schtasks /create /tn "VizBillDailyCycle" /tr "C:\\xampp\\php\\php.exe C:\\xampp\\htdocs\\billing\\cron_billing.php" /sc minute /mo 15',
                'linux_cron' => '*/15 * * * * root /usr/bin/php /var/www/exbillradius/current/cron_billing.php >> /var/log/exradius_cycle.log 2>&1',
                'cli_dry_run' => 'php /var/www/exbillradius/current/cron_billing.php --dry-run',
            ],
        ];
    }

    /**
     * Execute full 7-Stage Smart Daily Billing Cycle (or Dry-Run Simulation)
     */
    public function runDailyCycle(string $period, array $actor, bool $dryRun = false, ?int $popId = null, string $triggerMode = 'manual'): array
    {
        $rules = $this->getRules();
        $today = date('Y-m-d');
        $nowHm = date('H:i');
        $isCron = ($triggerMode === 'cron');
        $runMorningStages = !$isCron || $dryRun || ($nowHm >= (string) ($rules['cycle_cron_time'] ?? '06:00'));
        $h3Date = date('Y-m-d', strtotime("+{$rules['cycle_reminder_h3']} days"));
        $isolirCutoff = date('Y-m-d', strtotime("-{$rules['cycle_grace_days']} days"));
        $suspendCutoff = date('Y-m-d H:i:s', strtotime("-{$rules['cycle_suspend_after_days']} days"));
        $daysInPeriod = (int) date('t', strtotime($period . '-01') ?: time());

        $cAnd = $popId ? ' AND c.pop_id = :pid' : '';
        $pArg = $popId ? [':pid' => $popId] : [];

        $counts = [
            'invoices_generated' => 0,
            'auto_paid_deposit' => 0,
            'reminders_sent' => 0,
            'late_fees_applied' => 0,
            'customers_isolated' => 0,
            'skipped_promise_vip' => 0,
            'customers_suspended' => 0,
        ];
        $logItems = [];

        // STAGE 1: Auto-Issue Missing Monthly Invoices (with Pro-Rata & Anniversary support; skip active Pelanggan Gratis & merged cutoff_merge_next periods)
        $toBill = $runMorningStages ? $this->db->query(
            "SELECT c.*, p.name AS package_name, p.price AS package_price, p.ppn_included
             FROM customers c JOIN packages p ON p.id = c.package_id
             WHERE c.status IN ('active', 'isolated') AND c.service_type IN ('pppoe', 'hotspot', 'dedicated')
               AND NOT (COALESCE(c.is_free, 0) = 1 AND (c.free_until IS NULL OR c.free_until = '' OR c.free_until >= :td)){$cAnd}
               AND NOT EXISTS (
                 SELECT 1 FROM invoices i
                 WHERE i.customer_id = c.id
                   AND i.status NOT IN ('cancelled', 'void', 'written_off')
                   AND (i.billing_period = :per OR COALESCE(i.notes, '') LIKE :cover_tag)
               )",
            array_merge([':per' => $period, ':cover_tag' => "%[COVER_NEXT:{$period}]%", ':td' => $today], $pArg)
        ) : [];
        $ymCompact = str_replace('-', '', $period);

        foreach ($toBill as $c) {
            $dueInfo = $this->resolveDueDateAndMultiplier($period, $c, $rules);
            if ($isCron && !$dryRun) {
                $globalIssueDay = min($daysInPeriod, max(1, (int) ($rules['cycle_issue_day'] ?? 1)));
                $custIssueDay = $dueInfo['mode'] === 'anniversary'
                    ? (!empty($c['join_date']) ? (int) date('j', strtotime((string) $c['join_date'])) : (!empty($c['billing_day']) ? (int) $c['billing_day'] : $globalIssueDay))
                    : (!empty($c['invoice_issue_day']) ? min($daysInPeriod, max(1, (int) $c['invoice_issue_day'])) : $globalIssueDay);
                $targetIssueDate = $period . '-' . str_pad((string) min($daysInPeriod, max(1, $custIssueDay)), 2, '0', STR_PAD_LEFT);
                if ($today < $targetIssueDate) {
                    continue;
                }
            }
            $basePrice = (float) $c['package_price'] * $dueInfo['multiplier'];
            $isProrata = 0;
            $noteExtra = $dueInfo['multiplier'] > 1 ? " (Siklus {$dueInfo['multiplier']} Bulan)" : '';

            // Resolve Pro-Rata mode (customer override or global default; Anniversary mode defaults to no prorata)
            $rawCustProrata = (string) ($c['prorata_mode'] ?? 'inherit');
            $prMode = ($rawCustProrata !== '' && $rawCustProrata !== 'inherit')
                ? $rawCustProrata
                : ($dueInfo['mode'] === 'anniversary' ? 'full_no_prorata' : ($rules['cycle_prorata_enabled'] ? $rules['cycle_prorata_mode'] : 'full_no_prorata'));

            // Apply Pro-Rata if enabled and customer joined during this billing period after day 1
            if ($prMode !== 'full_no_prorata' && !empty($c['join_date']) && str_starts_with($c['join_date'], $period) && (int) date('j', strtotime($c['join_date'])) > 1) {
                $pr = $this->calculateProrata((float) $c['package_price'], $c['join_date'], 0, $prMode, $rules['cycle_prorata_cutoff_day']);
                $basePrice = $pr['prorata_subtotal'];
                $isProrata = 1;
                $noteExtra = " (Pro-Rata: {$pr['formula_note']})";
            }

            // Include one-time Biaya Pasang Baru (PSB) on first invoice if unpaid, not free promo, and NOT already on any active invoice
            $psbFee = 0.0;
            if ((int) ($c['installation_paid'] ?? 1) === 0 && ($c['installation_fee_mode'] ?? 'normal') !== 'free_promo' && (float) ($c['installation_fee'] ?? 0) > 0) {
                $alreadyBilledPsb = $this->db->queryOne(
                    "SELECT id FROM invoices WHERE customer_id = :cid AND COALESCE(installation_fee, 0) > 0 AND status NOT IN ('cancelled', 'void', 'written_off') LIMIT 1",
                    [':cid' => $c['id']]
                );
                if (!$alreadyBilledPsb) {
                    $psbFee = (float) $c['installation_fee'];
                    $noteExtra .= ' + PSB Rp ' . number_format($psbFee, 0, ',', '.');
                }
            }

            $discount = (float) ($c['monthly_discount'] ?? 0);
            $subtotal = max(0, $basePrice - $discount);
            $ppnCfg = self::resolveCustomerPpn($c, (float) ($rules['ppn_rate'] ?? 11));
            $tax = $ppnCfg['enabled'] ? round(($subtotal + $psbFee) * ($ppnCfg['rate'] / 100)) : 0.0;
            $defPayMethod = (!empty($c['default_payment_method']) && $c['default_payment_method'] !== 'inherit')
                ? $c['default_payment_method']
                : $rules['cycle_default_payment_method'];
            $uniqueCode = ($defPayMethod === 'manual_transfer' && ($subtotal + $psbFee) > 0) ? rand(101, 599) : 0;
            $total = $subtotal + $psbFee + $tax + $uniqueCode;
            $dueDate = $dueInfo['due_date'];

            if (!$dryRun) {
                $seq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM invoices')['m'] ?? 0)) + 1001;
                $invNo = "INV/{$ymCompact}/" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
                while ($this->db->queryOne('SELECT id FROM invoices WHERE invoice_no = :n', [':n' => $invNo])) {
                    $seq++;
                    $invNo = "INV/{$ymCompact}/" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
                }
                $newInvId = $this->db->insert('invoices', [
                    'invoice_no' => $invNo,
                    'customer_id' => $c['id'],
                    'package_id' => $c['package_id'],
                    'billing_period' => $period,
                    'issue_date' => $today,
                    'due_date' => $dueDate,
                    'subtotal' => $subtotal,
                    'installation_fee' => $psbFee,
                    'tax_amount' => $tax,
                    'discount_amount' => $discount,
                    'late_fee' => 0,
                    'unique_code' => $uniqueCode,
                    'total_amount' => $total,
                    'paid_amount' => 0,
                    'status' => 'unpaid',
                    'is_prorata' => $isProrata,
                    'reminder_stage' => 0,
                    'notes' => "Tagihan {$c['package_name']} Periode {$period}{$noteExtra}",
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
                if ($isCron && $rules['cycle_auto_reminder_enabled'] && !empty($c['phone'])) {
                    $payLink = app_base_url() . "/pay.php?invoice_id={$newInvId}";
                    $msg = $this->notifier->renderTemplate('INVOICE_NEW', [
                        'nama' => $c['full_name'],
                        'periode' => $period,
                        'invoice_no' => $invNo,
                        'paket' => $c['package_name'],
                        'total' => number_format($total, 0, ',', '.'),
                        'jatuh_tempo' => $dueDate,
                    ]) . "\n\nBayar cepat QRIS/VA: {$payLink}";
                    $this->notifier->sendWhatsApp((int) $c['id'], $c['full_name'], $c['phone'], $msg, 'INVOICE_NEW');
                }
            }
            $counts['invoices_generated']++;
            $logItems[] = ['stage' => 'STAGE 1 • TERBIT', 'msg' => "{$c['full_name']} — Rp " . number_format($total, 0, ',', '.') . $noteExtra . " (JT {$dueDate})"];
        }

        if (!$dryRun) {
            $this->db->execute(
                "UPDATE payment_promises SET status = 'breached' WHERE status = 'active' AND promised_date < :today",
                [':today' => $today]
            );
        }

        // Reload open invoices for Stages 2–6 (termasuk invoice berstatus partial yang masih menunggak sisa)
        $openInvoices = $this->db->query(
            "SELECT i.*, c.full_name, c.phone, c.status AS customer_status, c.credit_balance,
                    c.promise_to_pay_until, c.auto_isolir_exempt, c.is_free, c.free_until, c.isolir_time, p.name AS package_name
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id
             LEFT JOIN packages p ON p.id = i.package_id
             WHERE i.status IN ('unpaid', 'overdue', 'partial'){$cAnd}
             ORDER BY i.due_date ASC, i.id ASC",
            $pArg
        );
        $isolatedCustIds = [];

        foreach ($openInvoices as $inv) {
            $invTotal = (float) $inv['total_amount'];
            $invRemaining = max(0.0, round($invTotal - (float) ($inv['paid_amount'] ?? 0), 2));
            if ($invRemaining <= 0.01) {
                continue;
            }

            // STAGE 2: Auto-Deduct Customer Deposit Wallet (bayar dahulu, potong saldo hanya jika pelunasan berhasil)
            if ($runMorningStages && $rules['cycle_auto_deposit_enabled'] && (float) ($inv['credit_balance'] ?? 0) >= $invRemaining) {
                if (!$dryRun) {
                    try {
                        $this->billing->payInvoice(
                            (int) $inv['id'],
                            'Auto-Deduct Saldo Deposit',
                            'Smart Billing Cycle',
                            $actor['full_name'] ?? 'Auto Cycle',
                            'Lunas otomatis dari Saldo Deposit',
                            (int) ($actor['id'] ?? 1),
                            $invRemaining,
                            'validated',
                            ['source_type' => 'admin']
                        );
                        $freshBalRow = $this->db->queryOne('SELECT credit_balance FROM customers WHERE id = :id', [':id' => $inv['customer_id']]);
                        $newBal = max(0.0, round((float) ($freshBalRow['credit_balance'] ?? $inv['credit_balance']) - $invRemaining, 2));
                        $this->db->update('customers', ['credit_balance' => $newBal], 'id = :id', [':id' => $inv['customer_id']]);
                        $this->db->insert('customer_deposit_logs', [
                            'customer_id' => $inv['customer_id'],
                            'tx_type' => 'auto_deduct',
                            'amount' => -$invRemaining,
                            'balance_after' => $newBal,
                            'reference' => $inv['invoice_no'],
                            'notes' => "Auto-Pay tagihan {$inv['invoice_no']} dari Saldo Deposit",
                            'actor_name' => $actor['full_name'] ?? 'VizBill Cycle Engine',
                            'created_at' => date('Y-m-d H:i:s'),
                        ]);
                        $counts['auto_paid_deposit']++;
                        $logItems[] = ['stage' => 'STAGE 2 • AUTO-DEPOSIT', 'msg' => "{$inv['full_name']} ({$inv['invoice_no']}) lunas otomatis Rp " . number_format($invRemaining, 0, ',', '.')];
                        continue;
                    } catch (\Throwable $depErr) {
                        $logItems[] = ['stage' => 'STAGE 2 • SKIP DEPOSIT', 'msg' => "{$inv['full_name']} ({$inv['invoice_no']}) ditunda: {$depErr->getMessage()}"];
                    }
                } else {
                    $counts['auto_paid_deposit']++;
                    $logItems[] = ['stage' => 'STAGE 2 • AUTO-DEPOSIT', 'msg' => "{$inv['full_name']} ({$inv['invoice_no']}) lunas otomatis Rp " . number_format($invRemaining, 0, ',', '.')];
                    continue;
                }
            }

            // STAGE 3 & 4: Smart Reminders (H-3 and H-0)
            $remStage = (int) ($inv['reminder_stage'] ?? 0);
            if ($runMorningStages && $rules['cycle_auto_reminder_enabled'] && !empty($inv['phone'])) {
                $payLink = app_base_url() . "/pay.php?invoice_id={$inv['id']}";
                if ($inv['due_date'] > $today && $inv['due_date'] <= $h3Date && $remStage < 1) {
                    if (!$dryRun) {
                        $msg = $this->notifier->renderTemplate('REMINDER_DUE', [
                            'nama' => $inv['full_name'], 'invoice_no' => $inv['invoice_no'],
                            'total' => number_format($invRemaining, 0, ',', '.'), 'jatuh_tempo' => $inv['due_date'],
                            'link_portal' => $payLink,
                        ]) . "\n\nBayar cepat QRIS/VA: {$payLink}";
                        $this->notifier->sendWhatsApp((int) $inv['customer_id'], $inv['full_name'], $inv['phone'], $msg, 'CYCLE_H3');
                        $this->db->update('invoices', ['reminder_stage' => 1], 'id = :id', [':id' => $inv['id']]);
                    }
                    $counts['reminders_sent']++;
                    $logItems[] = ['stage' => 'STAGE 3 • REMINDER H-3', 'msg' => "WA Pengingat ke {$inv['full_name']} ({$inv['invoice_no']}, JT {$inv['due_date']})"];
                } elseif ($inv['due_date'] === $today && $remStage < 2) {
                    if (!$dryRun) {
                        $msg = "Halo *{$inv['full_name']}*, tagihan internet *{$inv['invoice_no']}* (Rp " . number_format($invRemaining, 0, ',', '.') . ") jatuh tempo *HARI INI*. Bayar instan via QRIS/VA: {$payLink}";
                        $this->notifier->sendWhatsApp((int) $inv['customer_id'], $inv['full_name'], $inv['phone'], $msg, 'CYCLE_H0');
                        $this->db->update('invoices', ['reminder_stage' => 2], 'id = :id', [':id' => $inv['id']]);
                    }
                    $counts['reminders_sent']++;
                    $logItems[] = ['stage' => 'STAGE 4 • JATUH TEMPO H-0', 'msg' => "WA Peringatan Hari-H ke {$inv['full_name']} ({$inv['invoice_no']})"];
                }
            }

            // STAGE 5: Overdue Status & Smart Late Fee (Anti-Double-Charge; pertahankan status partial)
            if ($inv['due_date'] < $today) {
                $needsOverdue = $inv['status'] === 'unpaid';
                $needsFee = (float) ($inv['late_fee'] ?? 0) <= 0 && $rules['cycle_late_fee_value'] > 0;
                if ($needsOverdue || $needsFee) {
                    $feeVal = $needsFee
                        ? ($rules['cycle_late_fee_type'] === 'percent' ? round(((float) $inv['subtotal']) * ($rules['cycle_late_fee_value'] / 100)) : $rules['cycle_late_fee_value'])
                        : 0;
                    if (!$dryRun) {
                        $nextStatus = $inv['status'] === 'partial' ? 'partial' : 'overdue';
                        $this->db->update('invoices', [
                            'status' => $nextStatus,
                            'late_fee' => (float) $inv['late_fee'] + $feeVal,
                            'total_amount' => $invTotal + $feeVal,
                        ], 'id = :id', [':id' => $inv['id']]);
                    }
                    if ($feeVal > 0) {
                        $counts['late_fees_applied']++;
                        $logItems[] = ['stage' => 'STAGE 5 • DENDA', 'msg' => "{$inv['full_name']} ({$inv['invoice_no']}) +denda Rp " . number_format($feeVal, 0, ',', '.')];
                    }
                }
            }

            // STAGE 6: Smart Auto-Isolir (with VIP Exempt, Pelanggan Gratis, Jam Isolir WIB, Dedup Pelanggan & Promise-to-Pay Shield)
            $cid = (int) $inv['customer_id'];
            if ($rules['cycle_auto_isolir_enabled'] && $inv['customer_status'] === 'active' && !isset($isolatedCustIds[$cid]) && $inv['due_date'] <= $isolirCutoff) {
                $effIsolirTime = (!empty($inv['isolir_time']) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $inv['isolir_time']))
                    ? (string) $inv['isolir_time']
                    : (string) ($rules['cycle_isolir_time'] ?? '23:59');
                if ($inv['due_date'] === $isolirCutoff && $nowHm < $effIsolirTime) {
                    continue;
                }
                $isFreeActive = (int) ($inv['is_free'] ?? 0) === 1 && (empty($inv['free_until']) || $inv['free_until'] >= $today);
                $isVip = (int) ($inv['auto_isolir_exempt'] ?? 0) === 1 || $isFreeActive;
                $hasPromise = !empty($inv['promise_to_pay_until']) && $inv['promise_to_pay_until'] >= $today;

                $isolatedCustIds[$cid] = true;
                if ($isVip || $hasPromise) {
                    $counts['skipped_promise_vip']++;
                    $reason = $isFreeActive ? 'Pelanggan Gratis (Bebas Isolir)' : ($isVip ? 'VIP Bebas Isolir' : "Janji Bayar s/d {$inv['promise_to_pay_until']}");
                    $logItems[] = ['stage' => 'STAGE 6 • DILEWATI', 'msg' => "{$inv['full_name']} dilindungi ({$reason})"];
                } else {
                    if (!$dryRun) {
                        $this->billing->isolateCustomer($cid, $actor, "Smart Cycle Auto-Isolir ({$inv['invoice_no']} lewat grace {$rules['cycle_grace_days']}h)");
                    }
                    $counts['customers_isolated']++;
                    $logItems[] = ['stage' => 'STAGE 6 • AUTO-ISOLIR', 'msg' => "{$inv['full_name']} → ISOLIR-EXPIRED + CoA PoD 3799 ({$inv['invoice_no']})"];
                }
            }
        }

        // STAGE 7B: Auto-Resume Pelanggan Cuti (Stop Sementara yang sudah sampai resume_date)
        $dueResume = $this->db->query(
            "SELECT c.id, c.full_name, c.pppoe_username, c.resume_date
             FROM customers c
             WHERE c.status = 'suspended' AND c.resume_date IS NOT NULL AND c.resume_date != '' AND c.resume_date <= :td{$cAnd}",
            array_merge([':td' => $today], $pArg)
        );
        foreach ($dueResume as $dr) {
            if (!$dryRun) {
                $this->billing->syncCustomerRadiusState((int) $dr['id'], 'active', 'Auto-Resume Cuti', true);
                $this->db->update('customers', [
                    'status' => 'active',
                    'is_online' => 0,
                    'current_rx_mbps' => 0,
                    'current_tx_mbps' => 0,
                    'suspended_at' => null,
                    'resume_date' => null,
                    'suspend_reason' => '',
                ], 'id = :id', [':id' => $dr['id']]);
            }
            $logItems[] = ['stage' => 'STAGE 7B • AUTO-RESUME CUTI', 'msg' => "{$dr['full_name']} otomatis aktif kembali (jadwal cuti selesai {$dr['resume_date']})"];
        }

        // STAGE 7C: Auto-Expire Masa Gratis Berbatas Waktu (free_until < today -> kembali ke pelanggan berbayar)
        $expiredFree = $this->db->query(
            "SELECT c.id, c.full_name, c.free_until, c.free_category
             FROM customers c
             WHERE COALESCE(c.is_free, 0) = 1 AND c.free_until IS NOT NULL AND c.free_until != '' AND c.free_until < :td{$cAnd}",
            array_merge([':td' => $today], $pArg)
        );
        foreach ($expiredFree as $ef) {
            if (!$dryRun) {
                $this->db->update('customers', [
                    'is_free' => 0,
                    'auto_isolir_exempt' => 0,
                ], 'id = :id', [':id' => $ef['id']]);
            }
            $logItems[] = ['stage' => 'STAGE 7C • MASA GRATIS SELESAI', 'msg' => "{$ef['full_name']} ({$ef['free_category']}) berakhir masa gratis {$ef['free_until']} → kembali berbayar"];
        }

        // STAGE 7: Auto-Suspend (Isolated >= N days -> Suspended)
        if ($rules['cycle_auto_suspend_enabled']) {
            $longIsolated = $this->db->query(
                "SELECT c.id, c.full_name, c.pppoe_username, c.isolated_at
                 FROM customers c
                 WHERE c.status = 'isolated' AND c.isolated_at IS NOT NULL AND c.isolated_at <= :cut{$cAnd}",
                array_merge([':cut' => $suspendCutoff], $pArg)
            );
            foreach ($longIsolated as $li) {
                if (!$dryRun) {
                    $this->db->update('customers', ['status' => 'suspended', 'is_online' => 0], 'id = :id', [':id' => $li['id']]);
                    $this->billing->syncCustomerRadiusState((int) $li['id'], 'suspended', 'Auto-Suspend melewati isolir', true);
                }
                $counts['customers_suspended']++;
                $logItems[] = ['stage' => 'STAGE 7 • AUTO-SUSPEND', 'msg' => "{$li['full_name']} terisolir > {$rules['cycle_suspend_after_days']} hari → Suspended"];
            }
        }

        $sfxRun = strtoupper(substr(md5(uniqid('', true)), 0, 4));
        $runCode = 'CYC-' . date('Ymd-His') . '-' . $sfxRun . ($dryRun ? '-SIM' : '');
        $runRecord = array_merge($counts, [
            'run_code' => $runCode,
            'trigger_mode' => $triggerMode,
            'is_dry_run' => $dryRun ? 1 : 0,
            'period' => $period,
            'pop_id' => $popId,
            'actor_name' => $actor['full_name'] ?? 'VizBill Cron',
            'details_json' => json_encode(array_slice($logItems, 0, 60), JSON_UNESCAPED_UNICODE),
            'executed_at' => date('Y-m-d H:i:s'),
        ]);
        $hasActivity = ($counts['invoices_generated'] + $counts['auto_paid_deposit'] + $counts['reminders_sent']
            + $counts['late_fees_applied'] + $counts['customers_isolated'] + $counts['skipped_promise_vip']
            + $counts['customers_suspended']) > 0 || !empty($logItems);
        if (!$isCron || $dryRun || $hasActivity) {
            $this->db->insert('billing_cycle_runs', $runRecord);
            $this->auth->audit(
                isset($actor['id']) ? (int) $actor['id'] : null,
                $actor['full_name'] ?? 'VizBill Cron',
                $dryRun ? 'CYCLE_DRY_RUN' : 'CYCLE_EXECUTE',
                ($dryRun ? '[DRY-RUN] ' : '') . "Siklus Penagihan {$period}: {$counts['invoices_generated']} terbit, {$counts['auto_paid_deposit']} auto-deposit, {$counts['reminders_sent']} WA, {$counts['late_fees_applied']} denda, {$counts['customers_isolated']} isolir, {$counts['skipped_promise_vip']} dilindungi."
            );
        }

        $runRecord['details'] = $logItems;
        return $runRecord;
    }

    public function topupDeposit(int $customerId, float $amount, string $notes, array $actor, string $method = 'Transfer Bank'): array
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Nominal top-up deposit harus lebih dari 0.');
        }
        $c = $this->db->queryOne('SELECT id, full_name, credit_balance FROM customers WHERE id = :id', [':id' => $customerId]);
        if (!$c) {
            throw new \RuntimeException('Pelanggan tidak ditemukan.');
        }
        $cleanMethod = mb_substr(trim($method) ?: 'Transfer Bank', 0, 60);
        $newBal = round((float) ($c['credit_balance'] ?? 0) + $amount, 2);
        $this->db->update('customers', ['credit_balance' => $newBal], 'id = :id', [':id' => $customerId]);

        $ref = 'DEP-' . date('YmdHis') . '-' . rand(10, 99);
        $this->db->insert('customer_deposit_logs', [
            'customer_id'    => $customerId,
            'tx_type'        => 'topup',
            'amount'         => $amount,
            'balance_after'  => $newBal,
            'reference'      => $ref,
            'payment_method' => $cleanMethod,
            'notes'          => $notes ?: 'Top-up Saldo Deposit Pelanggan',
            'actor_name'     => $actor['full_name'],
            'created_at'     => date('Y-m-d H:i:s'),
        ]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'DEPOSIT_TOPUP', "Top-up saldo {$c['full_name']} +Rp " . number_format($amount, 0, ',', '.') . " ({$cleanMethod})", 'customer', $customerId);
        return ['customer' => $c['full_name'], 'balance_after' => $newBal, 'reference' => $ref, 'payment_method' => $cleanMethod];
    }

    public function setPromiseToPay(int $customerId, ?string $untilDate, array $actor, string $serviceAction = 'keep'): array
    {
        $c = $this->db->queryOne('SELECT id, full_name, status FROM customers WHERE id = :id', [':id' => $customerId]);
        if (!$c) {
            throw new \RuntimeException('Pelanggan tidak ditemukan.');
        }
        $sa = in_array(strtolower(trim($serviceAction)), ['on', 'off', 'keep'], true) ? strtolower(trim($serviceAction)) : 'keep';
        $val = ($untilDate !== null && trim($untilDate) !== '') ? trim($untilDate) : null;
        if ($sa === 'off') {
            $this->db->update('customers', ['promise_to_pay_until' => null], 'id = :id', [':id' => $customerId]);
            if (($c['status'] ?? '') === 'active') {
                $this->billing->isolateCustomer($customerId, $actor, 'Janji Bayar (Internet Dimatikan s/d Pelunasan)');
            }
            $this->auth->audit((int) ($actor['id'] ?? 1), $actor['full_name'] ?? 'Admin', 'PROMISE_TO_PAY', "Janji Bayar {$c['full_name']} (Internet Mati / Terisolir s/d Lunas)", 'customer', $customerId);
            return ['customer' => $c['full_name'], 'promise_to_pay_until' => null, 'service_action' => 'off'];
        }

        $this->db->update('customers', ['promise_to_pay_until' => $val], 'id = :id', [':id' => $customerId]);
        if ($sa === 'on' && $val !== null && ($c['status'] ?? '') === 'isolated') {
            $this->billing->activateCustomer($customerId, $actor);
        }
        $actNote = $sa === 'on' ? ' • Internet Nyala (Auto Un-Isolir)' : '';
        $this->auth->audit((int) ($actor['id'] ?? 1), $actor['full_name'] ?? 'Admin', 'PROMISE_TO_PAY', $val ? "Set Janji Bayar {$c['full_name']} s/d {$val} (tunda auto-isolir{$actNote})" : "Hapus Janji Bayar {$c['full_name']}", 'customer', $customerId);
        return ['customer' => $c['full_name'], 'promise_to_pay_until' => $val, 'service_action' => $sa];
    }

    public function toggleVipExempt(int $customerId, bool $exempt, array $actor): array
    {
        $c = $this->db->queryOne('SELECT id, full_name FROM customers WHERE id = :id', [':id' => $customerId]);
        if (!$c) {
            throw new \RuntimeException('Pelanggan tidak ditemukan.');
        }
        $this->db->update('customers', ['auto_isolir_exempt' => $exempt ? 1 : 0], 'id = :id', [':id' => $customerId]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'VIP_EXEMPT', ($exempt ? 'Aktifkan' : 'Nonaktifkan') . " VIP Bebas Isolir untuk {$c['full_name']}", 'customer', $customerId);
        return ['customer' => $c['full_name'], 'auto_isolir_exempt' => $exempt];
    }
}
