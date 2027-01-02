<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

class VoucherMonitorService
{
    private Database $db;
    private Auth $auth;

    public function __construct(Database $db, Auth $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
    }

    public function getMonitorData(?int $popScope = null, array $filters = []): array
    {
        $now = date('Y-m-d H:i:s');
        $nowTs = time();

        $tab = strtolower(trim((string) ($filters['tab'] ?? 'online')));
        if (!in_array($tab, ['online', 'offline', 'expired', 'disabled', 'unused', 'all'], true)) {
            $tab = 'online';
        }
        $routerFilter = trim((string) ($filters['router_id'] ?? 'all'));
        $batchFilter = trim((string) ($filters['batch'] ?? 'all'));
        $pkgFilter = trim((string) ($filters['package_id'] ?? 'all'));
        $resellerFilter = trim((string) ($filters['reseller'] ?? 'all'));
        $channelFilter = strtolower(trim((string) ($filters['channel'] ?? 'all')));
        $q = strtolower(trim((string) ($filters['q'] ?? '')));

        $where = ['1=1'];
        $params = [];
        if ($popScope) {
            $where[] = '(COALESCE(r.pop_id, res.pop_id, 1) = :pid)';
            $params[':pid'] = $popScope;
        }

        $vouchers = $this->db->query(
            "SELECT v.*,
                    p.name AS package_name, p.speed_down_mbps, p.speed_up_mbps, p.rate_limit_str AS pkg_rate_limit,
                    r.name AS router_name, r.host AS router_host, r.pop_id AS router_pop_id,
                    res.pop_id AS reseller_pop_id, res.area AS reseller_area, pop.code AS pop_code
             FROM vouchers v
             LEFT JOIN packages p ON p.id = v.package_id
             LEFT JOIN routers r ON r.id = v.router_id
             LEFT JOIN resellers res ON res.id = v.reseller_id
             LEFT JOIN pops pop ON pop.id = COALESCE(r.pop_id, res.pop_id, 1)
             WHERE " . implode(' AND ', $where) . "
             ORDER BY v.id DESC
             LIMIT 2500",
            $params
        );

        // Load aggregated radacct statistics keyed by lowercase username (covering all vouchers)
        $acctRows = $this->db->query(
            "SELECT radacctid, username, nasipaddress, acctstarttime, acctupdatetime, acctstoptime,
                    acctsessiontime, acctinputoctets, acctoutputoctets, callingstationid, framedipaddress, acctterminatecause
             FROM radacct
             ORDER BY CASE WHEN acctstoptime IS NULL THEN 0 ELSE 1 END, radacctid DESC"
        );
        $acctMap = [];
        foreach ($acctRows as $ar) {
            $uKey = strtolower(trim((string) ($ar['username'] ?? '')));
            if ($uKey === '') {
                continue;
            }
            if (!isset($acctMap[$uKey])) {
                $acctMap[$uKey] = [
                    'open_sessions'    => 0,
                    'total_sessions'   => 0,
                    'latest'           => $ar,
                    'latest_open'      => null,
                    'total_in_bytes'   => 0,
                    'total_out_bytes'  => 0,
                    'total_sess_secs'  => 0,
                ];
            }
            $acctMap[$uKey]['total_sessions']++;
            $acctMap[$uKey]['total_in_bytes'] += (int) ($ar['acctinputoctets'] ?? 0);
            $acctMap[$uKey]['total_out_bytes'] += (int) ($ar['acctoutputoctets'] ?? 0);
            $acctMap[$uKey]['total_sess_secs'] += (int) ($ar['acctsessiontime'] ?? 0);
            if ($ar['acctstoptime'] === null || $ar['acctstoptime'] === '') {
                $acctMap[$uKey]['open_sessions']++;
                if ($acctMap[$uKey]['latest_open'] === null) {
                    $acctMap[$uKey]['latest_open'] = $ar;
                }
            }
        }

        $routerSet = [];
        $batchSet = [];
        $packageSet = [];
        $resellerSet = [];

        $counts = [
            'online'   => 0,
            'offline'  => 0,
            'expired'  => 0,
            'disabled' => 0,
            'unused'   => 0,
            'all'      => 0,
        ];
        $scopedCounts = $counts;
        $channelCounts = [
            'all'        => 0,
            'konsinyasi' => 0,
            'reseller'   => 0,
            'office'     => 0,
        ];
        $expiredStats = [
            'total_expired'          => 0,
            'total_duration_seconds' => 0,
            'total_rx_bytes'         => 0,
            'total_tx_bytes'         => 0,
            'total_bytes'            => 0,
            'total_revenue'          => 0.0,
        ];
        $summary = [
            'online_count'           => 0,
            'online_live_radius'     => 0,
            'offline_count'          => 0,
            'expired_count'          => 0,
            'disabled_count'         => 0,
            'unused_count'           => 0,
            'total_count'            => 0,
            'total_rx_bytes'         => 0,
            'total_tx_bytes'         => 0,
            'stale_expired_sessions' => 0,
        ];
        $scopedSummary = $summary;

        $items = [];
        foreach ($vouchers as $v) {
            if (!empty($v['router_id'])) {
                $routerSet[(int) $v['router_id']] = (string) ($v['router_name'] ?: ('NAS #' . $v['router_id']));
            }
            if (!empty($v['batch_code'])) {
                $batchSet[(string) $v['batch_code']] = true;
            }
            if (!empty($v['package_id'])) {
                $packageSet[(int) $v['package_id']] = (string) ($v['package_name'] ?: $v['profile_name']);
            }
            if (!empty($v['reseller_name'])) {
                $resellerSet[(string) $v['reseller_name']] = true;
            }

            $uKey = strtolower(trim((string) ($v['code'] ?? '')));
            $acct = $acctMap[$uKey] ?? null;
            $openAcct = $acct ? ($acct['latest_open'] ?? null) : null;
            $lastAcct = $acct ? ($acct['latest'] ?? null) : null;

            $isUnlimited = !empty($v['is_unlimited']) || strtolower((string) ($v['session_duration'] ?? '')) === 'unlimited';
            $expAt = !empty($v['expires_at']) ? (string) $v['expires_at'] : '';
            $expTs = $expAt !== '' ? (strtotime($expAt) ?: 0) : 0;
            $isExpired = (!$isUnlimited && $expTs > 0 && $expTs <= $nowTs);
            $hasLiveAcct = ($acct && $acct['open_sessions'] > 0);
            $rawSt = (string) ($v['status'] ?? 'unused');

            if (in_array($rawSt, ['disabled', 'blocked'], true)) {
                $liveState = 'disabled';
            } elseif (($isExpired && $rawSt !== 'unused') || $rawSt === 'expired') {
                $liveState = 'expired';
            } elseif ($hasLiveAcct || ($rawSt === 'active' && !$isExpired)) {
                $liveState = 'online';
            } elseif ($rawSt === 'used' || !empty($v['used_at']) || ($acct && $acct['total_sessions'] > 0)) {
                $liveState = 'offline';
            } else {
                $liveState = 'unused';
            }

            $pm = strtolower(trim((string) ($v['reseller_pay_method'] ?? '')));
            $resNameTrim = trim((string) ($v['reseller_name'] ?? ''));
            $isVirtualPortal = empty($v['reseller_id']) && ($resNameTrim === '' || stripos($resNameTrim, 'Portal Mandiri') !== false || stripos($resNameTrim, 'Retail') !== false);
            if ($pm === 'konsinyasi') {
                $channelGroup = 'konsinyasi';
            } elseif (!$isVirtualPortal && $resNameTrim !== '') {
                $channelGroup = 'reseller';
            } else {
                $channelGroup = 'office';
            }
            $matchesChannel = ($channelFilter === 'all' || $channelGroup === $channelFilter);

            // Global KPI tally (respecting POP scope)
            $summary['total_count']++;
            $rxBytes = $acct ? (int) $acct['total_in_bytes'] : 0;
            $txBytes = $acct ? (int) $acct['total_out_bytes'] : 0;
            $summary['total_rx_bytes'] += $rxBytes;
            $summary['total_tx_bytes'] += $txBytes;
            if ($matchesChannel) {
                $scopedSummary['total_count']++;
                $scopedSummary['total_rx_bytes'] += $rxBytes;
                $scopedSummary['total_tx_bytes'] += $txBytes;
            }
            if ($liveState === 'online') {
                $summary['online_count']++;
                if ($hasLiveAcct) $summary['online_live_radius']++;
                if ($matchesChannel) {
                    $scopedSummary['online_count']++;
                    if ($hasLiveAcct) $scopedSummary['online_live_radius']++;
                }
            } elseif ($liveState === 'offline') {
                $summary['offline_count']++;
                if ($matchesChannel) $scopedSummary['offline_count']++;
            } elseif ($liveState === 'expired') {
                $summary['expired_count']++;
                if ($hasLiveAcct) $summary['stale_expired_sessions']++;
                if ($matchesChannel) {
                    $scopedSummary['expired_count']++;
                    if ($hasLiveAcct) $scopedSummary['stale_expired_sessions']++;
                }
            } elseif ($liveState === 'disabled') {
                $summary['disabled_count']++;
                if ($matchesChannel) $scopedSummary['disabled_count']++;
            } else {
                $summary['unused_count']++;
                if ($matchesChannel) $scopedSummary['unused_count']++;
            }

            // Apply dropdown filters
            if ($routerFilter !== 'all' && (int) ($v['router_id'] ?? 0) !== (int) $routerFilter) {
                continue;
            }
            if ($batchFilter !== 'all' && (string) ($v['batch_code'] ?? '') !== $batchFilter) {
                continue;
            }
            if ($pkgFilter !== 'all' && (int) ($v['package_id'] ?? 0) !== (int) $pkgFilter) {
                continue;
            }
            if ($resellerFilter !== 'all') {
                if ($resellerFilter === '__direct__') {
                    if (trim((string) ($v['reseller_name'] ?? '')) !== '') {
                        continue;
                    }
                } elseif (strcasecmp((string) ($v['reseller_name'] ?? ''), $resellerFilter) !== 0) {
                    continue;
                }
            }
            $activeMac = (string) ($openAcct['callingstationid'] ?? ($lastAcct['callingstationid'] ?? ($v['used_by_mac'] ?? '')));
            $activeIp = (string) ($openAcct['framedipaddress'] ?? ($lastAcct['framedipaddress'] ?? ''));
            $activeNas = (string) ($openAcct['nasipaddress'] ?? ($lastAcct['nasipaddress'] ?? ($v['router_host'] ?? '')));
            if ($q !== '') {
                $hay = strtolower(implode(' ', [
                    $v['code'] ?? '',
                    $v['batch_code'] ?? '',
                    $v['reseller_name'] ?? '',
                    $v['package_name'] ?? '',
                    $v['profile_name'] ?? '',
                    $v['comment'] ?? '',
                    $activeMac,
                    $activeIp,
                    $activeNas,
                ]));
                if (!str_contains($hay, $q)) {
                    continue;
                }
            }

            $counts['all']++;
            if (isset($counts[$liveState])) {
                $counts[$liveState]++;
            }
            if ($matchesChannel) {
                $scopedCounts['all']++;
                if (isset($scopedCounts[$liveState])) {
                    $scopedCounts[$liveState]++;
                }
            }

            if ($tab !== 'all' && $liveState !== $tab) {
                continue;
            }

            $channelCounts['all']++;
            $channelCounts[$channelGroup]++;
            if (!$matchesChannel) {
                continue;
            }

            $sessSecs = $acct ? (int) $acct['total_sess_secs'] : 0;
            if ($liveState === 'expired') {
                $expiredStats['total_expired']++;
                $expiredStats['total_duration_seconds'] += $sessSecs;
                $expiredStats['total_rx_bytes'] += $rxBytes;
                $expiredStats['total_tx_bytes'] += $txBytes;
                $expiredStats['total_bytes'] += ($rxBytes + $txBytes);
                $expiredStats['total_revenue'] += (float) ($v['price'] ?? 0);
            }

            $remSeconds = $isUnlimited ? null : ($expTs > 0 ? max(0, $expTs - $nowTs) : (max(1, (int) ($v['validity_hours'] ?? 24)) * 3600));
            $quotaMb = (int) ($v['quota_mb'] ?? 0);
            $usedBytes = $rxBytes + $txBytes;
            $quotaUsedPct = $quotaMb > 0 ? min(100, round(($usedBytes / ($quotaMb * 1048576)) * 100, 1)) : 0.0;

            $v['channel_group'] = $channelGroup;
            $v['live_state'] = $liveState;
            $v['is_live_session'] = $hasLiveAcct;
            $v['open_sessions'] = $acct ? (int) $acct['open_sessions'] : 0;
            $v['total_sessions'] = $acct ? (int) $acct['total_sessions'] : 0;
            $v['active_mac'] = $activeMac;
            $v['active_ip'] = $activeIp;
            $v['active_nas'] = $activeNas;
            $v['rx_bytes'] = $rxBytes;
            $v['tx_bytes'] = $txBytes;
            $v['used_bytes'] = $usedBytes;
            $v['sess_seconds'] = $sessSecs;
            $v['quota_used_pct'] = $quotaUsedPct;
            $v['session_start_at'] = (string) ($openAcct['acctstarttime'] ?? ($lastAcct['acctstarttime'] ?? ($v['used_at'] ?? '')));
            $v['last_stop_at'] = (string) ($lastAcct['acctstoptime'] ?? ($v['last_seen_at'] ?? ''));
            $v['terminate_cause'] = (string) ($lastAcct['acctterminatecause'] ?? '');
            $v['remaining_seconds'] = $remSeconds;
            $effRate = trim((string) ($v['rate_limit_str'] ?: ($v['pkg_rate_limit'] ?: '')));
            if ($effRate === '' && (!empty($v['speed_up_mbps']) || !empty($v['speed_down_mbps']))) {
                $effRate = BandwidthHelper::buildRateLimitString($v);
            }
            $v['eff_rate_limit'] = $effRate !== '' ? $effRate : 'Default Profil';

            $items[] = $v;
        }

        // Order items thoughtfully: live sessions first for 'online', most recently seen first for 'offline'
        usort($items, static function (array $a, array $b) use ($tab): int {
            if ($tab === 'online') {
                return ($b['is_live_session'] <=> $a['is_live_session'])
                    ?: strcmp((string) ($b['session_start_at'] ?? ''), (string) ($a['session_start_at'] ?? ''))
                    ?: ($b['id'] <=> $a['id']);
            }
            if ($tab === 'offline') {
                return strcmp((string) ($b['last_stop_at'] ?? $b['used_at'] ?? ''), (string) ($a['last_stop_at'] ?? $a['used_at'] ?? ''))
                    ?: ($b['id'] <=> $a['id']);
            }
            return ($b['id'] <=> $a['id']);
        });

        $smartAlerts = [];
        if ($summary['stale_expired_sessions'] > 0) {
            $smartAlerts[] = [
                'level'  => 'danger',
                'action' => 'cleanup_expired',
                'title'  => $summary['stale_expired_sessions'] . ' Voucher Kadaluarsa Masih Memiliki Sesi Online Menggantung',
                'detail' => 'Klik bersihkan untuk mengirim CoA Disconnect & menutup sesi RADIUS voucher yang telah melewati batas waktu.',
                'cta'    => '🧹 Putus & Bersihkan Kadaluarsa',
            ];
        }
        if ($summary['disabled_count'] > 0) {
            $smartAlerts[] = [
                'level'  => 'warning',
                'action' => 'tab_disabled',
                'title'  => $summary['disabled_count'] . ' Voucher Sedang Diblokir (Suspend)',
                'detail' => 'Voucher berstatus ditolak oleh EXRadius (Auth-Type := Reject) dan dapat dibuka kembali kapan saja.',
                'cta'    => 'Lihat Diblokir →',
            ];
        }

        $routersList = [];
        foreach ($routerSet as $rid => $rname) {
            $routersList[] = ['id' => $rid, 'name' => $rname];
        }
        $packagesList = [];
        foreach ($packageSet as $pid => $pname) {
            $packagesList[] = ['id' => $pid, 'name' => $pname];
        }
        $batchesList = array_keys($batchSet);
        rsort($batchesList);
        $resellersList = array_keys($resellerSet);
        sort($resellersList);

        $expiredStats['total_revenue'] = round($expiredStats['total_revenue'], 2);

        $hotspotPackages = $this->db->query(
            "SELECT id, name, code, price, validity_days, validity_unit, session_duration, rate_limit_str, shared_users, mikrotik_profile, reseller_margin, COALESCE(is_unlimited_free, 0) AS is_unlimited_free, COALESCE(is_free_customer_profile, 0) AS is_free_customer_profile
             FROM packages
             WHERE is_active = 1 AND category = 'hotspot' AND COALESCE(is_unlimited_free, 0) = 0 AND COALESCE(is_free_customer_profile, 0) = 0
             ORDER BY price ASC, id ASC"
        );
        $resellerAgents = $this->db->query(
            "SELECT id, code, name, balance, credit_limit, voucher_discount_pct, voucher_payment_scheme, allowed_package_ids
             FROM resellers
             WHERE status = 'active' AND agent_type IN ('both', 'voucher')"
            . ($popScope ? ' AND pop_id = :pid' : '')
            . ' ORDER BY name ASC',
            $popScope ? [':pid' => $popScope] : []
        );
        foreach ($resellerAgents as &$ra) {
            $ra['voucher_payment_scheme'] = (($ra['voucher_payment_scheme'] ?? 'flexible') === 'konsinyasi') ? 'konsinyasi' : 'flexible';
            $decPkgs = is_array($ra['allowed_package_ids'] ?? null)
                ? $ra['allowed_package_ids']
                : (json_decode((string) ($ra['allowed_package_ids'] ?? ''), true) ?: []);
            $ra['allowed_package_ids'] = array_values(array_unique(array_filter(array_map('intval', is_array($decPkgs) ? $decPkgs : []), static fn ($id) => $id > 0)));
        }
        unset($ra);

        return [
            'now'                 => $now,
            'tab'                 => $tab,
            'global_online_count' => $summary['online_count'],
            'summary'             => $channelFilter !== 'all' ? $scopedSummary : $summary,
            'counts'              => $channelFilter !== 'all' ? $scopedCounts : $counts,
            'channel_counts'      => $channelCounts,
            'expired_stats'       => $expiredStats,
            'items'               => array_slice($items, 0, 1000),
            'total_items'         => count($items),
            'smart_alerts'        => $smartAlerts,
            'routers'             => $routersList,
            'batches'             => array_slice($batchesList, 0, 80),
            'packages'            => $packagesList,
            'resellers'           => $resellersList,
            'hotspot_packages'    => $hotspotPackages,
            'reseller_agents'     => $resellerAgents,
        ];
    }

    private function loadVoucherOrFail(int $id): array
    {
        $v = $this->db->queryOne(
            'SELECT v.*, r.host AS router_host, r.api_port AS router_api_port, r.username AS router_api_user, r.password AS router_api_pass
             FROM vouchers v LEFT JOIN routers r ON r.id = v.router_id WHERE v.id = :id',
            [':id' => $id]
        );
        if (!$v) {
            throw new \RuntimeException('Voucher tidak ditemukan.');
        }
        return $v;
    }

    private function closeOpenRadiusSessions(string $code, string $reason = 'Admin-Reset', string $now = '', bool $sendCoa = true): array
    {
        $now = $now ?: date('Y-m-d H:i:s');
        $coaNote = null;
        if ($sendCoa && $code !== '') {
            try {
                $radSvc = new RadiusService($this->db);
                $dRes = $radSvc->disconnectSession(0, $code, ['id' => 1, 'full_name' => 'Voucher Monitor']);
                $coaNote = $dRes['note'] ?? null;
            } catch (\Throwable $e) {
                $coaNote = $e->getMessage();
            }
        }
        $openRows = $this->db->query(
            'SELECT radacctid, acctstarttime FROM radacct WHERE LOWER(username) = LOWER(:u) AND acctstoptime IS NULL',
            [':u' => $code]
        );
        foreach ($openRows as $or) {
            $startTs = !empty($or['acctstarttime']) ? (strtotime((string) $or['acctstarttime']) ?: time()) : time();
            $sessSecs = max(0, time() - $startTs);
            $this->db->update('radacct', [
                'acctstoptime'       => $now,
                'acctupdatetime'     => $now,
                'acctsessiontime'    => $sessSecs,
                'acctterminatecause' => $reason,
            ], 'radacctid = :id', [':id' => (int) $or['radacctid']]);
        }
        return ['closed_sessions' => count($openRows), 'coa' => $coaNote];
    }

    private function syncVoucherRadiusState(string $code, string $targetState, array $v = []): void
    {
        $u = trim($code);
        if ($u === '') return;

        if (in_array($targetState, ['expired', 'disabled'], true)) {
            $this->db->execute("DELETE FROM radcheck WHERE LOWER(username) = LOWER(:u) AND attribute = 'Auth-Type'", [':u' => $u]);
            $this->db->insert('radcheck', ['username' => $u, 'attribute' => 'Auth-Type', 'op' => ':=', 'value' => 'Reject']);
            return;
        }

        $this->db->execute("DELETE FROM radcheck WHERE LOWER(username) = LOWER(:u) AND attribute = 'Auth-Type'", [':u' => $u]);
        $pw = trim((string) ($v['password'] ?? '')) ?: $u;
        $pwRow = $this->db->queryOne("SELECT id FROM radcheck WHERE LOWER(username) = LOWER(:u) AND attribute = 'Cleartext-Password' LIMIT 1", [':u' => $u]);
        if ($pwRow) {
            $this->db->update('radcheck', ['value' => $pw], 'id = :id', [':id' => (int) $pwRow['id']]);
        } else {
            $this->db->insert('radcheck', ['username' => $u, 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => $pw]);
        }
        $grp = trim((string) ($v['profile_name'] ?? '')) ?: 'PROF-HS-24H';
        $this->db->execute('DELETE FROM radusergroup WHERE LOWER(username) = LOWER(:u)', [':u' => $u]);
        $this->db->insert('radusergroup', ['username' => $u, 'groupname' => $grp, 'priority' => 1]);
    }

    public function kickVoucher(int $voucherId, array $actor, string $reason = 'Admin-Kick'): array
    {
        $v = $this->loadVoucherOrFail($voucherId);
        if ($v['status'] === 'unused') {
            throw new \RuntimeException("Voucher {$v['code']} belum pernah dipakai (status Siap Jual).");
        }
        $now = date('Y-m-d H:i:s');
        $res = $this->closeOpenRadiusSessions((string) $v['code'], $reason, $now);

        $upd = ['last_seen_at' => $now];
        if ($v['status'] === 'active') {
            $upd['status'] = 'used';
        }
        $this->db->update('vouchers', $upd, 'id = :id', [':id' => $voucherId]);

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'VOUCHER_KICK',
            "Putus sesi (Kick) voucher {$v['code']} ({$res['closed_sessions']} sesi RADIUS ditutup)",
            'voucher',
            $voucherId
        );

        return ['id' => $voucherId, 'code' => $v['code'], 'closed_sessions' => $res['closed_sessions']];
    }

    /**
     * Sync voucher to FreeRADIUS SQL & poll live Hotspot session on real MikroTik RouterOS API.
     * Never fabricates dummy MAC/IP/radacct sessions.
     */
    public function simulateConnectVoucher(int $voucherId, array $actor): array
    {
        $v = $this->loadVoucherOrFail($voucherId);
        if ($v['status'] === 'disabled') {
            throw new \RuntimeException("Voucher {$v['code']} sedang diblokir. Buka blokir terlebih dahulu.");
        }
        $now = date('Y-m-d H:i:s');
        $this->syncVoucherRadiusState((string) $v['code'], 'unused', $v);

        $liveOnline = false;
        $ip = '';
        $mac = (string) ($v['used_by_mac'] ?? '');
        $routerNote = 'Kredensial EXRadius disinkronkan';

        $host = trim((string) ($v['router_host'] ?? ''));
        $port = (int) ($v['router_api_port'] ?? 8728) ?: 8728;
        $apiUser = trim((string) ($v['router_api_user'] ?? ''));
        $apiPass = (string) ($v['router_api_pass'] ?? '');

        if ($host !== '' && $apiUser !== '' && $apiPass !== '') {
            $api = new RouterOsApiClient();
            if ($api->connect($host, $port, $apiUser, $apiPass, 2.2)) {
                $hs = $api->talk('/ip/hotspot/active/print', ['?user=' . (string) $v['code']]);
                $api->disconnect();
                $row = $hs['rows'][0] ?? null;
                if ($row) {
                    $liveOnline = true;
                    $ip = (string) ($row['address'] ?? '');
                    $mac = (string) ($row['mac-address'] ?? ($row['caller-id'] ?? $mac));
                    $routerNote = "Sesi aktif ditemukan di MikroTik ({$ip})";
                    $openExists = $this->db->queryOne('SELECT radacctid FROM radacct WHERE LOWER(username) = LOWER(:u) AND acctstoptime IS NULL LIMIT 1', [':u' => $v['code']]);
                    if (!$openExists) {
                        $this->db->insert('radacct', [
                            'acctsessionid'    => 'HS-' . ($row['.id'] ?? strtoupper(bin2hex(random_bytes(4)))),
                            'acctuniqueid'     => bin2hex(random_bytes(8)),
                            'username'         => (string) $v['code'],
                            'realm'            => 'hotspot',
                            'nasipaddress'     => $host,
                            'nasportid'        => 'hotspot1',
                            'nasporttype'      => 'Wireless-802.11',
                            'acctstarttime'    => $now,
                            'acctupdatetime'   => $now,
                            'acctstoptime'     => null,
                            'acctsessiontime'  => 1,
                            'acctauthentic'    => 'RADIUS',
                            'acctinputoctets'  => 0,
                            'acctoutputoctets' => 0,
                            'callingstationid' => $mac,
                            'framedprotocol'   => 'Hotspot',
                            'framedipaddress'  => $ip,
                        ]);
                    }
                    $this->db->update('vouchers', [
                        'status'       => 'active',
                        'used_by_mac'  => $mac,
                        'used_at'      => $v['used_at'] ?: $now,
                        'last_seen_at' => $now,
                    ], 'id = :id', [':id' => $voucherId]);
                } else {
                    $routerNote = 'Kredensial EXRadius siap; user belum login di Hotspot MikroTik';
                }
            } else {
                $routerNote = 'EXRadius siap; RouterOS API tidak terjangkau (' . $api->getLastError() . ')';
            }
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'VOUCHER_RADIUS_SYNC',
            "Sync voucher {$v['code']} ke EXRadius ({$routerNote})",
            'voucher',
            $voucherId
        );

        return ['id' => $voucherId, 'code' => $v['code'], 'online' => $liveOnline, 'ip' => $ip, 'mac' => $mac, 'note' => $routerNote];
    }

    public function blockVoucher(int $voucherId, string $reason, array $actor): array
    {
        $v = $this->loadVoucherOrFail($voucherId);
        if ($v['status'] === 'disabled') {
            throw new \RuntimeException("Voucher {$v['code']} sudah dalam status Diblokir.");
        }
        $cleanReason = mb_substr(trim($reason) ?: 'Diblokir oleh Admin', 0, 200);
        $now = date('Y-m-d H:i:s');

        $this->closeOpenRadiusSessions((string) $v['code'], 'Admin-Block', $now);
        $this->syncVoucherRadiusState((string) $v['code'], 'disabled', $v);
        $this->db->update('vouchers', [
            'status'          => 'disabled',
            'disabled_reason' => $cleanReason,
            'last_seen_at'    => $now,
        ], 'id = :id', [':id' => $voucherId]);

        $v['status'] = 'disabled';

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'VOUCHER_BLOCK',
            "Memblokir voucher {$v['code']} — Alasan: {$cleanReason}",
            'voucher',
            $voucherId
        );

        return ['id' => $voucherId, 'code' => $v['code'], 'status' => 'disabled'];
    }

    public function unblockVoucher(int $voucherId, array $actor): array
    {
        $v = $this->loadVoucherOrFail($voucherId);
        if ($v['status'] !== 'disabled') {
            throw new \RuntimeException("Voucher {$v['code']} tidak sedang diblokir.");
        }
        $hasUsedBefore = !empty($v['used_at']);
        $isUnl = !empty($v['is_unlimited']) || strtolower((string) ($v['session_duration'] ?? '')) === 'unlimited';
        $isExpired = !$isUnl && !empty($v['expires_at']) && (strtotime((string) $v['expires_at']) ?: 0) <= time();
        $nextStatus = $isExpired ? 'expired' : ($hasUsedBefore ? 'used' : 'unused');

        $this->db->update('vouchers', [
            'status'          => $nextStatus,
            'disabled_reason' => null,
        ], 'id = :id', [':id' => $voucherId]);

        $v['status'] = $nextStatus;
        $this->syncVoucherRadiusState((string) $v['code'], $nextStatus, $v);

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'VOUCHER_UNBLOCK',
            "Membuka blokir voucher {$v['code']} (status -> {$nextStatus})",
            'voucher',
            $voucherId
        );

        return ['id' => $voucherId, 'code' => $v['code'], 'status' => $nextStatus];
    }

    public function resetMacBinding(int $voucherId, array $actor): array
    {
        $v = $this->loadVoucherOrFail($voucherId);
        $this->db->update('vouchers', ['used_by_mac' => null], 'id = :id', [':id' => $voucherId]);
        $this->db->execute("DELETE FROM radcheck WHERE username = :u AND attribute = 'Calling-Station-Id'", [':u' => $v['code']]);

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'VOUCHER_MAC_RESET',
            "Reset MAC Address binding untuk voucher {$v['code']} (MAC lama: " . ($v['used_by_mac'] ?: '-') . ')',
            'voucher',
            $voucherId
        );

        return ['id' => $voucherId, 'code' => $v['code']];
    }

    public function extendVoucher(int $voucherId, array $in, array $actor): array
    {
        $v = $this->loadVoucherOrFail($voucherId);
        $pkgId = (int) ($in['package_id'] ?? 0);
        if ($pkgId > 0) {
            return $this->renewVoucherWithPackage($v, $pkgId, $in, $actor);
        }

        $addHours = max(0, (int) ($in['add_hours'] ?? 0));
        $addQuotaMb = max(0, (int) ($in['add_quota_mb'] ?? 0));
        $rateLimit = trim((string) ($in['rate_limit_str'] ?? ''));
        $resetMac = !empty($in['reset_mac']);

        if ($addHours <= 0 && $addQuotaMb <= 0 && $rateLimit === '' && !$resetMac) {
            throw new \RuntimeException('Masukkan penambahan waktu, kuota, limit speed, atau opsi Reset MAC.');
        }
        if ($rateLimit !== '') {
            $parsedRate = BandwidthHelper::parseRateLimitPair($rateLimit);
            if (!$parsedRate) {
                throw new \RuntimeException("Format Limit Speed '{$rateLimit}' tidak valid. Contoh: 5M/10M atau 512k/1M.");
            }
            $rateLimit = $parsedRate['normalized'];
        }

        $upd = [];
        if ($addHours > 0) {
            $newHours = max(1, (int) ($v['validity_hours'] ?? 0) + $addHours);
            $newSec = max(3600, (int) ($v['validity_seconds'] ?? ((int) ($v['validity_hours'] ?? 24) * 3600)) + ($addHours * 3600));
            $upd['validity_hours'] = $newHours;
            $upd['validity_seconds'] = $newSec;
            if (!empty($v['expires_at'])) {
                $baseTs = max(time(), strtotime((string) $v['expires_at']) ?: time());
                $upd['expires_at'] = date('Y-m-d H:i:s', $baseTs + ($addHours * 3600));
            }
            if ($v['status'] === 'expired') {
                $upd['status'] = !empty($v['used_at']) ? 'used' : 'unused';
            }
        }
        if ($addQuotaMb > 0) {
            $upd['quota_mb'] = max(0, (int) ($v['quota_mb'] ?? 0)) + $addQuotaMb;
        }
        if ($rateLimit !== '') {
            $upd['rate_limit_str'] = mb_substr($rateLimit, 0, 60);
        }
        if ($resetMac) {
            $upd['used_by_mac'] = null;
            $this->db->execute("DELETE FROM radcheck WHERE username = :u AND attribute = 'Calling-Station-Id'", [':u' => $v['code']]);
        }

        if (!empty($upd)) {
            $this->db->update('vouchers', $upd, 'id = :id', [':id' => $voucherId]);
        }

        $fresh = $this->loadVoucherOrFail($voucherId);
        $this->syncVoucherRadiusState((string) $v['code'], (string) ($fresh['status'] ?? 'active'), $fresh);

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'VOUCHER_EXTEND',
            "Update voucher {$v['code']}: +{$addHours} jam, +{$addQuotaMb} MB" . ($rateLimit ? ", Speed {$rateLimit}" : '') . ($resetMac ? ', Reset MAC' : ''),
            'voucher',
            $voucherId
        );

        return ['id' => $voucherId, 'code' => $v['code'], 'expires_at' => $fresh['expires_at'] ?? null];
    }

    private function renewVoucherWithPackage(array $v, int $pkgId, array $in, array $actor): array
    {
        $voucherId = (int) $v['id'];
        $pkg = $this->db->queryOne('SELECT * FROM packages WHERE id = :id', [':id' => $pkgId]);
        if (!$pkg) {
            throw new \RuntimeException('Profil paket hotspot yang dipilih tidak ditemukan.');
        }

        $isUnlPkg = !empty($pkg['is_unlimited_free']) || !empty($pkg['is_free_customer_profile']);
        $valNum = max(1, (int) ($pkg['validity_days'] ?? 1));
        $defHrs = (($pkg['validity_unit'] ?? 'days') === 'hours') ? $valNum : ($valNum * 24);
        $sessDur = (string) ($pkg['session_duration'] ?? '');
        $valSec = $sessDur !== ''
            ? (BandwidthHelper::parseMikrotikDurationToSeconds($sessDur) ?: ($defHrs * 3600))
            : ($defHrs * 3600);
        $valHours = $isUnlPkg ? 0 : max(1, (int) ceil($valSec / 3600));

        $hasCustomPrice = isset($in['custom_price']) && trim((string) $in['custom_price']) !== '';
        $normalPrice = max(0.0, (float) ($pkg['price'] ?? 0));
        $effPrice = $isUnlPkg ? 0.0 : ($hasCustomPrice ? max(0.0, round((float) $in['custom_price'], 2)) : $normalPrice);

        $rawPass = trim((string) ($in['new_password'] ?? ''));
        if ($rawPass !== '' && (strlen($rawPass) < 3 || strlen($rawPass) > 40)) {
            throw new \InvalidArgumentException('Password baru harus 3–40 karakter atau kosongkan untuk tetap sama.');
        }
        $effPass = $rawPass !== '' ? $rawPass : (string) $v['password'];
        $buyerName = array_key_exists('buyer_name', $in)
            ? mb_substr(trim((string) $in['buyer_name']), 0, 100)
            : (string) ($v['buyer_name'] ?? '');

        $resellerId = !empty($in['reseller_id']) ? (int) $in['reseller_id'] : null;
        $agent = null;
        $commPct = 0.0;
        $commAmt = 0.0;
        $netModal = $effPrice;
        $payMethod = strtolower(trim((string) ($in['pay_method'] ?? ($resellerId ? 'saldo' : 'kantor_cash'))));

        if ($resellerId) {
            $agent = $this->db->queryOne('SELECT * FROM resellers WHERE id = :id', [':id' => $resellerId]);
            if (!$agent || $agent['status'] !== 'active') {
                throw new \RuntimeException('Mitra Reseller tidak ditemukan atau sedang nonaktif.');
            }
            if (!in_array($agent['agent_type'], ['both', 'voucher'], true)) {
                throw new \RuntimeException("Mitra {$agent['name']} tidak memiliki hak akses voucher.");
            }
            $allowedRaw = json_decode((string) ($agent['allowed_package_ids'] ?? ''), true);
            if (is_array($allowedRaw) && !empty($allowedRaw) && !in_array($pkgId, array_map('intval', $allowedRaw), true)) {
                throw new \RuntimeException("Mitra {$agent['name']} tidak memiliki hak akses untuk paket '{$pkg['name']}'.");
            }
            if (!in_array($payMethod, ['saldo', 'tunai', 'kasbon', 'konsinyasi'], true)) {
                $payMethod = 'saldo';
            }
            if (($agent['voucher_payment_scheme'] ?? 'flexible') === 'konsinyasi' && $payMethod !== 'konsinyasi') {
                throw new \RuntimeException("Mitra {$agent['name']} menggunakan skema Wajib Konsinyasi.");
            }

            if ($hasCustomPrice) {
                $commPct = 0.0;
                $commAmt = 0.0;
                $netModal = $effPrice;
            } else {
                $pkgMargin = max(0.0, min($effPrice, (float) ($pkg['reseller_margin'] ?? 0)));
                if ($pkgMargin > 0 && $effPrice > 0) {
                    $commAmt = round($pkgMargin, 2);
                    $commPct = round(($commAmt / $effPrice) * 100, 2);
                } else {
                    $commPct = max(0.0, min(60.0, (float) ($agent['voucher_discount_pct'] ?? 0)));
                    $commAmt = round($effPrice * ($commPct / 100), 2);
                }
                $netModal = max(0.0, round($effPrice - $commAmt, 2));
            }

            if ($payMethod === 'saldo' && $netModal > 0) {
                $avail = round(((float) $agent['balance']) + ((float) $agent['credit_limit']), 2);
                if ($netModal > $avail + 0.01) {
                    throw new \RuntimeException('Saldo + limit kasbon mitra tidak cukup (dibutuhkan Rp ' . number_format($netModal, 0, ',', '.') . ', tersedia Rp ' . number_format($avail, 0, ',', '.') . ').');
                }
            }
        } else {
            if (!in_array($payMethod, ['kantor_cash', 'kantor_transfer', 'kantor_qris', 'kasbon_kantor'], true)) {
                $payMethod = 'kantor_cash';
            }
        }

        $now = date('Y-m-d H:i:s');
        $rnwBatch = 'RNW-' . date('Ymd-His') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 3));
        $actorName = (string) ($actor['full_name'] ?? 'Admin');

        $pdo = $this->db->pdo();
        $started = !$pdo->inTransaction();
        if ($started) {
            $pdo->beginTransaction();
        }
        try {
            // 1. Archive previous completed cashbook-eligible cycle if any so history & cashbook stay 100% accurate
            $oldPrice = round((float) ($v['price'] ?? 0), 2);
            $oldPm = strtolower(trim((string) ($v['reseller_pay_method'] ?? '')));
            $oldIsTunai = $oldPm === 'tunai';
            $oldIsOffice = empty($v['reseller_name']) || (empty($v['reseller_id']) && (stripos((string) $v['reseller_name'], 'Portal Mandiri') !== false || str_starts_with(strtoupper((string) ($v['batch_code'] ?? '')), 'PORTAL-')));
            $oldScCheck = strtolower(trim((string) ($v['sale_channel'] ?? '')));
            $oldCountedInCashbook = $oldPrice > 0 && empty($v['is_unlimited']) && (
                ($oldIsOffice && empty($v['is_kasbon']) && (in_array((string) ($v['status'] ?? ''), ['active', 'used', 'expired'], true) || in_array($oldScCheck, ['kantor_cash', 'kantor_transfer', 'kantor_qris', 'system_portal'], true)))
                || (empty($v['reseller_name']) && !empty($v['is_kasbon']) && (string) ($v['kasbon_status'] ?? '') === 'paid')
                || $oldIsTunai
            );
            if ($oldCountedInCashbook) {
                $oldComm = ($oldIsTunai && (float) ($v['reseller_commission_pct'] ?? 0) > 0) ? min(60.0, (float) $v['reseller_commission_pct']) : 0.0;
                $oldNet = max(0.0, round($oldPrice * (1 - ($oldComm / 100)), 2));
                if ($oldNet > 0) {
                    $accRows = $this->db->query('SELECT id, account_type, is_default FROM cash_accounts WHERE is_active = 1 ORDER BY is_default DESC, id ASC');
                    $roleAcc = [];
                    $defAccId = 1;
                    foreach ($accRows as $ac) {
                        if (!empty($ac['is_default'])) {
                            $defAccId = (int) $ac['id'];
                        }
                        $aType = (string) ($ac['account_type'] ?? 'cash');
                        if (!isset($roleAcc[$aType])) {
                            $roleAcc[$aType] = (int) $ac['id'];
                        }
                    }
                    $oldSc = strtolower(trim((string) ($v['sale_channel'] ?? '')));
                    $archAccId = match (true) {
                        $oldSc === 'kantor_qris' || $oldSc === 'system_portal' => $roleAcc['gateway'] ?? ($roleAcc['bank'] ?? $defAccId),
                        $oldSc === 'kantor_transfer' => $roleAcc['bank'] ?? $defAccId,
                        default => $roleAcc['cash'] ?? $defAccId,
                    };
                    $oldDt = !empty($v['kasbon_paid_at'])
                        ? (string) $v['kasbon_paid_at']
                        : ((!empty($v['used_at']) && !$oldIsTunai) ? (string) $v['used_at'] : (string) ($v['created_at'] ?? $now));
                    $oldPopId = 1;
                    if (!empty($v['router_id'])) {
                        $rtPop = $this->db->queryOne('SELECT pop_id FROM routers WHERE id = :rid', [':rid' => (int) $v['router_id']]);
                        if (!empty($rtPop['pop_id'])) {
                            $oldPopId = (int) $rtPop['pop_id'];
                        }
                    } elseif (!empty($v['reseller_id'])) {
                        $rsPop = $this->db->queryOne('SELECT pop_id FROM resellers WHERE id = :id', [':id' => (int) $v['reseller_id']]);
                        if (!empty($rsPop['pop_id'])) {
                            $oldPopId = (int) $rsPop['pop_id'];
                        }
                    }
                    $entryNo = 'ARC-' . date('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
                    $this->db->insert('cashbook_entries', [
                        'entry_no'       => $entryNo,
                        'entry_type'     => 'in',
                        'account_id'     => $archAccId,
                        'category'       => 'Penjualan Voucher (Siklus Sebelum Perpanjang)',
                        'title'          => "Siklus Sebelumnya {$v['code']} ({$v['profile_name']})",
                        'amount'         => $oldNet,
                        'entry_date'     => substr($oldDt, 0, 10) ?: date('Y-m-d'),
                        'payment_method' => $oldIsTunai ? 'Tunai Kasir' : ($oldSc === 'kantor_transfer' ? 'Transfer Bank Kantor' : ($oldSc === 'kantor_qris' ? 'QRIS Kantor' : 'Tunai Kasir Kantor')),
                        'reference_no'   => (string) ($v['batch_code'] ?? $v['code']),
                        'pop_id'         => $oldPopId,
                        'notes'          => "Arsip otomatis sebelum perpanjang voucher {$v['code']} oleh {$actorName}",
                        'status'         => 'posted',
                        'created_by'     => $actorName,
                        'created_at'     => $oldDt ?: $now,
                    ]);
                }
            }

            // 2. Timer Reset 0: close active sessions, delete old radacct usage & reset MAC lock
            $this->closeOpenRadiusSessions((string) $v['code'], 'Admin-Renew', $now);
            $this->db->execute('DELETE FROM radacct WHERE LOWER(username) = LOWER(:u)', [':u' => $v['code']]);
            $this->db->execute("DELETE FROM radcheck WHERE username = :u AND attribute = 'Calling-Station-Id'", [':u' => $v['code']]);

            // 3. Update voucher row with new package, ownership, channel & fresh active window
            $isKasbon = $resellerId
                ? (in_array($payMethod, ['kasbon', 'konsinyasi'], true) ? 1 : 0)
                : ($payMethod === 'kasbon_kantor' ? 1 : 0);
            $kasbonStatus = $resellerId
                ? (in_array($payMethod, ['kasbon', 'konsinyasi'], true) ? 'unpaid' : ($payMethod === 'tunai' ? 'paid' : 'none'))
                : ($isKasbon ? 'unpaid' : 'none');

            $this->db->update('vouchers', [
                'batch_code'              => $rnwBatch,
                'password'                => $effPass,
                'package_id'              => (int) $pkg['id'],
                'profile_name'            => (string) ($pkg['mikrotik_profile'] ?: $pkg['name']),
                'price'                   => $effPrice,
                'validity_hours'          => $valHours,
                'validity_seconds'        => $isUnlPkg ? 0 : $valSec,
                'session_duration'        => $sessDur,
                'rate_limit_str'          => (string) ($pkg['rate_limit_str'] ?? $pkg['mikrotik_rate_limit'] ?? ''),
                'shared_users'            => max(1, min(50, (int) ($pkg['shared_users'] ?? 1))),
                'quota_mb'                => 0,
                'is_unlimited'            => $isUnlPkg ? 1 : 0,
                'used_by_mac'             => null,
                'buyer_name'              => $buyerName,
                'reseller_id'             => $resellerId,
                'reseller_name'           => $agent ? (string) $agent['name'] : '',
                'reseller_commission_pct' => $agent ? $commPct : 0,
                'reseller_pay_method'     => $agent ? $payMethod : '',
                'sale_channel'            => $agent ? ('reseller_' . $payMethod) : $payMethod,
                'sold_by'                 => $actorName,
                'is_kasbon'               => $isKasbon,
                'kasbon_status'           => $kasbonStatus,
                'kasbon_paid_at'          => (!$agent && !$isKasbon && $effPrice > 0) ? $now : null,
                'status'                  => 'active',
                'disabled_reason'         => null,
                'used_at'                 => $now,
                'expires_at'              => $isUnlPkg ? null : date('Y-m-d H:i:s', time() + $valSec),
                'created_at'              => $now,
            ], 'id = :id', [':id' => $voucherId]);

            // 4. Sync Reseller Wallet / Ledger / Bill if Reseller selected
            if ($agent && $netModal >= 0) {
                $balBefore = (float) ($agent['balance'] ?? 0);
                $balAfter = $payMethod === 'saldo' ? round($balBefore - $netModal, 2) : $balBefore;
                $commBalAfter = round(((float) ($agent['commission_balance'] ?? 0)) + $commAmt, 2);
                $this->db->update('resellers', [
                    'balance'            => $balAfter,
                    'commission_balance' => $commBalAfter,
                    'last_tx_at'         => $now,
                    'updated_at'         => $now,
                ], 'id = :id', [':id' => $resellerId]);

                $payLblMap = [
                    'saldo'      => 'Saldo Deposit Mitra',
                    'tunai'      => 'Tunai Kasir',
                    'kasbon'     => 'Kasbon Reseller',
                    'konsinyasi' => 'Konsinyasi Titip Jual',
                ];
                $txNo = 'RTX-' . date('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
                $this->db->insert('reseller_transactions', [
                    'tx_no'             => $txNo,
                    'reseller_id'       => $resellerId,
                    'pop_id'            => (int) ($agent['pop_id'] ?? 1),
                    'tx_type'           => 'voucher_purchase',
                    'direction'         => $payMethod === 'saldo' ? 'debit' : 'credit_note',
                    'gross_amount'      => $effPrice,
                    'commission_amount' => $commAmt,
                    'net_amount'        => $netModal,
                    'balance_before'    => $balBefore,
                    'balance_after'     => $balAfter,
                    'reference_type'    => 'voucher_renew',
                    'reference_code'    => $rnwBatch,
                    'payment_method'    => $payLblMap[$payMethod] ?? 'Saldo Deposit Mitra',
                    'status'            => $isKasbon ? 'unpaid' : 'completed',
                    'notes'             => "Perpanjang voucher {$v['code']} ({$pkg['name']}, {$payLblMap[$payMethod]})",
                    'created_by'        => $actorName,
                    'created_at'        => $now,
                ]);

                if ($isKasbon && $netModal > 0) {
                    $ym = date('Ym');
                    $billNo = 'INV-' . $ym . '-' . random_int(1000, 9999);
                    while ($this->db->queryOne('SELECT id FROM reseller_bills WHERE bill_no = :n', [':n' => $billNo])) {
                        $billNo = 'INV-' . $ym . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
                    }
                    $this->db->insert('reseller_bills', [
                        'bill_no'        => $billNo,
                        'reseller_id'    => $resellerId,
                        'reseller_name'  => (string) $agent['name'],
                        'reseller_phone' => (string) ($agent['phone'] ?? ''),
                        'collector_name' => $actorName,
                        'area'           => (string) ($agent['area'] ?? ''),
                        'pop_id'         => (int) ($agent['pop_id'] ?? 1),
                        'bill_type'      => $payMethod === 'konsinyasi' ? 'konsinyasi' : 'kasbon',
                        'batch_code'     => $rnwBatch,
                        'voucher_count'  => 1,
                        'package_name'   => (string) $pkg['name'],
                        'total_amount'   => $netModal,
                        'paid_amount'    => 0,
                        'order_date'     => substr($now, 0, 10),
                        'due_date'       => date('Y-m-d', strtotime('+2 days')),
                        'status'         => 'unpaid',
                        'notes'          => "Perpanjang voucher {$v['code']} — {$pkg['name']}" . ($buyerName !== '' ? " ({$buyerName})" : ''),
                        'created_by'     => $actorName,
                        'created_at'     => $now,
                        'updated_at'     => $now,
                    ]);
                }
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

        $fresh = $this->loadVoucherOrFail($voucherId);
        $this->syncVoucherRadiusState((string) $v['code'], 'active', $fresh);

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actorName,
            'VOUCHER_RENEW',
            "Perpanjang voucher {$v['code']} -> paket {$pkg['name']} (Rp " . number_format($effPrice, 0, ',', '.') . ", {$payMethod}, Timer Reset 0)",
            'voucher',
            $voucherId
        );

        return [
            'id'         => $voucherId,
            'code'       => (string) $v['code'],
            'batch_code' => $rnwBatch,
            'package'    => (string) $pkg['name'],
            'price'      => $effPrice,
            'net_amount' => $agent ? $netModal : $effPrice,
            'expires_at' => $fresh['expires_at'] ?? null,
        ];
    }

    public function deleteVoucher(int $voucherId, array $actor): array
    {
        $v = $this->loadVoucherOrFail($voucherId);
        $now = date('Y-m-d H:i:s');
        $batchCode = trim((string) ($v['batch_code'] ?? ''));

        $openBill = null;
        $remNetAfter = 0.0;
        $remCntAfter = 0;
        if ($batchCode !== '' && ($v['status'] ?? '') === 'unused') {
            $openBill = $this->db->queryOne(
                "SELECT id, paid_amount, status FROM reseller_bills WHERE batch_code = :b AND status IN ('unpaid', 'partial', 'overdue', 'promised') LIMIT 1",
                [':b' => $batchCode]
            );
            if ($openBill) {
                $pendRow = $this->db->queryOne(
                    "SELECT COUNT(*) AS cnt FROM reseller_bill_payments WHERE bill_id = :bid AND validation_status = 'pending'",
                    [':bid' => (int) $openBill['id']]
                );
                if ((int) ($pendRow['cnt'] ?? 0) > 0) {
                    throw new \RuntimeException("Tagihan batch {$batchCode} memiliki setoran menunggu Validasi Setoran. Validasi atau batalkan setoran terlebih dahulu.");
                }
                $rem = $this->db->queryOne(
                    'SELECT COUNT(*) AS cnt, COALESCE(SUM(ROUND(price * (1 - COALESCE(reseller_commission_pct, 0) / 100.0))), 0) AS net_amt FROM vouchers WHERE batch_code = :b AND id != :vid',
                    [':b' => $batchCode, ':vid' => $voucherId]
                );
                $remCntAfter = (int) ($rem['cnt'] ?? 0);
                $remNetAfter = round((float) ($rem['net_amt'] ?? 0), 2);
                $paidNow = round((float) ($openBill['paid_amount'] ?? 0), 2);
                if ($paidNow > 0 && $remNetAfter + 0.01 < $paidNow) {
                    throw new \RuntimeException("Tidak dapat menghapus/retur voucher ini karena nilai sisa batch (Rp " . number_format($remNetAfter, 0, ',', '.') . ") lebih kecil dari setoran yang sudah masuk (Rp " . number_format($paidNow, 0, ',', '.') . ').');
                }
            }
        }

        $this->closeOpenRadiusSessions((string) $v['code'], 'Admin-Delete', $now);
        $this->db->execute('DELETE FROM vouchers WHERE id = :id', [':id' => $voucherId]);

        if (($v['status'] ?? '') === 'unused' && !empty($v['reseller_id']) && !empty($v['is_kasbon']) && ($v['kasbon_status'] ?? '') === 'unpaid') {
            $vComm = round((float) ($v['price'] ?? 0) * (max(0.0, min(60.0, (float) ($v['reseller_commission_pct'] ?? 0))) / 100.0), 2);
            if ($vComm > 0) {
                $rRow = $this->db->queryOne('SELECT COALESCE(commission_balance, 0) AS cb FROM resellers WHERE id = :rid', [':rid' => (int) $v['reseller_id']]);
                if ($rRow) {
                    $newComm = max(0.0, round(((float) ($rRow['cb'] ?? 0)) - $vComm, 2));
                    $this->db->update('resellers', [
                        'commission_balance' => $newComm,
                        'updated_at' => $now,
                    ], 'id = :rid', [':rid' => (int) $v['reseller_id']]);
                }
            }
        }

        // Sinkronkan tagihan kasbon / konsinyasi reseller saat voucher belum terpakai dihapus atau diretur
        if ($openBill) {
            $paidNow = round((float) ($openBill['paid_amount'] ?? 0), 2);
            if ($remCntAfter <= 0 && $paidNow <= 0) {
                $this->db->update('reseller_bills', [
                    'voucher_count' => 0,
                    'total_amount'  => 0,
                    'status'        => 'void',
                    'updated_at'    => $now,
                ], 'id = :id', [':id' => (int) $openBill['id']]);
                $this->db->execute(
                    "UPDATE reseller_transactions SET status = 'cancelled' WHERE reference_code = :b AND status = 'unpaid'",
                    [':b' => $batchCode]
                );
            } elseif ($paidNow > 0 && $remNetAfter <= $paidNow + 0.01) {
                $this->db->update('reseller_bills', [
                    'voucher_count' => $remCntAfter,
                    'total_amount'  => $remNetAfter,
                    'paid_amount'   => $remNetAfter,
                    'status'        => 'paid',
                    'paid_at'       => $now,
                    'promised_date' => null,
                    'updated_at'    => $now,
                ], 'id = :id', [':id' => (int) $openBill['id']]);
                $this->db->execute(
                    "UPDATE vouchers SET kasbon_status = 'paid', kasbon_paid_at = :at WHERE batch_code = :b AND COALESCE(is_kasbon, 0) = 1",
                    [':at' => $now, ':b' => $batchCode]
                );
                $this->db->execute(
                    "UPDATE reseller_transactions SET status = 'completed' WHERE reference_code = :b AND status = 'unpaid'",
                    [':b' => $batchCode]
                );
            } else {
                $this->db->update('reseller_bills', [
                    'voucher_count' => $remCntAfter,
                    'total_amount'  => $remNetAfter,
                    'updated_at'    => $now,
                ], 'id = :id', [':id' => (int) $openBill['id']]);
            }
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'VOUCHER_DELETE',
            "Menghapus voucher {$v['code']} (Batch {$v['batch_code']})",
            'voucher',
            $voucherId
        );

        return ['deleted_id' => $voucherId, 'code' => $v['code']];
    }

    public function cleanupExpiredSessions(array $actor): array
    {
        $now = date('Y-m-d H:i:s');
        $stale = $this->db->query(
            "SELECT DISTINCT v.id, v.code, v.status
             FROM vouchers v
             LEFT JOIN radacct a ON LOWER(a.username) = LOWER(v.code) AND a.acctstoptime IS NULL
             WHERE COALESCE(v.is_unlimited, 0) = 0
               AND v.expires_at IS NOT NULL AND v.expires_at != '' AND v.expires_at <= :now
               AND (a.radacctid IS NOT NULL OR v.status = 'active')",
            [':now' => $now]
        );
        $cleaned = 0;
        foreach ($stale as $row) {
            $this->closeOpenRadiusSessions((string) $row['code'], 'Session-Timeout', $now, true);
            $this->syncVoucherRadiusState((string) $row['code'], 'expired');
            $this->db->update('vouchers', ['status' => 'expired', 'last_seen_at' => $now], 'id = :id', [':id' => (int) $row['id']]);
            $cleaned++;
        }
        if ($cleaned > 0) {
            $this->auth->audit(
                (int) ($actor['id'] ?? 0),
                $actor['full_name'] ?? 'Admin',
                'VOUCHER_CLEANUP_EXPIRED',
                "Membersihkan & memutus {$cleaned} sesi voucher yang sudah kadaluarsa",
                'voucher',
                null
            );
        }
        return ['cleaned_count' => $cleaned];
    }

    public function batchAction(array $ids, string $action, array $actor, string $reason = ''): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $x): bool => $x > 0)));
        if (empty($cleanIds)) {
            throw new \RuntimeException('Pilih minimal 1 voucher terlebih dahulu.');
        }
        $allowed = ['kick', 'block', 'unblock', 'reset_mac', 'delete'];
        if (!in_array($action, $allowed, true)) {
            throw new \RuntimeException('Aksi batch tidak dikenal.');
        }

        $okCount = 0;
        $errors = [];
        foreach ($cleanIds as $vid) {
            try {
                match ($action) {
                    'kick'      => $this->kickVoucher($vid, $actor, 'Batch-Kick'),
                    'block'     => $this->blockVoucher($vid, $reason ?: 'Blokir Massal Admin', $actor),
                    'unblock'   => $this->unblockVoucher($vid, $actor),
                    'reset_mac' => $this->resetMacBinding($vid, $actor),
                    'delete'    => $this->deleteVoucher($vid, $actor),
                };
                $okCount++;
            } catch (\Throwable $e) {
                $errors[] = "#{$vid}: " . $e->getMessage();
            }
        }
        if ($okCount === 0) {
            throw new \RuntimeException($errors[0] ?? 'Tidak ada voucher yang berhasil diproses.');
        }
        return ['processed' => $okCount, 'errors' => $errors, 'action' => $action];
    }

    public function getVoucherDetail(int $voucherId): array
    {
        $v = $this->db->queryOne(
            "SELECT v.*, p.name AS package_name, r.name AS router_name, r.host AS router_host
             FROM vouchers v
             LEFT JOIN packages p ON p.id = v.package_id
             LEFT JOIN routers r ON r.id = v.router_id
             WHERE v.id = :id",
            [':id' => $voucherId]
        );
        if (!$v) {
            throw new \RuntimeException('Voucher tidak ditemukan.');
        }
        $sessions = $this->db->query(
            'SELECT * FROM radacct WHERE LOWER(username) = LOWER(:u) ORDER BY radacctid DESC LIMIT 30',
            [':u' => $v['code']]
        );
        $authLogs = $this->db->query(
            'SELECT * FROM radpostauth WHERE LOWER(username) = LOWER(:u) ORDER BY id DESC LIMIT 20',
            [':u' => $v['code']]
        );
        return ['voucher' => $v, 'sessions' => $sessions, 'auth_logs' => $authLogs];
    }
}
