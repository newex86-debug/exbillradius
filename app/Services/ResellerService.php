<?php
namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

class ResellerService
{
    private Database $db;
    private Auth $auth;
    private BillingService $billing;

    public function __construct(Database $db, Auth $auth, BillingService $billing)
    {
        $this->db = $db;
        $this->auth = $auth;
        $this->billing = $billing;
    }

    public function sanitizeAgent(array $row): array
    {
        unset($row['pin_hash']);
        $row['balance'] = (float) ($row['balance'] ?? 0);
        $row['credit_limit'] = (float) ($row['credit_limit'] ?? 0);
        $row['available_funds'] = round($row['balance'] + $row['credit_limit'], 2);
        $row['debt_amount'] = $row['balance'] < 0 ? round(abs($row['balance']), 2) : 0.0;
        $row['commission_balance'] = (float) ($row['commission_balance'] ?? 0);
        $row['voucher_discount_pct'] = (float) ($row['voucher_discount_pct'] ?? 0);
        $row['biller_fee_value'] = (float) ($row['biller_fee_value'] ?? 0);
        $row['biller_admin_charge'] = (float) ($row['biller_admin_charge'] ?? 0);
        $row['voucher_payment_scheme'] = (($row['voucher_payment_scheme'] ?? 'flexible') === 'konsinyasi') ? 'konsinyasi' : 'flexible';
        $row['min_first_topup'] = (float) ($row['min_first_topup'] ?? 0);
        $rawAllowed = $row['allowed_package_ids'] ?? null;
        if (is_string($rawAllowed) && trim($rawAllowed) !== '') {
            $dec = json_decode($rawAllowed, true);
            $row['allowed_package_ids'] = is_array($dec)
                ? array_values(array_unique(array_filter(array_map('intval', $dec), static fn (int $x): bool => $x > 0)))
                : [];
        } elseif (is_array($rawAllowed)) {
            $row['allowed_package_ids'] = array_values(array_unique(array_filter(array_map('intval', $rawAllowed), static fn (int $x): bool => $x > 0)));
        } else {
            $row['allowed_package_ids'] = [];
        }
        return $row;
    }

    public function getDashboard(?int $popId = null, array $filters = []): array
    {
        $where = ['1=1'];
        $params = [];
        if ($popId) {
            $where[] = 'r.pop_id = :pid';
            $params[':pid'] = $popId;
        }
        $type = trim((string) ($filters['type'] ?? 'all'));
        if ($type !== '' && $type !== 'all' && in_array($type, ['both', 'voucher', 'biller'], true)) {
            $where[] = 'r.agent_type = :atype';
            $params[':atype'] = $type;
        }
        $tier = trim((string) ($filters['tier'] ?? 'all'));
        if ($tier !== '' && $tier !== 'all' && in_array($tier, ['bronze', 'silver', 'gold', 'platinum'], true)) {
            $where[] = 'r.tier = :tier';
            $params[':tier'] = $tier;
        }
        $status = trim((string) ($filters['status'] ?? 'all'));
        if ($status !== '' && $status !== 'all' && in_array($status, ['active', 'suspended'], true)) {
            $where[] = 'r.status = :st';
            $params[':st'] = $status;
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(r.code LIKE :q1 OR r.name LIKE :q2 OR r.owner_name LIKE :q3 OR r.phone LIKE :q4 OR r.area LIKE :q5)';
            $like = '%' . $q . '%';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
            $params[':q5'] = $like;
        }

        $agentsRaw = $this->db->query(
            "SELECT r.*, p.code AS pop_code, p.name AS pop_name,
                    pr.code AS parent_code, pr.name AS parent_name,
                    COALESCE((SELECT COUNT(*) FROM resellers ch WHERE ch.parent_reseller_id = r.id), 0) AS downline_count,
                    COALESCE((SELECT COUNT(*) FROM reseller_transactions t WHERE t.reseller_id = r.id AND t.tx_type = 'voucher_purchase' AND t.status = 'completed'), 0) AS voucher_orders,
                    COALESCE((SELECT SUM(t.gross_amount) FROM reseller_transactions t WHERE t.reseller_id = r.id AND t.tx_type = 'voucher_purchase' AND t.status = 'completed'), 0) AS voucher_volume,
                    COALESCE((SELECT COUNT(*) FROM reseller_transactions t WHERE t.reseller_id = r.id AND t.tx_type = 'bill_payment' AND t.status = 'completed'), 0) AS bill_count,
                    COALESCE((SELECT SUM(t.gross_amount) FROM reseller_transactions t WHERE t.reseller_id = r.id AND t.tx_type = 'bill_payment' AND t.status = 'completed'), 0) AS bill_volume
             FROM resellers r
             LEFT JOIN pops p ON p.id = r.pop_id
             LEFT JOIN resellers pr ON pr.id = r.parent_reseller_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY COALESCE(r.is_master_biller, 0) DESC, r.status ASC, r.balance DESC, r.id DESC",
            $params
        );

        $agents = [];
        foreach ($agentsRaw as $row) {
            $a = $this->sanitizeAgent($row);
            $a['is_master_biller'] = !empty($row['is_master_biller']) ? 1 : 0;
            $a['parent_reseller_id'] = !empty($row['parent_reseller_id']) ? (int) $row['parent_reseller_id'] : null;
            $a['parent_code'] = (string) ($row['parent_code'] ?? '');
            $a['parent_name'] = (string) ($row['parent_name'] ?? '');
            $a['downline_count'] = (int) ($row['downline_count'] ?? 0);
            $a['voucher_orders'] = (int) ($row['voucher_orders'] ?? 0);
            $a['voucher_volume'] = (float) ($row['voucher_volume'] ?? 0);
            $a['bill_count'] = (int) ($row['bill_count'] ?? 0);
            $a['bill_volume'] = (float) ($row['bill_volume'] ?? 0);
            $a['total_volume'] = round($a['voucher_volume'] + $a['bill_volume'], 2);
            $agents[] = $a;
        }

        $popWhere = $popId ? ' WHERE pop_id = :pid' : '';
        $popArg = $popId ? [':pid' => $popId] : [];
        $kpiRow = $this->db->queryOne(
            "SELECT COUNT(*) AS total_agents,
                    SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_agents,
                    SUM(CASE WHEN agent_type IN ('both','voucher') THEN 1 ELSE 0 END) AS voucher_agents,
                    SUM(CASE WHEN agent_type IN ('both','biller') THEN 1 ELSE 0 END) AS biller_agents,
                    COALESCE(SUM(CASE WHEN balance > 0 THEN balance ELSE 0 END), 0) AS total_deposit,
                    COALESCE(SUM(CASE WHEN balance < 0 THEN ABS(balance) ELSE 0 END), 0) AS total_debt,
                    COALESCE(SUM(commission_balance), 0) AS total_commission
             FROM resellers{$popWhere}",
            $popArg
        ) ?: [];

        $txPopWhere = $popId ? ' AND t.pop_id = :pid' : '';
        $txAgg = $this->db->queryOne(
            "SELECT COALESCE(SUM(CASE WHEN t.tx_type = 'voucher_purchase' THEN t.gross_amount ELSE 0 END), 0) AS voucher_turnover,
                    COALESCE(SUM(CASE WHEN t.tx_type = 'bill_payment' THEN t.gross_amount ELSE 0 END), 0) AS biller_turnover,
                    COALESCE(SUM(CASE WHEN t.tx_type = 'bill_payment' THEN 1 ELSE 0 END), 0) AS biller_tx_count,
                    COALESCE(SUM(CASE WHEN t.tx_type = 'voucher_purchase' THEN 1 ELSE 0 END), 0) AS voucher_tx_count,
                    COALESCE(SUM(CASE WHEN t.tx_type = 'topup' THEN t.net_amount ELSE 0 END), 0) AS total_topup_in
             FROM reseller_transactions t
             WHERE t.status = 'completed'{$txPopWhere}",
            $popArg
        ) ?: [];

        $topupPopJoin = $popId ? ' AND r.pop_id = :pid' : '';
        $topups = $this->db->query(
            "SELECT q.*, r.code AS reseller_code, r.name AS reseller_name, r.owner_name, r.phone, r.balance AS current_balance
             FROM reseller_topup_requests q
             JOIN resellers r ON r.id = q.reseller_id
             WHERE 1=1{$topupPopJoin}
             ORDER BY CASE WHEN q.status = 'pending' THEN 0 ELSE 1 END, q.id DESC
             LIMIT 60",
            $popArg
        );
        $pendingTopups = 0;
        foreach ($topups as $tp) {
            if (($tp['status'] ?? '') === 'pending') {
                $pendingTopups++;
            }
        }

        $ledger = $this->getLedger($popId, [
            'reseller_id' => $filters['ledger_reseller_id'] ?? '',
            'tx_type' => $filters['ledger_type'] ?? 'all',
            'q' => $filters['ledger_q'] ?? '',
            'limit' => 100,
        ]);

        // Top 5 leaderboard by total volume
        $leaderboard = $agents;
        usort($leaderboard, static fn($a, $b) => ($b['total_volume'] <=> $a['total_volume']) ?: ($b['commission_balance'] <=> $a['commission_balance']));
        $leaderboard = array_slice($leaderboard, 0, 5);

        return [
            'kpis' => [
                'total_agents' => (int) ($kpiRow['total_agents'] ?? 0),
                'active_agents' => (int) ($kpiRow['active_agents'] ?? 0),
                'voucher_agents' => (int) ($kpiRow['voucher_agents'] ?? 0),
                'biller_agents' => (int) ($kpiRow['biller_agents'] ?? 0),
                'total_deposit' => (float) ($kpiRow['total_deposit'] ?? 0),
                'total_debt' => (float) ($kpiRow['total_debt'] ?? 0),
                'total_commission' => (float) ($kpiRow['total_commission'] ?? 0),
                'voucher_turnover' => (float) ($txAgg['voucher_turnover'] ?? 0),
                'biller_turnover' => (float) ($txAgg['biller_turnover'] ?? 0),
                'biller_tx_count' => (int) ($txAgg['biller_tx_count'] ?? 0),
                'voucher_tx_count' => (int) ($txAgg['voucher_tx_count'] ?? 0),
                'total_topup_in' => (float) ($txAgg['total_topup_in'] ?? 0),
                'pending_topups' => $pendingTopups,
            ],
            'agents' => $agents,
            'topup_requests' => $topups,
            'ledger' => $ledger,
            'leaderboard' => $leaderboard,
        ];
    }

    public function getLedger(?int $popId = null, array $filters = []): array
    {
        $where = ['1=1'];
        $params = [];
        if ($popId) {
            $where[] = 't.pop_id = :pid';
            $params[':pid'] = $popId;
        }
        $rid = (int) ($filters['reseller_id'] ?? 0);
        if ($rid > 0) {
            $where[] = 't.reseller_id = :rid';
            $params[':rid'] = $rid;
        }
        $txType = trim((string) ($filters['tx_type'] ?? 'all'));
        if ($txType !== '' && $txType !== 'all') {
            $where[] = 't.tx_type = :tt';
            $params[':tt'] = $txType;
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(t.tx_no LIKE :q1 OR t.reference_code LIKE :q2 OR t.customer_name LIKE :q3 OR r.name LIKE :q4 OR r.code LIKE :q5 OR t.notes LIKE :q6)';
            $like = '%' . $q . '%';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
            $params[':q5'] = $like;
            $params[':q6'] = $like;
        }
        $limit = max(10, min(300, (int) ($filters['limit'] ?? 100)));

        return $this->db->query(
            "SELECT t.*, r.code AS reseller_code, r.name AS reseller_name, r.owner_name
             FROM reseller_transactions t
             JOIN resellers r ON r.id = t.reseller_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY t.id DESC
             LIMIT {$limit}",
            $params
        );
    }

    public function saveReseller(array $in, array $actor, ?int $popScope = null): array
    {
        $id = (int) ($in['id'] ?? 0);
        $owner = mb_substr(trim((string) ($in['owner_name'] ?? '')), 0, 120);
        $rawOutlet = mb_substr(trim((string) ($in['name'] ?? '')), 0, 140);
        $name = $rawOutlet !== '' ? $rawOutlet : $owner;
        if ($owner === '' && $rawOutlet !== '') {
            $owner = $rawOutlet;
        }
        $phone = preg_replace('/[^0-9+]/', '', trim((string) ($in['phone'] ?? '')));
        $email = mb_substr(trim((string) ($in['email'] ?? '')), 0, 120);
        if ($owner === '' || ($email === '' && $phone === '')) {
            throw new \InvalidArgumentException('Nama Lengkap / Pemilik dan Email Login atau No. WhatsApp wajib diisi.');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Format Email Login tidak valid.');
        }
        if ($email !== '') {
            $dupEm = $this->db->queryOne(
                'SELECT id FROM resellers WHERE LOWER(email) = LOWER(:em) AND id != :id',
                [':em' => $email, ':id' => $id]
            );
            if ($dupEm) {
                throw new \InvalidArgumentException("Email '{$email}' sudah terdaftar pada akun mitra lain.");
            }
        }

        $popId = !empty($in['pop_id']) ? (int) $in['pop_id'] : ($popScope ?: 1);
        if ($popScope && $popId !== $popScope) {
            $popId = $popScope;
        }
        $rawType = (string) ($in['agent_type'] ?? 'both');
        $agentType = in_array($rawType, ['both', 'voucher', 'biller'], true) ? $rawType : 'both';
        $rawTier = (string) ($in['tier'] ?? 'silver');
        $tier = in_array($rawTier, ['bronze', 'silver', 'gold', 'platinum'], true) ? $rawTier : 'silver';
        $rawFeeType = (string) ($in['biller_fee_type'] ?? 'flat');
        $feeType = in_array($rawFeeType, ['flat', 'percent'], true) ? $rawFeeType : 'flat';

        $vDisc = max(0.0, min(60.0, (float) ($in['voucher_discount_pct'] ?? 15)));
        $feeVal = max(0.0, (float) ($in['biller_fee_value'] ?? 2500));
        if ($feeType === 'percent') {
            $feeVal = min(20.0, $feeVal);
        }
        $adminCharge = max(0.0, (float) ($in['biller_admin_charge'] ?? 2500));
        $creditLimit = max(0.0, (float) ($in['credit_limit'] ?? 0));
        $passPlain = trim((string) ($in['password'] ?? ($in['pin'] ?? '')));

        $voucherScheme = ($agentType !== 'biller' && ($in['voucher_payment_scheme'] ?? 'flexible') === 'konsinyasi') ? 'konsinyasi' : 'flexible';
        $rawAllowedPkgs = $agentType !== 'biller' ? ($in['allowed_package_ids'] ?? null) : null;
        if (is_string($rawAllowedPkgs)) {
            $decPkgs = json_decode($rawAllowedPkgs, true);
            $rawAllowedPkgs = is_array($decPkgs)
                ? $decPkgs
                : array_filter(array_map('trim', explode(',', $rawAllowedPkgs)));
        }
        $allowedPkgArr = is_array($rawAllowedPkgs)
            ? array_values(array_unique(array_filter(array_map('intval', $rawAllowedPkgs), static fn (int $x): bool => $x > 0)))
            : [];
        $allowedPkgJson = !empty($allowedPkgArr) ? json_encode($allowedPkgArr) : null;

        $isMasterBiller = !empty($in['is_master_biller']) ? 1 : 0;
        $parentResellerId = ($isMasterBiller === 0 && !empty($in['parent_reseller_id'])) ? (int) $in['parent_reseller_id'] : null;
        if ($id > 0 && $parentResellerId === $id) {
            $parentResellerId = null;
        }
        $deferBal = !empty($in['defer_initial_balance']);
        $initialBalance = $deferBal ? 0.0 : max(0.0, (float) ($in['initial_balance'] ?? 0));
        $minFirstTopup = ($id === 0 && $initialBalance <= 0)
            ? max(0.0, (float) ($in['min_first_topup'] ?? 0))
            : ($id > 0 && isset($in['min_first_topup']) ? max(0.0, (float) $in['min_first_topup']) : null);

        $now = date('Y-m-d H:i:s');
        $data = [
            'name'                   => $name,
            'owner_name'             => $owner,
            'phone'                  => $phone,
            'email'                  => $email,
            'address'                => trim((string) ($in['address'] ?? '')),
            'area'                   => mb_substr(trim((string) ($in['area'] ?? '')), 0, 100),
            'pop_id'                 => $popId,
            'agent_type'             => $agentType,
            'tier'                   => $tier,
            'is_master_biller'       => $isMasterBiller,
            'parent_reseller_id'     => $parentResellerId,
            'credit_limit'           => $creditLimit,
            'voucher_discount_pct'   => $vDisc,
            'biller_fee_type'        => $feeType,
            'biller_fee_value'       => $feeVal,
            'biller_admin_charge'    => $adminCharge,
            'voucher_payment_scheme' => $voucherScheme,
            'allowed_package_ids'    => $allowedPkgJson,
            'bank_info'              => mb_substr(trim((string) ($in['bank_info'] ?? '')), 0, 200),
            'notes'                  => trim((string) ($in['notes'] ?? '')),
            'updated_at'             => $now,
        ];
        if ($minFirstTopup !== null) {
            $data['min_first_topup'] = $minFirstTopup;
        }

        if ($id > 0) {
            $existing = $this->db->queryOne('SELECT * FROM resellers WHERE id = :id', [':id' => $id]);
            if (!$existing) {
                throw new \RuntimeException('Data mitra tidak ditemukan.');
            }
            if ($popScope && !empty($existing['pop_id']) && (int) $existing['pop_id'] !== $popScope) {
                throw new \RuntimeException('Mitra berada di luar wilayah POP akses Anda.');
            }
            if ($passPlain !== '') {
                if (strlen($passPlain) < 4 || strlen($passPlain) > 60) {
                    throw new \InvalidArgumentException('Password / PIN login portal mitra minimal 4 karakter.');
                }
                $data['pin_hash'] = password_hash($passPlain, PASSWORD_BCRYPT);
            }
            $this->db->update('resellers', $data, 'id = :id', [':id' => $id]);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'RESELLER_UPDATE', "Memperbarui mitra {$existing['code']} ({$name})", 'reseller', $id);
            $updated = $this->db->queryOne('SELECT * FROM resellers WHERE id = :id', [':id' => $id]);
            return $this->sanitizeAgent($updated);
        }

        // Create new partner
        $code = strtoupper(preg_replace('/[^A-Za-z0-9\-]/', '', trim((string) ($in['code'] ?? ''))));
        if ($code === '') {
            $popRow = $this->db->queryOne('SELECT code FROM pops WHERE id = :id', [':id' => $popId]);
            $popTag = preg_replace('/[^A-Z]/', '', strtoupper((string) ($popRow['code'] ?? 'POP')));
            $popTag = substr(str_replace('POP', '', $popTag) ?: 'ISP', 0, 3);
            $nextSeq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM resellers')['m'] ?? 0)) + 1;
            $code = sprintf('AGN-%s-%03d', $popTag, $nextSeq);
        }
        $dup = $this->db->queryOne('SELECT id FROM resellers WHERE code = :c', [':c' => $code]);
        if ($dup) {
            throw new \InvalidArgumentException("Kode mitra '{$code}' sudah digunakan. Gunakan kode lain.");
        }

        $pinToSet = $passPlain !== '' ? $passPlain : 'reseller123';
        if (strlen($pinToSet) < 4 || strlen($pinToSet) > 60) {
            throw new \InvalidArgumentException('Password / PIN login portal mitra minimal 4 karakter.');
        }

        $data['code'] = $code;
        $data['status'] = 'active';
        $data['balance'] = $initialBalance;
        $data['commission_balance'] = 0;
        $data['pin_hash'] = password_hash($pinToSet, PASSWORD_BCRYPT);
        $data['created_at'] = $now;
        $data['last_tx_at'] = $initialBalance > 0 ? $now : null;

        $newId = $this->db->insert('resellers', $data);
        if ($initialBalance > 0) {
            $this->recordLedger([
                'reseller_id' => $newId,
                'pop_id' => $popId,
                'tx_type' => 'topup',
                'direction' => 'credit',
                'gross_amount' => $initialBalance,
                'commission_amount' => 0,
                'net_amount' => $initialBalance,
                'balance_before' => 0,
                'balance_after' => $initialBalance,
                'reference_type' => 'topup',
                'reference_code' => 'INIT-' . $code,
                'payment_method' => 'Saldo Awal Pendaftaran',
                'notes' => 'Deposit saldo awal saat registrasi mitra baru',
                'created_by' => $actor['full_name'] ?? 'Admin',
            ]);
        }

        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'RESELLER_CREATE', "Mendaftarkan mitra baru {$code} — {$name} ({$agentType}, tier {$tier})", 'reseller', $newId);
        $created = $this->db->queryOne('SELECT * FROM resellers WHERE id = :id', [':id' => $newId]);
        $out = $this->sanitizeAgent($created);
        $out['initial_pin'] = $pinToSet;
        return $out;
    }

    public function toggleStatus(int $resellerId, array $actor): array
    {
        $r = $this->db->queryOne('SELECT * FROM resellers WHERE id = :id', [':id' => $resellerId]);
        if (!$r) {
            throw new \RuntimeException('Mitra tidak ditemukan.');
        }
        $newStatus = $r['status'] === 'active' ? 'suspended' : 'active';
        $this->db->update('resellers', [
            'status' => $newStatus,
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = :id', [':id' => $resellerId]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'RESELLER_STATUS', "Mengubah status mitra {$r['code']} ({$r['name']}) menjadi {$newStatus}", 'reseller', $resellerId);
        return ['id' => $resellerId, 'status' => $newStatus, 'name' => $r['name']];
    }

    public function topupOrAdjust(int $resellerId, float $amount, string $txType, string $method, string $notes, array $actor, ?string $refCode = null, ?int $popScope = null): array
    {
        $r = $this->db->queryOne('SELECT * FROM resellers WHERE id = :id', [':id' => $resellerId]);
        if (!$r) {
            throw new \RuntimeException('Mitra tidak ditemukan.');
        }
        if ($popScope && !empty($r['pop_id']) && (int) $r['pop_id'] !== $popScope) {
            throw new \RuntimeException('Mitra berada di luar wilayah POP akses Anda.');
        }
        $txType = in_array($txType, ['topup', 'settlement', 'adjustment_credit', 'adjustment_debit'], true) ? $txType : 'topup';
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Nominal transaksi harus lebih dari Rp 0.');
        }

        $direction = $txType === 'adjustment_debit' ? 'debit' : 'credit';
        $storedType = str_starts_with($txType, 'adjustment_') ? 'adjustment' : $txType;
        $balBefore = (float) $r['balance'];
        $balAfter = $direction === 'credit' ? round($balBefore + $amount, 2) : round($balBefore - $amount, 2);
        $now = date('Y-m-d H:i:s');

        $pdo = $this->db->pdo();
        $started = !$pdo->inTransaction();
        if ($started) {
            $pdo->beginTransaction();
        }
        try {
            $this->db->update('resellers', [
                'balance' => $balAfter,
                'last_tx_at' => $now,
                'updated_at' => $now,
            ], 'id = :id', [':id' => $resellerId]);

            $txNo = $this->recordLedger([
                'reseller_id' => $resellerId,
                'pop_id' => $r['pop_id'] ?? 1,
                'tx_type' => $storedType,
                'direction' => $direction,
                'gross_amount' => $amount,
                'commission_amount' => 0,
                'net_amount' => $amount,
                'balance_before' => $balBefore,
                'balance_after' => $balAfter,
                'reference_type' => $storedType,
                'reference_code' => $refCode ?: ('TOP-' . strtoupper(substr(md5($resellerId . microtime(true)), 0, 8))),
                'payment_method' => $method ?: 'Transfer Bank',
                'notes' => $notes ?: ($storedType === 'settlement' ? 'Setoran pelunasan piutang/kasbon mitra' : 'Top-up saldo deposit mitra'),
                'created_by' => $actor['full_name'] ?? 'Admin',
            ]);
            if ($started) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 1),
            $actor['full_name'] ?? 'Admin',
            'RESELLER_' . strtoupper($storedType),
            "{$storedType} ({$direction}) Rp " . number_format($amount, 0, ',', '.') . " untuk {$r['code']} ({$r['name']}) — Saldo: Rp " . number_format($balAfter, 0, ',', '.'),
            'reseller',
            $resellerId
        );

        return [
            'tx_no' => $txNo,
            'reseller_id' => $resellerId,
            'reseller_name' => $r['name'],
            'balance_before' => $balBefore,
            'balance_after' => $balAfter,
            'amount' => $amount,
            'direction' => $direction,
        ];
    }

    private function saveTopupProofImage(int $resellerId, ?array $uploadedFile = null, string $dataUri = ''): array
    {
        $maxBytes = 5 * 1024 * 1024;
        $binary = '';
        $hasMultipart = is_array($uploadedFile) && isset($uploadedFile['tmp_name']) && (string) $uploadedFile['tmp_name'] !== '';

        if ($hasMultipart) {
            if ((int) ($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new \InvalidArgumentException('Gagal mengunggah file bukti transfer. Pastikan ukuran file <= 5 MB.');
            }
            if ((int) ($uploadedFile['size'] ?? 0) > $maxBytes) {
                throw new \InvalidArgumentException('Ukuran foto bukti transfer melebihi batas maksimal 5 MB.');
            }
            $tmp = (string) $uploadedFile['tmp_name'];
            if (!is_uploaded_file($tmp) && !is_file($tmp)) {
                throw new \InvalidArgumentException('File upload bukti transfer tidak valid.');
            }
            $binary = (string) file_get_contents($tmp);
        } elseif (trim($dataUri) !== '') {
            $rawUri = trim($dataUri);
            if (!preg_match('#^data:image/([a-zA-Z0-9.+-]+);base64,(.+)$#s', $rawUri, $m)) {
                throw new \InvalidArgumentException('Format gambar bukti transfer harus berupa JPG, PNG, atau WEBP.');
            }
            $decoded = base64_decode($m[2], true);
            if ($decoded === false) {
                throw new \InvalidArgumentException('Dekode gambar bukti transfer gagal.');
            }
            if (strlen($decoded) > $maxBytes) {
                throw new \InvalidArgumentException('Ukuran foto bukti transfer melebihi batas maksimal 5 MB.');
            }
            $binary = $decoded;
        } else {
            throw new \InvalidArgumentException('Wajib melampirkan foto / screenshot bukti transfer sebelum mengirim pengajuan top-up.');
        }

        if (strlen($binary) < 64) {
            throw new \InvalidArgumentException('File bukti transfer kosong atau rusak.');
        }
        $imgInfo = @getimagesizefromstring($binary);
        $mime = is_array($imgInfo) ? (string) ($imgInfo['mime'] ?? '') : '';
        $ext = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            default      => '',
        };
        if ($ext === '') {
            throw new \InvalidArgumentException('Format file bukti transfer harus berupa foto JPG, PNG, atau WEBP.');
        }

        $rootDir = dirname(__DIR__, 2);
        $relDir = 'uploads/reseller_topup_proofs';
        $fileName = 'topup_' . $resellerId . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $relPath = $relDir . '/' . $fileName;

        $absDirs = [$rootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relDir)];
        if (is_dir($rootDir . DIRECTORY_SEPARATOR . 'public')) {
            $absDirs[] = $rootDir . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relDir);
        }

        $writtenPaths = [];
        foreach ($absDirs as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                foreach ($writtenPaths as $wp) {
                    @unlink($wp);
                }
                throw new \RuntimeException('Gagal menyiapkan direktori penyimpanan bukti transfer.');
            }
            $absPath = $dir . DIRECTORY_SEPARATOR . $fileName;
            if (file_put_contents($absPath, $binary) === false) {
                foreach ($writtenPaths as $wp) {
                    @unlink($wp);
                }
                throw new \RuntimeException('Gagal menyimpan foto bukti transfer.');
            }
            $writtenPaths[] = $absPath;
        }

        return ['rel_path' => $relPath, 'abs_paths' => $writtenPaths];
    }

    public function createTopupRequest(int $resellerId, float $amount, string $bankChannel, string $senderName, string $note = '', ?array $uploadedProof = null, string $proofDataUri = ''): array
    {
        $r = $this->db->queryOne('SELECT * FROM resellers WHERE id = :id', [':id' => $resellerId]);
        if (!$r || $r['status'] !== 'active') {
            throw new \RuntimeException('Akun mitra tidak aktif.');
        }
        $amount = round($amount, 2);
        if ($amount < 10000) {
            throw new \InvalidArgumentException('Minimal pengajuan top-up deposit adalah Rp 10.000.');
        }
        $minFirst = (float) ($r['min_first_topup'] ?? 0);
        if ($minFirst > 0 && (float) ($r['balance'] ?? 0) <= 0) {
            $hasTopup = $this->db->queryOne(
                "SELECT id FROM reseller_transactions WHERE reseller_id = :id AND tx_type = 'topup' AND status = 'completed' LIMIT 1",
                [':id' => $resellerId]
            );
            if (!$hasTopup && $amount + 0.01 < $minFirst) {
                throw new \InvalidArgumentException('Top-up pertama akun ini wajib minimal Rp ' . number_format($minFirst, 0, ',', '.') . '.');
            }
        }
        $savedProof = $this->saveTopupProofImage($resellerId, $uploadedProof, $proofDataUri);
        $proofUrl = $savedProof['rel_path'];

        $ym = date('Ym');
        $seq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM reseller_topup_requests')['m'] ?? 0)) + 1;
        $reqNo = "TOP/{$ym}/" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        try {
            $id = $this->db->insert('reseller_topup_requests', [
                'request_no' => $reqNo,
                'reseller_id' => $resellerId,
                'amount' => $amount,
                'bank_channel' => mb_substr(trim($bankChannel) ?: 'Transfer Bank ISP', 0, 120),
                'sender_name' => mb_substr(trim($senderName) ?: $r['owner_name'], 0, 120),
                'transfer_note' => mb_substr(trim($note), 0, 250),
                'proof_url' => $proofUrl,
                'status' => 'pending',
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            foreach ($savedProof['abs_paths'] as $wp) {
                @unlink($wp);
            }
            throw $e;
        }
        return ['id' => $id, 'request_no' => $reqNo, 'amount' => $amount, 'proof_url' => $proofUrl, 'status' => 'pending'];
    }

    public function reviewTopupRequest(int $requestId, string $decision, array $actor, ?int $popScope = null, string $rejectReason = ''): array
    {
        $decision = $decision === 'approve' ? 'approved' : 'rejected';
        $reasonClean = $decision === 'rejected' ? mb_substr(trim($rejectReason), 0, 300) : null;
        $now = date('Y-m-d H:i:s');
        $pdo = $this->db->pdo();
        $started = !$pdo->inTransaction();
        if ($started) {
            $pdo->beginTransaction();
        }
        $txResult = null;
        $req = null;
        try {
            $req = $this->db->queryOne(
                'SELECT q.*, r.pop_id FROM reseller_topup_requests q JOIN resellers r ON r.id = q.reseller_id WHERE q.id = :id',
                [':id' => $requestId]
            );
            if (!$req) {
                throw new \RuntimeException('Permintaan top-up tidak ditemukan.');
            }
            if ($popScope && !empty($req['pop_id']) && (int) $req['pop_id'] !== $popScope) {
                throw new \RuntimeException('Permintaan top-up berada di luar wilayah POP akses Anda.');
            }
            if ($req['status'] !== 'pending') {
                throw new \RuntimeException("Permintaan {$req['request_no']} sudah diproses ({$req['status']}).");
            }

            $affected = $this->db->execute(
                "UPDATE reseller_topup_requests SET status = :st, reject_reason = :rr, reviewed_by = :rb, reviewed_at = :ra WHERE id = :id AND status = 'pending'",
                [
                    ':st' => $decision,
                    ':rr' => $reasonClean,
                    ':rb' => $actor['full_name'] ?? 'Admin',
                    ':ra' => $now,
                    ':id' => $requestId,
                ]
            );
            if ($affected <= 0) {
                throw new \RuntimeException("Permintaan {$req['request_no']} sudah diproses sebelumnya.");
            }

            if ($decision === 'approved') {
                $txResult = $this->topupOrAdjust(
                    (int) $req['reseller_id'],
                    (float) $req['amount'],
                    'topup',
                    (string) ($req['bank_channel'] ?: 'Transfer Bank'),
                    "Approve Top-up {$req['request_no']} dari {$req['sender_name']}" . (!empty($req['transfer_note']) ? " — {$req['transfer_note']}" : ''),
                    $actor,
                    (string) $req['request_no']
                );
            }
            if ($started) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 1),
            $actor['full_name'] ?? 'Admin',
            'RESELLER_TOPUP_' . strtoupper($decision),
            "Permintaan top-up {$req['request_no']} sebesar Rp " . number_format((float) $req['amount'], 0, ',', '.') . " di-{$decision}"
                . ($reasonClean !== null && $reasonClean !== '' ? " (Alasan: {$reasonClean})" : ''),
            'reseller_topup',
            $requestId
        );

        return [
            'id' => $requestId,
            'request_no' => $req['request_no'],
            'status' => $decision,
            'reject_reason' => $reasonClean,
            'ledger' => $txResult,
        ];
    }

    public function purchaseVoucherBatch(int $resellerId, array $in, array $actor, bool $allowOverride = true): array
    {
        $agent = $this->db->queryOne('SELECT * FROM resellers WHERE id = :id', [':id' => $resellerId]);
        if (!$agent) {
            throw new \RuntimeException('Mitra reseller tidak ditemukan.');
        }
        if ($agent['status'] !== 'active') {
            throw new \RuntimeException("Mitra {$agent['name']} sedang berstatus SUSPENDED.");
        }
        if (!in_array($agent['agent_type'], ['both', 'voucher'], true)) {
            throw new \RuntimeException("Mitra {$agent['name']} hanya terdaftar sebagai Loket Biller dan tidak memiliki akses beli voucher.");
        }

        $maxQty = $allowOverride ? 500 : 200;
        $qty = max(1, min($maxQty, (int) ($in['qty'] ?? 12)));
        $pkgId = (int) ($in['package_id'] ?? 0);
        $pkg = $pkgId > 0
            ? $this->db->queryOne('SELECT * FROM packages WHERE id = :id AND is_active = 1', [':id' => $pkgId])
            : $this->db->queryOne("SELECT * FROM packages WHERE category = 'hotspot' AND is_active = 1 LIMIT 1");
        if (!$pkg && $allowOverride && $pkgId > 0) {
            $pkg = $this->db->queryOne('SELECT * FROM packages WHERE id = :id', [':id' => $pkgId]);
        }
        if (!$pkg) {
            $pkg = $this->db->queryOne("SELECT * FROM packages WHERE category = 'hotspot' LIMIT 1")
                ?: $this->db->queryOne('SELECT * FROM packages LIMIT 1');
        }
        if (!$pkg) {
            throw new \RuntimeException('Paket hotspot belum tersedia.');
        }
        if (!$allowOverride && (!empty($pkg['is_unlimited_free']) || !empty($pkg['is_free_customer_profile']) || (float) ($pkg['price'] ?? 0) <= 0)) {
            throw new \RuntimeException('Profil voucher gratis/internal tidak tersedia untuk pembelian akun reseller.');
        }
        $allowedRaw = json_decode((string) ($agent['allowed_package_ids'] ?? ''), true);
        if (is_array($allowedRaw) && !empty($allowedRaw)) {
            $allowedIds = array_map('intval', $allowedRaw);
            if (!in_array((int) $pkg['id'], $allowedIds, true)) {
                throw new \RuntimeException("Profil paket '{$pkg['name']}' belum diaktifkan untuk akun mitra {$agent['name']}.");
            }
        }
        $payMethodReq = strtolower(trim((string) ($in['pay_method'] ?? 'saldo')));
        if (($agent['voucher_payment_scheme'] ?? 'flexible') === 'konsinyasi' && $payMethodReq !== 'konsinyasi') {
            throw new \RuntimeException("Mitra {$agent['name']} menggunakan skema Wajib Konsinyasi. Pembelian via Potong Saldo dinonaktifkan — penerbitan stok wajib melalui metode Konsinyasi.");
        }
        if ($payMethodReq === 'konsinyasi') {
            throw new \RuntimeException('Stok Wajib Konsinyasi diterbitkan oleh Admin melalui menu Data Voucher / Order Reseller (bukan potong saldo dompet Portal).');
        }

        $routerId = !empty($in['router_id']) ? (int) $in['router_id'] : null;

        // Security: only Admin can override price/discount/duration/quota/shared_users; Portal Mitra always uses authoritative DB pricing
        $unitPrice = ($allowOverride && isset($in['price']) && $in['price'] !== '')
            ? max(0.0, (float) $in['price'])
            : (float) $pkg['price'];
        $pkgMargin = max(0.0, min($unitPrice, (float) ($pkg['reseller_margin'] ?? 0)));
        if ($allowOverride && isset($in['discount_pct']) && $in['discount_pct'] !== '') {
            $discPct = max(0.0, min(50.0, (float) $in['discount_pct']));
            $grossTotal = round($unitPrice * $qty, 2);
            $commissionTotal = round($grossTotal * ($discPct / 100), 2);
        } elseif ($pkgMargin > 0 && $unitPrice > 0) {
            $grossTotal = round($unitPrice * $qty, 2);
            $commissionTotal = round($pkgMargin * $qty, 2);
            $discPct = round(($pkgMargin / $unitPrice) * 100, 2);
        } else {
            $discPct = (float) $agent['voucher_discount_pct'];
            $grossTotal = round($unitPrice * $qty, 2);
            $commissionTotal = round($grossTotal * ($discPct / 100), 2);
        }
        $netDebit = max(0.0, round($grossTotal - $commissionTotal, 2));

        $balBefore = (float) $agent['balance'];
        $creditLimit = (float) $agent['credit_limit'];
        $availFunds = round($balBefore + $creditLimit, 2);
        if ($netDebit > $availFunds + 0.01) {
            $shortfall = round($netDebit - $availFunds);
            throw new \RuntimeException(
                'Saldo deposit + limit kasbon mitra tidak mencukupi. Dibutuhkan Rp ' . number_format($netDebit, 0, ',', '.')
                . ', daya beli tersedia Rp ' . number_format($availFunds, 0, ',', '.')
                . ' (kurang Rp ' . number_format($shortfall, 0, ',', '.') . ').'
            );
        }

        $rawUserMode = (string) ($in['user_mode'] ?? 'same');
        $userMode = in_array($rawUserMode, ['same', 'separate'], true) ? $rawUserMode : 'same';
        $rawCharMode = (string) ($in['char_mode'] ?? 'alnum_upper');
        $charMode = in_array($rawCharMode, ['alnum_upper', 'digits_only', 'alpha_lower', 'alnum_lower'], true) ? $rawCharMode : 'alnum_upper';
        $prefixRaw = preg_replace('/[^A-Za-z0-9]/', '', trim((string) ($in['prefix'] ?? 'VB')));
        $prefix = substr(in_array($charMode, ['alpha_lower', 'alnum_lower'], true) ? strtolower($prefixRaw) : strtoupper($prefixRaw), 0, 6);
        $codeLen = max(4, min(10, (int) ($in['code_length'] ?? 6)));

        $valNum = max(1, (int) ($pkg['validity_days'] ?? 1));
        $defaultHours = (($pkg['validity_unit'] ?? 'days') === 'hours') ? $valNum : ($valNum * 24);
        $pkgSec = !empty($pkg['session_duration'])
            ? (BandwidthHelper::parseMikrotikDurationToSeconds((string) $pkg['session_duration']) ?: ($defaultHours * 3600))
            : ($defaultHours * 3600);
        $hours = ($allowOverride && isset($in['validity_hours']) && (int) $in['validity_hours'] > 0)
            ? max(1, min(8760, (int) $in['validity_hours']))
            : max(1, (int) ceil($pkgSec / 3600));
        $valSeconds = ($allowOverride && isset($in['validity_hours']) && (int) $in['validity_hours'] > 0)
            ? ($hours * 3600)
            : $pkgSec;
        $sessDurStr = (string) ($pkg['session_duration'] ?? '');
        $rateLimitStr = (string) ($pkg['rate_limit_str'] ?? '');
        $quotaMb = $allowOverride ? max(0, (int) ($in['quota_mb'] ?? 0)) : 0;
        $sharedUsers = $allowOverride
            ? max(1, min(20, (int) ($in['shared_users'] ?? ($pkg['shared_users'] ?? 1))))
            : max(1, min(20, (int) ($pkg['shared_users'] ?? 1)));
        $profile = trim((string) ($pkg['mikrotik_profile'] ?? 'PROF-HS-24H')) ?: 'PROF-HS-24H';
        $ispRow = $this->db->queryOne("SELECT setting_value FROM settings WHERE setting_key = 'isp_name'");
        $ispSlug = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string) ($ispRow['setting_value'] ?? 'vizbill'))) ?: 'vizbill';
        $dnsDefault = "wifi.{$ispSlug}.net";
        $dnsName = mb_substr(trim((string) ($in['dns_name'] ?? $dnsDefault)), 0, 120) ?: $dnsDefault;
        $comment = mb_substr(trim((string) ($in['comment'] ?? "Order Mitra {$agent['code']}")), 0, 160);

        $batchCode = 'RSL-' . date('Ymd-His') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 3));
        \App\Core\TenantContext::checkQuota($this->db, 'vouchers', $qty);
        $charset = match ($charMode) {
            'digits_only' => '0123456789',
            'alpha_lower' => 'abcdefghjkmnpqrstuvwxyz',
            'alnum_lower' => 'abcdefghjkmnpqrstuvwxyz23456789',
            default       => 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789',
        };
        $passCharset = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $genRand = static function (string $set, int $len): string {
            $out = '';
            $max = strlen($set) - 1;
            for ($k = 0; $k < $len; $k++) {
                $out .= $set[random_int(0, $max)];
            }
            return $out;
        };

        $now = date('Y-m-d H:i:s');
        $balAfter = round($balBefore - $netDebit, 2);
        $newCommBal = round(((float) $agent['commission_balance']) + $commissionTotal, 2);
        $createdCodes = [];
        $usedCodes = [];

        $pdo = $this->db->pdo();
        $started = !$pdo->inTransaction();
        if ($started) {
            $pdo->beginTransaction();
        }
        try {
            for ($i = 0; $i < $qty; $i++) {
                $code = '';
                for ($try = 0; $try < 15; $try++) {
                    $cand = $prefix . $genRand($charset, $codeLen);
                    if (isset($usedCodes[$cand])) {
                        continue;
                    }
                    $exists = $this->db->queryOne('SELECT id FROM vouchers WHERE code = :c', [':c' => $cand]);
                    if (!$exists) {
                        $code = $cand;
                        break;
                    }
                }
                if ($code === '') {
                    $fallbackHex = bin2hex(random_bytes(4));
                    $code = $prefix . (in_array($charMode, ['alpha_lower', 'alnum_lower'], true) ? strtolower($fallbackHex) : strtoupper($fallbackHex));
                }
                $usedCodes[$code] = true;
                $password = $userMode === 'separate' ? $genRand($passCharset, max(4, min(8, $codeLen))) : $code;

                $vData = [
                    'batch_code' => $batchCode,
                    'code' => $code,
                    'password' => $password,
                    'package_id' => $pkg['id'],
                    'router_id' => $routerId,
                    'profile_name' => $profile,
                    'price' => $unitPrice,
                    'validity_hours' => $hours,
                    'validity_seconds' => $valSeconds,
                    'session_duration' => $sessDurStr,
                    'rate_limit_str' => $rateLimitStr,
                    'is_unlimited' => 0,
                    'is_kasbon' => 0,
                    'kasbon_status' => 'none',
                    'quota_mb' => $quotaMb,
                    'shared_users' => $sharedUsers,
                    'user_mode' => $userMode,
                    'reseller_id' => $resellerId,
                    'reseller_name' => $agent['name'],
                    'reseller_pay_method' => 'saldo',
                    'sale_channel' => 'reseller_saldo',
                    'sold_by' => (string) ($actor['full_name'] ?? $agent['owner_name']),
                    'reseller_commission_pct' => $discPct,
                    'dns_name' => $dnsName,
                    'comment' => $comment,
                    'status' => 'unused',
                    'created_at' => $now,
                ];
                $this->db->insert('vouchers', $vData);
                $this->syncVoucherRadiusEntry($code, $password, $profile);
                $createdCodes[] = ['code' => $code, 'password' => $password];
            }

            $this->db->update('resellers', [
                'balance' => $balAfter,
                'commission_balance' => $newCommBal,
                'last_tx_at' => $now,
                'updated_at' => $now,
            ], 'id = :id', [':id' => $resellerId]);

            $txNo = $this->recordLedger([
                'reseller_id' => $resellerId,
                'pop_id' => $agent['pop_id'] ?? 1,
                'tx_type' => 'voucher_purchase',
                'direction' => 'debit',
                'gross_amount' => $grossTotal,
                'commission_amount' => $commissionTotal,
                'net_amount' => $netDebit,
                'balance_before' => $balBefore,
                'balance_after' => $balAfter,
                'reference_type' => 'voucher_batch',
                'reference_code' => $batchCode,
                'payment_method' => 'Saldo Deposit Mitra',
                'notes' => "Order {$qty}x {$pkg['name']} (Diskon {$discPct}% = Rp " . number_format($commissionTotal, 0, ',', '.') . ')',
                'created_by' => $actor['full_name'] ?? $agent['owner_name'],
            ]);

            if ($started) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? $agent['owner_name'],
            'RESELLER_VOUCHER_ORDER',
            "Mitra {$agent['code']} ({$agent['name']}) membeli {$qty} voucher {$pkg['name']} batch {$batchCode} — Net debit Rp " . number_format($netDebit, 0, ',', '.'),
            'reseller',
            $resellerId
        );

        return [
            'tx_no' => $txNo,
            'batch_code' => $batchCode,
            'count' => count($createdCodes),
            'package_name' => $pkg['name'],
            'gross_total' => $grossTotal,
            'commission_earned' => $commissionTotal,
            'net_debit' => $netDebit,
            'balance_before' => $balBefore,
            'balance_after' => $balAfter,
            'sample_codes' => array_slice($createdCodes, 0, 12),
            'print_url_3' => 'print.php?type=vouchers&batch=' . urlencode($batchCode) . '&cols=3',
            'print_url_4' => 'print.php?type=vouchers&batch=' . urlencode($batchCode) . '&cols=4',
        ];
    }

    private function syncVoucherRadiusEntry(string $code, string $password, string $profile): void
    {
        $rc = $this->db->queryOne(
            "SELECT id FROM radcheck WHERE username = :u AND attribute = 'Cleartext-Password' LIMIT 1",
            [':u' => $code]
        );
        if ($rc) {
            $this->db->update('radcheck', ['op' => ':=', 'value' => $password], 'id = :id', [':id' => (int) $rc['id']]);
        } else {
            $this->db->insert('radcheck', [
                'username' => $code,
                'attribute' => 'Cleartext-Password',
                'op' => ':=',
                'value' => $password,
            ]);
        }
        $this->db->execute('DELETE FROM radusergroup WHERE username = :u', [':u' => $code]);
        $this->db->insert('radusergroup', [
            'username' => $code,
            'groupname' => $profile,
            'priority' => 1,
        ]);
    }

    public function searchPayableInvoices(string $q, ?int $popId = null, bool $requireQuery = false): array
    {
        $q = trim($q);
        if ($requireQuery && mb_strlen($q) < 2) {
            return [];
        }
        $where = ["i.status IN ('unpaid','overdue','partial')"];
        $params = [];
        if ($popId) {
            $where[] = 'c.pop_id = :pid';
            $params[':pid'] = $popId;
        }
        if ($q !== '') {
            $where[] = '(i.invoice_no LIKE :q1 OR c.customer_code LIKE :q2 OR c.full_name LIKE :q3 OR c.phone LIKE :q4 OR c.pppoe_username LIKE :q5 OR c.area LIKE :q6)';
            $like = '%' . $q . '%';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
            $params[':q5'] = $like;
            $params[':q6'] = $like;
        }

        $rows = $this->db->query(
            "SELECT i.id, i.invoice_no, i.billing_period, i.due_date, i.total_amount, i.paid_amount, i.status,
                    c.id AS customer_id, c.customer_code, c.full_name, c.phone, c.area, c.pppoe_username, c.status AS customer_status,
                    p.name AS package_name, COALESCE(p.biller_fee, 0) AS pkg_biller_fee, pop.code AS pop_code
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id
             LEFT JOIN packages p ON p.id = COALESCE(i.package_id, c.package_id)
             LEFT JOIN pops pop ON pop.id = c.pop_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY CASE WHEN i.status = 'overdue' THEN 0 WHEN i.status = 'partial' THEN 1 ELSE 2 END, i.due_date ASC
             LIMIT 25",
            $params
        );

        foreach ($rows as &$r) {
            $r['total_amount'] = (float) $r['total_amount'];
            $r['paid_amount'] = (float) ($r['paid_amount'] ?? 0);
            $r['remaining_amount'] = max(0.0, round($r['total_amount'] - $r['paid_amount'], 2));
        }
        return $rows;
    }

    public function collectBillPayment(int $resellerId, int $invoiceId, ?float $payAmount, string $notes, array $actor, ?int $popScope = null): array
    {
        $agent = $this->db->queryOne('SELECT * FROM resellers WHERE id = :id', [':id' => $resellerId]);
        if (!$agent) {
            throw new \RuntimeException('Mitra biller tidak ditemukan.');
        }
        if ($popScope && !empty($agent['pop_id']) && (int) $agent['pop_id'] !== $popScope) {
            throw new \RuntimeException("Loket Biller {$agent['name']} berada di POP berbeda.");
        }
        if ($agent['status'] !== 'active') {
            throw new \RuntimeException("Loket Biller {$agent['name']} sedang berstatus SUSPENDED.");
        }
        if (!in_array($agent['agent_type'], ['both', 'biller'], true)) {
            throw new \RuntimeException("Mitra {$agent['name']} hanya terdaftar sebagai Reseller Voucher dan tidak memiliki akses Loket Biller.");
        }

        $inv = $this->db->queryOne(
            'SELECT i.*, c.full_name, c.customer_code, c.phone, c.pop_id AS cust_pop_id,
                    p.name AS package_name, COALESCE(p.biller_fee, 0) AS pkg_biller_fee
             FROM invoices i
             JOIN customers c ON c.id = i.customer_id
             LEFT JOIN packages p ON p.id = COALESCE(i.package_id, c.package_id)
             WHERE i.id = :id',
            [':id' => $invoiceId]
        );
        if (!$inv) {
            throw new \RuntimeException('Tagihan / Invoice tidak ditemukan.');
        }
        if ($inv['status'] === 'paid') {
            throw new \RuntimeException("Invoice {$inv['invoice_no']} sudah berstatus LUNAS.");
        }

        $remaining = max(0.0, round(((float) $inv['total_amount']) - ((float) ($inv['paid_amount'] ?? 0)), 2));
        $actualPay = ($payAmount !== null && $payAmount > 0) ? min($remaining, round($payAmount, 2)) : $remaining;
        if ($actualPay <= 0) {
            throw new \InvalidArgumentException('Nominal pembayaran tidak valid.');
        }

        // Calculate Biller Fee & Admin Charge (package biller_fee takes priority when > 0, else agent default)
        $pkgBillerFee = max(0.0, (float) ($inv['pkg_biller_fee'] ?? 0));
        if ($pkgBillerFee > 0) {
            $feeEarned = round($pkgBillerFee);
        } else {
            $feeType = (string) ($agent['biller_fee_type'] ?? 'flat');
            $feeVal = (float) ($agent['biller_fee_value'] ?? 2500);
            $feeEarned = $feeType === 'percent'
                ? round($actualPay * ($feeVal / 100))
                : round($feeVal);
        }
        $feeEarned = min($feeEarned, round($actualPay * 0.5)); // safety cap
        $adminCharge = max(0.0, (float) ($agent['biller_admin_charge'] ?? 2500));
        $customerPaysCash = round($actualPay + $adminCharge, 2);

        // Net debit to biller deposit = invoice amount minus biller fee (net-off profit)
        $netDebit = max(0.0, round($actualPay - $feeEarned, 2));

        $balBefore = (float) $agent['balance'];
        $availFunds = round($balBefore + ((float) $agent['credit_limit']), 2);
        if ($netDebit > $availFunds + 0.01) {
            $shortfall = round($netDebit - $availFunds);
            throw new \RuntimeException(
                'Saldo deposit + limit kasbon Loket Biller tidak mencukupi. Dibutuhkan Rp ' . number_format($netDebit, 0, ',', '.')
                . ', tersedia Rp ' . number_format($availFunds, 0, ',', '.')
                . ' (kurang Rp ' . number_format($shortfall, 0, ',', '.') . ').'
            );
        }

        // 1. Execute real BillingService::payInvoice (handles payments table, auto-unisolir MikroTik/RADIUS, WA receipt)
        $payNote = "Dibayar melalui Loket Biller {$agent['name']} ({$agent['code']})" . ($notes !== '' ? " — {$notes}" : '');
        $payRes = $this->billing->payInvoice(
            $invoiceId,
            'Loket Biller',
            "{$agent['name']} ({$agent['code']})",
            $actor['full_name'] ?? $agent['owner_name'],
            $payNote,
            !empty($actor['id']) ? (int) $actor['id'] : null,
            $actualPay
        );

        // 2. Debit biller balance & record immutable ledger entry
        $now = date('Y-m-d H:i:s');
        $balAfter = round($balBefore - $netDebit, 2);
        $newCommBal = round(((float) $agent['commission_balance']) + $feeEarned, 2);

        $pdo = $this->db->pdo();
        $started = !$pdo->inTransaction();
        if ($started) {
            $pdo->beginTransaction();
        }
        try {
            $this->db->update('resellers', [
                'balance' => $balAfter,
                'commission_balance' => $newCommBal,
                'last_tx_at' => $now,
                'updated_at' => $now,
            ], 'id = :id', [':id' => $resellerId]);

            $txNo = $this->recordLedger([
                'reseller_id' => $resellerId,
                'pop_id' => $agent['pop_id'] ?? ($inv['cust_pop_id'] ?? 1),
                'tx_type' => 'bill_payment',
                'direction' => 'debit',
                'gross_amount' => $actualPay,
                'commission_amount' => $feeEarned,
                'net_amount' => $netDebit,
                'balance_before' => $balBefore,
                'balance_after' => $balAfter,
                'reference_type' => 'invoice',
                'reference_id' => $invoiceId,
                'reference_code' => $inv['invoice_no'],
                'customer_name' => $inv['full_name'],
                'payment_method' => 'Loket Biller Tunai',
                'notes' => "Resi {$payRes['receipt_no']} • Adm Loket Rp " . number_format($adminCharge, 0, ',', '.') . ($notes !== '' ? " • {$notes}" : ''),
                'created_by' => $actor['full_name'] ?? $agent['owner_name'],
            ]);

            if ($started) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'tx_no' => $txNo,
            'receipt_no' => $payRes['receipt_no'],
            'invoice_id' => $invoiceId,
            'invoice_no' => $inv['invoice_no'],
            'customer_name' => $inv['full_name'],
            'bill_amount' => $actualPay,
            'admin_charge' => $adminCharge,
            'customer_total_cash' => $customerPaysCash,
            'fee_earned' => $feeEarned,
            'net_debit' => $netDebit,
            'balance_before' => $balBefore,
            'balance_after' => $balAfter,
            'unisolated' => (bool) ($payRes['unisolated'] ?? false),
            'is_fully_paid' => (bool) ($payRes['is_fully_paid'] ?? true),
            'print_biller_url' => 'print.php?type=biller_receipt&tx_no=' . urlencode($txNo),
            'print_thermal_url' => 'print.php?type=thermal&invoice_id=' . $invoiceId,
            'print_a4_url' => 'print.php?type=a4&invoice_id=' . $invoiceId,
        ];
    }

    public function authenticateReseller(string $identifier, string $pin): ?array
    {
        $idClean = trim($identifier);
        $phoneClean = preg_replace('/[^0-9+]/', '', $idClean);
        if ($idClean === '' || $pin === '') {
            return null;
        }
        $row = $this->db->queryOne(
            'SELECT r.*, p.code AS pop_code, p.name AS pop_name
             FROM resellers r
             LEFT JOIN pops p ON p.id = r.pop_id
             WHERE UPPER(r.code) = :c OR r.phone = :ph OR r.email = :em
             LIMIT 1',
            [':c' => strtoupper($idClean), ':ph' => $phoneClean ?: $idClean, ':em' => $idClean]
        );
        if (!$row || $row['status'] !== 'active') {
            return null;
        }
        if (!password_verify($pin, (string) $row['pin_hash'])) {
            return null;
        }
        return $this->sanitizeAgent($row);
    }

    public function getAgentById(int $id): ?array
    {
        $row = $this->db->queryOne(
            'SELECT r.*, p.code AS pop_code, p.name AS pop_name
             FROM resellers r
             LEFT JOIN pops p ON p.id = r.pop_id
             WHERE r.id = :id',
            [':id' => $id]
        );
        return $row ? $this->sanitizeAgent($row) : null;
    }

    public function changePin(int $resellerId, string $oldPin, string $newPin): void
    {
        $row = $this->db->queryOne('SELECT * FROM resellers WHERE id = :id', [':id' => $resellerId]);
        if (!$row || $row['status'] !== 'active') {
            throw new \RuntimeException('Akun mitra tidak aktif.');
        }
        if (!password_verify($oldPin, (string) $row['pin_hash'])) {
            throw new \InvalidArgumentException('PIN lama tidak sesuai.');
        }
        if (!preg_match('/^\d{4,8}$/', $newPin)) {
            throw new \InvalidArgumentException('PIN baru harus berupa 4–8 digit angka.');
        }
        if ($oldPin === $newPin) {
            throw new \InvalidArgumentException('PIN baru tidak boleh sama dengan PIN lama.');
        }
        $this->db->update('resellers', [
            'pin_hash' => password_hash($newPin, PASSWORD_BCRYPT),
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = :id', [':id' => $resellerId]);
        $this->auth->audit(0, "{$row['owner_name']} ({$row['code']})", 'RESELLER_PIN_CHANGE', "Mitra {$row['code']} mengubah PIN portal secara mandiri", 'reseller', $resellerId);
    }

    public function getAgentStats(int $resellerId): array
    {
        $todayPrefix = date('Y-m-d') . '%';
        $monthPrefix = date('Y-m') . '%';
        $today = $this->db->queryOne(
            "SELECT COUNT(*) AS tx_cnt,
                    COALESCE(SUM(CASE WHEN tx_type IN ('voucher_purchase','bill_payment') THEN gross_amount ELSE 0 END), 0) AS turnover,
                    COALESCE(SUM(commission_amount), 0) AS profit
             FROM reseller_transactions
             WHERE reseller_id = :id AND status = 'completed' AND created_at LIKE :d",
            [':id' => $resellerId, ':d' => $todayPrefix]
        ) ?: [];
        $month = $this->db->queryOne(
            "SELECT COUNT(*) AS tx_cnt,
                    COALESCE(SUM(CASE WHEN tx_type IN ('voucher_purchase','bill_payment') THEN gross_amount ELSE 0 END), 0) AS turnover,
                    COALESCE(SUM(commission_amount), 0) AS profit,
                    SUM(CASE WHEN tx_type = 'bill_payment' THEN 1 ELSE 0 END) AS bills_cnt,
                    SUM(CASE WHEN tx_type = 'voucher_purchase' THEN 1 ELSE 0 END) AS voucher_orders
             FROM reseller_transactions
             WHERE reseller_id = :id AND status = 'completed' AND created_at LIKE :m",
            [':id' => $resellerId, ':m' => $monthPrefix]
        ) ?: [];
        return [
            'today_tx' => (int) ($today['tx_cnt'] ?? 0),
            'today_turnover' => (float) ($today['turnover'] ?? 0),
            'today_profit' => (float) ($today['profit'] ?? 0),
            'month_tx' => (int) ($month['tx_cnt'] ?? 0),
            'month_turnover' => (float) ($month['turnover'] ?? 0),
            'month_profit' => (float) ($month['profit'] ?? 0),
            'month_bills' => (int) ($month['bills_cnt'] ?? 0),
            'month_voucher_orders' => (int) ($month['voucher_orders'] ?? 0),
        ];
    }

    public function getAgentVouchers(int $resellerId, array $filters = []): array
    {
        $agent = $this->db->queryOne('SELECT id, name FROM resellers WHERE id = :id', [':id' => $resellerId]);
        if (!$agent) {
            return ['items' => [], 'batches' => [], 'summary' => ['unused' => 0, 'active' => 0, 'used' => 0, 'stock_value' => 0]];
        }
        $where = ['(v.reseller_id = :rid OR v.reseller_name = :rname)'];
        $params = [':rid' => $resellerId, ':rname' => $agent['name']];
        $batch = trim((string) ($filters['batch'] ?? 'all'));
        if ($batch !== '' && $batch !== 'all') {
            $where[] = 'v.batch_code = :b';
            $params[':b'] = $batch;
        }
        $status = trim((string) ($filters['status'] ?? 'all'));
        if ($status !== '' && $status !== 'all') {
            $where[] = 'v.status = :st';
            $params[':st'] = $status;
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(v.code LIKE :q1 OR v.batch_code LIKE :q2)';
            $params[':q1'] = '%' . $q . '%';
            $params[':q2'] = '%' . $q . '%';
        }

        $items = $this->db->query(
            "SELECT v.*, p.name AS package_name, r.name AS router_name
             FROM vouchers v
             LEFT JOIN packages p ON p.id = v.package_id
             LEFT JOIN routers r ON r.id = v.router_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY v.id DESC LIMIT 120",
            $params
        );
        $summary = $this->db->queryOne(
            "SELECT SUM(CASE WHEN status = 'unused' THEN 1 ELSE 0 END) AS unused,
                    SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active,
                    SUM(CASE WHEN status = 'used' THEN 1 ELSE 0 END) AS used,
                    COALESCE(SUM(CASE WHEN status = 'unused' THEN price ELSE 0 END), 0) AS stock_value
             FROM vouchers
             WHERE reseller_id = :rid OR reseller_name = :rname",
            [':rid' => $resellerId, ':rname' => $agent['name']]
        ) ?: [];
        $batches = $this->db->query(
            "SELECT batch_code, COUNT(*) AS total_cnt,
                    SUM(CASE WHEN status = 'unused' THEN 1 ELSE 0 END) AS unused_cnt,
                    MAX(created_at) AS created_at
             FROM vouchers
             WHERE reseller_id = :rid OR reseller_name = :rname
             GROUP BY batch_code
             ORDER BY MAX(id) DESC LIMIT 25",
            [':rid' => $resellerId, ':rname' => $agent['name']]
        );
        return [
            'items' => $items,
            'batches' => $batches,
            'summary' => [
                'unused' => (int) ($summary['unused'] ?? 0),
                'active' => (int) ($summary['active'] ?? 0),
                'used' => (int) ($summary['used'] ?? 0),
                'stock_value' => (float) ($summary['stock_value'] ?? 0),
            ],
        ];
    }

    public function markOwnVoucherSold(int $resellerId, int $voucherId): array
    {
        $agent = $this->db->queryOne('SELECT id, code, name, owner_name FROM resellers WHERE id = :id', [':id' => $resellerId]);
        if (!$agent) {
            throw new \RuntimeException('Mitra tidak ditemukan.');
        }
        $v = $this->db->queryOne(
            'SELECT * FROM vouchers WHERE id = :vid AND (reseller_id = :rid OR reseller_name = :rname)',
            [':vid' => $voucherId, ':rid' => $resellerId, ':rname' => $agent['name']]
        );
        if (!$v) {
            throw new \RuntimeException('Voucher tidak ditemukan atau bukan milik akun Mitra Anda.');
        }
        if ($v['status'] !== 'unused') {
            throw new \RuntimeException("Voucher {$v['code']} sudah berstatus {$v['status']}.");
        }
        $now = date('Y-m-d H:i:s');
        $exp = date('Y-m-d H:i:s', time() + (max(1, (int) $v['validity_hours']) * 3600));
        $this->db->update('vouchers', [
            'status' => 'active',
            'used_at' => $now,
            'expires_at' => $exp,
        ], 'id = :id', [':id' => $voucherId]);
        $this->auth->audit(0, "{$agent['owner_name']} ({$agent['code']})", 'RESELLER_VOUCHER_SOLD', "Mitra {$agent['code']} menandai voucher {$v['code']} terjual/aktif", 'voucher', $voucherId);
        return ['id' => $voucherId, 'code' => $v['code'], 'expires_at' => $exp];
    }

    private function recordLedger(array $entry): string
    {
        $ym = date('Ym');
        $seq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM reseller_transactions')['m'] ?? 0)) + 1;
        $txNo = "MTX/{$ym}/" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        if ($this->db->queryOne('SELECT id FROM reseller_transactions WHERE tx_no = :n', [':n' => $txNo])) {
            $txNo .= '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 3));
        }

        $this->db->insert('reseller_transactions', [
            'tx_no' => $txNo,
            'reseller_id' => (int) $entry['reseller_id'],
            'pop_id' => $entry['pop_id'] ?? 1,
            'tx_type' => (string) $entry['tx_type'],
            'direction' => (string) $entry['direction'],
            'gross_amount' => (float) ($entry['gross_amount'] ?? 0),
            'commission_amount' => (float) ($entry['commission_amount'] ?? 0),
            'net_amount' => (float) ($entry['net_amount'] ?? 0),
            'balance_before' => (float) ($entry['balance_before'] ?? 0),
            'balance_after' => (float) ($entry['balance_after'] ?? 0),
            'reference_type' => $entry['reference_type'] ?? null,
            'reference_id' => $entry['reference_id'] ?? null,
            'reference_code' => $entry['reference_code'] ?? null,
            'customer_name' => $entry['customer_name'] ?? null,
            'payment_method' => $entry['payment_method'] ?? null,
            'status' => $entry['status'] ?? 'completed',
            'notes' => $entry['notes'] ?? null,
            'created_by' => $entry['created_by'] ?? 'System',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return $txNo;
    }

    public function getPartnersOverview(?int $popScope = null, array $filters = []): array
    {
        $dash = $this->getDashboard($popScope, $filters);
        $popWhere = $popScope ? ' WHERE pop_id = :pid' : '';
        $popArg = $popScope ? [':pid' => $popScope] : [];
        $allStats = $this->db->queryOne(
            "SELECT COUNT(*) AS total_agents,
                    SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_agents,
                    SUM(CASE WHEN status != 'active' THEN 1 ELSE 0 END) AS inactive_agents,
                    SUM(CASE WHEN agent_type = 'voucher' THEN 1 ELSE 0 END) AS voucher_only,
                    SUM(CASE WHEN agent_type = 'both' THEN 1 ELSE 0 END) AS both_agents,
                    SUM(CASE WHEN agent_type = 'biller' THEN 1 ELSE 0 END) AS biller_only,
                    SUM(CASE WHEN COALESCE(is_master_biller, 0) = 1 THEN 1 ELSE 0 END) AS master_biller_count,
                    SUM(CASE WHEN COALESCE(is_master_biller, 0) = 0 THEN 1 ELSE 0 END) AS loket_biasa_count,
                    COALESCE(SUM(CASE WHEN balance > 0 THEN balance ELSE 0 END), 0) AS total_deposit,
                    COALESCE(SUM(credit_limit), 0) AS total_credit_limit,
                    COALESCE(SUM(commission_balance), 0) AS total_commission
             FROM resellers{$popWhere}",
            $popArg
        ) ?: [];
        $masterBillers = $this->db->query(
            "SELECT id, code, name, area FROM resellers WHERE COALESCE(is_master_biller, 0) = 1"
            . ($popScope ? ' AND pop_id = :pid' : '')
            . ' ORDER BY name ASC',
            $popArg
        );
        $pops = $this->db->query(
            'SELECT id, code, name, city FROM pops' . ($popScope ? ' WHERE id = :pid' : '') . ' ORDER BY id ASC',
            $popArg
        );
        return [
            'kpis' => [
                'total_agents'        => (int) ($allStats['total_agents'] ?? 0),
                'active_agents'       => (int) ($allStats['active_agents'] ?? 0),
                'inactive_agents'     => (int) ($allStats['inactive_agents'] ?? 0),
                'voucher_only'        => (int) ($allStats['voucher_only'] ?? 0),
                'both_agents'         => (int) ($allStats['both_agents'] ?? 0),
                'biller_only'         => (int) ($allStats['biller_only'] ?? 0),
                'master_biller_count' => (int) ($allStats['master_biller_count'] ?? 0),
                'loket_biasa_count'   => (int) ($allStats['loket_biasa_count'] ?? 0),
                'total_deposit'       => (float) ($allStats['total_deposit'] ?? 0),
                'total_credit_limit'  => (float) ($allStats['total_credit_limit'] ?? 0),
                'total_commission'    => (float) ($allStats['total_commission'] ?? 0),
                'pending_topups'      => (int) ($dash['kpis']['pending_topups'] ?? 0),
            ],
            'agents'         => $dash['agents'],
            'master_billers' => $masterBillers,
            'pops'           => $pops,
        ];
    }

    public function getBillerMasterOverview(?int $popScope = null, array $filters = []): array
    {
        $popArg = $popScope ? [':pid' => $popScope] : [];
        $where = ["r.agent_type IN ('both', 'biller')"];
        $params = [];
        if ($popScope) {
            $where[] = 'r.pop_id = :pid';
            $params[':pid'] = $popScope;
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(r.code LIKE :q1 OR r.name LIKE :q2 OR r.owner_name LIKE :q3 OR r.area LIKE :q4)';
            $like = '%' . $q . '%';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
        }
        $status = trim((string) ($filters['status'] ?? 'all'));
        if ($status !== '' && $status !== 'all' && in_array($status, ['active', 'suspended'], true)) {
            $where[] = 'r.status = :st';
            $params[':st'] = $status;
        }
        $filterRid = (int) ($filters['reseller_id'] ?? 0);
        if ($filterRid > 0) {
            $where[] = 'r.id = :frid';
            $params[':frid'] = $filterRid;
        }

        $rawBillers = $this->db->query(
            "SELECT r.*, p.code AS pop_code, p.name AS pop_name,
                    COALESCE((SELECT COUNT(*) FROM reseller_transactions t WHERE t.reseller_id = r.id AND t.tx_type = 'bill_payment' AND t.status = 'completed'), 0) AS bill_count,
                    COALESCE((SELECT SUM(t.gross_amount) FROM reseller_transactions t WHERE t.reseller_id = r.id AND t.tx_type = 'bill_payment' AND t.status = 'completed'), 0) AS bill_volume,
                    COALESCE((SELECT SUM(t.commission_amount) FROM reseller_transactions t WHERE t.reseller_id = r.id AND t.tx_type = 'bill_payment' AND t.status = 'completed'), 0) AS bill_fee_earned
             FROM resellers r
             LEFT JOIN pops p ON p.id = r.pop_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY r.status ASC, r.balance DESC, r.id DESC",
            $params
        );
        $billers = [];
        $totalBal = 0.0;
        $activeBillers = 0;
        foreach ($rawBillers as $row) {
            $b = $this->sanitizeAgent($row);
            $b['bill_count'] = (int) ($row['bill_count'] ?? 0);
            $b['bill_volume'] = (float) ($row['bill_volume'] ?? 0);
            $b['bill_fee_earned'] = (float) ($row['bill_fee_earned'] ?? 0);
            if ($b['status'] === 'active') {
                $activeBillers++;
            }
            $totalBal += max(0.0, $b['balance']);
            $billers[] = $b;
        }

        $txWhere = ["t.tx_type = 'bill_payment'", "t.status = 'completed'"];
        $txParams = [];
        if ($popScope) {
            $txWhere[] = 't.pop_id = :pid';
            $txParams[':pid'] = $popScope;
        }
        if ($status !== '' && $status !== 'all' && in_array($status, ['active', 'suspended'], true)) {
            $txWhere[] = 'r.status = :txst';
            $txParams[':txst'] = $status;
        }
        if ($filterRid > 0) {
            $txWhere[] = 't.reseller_id = :rid';
            $txParams[':rid'] = $filterRid;
        }
        if ($q !== '') {
            $txWhere[] = '(t.tx_no LIKE :tq1 OR t.reference_code LIKE :tq2 OR t.customer_name LIKE :tq3 OR r.name LIKE :tq4)';
            $like = '%' . $q . '%';
            $txParams[':tq1'] = $like;
            $txParams[':tq2'] = $like;
            $txParams[':tq3'] = $like;
            $txParams[':tq4'] = $like;
        }
        $txs = $this->db->query(
            "SELECT t.*, r.code AS reseller_code, r.name AS reseller_name
             FROM reseller_transactions t
             JOIN resellers r ON r.id = t.reseller_id
             WHERE " . implode(' AND ', $txWhere) . "
             ORDER BY t.id DESC
             LIMIT 150",
            $txParams
        );

        $txPopSql = $popScope ? ' AND t.pop_id = :pid' : '';
        $txTotals = $this->db->queryOne(
            "SELECT COUNT(*) AS cnt,
                    COALESCE(SUM(t.gross_amount), 0) AS volume,
                    COALESCE(SUM(t.commission_amount), 0) AS fee_total
             FROM reseller_transactions t
             WHERE t.tx_type = 'bill_payment' AND t.status = 'completed'{$txPopSql}",
            $popArg
        ) ?: [];

        $invPopJoin = $popScope ? ' JOIN customers c ON c.id = i.customer_id WHERE c.pop_id = :pid AND' : ' WHERE';
        $invOpenCnt = (int) ($this->db->queryOne(
            "SELECT COUNT(*) AS c FROM invoices i{$invPopJoin} i.status IN ('unpaid', 'overdue', 'partial')",
            $popArg
        )['c'] ?? 0);

        $packages = $this->db->query(
            "SELECT id, code, name, category, price, COALESCE(biller_fee, 0) AS biller_fee, is_active
             FROM packages
             WHERE is_active = 1
               AND COALESCE(is_free_customer_profile, 0) = 0
               AND COALESCE(is_unlimited_free, 0) = 0
               AND category IN ('pppoe', 'dedicated', 'fiber', 'enterprise', 'corporate')
             ORDER BY price ASC, id ASC"
        );
        if (empty($packages)) {
            $packages = $this->db->query(
                "SELECT id, code, name, category, price, COALESCE(biller_fee, 0) AS biller_fee, is_active
                 FROM packages
                 WHERE is_active = 1 AND COALESCE(is_free_customer_profile, 0) = 0
                 ORDER BY price ASC LIMIT 40"
            );
        }

        return [
            'kpis' => [
                'biller_agents_cnt'    => count($billers),
                'active_billers_cnt'   => $activeBillers,
                'biller_tx_count'      => (int) ($txTotals['cnt'] ?? 0),
                'biller_turnover'      => (float) ($txTotals['volume'] ?? 0),
                'total_fee_earned'     => (float) ($txTotals['fee_total'] ?? 0),
                'payable_invoices_cnt' => $invOpenCnt,
                'total_biller_balance' => round($totalBal, 2),
            ],
            'billers'         => $billers,
            'packages'        => $packages,
            'transactions'    => $txs,
            'payable_preview' => $this->searchPayableInvoices($q, $popScope),
        ];
    }

    public function saveBillerPackageFee(int $packageId, float $billerFee, array $actor): array
    {
        if ($packageId <= 0) {
            throw new \InvalidArgumentException('Paket layanan tidak valid.');
        }
        $pkg = $this->db->queryOne('SELECT id, code, name, price FROM packages WHERE id = :id', [':id' => $packageId]);
        if (!$pkg) {
            throw new \RuntimeException('Paket tidak ditemukan.');
        }
        $fee = max(0.0, round($billerFee, 2));
        $maxCap = max(50000.0, round(((float) ($pkg['price'] ?? 0)) * 0.5, 2));
        if ($fee > $maxCap) {
            throw new \InvalidArgumentException('Fee Biller paket maksimal Rp ' . number_format($maxCap, 0, ',', '.'));
        }
        $this->db->update('packages', [
            'biller_fee' => $fee,
        ], 'id = :id', [':id' => $packageId]);

        $this->auth->audit(
            (int) ($actor['id'] ?? 1),
            $actor['full_name'] ?? 'Admin',
            'BILLER_PKG_FEE_SAVE',
            "Mengatur Fee Biller paket {$pkg['name']} ({$pkg['code']}) menjadi Rp " . number_format($fee, 0, ',', '.'),
            'package',
            $packageId
        );

        return ['id' => $packageId, 'name' => $pkg['name'], 'biller_fee' => $fee];
    }

    public function getTopupHistoryOverview(?int $popScope = null, array $filters = []): array
    {
        $popArg = $popScope ? [':pid' => $popScope] : [];
        $rid = (int) ($filters['reseller_id'] ?? 0);
        $q = trim((string) ($filters['q'] ?? ''));

        $reqWhere = ['1=1'];
        $reqParams = [];
        if ($popScope) {
            $reqWhere[] = 'r.pop_id = :pid';
            $reqParams[':pid'] = $popScope;
        }
        $allPendingRows = $this->db->query(
            "SELECT q.*, r.code AS reseller_code, r.name AS reseller_name, r.owner_name, r.phone, r.balance AS current_balance
             FROM reseller_topup_requests q
             JOIN resellers r ON r.id = q.reseller_id
             WHERE q.status = 'pending'" . ($popScope ? ' AND r.pop_id = :pid' : '') . "
             ORDER BY q.id DESC
             LIMIT 120",
            $popArg
        );
        $pendingReqs = $allPendingRows;
        $pendingAmt = 0.0;
        foreach ($allPendingRows as $pr) {
            $pendingAmt += (float) ($pr['amount'] ?? 0);
        }

        if ($rid > 0) {
            $reqWhere[] = 'q.reseller_id = :rq_rid';
            $reqParams[':rq_rid'] = $rid;
        }
        if ($q !== '') {
            $reqWhere[] = '(q.request_no LIKE :rq1 OR r.name LIKE :rq2 OR r.code LIKE :rq3 OR q.bank_channel LIKE :rq4 OR q.sender_name LIKE :rq5)';
            $likeRq = '%' . $q . '%';
            $reqParams[':rq1'] = $likeRq;
            $reqParams[':rq2'] = $likeRq;
            $reqParams[':rq3'] = $likeRq;
            $reqParams[':rq4'] = $likeRq;
            $reqParams[':rq5'] = $likeRq;
        }
        $requests = $this->db->query(
            "SELECT q.*, r.code AS reseller_code, r.name AS reseller_name, r.owner_name, r.phone, r.balance AS current_balance
             FROM reseller_topup_requests q
             JOIN resellers r ON r.id = q.reseller_id
             WHERE " . implode(' AND ', $reqWhere) . "
             ORDER BY CASE WHEN q.status = 'pending' THEN 0 ELSE 1 END, q.id DESC
             LIMIT 120",
            $reqParams
        );

        $where = ['1=1'];
        $params = [];
        if ($popScope) {
            $where[] = 't.pop_id = :pid';
            $params[':pid'] = $popScope;
        }
        if ($rid > 0) {
            $where[] = 't.reseller_id = :rid';
            $params[':rid'] = $rid;
        }
        $txType = trim((string) ($filters['tx_type'] ?? 'topup_only'));
        if ($txType === 'topup_only' || $txType === '') {
            $where[] = "t.tx_type IN ('topup', 'adjustment', 'settlement')";
        } elseif ($txType !== 'all') {
            $where[] = 't.tx_type = :tt';
            $params[':tt'] = $txType;
        }
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $where[] = 'substr(t.created_at, 1, 10) >= :df';
            $params[':df'] = $dateFrom;
        }
        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $where[] = 'substr(t.created_at, 1, 10) <= :dt';
            $params[':dt'] = $dateTo;
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(t.tx_no LIKE :q1 OR t.reference_code LIKE :q2 OR r.name LIKE :q3 OR r.code LIKE :q4 OR t.payment_method LIKE :q5 OR t.notes LIKE :q6)';
            $like = '%' . $q . '%';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
            $params[':q5'] = $like;
            $params[':q6'] = $like;
        }

        $ledger = $this->db->query(
            "SELECT t.*, r.code AS reseller_code, r.name AS reseller_name, r.agent_type, r.owner_name,
                    r.phone AS reseller_phone, r.area AS reseller_area,
                    rb.due_date AS bill_due_date, rb.status AS bill_status, rb.paid_amount AS bill_paid_amount
             FROM reseller_transactions t
             JOIN resellers r ON r.id = t.reseller_id
             LEFT JOIN reseller_bills rb ON rb.id = t.reference_id AND t.reference_type = 'reseller_bill'
             WHERE " . implode(' AND ', $where) . "
             ORDER BY t.id DESC
             LIMIT 300",
            $params
        );

        $popWhere = $popScope ? ' AND pop_id = :pid' : '';
        $balAgg = $this->db->queryOne(
            "SELECT COALESCE(SUM(CASE WHEN balance > 0 THEN balance ELSE 0 END), 0) AS total_deposit,
                    SUM(CASE WHEN balance > 0 THEN 1 ELSE 0 END) AS active_balance_agents,
                    COALESCE(SUM(credit_limit), 0) AS total_credit_limit
             FROM resellers WHERE 1=1{$popWhere}",
            $popArg
        ) ?: [];
        $txAgg = $this->db->queryOne(
            "SELECT COALESCE(SUM(CASE WHEN tx_type = 'topup' AND COALESCE(reference_type, '') NOT IN ('reseller_bill', 'reseller_bill_payment') THEN net_amount ELSE 0 END), 0) AS topup_in,
                    SUM(CASE WHEN tx_type = 'topup' AND COALESCE(reference_type, '') NOT IN ('reseller_bill', 'reseller_bill_payment') THEN 1 ELSE 0 END) AS topup_cnt,
                    COALESCE(SUM(CASE WHEN direction = 'credit' AND tx_type IN ('topup', 'adjustment', 'settlement') THEN ABS(net_amount) ELSE 0 END), 0) AS total_saldo_masuk,
                    COALESCE(SUM(CASE WHEN direction = 'debit' THEN ABS(net_amount) ELSE 0 END), 0) AS total_saldo_terpakai,
                    COALESCE(SUM(CASE WHEN tx_type = 'topup' AND reference_type = 'reseller_bill' AND status = 'unpaid' THEN net_amount ELSE 0 END), 0) AS kasbon_unpaid_amt,
                    SUM(CASE WHEN tx_type = 'topup' AND reference_type = 'reseller_bill' AND status = 'unpaid' THEN 1 ELSE 0 END) AS kasbon_unpaid_cnt,
                    SUM(CASE WHEN tx_type IN ('adjustment', 'settlement') THEN 1 ELSE 0 END) AS adj_cnt
             FROM reseller_transactions
             WHERE (status = 'completed' OR (tx_type = 'topup' AND reference_type = 'reseller_bill' AND status = 'unpaid')){$popWhere}",
            $popArg
        ) ?: [];

        $resellers = $this->db->query(
            "SELECT id, code, name, owner_name, phone, area, agent_type, balance, credit_limit, status
             FROM resellers
             WHERE 1=1{$popWhere}
             ORDER BY status ASC, name ASC",
            $popArg
        );
        foreach ($resellers as &$ag) {
            $ag = $this->sanitizeAgent($ag);
        }

        return [
            'kpis' => [
                'total_topup_in'        => round((float) ($txAgg['topup_in'] ?? 0), 2),
                'total_saldo_masuk'     => round((float) ($txAgg['total_saldo_masuk'] ?? 0), 2),
                'total_saldo_terpakai'  => round((float) ($txAgg['total_saldo_terpakai'] ?? 0), 2),
                'topup_count'           => (int) ($txAgg['topup_cnt'] ?? 0),
                'kasbon_unpaid_amount'  => round((float) ($txAgg['kasbon_unpaid_amt'] ?? 0), 2),
                'kasbon_unpaid_count'   => (int) ($txAgg['kasbon_unpaid_cnt'] ?? 0),
                'pending_count'         => count($pendingReqs),
                'pending_amount'        => round($pendingAmt, 2),
                'total_deposit_balance' => round((float) ($balAgg['total_deposit'] ?? 0), 2),
                'active_balance_agents' => (int) ($balAgg['active_balance_agents'] ?? 0),
                'total_credit_limit'    => round((float) ($balAgg['total_credit_limit'] ?? 0), 2),
                'adj_count'             => (int) ($txAgg['adj_cnt'] ?? 0),
            ],
            'pending_requests' => $pendingReqs,
            'requests'         => $requests,
            'ledger'           => $ledger,
            'resellers'        => $resellers,
        ];
    }

    public function deleteManualTx(int $id, array $actor, ?int $popScope = null): array
    {
        $tx = $this->db->queryOne(
            'SELECT t.*, r.name AS reseller_name, r.balance AS reseller_balance, r.pop_id AS r_pop_id FROM reseller_transactions t JOIN resellers r ON r.id = t.reseller_id WHERE t.id = :id',
            [':id' => $id]
        );
        if (!$tx) {
            throw new \RuntimeException('Transaksi mutasi saldo tidak ditemukan.');
        }
        if ($popScope && !empty($tx['r_pop_id']) && (int) $tx['r_pop_id'] !== $popScope) {
            throw new \RuntimeException('Transaksi berada di luar wilayah POP Anda.');
        }
        $txType = (string) ($tx['tx_type'] ?? '');
        $refType = (string) ($tx['reference_type'] ?? '');
        if (in_array($txType, ['voucher_purchase', 'bill_payment', 'bill_settlement', 'kasbon_repay'], true) || $refType === 'reseller_bill_payment') {
            throw new \RuntimeException('Mutasi pembelian voucher / transaksi loket / pelunasan tidak bisa dihapus langsung. Gunakan Void/Batalkan di menu asal (Setoran/Voucher).');
        }

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $linkedBill = null;
            if ($refType === 'reseller_bill' && !empty($tx['reference_id'])) {
                $linkedBill = $this->db->queryOne('SELECT * FROM reseller_bills WHERE id = :bid', [':bid' => (int) $tx['reference_id']]);
                if ($linkedBill && (float) ($linkedBill['paid_amount'] ?? 0) > 0.01) {
                    throw new \RuntimeException('Top-up Kasbon ini sudah memiliki setoran masuk. Batalkan setoran di menu Pelunasan Reseller terlebih dahulu.');
                }
            }

            $netAmt = abs((float) ($tx['net_amount'] ?? 0));
            $curBal = (float) ($tx['reseller_balance'] ?? 0);
            $dir = strtolower((string) ($tx['direction'] ?? 'credit'));
            $newBal = $dir === 'debit'
                ? round($curBal + $netAmt, 2)
                : round($curBal - $netAmt, 2);

            $this->db->update('resellers', [
                'balance'    => $newBal,
                'updated_at' => date('Y-m-d H:i:s'),
            ], 'id = :id', [':id' => (int) $tx['reseller_id']]);

            if ($linkedBill) {
                $this->db->update('reseller_bills', [
                    'status'     => 'void',
                    'updated_at' => date('Y-m-d H:i:s'),
                ], 'id = :bid', [':bid' => (int) $linkedBill['id']]);
            }

            // Reverse cashbook entry if directly posted for this tx_no
            if (!empty($tx['tx_no'])) {
                try {
                    $this->db->execute(
                        'DELETE FROM cashbook_entries WHERE reference_no = :ref',
                        [':ref' => (string) $tx['tx_no']]
                    );
                } catch (\Throwable) {
                    // Ignore if table or reference differs
                }
            }

            $this->db->execute('DELETE FROM reseller_transactions WHERE id = :id', [':id' => $id]);
            $pdo->commit();

            $this->auth->audit(
                (int) ($actor['id'] ?? 0),
                $actor['full_name'] ?? 'Admin',
                'RESELLER_TX_DELETE',
                "Menghapus & membalik mutasi {$tx['tx_no']} milik {$tx['reseller_name']} (Rp " . number_format($netAmt, 0, ',', '.') . ')',
                'reseller_tx',
                $id
            );

            return [
                'deleted_id'  => $id,
                'new_balance' => $newBal,
                'message'     => "Mutasi {$tx['tx_no']} dihapus & saldo {$tx['reseller_name']} dikembalikan ke Rp " . number_format($newBal, 0, ',', '.'),
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function exportTopupHistoryCsv(?int $popScope = null, array $filters = []): string
    {
        $data = $this->getTopupHistoryOverview($popScope, $filters);
        $fh = fopen('php://temp', 'r+');
        fprintf($fh, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($fh, ['No Transaksi', 'Tanggal', 'Kode Mitra', 'Nama Mitra', 'Jenis', 'Arah', 'Nominal Net', 'Saldo Sebelum', 'Saldo Sesudah', 'Metode', 'Referensi', 'Petugas', 'Catatan']);
        foreach ($data['ledger'] as $r) {
            fputcsv($fh, [
                $r['tx_no'],
                $r['created_at'],
                $r['reseller_code'],
                $r['reseller_name'],
                $r['tx_type'],
                $r['direction'],
                $r['net_amount'],
                $r['balance_before'],
                $r['balance_after'],
                $r['payment_method'],
                $r['reference_code'],
                $r['created_by'],
                $r['notes'],
            ]);
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);
        return (string) $csv;
    }
}
