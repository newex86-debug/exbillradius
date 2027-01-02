<?php
namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

class BillingService
{
    private Database $db;
    private NotificationService $notifier;
    private Auth $auth;

    public function __construct(Database $db, NotificationService $notifier, Auth $auth)
    {
        $this->db = $db;
        $this->notifier = $notifier;
        $this->auth = $auth;
    }

    public function generateMonthlyInvoices(string $period, array $actor, bool $notifyWa = false, ?int $popScope = null): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
            throw new \InvalidArgumentException('Format periode harus YYYY-MM (contoh: 2026-12)');
        }

        $settings = $this->notifier->getSettings();
        $cycleSvc = new SmartBillingCycleService($this->db, $this, $this->notifier, $this->auth);
        $rules = $cycleSvc->getRules();
        $ppnRate = (float) ($rules['ppn_rate'] ?? ($settings['ppn_rate'] ?? 11));

        $today = date('Y-m-d');
        $genParams = [':today' => $today];
        $popCond = '';
        if ($popScope && $popScope > 0) {
            $popCond = ' AND c.pop_id = :gpid';
            $genParams[':gpid'] = $popScope;
        }
        $customers = $this->db->query(
            "SELECT c.*, p.name AS package_name, p.price AS package_price, p.ppn_included
             FROM customers c
             JOIN packages p ON p.id = c.package_id
             WHERE c.status IN ('active', 'isolated')
               AND c.service_type IN ('pppoe', 'hotspot', 'dedicated')
               AND NOT (COALESCE(c.is_free, 0) = 1 AND (c.free_until IS NULL OR c.free_until = '' OR c.free_until >= :today)){$popCond}",
            $genParams
        );

        $created = 0;
        $skipped = 0;
        $totalAmount = 0;
        $ymCompact = str_replace('-', '', $period);

        foreach ($customers as $c) {
            $exists = $this->db->queryOne(
                "SELECT id FROM invoices
                 WHERE customer_id = :cid
                   AND status NOT IN ('cancelled', 'void', 'written_off')
                   AND (billing_period = :per OR COALESCE(notes, '') LIKE :cover_tag)
                 LIMIT 1",
                [':cid' => $c['id'], ':per' => $period, ':cover_tag' => "%[COVER_NEXT:{$period}]%"]
            );
            if ($exists) {
                $skipped++;
                continue;
            }

            $dueInfo = $cycleSvc->resolveDueDateAndMultiplier($period, $c, $rules);
            $basePrice = (float) $c['package_price'] * $dueInfo['multiplier'];
            $isProrata = 0;
            $noteExtra = $dueInfo['multiplier'] > 1 ? " (Siklus {$dueInfo['multiplier']} Bulan)" : '';

            // Honor customer/global Prorata rule for fixed-calendar cycles (both Prepaid & Postpaid)
            $rawCustProrata = (string) ($c['prorata_mode'] ?? 'inherit');
            $prMode = ($rawCustProrata !== '' && $rawCustProrata !== 'inherit')
                ? $rawCustProrata
                : ($dueInfo['mode'] === 'anniversary' ? 'full_no_prorata' : ($rules['cycle_prorata_enabled'] ? $rules['cycle_prorata_mode'] : 'full_no_prorata'));
            if ($prMode !== 'full_no_prorata' && !empty($c['join_date']) && str_starts_with((string) $c['join_date'], $period) && (int) date('j', strtotime((string) $c['join_date'])) > 1) {
                $pr = $cycleSvc->calculateProrata((float) $c['package_price'], (string) $c['join_date'], 0, $prMode, (int) ($rules['cycle_prorata_cutoff_day'] ?? 25));
                $basePrice = (float) ($pr['prorata_subtotal'] ?? $basePrice);
                $isProrata = 1;
                $noteExtra = " (Pro-Rata: {$pr['formula_note']})";
            }

            // Include deferred/unpaid Biaya PSB if not yet billed on any active invoice
            $psbFee = 0.0;
            if ((int) ($c['installation_paid'] ?? 1) === 0 && ($c['installation_fee_mode'] ?? 'normal') !== 'free_promo' && (float) ($c['installation_fee'] ?? 0) > 0) {
                $alreadyPsb = $this->db->queryOne(
                    "SELECT id FROM invoices WHERE customer_id = :cid AND COALESCE(installation_fee, 0) > 0 AND status NOT IN ('cancelled', 'void', 'written_off') LIMIT 1",
                    [':cid' => $c['id']]
                );
                if (!$alreadyPsb) {
                    $psbFee = (float) $c['installation_fee'];
                    $noteExtra .= ' + PSB Rp ' . number_format($psbFee, 0, ',', '.');
                }
            }

            $discount = (float) ($c['monthly_discount'] ?? 0);
            $subtotal = max(0, $basePrice - $discount);
            $ppnCfg = SmartBillingCycleService::resolveCustomerPpn($c, $ppnRate);
            $tax = $ppnCfg['enabled'] ? round(($subtotal + $psbFee) * ($ppnCfg['rate'] / 100)) : 0;
            $defPayMethod = (!empty($c['default_payment_method']) && $c['default_payment_method'] !== 'inherit')
                ? (string) $c['default_payment_method']
                : (string) ($rules['cycle_default_payment_method'] ?? 'gateway_qris');
            $uniqueCode = ($defPayMethod === 'manual_transfer' && ($subtotal + $psbFee) > 0) ? rand(101, 599) : 0;
            $total = $subtotal + $psbFee + $tax + $uniqueCode;

            $issueDate = date('Y-m-d');
            $dueDate = $dueInfo['due_date'];

            $seq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM invoices')['m'] ?? 0)) + 1001;
            $invNo = "INV/{$ymCompact}/" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
            while ($this->db->queryOne('SELECT id FROM invoices WHERE invoice_no = :n', [':n' => $invNo])) {
                $seq++;
                $invNo = "INV/{$ymCompact}/" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
            }

            $this->db->insert('invoices', [
                'invoice_no' => $invNo,
                'customer_id' => $c['id'],
                'package_id' => $c['package_id'],
                'billing_period' => $period,
                'issue_date' => $issueDate,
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
                'notes' => "Tagihan Layanan {$c['package_name']} Periode {$period}{$noteExtra}",
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            $created++;
            $totalAmount += $total;

            if ($notifyWa && !empty($c['phone'])) {
                $msg = $this->notifier->renderTemplate('INVOICE_NEW', [
                    'nama' => $c['full_name'],
                    'periode' => $period,
                    'invoice_no' => $invNo,
                    'paket' => $c['package_name'],
                    'total' => number_format($total, 0, ',', '.'),
                    'jatuh_tempo' => $dueDate,
                ]);
                $this->notifier->sendWhatsApp((int) $c['id'], $c['full_name'], $c['phone'], $msg, 'INVOICE_NEW');
            }
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 1),
            $actor['full_name'] ?? 'System',
            'BILLING_GENERATE',
            "Generate {$created} invoice periode {$period} (total Rp " . number_format($totalAmount, 0, ',', '.') . ", skip {$skipped})"
        );

        return [
            'period' => $period,
            'created' => $created,
            'skipped' => $skipped,
            'total_amount' => $totalAmount,
        ];
    }

    private function loadInvoiceWithCustomer(int $invoiceId): ?array
    {
        return $this->db->queryOne(
            'SELECT i.*, c.pop_id AS pop_id, c.full_name, c.phone, c.pppoe_username, c.bonus_hotspot_enabled, c.bonus_hotspot_username, c.status AS customer_status, c.promise_to_pay_until AS customer_promise_until, p.name AS package_name, p.mikrotik_profile, p.speed_down_mbps, p.speed_up_mbps, r.host AS nas_ip
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id
             LEFT JOIN packages p ON p.id = i.package_id
             LEFT JOIN routers r ON r.id = c.router_id
             WHERE i.id = :id',
            [':id' => $invoiceId]
        );
    }

    private function getPendingAmountForInvoice(int $invoiceId, ?int $excludePaymentId = null): float
    {
        $sql = "SELECT COALESCE(SUM(COALESCE(amount, 0) + COALESCE(discount_amount, 0)), 0) AS s FROM payments WHERE invoice_id = :iid AND COALESCE(validation_status, 'validated') = 'pending'";
        $params = [':iid' => $invoiceId];
        if ($excludePaymentId !== null) {
            $sql .= ' AND id != :eid';
            $params[':eid'] = $excludePaymentId;
        }
        return round((float) ($this->db->queryOne($sql, $params)['s'] ?? 0), 2);
    }

    private function getPendingCollectorLockForCustomer(int $customerId): array
    {
        $row = $this->db->queryOne(
            "SELECT COUNT(*) AS cnt, COALESCE(SUM(COALESCE(amount, 0) + COALESCE(discount_amount, 0)), 0) AS amt
             FROM payments
             WHERE customer_id = :cid
               AND COALESCE(validation_status, 'validated') = 'pending'
               AND COALESCE(source_type, 'collector') = 'collector'",
            [':cid' => $customerId]
        );
        return [
            'cnt' => (int) ($row['cnt'] ?? 0),
            'amt' => round((float) ($row['amt'] ?? 0), 2),
        ];
    }

    private function resolveDefaultCashAccount(string $method, ?int $requestedAccountId = null): ?array
    {
        if ($requestedAccountId !== null && $requestedAccountId > 0) {
            $acc = $this->db->queryOne('SELECT id, code, name, account_type FROM cash_accounts WHERE id = :id', [':id' => $requestedAccountId]);
            if ($acc) {
                return $acc;
            }
        }
        $accounts = $this->db->query('SELECT id, code, name, account_type, is_default FROM cash_accounts ORDER BY is_default DESC, id ASC');
        if (empty($accounts)) {
            return null;
        }
        $m = strtolower($method);
        $targetType = 'cash';
        if (str_contains($m, 'qris') || str_contains($m, 'gateway') || str_contains($m, 'tripay') || str_contains($m, 'midtrans') || str_contains($m, 'xendit') || str_contains($m, 'duitku') || str_contains($m, 'va')) {
            $targetType = 'gateway';
        } elseif (str_contains($m, 'transfer') || str_contains($m, 'bank') || str_contains($m, 'bca') || str_contains($m, 'mandiri') || str_contains($m, 'bri') || str_contains($m, 'bni')) {
            $targetType = 'bank';
        }
        foreach ($accounts as $acc) {
            if (($acc['account_type'] ?? '') === $targetType) {
                return $acc;
            }
        }
        if ($targetType === 'gateway') {
            foreach ($accounts as $acc) {
                if (($acc['account_type'] ?? '') === 'bank') {
                    return $acc;
                }
            }
        }
        foreach ($accounts as $acc) {
            if (!empty($acc['is_default'])) {
                return $acc;
            }
        }
        return $accounts[0];
    }

    private function applyValidatedInvoiceEffects(
        array $inv,
        float $actualPay,
        string $method,
        string $refNo,
        string $now,
        string $serviceAction = 'keep',
        ?string $shieldUntil = null,
        string $actorName = 'Admin',
        float $discountAmount = 0.0,
        ?int $actorId = null
    ): array {
        $invoiceId = (int) $inv['id'];
        $totalAmt = (float) $inv['total_amount'];
        $alreadyPaid = (float) ($inv['paid_amount'] ?? 0);
        $remBefore = max(0.0, round($totalAmt - $alreadyPaid, 2));
        $discApplied = max(0.0, min($remBefore, round($discountAmount, 2)));
        $effectiveTotal = max(0.0, round($totalAmt - $discApplied, 2));

        $newPaidTotal = round($alreadyPaid + $actualPay, 2);
        $isFullyPaid = ($newPaidTotal >= ($effectiveTotal - 1));
        $newStatus = $isFullyPaid ? 'paid' : 'partial';
        $newRemaining = max(0.0, round($effectiveTotal - $newPaidTotal, 2));

        $invUpdate = [
            'paid_amount' => $isFullyPaid ? $effectiveTotal : $newPaidTotal,
            'status' => $newStatus,
            'payment_method' => $method . ($isFullyPaid ? '' : ' (Sebagian)'),
            'payment_ref' => $refNo,
        ];
        if ($discApplied > 0) {
            $invUpdate['discount_amount'] = round((float) ($inv['discount_amount'] ?? 0) + $discApplied, 2);
            $invUpdate['total_amount'] = $effectiveTotal;
            $inv['total_amount'] = $effectiveTotal;
        }
        if ($isFullyPaid) {
            $invUpdate['paid_at'] = $now;
        }
        $this->db->update('invoices', $invUpdate, 'id = :id', [':id' => $invoiceId]);

        $autoReactivated = false;
        $autoIsolated = false;
        $unisolirContext = null;
        $isolateContext = null;
        $today = substr($now, 0, 10);

        if ($isFullyPaid) {
            // Mark Biaya PSB as paid when an invoice carrying installation_fee settles in full
            if ((float) ($inv['installation_fee'] ?? 0) > 0) {
                $this->db->update('customers', ['installation_paid' => 1], 'id = :id', [':id' => $inv['customer_id']]);
            }
            // Auto-fulfill any active or breached Surat Janji Bayar for this invoice!
            $this->db->execute(
                "UPDATE payment_promises SET status = 'fulfilled', fulfilled_at = :now WHERE invoice_id = :iid AND status IN ('active', 'breached')",
                [':now' => $now, ':iid' => $invoiceId]
            );
            $this->db->update('customers', ['promise_to_pay_until' => null], 'id = :id', [':id' => $inv['customer_id']]);

            // Sync any past-due unpaid invoices for this customer before checking Auto Un-Isolir eligibility!
            $this->db->execute(
                "UPDATE invoices SET status = 'overdue' WHERE customer_id = :cid AND status = 'unpaid' AND due_date < :td",
                [':cid' => $inv['customer_id'], ':td' => $today]
            );

            if ($inv['customer_status'] === 'isolated') {
                $remainingOverdue = (int) ($this->db->queryOne(
                    "SELECT COUNT(*) AS c FROM invoices
                     WHERE customer_id = :cid AND id != :iid
                       AND (status = 'overdue' OR (status IN ('unpaid', 'partial') AND COALESCE(due_date, '') != '' AND due_date < :td))",
                    [':cid' => $inv['customer_id'], ':iid' => $invoiceId, ':td' => $today]
                )['c'] ?? 0);

                if ($remainingOverdue === 0) {
                    $rx = round(max(6, ((float) ($inv['speed_down_mbps'] ?? 50)) * 0.55), 2);
                    $tx = round(max(2, ((float) ($inv['speed_up_mbps'] ?? 20)) * 0.40), 2);
                    $this->db->update('customers', [
                        'status' => 'active',
                        'is_online' => 1,
                        'current_rx_mbps' => $rx,
                        'current_tx_mbps' => $tx,
                        'isolated_at' => null,
                    ], 'id = :id', [':id' => $inv['customer_id']]);
                    $autoReactivated = true;
                    $unisolirContext = [
                        'customer_id'            => (int) $inv['customer_id'],
                        'mikrotik_profile'       => $inv['mikrotik_profile'] ?: 'PROF-HOME-50M',
                        'pppoe_username'         => (string) ($inv['pppoe_username'] ?? ''),
                        'nas_ip'                 => (string) ($inv['nas_ip'] ?? ''),
                        'bonus_hotspot_enabled'  => !empty($inv['bonus_hotspot_enabled']),
                        'bonus_hotspot_username' => (string) ($inv['bonus_hotspot_username'] ?? ''),
                        'rx'                     => $rx,
                        'tx'                     => $tx,
                    ];
                }
            }
        } elseif (($inv['customer_status'] ?? '') !== 'terminated') {
            $sa = in_array($serviceAction, ['on', 'off', 'keep'], true) ? $serviceAction : 'keep';
            if ($sa === 'on') {
                $curShield = trim((string) ($inv['customer_promise_until'] ?? ''));
                $targetShield = null;
                if ($shieldUntil !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $shieldUntil) && $shieldUntil >= $today) {
                    $targetShield = ($curShield >= $today && $curShield > $shieldUntil) ? $curShield : $shieldUntil;
                } elseif (!empty($inv['due_date']) && (string) $inv['due_date'] < $today) {
                    $targetShield = ($curShield >= $today) ? $curShield : $today;
                }
                if ($targetShield !== null) {
                    $this->db->update('customers', ['promise_to_pay_until' => $targetShield], 'id = :id', [':id' => $inv['customer_id']]);
                }
                if ($inv['customer_status'] === 'isolated') {
                    $rx = round(max(6, ((float) ($inv['speed_down_mbps'] ?? 50)) * 0.55), 2);
                    $tx = round(max(2, ((float) ($inv['speed_up_mbps'] ?? 20)) * 0.40), 2);
                    $this->db->update('customers', [
                        'status' => 'active',
                        'is_online' => 1,
                        'current_rx_mbps' => $rx,
                        'current_tx_mbps' => $tx,
                        'isolated_at' => null,
                    ], 'id = :id', [':id' => $inv['customer_id']]);
                    $autoReactivated = true;
                    $unisolirContext = [
                        'customer_id'            => (int) $inv['customer_id'],
                        'mikrotik_profile'       => $inv['mikrotik_profile'] ?: 'PROF-HOME-50M',
                        'pppoe_username'         => (string) ($inv['pppoe_username'] ?? ''),
                        'nas_ip'                 => (string) ($inv['nas_ip'] ?? ''),
                        'bonus_hotspot_enabled'  => !empty($inv['bonus_hotspot_enabled']),
                        'bonus_hotspot_username' => (string) ($inv['bonus_hotspot_username'] ?? ''),
                        'rx'                     => $rx,
                        'tx'                     => $tx,
                    ];
                }
            } elseif ($sa === 'off') {
                $this->db->update('customers', ['promise_to_pay_until' => null], 'id = :id', [':id' => $inv['customer_id']]);
                if ($inv['customer_status'] === 'active') {
                    $autoIsolated = true;
                    $isolateContext = [
                        'customer_id' => (int) $inv['customer_id'],
                        'actor_id'    => $actorId ?? 1,
                        'actor_name'  => $actorName,
                        'reason'      => "Bayar Sebagian {$inv['invoice_no']} (Internet Mati s/d Lunas)",
                    ];
                }
            }
        }

        return [
            'is_fully_paid'    => $isFullyPaid,
            'new_paid_total'   => $isFullyPaid ? $effectiveTotal : $newPaidTotal,
            'new_status'       => $newStatus,
            'new_remaining'    => $newRemaining,
            'discount_applied' => $discApplied,
            'effective_total'  => $effectiveTotal,
            'auto_reactivated' => $autoReactivated,
            'auto_isolated'    => $autoIsolated,
            'unisolir_context' => $unisolirContext,
            'isolate_context'  => $isolateContext,
            'mikrotik_sync'    => null,
        ];
    }

    /**
     * Execute MikroTik & EXRadius un-isolir or isolir AFTER database transaction commit so router errors never roll back confirmed cash.
     */
    private function syncAutoUnisolirNetwork(array $applied): array
    {
        $isoCtx = $applied['isolate_context'] ?? null;
        if (is_array($isoCtx) && !empty($isoCtx['customer_id'])) {
            try {
                $isoRes = $this->isolateCustomer(
                    (int) $isoCtx['customer_id'],
                    ['id' => (int) ($isoCtx['actor_id'] ?? 1), 'full_name' => $isoCtx['actor_name'] ?? 'Billing Engine'],
                    (string) ($isoCtx['reason'] ?? 'Bayar Sebagian (Internet Mati s/d Lunas)')
                );
                $applied['mikrotik_sync'] = $isoRes['mikrotik'] ?? 'Isolated + PoD';
            } catch (\Throwable $e) {
                $applied['mikrotik_sync'] = 'Isolir sync note: ' . $e->getMessage();
            }
            return $applied;
        }
        $ctx = $applied['unisolir_context'] ?? null;
        if (!is_array($ctx)) {
            return $applied;
        }
        $cid = (int) $ctx['customer_id'];
        $radInfo = $this->syncCustomerRadiusState($cid, 'active', 'Lunas / Auto Un-Isolir', true);
        $this->db->update('customers', [
            'is_online'       => 1,
            'current_rx_mbps' => $ctx['rx'],
            'current_tx_mbps' => $ctx['tx'],
        ], 'id = :id', [':id' => $cid]);
        $applied['mikrotik_sync'] = $radInfo['note'] ?? 'Status layanan & EXRadius diaktifkan kembali';
        return $applied;
    }

    private function dispatchPaymentPostEffects(
        array $inv,
        array $applied,
        string $method,
        float $actualPay,
        string $actorName,
        ?int $actorId,
        bool $isValidation = false,
        string $receiptNo = ''
    ): void {
        $totalAmt = (float) $inv['total_amount'];
        $isFullyPaid = (bool) $applied['is_fully_paid'];
        $newPaidTotal = (float) $applied['new_paid_total'];
        $newRemaining = (float) $applied['new_remaining'];
        $autoReactivated = (bool) $applied['auto_reactivated'];

        if (!empty($inv['phone'])) {
            if ($isFullyPaid) {
                $waMsg = $this->notifier->renderTemplate('PAYMENT_SUCCESS', [
                    'nama' => $inv['full_name'],
                    'invoice_no' => $inv['invoice_no'],
                    'total' => number_format($totalAmt, 0, ',', '.'),
                ]);
                $this->notifier->sendWhatsApp((int) $inv['customer_id'], $inv['full_name'], $inv['phone'], $waMsg, 'PAYMENT_SUCCESS');
            } else {
                $waMsg = "Halo *{$inv['full_name']}*, pembayaran sebagian (cicilan) untuk *{$inv['invoice_no']}* sebesar *Rp " . number_format($actualPay, 0, ',', '.') . "* telah kami terima.\n• Total Terbayar: Rp " . number_format($newPaidTotal, 0, ',', '.') . "\n• Sisa Tagihan: *Rp " . number_format($newRemaining, 0, ',', '.') . "*\n\nTerima kasih!";
                $this->notifier->sendWhatsApp((int) $inv['customer_id'], $inv['full_name'], $inv['phone'], $waMsg, 'PAYMENT_PARTIAL');
            }
        }

        $actionCode = $isValidation
            ? 'PAYMENT_SETTLEMENT_VALIDATE'
            : ($isFullyPaid ? 'PAYMENT_RECEIVED' : 'PAYMENT_PARTIAL');
        $prefix = $isValidation ? "Validasi pelunasan {$receiptNo} " : ($isFullyPaid ? 'Pelunasan ' : 'Bayar sebagian ');
        $this->auth->audit(
            $actorId,
            $actorName,
            $actionCode,
            $prefix . "{$inv['invoice_no']} ({$inv['full_name']}) Rp " . number_format($actualPay, 0, ',', '.') . " via {$method}" . ($isFullyPaid ? ($autoReactivated ? ' + AUTO UN-ISOLIR aktif' : '') : ' (Sisa Rp ' . number_format($newRemaining, 0, ',', '.') . ')'),
            'invoice',
            (int) $inv['id']
        );
    }

    public function payInvoice(
        int $invoiceId,
        string $method,
        string $channel,
        string $receivedBy,
        ?string $notes = null,
        ?int $actorId = null,
        ?float $payAmount = null,
        string $validationMode = 'validated',
        array $meta = []
    ): array {
        $inv = $this->loadInvoiceWithCustomer($invoiceId);
        if (!$inv) {
            throw new \RuntimeException('Invoice tidak ditemukan.');
        }
        $popScope = !empty($meta['pop_scope']) ? (int) $meta['pop_scope'] : 0;
        if ($popScope > 0 && !empty($inv['pop_id']) && (int) $inv['pop_id'] !== $popScope) {
            throw new \RuntimeException('Akses ditolak: tagihan berada di cabang POP lain.');
        }
        if ($inv['status'] === 'paid') {
            throw new \RuntimeException('Invoice ini sudah berstatus LUNAS.');
        }
        if (in_array((string) ($inv['status'] ?? ''), ['written_off', 'cancelled', 'void'], true)) {
            throw new \RuntimeException('Invoice ini sudah dihapus buku / dibatalkan karena pelanggan Stop Permanen.');
        }

        $validationMode = ($validationMode === 'pending') ? 'pending' : 'validated';
        $sourceType = trim((string) ($meta['source_type'] ?? 'collector'));
        if (!in_array($sourceType, ['collector', 'client_area', 'gateway', 'admin'], true)) {
            $sourceType = 'collector';
        }
        $proofUrl = !empty($meta['proof_url']) ? mb_substr(trim((string) $meta['proof_url']), 0, 255) : null;
        $senderName = !empty($meta['sender_name']) ? mb_substr(trim((string) $meta['sender_name']), 0, 120) : null;
        $transferBank = !empty($meta['transfer_bank']) ? mb_substr(trim((string) $meta['transfer_bank']), 0, 120) : null;

        $totalAmt = (float) $inv['total_amount'];
        $alreadyPaid = (float) ($inv['paid_amount'] ?? 0);
        $remaining = max(0.0, round($totalAmt - $alreadyPaid, 2));
        $pendingSum = $this->getPendingAmountForInvoice($invoiceId);
        $custColLock = $this->getPendingCollectorLockForCustomer((int) $inv['customer_id']);
        $claimable = max(0.0, round($remaining - $pendingSum, 2));

        if ($validationMode === 'validated') {
            if ($pendingSum > 0.01) {
                throw new \RuntimeException("Tagihan {$inv['invoice_no']} sudah memiliki setoran Rp " . number_format($pendingSum, 0, ',', '.') . ' di antrean Validasi Setoran. Pelunasan tidak bisa diproses langsung di Tagihan & Auto-Isolir — wajib melalui menu Validasi Setoran.');
            }
            if ($custColLock['cnt'] > 0) {
                throw new \RuntimeException("Pelanggan {$inv['full_name']} sedang dalam proses Terima Setoran ({$custColLock['cnt']} setoran senilai Rp " . number_format($custColLock['amt'], 0, ',', '.') . ' menunggu di Validasi Setoran). Pelunasan wajib melalui menu Validasi Setoran.');
            }
        }

        if ($claimable <= 0.01) {
            throw new \RuntimeException("Tagihan {$inv['invoice_no']} sudah memiliki setoran Rp " . number_format($pendingSum, 0, ',', '.') . ' yang menunggu validasi di menu Validasi Setoran.');
        }

        $discAmt = max(0.0, round((float) ($meta['discount_amount'] ?? 0), 2));
        $discReason = mb_substr(trim((string) ($meta['discount_reason'] ?? '')), 0, 200);
        if ($discAmt > ($claimable + 1.0)) {
            throw new \RuntimeException('Nominal diskon pelunasan melebihi sisa tagihan (maks Rp ' . number_format($claimable, 0, ',', '.') . ').');
        }
        $discAmt = min($claimable, $discAmt);
        $maxCashAfterDisc = max(0.0, round($claimable - $discAmt, 2));

        if ($payAmount !== null && $payAmount > ($maxCashAfterDisc + 1.0)) {
            throw new \RuntimeException('Nominal pembayaran + diskon melebihi sisa tagihan yang dapat disetor (maks bayar Rp ' . number_format($maxCashAfterDisc, 0, ',', '.') . ').');
        }

        $actualPay = ($payAmount !== null) ? min($maxCashAfterDisc, max(0.0, round($payAmount, 2))) : $maxCashAfterDisc;
        if ($actualPay <= 0 && $discAmt <= 0) {
            throw new \RuntimeException('Nominal pembayaran atau diskon harus lebih dari Rp 0.');
        }

        $projectedSettled = round($alreadyPaid + $actualPay + $discAmt, 2);
        $isProjectedFull = ($projectedSettled >= ($totalAmt - 1));
        $projectedRemaining = max(0.0, round($totalAmt - $projectedSettled, 2));

        $now = date('Y-m-d H:i:s');
        $ym = date('Ym');
        $paySeq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM payments')['m'] ?? 0)) + 5001;
        $receiptNo = "RCP/{$ym}/" . str_pad((string) $paySeq, 4, '0', STR_PAD_LEFT);
        while ($this->db->queryOne('SELECT id FROM payments WHERE receipt_no = :r', [':r' => $receiptNo])) {
            $paySeq++;
            $receiptNo = "RCP/{$ym}/" . str_pad((string) $paySeq, 4, '0', STR_PAD_LEFT);
        }
        $refNo = ($isProjectedFull ? 'TRX-' : 'PART-') . strtoupper(substr(md5($inv['invoice_no'] . microtime(true)), 0, 10));
        $reqCashAccId = isset($meta['cash_account_id']) && (int) $meta['cash_account_id'] > 0 ? (int) $meta['cash_account_id'] : null;
        $resolvedCashAcc = $validationMode === 'validated' ? $this->resolveDefaultCashAccount($method, $reqCashAccId) : ($reqCashAccId ? $this->resolveDefaultCashAccount($method, $reqCashAccId) : null);
        $reqSvcAction = strtolower(trim((string) ($meta['service_action'] ?? 'keep')));
        $serviceAction = (!$isProjectedFull && ($inv['customer_status'] ?? '') !== 'terminated' && in_array($reqSvcAction, ['on', 'off'], true))
            ? $reqSvcAction
            : 'keep';
        $rawShield = trim((string) ($meta['service_shield_until'] ?? ''));
        $serviceShieldUntil = ($serviceAction === 'on' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawShield)) ? $rawShield : null;
        $discNotePart = $discAmt > 0
            ? (' • Diskon Rp ' . number_format($discAmt, 0, ',', '.') . ($discReason !== '' ? " ({$discReason})" : ''))
            : '';
        $builtNotes = ($notes ?: ($isProjectedFull ? "Pelunasan {$inv['invoice_no']}" : "Bayar sebagian {$inv['invoice_no']} (Sisa Rp " . number_format($projectedRemaining, 0, ',', '.') . ')')) . $discNotePart;

        $this->db->beginTransaction();
        try {
            $payInsert = [
                'receipt_no'           => $receiptNo,
                'invoice_id'           => $invoiceId,
                'customer_id'          => $inv['customer_id'],
                'amount'               => $actualPay,
                'discount_amount'      => $discAmt,
                'discount_reason'      => $discReason !== '' ? $discReason : null,
                'method'               => $method,
                'channel'              => $isProjectedFull ? $channel : 'Cicilan / Bayar Sebagian',
                'reference_no'         => $refNo,
                'received_by'          => $receivedBy,
                'notes'                => mb_substr($builtNotes, 0, 500),
                'validation_status'    => $validationMode,
                'source_type'          => $sourceType,
                'proof_url'            => $proofUrl,
                'sender_name'          => $senderName,
                'transfer_bank'        => $transferBank,
                'cash_account_id'      => $resolvedCashAcc ? (int) $resolvedCashAcc['id'] : null,
                'service_action'       => $serviceAction,
                'service_shield_until' => $serviceShieldUntil,
                'validated_by'         => $validationMode === 'validated' ? $receivedBy : null,
                'validated_at'         => $validationMode === 'validated' ? $now : null,
                'paid_at'              => $now,
                'created_at'           => $now,
            ];
            $paymentId = $this->db->insert('payments', $payInsert);

            if ($validationMode === 'pending') {
                $this->db->commit();
                $this->auth->audit(
                    $actorId,
                    $receivedBy,
                    'PAYMENT_SETTLEMENT_SUBMIT',
                    "Ajukan validasi pelunasan {$receiptNo} ({$inv['invoice_no']} • {$inv['full_name']}) Rp " . number_format($actualPay, 0, ',', '.') . "{$discNotePart} via {$method} ({$sourceType})",
                    'invoice',
                    $invoiceId
                );

                return [
                    'payment_id'          => $paymentId,
                    'receipt_no'          => $receiptNo,
                    'reference_no'        => $refNo,
                    'invoice_no'          => $inv['invoice_no'],
                    'amount'              => $actualPay,
                    'discount_amount'     => $discAmt,
                    'discount_reason'     => $discReason,
                    'paid_total'          => $alreadyPaid,
                    'remaining'           => $remaining,
                    'pending_amount'      => round($pendingSum + $actualPay + $discAmt, 2),
                    'claimable_remaining' => max(0.0, round($claimable - $actualPay - $discAmt, 2)),
                    'is_partial'          => !$isProjectedFull,
                    'service_action'      => $serviceAction,
                    'status'              => $inv['status'],
                    'validation_status'   => 'pending',
                    'source_type'         => $sourceType,
                    'proof_url'           => $proofUrl,
                    'auto_reactivated'    => false,
                    'auto_isolated'       => false,
                    'mikrotik_sync'       => null,
                ];
            }

            $applied = $this->applyValidatedInvoiceEffects($inv, $actualPay, $method, $refNo, $now, $serviceAction, $serviceShieldUntil, $receivedBy, $discAmt, $actorId);
            $this->db->commit();

            $applied = $this->syncAutoUnisolirNetwork($applied);
            $this->dispatchPaymentPostEffects($inv, $applied, $method, $actualPay, $receivedBy, $actorId, false, $receiptNo);

            return [
                'payment_id'        => $paymentId,
                'receipt_no'        => $receiptNo,
                'reference_no'      => $refNo,
                'invoice_no'        => $inv['invoice_no'],
                'amount'            => $actualPay,
                'discount_amount'   => $applied['discount_applied'] ?? $discAmt,
                'discount_reason'   => $discReason,
                'paid_total'        => $applied['new_paid_total'],
                'remaining'         => $applied['new_remaining'],
                'is_partial'        => !$applied['is_fully_paid'],
                'service_action'    => $serviceAction,
                'status'            => $applied['new_status'],
                'validation_status' => 'validated',
                'cash_account_id'   => $resolvedCashAcc ? (int) $resolvedCashAcc['id'] : null,
                'cash_account_name' => $resolvedCashAcc ? (string) $resolvedCashAcc['name'] : null,
                'source_type'       => $sourceType,
                'proof_url'         => $proofUrl,
                'auto_reactivated'  => $applied['auto_reactivated'],
                'auto_isolated'     => !empty($applied['auto_isolated']),
                'mikrotik_sync'     => $applied['mikrotik_sync'],
            ];
        } catch (\Throwable $e) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function validateCustomerPayment(
        int $paymentId,
        array $actor,
        ?int $cashAccountId = null,
        ?float $overrideDiscount = null,
        ?string $overrideDiscountReason = null
    ): array {
        $now = date('Y-m-d H:i:s');
        $actorName = trim((string) ($actor['full_name'] ?? 'Admin')) ?: 'Admin';
        $actorId = !empty($actor['id']) ? (int) $actor['id'] : null;

        $this->db->beginTransaction();
        try {
            $pm = $this->db->queryOne('SELECT * FROM payments WHERE id = :id', [':id' => $paymentId]);
            if (!$pm) {
                throw new \RuntimeException('Data setoran/bukti pembayaran tidak ditemukan.');
            }
            $curSt = (string) ($pm['validation_status'] ?? 'validated');
            if ($curSt === 'validated') {
                throw new \RuntimeException("Setoran {$pm['receipt_no']} sudah divalidasi sebelumnya.");
            }
            if ($curSt === 'cancelled') {
                throw new \RuntimeException("Setoran {$pm['receipt_no']} sudah dibatalkan dan tidak dapat divalidasi.");
            }

            $inv = $this->loadInvoiceWithCustomer((int) $pm['invoice_id']);
            if (!$inv) {
                throw new \RuntimeException('Invoice terkait setoran ini tidak ditemukan.');
            }
            $actorRole = strtolower(trim((string) ($actor['role'] ?? '')));
            $actorPopId = !empty($actor['pop_id']) ? (int) $actor['pop_id'] : 0;
            if ($actorPopId > 0 && $actorRole !== 'superadmin' && (int) ($inv['pop_id'] ?? 0) !== $actorPopId) {
                throw new \RuntimeException('Anda tidak memiliki izin memvalidasi setoran cabang POP lain.');
            }
            if ($inv['status'] === 'paid') {
                throw new \RuntimeException("Invoice {$inv['invoice_no']} sudah berstatus LUNAS. Batalkan setoran duplikat ini.");
            }
            if (in_array((string) ($inv['status'] ?? ''), ['written_off', 'cancelled', 'void'], true)) {
                throw new \RuntimeException("Invoice {$inv['invoice_no']} sudah berstatus Hapus Buku / Stop Permanen. Batalkan setoran ini.");
            }

            $remaining = max(0.0, round((float) $inv['total_amount'] - (float) ($inv['paid_amount'] ?? 0), 2));
            $payAmt = round((float) $pm['amount'], 2);
            $origDisc = max(0.0, round((float) ($pm['discount_amount'] ?? 0), 2));
            $pmDisc = $overrideDiscount !== null ? max(0.0, round($overrideDiscount, 2)) : $origDisc;
            if ($payAmt < 0 || ($payAmt + $pmDisc) <= 0 || ($payAmt + $pmDisc) > ($remaining + 1.0)) {
                throw new \RuntimeException("Nominal setoran + diskon Rp " . number_format($payAmt + $pmDisc, 0, ',', '.') . " tidak valid terhadap sisa tagihan {$inv['invoice_no']} (Rp " . number_format($remaining, 0, ',', '.') . ').');
            }
            $actualDisc = min($remaining, $pmDisc);
            $actualPay = min(max(0.0, round($remaining - $actualDisc, 2)), $payAmt);

            $targetCashId = ($cashAccountId !== null && $cashAccountId > 0)
                ? $cashAccountId
                : (!empty($pm['cash_account_id']) ? (int) $pm['cash_account_id'] : null);
            $resolvedCashAcc = $this->resolveDefaultCashAccount((string) $pm['method'], $targetCashId);

            $applied = $this->applyValidatedInvoiceEffects(
                $inv,
                $actualPay,
                (string) $pm['method'],
                (string) ($pm['reference_no'] ?? $pm['receipt_no']),
                $now,
                (string) ($pm['service_action'] ?? 'keep'),
                !empty($pm['service_shield_until']) ? (string) $pm['service_shield_until'] : null,
                $actorName,
                $actualDisc,
                $actorId
            );

            $cleanReason = $overrideDiscountReason !== null
                ? mb_substr(trim($overrideDiscountReason), 0, 200)
                : trim((string) ($pm['discount_reason'] ?? ''));
            $pmUpdate = [
                'amount'            => $actualPay,
                'discount_amount'   => $actualDisc,
                'discount_reason'   => $actualDisc > 0 && $cleanReason !== '' ? $cleanReason : ($actualDisc <= 0 ? null : ($pm['discount_reason'] ?? null)),
                'validation_status' => 'validated',
                'cash_account_id'   => $resolvedCashAcc ? (int) $resolvedCashAcc['id'] : null,
                'validated_by'      => $actorName,
                'validated_at'      => $now,
            ];
            if ($overrideDiscount !== null && abs($actualDisc - $origDisc) >= 0.5 && $actualDisc > 0) {
                $baseNote = preg_replace('/\s*•\s*Diskon(?:\s+Validasi)?\s+Rp\s+[\d.,]+(?:\s*\([^)]*\))?/u', '', (string) ($pm['notes'] ?? ''));
                $discTxt = ' • Diskon Rp ' . number_format($actualDisc, 0, ',', '.') . ($cleanReason !== '' ? " ({$cleanReason})" : '');
                $pmUpdate['notes'] = mb_substr(trim((string) $baseNote) . $discTxt, 0, 500);
            }
            $this->db->update('payments', $pmUpdate, 'id = :id', [':id' => $paymentId]);

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        $applied = $this->syncAutoUnisolirNetwork($applied);
        $this->dispatchPaymentPostEffects($inv, $applied, (string) $pm['method'], $actualPay, $actorName, $actorId, true, (string) $pm['receipt_no']);

        return [
            'payment_id'        => $paymentId,
            'receipt_no'        => $pm['receipt_no'],
            'invoice_id'        => (int) $inv['id'],
            'invoice_no'        => $inv['invoice_no'],
            'customer_id'       => (int) $inv['customer_id'],
            'customer_name'     => $inv['full_name'],
            'amount'            => $actualPay,
            'discount_amount'   => $actualDisc,
            'paid_total'        => $applied['new_paid_total'],
            'remaining'         => $applied['new_remaining'],
            'status'            => $applied['new_status'],
            'validation_status' => 'validated',
            'cash_account_id'   => $resolvedCashAcc ? (int) $resolvedCashAcc['id'] : null,
            'cash_account_name' => $resolvedCashAcc ? (string) $resolvedCashAcc['name'] : 'Kas / Bank Default',
            'validated_by'      => $actorName,
            'validated_at'      => $now,
            'auto_reactivated'  => $applied['auto_reactivated'],
            'auto_isolated'     => !empty($applied['auto_isolated']),
            'mikrotik_sync'     => $applied['mikrotik_sync'],
        ];
    }

    public function validateBatchCustomerPayments(array $ids, array $actor, ?int $cashAccountId = null): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if (empty($cleanIds)) {
            throw new \RuntimeException('Pilih minimal 1 setoran menunggu validasi.');
        }

        $results = [];
        $errors = [];
        $totalAmount = 0.0;
        $reactivatedCount = 0;

        foreach ($cleanIds as $pid) {
            try {
                $r = $this->validateCustomerPayment($pid, $actor, $cashAccountId);
                $results[] = $r;
                $totalAmount += (float) $r['amount'];
                if (!empty($r['auto_reactivated'])) {
                    $reactivatedCount++;
                }
            } catch (\Throwable $e) {
                $errors[] = "ID #{$pid}: " . $e->getMessage();
            }
        }

        if (empty($results)) {
            throw new \RuntimeException($errors[0] ?? 'Tidak ada setoran yang berhasil divalidasi.');
        }

        return [
            'validated_count'   => count($results),
            'total_amount'      => round($totalAmount, 2),
            'reactivated_count' => $reactivatedCount,
            'results'           => $results,
            'errors'            => $errors,
        ];
    }

    public function cancelCustomerPayment(int $paymentId, string $reason, array $actor): array
    {
        $now = date('Y-m-d H:i:s');
        $actorName = trim((string) ($actor['full_name'] ?? 'Admin')) ?: 'Admin';
        $actorId = !empty($actor['id']) ? (int) $actor['id'] : null;
        $cleanReason = mb_substr(trim($reason) ?: 'Dibatalkan admin saat verifikasi pelunasan', 0, 500);

        $this->db->beginTransaction();
        try {
            $pm = $this->db->queryOne(
                "SELECT pay.*, i.invoice_no, c.full_name, c.pop_id
                 FROM payments pay
                 JOIN invoices i ON i.id = pay.invoice_id
                 JOIN customers c ON c.id = pay.customer_id
                 WHERE pay.id = :id",
                [':id' => $paymentId]
            );
            if (!$pm) {
                throw new \RuntimeException('Data setoran/bukti pembayaran tidak ditemukan.');
            }
            $actorRole = strtolower(trim((string) ($actor['role'] ?? '')));
            $actorPopId = !empty($actor['pop_id']) ? (int) $actor['pop_id'] : 0;
            if ($actorPopId > 0 && $actorRole !== 'superadmin' && (int) ($pm['pop_id'] ?? 0) !== $actorPopId) {
                throw new \RuntimeException('Anda tidak memiliki izin membatalkan setoran cabang POP lain.');
            }
            $curSt = (string) ($pm['validation_status'] ?? 'validated');
            if ($curSt === 'validated') {
                throw new \RuntimeException("Setoran {$pm['receipt_no']} sudah divalidasi masuk kas dan tidak boleh dibatalkan.");
            }
            if ($curSt === 'cancelled') {
                throw new \RuntimeException("Setoran {$pm['receipt_no']} sudah dibatalkan sebelumnya.");
            }

            $this->db->update('payments', [
                'validation_status' => 'cancelled',
                'cancelled_by'      => $actorName,
                'cancelled_at'      => $now,
                'cancel_reason'     => $cleanReason,
            ], 'id = :id', [':id' => $paymentId]);

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        $this->auth->audit(
            $actorId,
            $actorName,
            'PAYMENT_SETTLEMENT_CANCEL',
            "Batalkan setoran {$pm['receipt_no']} ({$pm['invoice_no']} • {$pm['full_name']}) Rp " . number_format((float) $pm['amount'], 0, ',', '.') . " — Alasan: {$cleanReason}",
            'invoice',
            (int) $pm['invoice_id']
        );

        return [
            'payment_id'        => $paymentId,
            'receipt_no'        => $pm['receipt_no'],
            'invoice_no'        => $pm['invoice_no'],
            'customer_name'     => $pm['full_name'],
            'amount'            => (float) $pm['amount'],
            'validation_status' => 'cancelled',
            'cancelled_by'      => $actorName,
            'cancelled_at'      => $now,
            'cancel_reason'     => $cleanReason,
        ];
    }

    /**
     * Revise / Reverse a validated settlement (e.g., wrong customer/invoice picked):
     * - Mode 'transfer': voids wrong payment row (preserves immutable ledger), restores wrong invoice/promises/Auto-Isolir,
     *                    and re-posts a validated settlement onto the correct target invoice & customer.
     * - Mode 'void':     voids wrong payment row cleanly, restores wrong invoice/promises/Auto-Isolir, removes from Cashbook.
     */
    public function reviseValidatedCustomerPayment(int $paymentId, array $in, array $actor): array
    {
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $actorName = trim((string) ($actor['full_name'] ?? 'Admin')) ?: 'Admin';
        $actorId = !empty($actor['id']) ? (int) $actor['id'] : null;
        $actorRole = strtolower(trim((string) ($actor['role'] ?? '')));
        $actorPopId = !empty($actor['pop_id']) ? (int) $actor['pop_id'] : 0;

        $mode = strtolower(trim((string) ($in['revise_mode'] ?? 'transfer')));
        if (!in_array($mode, ['transfer', 'void'], true)) {
            throw new \RuntimeException('Mode revisi harus "transfer" atau "void".');
        }
        $targetInvoiceId = (int) ($in['target_invoice_id'] ?? 0);
        $cleanReason = mb_substr(trim((string) ($in['reason'] ?? '')), 0, 450);
        if ($cleanReason === '') {
            throw new \RuntimeException('Alasan revisi setoran wajib diisi untuk audit keuangan.');
        }

        $wrongCustomerShouldIsolate = false;
        $wrongCustomerId = 0;
        $wrongCustomerName = '';
        $wrongInvoiceNo = '';
        $appliedTarget = null;
        $targetInv = null;
        $newPaymentId = null;
        $newReceiptNo = null;
        $targetCashAcc = null;

        $this->db->beginTransaction();
        try {
            $pm = $this->db->queryOne(
                "SELECT pay.*, i.invoice_no, i.total_amount AS inv_total, i.discount_amount AS inv_discount, i.due_date AS inv_due, i.installation_fee AS inv_psb,
                        c.full_name, c.pop_id AS cust_pop_id, c.status AS cust_status, c.is_free, c.auto_isolir_exempt
                 FROM payments pay
                 JOIN invoices i ON i.id = pay.invoice_id
                 JOIN customers c ON c.id = pay.customer_id
                 WHERE pay.id = :id",
                [':id' => $paymentId]
            );
            if (!$pm) {
                throw new \RuntimeException('Data setoran tidak ditemukan.');
            }
            if ((string) ($pm['validation_status'] ?? 'validated') !== 'validated') {
                throw new \RuntimeException("Setoran {$pm['receipt_no']} tidak berstatus Tervalidasi (status saat ini: {$pm['validation_status']}).");
            }
            if (in_array((string) ($pm['method'] ?? ''), ['Auto-Deduct Saldo Deposit', 'Saldo Deposit'], true)) {
                throw new \RuntimeException('Pembayaran potong saldo deposit tidak dapat direvisi melalui fitur pindah/void setoran ini.');
            }
            if ($actorPopId > 0 && $actorRole !== 'superadmin' && (int) ($pm['cust_pop_id'] ?? 0) !== $actorPopId) {
                throw new \RuntimeException('Anda tidak memiliki izin merevisi setoran cabang POP lain.');
            }

            $wrongInvoiceId = (int) $pm['invoice_id'];
            $wrongCustomerId = (int) $pm['customer_id'];
            $wrongCustomerName = (string) ($pm['full_name'] ?? '-');
            $wrongInvoiceNo = (string) ($pm['invoice_no'] ?? '-');
            $origAmount = round((float) $pm['amount'], 2);
            $origDiscount = max(0.0, round((float) ($pm['discount_amount'] ?? 0), 2));
            $origDiscReason = trim((string) ($pm['discount_reason'] ?? ''));

            if ($mode === 'transfer') {
                if ($targetInvoiceId <= 0) {
                    throw new \RuntimeException('Pilih tagihan / pelanggan tujuan yang benar terlebih dahulu.');
                }
                if ($targetInvoiceId === $wrongInvoiceId) {
                    throw new \RuntimeException('Tagihan tujuan sama dengan tagihan asal. Pilih pelanggan/tagihan yang berbeda atau gunakan mode Batalkan Validasi.');
                }
                $targetInv = $this->loadInvoiceWithCustomer($targetInvoiceId);
                if (!$targetInv) {
                    throw new \RuntimeException('Tagihan pelanggan tujuan tidak ditemukan.');
                }
                if ($actorPopId > 0 && $actorRole !== 'superadmin' && (int) ($targetInv['pop_id'] ?? 0) !== $actorPopId) {
                    throw new \RuntimeException('Anda tidak memiliki izin memindahkan setoran ke cabang POP lain.');
                }
                if (in_array((string) ($targetInv['status'] ?? ''), ['paid', 'written_off', 'cancelled', 'void'], true)) {
                    throw new \RuntimeException("Tagihan tujuan {$targetInv['invoice_no']} sudah berstatus {$targetInv['status']}.");
                }
                $targetRem = max(0.0, round((float) $targetInv['total_amount'] - (float) ($targetInv['paid_amount'] ?? 0), 2));
                $targetPend = $this->getPendingAmountForInvoice($targetInvoiceId);
                $targetClaimable = max(0.0, round($targetRem - $targetPend, 2));
                if (($origAmount + $origDiscount) > ($targetClaimable + 1.0)) {
                    throw new \RuntimeException("Nominal setoran + diskon (" . number_format($origAmount + $origDiscount, 0, ',', '.') . ") melebihi sisa dapat disetor tagihan {$targetInv['invoice_no']} (" . number_format($targetClaimable, 0, ',', '.') . '). Gunakan mode "Batalkan Validasi (Void)" lalu input ulang dengan nominal yang tepat.');
                }
            }

            // 1. Mark wrong payment as cancelled (immutable audit history; automatically excluded from Cashbook)
            $cancelTag = $mode === 'transfer'
                ? "[REVISI PINDAH -> {$targetInv['invoice_no']} ({$targetInv['full_name']})] {$cleanReason}"
                : "[REVISI BATAL/VOID] {$cleanReason}";
            $this->db->update('payments', [
                'validation_status' => 'cancelled',
                'cancelled_by'      => $actorName,
                'cancelled_at'      => $now,
                'cancel_reason'     => mb_substr($cancelTag, 0, 500),
            ], 'id = :id', [':id' => $paymentId]);

            // 2. Recompute wrong invoice total (restore settlement discount) & paid_amount strictly from remaining validated payments
            $remValRow = $this->db->queryOne(
                "SELECT COALESCE(SUM(amount), 0) AS s, MAX(method) AS last_method, MAX(reference_no) AS last_ref, MAX(COALESCE(validated_at, paid_at)) AS last_dt
                 FROM payments
                 WHERE invoice_id = :iid AND COALESCE(validation_status, 'validated') = 'validated'",
                [':iid' => $wrongInvoiceId]
            );
            $restoredPaid = round((float) ($remValRow['s'] ?? 0), 2);
            $wrongTotal = round(((float) ($pm['inv_total'] ?? 0)) + $origDiscount, 2);
            $restoredInvDisc = max(0.0, round(((float) ($pm['inv_discount'] ?? 0)) - $origDiscount, 2));
            $wrongDue = (string) ($pm['inv_due'] ?? '');

            if ($restoredPaid >= ($wrongTotal - 1.0) && $wrongTotal > 0) {
                $restoredStatus = 'paid';
                $restoredPaidClamped = $wrongTotal;
            } elseif ($restoredPaid > 0.01) {
                $restoredStatus = 'partial';
                $restoredPaidClamped = $restoredPaid;
            } elseif ($wrongDue !== '' && $wrongDue < $today) {
                $restoredStatus = 'overdue';
                $restoredPaidClamped = 0.0;
            } else {
                $restoredStatus = 'unpaid';
                $restoredPaidClamped = 0.0;
            }

            $invRestore = [
                'total_amount'    => $wrongTotal,
                'discount_amount' => $restoredInvDisc,
                'paid_amount'     => $restoredPaidClamped,
                'status'          => $restoredStatus,
                'payment_method'  => $restoredPaidClamped > 0.01 ? (string) ($remValRow['last_method'] ?? '') : '',
                'payment_ref'     => $restoredPaidClamped > 0.01 ? (string) ($remValRow['last_ref'] ?? '') : null,
                'paid_at'         => $restoredStatus === 'paid' ? ($remValRow['last_dt'] ?: $now) : null,
            ];
            $this->db->update('invoices', $invRestore, 'id = :id', [':id' => $wrongInvoiceId]);

            // Restore PSB / active/breached promise on wrong invoice if no longer paid
            if ($restoredStatus !== 'paid') {
                if ((float) ($pm['inv_psb'] ?? 0) > 0) {
                    $otherPaidPsb = (int) ($this->db->queryOne(
                        "SELECT COUNT(*) AS c FROM invoices WHERE customer_id = :cid AND id != :iid AND status = 'paid' AND COALESCE(installation_fee, 0) > 0",
                        [':cid' => $wrongCustomerId, ':iid' => $wrongInvoiceId]
                    )['c'] ?? 0);
                    if ($otherPaidPsb === 0) {
                        $this->db->update('customers', ['installation_paid' => 0], 'id = :id', [':id' => $wrongCustomerId]);
                    }
                }
                $fulfilledProm = $this->db->queryOne(
                    "SELECT * FROM payment_promises WHERE invoice_id = :iid AND status = 'fulfilled' ORDER BY id DESC LIMIT 1",
                    [':iid' => $wrongInvoiceId]
                );
                if ($fulfilledProm) {
                    $promRestSt = ((string) ($fulfilledProm['promised_date'] ?? '') < $today) ? 'breached' : 'active';
                    $this->db->update('payment_promises', [
                        'status'       => $promRestSt,
                        'fulfilled_at' => null,
                    ], 'id = :id', [':id' => (int) $fulfilledProm['id']]);
                    if ($promRestSt === 'active') {
                        $this->db->update('customers', ['promise_to_pay_until' => $fulfilledProm['promised_date']], 'id = :id', [':id' => $wrongCustomerId]);
                    }
                }
            }

            $maxSpbRow = $this->db->queryOne(
                "SELECT MAX(promised_date) AS mx FROM payment_promises WHERE customer_id = :cid AND status = 'active' AND COALESCE(service_action, 'on') = 'on' AND promised_date >= :td",
                [':cid' => $wrongCustomerId, ':td' => $today]
            );
            $maxPayShieldRow = $this->db->queryOne(
                "SELECT MAX(service_shield_until) AS mx FROM payments WHERE customer_id = :cid AND COALESCE(validation_status, 'validated') = 'validated' AND COALESCE(service_action, 'keep') = 'on' AND COALESCE(service_shield_until, '') >= :td",
                [':cid' => $wrongCustomerId, ':td' => $today]
            );
            $recomputedShield = max((string) ($maxSpbRow['mx'] ?? ''), (string) ($maxPayShieldRow['mx'] ?? ''));
            $this->db->update('customers', ['promise_to_pay_until' => $recomputedShield !== '' ? $recomputedShield : null], 'id = :id', [':id' => $wrongCustomerId]);

            // Re-evaluate whether wrong customer must return to isolated status
            if (($pm['cust_status'] ?? '') === 'active' && empty($pm['is_free']) && empty($pm['auto_isolir_exempt'])) {
                $overdueCnt = (int) ($this->db->queryOne(
                    "SELECT COUNT(*) AS c FROM invoices
                     WHERE customer_id = :cid
                       AND (status = 'overdue' OR (status IN ('unpaid', 'partial') AND COALESCE(due_date, '') != '' AND due_date < :td))",
                    [':cid' => $wrongCustomerId, ':td' => $today]
                )['c'] ?? 0);
                if ($overdueCnt > 0 && $recomputedShield === '') {
                    $wrongCustomerShouldIsolate = true;
                }
            }

            // 3. Mode 'transfer': issue clean validated payment onto the correct customer/invoice
            if ($mode === 'transfer' && $targetInv) {
                $targetActualDisc = min($targetClaimable, $origDiscount);
                $targetMaxCash = max(0.0, round($targetClaimable - $targetActualDisc, 2));
                $targetActualPay = min($targetMaxCash, $origAmount);
                $ym = date('Ym');
                $paySeq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM payments')['m'] ?? 0)) + 5001;
                $newReceiptNo = "RCP/{$ym}/" . str_pad((string) $paySeq, 4, '0', STR_PAD_LEFT);
                while ($this->db->queryOne('SELECT id FROM payments WHERE receipt_no = :r', [':r' => $newReceiptNo])) {
                    $paySeq++;
                    $newReceiptNo = "RCP/{$ym}/" . str_pad((string) $paySeq, 4, '0', STR_PAD_LEFT);
                }
                $newRefNo = 'REV-' . strtoupper(substr(md5($pm['receipt_no'] . $targetInv['invoice_no'] . microtime(true)), 0, 10));
                $reqAccId = !empty($pm['cash_account_id']) ? (int) $pm['cash_account_id'] : null;
                $targetCashAcc = $this->resolveDefaultCashAccount((string) $pm['method'], $reqAccId);

                $newPaymentId = $this->db->insert('payments', [
                    'receipt_no'        => $newReceiptNo,
                    'invoice_id'        => $targetInvoiceId,
                    'customer_id'       => (int) $targetInv['customer_id'],
                    'amount'            => $targetActualPay,
                    'discount_amount'   => $targetActualDisc,
                    'discount_reason'   => $origDiscReason !== '' ? $origDiscReason : null,
                    'method'            => (string) $pm['method'],
                    'channel'           => (string) ($pm['channel'] ?: 'Revisi Validasi Setoran'),
                    'reference_no'      => $newRefNo,
                    'received_by'       => (string) ($pm['received_by'] ?: $actorName),
                    'notes'             => mb_substr("[Revisi dari {$pm['receipt_no']} • {$wrongCustomerName}] {$cleanReason}", 0, 500),
                    'validation_status' => 'validated',
                    'source_type'       => (string) ($pm['source_type'] ?? 'collector'),
                    'proof_url'         => $pm['proof_url'] ?? null,
                    'sender_name'       => $pm['sender_name'] ?? null,
                    'transfer_bank'     => $pm['transfer_bank'] ?? null,
                    'cash_account_id'   => $targetCashAcc ? (int) $targetCashAcc['id'] : null,
                    'validated_by'      => $actorName,
                    'validated_at'      => $now,
                    'paid_at'           => (string) ($pm['paid_at'] ?: $now),
                    'created_at'        => $now,
                ]);

                $appliedTarget = $this->applyValidatedInvoiceEffects(
                    $targetInv,
                    $targetActualPay,
                    (string) $pm['method'],
                    $newRefNo,
                    $now,
                    'keep',
                    null,
                    $actorName,
                    $targetActualDisc
                );
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        // Post-commit network sync (Auto-Isolir wrong customer if overdue & Auto Un-Isolir right customer if eligible)
        if ($wrongCustomerShouldIsolate && $wrongCustomerId > 0) {
            try {
                $this->isolateCustomer($wrongCustomerId, $actor, "Revisi setoran {$wrongInvoiceNo}: {$cleanReason}");
            } catch (\Throwable $_) {
            }
        }
        if ($appliedTarget && $targetInv) {
            $appliedTarget = $this->syncAutoUnisolirNetwork($appliedTarget);
            $this->dispatchPaymentPostEffects(
                $targetInv,
                $appliedTarget,
                (string) ($pm['method'] ?? 'Tunai'),
                $origAmount,
                $actorName,
                $actorId,
                true,
                (string) $newReceiptNo
            );
        }

        $auditDesc = $mode === 'transfer' && $targetInv
            ? "Revisi setoran {$pm['receipt_no']} Rp " . number_format($origAmount, 0, ',', '.') . ": dipindahkan dari {$wrongCustomerName} ({$wrongInvoiceNo}) -> {$targetInv['full_name']} ({$targetInv['invoice_no']} / {$newReceiptNo}) — {$cleanReason}"
            : "Revisi batal/void setoran {$pm['receipt_no']} ({$wrongCustomerName} • {$wrongInvoiceNo}) Rp " . number_format($origAmount, 0, ',', '.') . " — {$cleanReason}";
        $this->auth->audit($actorId, $actorName, 'PAYMENT_SETTLEMENT_REVISE', $auditDesc, 'invoice', $wrongInvoiceId);

        return [
            'mode'                  => $mode,
            'old_payment_id'        => $paymentId,
            'old_receipt_no'        => (string) ($pm['receipt_no'] ?? ''),
            'wrong_customer_name'   => $wrongCustomerName,
            'wrong_invoice_no'      => $wrongInvoiceNo,
            'wrong_invoice_status'  => $restoredStatus,
            'wrong_reisolated'      => $wrongCustomerShouldIsolate,
            'new_payment_id'        => $newPaymentId,
            'new_receipt_no'        => $newReceiptNo,
            'target_invoice_no'     => $targetInv ? (string) $targetInv['invoice_no'] : null,
            'target_customer_name'  => $targetInv ? (string) $targetInv['full_name'] : null,
            'target_invoice_status' => $appliedTarget ? (string) $appliedTarget['new_status'] : null,
            'target_reactivated'    => $appliedTarget ? (bool) $appliedTarget['auto_reactivated'] : false,
            'cash_account_name'     => $targetCashAcc ? (string) $targetCashAcc['name'] : null,
            'amount'                => $origAmount,
        ];
    }

    public function isolateCustomer(int $customerId, array $actor, string $reason = 'Tagihan melewati jatuh tempo'): array
    {
        $customer = $this->db->queryOne(
            'SELECT c.*, p.name AS package_name, r.isolir_profile
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id
             LEFT JOIN routers r ON r.id = c.router_id
             WHERE c.id = :id',
            [':id' => $customerId]
        );
        if (!$customer) {
            throw new \RuntimeException('Pelanggan tidak ditemukan.');
        }

        $this->db->update('customers', [
            'status' => 'isolated',
            'is_online' => 0,
            'current_rx_mbps' => 0,
            'current_tx_mbps' => 0,
            'isolated_at' => date('Y-m-d H:i:s'),
        ], 'id = :id', [':id' => $customerId]);

        $radInfo = $this->syncCustomerRadiusState($customerId, 'isolated', $reason, true);

        $latestInv = $this->db->queryOne(
            "SELECT * FROM invoices WHERE customer_id = :cid AND status != 'paid' ORDER BY due_date ASC LIMIT 1",
            [':cid' => $customerId]
        );
        if (!empty($customer['phone'])) {
            $waMsg = $this->notifier->renderTemplate('ISOLIR_NOTICE', [
                'nama' => $customer['full_name'],
                'paket' => $customer['package_name'] ?? 'Internet Fiber',
                'invoice_no' => $latestInv['invoice_no'] ?? '-',
                'total' => number_format((float) ($latestInv['total_amount'] ?? 0), 0, ',', '.'),
            ]);
            $this->notifier->sendWhatsApp($customerId, $customer['full_name'], $customer['phone'], $waMsg, 'ISOLIR_NOTICE');
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 1),
            $actor['full_name'] ?? 'Auto-Isolir Engine',
            'CUSTOMER_ISOLIR',
            "Isolir layanan {$customer['full_name']} ({$customer['customer_code']}) — {$reason}",
            'customer',
            $customerId
        );

        return ['ok' => true, 'customer' => $customer['full_name'], 'mikrotik' => $radInfo['note'] ?? 'Status & EXRadius diubah ke Isolir'];
    }

    public function activateCustomer(int $customerId, array $actor): array
    {
        $customer = $this->db->queryOne(
            'SELECT c.*, p.mikrotik_profile, p.speed_down_mbps, p.speed_up_mbps FROM customers c LEFT JOIN packages p ON p.id = c.package_id WHERE c.id = :id',
            [':id' => $customerId]
        );
        if (!$customer) {
            throw new \RuntimeException('Pelanggan tidak ditemukan.');
        }

        $radInfo = $this->syncCustomerRadiusState($customerId, 'active', 'Aktivasi / Un-Isolir Layanan', true);

        $rx = round(max(8, ((float) ($customer['speed_down_mbps'] ?? 50)) * 0.52), 2);
        $tx = round(max(3, ((float) ($customer['speed_up_mbps'] ?? 20)) * 0.38), 2);
        $this->db->update('customers', [
            'status' => 'active',
            'is_online' => 1,
            'current_rx_mbps' => $rx,
            'current_tx_mbps' => $tx,
            'isolated_at' => null,
        ], 'id = :id', [':id' => $customerId]);

        $this->auth->audit(
            (int) ($actor['id'] ?? 1),
            $actor['full_name'] ?? 'Admin',
            'CUSTOMER_ACTIVATE',
            "Aktivasi / Un-Isolir layanan {$customer['full_name']} ({$customer['customer_code']})",
            'customer',
            $customerId
        );

        return ['ok' => true, 'customer' => $customer['full_name'], 'mikrotik' => $radInfo['note'] ?? 'Status & EXRadius pelanggan diaktifkan'];
    }

    /**
     * Synchronize customer isolation/suspension/active state to FreeRADIUS SQL tables and fire CoA PoD UDP 3799.
     */
    public function syncCustomerRadiusState(int $customerId, string $targetState, string $reason = '', bool $sendCoa = true): array
    {
        $c = $this->db->queryOne(
            'SELECT c.id, c.pppoe_username, c.pppoe_password, c.bonus_hotspot_enabled, c.bonus_hotspot_username, c.bonus_hotspot_password,
                    p.mikrotik_profile, p.code AS pkg_code, r.isolir_profile
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id
             LEFT JOIN routers r ON r.id = c.router_id
             WHERE c.id = :id',
            [':id' => $customerId]
        );
        if (!$c) {
            return ['ok' => false, 'note' => 'Pelanggan tidak ditemukan'];
        }

        $activeGrp = trim((string) ($c['mikrotik_profile'] ?? '')) ?: (trim((string) ($c['pkg_code'] ?? '')) ?: 'PROF-HOME-50M');
        $isolirGrp = trim((string) ($c['isolir_profile'] ?? '')) ?: 'ISOLIR-EXPIRED';
        $accounts = [];
        if (!empty($c['pppoe_username'])) {
            $accounts[] = ['user' => trim((string) $c['pppoe_username']), 'pass' => (string) ($c['pppoe_password'] ?? ''), 'grp' => $activeGrp];
        }
        if (!empty($c['bonus_hotspot_enabled']) && !empty($c['bonus_hotspot_username'])) {
            $accounts[] = ['user' => trim((string) $c['bonus_hotspot_username']), 'pass' => (string) ($c['bonus_hotspot_password'] ?? ''), 'grp' => 'PROF-HS-BONUS'];
        }

        $radSvc = new RadiusService($this->db);
        $coaNotes = [];
        foreach ($accounts as $acc) {
            $u = $acc['user'];
            if ($u === '') continue;

            if ($targetState === 'isolated') {
                $this->db->execute("DELETE FROM radcheck WHERE LOWER(username) = LOWER(:u) AND attribute = 'Auth-Type'", [':u' => $u]);
                $this->db->execute('DELETE FROM radusergroup WHERE LOWER(username) = LOWER(:u)', [':u' => $u]);
                $this->db->insert('radusergroup', ['username' => $u, 'groupname' => $isolirGrp, 'priority' => 1]);
            } elseif (in_array($targetState, ['suspended', 'terminated'], true)) {
                $this->db->execute("DELETE FROM radcheck WHERE LOWER(username) = LOWER(:u) AND attribute = 'Auth-Type'", [':u' => $u]);
                $this->db->insert('radcheck', ['username' => $u, 'attribute' => 'Auth-Type', 'op' => ':=', 'value' => 'Reject']);
            } else {
                $this->db->execute("DELETE FROM radcheck WHERE LOWER(username) = LOWER(:u) AND attribute = 'Auth-Type'", [':u' => $u]);
                if ($acc['pass'] !== '') {
                    $pwRow = $this->db->queryOne("SELECT id FROM radcheck WHERE LOWER(username) = LOWER(:u) AND attribute = 'Cleartext-Password' LIMIT 1", [':u' => $u]);
                    if (!$pwRow) {
                        $this->db->insert('radcheck', ['username' => $u, 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => $acc['pass']]);
                    }
                }
                $this->db->execute('DELETE FROM radusergroup WHERE LOWER(username) = LOWER(:u)', [':u' => $u]);
                $this->db->insert('radusergroup', ['username' => $u, 'groupname' => $acc['grp'], 'priority' => 1]);
            }

            if ($sendCoa) {
                try {
                    $dRes = $radSvc->disconnectSession(0, $u, ['id' => 1, 'full_name' => 'EXRadius Sync']);
                    if (!empty($dRes['note'])) $coaNotes[] = $dRes['note'];
                } catch (\Throwable $e) {
                    $coaNotes[] = $e->getMessage();
                }
            }
        }

        $note = ($targetState === 'isolated' ? "Group {$isolirGrp}" : ($targetState === 'active' ? "Group {$activeGrp}" : 'Auth-Type Reject'))
            . (!empty($coaNotes) ? ' • ' . $coaNotes[0] : '');
        return ['ok' => true, 'note' => $note];
    }

    public function createPaymentPromise(int $invoiceId, string $promisedDate, string $reason, bool $autoUnisolir, array $actor, ?int $popScope = null, ?string $serviceAction = null): array
    {
        $promisedDate = trim($promisedDate);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $promisedDate)) {
            throw new \RuntimeException('Format tanggal janji bayar harus YYYY-MM-DD.');
        }
        $today = date('Y-m-d');
        if ($promisedDate < $today) {
            throw new \RuntimeException('Tanggal janji bayar tidak boleh mundur sebelum hari ini.');
        }
        $inv = $this->db->queryOne(
            'SELECT i.*, c.pop_id AS pop_id, c.full_name, c.phone, c.status AS customer_status FROM invoices i JOIN customers c ON c.id = i.customer_id WHERE i.id = :id',
            [':id' => $invoiceId]
        );
        if (!$inv) {
            throw new \RuntimeException('Invoice tidak ditemukan.');
        }
        if ($popScope && $popScope > 0 && !empty($inv['pop_id']) && (int) $inv['pop_id'] !== $popScope) {
            throw new \RuntimeException('Akses ditolak: invoice berada di cabang POP lain.');
        }
        if (in_array((string) ($inv['status'] ?? ''), ['paid', 'written_off', 'cancelled', 'void'], true)) {
            throw new \RuntimeException("Invoice berstatus {$inv['status']}, tidak dapat dibuatkan Surat Janji Bayar.");
        }
        if (($inv['customer_status'] ?? '') === 'terminated') {
            throw new \RuntimeException('Pelanggan berstatus Stop Permanen, tidak dapat dibuatkan Surat Janji Bayar.');
        }

        $cleanSa = $serviceAction !== null ? strtolower(trim($serviceAction)) : '';
        $effectiveAction = in_array($cleanSa, ['on', 'off'], true) ? $cleanSa : ($autoUnisolir ? 'on' : 'off');
        $autoUnisolir = ($effectiveAction === 'on');

        $now = date('Y-m-d H:i:s');
        $ym = date('Ym');
        $seq = ((int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM payment_promises')['c'] ?? 0)) + 1;
        $letterNo = "SPB/{$ym}/" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        $remaining = max(0, round((float) $inv['total_amount'] - (float) ($inv['paid_amount'] ?? 0), 2));

        // Supersede any old active promise on same invoice
        $this->db->execute("UPDATE payment_promises SET status = 'cancelled' WHERE invoice_id = :iid AND status = 'active'", [':iid' => $invoiceId]);

        $promiseId = $this->db->insert('payment_promises', [
            'letter_no' => $letterNo,
            'invoice_id' => $invoiceId,
            'customer_id' => $inv['customer_id'],
            'promised_date' => $promisedDate,
            'promised_amount' => $remaining,
            'reason' => trim($reason) ?: 'Komitmen pelunasan tagihan sesuai tanggal janji bayar.',
            'auto_unisolir' => $autoUnisolir ? 1 : 0,
            'service_action' => $effectiveAction,
            'status' => 'active',
            'created_by' => $actor['full_name'] ?? 'Admin',
            'created_at' => $now,
        ]);

        $unisolated = false;
        $isolated = false;
        if ($effectiveAction === 'on') {
            // Internet Nyala: lindungi dari Auto-Isolir (pertahankan tanggal shield terpanjang bila ada janji aktif lain) & buka isolir bila terisolir
            $curCustProm = (string) ($this->db->queryOne('SELECT promise_to_pay_until FROM customers WHERE id = :id', [':id' => $inv['customer_id']])['promise_to_pay_until'] ?? '');
            $nextShield = ($curCustProm >= $today && $curCustProm > $promisedDate) ? $curCustProm : $promisedDate;
            $this->db->update('customers', ['promise_to_pay_until' => $nextShield], 'id = :id', [':id' => $inv['customer_id']]);
            if ($inv['customer_status'] === 'isolated') {
                $this->activateCustomer((int) $inv['customer_id'], $actor);
                $unisolated = true;
            }
        } else {
            // Internet Mati: cabut perisai janji & isolir segera bila pelanggan masih aktif
            $this->db->update('customers', ['promise_to_pay_until' => null], 'id = :id', [':id' => $inv['customer_id']]);
            if ($inv['customer_status'] === 'active') {
                $this->isolateCustomer((int) $inv['customer_id'], $actor, "Surat Janji Bayar {$letterNo} s/d {$promisedDate} (Internet Mati s/d Lunas)");
                $isolated = true;
            }
        }

        if (!empty($inv['phone'])) {
            $baseUrl = app_base_url();
            $statusLine = $effectiveAction === 'on'
                ? "• Status Layanan: *INTERNET NYALA s/d {$promisedDate}" . ($unisolated ? ' (Auto Un-Isolir)' : '') . "*\n"
                : "• Status Layanan: *INTERNET MATI / TERISOLIR hingga lunas*\n";
            $waMsg = "Halo *{$inv['full_name']}*,\n\n*Surat Janji Bayar ({$letterNo})* untuk tagihan *{$inv['invoice_no']}* sebesar *Rp " . number_format($remaining, 0, ',', '.') . "* telah diterbitkan.\n• Tanggal Janji Pelunasan: *{$promisedDate}*\n{$statusLine}\nLihat/cetak Surat Janji Resmi:\n{$baseUrl}/print.php?type=promise&promise_id={$promiseId}\n\nMohon lunasi tepat waktu agar layanan berjalan lancar.";
            $this->notifier->sendWhatsApp((int) $inv['customer_id'], $inv['full_name'], $inv['phone'], $waMsg, 'PROMISE_LETTER');
        }

        $auditExtra = $effectiveAction === 'on'
            ? ($unisolated ? ' + Internet Nyala (Auto Un-Isolir)' : ' + Internet Nyala (Dilindungi)')
            : ($isolated ? ' + Internet Mati (Auto-Isolir Sekarang)' : ' + Internet Mati (Tetap Terisolir)');
        $this->auth->audit(
            (int) ($actor['id'] ?? 1),
            $actor['full_name'] ?? 'Admin',
            'PROMISE_LETTER_CREATE',
            "Terbitkan Surat Janji Bayar {$letterNo} untuk {$inv['full_name']} ({$inv['invoice_no']}) s/d {$promisedDate}{$auditExtra}",
            'payment_promise',
            $promiseId
        );

        return [
            'id' => $promiseId,
            'letter_no' => $letterNo,
            'promised_date' => $promisedDate,
            'promised_amount' => $remaining,
            'service_action' => $effectiveAction,
            'auto_unisolated' => $unisolated,
            'auto_isolated' => $isolated,
        ];
    }

    public function cancelPaymentPromise(int $promiseId, array $actor, ?int $popScope = null): array
    {
        $pr = $this->db->queryOne(
            'SELECT pp.*, c.pop_id AS pop_id FROM payment_promises pp JOIN customers c ON c.id = pp.customer_id WHERE pp.id = :id',
            [':id' => $promiseId]
        );
        if (!$pr) {
            throw new \RuntimeException('Surat Janji Bayar tidak ditemukan.');
        }
        if ($popScope && $popScope > 0 && !empty($pr['pop_id']) && (int) $pr['pop_id'] !== $popScope) {
            throw new \RuntimeException('Akses ditolak: Surat Janji Bayar berada di cabang POP lain.');
        }
        $this->db->update('payment_promises', ['status' => 'cancelled'], 'id = :id', [':id' => $promiseId]);
        $remMax = $this->db->queryOne(
            "SELECT MAX(promised_date) AS max_dt FROM payment_promises WHERE customer_id = :cid AND status = 'active'",
            [':cid' => $pr['customer_id']]
        );
        $this->db->update('customers', ['promise_to_pay_until' => ($remMax && !empty($remMax['max_dt'])) ? $remMax['max_dt'] : null], 'id = :id', [':id' => $pr['customer_id']]);
        $this->auth->audit((int) ($actor['id'] ?? 1), $actor['full_name'] ?? 'Admin', 'PROMISE_LETTER_CANCEL', "Membatalkan Surat Janji Bayar {$pr['letter_no']}", 'payment_promise', $promiseId);
        return ['id' => $promiseId, 'letter_no' => $pr['letter_no']];
    }

    public function runAutoIsolirBatch(array $actor, ?int $popScope = null): array
    {
        $settings = $this->notifier->getSettings();
        $graceDays = max(0, min(30, (int) ($settings['cycle_grace_days'] ?? $settings['auto_isolir_grace_days'] ?? 3)));
        $cutoffDate = date('Y-m-d', strtotime("-{$graceDays} days"));
        $today = date('Y-m-d');

        // Mark overdue unpaid invoices
        $this->db->execute(
            "UPDATE invoices SET status = 'overdue' WHERE status = 'unpaid' AND due_date < :today",
            [':today' => $today]
        );

        // Auto-mark expired active Surat Janji Bayar as breached (Wanprestasi)
        $this->db->execute(
            "UPDATE payment_promises SET status = 'breached' WHERE status = 'active' AND promised_date < :today",
            [':today' => $today]
        );

        $isoParams = [':cutoff' => $cutoffDate];
        $popCond = '';
        if ($popScope && $popScope > 0) {
            $popCond = ' AND c.pop_id = :ipid';
            $isoParams[':ipid'] = $popScope;
        }
        $targets = $this->db->query(
            "SELECT c.id, c.full_name, c.customer_code, c.auto_isolir_exempt, c.is_free, c.free_until, c.promise_to_pay_until, i.invoice_no, i.due_date, i.total_amount
             FROM customers c
             JOIN invoices i ON i.customer_id = c.id
             WHERE c.status = 'active' AND i.status IN ('unpaid', 'overdue', 'partial') AND i.due_date <= :cutoff{$popCond}
             ORDER BY i.due_date ASC, i.id ASC",
            $isoParams
        );

        $isolatedList = [];
        $seenCustIds = [];
        foreach ($targets as $t) {
            $cid = (int) $t['id'];
            if (isset($seenCustIds[$cid])) {
                continue;
            }
            if ((int) ($t['auto_isolir_exempt'] ?? 0) === 1) {
                continue;
            }
            if ((int) ($t['is_free'] ?? 0) === 1 && (empty($t['free_until']) || $t['free_until'] >= $today)) {
                continue;
            }
            if (!empty($t['promise_to_pay_until']) && $t['promise_to_pay_until'] >= $today) {
                continue;
            }
            $seenCustIds[$cid] = true;
            $this->isolateCustomer($cid, $actor, "Auto-Isolir melewati grace period {$graceDays} hari (Invoice {$t['invoice_no']})");
            $isolatedList[] = $t;
        }

        return [
            'grace_days' => $graceDays,
            'cutoff_date' => $cutoffDate,
            'isolated_count' => count($isolatedList),
            'isolated_customers' => $isolatedList,
        ];
    }

    public function getCustomerTerminationPreview(int $customerId, ?int $popScope = null): array
    {
        $c = $this->db->queryOne(
            "SELECT c.*, p.name AS package_name, p.price AS package_price,
                    o.code AS odp_code, o.name AS odp_name, o.total_ports, o.used_ports,
                    r.name AS router_name, pop.code AS pop_code, pop.name AS pop_name
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id
             LEFT JOIN odp_nodes o ON o.id = c.odp_id
             LEFT JOIN routers r ON r.id = c.router_id
             LEFT JOIN pops pop ON pop.id = c.pop_id
             WHERE c.id = :id",
            [':id' => $customerId]
        );
        if (!$c) {
            throw new \RuntimeException('Pelanggan tidak ditemukan.');
        }
        if ($popScope && !empty($c['pop_id']) && (int) $c['pop_id'] !== $popScope) {
            throw new \RuntimeException('Akses ditolak: pelanggan berada di POP cabang lain.');
        }

        $today = date('Y-m-d');
        $todayTs = strtotime($today);
        $openInvoices = $this->db->query(
            "SELECT id, invoice_no, billing_period, issue_date, due_date, total_amount, COALESCE(paid_amount, 0) AS paid_amount, status
             FROM invoices
             WHERE customer_id = :cid AND status IN ('unpaid', 'overdue', 'partial')
             ORDER BY due_date ASC, id ASC",
            [':cid' => $customerId]
        );
        $totalUnpaid = 0.0;
        $maxOverdueDays = 0;
        foreach ($openInvoices as &$inv) {
            $rem = max(0.0, round((float) $inv['total_amount'] - (float) $inv['paid_amount'], 2));
            $inv['remaining_amount'] = $rem;
            $dueTs = !empty($inv['due_date']) ? strtotime((string) $inv['due_date']) : $todayTs;
            $odDays = $dueTs < $todayTs ? (int) floor(($todayTs - $dueTs) / 86400) : 0;
            $inv['overdue_days'] = $odDays;
            if ($odDays > $maxOverdueDays) {
                $maxOverdueDays = $odDays;
            }
            $totalUnpaid += $rem;
        }
        unset($inv);

        $pendingPays = $this->db->query(
            "SELECT id, receipt_no, invoice_id, amount, method, paid_at
             FROM payments
             WHERE customer_id = :cid AND COALESCE(validation_status, 'validated') = 'pending'",
            [':cid' => $customerId]
        );
        $pendingAmount = array_sum(array_map(static fn ($x) => (float) ($x['amount'] ?? 0), $pendingPays));

        $activePromises = $this->db->query(
            "SELECT id, letter_no, promised_date, promised_amount, status
             FROM payment_promises
             WHERE customer_id = :cid AND status IN ('active', 'breached')",
            [':cid' => $customerId]
        );

        $openTicketsCnt = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS c FROM tickets WHERE customer_id = :cid AND status IN ('open', 'in_progress')",
            [':cid' => $customerId]
        )['c'] ?? 0);

        $activeTunnelsCnt = 0;
        try {
            $activeTunnelsCnt = (int) ($this->db->queryOne(
                "SELECT COUNT(*) AS c FROM ont_remote_sessions WHERE customer_id = :cid AND tunnel_status = 'active'",
                [':cid' => $customerId]
            )['c'] ?? 0);
        } catch (\Throwable $e) {
            $activeTunnelsCnt = 0;
        }

        $cashAccounts = $this->db->query(
            'SELECT id, code, name, account_type, is_default, pop_id FROM cash_accounts ORDER BY is_default DESC, id ASC'
        );

        $c['credit_balance'] = round((float) ($c['credit_balance'] ?? 0), 2);

        return [
            'customer'               => $c,
            'open_invoices'          => $openInvoices,
            'open_invoices_count'    => count($openInvoices),
            'total_unpaid'           => round($totalUnpaid, 2),
            'max_overdue_days'       => $maxOverdueDays,
            'pending_payments'       => $pendingPays,
            'pending_payments_count' => count($pendingPays),
            'pending_amount'         => round($pendingAmount, 2),
            'active_promises'        => $activePromises,
            'active_promises_count'  => count($activePromises),
            'open_tickets_count'     => $openTicketsCnt,
            'active_tunnels_count'   => $activeTunnelsCnt,
            'credit_balance'         => $c['credit_balance'],
            'cash_accounts'          => $cashAccounts,
        ];
    }

    public function terminateCustomer(int $customerId, array $in, array $actor, ?int $popScope = null, string $sourceContext = 'CRM'): array
    {
        $c = $this->db->queryOne('SELECT * FROM customers WHERE id = :id', [':id' => $customerId]);
        if (!$c) {
            throw new \RuntimeException('Pelanggan tidak ditemukan.');
        }
        if ($popScope && !empty($c['pop_id']) && (int) $c['pop_id'] !== $popScope) {
            throw new \RuntimeException('Akses ditolak: pelanggan berada di POP cabang lain.');
        }
        if (($c['status'] ?? '') === 'terminated') {
            throw new \RuntimeException('Pelanggan ini sudah berstatus Stop Permanen (Berhenti).');
        }

        $reason = mb_substr(trim((string) ($in['reason'] ?? 'Berhenti berlangganan permanen')), 0, 250);
        if ($reason === '') {
            $reason = 'Berhenti berlangganan permanen';
        }
        $rawDev = (string) ($in['device_return_status'] ?? 'customer_owned');
        $devStatus = in_array($rawDev, ['customer_owned', 'returned', 'pending_pickup'], true) ? $rawDev : 'customer_owned';
        $unpaidAction = strtolower(trim((string) ($in['unpaid_action'] ?? 'keep_collectible')));
        if (!in_array($unpaidAction, ['keep_collectible', 'write_off'], true)) {
            $unpaidAction = 'keep_collectible';
        }
        $depositAction = strtolower(trim((string) ($in['deposit_action'] ?? 'offset_unpaid')));
        if (!in_array($depositAction, ['offset_unpaid', 'refund_to_cashbook', 'forfeit'], true)) {
            $depositAction = 'offset_unpaid';
        }
        $refundExcess = !isset($in['refund_excess_deposit']) || !empty($in['refund_excess_deposit']);
        $reqCashAccId = !empty($in['cash_account_id']) ? (int) $in['cash_account_id'] : null;

        $releaseOdp = !isset($in['release_odp']) || !empty($in['release_odp']);
        $releaseIp = !isset($in['release_static_ip']) || !empty($in['release_static_ip']);
        $createTicket = !empty($in['create_pickup_ticket']) && $devStatus === 'pending_pickup';
        $closeOpenTickets = !isset($in['close_open_tickets']) || !empty($in['close_open_tickets']);
        $notifyWa = !empty($in['notify_wa']);

        $now = date('Y-m-d H:i:s');
        $today = substr($now, 0, 10);
        $actorName = trim((string) ($actor['full_name'] ?? 'Admin')) ?: 'Admin';
        $actorId = (int) ($actor['id'] ?? 1);
        $oldOdpId = !empty($c['odp_id']) ? (int) $c['odp_id'] : null;
        $oldIp = (string) ($c['static_ip'] ?? '');

        $creditBal = max(0.0, round((float) ($c['credit_balance'] ?? 0), 2));
        $depositOffsetTotal = 0.0;
        $depositRefundTotal = 0.0;
        $depositForfeitTotal = 0.0;
        $writtenOffCount = 0;
        $writtenOffAmount = 0.0;
        $keptArrearsCount = 0;
        $keptArrearsAmount = 0.0;
        $cancelledPendingCount = 0;
        $cancelledPromisesCount = 0;
        $closedTicketsCount = 0;
        $closedTunnelsCount = 0;
        $ontRestockedSerial = '';
        $ontStockStatus = '';
        $refundEntryNo = null;
        $ticketNo = null;

        $this->db->beginTransaction();
        try {
            // 1. Handle Customer Deposit Wallet (credit_balance) before finalizing open invoices
            if ($creditBal > 0.0) {
                $balLeft = $creditBal;
                if ($depositAction === 'offset_unpaid') {
                    $openForOffset = $this->db->query(
                        "SELECT * FROM invoices WHERE customer_id = :cid AND status IN ('unpaid', 'overdue', 'partial') ORDER BY due_date ASC, id ASC",
                        [':cid' => $customerId]
                    );
                    $paySeq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM payments')['m'] ?? 0)) + 5001;
                    $ym = date('Ym');
                    foreach ($openForOffset as $inv) {
                        if ($balLeft <= 0.01) {
                            break;
                        }
                        $invTot = (float) $inv['total_amount'];
                        $invPaid = (float) ($inv['paid_amount'] ?? 0);
                        $invRem = max(0.0, round($invTot - $invPaid, 2));
                        if ($invRem <= 0.01) {
                            continue;
                        }
                        $useAmt = min($balLeft, $invRem);
                        $newPaid = round($invPaid + $useAmt, 2);
                        $isFull = ($newPaid >= ($invTot - 1.0));
                        $receiptNo = "RCP/{$ym}/" . str_pad((string) $paySeq, 4, '0', STR_PAD_LEFT);
                        while ($this->db->queryOne('SELECT id FROM payments WHERE receipt_no = :r', [':r' => $receiptNo])) {
                            $paySeq++;
                            $receiptNo = "RCP/{$ym}/" . str_pad((string) $paySeq, 4, '0', STR_PAD_LEFT);
                        }
                        $paySeq++;

                        $this->db->insert('payments', [
                            'receipt_no'        => $receiptNo,
                            'invoice_id'        => (int) $inv['id'],
                            'customer_id'       => $customerId,
                            'amount'            => round($useAmt, 2),
                            'method'            => 'Auto-Deduct Saldo Deposit',
                            'channel'           => 'Terminasi (' . $sourceContext . ')',
                            'reference_no'      => 'STOP-DEP-' . $customerId,
                            'received_by'       => $actorName,
                            'source_type'       => 'auto_deposit',
                            'validation_status' => 'validated',
                            'validated_by'      => $actorName,
                            'validated_at'      => $now,
                            'notes'             => "Kompensasi saldo deposit saat Stop Permanen ({$reason})",
                            'paid_at'           => $now,
                            'created_at'        => $now,
                        ]);

                        $invUpd = [
                            'paid_amount'    => $isFull ? $invTot : $newPaid,
                            'status'         => $isFull ? 'paid' : 'partial',
                            'payment_method' => 'Auto-Deduct Saldo Deposit',
                            'payment_ref'    => $receiptNo,
                        ];
                        if ($isFull) {
                            $invUpd['paid_at'] = $now;
                        }
                        $this->db->update('invoices', $invUpd, 'id = :id', [':id' => (int) $inv['id']]);
                        $balLeft = max(0.0, round($balLeft - $useAmt, 2));
                        $depositOffsetTotal = round($depositOffsetTotal + $useAmt, 2);

                        $this->db->insert('customer_deposit_logs', [
                            'customer_id'    => $customerId,
                            'tx_type'        => 'auto_deduct',
                            'amount'         => -round($useAmt, 2),
                            'balance_after'  => $balLeft,
                            'payment_method' => 'Saldo Deposit',
                            'reference'      => $receiptNo,
                            'notes'          => "Potong tunggakan {$inv['invoice_no']} saat Stop Permanen",
                            'actor_name'     => $actorName,
                            'created_at'     => $now,
                        ]);
                    }
                }

                if ($balLeft > 0.01 && ($depositAction === 'refund_to_cashbook' || ($depositAction === 'offset_unpaid' && $refundExcess))) {
                    $cashAcc = $this->resolveDefaultCashAccount('Kas Tunai', $reqCashAccId);
                    if ($cashAcc) {
                        $cbSeq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM cashbook_entries')['m'] ?? 0)) + 101;
                        $refundEntryNo = 'CB-REF-' . date('Ym') . '-' . str_pad((string) $cbSeq, 4, '0', STR_PAD_LEFT);
                        while ($this->db->queryOne('SELECT id FROM cashbook_entries WHERE entry_no = :n', [':n' => $refundEntryNo])) {
                            $cbSeq++;
                            $refundEntryNo = 'CB-REF-' . date('Ym') . '-' . str_pad((string) $cbSeq, 4, '0', STR_PAD_LEFT);
                        }
                        $this->db->insert('cashbook_entries', [
                            'entry_no'       => $refundEntryNo,
                            'entry_type'     => 'out',
                            'account_id'     => (int) $cashAcc['id'],
                            'to_account_id'  => null,
                            'category'       => 'Pengembalian Dana / Refund Vendor',
                            'title'          => "Refund Deposit Stop Permanen — {$c['full_name']} ({$c['customer_code']})",
                            'amount'         => round($balLeft, 2),
                            'entry_date'     => $today,
                            'payment_method' => $cashAcc['name'] ?? 'Kas Tunai',
                            'reference_no'   => 'STOP-CUST-' . $customerId,
                            'pop_id'         => (int) ($c['pop_id'] ?: 1),
                            'notes'          => "Pengembalian sisa saldo deposit pelanggan berhenti permanen ({$reason})",
                            'status'         => 'posted',
                            'created_by'     => $actorName,
                            'created_at'     => $now,
                        ]);
                    }
                    $this->db->insert('customer_deposit_logs', [
                        'customer_id'    => $customerId,
                        'tx_type'        => 'refund',
                        'amount'         => -round($balLeft, 2),
                        'balance_after'  => 0.0,
                        'payment_method' => $cashAcc['name'] ?? 'Kas Tunai',
                        'reference'      => $refundEntryNo ?: ('REF-' . $customerId),
                        'notes'          => 'Refund sisa deposit via Buku Kas Global saat Stop Permanen',
                        'actor_name'     => $actorName,
                        'created_at'     => $now,
                    ]);
                    $depositRefundTotal = round($balLeft, 2);
                    $balLeft = 0.0;
                } elseif ($balLeft > 0.01) {
                    $this->db->insert('customer_deposit_logs', [
                        'customer_id'    => $customerId,
                        'tx_type'        => 'adjustment',
                        'amount'         => -round($balLeft, 2),
                        'balance_after'  => 0.0,
                        'payment_method' => 'Arsip',
                        'reference'      => 'FORFEIT-' . $customerId,
                        'notes'          => "Saldo deposit dihanguskan/diarsipkan saat Stop Permanen ({$reason})",
                        'actor_name'     => $actorName,
                        'created_at'     => $now,
                    ]);
                    $depositForfeitTotal = round($balLeft, 2);
                    $balLeft = 0.0;
                }
                $creditBal = $balLeft;
            }

            // 2. Sync Remaining Open Invoices (Keep Collectible vs Write-Off / Bad Debt)
            $remainingOpen = $this->db->query(
                "SELECT * FROM invoices WHERE customer_id = :cid AND status IN ('unpaid', 'overdue', 'partial')",
                [':cid' => $customerId]
            );
            foreach ($remainingOpen as $inv) {
                $remAmt = max(0.0, round((float) $inv['total_amount'] - (float) ($inv['paid_amount'] ?? 0), 2));
                if ($unpaidAction === 'write_off') {
                    $noteAppend = trim((string) ($inv['notes'] ?? ''));
                    $woTag = "[Hapus Buku Stop Permanen " . date('d/m/Y') . ": {$reason}]";
                    $newNote = $noteAppend !== '' ? ($noteAppend . ' | ' . $woTag) : $woTag;
                    $this->db->update('invoices', [
                        'status' => 'written_off',
                        'notes'  => mb_substr($newNote, 0, 500),
                    ], 'id = :id', [':id' => (int) $inv['id']]);
                    $writtenOffCount++;
                    $writtenOffAmount = round($writtenOffAmount + $remAmt, 2);

                    // Auto-cancel pending unvalidated payment claims tied to written-off invoices
                    $pendRows = $this->db->query(
                        "SELECT id FROM payments WHERE invoice_id = :iid AND COALESCE(validation_status, 'validated') = 'pending'",
                        [':iid' => (int) $inv['id']]
                    );
                    foreach ($pendRows as $pr) {
                        $this->db->update('payments', [
                            'validation_status' => 'cancelled',
                            'cancelled_by'      => $actorName,
                            'cancelled_at'      => $now,
                            'cancel_reason'     => "Dibatalkan otomatis: Pelanggan Stop Permanen & Piutang Dihapus Buku ({$reason})",
                        ], 'id = :id', [':id' => (int) $pr['id']]);
                        $cancelledPendingCount++;
                    }
                } else {
                    $keptArrearsCount++;
                    $keptArrearsAmount = round($keptArrearsAmount + $remAmt, 2);
                }
            }

            // 3. Cancel active/breached Surat Janji Bayar & Auto-Isolir shield
            $activePromises = $this->db->query(
                "SELECT id FROM payment_promises WHERE customer_id = :cid AND status = 'active'",
                [':cid' => $customerId]
            );
            $cancelledPromisesCount = count($activePromises);
            if ($cancelledPromisesCount > 0) {
                $this->db->execute(
                    "UPDATE payment_promises SET status = 'cancelled' WHERE customer_id = :cid AND status = 'active'",
                    [':cid' => $customerId]
                );
            }

            // 4. Update customer record to terminated archive
            $update = [
                'status'               => 'terminated',
                'is_online'            => 0,
                'current_rx_mbps'      => 0,
                'current_tx_mbps'      => 0,
                'isolated_at'          => null,
                'suspended_at'         => null,
                'resume_date'          => null,
                'terminated_at'        => $now,
                'suspend_reason'       => $reason,
                'device_return_status' => $devStatus,
                'promise_to_pay_until' => null,
                'auto_isolir_exempt'   => 0,
                'credit_balance'       => $creditBal,
            ];
            if ($releaseOdp && $oldOdpId) {
                $update['odp_id'] = null;
                $update['odp_port'] = 0;
            }
            if ($releaseIp && $oldIp !== '') {
                $update['static_ip'] = '';
            }
            $this->db->update('customers', $update, 'id = :id', [':id' => $customerId]);

            // 5. Recalculate true ODP occupancy
            if ($releaseOdp && $oldOdpId) {
                $cntRow = $this->db->queryOne(
                    "SELECT COUNT(*) AS cnt FROM (
                        SELECT odp_port AS p FROM customers WHERE odp_id = :oid1 AND status != 'terminated' AND odp_port > 0
                        UNION
                        SELECT odp_port AS p FROM installation_bookings WHERE odp_id = :oid2 AND odp_port_reserved = 1 AND status NOT IN ('activated','cancelled') AND odp_port > 0
                    ) t",
                    [':oid1' => $oldOdpId, ':oid2' => $oldOdpId]
                );
                $this->db->update('odp_nodes', ['used_ports' => (int) ($cntRow['cnt'] ?? 0)], 'id = :id', [':id' => $oldOdpId]);
            }

            // 6. Close unrelated open service tickets & optionally create Device Pickup ticket
            if ($closeOpenTickets) {
                $openTickets = $this->db->query(
                    "SELECT id FROM tickets WHERE customer_id = :cid AND status IN ('open', 'in_progress') AND category != 'Penarikan Perangkat'",
                    [':cid' => $customerId]
                );
                $closedTicketsCount = count($openTickets);
                if ($closedTicketsCount > 0) {
                    $this->db->execute(
                        "UPDATE tickets SET status = 'resolved', resolved_at = :now, resolution_notes = :note
                         WHERE customer_id = :cid AND status IN ('open', 'in_progress') AND category != 'Penarikan Perangkat'",
                        [':now' => $now, ':note' => "Ditutup otomatis saat Stop Permanen ({$reason})", ':cid' => $customerId]
                    );
                }
            }

            if ($createTicket) {
                $tSeq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM tickets')['m'] ?? 0)) + 1;
                $ticketNo = 'TKT-' . date('Ym') . '-' . str_pad((string) $tSeq, 4, '0', STR_PAD_LEFT);
                while ($this->db->queryOne('SELECT id FROM tickets WHERE ticket_no = :t', [':t' => $ticketNo])) {
                    $tSeq++;
                    $ticketNo = 'TKT-' . date('Ym') . '-' . str_pad((string) $tSeq, 4, '0', STR_PAD_LEFT);
                }
                $snTxt = !empty($c['ont_serial']) ? " (SN: {$c['ont_serial']})" : '';
                $this->db->insert('tickets', [
                    'ticket_no'    => $ticketNo,
                    'customer_id'  => $customerId,
                    'category'     => 'Penarikan Perangkat',
                    'priority'     => 'medium',
                    'subject'      => "Penarikan Perangkat/Modem — {$c['full_name']}{$snTxt}",
                    'description'  => "Pelanggan stop permanen dari {$sourceContext}. Alasan: {$reason}. Lokasi: " . ($c['address'] ?: $c['area']) . '. Mohon teknisi menarik perangkat modem/ONT.',
                    'assigned_to'  => 'Tim Teknisi Lapangan',
                    'status'       => 'open',
                    'sla_deadline' => date('Y-m-d H:i:s', strtotime('+48 hours')),
                    'created_at'   => $now,
                ]);
            }

            // 7. Close any active Remote ONT DST-NAT tunnels
            try {
                $tunnels = $this->db->query(
                    "SELECT id FROM ont_remote_sessions WHERE customer_id = :cid AND tunnel_status = 'active'",
                    [':cid' => $customerId]
                );
                $closedTunnelsCount = count($tunnels);
                if ($closedTunnelsCount > 0) {
                    $this->db->execute(
                        "UPDATE ont_remote_sessions SET tunnel_status = 'closed', closed_at = :now WHERE customer_id = :cid AND tunnel_status = 'active'",
                        [':now' => $now, ':cid' => $customerId]
                    );
                }
            } catch (\Throwable $e) {
                $closedTunnelsCount = 0;
            }

            // 7b. If ONT was returned immediately at termination, restock into ont_stock_units & free premise SN/MAC
            if ($devStatus === 'returned' && trim((string) ($c['ont_serial'] ?? '')) !== '') {
                $ontSvc = new OntStockService($this->db, $this->auth);
                $ontRec = $ontSvc->recoverFromCustomer(
                    $customerId,
                    [
                        'ont_serial'        => (string) ($c['ont_serial'] ?? ''),
                        'ont_name'          => (string) ($c['ont_name'] ?? ''),
                        'mac_address'       => (string) ($c['mac_address'] ?? ''),
                        'condition_grade'   => (string) ($in['condition_grade'] ?? 'good'),
                        'release_odp'       => $releaseOdp,
                        'release_static_ip' => $releaseIp,
                        'notes'             => "Ditarik langsung saat Stop Permanen ({$reason})",
                    ],
                    $actor,
                    $popScope,
                    true
                );
                $ontRestockedSerial = (string) ($ontRec['ont_serial'] ?? '');
                $ontStockStatus = (string) ($ontRec['stock_status'] ?? '');
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        // 8. Terminated status noted on local database
        $mtRes = ['message' => "Pelanggan {$c['full_name']} dihentikan permanen ({$reason})."];

        // 9. WhatsApp Notification
        if ($notifyWa && !empty($c['phone'])) {
            $extraWa = '';
            if ($depositRefundTotal > 0) {
                $extraWa .= ' Sisa deposit Rp ' . number_format($depositRefundTotal, 0, ',', '.') . ' diproses pengembaliannya.';
            }
            if ($writtenOffAmount > 0) {
                $extraWa .= ' Sisa tagihan terbuka Rp ' . number_format($writtenOffAmount, 0, ',', '.') . ' telah ditutup/dihapus buku.';
            }
            $msg = "Halo {$c['full_name']}, layanan internet Anda ({$c['customer_code']}) telah resmi dihentikan secara permanen pada " . date('d/m/Y') . ". Tagihan bulanan berikutnya dihentikan otomatis.{$extraWa} Terima kasih telah menggunakan layanan kami.";
            $this->notifier->sendWhatsApp($customerId, $c['full_name'], $c['phone'], $msg, 'CUSTOMER_TERMINATE');
        }

        // 10. Unified Audit Log
        $extras = [];
        if ($depositOffsetTotal > 0) $extras[] = 'Kompensasi deposit Rp ' . number_format($depositOffsetTotal, 0, ',', '.');
        if ($depositRefundTotal > 0) $extras[] = 'Refund deposit Rp ' . number_format($depositRefundTotal, 0, ',', '.') . ($refundEntryNo ? " ({$refundEntryNo})" : '');
        if ($writtenOffCount > 0) $extras[] = "Hapus buku {$writtenOffCount} inv (Rp " . number_format($writtenOffAmount, 0, ',', '.') . ')';
        if ($keptArrearsCount > 0) $extras[] = "Piutang tetap ditagih {$keptArrearsCount} inv";
        if ($cancelledPromisesCount > 0) $extras[] = "{$cancelledPromisesCount} Janji Bayar dibatalkan";
        if ($releaseOdp && $oldOdpId) $extras[] = 'Port ODP dilepas';
        if ($releaseIp && $oldIp !== '') $extras[] = "IP {$oldIp} dilepas";
        if ($ticketNo) $extras[] = "Tiket Penarikan {$ticketNo}";
        if ($ontRestockedSerial !== '') $extras[] = "ONT {$ontRestockedSerial} masuk stok ({$ontStockStatus})";
        if ($closedTicketsCount > 0) $extras[] = "{$closedTicketsCount} tiket gangguan ditutup";
        $extraStr = $extras ? ' (' . implode(', ', $extras) . ')' : '';

        $this->auth->audit(
            $actorId,
            $actorName,
            'CUSTOMER_TERMINATE',
            "Stop Permanen [{$sourceContext}] {$c['full_name']} ({$c['customer_code']}) — Alasan: {$reason}{$extraStr}",
            'customer',
            $customerId
        );

        return [
            'id'                        => $customerId,
            'customer_name'             => $c['full_name'],
            'customer_code'             => $c['customer_code'],
            'status'                    => 'terminated',
            'terminated_at'             => $now,
            'source'                    => $sourceContext,
            'unpaid_action'             => $unpaidAction,
            'deposit_offset_total'      => $depositOffsetTotal,
            'deposit_refunded_total'    => $depositRefundTotal,
            'deposit_forfeited_total'   => $depositForfeitTotal,
            'refund_cashbook_entry_no'  => $refundEntryNo,
            'written_off_count'         => $writtenOffCount,
            'written_off_amount'        => $writtenOffAmount,
            'kept_arrears_count'        => $keptArrearsCount,
            'kept_arrears_amount'       => $keptArrearsAmount,
            'cancelled_pending_count'   => $cancelledPendingCount,
            'cancelled_promises_count'  => $cancelledPromisesCount,
            'odp_released'              => $releaseOdp && (bool) $oldOdpId,
            'ip_released'               => $releaseIp && $oldIp !== '',
            'ticket_no'                 => $ticketNo,
            'ont_restocked_serial'      => $ontRestockedSerial,
            'ont_stock_status'          => $ontStockStatus,
            'closed_tickets_count'      => $closedTicketsCount,
            'closed_tunnels_count'      => $closedTunnelsCount,
            'pod'                       => $podRes,
            'mikrotik_sync'             => $mtRes['message'] ?? '',
        ];
    }
}
