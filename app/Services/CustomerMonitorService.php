<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

class CustomerMonitorService
{
    private Database $db;
    private Auth $auth;
    private BillingService $billing;
    private MikroTikService $mikrotik;
    private ?RadiusService $radius;

    public function __construct(
        Database $db,
        Auth $auth,
        BillingService $billing,
        MikroTikService $mikrotik,
        ?RadiusService $radius = null
    ) {
        $this->db = $db;
        $this->auth = $auth;
        $this->billing = $billing;
        $this->mikrotik = $mikrotik;
        $this->radius = $radius;
    }

    public function getMonitorData(?int $popScope = null, array $filters = []): array
    {
        $now = date('Y-m-d H:i:s');

        $tab = strtolower(trim((string) ($filters['tab'] ?? 'online')));
        if (!in_array($tab, ['online', 'offline', 'isolated', 'suspended', 'terminated', 'paused', 'all'], true)) {
            $tab = 'online';
        }

        $modeFilter = strtolower(trim((string) ($filters['mode'] ?? 'all')));
        if (!in_array($modeFilter, ['all', 'pppoe', 'hotspot', 'static', 'bonus_hotspot'], true)) {
            $modeFilter = 'all';
        }

        $routerFilter = trim((string) ($filters['router_id'] ?? 'all'));
        $pkgFilter = trim((string) ($filters['package_id'] ?? 'all'));
        $odpFilter = trim((string) ($filters['odp_id'] ?? 'all'));
        $areaFilter = trim((string) ($filters['area'] ?? 'all'));
        $lowSignalOnly = !empty($filters['low_signal_only']) && $filters['low_signal_only'] !== '0';
        $q = strtolower(trim((string) ($filters['q'] ?? '')));

        $where = ['1=1'];
        $params = [];
        if ($popScope) {
            $where[] = 'COALESCE(c.pop_id, r.pop_id, 1) = :pid';
            $params[':pid'] = $popScope;
        }

        $customers = $this->db->query(
            "SELECT c.*,
                    p.name AS package_name, p.speed_down_mbps, p.speed_up_mbps,
                    p.mikrotik_profile, p.rate_limit_str AS pkg_rate_limit, p.price AS pkg_price,
                    bp.name AS bonus_package_name, bp.mikrotik_profile AS bonus_profile_name,
                    r.name AS router_name, r.host AS router_host, r.mode AS router_mode, r.status AS router_status,
                    o.code AS odp_code, o.name AS odp_name,
                    pop.code AS pop_code, pop.name AS pop_name
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id
             LEFT JOIN packages bp ON bp.id = c.bonus_hotspot_package_id
             LEFT JOIN routers r ON r.id = c.router_id
             LEFT JOIN odp_nodes o ON o.id = c.odp_id
             LEFT JOIN pops pop ON pop.id = COALESCE(c.pop_id, r.pop_id, 1)
             WHERE " . implode(' AND ', $where) . "
             ORDER BY c.is_online DESC, c.id DESC
             LIMIT 3000",
            $params
        );

        // Unpaid invoices summary per customer
        $invRows = $this->db->query(
            "SELECT customer_id,
                    COUNT(*) AS unpaid_cnt,
                    SUM(CASE WHEN (total_amount - paid_amount) > 0 THEN (total_amount - paid_amount) ELSE 0 END) AS unpaid_amt,
                    MIN(due_date) AS earliest_due
             FROM invoices
             WHERE status IN ('unpaid', 'partial', 'overdue')
             GROUP BY customer_id"
        );
        $invMap = [];
        foreach ($invRows as $ir) {
            $invMap[(int) $ir['customer_id']] = [
                'unpaid_cnt'   => (int) $ir['unpaid_cnt'],
                'unpaid_amt'   => (float) $ir['unpaid_amt'],
                'earliest_due' => (string) ($ir['earliest_due'] ?? ''),
            ];
        }

        // Aggregate radacct sessions by lowercase username (covers primary PPPoE/Hotspot & bonus hotspot accounts)
        $acctRows = $this->db->query(
            "SELECT radacctid, username, nasipaddress, acctstarttime, acctupdatetime, acctstoptime,
                    acctsessiontime, acctinputoctets, acctoutputoctets, callingstationid, framedipaddress,
                    framedprotocol, acctterminatecause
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
                    'open_sessions'   => 0,
                    'total_sessions'  => 0,
                    'latest'          => $ar,
                    'latest_open'     => null,
                    'total_in_bytes'  => 0,
                    'total_out_bytes' => 0,
                    'total_sess_secs' => 0,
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
        $packageSet = [];
        $odpSet = [];
        $areaSet = [];
        $odpOfflineTally = [];

        $counts = [
            'online'     => 0,
            'offline'    => 0,
            'isolated'   => 0,
            'suspended'  => 0,
            'terminated' => 0,
            'paused'     => 0,
            'all'        => 0,
        ];

        $modeCounts = [
            'all'           => 0,
            'pppoe'         => 0,
            'hotspot'       => 0,
            'static'        => 0,
            'bonus_hotspot' => 0,
        ];

        $summary = [
            'online_count'           => 0,
            'online_live_radius'     => 0,
            'offline_count'          => 0,
            'isolated_count'         => 0,
            'suspended_count'        => 0,
            'terminated_count'       => 0,
            'total_active_base'      => 0,
            'total_count'            => 0,
            'pppoe_total'            => 0,
            'pppoe_online'           => 0,
            'pppoe_offline'          => 0,
            'hotspot_total'          => 0,
            'hotspot_online'         => 0,
            'hotspot_offline'        => 0,
            'static_total'           => 0,
            'static_online'          => 0,
            'bonus_hotspot_total'    => 0,
            'bonus_hotspot_online'   => 0,
            'total_rx_mbps'          => 0.0,
            'total_tx_mbps'          => 0.0,
            'total_rx_bytes'         => 0,
            'total_tx_bytes'         => 0,
            'stale_blocked_sessions' => 0,
            'low_signal_count'       => 0,
            'unpaid_online_count'    => 0,
        ];

        $todayStr = date('Y-m-d');
        $items = [];

        foreach ($customers as $c) {
            if (!empty($c['router_id'])) {
                $routerSet[(int) $c['router_id']] = (string) ($c['router_name'] ?: ('Router #' . $c['router_id']));
            }
            if (!empty($c['package_id'])) {
                $packageSet[(int) $c['package_id']] = (string) ($c['package_name'] ?: ($c['mikrotik_profile'] ?: ('Paket #' . $c['package_id'])));
            }
            if (!empty($c['odp_id'])) {
                $odpSet[(int) $c['odp_id']] = trim((string) (($c['odp_code'] ?: 'ODP') . (!empty($c['odp_name']) ? ' — ' . $c['odp_name'] : '')));
            }
            if (trim((string) ($c['area'] ?? '')) !== '') {
                $areaSet[trim((string) $c['area'])] = true;
            }

            $stype = strtolower(trim((string) ($c['service_type'] ?? 'pppoe')));
            if ($stype === 'dedicated') {
                $stype = 'static';
            }
            if (!in_array($stype, ['pppoe', 'hotspot', 'static'], true)) {
                $stype = 'pppoe';
            }

            $uKey = strtolower(trim((string) ($c['pppoe_username'] ?? '')));
            $acct = $uKey !== '' ? ($acctMap[$uKey] ?? null) : null;
            $openAcct = $acct ? ($acct['latest_open'] ?? null) : null;
            $lastAcct = $acct ? ($acct['latest'] ?? null) : null;

            $bonusUser = trim((string) ($c['bonus_hotspot_username'] ?? ''));
            $hasBonus = !empty($c['bonus_hotspot_enabled']) && $bonusUser !== '';
            $bKey = $hasBonus ? strtolower($bonusUser) : '';
            $bAcct = $bKey !== '' ? ($acctMap[$bKey] ?? null) : null;
            $bOpenAcct = $bAcct ? ($bAcct['latest_open'] ?? null) : null;
            $bLastAcct = $bAcct ? ($bAcct['latest'] ?? null) : null;

            $hasLiveAcct = ($acct && $acct['open_sessions'] > 0);
            $hasBonusLive = ($bAcct && $bAcct['open_sessions'] > 0);

            $rawSt = strtolower(trim((string) ($c['status'] ?? 'active')));
            if ($rawSt === 'terminated') {
                $liveState = 'terminated';
            } elseif ($rawSt === 'suspended') {
                $liveState = 'suspended';
            } elseif ($rawSt === 'isolated') {
                $liveState = 'isolated';
            } elseif ($hasLiveAcct || (int) ($c['is_online'] ?? 0) === 1) {
                $liveState = 'online';
            } else {
                $liveState = 'offline';
            }

            $isBlockedStatus = in_array($rawSt, ['isolated', 'suspended', 'terminated'], true);
            $hasStaleBlockedSession = $isBlockedStatus && ($hasLiveAcct || $hasBonusLive || (int) ($c['is_online'] ?? 0) === 1);

            $rxPower = (float) ($c['rx_power_dbm'] ?? 0);
            $hasOptical = ($stype !== 'hotspot' || !empty($c['odp_id'])) && $rxPower < -1.0;
            $isLowSignal = $hasOptical && $rxPower <= -25.5 && $rawSt !== 'terminated';

            $invInfo = $invMap[(int) $c['id']] ?? ['unpaid_cnt' => 0, 'unpaid_amt' => 0.0, 'earliest_due' => ''];
            $isOverdueOnline = $liveState === 'online' && $invInfo['unpaid_cnt'] > 0 && $invInfo['earliest_due'] !== '' && $invInfo['earliest_due'] < $todayStr && empty($c['is_free']);

            $rxBytes = ($acct ? (int) $acct['total_in_bytes'] : 0) + ($bAcct ? (int) $bAcct['total_in_bytes'] : 0);
            $txBytes = ($acct ? (int) $acct['total_out_bytes'] : 0) + ($bAcct ? (int) $bAcct['total_out_bytes'] : 0);

            // Live throughput jitter only for online simulator customers
            $curRx = (float) ($c['current_rx_mbps'] ?? 0);
            $curTx = (float) ($c['current_tx_mbps'] ?? 0);
            if ($liveState === 'online') {
                if ($curRx <= 0 && ($c['router_mode'] ?? 'simulator') === 'simulator') {
                    $curRx = round(max(2.5, ((float) ($c['speed_down_mbps'] ?? 25)) * 0.42), 2);
                }
                if ($curTx <= 0 && ($c['router_mode'] ?? 'simulator') === 'simulator') {
                    $curTx = round(max(1.0, ((float) ($c['speed_up_mbps'] ?? 10)) * 0.34), 2);
                }
            } else {
                $curRx = 0.0;
                $curTx = 0.0;
            }

            // Global & mode counts (respecting POP scope)
            $summary['total_count']++;
            if ($rawSt !== 'terminated') {
                $summary['total_active_base']++;
            }
            $modeCounts['all']++;
            if (isset($modeCounts[$stype])) {
                $modeCounts[$stype]++;
            }
            if ($hasBonus) {
                $modeCounts['bonus_hotspot']++;
                $summary['bonus_hotspot_total']++;
                if ($hasBonusLive) {
                    $summary['bonus_hotspot_online']++;
                }
            }

            if ($stype === 'pppoe') {
                $summary['pppoe_total']++;
                if ($liveState === 'online') {
                    $summary['pppoe_online']++;
                } elseif ($liveState === 'offline') {
                    $summary['pppoe_offline']++;
                }
            } elseif ($stype === 'hotspot') {
                $summary['hotspot_total']++;
                if ($liveState === 'online') {
                    $summary['hotspot_online']++;
                } elseif ($liveState === 'offline') {
                    $summary['hotspot_offline']++;
                }
            } else {
                $summary['static_total']++;
                if ($liveState === 'online') {
                    $summary['static_online']++;
                }
            }

            if ($liveState === 'online') {
                $summary['online_count']++;
                if ($hasLiveAcct) {
                    $summary['online_live_radius']++;
                }
                $summary['total_rx_mbps'] += $curRx;
                $summary['total_tx_mbps'] += $curTx;
            } elseif ($liveState === 'offline') {
                $summary['offline_count']++;
                if (!empty($c['odp_id']) && !empty($c['odp_code'])) {
                    $oid = (int) $c['odp_id'];
                    if (!isset($odpOfflineTally[$oid])) {
                        $odpOfflineTally[$oid] = ['odp_id' => $oid, 'odp_code' => (string) $c['odp_code'], 'odp_name' => (string) ($c['odp_name'] ?? ''), 'offline' => 0, 'total' => 0];
                    }
                    $odpOfflineTally[$oid]['offline']++;
                }
            } elseif ($liveState === 'isolated') {
                $summary['isolated_count']++;
            } elseif ($liveState === 'suspended') {
                $summary['suspended_count']++;
            } else {
                $summary['terminated_count']++;
            }

            if (!empty($c['odp_id']) && $rawSt !== 'terminated') {
                $oid = (int) $c['odp_id'];
                if (!isset($odpOfflineTally[$oid])) {
                    $odpOfflineTally[$oid] = ['odp_id' => $oid, 'odp_code' => (string) ($c['odp_code'] ?? 'ODP'), 'odp_name' => (string) ($c['odp_name'] ?? ''), 'offline' => 0, 'total' => 0];
                }
                $odpOfflineTally[$oid]['total']++;
            }

            $summary['total_rx_bytes'] += $rxBytes;
            $summary['total_tx_bytes'] += $txBytes;
            if ($hasStaleBlockedSession) {
                $summary['stale_blocked_sessions']++;
            }
            if ($isLowSignal) {
                $summary['low_signal_count']++;
            }
            if ($isOverdueOnline) {
                $summary['unpaid_online_count']++;
            }

            // Mode filter
            if ($modeFilter === 'pppoe' && $stype !== 'pppoe') {
                continue;
            }
            if ($modeFilter === 'hotspot' && $stype !== 'hotspot') {
                continue;
            }
            if ($modeFilter === 'static' && $stype !== 'static') {
                continue;
            }
            if ($modeFilter === 'bonus_hotspot' && !$hasBonus) {
                continue;
            }

            // Dropdown filters
            if ($routerFilter !== 'all' && (int) ($c['router_id'] ?? 0) !== (int) $routerFilter) {
                continue;
            }
            if ($pkgFilter !== 'all' && (int) ($c['package_id'] ?? 0) !== (int) $pkgFilter) {
                continue;
            }
            if ($odpFilter !== 'all' && (int) ($c['odp_id'] ?? 0) !== (int) $odpFilter) {
                continue;
            }
            if ($areaFilter !== 'all' && strcasecmp(trim((string) ($c['area'] ?? '')), $areaFilter) !== 0) {
                continue;
            }
            if ($lowSignalOnly && !$isLowSignal) {
                continue;
            }

            $activeIp = (string) ($openAcct['framedipaddress'] ?? ($lastAcct['framedipaddress'] ?? ($c['static_ip'] ?? '')));
            $activeMac = (string) ($openAcct['callingstationid'] ?? ($lastAcct['callingstationid'] ?? ($c['mac_address'] ?? '')));
            $activeNas = (string) ($openAcct['nasipaddress'] ?? ($lastAcct['nasipaddress'] ?? ($c['router_host'] ?? '')));
            $bonusIp = (string) ($bOpenAcct['framedipaddress'] ?? ($bLastAcct['framedipaddress'] ?? ''));
            $bonusMac = (string) ($bOpenAcct['callingstationid'] ?? ($bLastAcct['callingstationid'] ?? ''));

            if ($q !== '') {
                $hay = strtolower(implode(' ', [
                    $c['full_name'] ?? '',
                    $c['customer_code'] ?? '',
                    $c['pppoe_username'] ?? '',
                    $bonusUser,
                    $c['phone'] ?? '',
                    $c['area'] ?? '',
                    $c['package_name'] ?? '',
                    $c['odp_code'] ?? '',
                    $c['ont_name'] ?? '',
                    $c['ont_serial'] ?? '',
                    $activeIp,
                    $activeMac,
                    $activeNas,
                    $bonusIp,
                    $bonusMac,
                ]));
                if (!str_contains($hay, $q)) {
                    continue;
                }
            }

            $counts['all']++;
            if (isset($counts[$liveState])) {
                $counts[$liveState]++;
            }
            if (in_array($liveState, ['suspended', 'terminated'], true)) {
                $counts['paused']++;
            }

            if ($tab === 'paused') {
                if (!in_array($liveState, ['suspended', 'terminated'], true)) {
                    continue;
                }
            } elseif ($tab !== 'all' && $liveState !== $tab) {
                continue;
            }

            $c['service_type'] = $stype;
            $c['live_state'] = $liveState;
            $c['is_live_radius'] = $hasLiveAcct;
            $c['open_sessions'] = $acct ? (int) $acct['open_sessions'] : 0;
            $c['total_sessions'] = $acct ? (int) $acct['total_sessions'] : 0;
            $c['active_ip'] = $activeIp;
            $c['active_mac'] = $activeMac;
            $c['active_nas'] = $activeNas;
            $c['current_rx_mbps'] = round($curRx, 2);
            $c['current_tx_mbps'] = round($curTx, 2);
            $c['rx_bytes'] = $rxBytes;
            $c['tx_bytes'] = $txBytes;
            $c['session_start_at'] = (string) ($openAcct['acctstarttime'] ?? ($lastAcct['acctstarttime'] ?? ''));
            $c['last_stop_at'] = (string) ($lastAcct['acctstoptime'] ?? ($c['last_seen_at'] ?? ''));
            $c['terminate_cause'] = (string) ($lastAcct['acctterminatecause'] ?? '');
            $c['eff_rate_limit'] = (string) ($c['pkg_rate_limit'] ?: ($c['mikrotik_profile'] ?: 'Default'));

            $c['has_bonus_hotspot'] = $hasBonus;
            $c['bonus_is_online'] = $hasBonusLive;
            $c['bonus_active_ip'] = $bonusIp;
            $c['bonus_active_mac'] = $bonusMac;
            $c['bonus_total_sessions'] = $bAcct ? (int) $bAcct['total_sessions'] : 0;

            $c['has_stale_session'] = $hasStaleBlockedSession;
            $c['is_low_signal'] = $isLowSignal;
            $c['unpaid_cnt'] = $invInfo['unpaid_cnt'];
            $c['unpaid_amt'] = $invInfo['unpaid_amt'];
            $c['is_overdue_online'] = $isOverdueOnline;

            $items[] = $c;
        }

        // Prioritize live RADIUS sessions and highest bandwidth for Online; offline & recent stop first for Offline
        usort($items, static function (array $a, array $b) use ($tab): int {
            if ($tab === 'online') {
                return ($b['is_live_radius'] <=> $a['is_live_radius'])
                    ?: ($b['current_rx_mbps'] <=> $a['current_rx_mbps'])
                    ?: ($b['id'] <=> $a['id']);
            }
            if ($tab === 'offline') {
                return strcmp((string) ($b['last_stop_at'] ?? ''), (string) ($a['last_stop_at'] ?? ''))
                    ?: ($b['id'] <=> $a['id']);
            }
            return ($b['id'] <=> $a['id']);
        });

        $summary['total_rx_mbps'] = round($summary['total_rx_mbps'], 2);
        $summary['total_tx_mbps'] = round($summary['total_tx_mbps'], 2);

        $smartAlerts = [];
        if ($summary['stale_blocked_sessions'] > 0) {
            $smartAlerts[] = [
                'level'  => 'danger',
                'action' => 'cleanup_stale',
                'title'  => $summary['stale_blocked_sessions'] . ' Pelanggan Terisolir/Cuti Masih Memiliki Sesi Menggantung',
                'detail' => 'Pelanggan berstatus isolir, cuti, atau berhenti terdeteksi masih memiliki sesi radacct terbuka. Putus & bersihkan via CoA PoD.',
                'cta'    => '🧹 Putus Sesi Menggantung',
            ];
        }

        // Detect ODP cluster outages (>= 2 offline customers in same ODP)
        $odpAlerts = [];
        foreach ($odpOfflineTally as $ot) {
            if ($ot['offline'] >= 2) {
                $odpAlerts[] = $ot;
            }
        }
        usort($odpAlerts, static fn (array $a, array $b): int => $b['offline'] <=> $a['offline']);
        if (!empty($odpAlerts)) {
            $top = $odpAlerts[0];
            $smartAlerts[] = [
                'level'  => 'danger',
                'action' => 'filter_odp_' . $top['odp_id'],
                'odp_id' => $top['odp_id'],
                'title'  => "Indikasi Gangguan ODP {$top['odp_code']}: {$top['offline']} Pelanggan Offline Bersamaan",
                'detail' => 'Klik untuk memfilter pelanggan pada ODP tersebut guna pengecekan redaman atau kabel distribusi putus.',
                'cta'    => "Filter {$top['odp_code']} →",
            ];
        }

        if ($summary['low_signal_count'] > 0) {
            $smartAlerts[] = [
                'level'  => 'warning',
                'action' => 'filter_low_signal',
                'title'  => $summary['low_signal_count'] . ' Pelanggan FTTH Redaman Optik Buruk (≤ -25.5 dBm)',
                'detail' => 'Redaman tinggi berisiko memutus sesi PPPoE (LOS / Flapping). Disarankan pengecekan patchcord / ODP.',
                'cta'    => '🔍 Tampilkan Redaman Buruk',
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
        $odpsList = [];
        foreach ($odpSet as $oid => $oname) {
            $odpsList[] = ['id' => $oid, 'name' => $oname];
        }
        $areasList = array_keys($areaSet);
        sort($areasList);

        return [
            'now'         => $now,
            'tab'         => $tab,
            'mode'        => $modeFilter,
            'summary'     => $summary,
            'counts'      => $counts,
            'mode_counts' => $modeCounts,
            'items'       => array_slice($items, 0, 350),
            'total_items' => count($items),
            'smart_alerts'=> $smartAlerts,
            'routers'     => $routersList,
            'packages'    => $packagesList,
            'odps'        => $odpsList,
            'areas'       => $areasList,
        ];
    }

    private function loadCustomerOrFail(int $id): array
    {
        $c = $this->db->queryOne(
            'SELECT c.*, p.name AS package_name, p.speed_down_mbps, p.speed_up_mbps, p.mikrotik_profile, p.rate_limit_str AS pkg_rate_limit,
                    bp.mikrotik_profile AS bonus_profile_name,
                    r.name AS router_name, r.host AS router_host, r.isolir_profile, r.mode AS router_mode
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id
             LEFT JOIN packages bp ON bp.id = c.bonus_hotspot_package_id
             LEFT JOIN routers r ON r.id = c.router_id
             WHERE c.id = :id',
            [':id' => $id]
        );
        if (!$c) {
            throw new \RuntimeException('Pelanggan tidak ditemukan.');
        }
        return $c;
    }

    private function closeUserRadiusSessions(string $username, string $reason, string $now, bool $sendCoa = true): int
    {
        if (trim($username) === '') {
            return 0;
        }
        $openRows = $this->db->query(
            'SELECT radacctid, acctstarttime FROM radacct WHERE LOWER(username) = LOWER(:u) AND acctstoptime IS NULL',
            [':u' => $username]
        );
        if ($sendCoa && $this->radius && !empty($openRows)) {
            $this->radius->sendCoaDisconnect($username, $reason);
        }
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
        return count($openRows);
    }

    private function ensureOpenRadiusSession(array $c, string $username, bool $isHotspot, string $now): array
    {
        $open = $this->db->queryOne(
            'SELECT radacctid, framedipaddress, callingstationid FROM radacct WHERE LOWER(username) = LOWER(:u) AND acctstoptime IS NULL LIMIT 1',
            [':u' => $username]
        );
        if ($open) {
            return [
                'ip'  => (string) ($open['framedipaddress'] ?? ''),
                'mac' => (string) ($open['callingstationid'] ?? ''),
                'created' => false,
            ];
        }

        $nasIp = (string) ($c['router_host'] ?: '103.145.22.1');
        $mac = !$isHotspot && !empty($c['mac_address'])
            ? strtoupper((string) $c['mac_address'])
            : ($isHotspot && !empty($c['mac_address'])
                ? strtoupper((string) $c['mac_address'])
                : sprintf('B4:A5:EF:%02X:%02X:%02X', random_int(16, 240), random_int(16, 240), random_int(16, 240)));
        $ip = !$isHotspot && !empty($c['static_ip'])
            ? (string) $c['static_ip']
            : ($isHotspot ? ('10.5.50.' . random_int(12, 245)) : ('100.64.' . random_int(1, 30) . '.' . random_int(10, 250)));

        $sessPrefix = $isHotspot ? 'HS-' : 'PPP-';
        $this->db->insert('radacct', [
            'acctsessionid'    => $sessPrefix . strtoupper(bin2hex(random_bytes(4))),
            'acctuniqueid'     => bin2hex(random_bytes(8)),
            'username'         => $username,
            'realm'            => $isHotspot ? 'hotspot' : 'pppoe',
            'nasipaddress'     => $nasIp,
            'nasportid'        => $isHotspot ? 'hotspot1' : 'pppoe-out1',
            'nasporttype'      => $isHotspot ? 'Wireless-802.11' : 'Ethernet',
            'acctstarttime'    => $now,
            'acctupdatetime'   => $now,
            'acctstoptime'     => null,
            'acctsessiontime'  => 60,
            'acctinputoctets'  => random_int(800000, 4500000),
            'acctoutputoctets' => random_int(6000000, 42000000),
            'callingstationid' => $mac,
            'framedprotocol'   => $isHotspot ? 'Hotspot' : 'PPP',
            'framedipaddress'  => $ip,
        ]);

        if ($this->radius) {
            $group = $isHotspot
                ? (string) ($c['bonus_profile_name'] ?: ($c['mikrotik_profile'] ?: 'PROF-HS-BONUS'))
                : (string) ($c['mikrotik_profile'] ?: 'PROF-HOME-50M');
            $this->radius->recordAuthAccept($username, $nasIp, $group);
        }

        return ['ip' => $ip, 'mac' => $mac, 'created' => true];
    }

    public function connectCustomer(int $customerId, array $actor, string $target = 'main'): array
    {
        $c = $this->loadCustomerOrFail($customerId);
        if ($c['status'] !== 'active') {
            throw new \RuntimeException("Pelanggan {$c['full_name']} berstatus '{$c['status']}'. Aktifkan / Buka Isolir terlebih dahulu.");
        }
        $target = in_array($target, ['main', 'bonus', 'both'], true) ? $target : 'main';
        $now = date('Y-m-d H:i:s');
        $isHotspotMain = ($c['service_type'] ?? 'pppoe') === 'hotspot';

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            if ($this->radius && !empty($c['pppoe_username'])) {
                $this->radius->syncCustomer($customerId);
            }

            $mainSess = ['ip' => (string) ($c['static_ip'] ?? ''), 'mac' => (string) ($c['mac_address'] ?? '')];
            if ($target === 'main' || $target === 'both') {
                $rx = round(max(4.2, ((float) ($c['speed_down_mbps'] ?? 50)) * (random_int(32, 76) / 100)), 2);
                $tx = round(max(1.4, ((float) ($c['speed_up_mbps'] ?? 20)) * (random_int(24, 62) / 100)), 2);
                $this->db->update('customers', [
                    'is_online'       => 1,
                    'current_rx_mbps' => $rx,
                    'current_tx_mbps' => $tx,
                    'last_seen_at'    => $now,
                ], 'id = :id', [':id' => $customerId]);

                if (!empty($c['pppoe_username'])) {
                    $mainSess = $this->ensureOpenRadiusSession($c, (string) $c['pppoe_username'], $isHotspotMain, $now);
                }
            }

            $bonusSess = null;
            if (($target === 'bonus' || $target === 'both') && !empty($c['bonus_hotspot_enabled']) && !empty($c['bonus_hotspot_username'])) {
                $bonusSess = $this->ensureOpenRadiusSession($c, (string) $c['bonus_hotspot_username'], true, $now);
            } elseif ($target === 'bonus') {
                throw new \RuntimeException('Pelanggan ini belum mengaktifkan Bonus 1 User Hotspot.');
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'CUSTOMER_SESSION_CONNECT',
            "Menghubungkan sesi [{$target}] pelanggan {$c['full_name']} ({$c['pppoe_username']}) — IP: " . ($mainSess['ip'] ?: ($bonusSess['ip'] ?? '-')),
            'customer',
            $customerId
        );

        return ['id' => $customerId, 'target' => $target, 'main' => $mainSess, 'bonus' => $bonusSess];
    }

    public function kickCustomer(int $customerId, array $actor, string $reason = 'Admin-Kick', string $target = 'main'): array
    {
        $c = $this->loadCustomerOrFail($customerId);
        $target = in_array($target, ['main', 'bonus', 'both'], true) ? $target : 'main';
        $now = date('Y-m-d H:i:s');
        $cleanReason = mb_substr(trim($reason) ?: 'Admin-Kick', 0, 120);

        $closedMain = 0;
        $closedBonus = 0;

        if ($target === 'main' || $target === 'both') {
            $uMain = trim((string) ($c['pppoe_username'] ?? ''));
            if ($uMain !== '') {
                $openBefore = $this->db->query(
                    'SELECT radacctid FROM radacct WHERE LOWER(username) = LOWER(:u) AND acctstoptime IS NULL',
                    [':u' => $uMain]
                );
                $closedMain = count($openBefore);
                // Delegate to MikroTikService (handles RADIUS PoD 3799 + Live RouterOS API session removal)
                $this->mikrotik->kickSession($customerId, $this->radius);
                // Ensure acctsessiontime and case-insensitive radacct rows are finalized cleanly
                foreach ($openBefore as $or) {
                    $row = $this->db->queryOne('SELECT acctstarttime FROM radacct WHERE radacctid = :id', [':id' => (int) $or['radacctid']]);
                    $st = !empty($row['acctstarttime']) ? (strtotime((string) $row['acctstarttime']) ?: time()) : time();
                    $this->db->update('radacct', [
                        'acctstoptime'       => $now,
                        'acctupdatetime'     => $now,
                        'acctsessiontime'    => max(0, time() - $st),
                        'acctterminatecause' => $cleanReason,
                    ], 'radacctid = :id', [':id' => (int) $or['radacctid']]);
                }
            }
            $this->db->update('customers', [
                'is_online'       => 0,
                'current_rx_mbps' => 0,
                'current_tx_mbps' => 0,
                'last_seen_at'    => $now,
            ], 'id = :id', [':id' => $customerId]);
        }

        if (($target === 'bonus' || $target === 'both') && !empty($c['bonus_hotspot_username'])) {
            $closedBonus = $this->closeUserRadiusSessions((string) $c['bonus_hotspot_username'], $cleanReason, $now, true);
        } elseif ($target === 'bonus') {
            throw new \RuntimeException('Pelanggan ini tidak memiliki user Hotspot Bonus aktif.');
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'CUSTOMER_SESSION_KICK',
            "Memutus paksa sesi [{$target}] {$c['full_name']} ({$c['pppoe_username']}) — Alasan: {$cleanReason}",
            'customer',
            $customerId
        );

        return [
            'id'           => $customerId,
            'target'       => $target,
            'closed_main'  => $closedMain,
            'closed_bonus' => $closedBonus,
        ];
    }

    public function isolateCustomer(int $customerId, string $reason, array $actor): array
    {
        $c = $this->loadCustomerOrFail($customerId);
        if ($c['status'] === 'terminated') {
            throw new \RuntimeException('Pelanggan sudah berstatus Stop Permanen.');
        }
        $now = date('Y-m-d H:i:s');
        $cleanReason = mb_substr(trim($reason) ?: 'Isolir manual dari Monitor Sesi', 0, 200);
        $res = $this->billing->isolateCustomer($customerId, $actor, $cleanReason);

        // Finalize any lingering radacct rows cleanly
        if (!empty($c['pppoe_username'])) {
            $this->closeUserRadiusSessions((string) $c['pppoe_username'], 'Isolir: ' . $cleanReason, $now, false);
        }
        if (!empty($c['bonus_hotspot_username'])) {
            $this->closeUserRadiusSessions((string) $c['bonus_hotspot_username'], 'Isolir: ' . $cleanReason, $now, false);
        }
        $this->db->update('customers', ['last_seen_at' => $now], 'id = :id', [':id' => $customerId]);

        return $res;
    }

    public function activateCustomer(int $customerId, array $actor): array
    {
        $c = $this->loadCustomerOrFail($customerId);
        $now = date('Y-m-d H:i:s');
        $prev = (string) ($c['status'] ?? 'isolated');

        if ($prev === 'isolated') {
            $res = $this->billing->activateCustomer($customerId, $actor);
        } else {
            $rx = round(max(6.0, ((float) ($c['speed_down_mbps'] ?? 50)) * 0.48), 2);
            $tx = round(max(2.0, ((float) ($c['speed_up_mbps'] ?? 20)) * 0.36), 2);
            $this->db->update('customers', [
                'status'          => 'active',
                'is_online'       => 1,
                'current_rx_mbps' => $rx,
                'current_tx_mbps' => $tx,
                'isolated_at'     => null,
                'suspended_at'    => null,
                'resume_date'     => null,
                'terminated_at'   => null,
                'suspend_reason'  => '',
                'last_seen_at'    => $now,
            ], 'id = :id', [':id' => $customerId]);
            if ($this->radius) {
                $this->radius->syncCustomer($customerId);
            }
            $this->auth->audit(
                (int) ($actor['id'] ?? 0),
                $actor['full_name'] ?? 'Admin',
                'CUSTOMER_ACTIVATE',
                "Aktivasi kembali pelanggan {$c['full_name']} ({$c['customer_code']}) dari status {$prev}",
                'customer',
                $customerId
            );
            $res = ['id' => $customerId, 'status' => 'active'];
        }

        // Open a clean live session for active customer if none exists and ensure online flags persist after PoD re-auth
        $fresh = $this->loadCustomerOrFail($customerId);
        $rx = round(max(6.0, ((float) ($fresh['speed_down_mbps'] ?? 50)) * 0.48), 2);
        $tx = round(max(2.0, ((float) ($fresh['speed_up_mbps'] ?? 20)) * 0.36), 2);
        if (!empty($fresh['pppoe_username'])) {
            $this->ensureOpenRadiusSession($fresh, (string) $fresh['pppoe_username'], ($fresh['service_type'] ?? 'pppoe') === 'hotspot', $now);
        }
        $this->db->update('customers', [
            'is_online'       => 1,
            'current_rx_mbps' => ((float) ($fresh['current_rx_mbps'] ?? 0)) > 0 ? (float) $fresh['current_rx_mbps'] : $rx,
            'current_tx_mbps' => ((float) ($fresh['current_tx_mbps'] ?? 0)) > 0 ? (float) $fresh['current_tx_mbps'] : $tx,
            'last_seen_at'    => $now,
        ], 'id = :id', [':id' => $customerId]);

        return $res;
    }

    public function suspendCustomer(int $customerId, string $reason, string $resumeDate, array $actor): array
    {
        $c = $this->loadCustomerOrFail($customerId);
        if ($c['status'] === 'terminated') {
            throw new \RuntimeException('Pelanggan ini sudah berstatus Stop Permanen.');
        }
        $cleanReason = mb_substr(trim($reason) ?: 'Stop Sementara / Cuti layanan', 0, 250);
        $rd = trim($resumeDate);
        if ($rd !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $rd)) {
            throw new \RuntimeException('Format tanggal aktif kembali harus YYYY-MM-DD.');
        }
        $now = date('Y-m-d H:i:s');

        $this->db->update('customers', [
            'status'          => 'suspended',
            'is_online'       => 0,
            'current_rx_mbps' => 0,
            'current_tx_mbps' => 0,
            'suspend_reason'  => $cleanReason,
            'suspended_at'    => $now,
            'resume_date'     => $rd !== '' ? $rd : null,
            'last_seen_at'    => $now,
        ], 'id = :id', [':id' => $customerId]);

        if ($this->radius) {
            $this->radius->syncCustomer($customerId);
        }
        if (!empty($c['pppoe_username'])) {
            $this->closeUserRadiusSessions((string) $c['pppoe_username'], 'Suspend: ' . $cleanReason, $now, true);
        }
        if (!empty($c['bonus_hotspot_username'])) {
            $this->closeUserRadiusSessions((string) $c['bonus_hotspot_username'], 'Suspend Bonus: ' . $cleanReason, $now, true);
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'CUSTOMER_SUSPEND',
            "Stop Sementara (Cuti) {$c['full_name']} ({$c['customer_code']}) — Alasan: {$cleanReason}",
            'customer',
            $customerId
        );

        return ['id' => $customerId, 'status' => 'suspended', 'resume_date' => $rd ?: null];
    }

    public function resetMacBinding(int $customerId, array $actor): array
    {
        $c = $this->loadCustomerOrFail($customerId);
        $oldMac = (string) ($c['mac_address'] ?? '');
        $this->db->update('customers', ['mac_address' => ''], 'id = :id', [':id' => $customerId]);

        foreach ([$c['pppoe_username'] ?? '', $c['bonus_hotspot_username'] ?? ''] as $u) {
            $uClean = trim((string) $u);
            if ($uClean !== '') {
                $this->db->execute("DELETE FROM radcheck WHERE LOWER(username) = LOWER(:u) AND attribute = 'Calling-Station-Id'", [':u' => $uClean]);
            }
        }
        if ($this->radius) {
            $this->radius->syncCustomer($customerId);
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'CUSTOMER_MAC_RESET',
            "Reset MAC Binding pelanggan {$c['full_name']} ({$c['pppoe_username']}, MAC lama: " . ($oldMac ?: '-') . ')',
            'customer',
            $customerId
        );

        return ['id' => $customerId, 'old_mac' => $oldMac];
    }

    public function updateServiceAndCoa(int $customerId, array $in, array $actor): array
    {
        $c = $this->loadCustomerOrFail($customerId);
        $upd = [];

        if (!empty($in['service_type']) && in_array($in['service_type'], ['pppoe', 'hotspot', 'static', 'dedicated'], true)) {
            $upd['service_type'] = $in['service_type'] === 'static' ? 'dedicated' : (string) $in['service_type'];
        }
        if (!empty($in['package_id'])) {
            $pkg = $this->db->queryOne('SELECT id, name FROM packages WHERE id = :id', [':id' => (int) $in['package_id']]);
            if (!$pkg) {
                throw new \RuntimeException('Paket internet yang dipilih tidak ditemukan.');
            }
            $upd['package_id'] = (int) $pkg['id'];
        }
        if (!empty($in['router_id'])) {
            $rtr = $this->db->queryOne('SELECT id FROM routers WHERE id = :id', [':id' => (int) $in['router_id']]);
            if ($rtr) {
                $upd['router_id'] = (int) $rtr['id'];
            }
        }
        if (array_key_exists('pppoe_password', $in) && trim((string) $in['pppoe_password']) !== '') {
            $pw = trim((string) $in['pppoe_password']);
            if (strlen($pw) < 4) {
                throw new \RuntimeException('Password minimal 4 karakter.');
            }
            $upd['pppoe_password'] = $pw;
        }
        if (array_key_exists('static_ip', $in)) {
            $sip = trim((string) $in['static_ip']);
            if ($sip !== '' && !filter_var($sip, FILTER_VALIDATE_IP)) {
                throw new \RuntimeException('Format IP Static tidak valid.');
            }
            $upd['static_ip'] = $sip;
        }
        if (array_key_exists('mac_address', $in)) {
            $mac = strtoupper(trim((string) $in['mac_address']));
            if ($mac !== '' && !preg_match('/^([0-9A-F]{2}:){5}[0-9A-F]{2}$/', $mac)) {
                throw new \RuntimeException('Format MAC Address harus AA:BB:CC:11:22:33.');
            }
            $upd['mac_address'] = $mac;
            $upd['mac_address_enabled'] = $mac !== '' ? 1 : (int) ($c['mac_address_enabled'] ?? 1);
        }

        if (array_key_exists('bonus_hotspot_enabled', $in)) {
            $bEn = !empty($in['bonus_hotspot_enabled']) && $in['bonus_hotspot_enabled'] !== '0' ? 1 : 0;
            $upd['bonus_hotspot_enabled'] = $bEn;
            if ($bEn === 1) {
                $bUser = trim((string) ($in['bonus_hotspot_username'] ?? ($c['bonus_hotspot_username'] ?? '')));
                if ($bUser === '') {
                    $bUser = 'hs_' . preg_replace('/[^a-z0-9]/i', '', strtolower((string) ($c['pppoe_username'] ?: 'user'))) . random_int(10, 99);
                }
                if (strcasecmp($bUser, (string) ($c['pppoe_username'] ?? '')) === 0) {
                    throw new \RuntimeException('Username Hotspot Bonus tidak boleh sama dengan username utama.');
                }
                $dupC = $this->db->queryOne(
                    'SELECT id FROM customers WHERE (LOWER(pppoe_username) = LOWER(:u) OR LOWER(bonus_hotspot_username) = LOWER(:u2)) AND id != :id LIMIT 1',
                    [':u' => $bUser, ':u2' => $bUser, ':id' => $customerId]
                );
                $dupV = $this->db->queryOne('SELECT id FROM vouchers WHERE LOWER(code) = LOWER(:u) LIMIT 1', [':u' => $bUser]);
                if ($dupC || $dupV) {
                    throw new \RuntimeException("Username Hotspot Bonus '{$bUser}' sudah digunakan oleh akun lain.");
                }
                $bPass = trim((string) ($in['bonus_hotspot_password'] ?? ($c['bonus_hotspot_password'] ?? '')));
                if ($bPass === '') {
                    $bPass = 'HS#' . random_int(1000, 9999);
                } elseif (strlen($bPass) < 4) {
                    throw new \RuntimeException('Password Hotspot Bonus minimal 4 karakter.');
                }
                $upd['bonus_hotspot_username'] = $bUser;
                $upd['bonus_hotspot_password'] = $bPass;
                if (array_key_exists('bonus_hotspot_package_id', $in)) {
                    $upd['bonus_hotspot_package_id'] = !empty($in['bonus_hotspot_package_id']) ? (int) $in['bonus_hotspot_package_id'] : null;
                }
            }
        }

        if (!empty($upd)) {
            $this->db->update('customers', $upd, 'id = :id', [':id' => $customerId]);
        }

        $coaRate = trim((string) ($in['coa_rate_limit'] ?? ''));
        $fresh = $this->loadCustomerOrFail($customerId);

        $radRes = null;
        if ($this->radius && !empty($fresh['pppoe_username'])) {
            $radRes = $this->radius->syncCustomer($customerId);
            if ($coaRate !== '') {
                $this->radius->sendCoaRateChange((string) $fresh['pppoe_username'], mb_substr($coaRate, 0, 60));
            }
        }

        if (!empty($in['kick_after']) && !empty($fresh['pppoe_username'])) {
            $this->closeUserRadiusSessions((string) $fresh['pppoe_username'], 'Profile/Speed Updated', date('Y-m-d H:i:s'), true);
        }

        $this->auth->audit(
            (int) ($actor['id'] ?? 0),
            $actor['full_name'] ?? 'Admin',
            'CUSTOMER_MONITOR_UPDATE',
            "Update layanan/CoA {$fresh['full_name']} ({$fresh['pppoe_username']})" . ($coaRate ? " • CoA Rate: {$coaRate}" : ''),
            'customer',
            $customerId
        );

        return ['id' => $customerId, 'radius' => $radRes, 'coa_rate_limit' => $coaRate ?: null];
    }

    public function cleanupStaleBlockedSessions(array $actor): array
    {
        $now = date('Y-m-d H:i:s');
        $rows = $this->db->query(
            "SELECT DISTINCT c.id, c.customer_code, c.full_name, c.status, c.pppoe_username, c.bonus_hotspot_username, c.is_online
             FROM customers c
             LEFT JOIN radacct a1 ON LOWER(a1.username) = LOWER(c.pppoe_username) AND a1.acctstoptime IS NULL
             LEFT JOIN radacct a2 ON c.bonus_hotspot_username != '' AND LOWER(a2.username) = LOWER(c.bonus_hotspot_username) AND a2.acctstoptime IS NULL
             WHERE c.status IN ('isolated', 'suspended', 'terminated')
               AND (a1.radacctid IS NOT NULL OR a2.radacctid IS NOT NULL OR c.is_online = 1)"
        );

        $cleaned = 0;
        foreach ($rows as $row) {
            if (!empty($row['pppoe_username'])) {
                $this->closeUserRadiusSessions((string) $row['pppoe_username'], 'Blocked-Session-Cleanup', $now, true);
            }
            if (!empty($row['bonus_hotspot_username'])) {
                $this->closeUserRadiusSessions((string) $row['bonus_hotspot_username'], 'Blocked-Session-Cleanup', $now, true);
            }
            if ($this->radius) {
                $this->radius->syncCustomer((int) $row['id']);
            }
            $this->db->update('customers', [
                'is_online'       => 0,
                'current_rx_mbps' => 0,
                'current_tx_mbps' => 0,
                'last_seen_at'    => $now,
            ], 'id = :id', [':id' => (int) $row['id']]);
            $cleaned++;
        }

        if ($cleaned > 0) {
            $this->auth->audit(
                (int) ($actor['id'] ?? 0),
                $actor['full_name'] ?? 'Admin',
                'CUSTOMER_STALE_CLEANUP',
                "Membersihkan {$cleaned} sesi menggantung pada pelanggan berstatus isolir/cuti/berhenti",
                'customer',
                null
            );
        }

        return ['cleaned_count' => $cleaned];
    }

    public function batchAction(array $ids, string $action, array $actor, string $reason = ''): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $x): bool => $x > 0)));
        if (empty($cleanIds)) {
            throw new \RuntimeException('Pilih minimal 1 pelanggan terlebih dahulu.');
        }
        $allowed = ['kick', 'connect', 'isolate', 'activate', 'suspend', 'reset_mac', 'sync_radius'];
        if (!in_array($action, $allowed, true)) {
            throw new \RuntimeException('Aksi massal tidak valid.');
        }

        $okCount = 0;
        $errors = [];
        foreach ($cleanIds as $cid) {
            try {
                match ($action) {
                    'kick'        => $this->kickCustomer($cid, $actor, $reason ?: 'Batch-Kick', 'both'),
                    'connect'     => $this->connectCustomer($cid, $actor, 'main'),
                    'isolate'     => $this->isolateCustomer($cid, $reason ?: 'Isolir Massal Admin', $actor),
                    'activate'    => $this->activateCustomer($cid, $actor),
                    'suspend'     => $this->suspendCustomer($cid, $reason ?: 'Suspend Massal Admin', '', $actor),
                    'reset_mac'   => $this->resetMacBinding($cid, $actor),
                    'sync_radius' => $this->radius ? $this->radius->syncCustomer($cid) : ['ok' => true],
                };
                $okCount++;
            } catch (\Throwable $e) {
                $errors[] = "#{$cid}: " . $e->getMessage();
            }
        }
        if ($okCount === 0) {
            throw new \RuntimeException($errors[0] ?? 'Tidak ada pelanggan yang berhasil diproses.');
        }
        return ['processed' => $okCount, 'errors' => $errors, 'action' => $action];
    }

    public function getCustomerSessionDetail(int $customerId): array
    {
        $c = $this->loadCustomerOrFail($customerId);
        $usernames = array_values(array_filter([
            trim((string) ($c['pppoe_username'] ?? '')),
            !empty($c['bonus_hotspot_username']) ? trim((string) $c['bonus_hotspot_username']) : '',
        ]));

        $sessions = [];
        $authLogs = [];
        $radiusCheck = [];
        $radiusReply = [];
        $radiusGroups = [];

        if (!empty($usernames)) {
            $placeholders = [];
            $params = [];
            foreach ($usernames as $i => $u) {
                $k = ":u{$i}";
                $placeholders[] = "LOWER({$k})";
                $params[$k] = $u;
            }
            $inSql = implode(', ', $placeholders);

            $sessions = $this->db->query(
                "SELECT * FROM radacct WHERE LOWER(username) IN ({$inSql}) ORDER BY CASE WHEN acctstoptime IS NULL THEN 0 ELSE 1 END, radacctid DESC LIMIT 30",
                $params
            );
            $authLogs = $this->db->query(
                "SELECT * FROM radpostauth WHERE LOWER(username) IN ({$inSql}) ORDER BY id DESC LIMIT 25",
                $params
            );
            $radiusCheck = $this->db->query(
                "SELECT * FROM radcheck WHERE LOWER(username) IN ({$inSql}) ORDER BY id ASC",
                $params
            );
            $radiusReply = $this->db->query(
                "SELECT * FROM radreply WHERE LOWER(username) IN ({$inSql}) ORDER BY id ASC",
                $params
            );
            $radiusGroups = $this->db->query(
                "SELECT * FROM radusergroup WHERE LOWER(username) IN ({$inSql}) ORDER BY priority ASC",
                $params
            );
        }

        $unpaidInvoices = $this->db->query(
            "SELECT id, invoice_no, billing_period, due_date, total_amount, paid_amount, status
             FROM invoices
             WHERE customer_id = :cid AND status IN ('unpaid', 'partial', 'overdue')
             ORDER BY due_date ASC LIMIT 10",
            [':cid' => $customerId]
        );

        $c['service_type'] = (($c['service_type'] ?? 'pppoe') === 'dedicated') ? 'static' : ($c['service_type'] ?? 'pppoe');

        return [
            'customer'        => $c,
            'sessions'        => $sessions,
            'auth_logs'       => $authLogs,
            'radcheck'        => $radiusCheck,
            'radreply'        => $radiusReply,
            'radusergroup'    => $radiusGroups,
            'unpaid_invoices' => $unpaidInvoices,
        ];
    }
}
