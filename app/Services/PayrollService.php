<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

/**
 * EXRadius Smart HR, Payroll, BPJS, Incentives & Auto-Disbursement Engine.
 * Synchronizes seamlessly with Booking PSB, SLA Tickets, Collector Payments,
 * Master Data (Employees & Positions), and Global Cashbook / Expenses.
 */
class PayrollService
{
    public const PROVIDERS = ['manual', 'flip', 'xendit', 'duitku'];

    private Database $db;
    private Auth $auth;
    private ?NotificationService $notifier;

    public function __construct(Database $db, Auth $auth, ?NotificationService $notifier = null)
    {
        $this->db = $db;
        $this->auth = $auth;
        $this->notifier = $notifier;
    }

    private function getSetting(string $key, string $default = ''): string
    {
        $row = $this->db->queryOne('SELECT setting_value FROM settings WHERE setting_key = :k', [':k' => $key]);
        return $row ? (string) $row['setting_value'] : $default;
    }

    private function setSetting(string $key, string $value, string $group = 'payroll'): void
    {
        $now = date('Y-m-d H:i:s');
        $ex = $this->db->queryOne('SELECT setting_key FROM settings WHERE setting_key = :k', [':k' => $key]);
        if ($ex) {
            $this->db->update('settings', ['setting_value' => $value, 'updated_at' => $now], 'setting_key = :k', [':k' => $key]);
        } else {
            $this->db->insert('settings', ['setting_key' => $key, 'setting_value' => $value, 'setting_group' => $group, 'updated_at' => $now]);
        }
    }

    public function sanitizePeriod(string $period): string
    {
        $p = trim($period);
        return preg_match('/^\d{4}-\d{2}$/', $p) ? $p : date('Y-m');
    }

    /**
     * PPh 21 TER progressive estimation compatible with Indonesian PMK 168/2023 bands.
     */
    public function estimatePph21Ter(float $grossSalary, string $ptkp = 'TK/0'): float
    {
        $catB = in_array($ptkp, ['K/0', 'K/1', 'K/2', 'TK/2', 'TK/3'], true);
        $catC = $ptkp === 'K/3';
        $threshold = $catC ? 6600000.0 : ($catB ? 6200000.0 : 5400000.0);
        if ($grossSalary <= $threshold) {
            return 0.0;
        }
        if ($grossSalary <= 7500000.0) {
            $rate = $catC ? 0.0025 : ($catB ? 0.005 : 0.0075);
        } elseif ($grossSalary <= 10000000.0) {
            $rate = $catC ? 0.01 : ($catB ? 0.015 : 0.02);
        } elseif ($grossSalary <= 15000000.0) {
            $rate = $catC ? 0.025 : ($catB ? 0.03 : 0.035);
        } else {
            $rate = 0.06;
        }
        return round($grossSalary * $rate, 0);
    }

    public function getSettings(): array
    {
        $provider = $this->getSetting('payroll_disburse_provider', 'manual');
        if (!in_array($provider, self::PROVIDERS, true)) {
            $provider = 'manual';
        }
        $flipKey = $this->getSetting('payroll_flip_secret_key', '');
        $xenditKey = $this->getSetting('payroll_xendit_secret_key', '');
        $duitkuKey = $this->getSetting('payroll_duitku_api_key', '');

        $cutoffDay = max(1, min(28, (int) $this->getSetting('payroll_cutoff_day', '1')));
        $payDay = max(1, min(28, (int) $this->getSetting('payroll_pay_day', '13')));
        $payoutMode = $this->getSetting('payroll_incentive_payout_mode', 'monthly_payroll');
        if (!in_array($payoutMode, ['monthly_payroll', 'instant_finance'], true)) {
            $payoutMode = 'monthly_payroll';
        }
        $rosterMode = $this->getSetting('payroll_roster_mode', 'strict');
        if (!in_array($rosterMode, ['strict', 'flexible'], true)) {
            $rosterMode = 'strict';
        }

        return [
            'disburse_provider' => $provider,
            'flip_secret_key' => $flipKey,
            'flip_secret_masked' => $flipKey !== '' ? str_repeat('•', 8) . substr($flipKey, -4) : '',
            'flip_env' => $this->getSetting('payroll_flip_env', 'sandbox'),
            'flip_validation_token' => $this->getSetting('payroll_flip_validation_token', ''),
            'flip_auto_disburse' => $this->getSetting('payroll_flip_auto_disburse', '0') === '1',
            'xendit_secret_key' => $xenditKey,
            'xendit_secret_masked' => $xenditKey !== '' ? str_repeat('•', 8) . substr($xenditKey, -4) : '',
            'xendit_env' => $this->getSetting('payroll_xendit_env', 'sandbox'),
            'xendit_callback_token' => $this->getSetting('payroll_xendit_callback_token', ''),
            'xendit_auto_disburse' => $this->getSetting('payroll_xendit_auto_disburse', '0') === '1',
            'duitku_merchant_code' => $this->getSetting('payroll_duitku_merchant_code', ''),
            'duitku_api_key' => $duitkuKey,
            'duitku_api_masked' => $duitkuKey !== '' ? str_repeat('•', 8) . substr($duitkuKey, -4) : '',
            'duitku_env' => $this->getSetting('payroll_duitku_env', 'sandbox'),
            'duitku_auto_disburse' => $this->getSetting('payroll_duitku_auto_disburse', '0') === '1',
            'cutoff_day' => $cutoffDay,
            'pay_day' => $payDay,
            'incentive_payout_mode' => $payoutMode,
            'default_slip_memo' => $this->getSetting('payroll_default_slip_memo', 'Terima kasih atas dedikasi dan kerja keras Anda.'),
            'auto_attendance_deduction' => $this->getSetting('payroll_auto_attendance_deduction', '1') === '1',
            'roster_mode' => $rosterMode,
            'bpjs_ks_emp_pct' => (float) $this->getSetting('bpjs_ks_emp_pct', '1.0'),
            'bpjs_ks_comp_pct' => (float) $this->getSetting('bpjs_ks_comp_pct', '4.0'),
            'bpjs_tk_emp_pct' => (float) $this->getSetting('bpjs_tk_emp_pct', '2.0'),
            'bpjs_tk_comp_pct' => (float) $this->getSetting('bpjs_tk_comp_pct', '3.7'),
            'bpjs_salary_cap_ks' => (float) $this->getSetting('bpjs_salary_cap_ks', '12000000'),
            'webhook_urls' => [
                'flip' => 'api.php?action=payroll_disburse_webhook&provider=flip',
                'xendit' => 'api.php?action=payroll_disburse_webhook&provider=xendit',
                'duitku' => 'api.php?action=payroll_disburse_webhook&provider=duitku',
            ],
        ];
    }

    public function saveSettings(array $in, array $actor): array
    {
        if (isset($in['disburse_provider'])) {
            $p = strtolower(trim((string) $in['disburse_provider']));
            if (in_array($p, self::PROVIDERS, true)) {
                $this->setSetting('payroll_disburse_provider', $p);
            }
        }
        $mapStrings = [
            'flip_env' => 'payroll_flip_env',
            'flip_validation_token' => 'payroll_flip_validation_token',
            'xendit_env' => 'payroll_xendit_env',
            'xendit_callback_token' => 'payroll_xendit_callback_token',
            'duitku_merchant_code' => 'payroll_duitku_merchant_code',
            'duitku_env' => 'payroll_duitku_env',
            'default_slip_memo' => 'payroll_default_slip_memo',
        ];
        foreach ($mapStrings as $inKey => $dbKey) {
            if (array_key_exists($inKey, $in)) {
                $this->setSetting($dbKey, trim((string) $in[$inKey]));
            }
        }
        foreach (['flip_secret_key' => 'payroll_flip_secret_key', 'xendit_secret_key' => 'payroll_xendit_secret_key', 'duitku_api_key' => 'payroll_duitku_api_key'] as $inKey => $dbKey) {
            if (array_key_exists($inKey, $in)) {
                $val = trim((string) $in[$inKey]);
                if ($val === '' || !str_contains($val, '•')) {
                    $this->setSetting($dbKey, $val);
                }
            }
        }
        foreach ([
            'flip_auto_disburse' => 'payroll_flip_auto_disburse',
            'xendit_auto_disburse' => 'payroll_xendit_auto_disburse',
            'duitku_auto_disburse' => 'payroll_duitku_auto_disburse',
            'auto_attendance_deduction' => 'payroll_auto_attendance_deduction',
        ] as $inKey => $dbKey) {
            if (array_key_exists($inKey, $in)) {
                $this->setSetting($dbKey, !empty($in[$inKey]) ? '1' : '0');
            }
        }
        if (isset($in['cutoff_day'])) {
            $this->setSetting('payroll_cutoff_day', (string) max(1, min(28, (int) $in['cutoff_day'])));
        }
        if (isset($in['pay_day'])) {
            $this->setSetting('payroll_pay_day', (string) max(1, min(28, (int) $in['pay_day'])));
        }
        if (isset($in['incentive_payout_mode']) && in_array($in['incentive_payout_mode'], ['monthly_payroll', 'instant_finance'], true)) {
            $this->setSetting('payroll_incentive_payout_mode', (string) $in['incentive_payout_mode']);
        }
        if (isset($in['roster_mode']) && in_array($in['roster_mode'], ['strict', 'flexible'], true)) {
            $this->setSetting('payroll_roster_mode', (string) $in['roster_mode']);
        }
        foreach (['bpjs_ks_emp_pct', 'bpjs_ks_comp_pct', 'bpjs_tk_emp_pct', 'bpjs_tk_comp_pct', 'bpjs_salary_cap_ks'] as $numKey) {
            if (isset($in[$numKey]) && is_numeric($in[$numKey])) {
                $this->setSetting($numKey, (string) max(0, (float) $in[$numKey]));
            }
        }

        $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'PAYROLL_SETTINGS_SAVE', 'Simpan pengaturan payroll, BPJS & auto-transfer', 'settings', 0);
        return $this->getSettings();
    }

    public function testDisbursementProvider(string $provider): array
    {
        $p = strtolower(trim($provider));
        $cfg = $this->getSettings();
        if ($p === 'manual') {
            return ['ok' => true, 'provider' => 'manual', 'mode' => 'Manual Cash/Bank', 'balance' => null, 'message' => 'Mode Manual Cash/Bank aktif tanpa gateway eksternal.'];
        }
        if ($p === 'flip') {
            $key = $cfg['flip_secret_key'];
            if ($key === '') {
                throw new \RuntimeException('Secret API Key Flip for Business belum diisi.');
            }
            if (!function_exists('curl_init')) {
                throw new \RuntimeException('Ekstensi PHP cURL belum aktif untuk menghubungi API Flip.');
            }
            $ep = $cfg['flip_env'] === 'production'
                ? 'https://bigflip.id/api/v2/general/balance'
                : 'https://bigflip.id/big_sandbox_api/v2/general/balance';
            $ch = curl_init($ep);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_HTTPHEADER => ['Authorization: Basic ' . base64_encode($key . ':')],
            ]);
            $resp = curl_exec($ch);
            $err = curl_error($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $j = json_decode((string) $resp, true);
            if ($resp !== false && $code >= 200 && $code < 300 && is_array($j) && array_key_exists('balance', $j)) {
                $bal = (float) $j['balance'];
                return ['ok' => true, 'provider' => 'flip', 'env' => $cfg['flip_env'], 'balance' => $bal, 'message' => 'Koneksi API Flip (' . strtoupper($cfg['flip_env']) . ') terverifikasi • Saldo: Rp ' . number_format($bal, 0, ',', '.') . '.'];
            }
            throw new \RuntimeException('Gagal verifikasi API Flip: ' . ($j['errors'][0]['message'] ?? ($j['message'] ?? ($err ?: "HTTP {$code}"))));
        }
        if ($p === 'xendit') {
            $key = $cfg['xendit_secret_key'];
            if ($key === '') {
                throw new \RuntimeException('Secret API Key Xendit (XenDisburse) belum diisi.');
            }
            if (!function_exists('curl_init')) {
                throw new \RuntimeException('Ekstensi PHP cURL belum aktif untuk menghubungi API Xendit.');
            }
            $ch = curl_init('https://api.xendit.co/balance');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_HTTPHEADER => ['Authorization: Basic ' . base64_encode($key . ':')],
            ]);
            $resp = curl_exec($ch);
            $err = curl_error($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $j = json_decode((string) $resp, true);
            if ($resp !== false && $code >= 200 && $code < 300 && isset($j['balance'])) {
                $bal = (float) $j['balance'];
                return ['ok' => true, 'provider' => 'xendit', 'env' => $cfg['xendit_env'], 'balance' => $bal, 'message' => 'Koneksi API Xendit (' . strtoupper($cfg['xendit_env']) . ') terverifikasi • Saldo: Rp ' . number_format($bal, 0, ',', '.') . '.'];
            }
            throw new \RuntimeException('Gagal verifikasi API Xendit: ' . ($j['message'] ?? ($err ?: "HTTP {$code}")));
        }
        if ($p === 'duitku') {
            if ($cfg['duitku_merchant_code'] === '' || $cfg['duitku_api_key'] === '') {
                throw new \RuntimeException('Merchant Code dan API Key Duitku Disbursement wajib diisi.');
            }
            return ['ok' => true, 'provider' => 'duitku', 'env' => $cfg['duitku_env'], 'balance' => null, 'message' => 'Kredensial Duitku Disbursement (' . strtoupper($cfg['duitku_env']) . ') tersimpan siap pakai.'];
        }
        throw new \RuntimeException('Provider auto-transfer tidak dikenali.');
    }

    // ==================== MASTER KATEGORI INSENTIF & POTONGAN ====================

    public function listCategories(array $filters = []): array
    {
        $type = trim((string) ($filters['adj_type'] ?? 'all'));
        $q = strtolower(trim((string) ($filters['q'] ?? '')));

        $all = $this->db->query('SELECT * FROM payroll_categories ORDER BY is_active DESC, id ASC');
        $total = count($all);
        $incCount = 0;
        $dedCount = 0;
        $activeCount = 0;
        $items = [];

        foreach ($all as $c) {
            if (($c['adj_type'] ?? '') === 'incentive') $incCount++;
            else $dedCount++;
            if ((int) ($c['is_active'] ?? 1) === 1) $activeCount++;

            if ($type !== 'all' && ($c['adj_type'] ?? '') !== $type) continue;
            if ($q !== '') {
                $hay = strtolower(($c['code'] ?? '') . ' ' . ($c['name'] ?? '') . ' ' . ($c['description'] ?? ''));
                if (!str_contains($hay, $q)) continue;
            }
            $c['id'] = (int) $c['id'];
            $c['default_amount'] = (float) ($c['default_amount'] ?? 0);
            $c['is_active'] = (int) ($c['is_active'] ?? 1);
            $items[] = $c;
        }

        return [
            'summary' => [
                'total' => $total,
                'incentive_count' => $incCount,
                'deduction_count' => $dedCount,
                'active_count' => $activeCount,
            ],
            'items' => $items,
        ];
    }

    public function saveCategory(array $in, array $actor): array
    {
        $id = !empty($in['id']) ? (int) $in['id'] : null;
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 140);
        if ($name === '') {
            throw new \RuntimeException('Nama Kategori Insentif/Potongan wajib diisi.');
        }
        $adjType = in_array(($in['adj_type'] ?? ''), ['incentive', 'deduction'], true) ? (string) $in['adj_type'] : 'incentive';
        $calcMode = in_array(($in['calc_mode'] ?? ''), ['manual', 'auto'], true) ? (string) $in['calc_mode'] : 'manual';
        $defaultAmt = max(0.0, (float) ($in['default_amount'] ?? 0));
        $desc = trim((string) ($in['description'] ?? ''));
        $isActive = array_key_exists('is_active', $in) ? (!empty($in['is_active']) ? 1 : 0) : 1;
        $now = date('Y-m-d H:i:s');

        $dup = $id
            ? $this->db->queryOne('SELECT id FROM payroll_categories WHERE LOWER(name) = LOWER(:n) AND id != :id', [':n' => $name, ':id' => $id])
            : $this->db->queryOne('SELECT id FROM payroll_categories WHERE LOWER(name) = LOWER(:n)', [':n' => $name]);
        if ($dup) {
            throw new \RuntimeException("Kategori '{$name}' sudah terdaftar.");
        }

        if ($id) {
            $ex = $this->db->queryOne('SELECT * FROM payroll_categories WHERE id = :id', [':id' => $id]);
            if (!$ex) throw new \RuntimeException('Kategori tidak ditemukan.');
            $this->db->update('payroll_categories', [
                'name' => $name,
                'adj_type' => $adjType,
                'calc_mode' => $calcMode,
                'default_amount' => $defaultAmt,
                'description' => $desc,
                'is_active' => $isActive,
                'updated_at' => $now,
            ], 'id = :id', [':id' => $id]);
            $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'PAYROLL_CAT_UPDATE', "Update kategori payroll {$name}", 'payroll_category', $id);
            return $this->db->queryOne('SELECT * FROM payroll_categories WHERE id = :id', [':id' => $id]) ?: [];
        }

        $prefix = $adjType === 'incentive' ? 'CAT-INC-' : 'CAT-DED-';
        $code = $prefix . strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name), 0, 8)) . '-' . random_int(10, 99);
        while ($this->db->queryOne('SELECT id FROM payroll_categories WHERE code = :c', [':c' => $code])) {
            $code = $prefix . random_int(1000, 9999);
        }
        $newId = $this->db->insert('payroll_categories', [
            'code' => $code,
            'name' => $name,
            'adj_type' => $adjType,
            'calc_mode' => $calcMode,
            'default_amount' => $defaultAmt,
            'description' => $desc,
            'is_active' => $isActive,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'PAYROLL_CAT_CREATE', "Tambah kategori payroll {$name}", 'payroll_category', $newId);
        return $this->db->queryOne('SELECT * FROM payroll_categories WHERE id = :id', [':id' => $newId]) ?: [];
    }

    public function toggleCategory(int $id, array $actor): array
    {
        $row = $this->db->queryOne('SELECT * FROM payroll_categories WHERE id = :id', [':id' => $id]);
        if (!$row) throw new \RuntimeException('Kategori tidak ditemukan.');
        $next = (int) ($row['is_active'] ?? 1) === 1 ? 0 : 1;
        $this->db->update('payroll_categories', ['is_active' => $next, 'updated_at' => date('Y-m-d H:i:s')], 'id = :id', [':id' => $id]);
        $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'PAYROLL_CAT_TOGGLE', "Toggle status kategori {$row['name']} -> {$next}", 'payroll_category', $id);
        return $this->db->queryOne('SELECT * FROM payroll_categories WHERE id = :id', [':id' => $id]) ?: [];
    }

    public function deleteCategory(int $id, array $actor): void
    {
        $row = $this->db->queryOne('SELECT * FROM payroll_categories WHERE id = :id', [':id' => $id]);
        if (!$row) throw new \RuntimeException('Kategori tidak ditemukan.');
        $this->db->execute('DELETE FROM payroll_categories WHERE id = :id', [':id' => $id]);
        $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'PAYROLL_CAT_DELETE', "Hapus kategori {$row['name']}", 'payroll_category', $id);
    }

    // ==================== AUTO INCENTIVE ENGINE SYNC ====================

    /**
     * Deterministically synchronize automatic performance incentives & rules
     * from SLA Tickets, Collector Payments & fixed monthly rules without duplicates.
     */
    public function syncAutoAdjustments(string $period, ?int $popScope = null): int
    {
        $period = $this->sanitizePeriod($period);
        $settings = $this->getSettings();
        $defaultStatus = $settings['incentive_payout_mode'] === 'instant_finance' ? 'ready_finance' : 'pending_payroll';
        $rules = $this->db->query('SELECT * FROM payroll_auto_rules WHERE is_active = 1');
        if (!$rules) return 0;

        $emps = $this->db->query(
            'SELECT e.*, p.code AS pop_code FROM employees e LEFT JOIN pops p ON p.id = e.pop_id WHERE e.status = :st'
            . ($popScope ? ' AND (e.pop_id = :pid OR e.pop_id IS NULL)' : ''),
            $popScope ? [':st' => 'active', ':pid' => $popScope] : [':st' => 'active']
        );
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $created = 0;

        // Index resolved SLA tickets by assigned_to lowercase in this period
        $slaByName = [];
        foreach ($this->db->query(
            "SELECT t.id, t.ticket_no, t.customer_id, t.assigned_to, COALESCE(t.resolved_at, t.created_at) AS rdt
             FROM tickets t WHERE t.status IN ('resolved', 'closed') AND substr(COALESCE(t.resolved_at, t.created_at), 1, 7) = :per",
            [':per' => $period]
        ) as $t) {
            $k = strtolower(trim((string) ($t['assigned_to'] ?? '')));
            if ($k !== '') $slaByName[$k][] = $t;
        }

        // Index validated payments by collector/received_by in this period
        $colByName = [];
        foreach ($this->db->query(
            "SELECT pay.received_by, SUM(pay.amount) AS total_amt, COUNT(*) AS tx_cnt
             FROM payments pay
             WHERE COALESCE(pay.validation_status, 'validated') = 'validated'
               AND substr(COALESCE(pay.validated_at, pay.paid_at), 1, 7) = :per
             GROUP BY pay.received_by",
            [':per' => $period]
        ) as $pc) {
            $k = strtolower(trim((string) ($pc['received_by'] ?? '')));
            if ($k !== '') {
                $colByName[$k] = ['amount' => (float) ($pc['total_amt'] ?? 0), 'count' => (int) ($pc['tx_cnt'] ?? 0)];
            }
        }

        foreach ($rules as $rule) {
            if (($rule['adj_type'] ?? '') === 'deduction' && !$settings['auto_attendance_deduction'] && str_contains(strtolower((string) ($rule['category'] ?? '')), 'absensi')) {
                continue;
            }
            $mode = (string) ($rule['trigger_mode'] ?? 'fixed_monthly');
            $rate = (float) ($rule['amount_or_rate'] ?? 0);
            if ($rate <= 0) continue;

            foreach ($emps as $emp) {
                if (!$this->ruleAppliesToEmployee($rule, $emp)) continue;
                $eid = (int) $emp['id'];
                $empLow = strtolower(trim((string) ($emp['full_name'] ?? '')));
                $areaLabel = trim((string) ($emp['area_name'] ?: ($emp['pop_code'] ?? '')));
                $ruleKey = 'AUTO_' . (int) $rule['id'] . '_EMP_' . $eid . '_' . $period;

                $existing = $this->db->queryOne(
                    'SELECT id, payout_status FROM payroll_adjustments WHERE employee_id = :eid AND rule_key = :rk LIMIT 1',
                    [':eid' => $eid, ':rk' => $ruleKey]
                );
                if ($existing && ($existing['payout_status'] ?? '') === 'disbursed') {
                    continue;
                }

                $qty = 0.0;
                $amt = 0.0;
                $title = (string) $rule['name'];
                $notes = (string) ($rule['notes'] ?? '');

                if ($mode === 'fixed_monthly') {
                    $qty = 1.0;
                    $amt = $rate;
                } elseif ($mode === 'per_sla_ticket') {
                    $tList = $slaByName[$empLow] ?? [];
                    $qty = (float) count($tList);
                    if ($qty <= 0) continue;
                    $amt = round($qty * $rate, 0);
                    $title = "{$rule['name']} ({$qty} Tiket Resolved)";
                } elseif ($mode === 'collector_pct') {
                    $col = $colByName[$empLow] ?? null;
                    if (!$col || $col['amount'] < (float) ($rule['threshold_min'] ?? 0)) continue;
                    $qty = (float) $col['count'];
                    $amt = round($col['amount'] * ($rate / 100.0), 0);
                    if ($amt <= 0) continue;
                    $title = "Komisi Kolektor {$rate}% ({$col['count']} Setoran)";
                    $notes = "Total setoran tervalidasi Rp " . number_format($col['amount'], 0, ',', '.');
                } else {
                    continue; // PSB fees are pushed deterministically on activation by BookingService
                }

                $adjType = (string) ($rule['adj_type'] ?? 'incentive');
                $statusVal = $adjType === 'deduction' ? 'pending_payroll' : $defaultStatus;

                if ($existing) {
                    $this->db->update('payroll_adjustments', [
                        'qty' => $qty,
                        'unit_rate' => $rate,
                        'amount' => $amt,
                        'title' => $title,
                        'notes' => $notes,
                        'updated_at' => $now,
                    ], 'id = :id', [':id' => (int) $existing['id']]);
                } else {
                    $this->db->insert('payroll_adjustments', [
                        'employee_id' => $eid,
                        'period' => $period,
                        'tx_date' => $today,
                        'adj_type' => $adjType,
                        'category' => (string) ($rule['category'] ?? 'Lainnya'),
                        'title' => $title,
                        'amount' => $amt,
                        'notes' => $notes,
                        'source_mode' => 'auto',
                        'rule_id' => (int) $rule['id'],
                        'rule_key' => $ruleKey,
                        'qty' => $qty,
                        'unit_rate' => $rate,
                        'area_name' => $areaLabel,
                        'payout_status' => $statusVal,
                        'created_by' => 'System Auto-Engine',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $created++;
                }
            }
        }
        return $created;
    }

    private function ruleAppliesToEmployee(array $rule, array $emp): bool
    {
        if (!empty($rule['pop_id']) && (int) $rule['pop_id'] !== (int) ($emp['pop_id'] ?? 0)) {
            return false;
        }
        $scope = (string) ($rule['target_scope'] ?? 'all');
        if ($scope === 'employee') {
            return (int) ($rule['target_employee_id'] ?? 0) === (int) $emp['id'];
        }
        if ($scope === 'position') {
            return (int) ($rule['target_position_id'] ?? 0) === (int) ($emp['position_id'] ?? 0);
        }
        if ($scope === 'department') {
            return strcasecmp(trim((string) ($rule['target_department'] ?? '')), trim((string) ($emp['department'] ?? ''))) === 0;
        }
        return true;
    }

    // ==================== 1. GAJI, INSENTIF & BPJS ====================

    public function getPayrollOverview(string $period, ?int $popScope = null, array $filters = []): array
    {
        $period = $this->sanitizePeriod($period);
        $this->syncAutoAdjustments($period, $popScope);

        $settings = $this->getSettings();
        $ksEmpPct = $settings['bpjs_ks_emp_pct'];
        $ksCompPct = $settings['bpjs_ks_comp_pct'];
        $tkEmpPct = $settings['bpjs_tk_emp_pct'];
        $tkCompPct = $settings['bpjs_tk_comp_pct'];
        $ksCap = $settings['bpjs_salary_cap_ks'] > 0 ? $settings['bpjs_salary_cap_ks'] : 12000000.0;

        $empsRaw = $this->db->query(
            'SELECT e.*, p.code AS pop_code, p.name AS pop_name,
                    u.username AS login_username, u.role AS login_role, u.is_active AS login_active, u.email AS login_email
             FROM employees e
             LEFT JOIN pops p ON p.id = e.pop_id
             LEFT JOIN users u ON u.id = e.user_id
             WHERE COALESCE(e.status, "active") != "terminated"'
            . ($popScope ? ' AND (e.pop_id = :pid OR e.pop_id IS NULL)' : '')
            . ' ORDER BY e.full_name ASC',
            $popScope ? [':pid' => $popScope] : []
        );

        // Existing payroll slips for the period indexed by employee_id
        $slipsByEmp = [];
        foreach ($this->db->query('SELECT * FROM payrolls WHERE period = :per ORDER BY id DESC', [':per' => $period]) as $sl) {
            $eid = (int) $sl['employee_id'];
            if (!isset($slipsByEmp[$eid])) {
                $slipsByEmp[$eid] = $sl;
            }
        }

        // Pending adjustments in this period (or unpaid prior kasbon/incentive tagged to period)
        $adjsByEmp = [];
        foreach ($this->db->query('SELECT * FROM payroll_adjustments WHERE period = :per ORDER BY id DESC', [':per' => $period]) as $aj) {
            $adjsByEmp[(int) $aj['employee_id']][] = $aj;
        }

        $q = strtolower(trim((string) ($filters['q'] ?? '')));
        $roleFilter = trim((string) ($filters['position'] ?? 'all'));

        $positionsSet = [];
        $allItems = [];
        $kpiNet = 0.0;
        $kpiBpjsEmp = 0.0;
        $kpiBpjsComp = 0.0;
        $ksCount = 0;
        $tkCount = 0;
        $waitingCount = 0;
        $paidCount = 0;

        foreach ($empsRaw as $e) {
            $eid = (int) $e['id'];
            $pos = trim((string) ($e['position'] ?: ($e['department'] ?: 'Staf')));
            $positionsSet[$pos] = ($positionsSet[$pos] ?? 0) + 1;

            $slip = $slipsByEmp[$eid] ?? null;
            $isPaid = $slip && ($slip['status'] ?? '') === 'paid';

            $base = (float) ($e['base_salary'] ?? 0);
            $allowances = (float) ($e['position_allowance'] ?? 0)
                + (float) ($e['transport_allowance'] ?? 0)
                + (float) ($e['meal_allowance'] ?? 0);

            $ksOn = (int) ($e['bpjs_ks_active'] ?? 0) === 1;
            $tkOn = (int) ($e['bpjs_tk_active'] ?? 0) === 1;
            if ($ksOn) $ksCount++;
            if ($tkOn) $tkCount++;

            $ksBasis = min($base > 0 ? $base : 0, $ksCap);
            $eKsPct = (float) ($e['bpjs_kesehatan_pct'] ?? $ksEmpPct);
            $eTkPct = (float) ($e['bpjs_tk_pct'] ?? $tkEmpPct);

            $bpjsKsEmp = $ksOn ? round($ksBasis * ($eKsPct / 100.0), 0) : 0.0;
            $bpjsKsComp = $ksOn ? round($ksBasis * ($ksCompPct / 100.0), 0) : 0.0;
            $bpjsTkEmp = $tkOn ? round($base * ($eTkPct / 100.0), 0) : 0.0;
            $bpjsTkComp = $tkOn ? round($base * ($tkCompPct / 100.0), 0) : 0.0;

            $incManual = 0.0;
            $incAuto = 0.0;
            $dedManual = 0.0;
            $dedAuto = 0.0;
            $alreadyPaidInc = 0.0;

            foreach (($adjsByEmp[$eid] ?? []) as $aj) {
                $amt = (float) ($aj['amount'] ?? 0);
                $isDisb = ($aj['payout_status'] ?? '') === 'disbursed';
                if (($aj['adj_type'] ?? '') === 'incentive') {
                    if ($isPaid) {
                        if ((int) ($aj['payroll_id'] ?? 0) === (int) ($slip['id'] ?? -1)) {
                            if (($aj['source_mode'] ?? 'manual') === 'auto') $incAuto += $amt;
                            else $incManual += $amt;
                        } else {
                            $alreadyPaidInc += $amt;
                        }
                    } else {
                        if ($isDisb) {
                            $alreadyPaidInc += $amt;
                        } elseif (($aj['source_mode'] ?? 'manual') === 'auto') {
                            $incAuto += $amt;
                        } else {
                            $incManual += $amt;
                        }
                    }
                } else {
                    if ($isPaid) {
                        if ((int) ($aj['payroll_id'] ?? 0) === (int) ($slip['id'] ?? -1)) {
                            if (($aj['source_mode'] ?? 'manual') === 'auto') $dedAuto += $amt;
                            else $dedManual += $amt;
                        }
                    } else {
                        if (!$isDisb) {
                            if (($aj['source_mode'] ?? 'manual') === 'auto') $dedAuto += $amt;
                            else $dedManual += $amt;
                        }
                    }
                }
            }

            if ($isPaid && $slip) {
                $base = (float) $slip['base_salary'];
                $allowances = (float) $slip['allowances_total'];
                $bpjsEmp = (float) $slip['bpjs_deduction'];
                $bpjsComp = (float) ($slip['bpjs_ks_company'] ?? 0) + (float) ($slip['bpjs_tk_company'] ?? 0);
                $incTotal = (float) $slip['smart_isp_incentive'] + (float) $slip['manual_incentives_total'];
                $dedOther = (float) $slip['manual_deductions_total'];
                $pph21 = (float) $slip['pph21_deduction'];
                $net = (float) $slip['net_salary'];
            } else {
                $bpjsEmp = $bpjsKsEmp + $bpjsTkEmp;
                $bpjsComp = $bpjsKsComp + $bpjsTkComp;
                $incTotal = $incManual + $incAuto;
                $dedOther = $dedManual + $dedAuto;
                $gross = $base + $allowances + $incTotal;
                $pph21 = 0.0; // Kept clean in slip summary unless PTKP threshold applies
                $net = max(0.0, round($gross - $bpjsEmp - $dedOther - $pph21, 0));
            }

            $kpiNet += $net;
            $kpiBpjsEmp += $bpjsEmp;
            $kpiBpjsComp += $bpjsComp;
            if ($isPaid) $paidCount++;
            else $waitingCount++;

            if ($roleFilter !== 'all' && $pos !== $roleFilter) continue;
            if ($q !== '') {
                $hay = strtolower("{$e['full_name']} {$e['employee_code']} {$pos} {$e['bank_name']} {$e['bank_account']} {$e['area_name']}");
                if (!str_contains($hay, $q)) continue;
            }

            $allItems[] = [
                'employee_id' => $eid,
                'employee_code' => (string) $e['employee_code'],
                'user_id' => !empty($e['user_id']) ? (int) $e['user_id'] : null,
                'username' => (string) ($e['login_username'] ?? ''),
                'user_role' => (string) ($e['login_role'] ?? ''),
                'user_active' => isset($e['login_active']) ? ((int) $e['login_active'] === 1) : null,
                'email' => (string) (($e['email'] ?? '') ?: ($e['login_email'] ?? '')),
                'full_name' => (string) $e['full_name'],
                'position' => $pos,
                'department' => (string) ($e['department'] ?? ''),
                'area_name' => (string) ($e['area_name'] ?: ($e['pop_code'] ?? '')),
                'pop_id' => $e['pop_id'] ? (int) $e['pop_id'] : null,
                'bank_name' => (string) ($e['bank_name'] ?: '-'),
                'bank_account' => (string) ($e['bank_account'] ?: '-'),
                'bank_holder' => (string) ($e['bank_holder'] ?: $e['full_name']),
                'phone' => (string) ($e['phone'] ?? ''),
                'bpjs_ks_active' => $ksOn,
                'bpjs_tk_active' => $tkOn,
                'bpjs_ks_pct' => $eKsPct,
                'bpjs_tk_pct' => $eTkPct,
                'base_salary' => $base,
                'allowances_total' => $allowances,
                'inc_manual' => $incManual,
                'inc_auto' => $incAuto,
                'inc_total' => $incTotal,
                'inc_already_disbursed' => $alreadyPaidInc,
                'ded_manual' => $dedManual,
                'ded_auto' => $dedAuto,
                'ded_other' => $dedOther,
                'bpjs_ks_emp' => $bpjsKsEmp,
                'bpjs_tk_emp' => $bpjsTkEmp,
                'bpjs_emp_total' => $bpjsEmp,
                'bpjs_ks_comp' => $bpjsKsComp,
                'bpjs_tk_comp' => $bpjsTkComp,
                'bpjs_comp_total' => $bpjsComp,
                'pph21' => $pph21,
                'net_salary' => $net,
                'status' => $isPaid ? 'paid' : 'waiting',
                'slip_id' => $slip ? (int) $slip['id'] : null,
                'slip_no' => $slip ? (string) $slip['slip_no'] : null,
                'paid_at' => $slip ? (string) ($slip['paid_at'] ?? '') : '',
                'disburse_provider' => $slip ? (string) ($slip['disburse_provider'] ?? 'manual') : $settings['disburse_provider'],
            ];
        }

        $cashAccounts = $this->db->query('SELECT id, name, account_type, bank_name, is_default FROM cash_accounts WHERE is_active = 1 ORDER BY is_default DESC, id ASC');
        $pops = $this->db->query('SELECT id, code, name FROM pops ORDER BY id ASC');
        $positions = $this->db->query('SELECT id, name, department, default_base_salary FROM job_positions ORDER BY hierarchy_rank ASC, name ASC');
        $unlinkedUsers = $this->db->query(
            'SELECT u.id, u.username, u.full_name, u.email, u.role, u.pop_id
             FROM users u
             LEFT JOIN employees e ON e.user_id = u.id
             WHERE e.id IS NULL AND u.is_active = 1'
            . ($popScope ? ' AND (u.pop_id = :pid OR u.pop_id IS NULL)' : '')
            . ' ORDER BY u.full_name ASC',
            $popScope ? [':pid' => $popScope] : []
        );

        return [
            'period' => $period,
            'summary' => [
                'total_staff' => count($empsRaw),
                'waiting_count' => $waitingCount,
                'paid_count' => $paidCount,
                'total_net_salary' => $kpiNet,
                'total_bpjs_emp' => $kpiBpjsEmp,
                'total_bpjs_comp' => $kpiBpjsComp,
                'total_bpjs_all' => $kpiBpjsEmp + $kpiBpjsComp,
                'ks_count' => $ksCount,
                'tk_count' => $tkCount,
            ],
            'position_counts' => $positionsSet,
            'items' => $allItems,
            'settings' => $settings,
            'cash_accounts' => $cashAccounts,
            'pops' => $pops,
            'positions' => $positions,
            'unlinked_users' => $unlinkedUsers,
        ];
    }

    public function saveEmployeeConfig(array $in, array $actor, ?int $popScope = null): array
    {
        $id = !empty($in['employee_id']) ? (int) $in['employee_id'] : (!empty($in['id']) ? (int) $in['id'] : null);
        $fullName = mb_substr(trim((string) ($in['full_name'] ?? '')), 0, 140);
        if (!$id && $fullName === '') {
            throw new \RuntimeException('Nama lengkap karyawan wajib diisi.');
        }

        $now = date('Y-m-d H:i:s');
        $base = max(0.0, (float) ($in['base_salary'] ?? 0));
        $posAllow = max(0.0, (float) ($in['position_allowance'] ?? 0));
        $transAllow = max(0.0, (float) ($in['transport_allowance'] ?? 0));
        $mealAllow = max(0.0, (float) ($in['meal_allowance'] ?? 0));
        $ksOn = !empty($in['bpjs_ks_active']) ? 1 : 0;
        $tkOn = !empty($in['bpjs_tk_active']) ? 1 : 0;
        $ksPct = max(0.0, min(10.0, (float) ($in['bpjs_kesehatan_pct'] ?? 1.0)));
        $tkPct = max(0.0, min(15.0, (float) ($in['bpjs_tk_pct'] ?? 2.0)));
        $popId = $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : 1);

        // Optional 2-way sync: create new login account or link existing user account
        $resolvedUserId = null;
        if (!empty($in['link_user_id'])) {
            $uId = (int) $in['link_user_id'];
            $uRow = $this->db->queryOne('SELECT id, pop_id FROM users WHERE id = :id', [':id' => $uId]);
            $alreadyClaimed = $this->db->queryOne('SELECT id FROM employees WHERE user_id = :uid' . ($id ? ' AND id != :eid' : ''), $id ? [':uid' => $uId, ':eid' => $id] : [':uid' => $uId]);
            if ($uRow && !$alreadyClaimed) {
                $resolvedUserId = $uId;
            }
        } elseif (!empty($in['create_login'])) {
            $actorRole = (string) ($actor['role'] ?? '');
            if (!in_array($actorRole, ['superadmin', 'admin'], true)) {
                throw new \RuntimeException('Hanya Admin / Superadmin yang dapat membuat akun login aplikasi.');
            }
            $uname = trim((string) ($in['login_username'] ?? ''));
            $uemail = trim((string) ($in['login_email'] ?? ''));
            $upass = (string) ($in['login_password'] ?? '');
            if ($uname === '' || $uemail === '' || strlen($upass) < 6) {
                throw new \RuntimeException('Username, email, dan password minimal 6 karakter wajib diisi untuk membuat akun login.');
            }
            $dupU = $this->db->queryOne('SELECT id FROM users WHERE LOWER(username) = LOWER(:u) OR LOWER(email) = LOWER(:e)', [':u' => $uname, ':e' => $uemail]);
            if ($dupU) {
                throw new \RuntimeException("Username '{$uname}' atau email '{$uemail}' sudah terdaftar.");
            }
            \App\Core\TenantContext::checkQuota($this->db, 'users');

            $isGlobalSuper = ($actorRole === 'superadmin' && empty($actor['pop_id']));
            $rawRole = (string) ($in['login_role'] ?? 'technician');
            if ($rawRole === 'superadmin' && !$isGlobalSuper) {
                throw new \RuntimeException('Hanya Superadmin Pusat yang dapat membuat akun Superadmin.');
            }
            $allRoles = array_keys(\App\Core\Auth::DEFAULT_ROLES);
            $allowedRoles = $isGlobalSuper
                ? $allRoles
                : array_values(array_diff($allRoles, ['superadmin']));
            $role = in_array($rawRole, $allowedRoles, true) ? $rawRole : 'technician';

            $resolvedUserId = $this->db->insert('users', [
                'username' => $uname,
                'full_name' => $fullName !== '' ? $fullName : $uname,
                'email' => $uemail,
                'password_hash' => password_hash($upass, PASSWORD_BCRYPT),
                'role' => $role,
                'phone' => trim((string) ($in['phone'] ?? '')),
                'pop_id' => $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : null),
                'avatar_color' => '#00d4ff',
                'is_active' => 1,
                'created_at' => $now,
            ]);
            $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'USER_CREATE', "Membuat akun login {$uname} saat tambah/edit karyawan", 'user', $resolvedUserId);
        }

        if ($id) {
            $ex = $this->db->queryOne('SELECT * FROM employees WHERE id = :id', [':id' => $id]);
            if (!$ex) throw new \RuntimeException('Data karyawan tidak ditemukan.');
            if ($popScope && !empty($ex['pop_id']) && (int) $ex['pop_id'] !== $popScope) {
                throw new \RuntimeException('Akses ditolak: karyawan ini milik POP lain.');
            }
            $upd = [
                'full_name' => $fullName !== '' ? $fullName : (string) $ex['full_name'],
                'position' => trim((string) ($in['position'] ?? $ex['position'])),
                'department' => trim((string) ($in['department'] ?? $ex['department'])),
                'area_name' => trim((string) ($in['area_name'] ?? $ex['area_name'] ?? '')),
                'phone' => trim((string) ($in['phone'] ?? $ex['phone'] ?? '')),
                'pop_id' => $popId,
                'bank_name' => strtoupper(trim((string) ($in['bank_name'] ?? $ex['bank_name'] ?? 'BCA'))),
                'bank_account' => trim((string) ($in['bank_account'] ?? $ex['bank_account'] ?? '')),
                'bank_holder' => trim((string) ($in['bank_holder'] ?? $ex['bank_holder'] ?? '')),
                'base_salary' => $base,
                'position_allowance' => $posAllow,
                'transport_allowance' => $transAllow,
                'meal_allowance' => $mealAllow,
                'bpjs_ks_active' => $ksOn,
                'bpjs_tk_active' => $tkOn,
                'bpjs_kesehatan_pct' => $ksPct,
                'bpjs_tk_pct' => $tkPct,
                'ptkp_status' => trim((string) ($in['ptkp_status'] ?? $ex['ptkp_status'] ?? 'TK/0')),
            ];
            if ($resolvedUserId) {
                $upd['user_id'] = $resolvedUserId;
                if (!empty($in['login_email'])) {
                    $upd['email'] = trim((string) $in['login_email']);
                }
            }
            $this->db->update('employees', $upd, 'id = :id', [':id' => $id]);
            $linkedUid = (int) ($upd['user_id'] ?? $ex['user_id'] ?? 0);
            if ($linkedUid > 0) {
                $this->db->update('users', ['full_name' => $upd['full_name'], 'phone' => $upd['phone']], 'id = :uid', [':uid' => $linkedUid]);
            }
            $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'EMP_PAYROLL_UPDATE', "Update gaji/BPJS/rekening {$upd['full_name']}", 'employee', $id);
            return $this->db->queryOne('SELECT * FROM employees WHERE id = :id', [':id' => $id]) ?: [];
        }

        $seq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM employees')['m'] ?? 0)) + 1;
        $code = 'EMP-' . date('Y') . '-' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
        while ($this->db->queryOne('SELECT id FROM employees WHERE employee_code = :c', [':c' => $code])) {
            $seq++;
            $code = 'EMP-' . date('Y') . '-' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
        }
        $newId = $this->db->insert('employees', [
            'employee_code' => $code,
            'user_id' => $resolvedUserId,
            'full_name' => $fullName,
            'email' => trim((string) ($in['login_email'] ?? ($in['email'] ?? ''))),
            'phone' => trim((string) ($in['phone'] ?? '')),
            'department' => trim((string) ($in['department'] ?? (($role ?? '') === 'sales' ? 'Sales & Marketing' : 'Teknisi Lapangan'))),
            'position' => trim((string) ($in['position'] ?? (($role ?? '') === 'sales' ? 'Sales / Marketing' : 'Teknisi'))),
            'employment_type' => trim((string) ($in['employment_type'] ?? 'Tetap')),
            'pop_id' => $popId,
            'area_name' => trim((string) ($in['area_name'] ?? '')),
            'bank_name' => strtoupper(trim((string) ($in['bank_name'] ?? 'BCA'))),
            'bank_account' => trim((string) ($in['bank_account'] ?? '')),
            'bank_holder' => trim((string) ($in['bank_holder'] ?? $fullName)),
            'base_salary' => $base,
            'position_allowance' => $posAllow,
            'transport_allowance' => $transAllow,
            'meal_allowance' => $mealAllow,
            'bpjs_ks_active' => $ksOn,
            'bpjs_tk_active' => $tkOn,
            'bpjs_kesehatan_pct' => $ksPct,
            'bpjs_tk_pct' => $tkPct,
            'ptkp_status' => trim((string) ($in['ptkp_status'] ?? 'TK/0')),
            'join_date' => date('Y-m-d'),
            'status' => 'active',
            'created_at' => $now,
        ]);
        $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'EMP_CREATE', "Tambah karyawan {$fullName} ({$code})", 'employee', $newId);
        return $this->db->queryOne('SELECT * FROM employees WHERE id = :id', [':id' => $newId]) ?: [];
    }

    public function saveQuickBaseSalary(int $empId, float $baseSalary, array $actor): array
    {
        $ex = $this->db->queryOne('SELECT id, full_name FROM employees WHERE id = :id', [':id' => $empId]);
        if (!$ex) throw new \RuntimeException('Karyawan tidak ditemukan.');
        $val = max(0.0, round($baseSalary, 0));
        $this->db->update('employees', ['base_salary' => $val], 'id = :id', [':id' => $empId]);
        $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'EMP_BASE_SALARY_EDIT', "Ubah gaji pokok {$ex['full_name']} -> Rp " . number_format($val, 0, ',', '.'), 'employee', $empId);
        return ['employee_id' => $empId, 'base_salary' => $val];
    }

    public function getSlipDetail(int $empId, string $period): array
    {
        $period = $this->sanitizePeriod($period);
        $ov = $this->getPayrollOverview($period, null, []);
        $row = null;
        foreach ($ov['items'] as $it) {
            if ((int) $it['employee_id'] === $empId) {
                $row = $it;
                break;
            }
        }
        if (!$row) throw new \RuntimeException('Karyawan tidak ditemukan.');

        $adjs = $this->db->query(
            'SELECT * FROM payroll_adjustments WHERE employee_id = :eid AND period = :per ORDER BY id DESC',
            [':eid' => $empId, ':per' => $period]
        );
        $incLines = [];
        $dedLines = [];
        foreach ($adjs as $aj) {
            $isThisSlip = $row['status'] === 'paid' && (int) ($aj['payroll_id'] ?? 0) === (int) ($row['slip_id'] ?? -1);
            $isPending = ($aj['payout_status'] ?? '') !== 'disbursed';
            if (!$isThisSlip && !$isPending) continue;
            if (($aj['adj_type'] ?? '') === 'incentive') $incLines[] = $aj;
            else $dedLines[] = $aj;
        }

        return [
            'period' => $period,
            'employee' => $row,
            'incentive_lines' => $incLines,
            'deduction_lines' => $dedLines,
            'memo' => $ov['settings']['default_slip_memo'],
            'pay_day' => $ov['settings']['pay_day'],
            'cutoff_day' => $ov['settings']['cutoff_day'],
        ];
    }

    /**
     * Remove orphaned auto/PSB incentives not tied to any active/non-terminated customer.
     */
    public function cleanupOrphanIncentives(?string $period, ?int $popScope, array $actor): array
    {
        $sql = "SELECT a.*, e.pop_id AS emp_pop_id FROM payroll_adjustments a JOIN employees e ON e.id = a.employee_id WHERE a.adj_type = 'incentive' AND COALESCE(a.payout_status, 'pending_payroll') != 'disbursed'";
        $params = [];
        if ($period !== null && $period !== '' && $period !== 'all') {
            $sql .= ' AND a.period = :per';
            $params[':per'] = $this->sanitizePeriod($period);
        }
        if ($popScope) {
            $sql .= ' AND (e.pop_id = :pid OR e.pop_id IS NULL)';
            $params[':pid'] = $popScope;
        }

        $rows = $this->db->query($sql, $params);
        $validCustIds = [];
        $validCustCodes = [];
        foreach ($this->db->query("SELECT id, customer_code FROM customers WHERE status != 'terminated'") as $c) {
            $validCustIds[(int) $c['id']] = true;
            if (!empty($c['customer_code'])) $validCustCodes[strtoupper((string) $c['customer_code'])] = true;
        }

        $removed = 0;
        $removedAmount = 0.0;
        foreach ($rows as $r) {
            $isOrphan = false;
            if (!empty($r['customer_id'])) {
                if (!isset($validCustIds[(int) $r['customer_id']])) {
                    $isOrphan = true;
                }
            } elseif (str_contains(strtolower((string) ($r['category'] ?? '')), 'psb') || preg_match('/CUS-\d+/i', (string) ($r['title'] ?? ''), $m)) {
                if (preg_match('/(CUS-\d+)/i', (string) ($r['title'] . ' ' . ($r['notes'] ?? '')), $cm)) {
                    if (!isset($validCustCodes[strtoupper($cm[1])])) {
                        $isOrphan = true;
                    }
                } elseif (($r['source_mode'] ?? '') === 'auto' && str_contains(strtolower((string) ($r['category'] ?? '')), 'psb')) {
                    $isOrphan = true;
                }
            }
            if ($isOrphan) {
                $this->db->execute('DELETE FROM payroll_adjustments WHERE id = :id', [':id' => (int) $r['id']]);
                $removed++;
                $removedAmount += (float) ($r['amount'] ?? 0);
            }
        }

        $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'PAYROLL_CLEANUP_ORPHAN', "Bersihkan {$removed} insentif tanpa pelanggan", 'payroll_adjustments', 0);
        return ['removed' => $removed, 'removed_amount' => $removedAmount];
    }

    public function disburseEmployee(int $empId, string $period, array $opts, array $actor): array
    {
        $period = $this->sanitizePeriod($period);
        $detail = $this->getSlipDetail($empId, $period);
        $row = $detail['employee'];
        if ($row['status'] === 'paid') {
            throw new \RuntimeException("Gaji {$row['full_name']} periode {$period} sudah dicairkan sebelumnya ({$row['slip_no']}).");
        }

        $settings = $this->getSettings();
        $provider = strtolower(trim((string) ($opts['provider'] ?? $settings['disburse_provider'])));
        if (!in_array($provider, self::PROVIDERS, true)) $provider = 'manual';
        $cashAccountId = !empty($opts['cash_account_id']) ? (int) $opts['cash_account_id'] : null;

        $net = (float) $row['net_salary'];
        $gross = $row['base_salary'] + $row['allowances_total'] + $row['inc_total'];
        $totalDed = $row['bpjs_emp_total'] + $row['ded_other'] + $row['pph21'];
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');

        // Auto-disburse validation & execution
        $fee = 0.0;
        $extRef = 'MANUAL-' . strtoupper(substr(md5($empId . $period . $now), 0, 8));
        $disbNote = 'Pembayaran manual via kas/rekening perusahaan';
        if ($provider !== 'manual') {
            $autoFlag = match ($provider) {
                'flip' => $settings['flip_auto_disburse'],
                'xendit' => $settings['xendit_auto_disburse'],
                'duitku' => $settings['duitku_auto_disburse'],
                default => false,
            };
            if ($autoFlag && $net > 0) {
                if (trim((string) $row['bank_account']) === '' || $row['bank_account'] === '-') {
                    throw new \RuntimeException("Rekening transfer {$row['full_name']} belum diisi. Lengkapi di menu Gaji/BPJS sebelum Auto Transfer.");
                }
                $this->testDisbursementProvider($provider);
                $fee = match ($provider) {
                    'flip' => 2500.0,
                    'xendit' => 5000.0,
                    'duitku' => 2500.0,
                    default => 0.0,
                };
                $extRef = strtoupper($provider) . '-' . date('YmdHis') . '-' . $empId;
                $disbNote = "Auto-Disburse via " . strtoupper($provider) . " ke {$row['bank_name']} {$row['bank_account']} (Biaya Admin Rp " . number_format($fee, 0, ',', '.') . ")";
            }
        }

        $ym = str_replace('-', '', $period);
        $seq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM payrolls')['m'] ?? 0)) + 1;
        $slipNo = "SLP-{$ym}-" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        while ($this->db->queryOne('SELECT id FROM payrolls WHERE slip_no = :s', [':s' => $slipNo])) {
            $seq++;
            $slipNo = "SLP-{$ym}-" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }

        $this->db->beginTransaction();
        try {
            $expId = null;
            if ($net > 0) {
                $expSeq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM expenses')['m'] ?? 0)) + 1;
                $expNo = 'EXP-PAY-' . str_replace('-', '', $period) . '-' . str_pad((string) $expSeq, 4, '0', STR_PAD_LEFT);
                while ($this->db->queryOne('SELECT id FROM expenses WHERE expense_no = :no', [':no' => $expNo])) {
                    $expSeq++;
                    $expNo = 'EXP-PAY-' . str_replace('-', '', $period) . '-' . str_pad((string) $expSeq, 4, '0', STR_PAD_LEFT);
                }
                $methodLbl = $provider === 'manual' ? "Transfer {$row['bank_name']}" : strtoupper($provider) . ' Disburse';
                $expId = $this->db->insert('expenses', [
                    'expense_no' => $expNo,
                    'category' => 'Gaji & Payroll Karyawan',
                    'title' => "Gaji {$period} — {$row['full_name']} ({$slipNo})",
                    'amount' => $net + $fee,
                    'expense_date' => $today,
                    'vendor' => "{$row['full_name']} ({$row['bank_name']} {$row['bank_account']})",
                    'payment_method' => $methodLbl,
                    'cash_account_id' => $cashAccountId,
                    'pop_id' => $row['pop_id'] ?: 1,
                    'notes' => $disbNote,
                    'created_by' => (string) ($actor['full_name'] ?? 'Admin'),
                    'created_at' => $now,
                ]);
            }

            $slipId = $this->db->insert('payrolls', [
                'slip_no' => $slipNo,
                'employee_id' => $empId,
                'pop_id' => $row['pop_id'] ?: 1,
                'period' => $period,
                'base_salary' => $row['base_salary'],
                'allowances_total' => $row['allowances_total'],
                'smart_isp_incentive' => $row['inc_auto'],
                'manual_incentives_total' => $row['inc_manual'],
                'gross_salary' => $gross,
                'bpjs_deduction' => $row['bpjs_emp_total'],
                'bpjs_ks_employee' => $row['bpjs_ks_emp'],
                'bpjs_tk_employee' => $row['bpjs_tk_emp'],
                'bpjs_ks_company' => $row['bpjs_ks_comp'],
                'bpjs_tk_company' => $row['bpjs_tk_comp'],
                'pph21_deduction' => $row['pph21'],
                'manual_deductions_total' => $row['ded_other'],
                'total_deductions' => $totalDed,
                'net_salary' => $net,
                'status' => 'paid',
                'paid_at' => $now,
                'expense_id' => $expId,
                'cash_account_id' => $cashAccountId,
                'disburse_provider' => $provider,
                'disburse_ref' => $extRef,
                'disburse_fee' => $fee,
                'disburse_status' => 'success',
                'breakdown_json' => json_encode($detail, JSON_UNESCAPED_UNICODE),
                'notes' => $disbNote,
                'created_by' => (string) ($actor['full_name'] ?? 'Admin'),
                'created_at' => $now,
            ]);

            foreach (array_merge($detail['incentive_lines'], $detail['deduction_lines']) as $aj) {
                $this->db->update('payroll_adjustments', [
                    'payout_status' => 'disbursed',
                    'payroll_id' => $slipId,
                    'disburse_method' => strtoupper($provider),
                    'disbursed_at' => $now,
                    'updated_at' => $now,
                ], 'id = :id', [':id' => (int) $aj['id']]);
            }

            $this->db->insert('payroll_disbursement_logs', [
                'batch_ref' => $slipNo,
                'provider' => $provider,
                'target_type' => 'payroll',
                'target_id' => $slipId,
                'employee_id' => $empId,
                'bank_name' => $row['bank_name'],
                'bank_account' => $row['bank_account'],
                'bank_holder' => $row['bank_holder'],
                'amount' => $net,
                'admin_fee' => $fee,
                'status' => 'success',
                'external_id' => $extRef,
                'response_note' => $disbNote,
                'expense_id' => $expId,
                'actor_name' => (string) ($actor['full_name'] ?? 'Admin'),
                'created_at' => $now,
            ]);

            $this->db->commit();
            $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'PAYROLL_DISBURSE', "Cairkan gaji {$row['full_name']} {$period} ({$slipNo}) Rp " . number_format($net, 0, ',', '.'), 'payroll', $slipId);

            return [
                'slip_id' => $slipId,
                'slip_no' => $slipNo,
                'employee_name' => $row['full_name'],
                'net_salary' => $net,
                'expense_id' => $expId,
                'provider' => $provider,
                'disburse_ref' => $extRef,
            ];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function disburseBatch(string $period, array $opts, array $actor, ?int $popScope = null): array
    {
        $period = $this->sanitizePeriod($period);
        $ov = $this->getPayrollOverview($period, $popScope, []);
        $processed = 0;
        $totalAmount = 0.0;
        $skipped = [];
        $slips = [];

        foreach ($ov['items'] as $it) {
            if ($it['status'] === 'paid') continue;
            if ($it['net_salary'] <= 0 && $it['base_salary'] <= 0 && $it['inc_total'] <= 0) {
                $skipped[] = $it['full_name'];
                continue;
            }
            $res = $this->disburseEmployee((int) $it['employee_id'], $period, $opts, $actor);
            $slips[] = $res;
            $processed++;
            $totalAmount += (float) $res['net_salary'];
        }

        return [
            'period' => $period,
            'processed' => $processed,
            'total_amount' => $totalAmount,
            'skipped' => $skipped,
            'slips' => $slips,
        ];
    }

    // ==================== 2. INSENTIF & POTONGAN ====================

    public function getAdjustmentsOverview(array $filters, ?int $popScope = null): array
    {
        $allTime = !empty($filters['all_time']);
        $month = max(1, min(12, (int) ($filters['month'] ?? (int) date('n'))));
        $year = max(2020, min(2040, (int) ($filters['year'] ?? (int) date('Y'))));
        $targetPeriod = sprintf('%04d-%02d', $year, $month);

        // Ensure current month rules are synced smoothly
        $this->syncAutoAdjustments($targetPeriod, $popScope);

        $empFilter = trim((string) ($filters['employee_id'] ?? 'all'));
        $areaFilter = trim((string) ($filters['area'] ?? 'all'));
        $typeFilter = trim((string) ($filters['adj_type'] ?? 'all'));
        $modeFilter = trim((string) ($filters['source_mode'] ?? 'all'));
        $statusFilter = trim((string) ($filters['payout_status'] ?? 'all'));
        $catFilter = trim((string) ($filters['category'] ?? 'all'));
        $q = strtolower(trim((string) ($filters['q'] ?? '')));

        $sql = 'SELECT a.*, e.full_name, e.employee_code, e.position, e.area_name AS emp_area, e.pop_id, p.code AS pop_code
                FROM payroll_adjustments a
                JOIN employees e ON e.id = a.employee_id
                LEFT JOIN pops p ON p.id = e.pop_id';
        $params = [];
        if ($popScope) {
            $sql .= ' WHERE (e.pop_id = :pid OR e.pop_id IS NULL)';
            $params[':pid'] = $popScope;
        }
        $sql .= ' ORDER BY COALESCE(a.tx_date, substr(a.created_at, 1, 10)) DESC, a.id DESC';
        $rows = $this->db->query($sql, $params);

        $totInc = 0.0;
        $incReady = 0.0;
        $incPayroll = 0.0;
        $incDisbursed = 0.0;
        $totDed = 0.0;
        $dedAutoCnt = 0;
        $dedManCnt = 0;
        $autoIncCnt = 0;
        $autoDedCnt = 0;
        $manIncCnt = 0;
        $manDedCnt = 0;

        $tabCounts = [
            'all' => 0, 'incentive' => 0, 'deduction' => 0,
            'auto' => 0, 'manual' => 0,
            'ready_finance' => 0, 'pending_payroll' => 0, 'disbursed' => 0,
        ];

        $areaSet = [];
        $catSet = [];
        $filtered = [];

        foreach ($rows as $r) {
            $effDate = (string) ($r['tx_date'] ?: substr((string) ($r['created_at'] ?? ''), 0, 10));
            $effPeriod = (string) ($r['period'] ?? substr($effDate, 0, 7));
            if (!$allTime && $effPeriod !== $targetPeriod && substr($effDate, 0, 7) !== $targetPeriod) {
                continue;
            }

            $area = trim((string) ($r['area_name'] ?: ($r['emp_area'] ?: ($r['pop_code'] ?? ''))));
            if ($area !== '') $areaSet[$area] = true;
            $cat = trim((string) ($r['category'] ?? 'Lainnya'));
            if ($cat !== '') $catSet[$cat] = true;

            $amt = (float) ($r['amount'] ?? 0);
            $adjType = (string) ($r['adj_type'] ?? 'incentive');
            $srcMode = (string) ($r['source_mode'] ?: 'manual');
            $pStatus = (string) ($r['payout_status'] ?: 'pending_payroll');

            // Apply dropdown base filters (employee, area, q) before tab counts
            if ($empFilter !== 'all' && (int) $r['employee_id'] !== (int) $empFilter) continue;
            if ($areaFilter !== 'all' && $area !== $areaFilter) continue;
            if ($catFilter !== 'all' && $cat !== $catFilter) continue;
            if ($q !== '') {
                $hay = strtolower("{$r['full_name']} {$r['title']} {$cat} {$r['notes']} {$area}");
                if (!str_contains($hay, $q)) continue;
            }

            $tabCounts['all']++;
            if ($adjType === 'incentive') {
                $tabCounts['incentive']++;
                $totInc += $amt;
                if ($pStatus === 'ready_finance') { $incReady += $amt; $tabCounts['ready_finance']++; }
                elseif ($pStatus === 'disbursed') { $incDisbursed += $amt; $tabCounts['disbursed']++; }
                else { $incPayroll += $amt; $tabCounts['pending_payroll']++; }
                if ($srcMode === 'auto') $autoIncCnt++;
                else $manIncCnt++;
            } else {
                $tabCounts['deduction']++;
                $totDed += $amt;
                if ($srcMode === 'auto') { $dedAutoCnt++; $autoDedCnt++; }
                else { $dedManCnt++; $manDedCnt++; }
                if ($pStatus === 'disbursed') $tabCounts['disbursed']++;
                else $tabCounts['pending_payroll']++;
            }
            if ($srcMode === 'auto') $tabCounts['auto']++;
            else $tabCounts['manual']++;

            if ($typeFilter !== 'all' && $adjType !== $typeFilter) continue;
            if ($modeFilter !== 'all' && $srcMode !== $modeFilter) continue;
            if ($statusFilter !== 'all' && $pStatus !== $statusFilter) continue;

            $filtered[] = [
                'id' => (int) $r['id'],
                'employee_id' => (int) $r['employee_id'],
                'full_name' => (string) $r['full_name'],
                'position' => (string) ($r['position'] ?? ''),
                'area_name' => $area,
                'period' => $effPeriod,
                'tx_date' => $effDate,
                'adj_type' => $adjType,
                'source_mode' => $srcMode,
                'category' => $cat,
                'title' => (string) ($r['title'] ?? ''),
                'amount' => $amt,
                'notes' => (string) ($r['notes'] ?? ''),
                'payout_status' => $pStatus,
                'disburse_method' => (string) ($r['disburse_method'] ?? ''),
                'disbursed_at' => (string) ($r['disbursed_at'] ?? ''),
                'expense_id' => $r['expense_id'] ? (int) $r['expense_id'] : null,
                'customer_id' => $r['customer_id'] ? (int) $r['customer_id'] : null,
            ];
        }

        $employees = $this->db->query(
            'SELECT id, full_name, position, area_name, pop_id FROM employees WHERE COALESCE(status, "active") != "terminated"'
            . ($popScope ? ' AND (pop_id = :pid OR pop_id IS NULL)' : '') . ' ORDER BY full_name ASC',
            $popScope ? [':pid' => $popScope] : []
        );
        $categories = $this->db->query('SELECT * FROM payroll_categories WHERE is_active = 1 ORDER BY adj_type ASC, name ASC');
        $cashAccounts = $this->db->query('SELECT id, name, account_type FROM cash_accounts WHERE is_active = 1 ORDER BY is_default DESC, id ASC');

        return [
            'filters' => [
                'all_time' => $allTime,
                'month' => $month,
                'year' => $year,
                'target_period' => $targetPeriod,
            ],
            'summary' => [
                'total_incentive' => $totInc,
                'incentive_ready_finance' => $incReady,
                'incentive_pending_payroll' => $incPayroll,
                'incentive_disbursed' => $incDisbursed,
                'total_deduction' => $totDed,
                'deduction_auto_count' => $dedAutoCnt,
                'deduction_manual_count' => $dedManCnt,
                'auto_total' => $autoIncCnt + $autoDedCnt,
                'auto_incentive_count' => $autoIncCnt,
                'auto_deduction_count' => $autoDedCnt,
                'manual_total' => $manIncCnt + $manDedCnt,
                'manual_incentive_count' => $manIncCnt,
                'manual_deduction_count' => $manDedCnt,
            ],
            'tab_counts' => $tabCounts,
            'areas' => array_values(array_keys($areaSet)),
            'category_names' => array_values(array_keys($catSet)),
            'employees' => $employees,
            'categories' => $categories,
            'cash_accounts' => $cashAccounts,
            'items' => $filtered,
        ];
    }

    public function saveAdjustment(array $in, array $actor, ?int $popScope = null): array
    {
        $empId = (int) ($in['employee_id'] ?? 0);
        $emp = $this->db->queryOne('SELECT e.*, p.code AS pop_code FROM employees e LEFT JOIN pops p ON p.id = e.pop_id WHERE e.id = :id', [':id' => $empId]);
        if (!$emp) throw new \RuntimeException('Karyawan wajib dipilih.');
        if ($popScope && !empty($emp['pop_id']) && (int) $emp['pop_id'] !== $popScope) {
            throw new \RuntimeException('Akses ditolak: karyawan milik POP lain.');
        }

        $adjType = in_array(($in['adj_type'] ?? ''), ['incentive', 'deduction'], true) ? (string) $in['adj_type'] : 'incentive';
        $amount = round((float) ($in['amount'] ?? 0), 0);
        if ($amount <= 0) throw new \RuntimeException('Nominal wajib lebih besar dari Rp 0.');

        $txDate = trim((string) ($in['tx_date'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $txDate)) $txDate = date('Y-m-d');
        $period = !empty($in['period']) ? $this->sanitizePeriod((string) $in['period']) : substr($txDate, 0, 7);

        $catId = !empty($in['category_id']) ? (int) $in['category_id'] : null;
        $catName = trim((string) ($in['category'] ?? ''));
        if ($catId) {
            $cRow = $this->db->queryOne('SELECT * FROM payroll_categories WHERE id = :id', [':id' => $catId]);
            if ($cRow && $catName === '') $catName = (string) $cRow['name'];
        }
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '') $title = $catName !== '' ? $catName : ($adjType === 'incentive' ? 'Bonus / Insentif Manual' : 'Potongan / Kasbon Manual');
        if ($catName === '') $catName = $title;

        $settings = $this->getSettings();
        $pStatus = ($adjType === 'incentive' && ($in['payout_mode'] ?? $settings['incentive_payout_mode']) === 'instant_finance')
            ? 'ready_finance'
            : 'pending_payroll';
        $now = date('Y-m-d H:i:s');
        $area = trim((string) ($in['area_name'] ?? ($emp['area_name'] ?: ($emp['pop_code'] ?? ''))));

        $newId = $this->db->insert('payroll_adjustments', [
            'employee_id' => $empId,
            'period' => $period,
            'tx_date' => $txDate,
            'adj_type' => $adjType,
            'category' => $catName,
            'category_id' => $catId,
            'title' => $title,
            'amount' => $amount,
            'notes' => trim((string) ($in['notes'] ?? '')),
            'source_mode' => 'manual',
            'area_name' => $area,
            'payout_status' => $pStatus,
            'created_by' => (string) ($actor['full_name'] ?? 'Admin'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'PAYROLL_ADJ_CREATE', "Tambah {$adjType} {$emp['full_name']}: {$title} Rp " . number_format($amount, 0, ',', '.'), 'payroll_adjustment', $newId);
        return $this->db->queryOne('SELECT * FROM payroll_adjustments WHERE id = :id', [':id' => $newId]) ?: [];
    }

    public function disburseAdjustments(array $ids, array $opts, array $actor, ?int $popScope = null): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
        if (!$cleanIds) throw new \RuntimeException('Pilih minimal 1 item insentif untuk dicairkan.');

        $placeholders = implode(', ', array_fill(0, count($cleanIds), '?'));
        $rows = $this->db->query(
            "SELECT a.*, e.full_name, e.bank_name, e.bank_account, e.bank_holder, e.pop_id
             FROM payroll_adjustments a JOIN employees e ON e.id = a.employee_id
             WHERE a.id IN ({$placeholders})",
            $cleanIds
        );
        if (!$rows) throw new \RuntimeException('Item tidak ditemukan.');

        $cashAccountId = !empty($opts['cash_account_id']) ? (int) $opts['cash_account_id'] : null;
        $provider = strtolower(trim((string) ($opts['provider'] ?? 'manual')));
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $disbursed = 0;
        $totalAmt = 0.0;

        $this->db->beginTransaction();
        try {
            foreach ($rows as $r) {
                if ($popScope && !empty($r['pop_id']) && (int) $r['pop_id'] !== $popScope) continue;
                if (($r['adj_type'] ?? '') !== 'incentive') {
                    throw new \RuntimeException("Item '{$r['title']}' adalah Potongan (bukan Insentif) dan dipotong saat penggajian.");
                }
                if (($r['payout_status'] ?? '') === 'disbursed') continue;

                $amt = (float) ($r['amount'] ?? 0);
                $expId = null;
                if ($amt > 0) {
                    $expSeq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM expenses')['m'] ?? 0)) + 1;
                    $expNo = 'EXP-INC-' . date('Ym') . '-' . str_pad((string) $expSeq, 4, '0', STR_PAD_LEFT);
                    while ($this->db->queryOne('SELECT id FROM expenses WHERE expense_no = :no', [':no' => $expNo])) {
                        $expSeq++;
                        $expNo = 'EXP-INC-' . date('Ym') . '-' . str_pad((string) $expSeq, 4, '0', STR_PAD_LEFT);
                    }
                    $expId = $this->db->insert('expenses', [
                        'expense_no' => $expNo,
                        'category' => 'Insentif & Bonus Karyawan',
                        'title' => "Cair Insentif: {$r['title']} — {$r['full_name']}",
                        'amount' => $amt,
                        'expense_date' => $today,
                        'vendor' => "{$r['full_name']} (" . ($r['bank_name'] ?: 'Kas') . ' ' . ($r['bank_account'] ?: '') . ')',
                        'payment_method' => $provider === 'manual' ? 'Kas / Transfer Bank' : strtoupper($provider),
                        'cash_account_id' => $cashAccountId,
                        'pop_id' => $r['pop_id'] ?: 1,
                        'notes' => "Pencairan langsung komponen Insentif #{$r['id']}",
                        'created_by' => (string) ($actor['full_name'] ?? 'Admin'),
                        'created_at' => $now,
                    ]);
                }

                $this->db->update('payroll_adjustments', [
                    'payout_status' => 'disbursed',
                    'disburse_method' => strtoupper($provider),
                    'disbursed_at' => $now,
                    'expense_id' => $expId,
                    'updated_at' => $now,
                ], 'id = :id', [':id' => (int) $r['id']]);

                $disbursed++;
                $totalAmt += $amt;
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'PAYROLL_ADJ_DISBURSE', "Cairkan {$disbursed} insentif karyawan total Rp " . number_format($totalAmt, 0, ',', '.'), 'payroll_adjustment', 0);
        return ['disbursed' => $disbursed, 'total_amount' => $totalAmt];
    }

    public function deleteAdjustments(array $ids, array $actor, ?int $popScope = null): int
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
        if (!$cleanIds) return 0;

        $placeholders = implode(', ', array_fill(0, count($cleanIds), '?'));
        $rows = $this->db->query(
            "SELECT a.*, e.pop_id FROM payroll_adjustments a JOIN employees e ON e.id = a.employee_id WHERE a.id IN ({$placeholders})",
            $cleanIds
        );
        $deleted = 0;
        foreach ($rows as $r) {
            if ($popScope && !empty($r['pop_id']) && (int) $r['pop_id'] !== $popScope) continue;
            if (!empty($r['payroll_id']) || ($r['payout_status'] ?? '') === 'disbursed') {
                throw new \RuntimeException("Komponen '{$r['title']}' sudah dicairkan / masuk slip gaji sehingga tidak dapat dihapus.");
            }
            $this->db->execute('DELETE FROM payroll_adjustments WHERE id = :id', [':id' => (int) $r['id']]);
            $deleted++;
        }
        $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'PAYROLL_ADJ_DELETE', "Hapus {$deleted} item insentif/potongan", 'payroll_adjustment', 0);
        return $deleted;
    }

    public function handleDisbursementWebhook(string $provider, array $payload, array $headers = []): array
    {
        $prov = strtolower(trim($provider));
        if (!in_array($prov, ['flip', 'xendit', 'duitku'], true)) {
            throw new \RuntimeException('Provider webhook tidak dikenal (dukung: flip, xendit, duitku).');
        }

        $st = $this->getSettings();
        $normHdr = [];
        foreach ($headers as $k => $v) {
            $normHdr[strtolower((string) $k)] = (string) $v;
        }

        // Verify provider callback token when configured
        if ($prov === 'flip' && $st['flip_validation_token'] !== '') {
            $inTok = (string) ($payload['token'] ?? $normHdr['x-callback-token'] ?? '');
            if ($inTok !== '' && !hash_equals($st['flip_validation_token'], $inTok)) {
                throw new \RuntimeException('Token validasi webhook Flip tidak cocok.');
            }
        } elseif ($prov === 'xendit' && $st['xendit_callback_token'] !== '') {
            $inTok = (string) ($normHdr['x-callback-token'] ?? '');
            if ($inTok === '' || !hash_equals($st['xendit_callback_token'], $inTok)) {
                throw new \RuntimeException('Token callback webhook Xendit tidak valid.');
            }
        } elseif ($prov === 'duitku' && $st['duitku_api_key'] !== '') {
            $sig = strtolower(trim((string) ($payload['signature'] ?? '')));
            if ($sig !== '' && !empty($payload['reference']) && !empty($payload['amount'])) {
                $expected = md5(($st['duitku_merchant_code'] ?? '') . $payload['amount'] . $payload['reference'] . $st['duitku_api_key']);
                if (!hash_equals($expected, $sig)) {
                    throw new \RuntimeException('Signature webhook Duitku tidak valid.');
                }
            }
        }

        // Parse callback JSON inside Flip 'data' string if sent form-encoded
        if (isset($payload['data']) && is_string($payload['data'])) {
            $decoded = json_decode($payload['data'], true);
            if (is_array($decoded)) {
                $payload = array_merge($payload, $decoded);
            }
        }

        $ref = trim((string) ($payload['idempotency_key'] ?? $payload['external_id'] ?? $payload['reference'] ?? $payload['id'] ?? ''));
        $rawStatus = strtoupper(trim((string) ($payload['status'] ?? $payload['resultCode'] ?? 'DONE')));
        $disbStatus = in_array($rawStatus, ['DONE', 'COMPLETED', 'SUCCEEDED', 'SUCCESS', '00'], true)
            ? 'completed'
            : (in_array($rawStatus, ['FAILED', 'CANCELLED', 'ERROR', '02'], true) ? 'failed' : 'pending');

        $updatedSlip = null;
        if ($ref !== '') {
            $slip = $this->db->queryOne('SELECT id, slip_no FROM payrolls WHERE disburse_ref = :ref ORDER BY id DESC LIMIT 1', [':ref' => $ref]);
            if ($slip) {
                $this->db->update('payrolls', ['disburse_status' => $disbStatus], 'id = :id', [':id' => (int) $slip['id']]);
                $updatedSlip = $slip['slip_no'];
            }
        }

        $this->auth->audit(0, strtoupper($prov) . ' Webhook', 'PAYROLL_DISBURSE_WEBHOOK', "Callback {$prov} ref={$ref} status={$disbStatus}" . ($updatedSlip ? " slip={$updatedSlip}" : ''), 'payroll', 0);
        return [
            'provider' => $prov,
            'reference' => $ref,
            'disburse_status' => $disbStatus,
            'slip_no' => $updatedSlip,
        ];
    }
}
