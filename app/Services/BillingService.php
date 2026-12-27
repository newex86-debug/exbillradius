<?php
namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

class BillingService
{
    private Database $db;
    private MikroTikService $mikrotik;
    private NotificationService $notifier;
    private Auth $auth;
    private ?RadiusService $radius;

    public function __construct(Database $db, MikroTikService $mikrotik, NotificationService $notifier, Auth $auth, ?RadiusService $radius = null)
    {
        $this->db = $db;
        $this->mikrotik = $mikrotik;
        $this->notifier = $notifier;
        $this->auth = $auth;
        $this->radius = $radius;
    }

    public function generateMonthlyInvoices(string $period, array $actor, bool $notifyWa = false): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
            throw new \InvalidArgumentException('Format periode harus YYYY-MM (contoh: 2026-12)');
        }

        $settings = $this->notifier->getSettings();
        $ppnRate = (float) ($settings['ppn_rate'] ?? 11);

        $today = date('Y-m-d');
        $customers = $this->db->query(
            "SELECT c.*, p.name AS package_name, p.price AS package_price, p.ppn_included
             FROM customers c
             JOIN packages p ON p.id = c.package_id
             WHERE c.status IN ('active', 'isolated')
               AND c.service_type IN ('pppoe', 'hotspot', 'dedicated')
               AND NOT (COALESCE(c.is_free, 0) = 1 AND (c.free_until IS NULL OR c.free_until = '' OR c.free_until >= :today))",
            [':today' => $today]
        );

        $created = 0;
        $skipped = 0;
        $totalAmount = 0;
        $ymCompact = str_replace('-', '', $period);

        foreach ($customers as $c) {
            $exists = $this->db->queryOne(
                'SELECT id FROM invoices WHERE customer_id = :cid AND billing_period = :per',
                [':cid' => $c['id'], ':per' => $period]
            );
            if ($exists) {
                $skipped++;
                continue;
            }

            $basePrice = (float) $c['package_price'];
            $discount = (float) ($c['monthly_discount'] ?? 0);
            $subtotal = max(0, $basePrice - $discount);
            $tax = !empty($c['ppn_included']) ? 0 : round($subtotal * ($ppnRate / 100));
            $uniqueCode = rand(101, 599);
            $total = $subtotal + $tax + $uniqueCode;

            $issueDate = date('Y-m-d');
            $issueDay = max(1, min(28, (int) ($settings['cycle_issue_day'] ?? 1)));
            $custCycle = (string) ($c['billing_cycle_type'] ?? 'inherit');
            if ($custCycle === '' || $custCycle === 'inherit' || $custCycle === 'fixed') {
                $custCycle = (string) ($settings['cycle_default_type'] ?? 'fixed_date');
            }
            $custDueMode = (string) ($c['due_mode'] ?? 'inherit');
            $dueMode = ($custDueMode !== '' && $custDueMode !== 'inherit')
                ? $custDueMode
                : (string) ($settings['cycle_due_mode'] ?? 'fixed_day');
            $daysAfter = !empty($c['due_days_after'])
                ? max(1, min(60, (int) $c['due_days_after']))
                : max(1, min(60, (int) ($settings['cycle_due_days_after'] ?? 7)));
            $globalDueDay = max(1, min(31, (int) ($settings['cycle_due_day'] ?? 12)));
            $custFixedDay = !empty($c['billing_day']) ? max(1, min(31, (int) $c['billing_day'])) : $globalDueDay;

            if ($custCycle === 'anniversary') {
                $daysInMon = (int) date('t', strtotime($period . '-01'));
                $annivDay = !empty($c['join_date']) ? (int) date('j', strtotime($c['join_date'])) : $custFixedDay;
                $baseIssue = $period . '-' . str_pad((string) min($daysInMon, max(1, $annivDay)), 2, '0', STR_PAD_LEFT);
                $dueDate = $dueMode === 'relative_days'
                    ? date('Y-m-d', strtotime($baseIssue . " +{$daysAfter} days"))
                    : (($custDueMode === 'fixed_day') ? SmartBillingCycleService::computeFixedCalendarDueDate($period, (int) date('j', strtotime($baseIssue)), $custFixedDay) : $baseIssue);
            } elseif ($dueMode === 'relative_days') {
                $dueDate = date('Y-m-d', strtotime($issueDate . " +{$daysAfter} days"));
            } else {
                $targetDueDay = ($custDueMode === 'fixed_day' || $custCycle === 'custom_day') ? $custFixedDay : $globalDueDay;
                $dueDate = SmartBillingCycleService::computeFixedCalendarDueDate($period, $issueDay, $targetDueDay);
            }

            $seq = ((int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM invoices')['c'] ?? 0)) + 1001;
            $invNo = "INV/{$ymCompact}/" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);

            $this->db->insert('invoices', [
                'invoice_no' => $invNo,
                'customer_id' => $c['id'],
                'package_id' => $c['package_id'],
                'billing_period' => $period,
                'issue_date' => $issueDate,
                'due_date' => $dueDate,
                'subtotal' => $subtotal,
                'tax_amount' => $tax,
                'discount_amount' => $discount,
                'late_fee' => 0,
                'unique_code' => $uniqueCode,
                'total_amount' => $total,
                'paid_amount' => 0,
                'status' => 'unpaid',
                'notes' => "Tagihan Layanan {$c['package_name']} Periode {$period}",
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
            'SELECT i.*, c.full_name, c.phone, c.pppoe_username, c.bonus_hotspot_enabled, c.bonus_hotspot_username, c.status AS customer_status, p.name AS package_name, p.mikrotik_profile, p.speed_down_mbps, p.speed_up_mbps, r.host AS nas_ip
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
        $sql = "SELECT COALESCE(SUM(amount), 0) AS s FROM payments WHERE invoice_id = :iid AND COALESCE(validation_status, 'validated') = 'pending'";
        $params = [':iid' => $invoiceId];
        if ($excludePaymentId !== null) {
            $sql .= ' AND id != :eid';
            $params[':eid'] = $excludePaymentId;
        }
        return round((float) ($this->db->queryOne($sql, $params)['s'] ?? 0), 2);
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
        string $now
    ): array {
        $invoiceId = (int) $inv['id'];
        $totalAmt = (float) $inv['total_amount'];
        $alreadyPaid = (float) ($inv['paid_amount'] ?? 0);
        $newPaidTotal = round($alreadyPaid + $actualPay, 2);
        $isFullyPaid = ($newPaidTotal >= ($totalAmt - 1));
        $newStatus = $isFullyPaid ? 'paid' : 'partial';
        $newRemaining = max(0.0, round($totalAmt - $newPaidTotal, 2));

        $invUpdate = [
            'paid_amount' => $isFullyPaid ? $totalAmt : $newPaidTotal,
            'status' => $newStatus,
            'payment_method' => $method . ($isFullyPaid ? '' : ' (Sebagian)'),
            'payment_ref' => $refNo,
        ];
        if ($isFullyPaid) {
            $invUpdate['paid_at'] = $now;
        }
        $this->db->update('invoices', $invUpdate, 'id = :id', [':id' => $invoiceId]);

        $autoReactivated = false;
        $unisolirContext = null;

        if ($isFullyPaid) {
            // Auto-fulfill any active Surat Janji Bayar for this invoice!
            $this->db->execute(
                "UPDATE payment_promises SET status = 'fulfilled', fulfilled_at = :now WHERE invoice_id = :iid AND status = 'active'",
                [':now' => $now, ':iid' => $invoiceId]
            );
            $this->db->update('customers', ['promise_to_pay_until' => null], 'id = :id', [':id' => $inv['customer_id']]);

            // Sync any past-due unpaid invoices for this customer before checking Auto Un-Isolir eligibility!
            $today = substr($now, 0, 10);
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
        }

        return [
            'is_fully_paid'    => $isFullyPaid,
            'new_paid_total'   => $isFullyPaid ? $totalAmt : $newPaidTotal,
            'new_status'       => $newStatus,
            'new_remaining'    => $newRemaining,
            'auto_reactivated' => $autoReactivated,
            'unisolir_context' => $unisolirContext,
            'mikrotik_sync'    => null,
        ];
    }

    /**
     * Execute MikroTik & FreeRADIUS un-isolir AFTER database transaction commit so router errors never roll back confirmed cash.
     */
    private function syncAutoUnisolirNetwork(array $applied): array
    {
        $ctx = $applied['unisolir_context'] ?? null;
        if (!is_array($ctx)) {
            return $applied;
        }
        $cid = (int) $ctx['customer_id'];
        $profile = (string) $ctx['mikrotik_profile'];
        $msgs = [];
        try {
            $mtRes = $this->mikrotik->setCustomerProfile($cid, $profile, true);
            if (!empty($mtRes['message'])) {
                $msgs[] = $mtRes['message'];
            }
        } catch (\Throwable $e) {
            $msgs[] = 'MikroTik sync tertunda: ' . $e->getMessage();
        }
        if ($this->radius) {
            try {
                $this->radius->syncCustomer($cid);
                if (!empty($ctx['pppoe_username'])) {
                    $this->radius->sendCoaDisconnect($ctx['pppoe_username'], 'Auto-Unisolir Payment Received');
                    $this->radius->recordAuthAccept($ctx['pppoe_username'], (string) ($ctx['nas_ip'] ?? ''), $profile);
                }
                if (!empty($ctx['bonus_hotspot_enabled']) && !empty($ctx['bonus_hotspot_username'])) {
                    $this->radius->sendCoaDisconnect((string) $ctx['bonus_hotspot_username'], 'Auto-Unisolir Payment Received (Mengikuti Paket Utama)');
                }
                $this->db->update('customers', [
                    'is_online'       => 1,
                    'current_rx_mbps' => $ctx['rx'],
                    'current_tx_mbps' => $ctx['tx'],
                ], 'id = :id', [':id' => $cid]);
                $msgs[] = 'FreeRADIUS Group & CoA PoD synced';
            } catch (\Throwable $e) {
                $msgs[] = 'RADIUS sync note: ' . $e->getMessage();
            }
        }
        $applied['mikrotik_sync'] = implode(' + ', $msgs);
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
        if ($inv['status'] === 'paid') {
            throw new \RuntimeException('Invoice ini sudah berstatus LUNAS.');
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
        $claimable = max(0.0, round($remaining - $pendingSum, 2));

        if ($claimable <= 0.01) {
            throw new \RuntimeException("Tagihan {$inv['invoice_no']} sudah memiliki setoran Rp " . number_format($pendingSum, 0, ',', '.') . ' yang menunggu validasi di menu Pelunasan Pelanggan.');
        }
        if ($payAmount !== null && $payAmount > ($claimable + 1.0)) {
            throw new \RuntimeException('Nominal pembayaran melebihi sisa tagihan yang dapat disetor (maks Rp ' . number_format($claimable, 0, ',', '.') . ').');
        }

        $actualPay = ($payAmount !== null && $payAmount > 0) ? min($claimable, round($payAmount, 2)) : $claimable;
        if ($actualPay <= 0) {
            throw new \RuntimeException('Nominal pembayaran harus lebih dari Rp 0.');
        }

        $projectedPaid = round($alreadyPaid + $actualPay, 2);
        $isProjectedFull = ($projectedPaid >= ($totalAmt - 1));
        $projectedRemaining = max(0.0, round($totalAmt - $projectedPaid, 2));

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

        $this->db->beginTransaction();
        try {
            $payInsert = [
                'receipt_no'        => $receiptNo,
                'invoice_id'        => $invoiceId,
                'customer_id'       => $inv['customer_id'],
                'amount'            => $actualPay,
                'method'            => $method,
                'channel'           => $isProjectedFull ? $channel : 'Cicilan / Bayar Sebagian',
                'reference_no'      => $refNo,
                'received_by'       => $receivedBy,
                'notes'             => $notes ?: ($isProjectedFull ? "Pelunasan {$inv['invoice_no']}" : "Bayar sebagian {$inv['invoice_no']} (Sisa Rp " . number_format($projectedRemaining, 0, ',', '.') . ')'),
                'validation_status' => $validationMode,
                'source_type'       => $sourceType,
                'proof_url'         => $proofUrl,
                'sender_name'       => $senderName,
                'transfer_bank'     => $transferBank,
                'cash_account_id'   => $resolvedCashAcc ? (int) $resolvedCashAcc['id'] : null,
                'validated_by'      => $validationMode === 'validated' ? $receivedBy : null,
                'validated_at'      => $validationMode === 'validated' ? $now : null,
                'paid_at'           => $now,
                'created_at'        => $now,
            ];
            $paymentId = $this->db->insert('payments', $payInsert);

            if ($validationMode === 'pending') {
                $this->db->commit();
                $this->auth->audit(
                    $actorId,
                    $receivedBy,
                    'PAYMENT_SETTLEMENT_SUBMIT',
                    "Ajukan validasi pelunasan {$receiptNo} ({$inv['invoice_no']} • {$inv['full_name']}) Rp " . number_format($actualPay, 0, ',', '.') . " via {$method} ({$sourceType})",
                    'invoice',
                    $invoiceId
                );

                return [
                    'payment_id'          => $paymentId,
                    'receipt_no'          => $receiptNo,
                    'reference_no'        => $refNo,
                    'invoice_no'          => $inv['invoice_no'],
                    'amount'              => $actualPay,
                    'paid_total'          => $alreadyPaid,
                    'remaining'           => $remaining,
                    'pending_amount'      => round($pendingSum + $actualPay, 2),
                    'claimable_remaining' => max(0.0, round($claimable - $actualPay, 2)),
                    'is_partial'          => !$isProjectedFull,
                    'status'              => $inv['status'],
                    'validation_status'   => 'pending',
                    'source_type'         => $sourceType,
                    'proof_url'           => $proofUrl,
                    'auto_reactivated'    => false,
                    'mikrotik_sync'       => null,
                ];
            }

            $applied = $this->applyValidatedInvoiceEffects($inv, $actualPay, $method, $refNo, $now);
            $this->db->commit();

            $applied = $this->syncAutoUnisolirNetwork($applied);
            $this->dispatchPaymentPostEffects($inv, $applied, $method, $actualPay, $receivedBy, $actorId, false, $receiptNo);

            return [
                'payment_id'        => $paymentId,
                'receipt_no'        => $receiptNo,
                'reference_no'      => $refNo,
                'invoice_no'        => $inv['invoice_no'],
                'amount'            => $actualPay,
                'paid_total'        => $applied['new_paid_total'],
                'remaining'         => $applied['new_remaining'],
                'is_partial'        => !$applied['is_fully_paid'],
                'status'            => $applied['new_status'],
                'validation_status' => 'validated',
                'cash_account_id'   => $resolvedCashAcc ? (int) $resolvedCashAcc['id'] : null,
                'cash_account_name' => $resolvedCashAcc ? (string) $resolvedCashAcc['name'] : null,
                'source_type'       => $sourceType,
                'proof_url'         => $proofUrl,
                'auto_reactivated'  => $applied['auto_reactivated'],
                'mikrotik_sync'     => $applied['mikrotik_sync'],
            ];
        } catch (\Throwable $e) {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function validateCustomerPayment(int $paymentId, array $actor, ?int $cashAccountId = null): array
    {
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
            if ($inv['status'] === 'paid') {
                throw new \RuntimeException("Invoice {$inv['invoice_no']} sudah berstatus LUNAS. Batalkan setoran duplikat ini.");
            }

            $remaining = max(0.0, round((float) $inv['total_amount'] - (float) ($inv['paid_amount'] ?? 0), 2));
            $payAmt = round((float) $pm['amount'], 2);
            if ($payAmt <= 0 || $payAmt > ($remaining + 1.0)) {
                throw new \RuntimeException("Nominal setoran Rp " . number_format($payAmt, 0, ',', '.') . " melebihi sisa tagihan {$inv['invoice_no']} (Rp " . number_format($remaining, 0, ',', '.') . ').');
            }
            $actualPay = min($remaining, $payAmt);

            $targetCashId = ($cashAccountId !== null && $cashAccountId > 0)
                ? $cashAccountId
                : (!empty($pm['cash_account_id']) ? (int) $pm['cash_account_id'] : null);
            $resolvedCashAcc = $this->resolveDefaultCashAccount((string) $pm['method'], $targetCashId);

            $applied = $this->applyValidatedInvoiceEffects(
                $inv,
                $actualPay,
                (string) $pm['method'],
                (string) ($pm['reference_no'] ?? $pm['receipt_no']),
                $now
            );

            $this->db->update('payments', [
                'validation_status' => 'validated',
                'cash_account_id'   => $resolvedCashAcc ? (int) $resolvedCashAcc['id'] : null,
                'validated_by'      => $actorName,
                'validated_at'      => $now,
            ], 'id = :id', [':id' => $paymentId]);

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
            'paid_total'        => $applied['new_paid_total'],
            'remaining'         => $applied['new_remaining'],
            'status'            => $applied['new_status'],
            'validation_status' => 'validated',
            'cash_account_id'   => $resolvedCashAcc ? (int) $resolvedCashAcc['id'] : null,
            'cash_account_name' => $resolvedCashAcc ? (string) $resolvedCashAcc['name'] : 'Kas / Bank Default',
            'validated_by'      => $actorName,
            'validated_at'      => $now,
            'auto_reactivated'  => $applied['auto_reactivated'],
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
                "SELECT pay.*, i.invoice_no, c.full_name
                 FROM payments pay
                 JOIN invoices i ON i.id = pay.invoice_id
                 JOIN customers c ON c.id = pay.customer_id
                 WHERE pay.id = :id",
                [':id' => $paymentId]
            );
            if (!$pm) {
                throw new \RuntimeException('Data setoran/bukti pembayaran tidak ditemukan.');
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

        $profile = $customer['isolir_profile'] ?: 'ISOLIR-EXPIRED';
        $this->db->update('customers', [
            'status' => 'isolated',
            'is_online' => 0,
            'current_rx_mbps' => 0,
            'current_tx_mbps' => 0,
            'isolated_at' => date('Y-m-d H:i:s'),
        ], 'id = :id', [':id' => $customerId]);

        $mtRes = $this->mikrotik->setCustomerProfile($customerId, $profile, true);
        if ($this->radius) {
            $this->radius->syncCustomer($customerId);
            if (!empty($customer['pppoe_username'])) {
                $this->radius->sendCoaDisconnect($customer['pppoe_username'], 'Auto-Isolir: ' . $reason);
            }
            if (!empty($customer['bonus_hotspot_enabled']) && !empty($customer['bonus_hotspot_username'])) {
                $this->radius->sendCoaDisconnect((string) $customer['bonus_hotspot_username'], 'Auto-Isolir Mengikuti Paket Utama: ' . $reason);
            }
        }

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

        return ['ok' => true, 'customer' => $customer['full_name'], 'mikrotik' => $mtRes['message']];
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

        $rx = round(max(8, ((float) ($customer['speed_down_mbps'] ?? 50)) * 0.52), 2);
        $tx = round(max(3, ((float) ($customer['speed_up_mbps'] ?? 20)) * 0.38), 2);
        $this->db->update('customers', [
            'status' => 'active',
            'is_online' => 1,
            'current_rx_mbps' => $rx,
            'current_tx_mbps' => $tx,
            'isolated_at' => null,
        ], 'id = :id', [':id' => $customerId]);

        $mtRes = $this->mikrotik->setCustomerProfile($customerId, $customer['mikrotik_profile'] ?: 'PROF-HOME-50M', true);
        if ($this->radius) {
            $this->radius->syncCustomer($customerId);
            if (!empty($customer['pppoe_username'])) {
                $this->radius->sendCoaDisconnect($customer['pppoe_username'], 'Admin Activate / Un-Isolir');
                $this->radius->recordAuthAccept($customer['pppoe_username'], '103.145.22.1', $customer['mikrotik_profile'] ?: 'PROF-HOME-50M');
            }
            if (!empty($customer['bonus_hotspot_enabled']) && !empty($customer['bonus_hotspot_username'])) {
                $this->radius->sendCoaDisconnect((string) $customer['bonus_hotspot_username'], 'Auto Un-Isolir Mengikuti Paket Utama');
            }
            // sendCoaDisconnect() sets is_online=0 while forcing router re-login; restore online state after Access-Accept
            $this->db->update('customers', [
                'is_online' => 1,
                'current_rx_mbps' => $rx,
                'current_tx_mbps' => $tx,
            ], 'id = :id', [':id' => $customerId]);
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 1),
            $actor['full_name'] ?? 'Admin',
            'CUSTOMER_ACTIVATE',
            "Aktivasi / Un-Isolir layanan {$customer['full_name']} ({$customer['customer_code']})",
            'customer',
            $customerId
        );

        return ['ok' => true, 'customer' => $customer['full_name'], 'mikrotik' => $mtRes['message']];
    }

    public function createPaymentPromise(int $invoiceId, string $promisedDate, string $reason, bool $autoUnisolir, array $actor): array
    {
        $inv = $this->db->queryOne(
            'SELECT i.*, c.full_name, c.phone, c.status AS customer_status FROM invoices i JOIN customers c ON c.id = i.customer_id WHERE i.id = :id',
            [':id' => $invoiceId]
        );
        if (!$inv) {
            throw new \RuntimeException('Invoice tidak ditemukan.');
        }
        if ($inv['status'] === 'paid') {
            throw new \RuntimeException('Invoice sudah lunas, tidak memerlukan Surat Janji Bayar.');
        }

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
            'status' => 'active',
            'created_by' => $actor['full_name'] ?? 'Admin',
            'created_at' => $now,
        ]);

        // Shield customer from Auto-Isolir until promised date
        $this->db->update('customers', ['promise_to_pay_until' => $promisedDate], 'id = :id', [':id' => $inv['customer_id']]);

        $unisolated = false;
        if ($autoUnisolir && $inv['customer_status'] === 'isolated') {
            $this->activateCustomer((int) $inv['customer_id'], $actor);
            $unisolated = true;
        }

        if (!empty($inv['phone'])) {
            $host = $_SERVER['HTTP_HOST'] ?? '10.44.180.61';
            $waMsg = "Halo *{$inv['full_name']}*,\n\n*Surat Janji Bayar ({$letterNo})* untuk tagihan *{$inv['invoice_no']}* sebesar *Rp " . number_format($remaining, 0, ',', '.') . "* telah diterbitkan.\n• Tanggal Janji Pelunasan: *{$promisedDate}*\n" . ($unisolated ? "• Status Layanan: *AKTIF SEMENTARA (Auto Un-Isolir)*\n" : '') . "\nLihat/cetak Surat Janji Resmi:\nhttp://{$host}/billing/print.php?type=promise&promise_id={$promiseId}\n\nMohon lunasi tepat waktu agar layanan tidak terisolir otomatis.";
            $this->notifier->sendWhatsApp((int) $inv['customer_id'], $inv['full_name'], $inv['phone'], $waMsg, 'PROMISE_LETTER');
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 1),
            $actor['full_name'] ?? 'Admin',
            'PROMISE_LETTER_CREATE',
            "Terbitkan Surat Janji Bayar {$letterNo} untuk {$inv['full_name']} ({$inv['invoice_no']}) s/d {$promisedDate}" . ($unisolated ? ' + AUTO UN-ISOLIR sementara' : ''),
            'payment_promise',
            $promiseId
        );

        return [
            'id' => $promiseId,
            'letter_no' => $letterNo,
            'promised_date' => $promisedDate,
            'promised_amount' => $remaining,
            'auto_unisolated' => $unisolated,
        ];
    }

    public function cancelPaymentPromise(int $promiseId, array $actor): array
    {
        $pr = $this->db->queryOne('SELECT * FROM payment_promises WHERE id = :id', [':id' => $promiseId]);
        if (!$pr) {
            throw new \RuntimeException('Surat Janji Bayar tidak ditemukan.');
        }
        $this->db->update('payment_promises', ['status' => 'cancelled'], 'id = :id', [':id' => $promiseId]);
        $this->db->update('customers', ['promise_to_pay_until' => null], 'id = :id', [':id' => $pr['customer_id']]);
        $this->auth->audit((int) ($actor['id'] ?? 1), $actor['full_name'] ?? 'Admin', 'PROMISE_LETTER_CANCEL', "Membatalkan Surat Janji Bayar {$pr['letter_no']}", 'payment_promise', $promiseId);
        return ['id' => $promiseId, 'letter_no' => $pr['letter_no']];
    }

    public function runAutoIsolirBatch(array $actor): array
    {
        $settings = $this->notifier->getSettings();
        $graceDays = (int) ($settings['auto_isolir_grace_days'] ?? 3);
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

        $targets = $this->db->query(
            "SELECT DISTINCT c.id, c.full_name, c.customer_code, c.auto_isolir_exempt, c.is_free, c.free_until, c.promise_to_pay_until, i.invoice_no, i.due_date, i.total_amount
             FROM customers c
             JOIN invoices i ON i.customer_id = c.id
             WHERE c.status = 'active' AND i.status IN ('unpaid', 'overdue', 'partial') AND i.due_date <= :cutoff",
            [':cutoff' => $cutoffDate]
        );

        $isolatedList = [];
        foreach ($targets as $t) {
            if ((int) ($t['auto_isolir_exempt'] ?? 0) === 1) {
                continue;
            }
            if ((int) ($t['is_free'] ?? 0) === 1 && (empty($t['free_until']) || $t['free_until'] >= $today)) {
                continue;
            }
            if (!empty($t['promise_to_pay_until']) && $t['promise_to_pay_until'] >= $today) {
                continue;
            }
            $this->isolateCustomer((int) $t['id'], $actor, "Auto-Isolir melewati grace period {$graceDays} hari (Invoice {$t['invoice_no']})");
            $isolatedList[] = $t;
        }

        return [
            'grace_days' => $graceDays,
            'cutoff_date' => $cutoffDate,
            'isolated_count' => count($isolatedList),
            'isolated_customers' => $isolatedList,
        ];
    }
}
