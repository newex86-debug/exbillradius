<?php
namespace App\Services;

use App\Core\Database;

/**
 * Native Pure-PHP MikroTik RouterOS API Client + Intelligent NOC Simulator
 * Supports real RouterOS v6.43+/v7 API (port 8728) when router mode = 'live',
 * and realistic operational simulation when mode = 'simulator'.
 */
class MikroTikService
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    private static function parseRateToKbps(string $token): int
    {
        if (!preg_match('/^(\d+(?:\.\d+)?)\s*([kKmMgG]?)$/', trim($token), $m)) {
            return 0;
        }
        $n = (float) $m[1];
        return match (strtoupper($m[2])) {
            'G' => (int) round($n * 1000000),
            'M' => (int) round($n * 1000),
            'K' => (int) round($n),
            default => (int) round($n * 1000),
        };
    }

    public static function parseMikrotikDurationToSeconds(string $dur): ?int
    {
        $raw = strtolower(trim($dur));
        if ($raw === '' || $raw === 'unlimited' || $raw === 'forever' || $raw === '0') {
            return 0;
        }
        if (preg_match('/^(\d+):([0-5]?\d):([0-5]?\d)$/', $raw, $hm)) {
            return ((int) $hm[1] * 3600) + ((int) $hm[2] * 60) + (int) $hm[3];
        }
        if (!preg_match_all('/(\d+)\s*(w|d|h|m|s)/', $raw, $matches, PREG_SET_ORDER)) {
            if (ctype_digit($raw)) {
                return (int) $raw;
            }
            return null;
        }
        $consumed = '';
        $total = 0;
        foreach ($matches as $m) {
            $consumed .= $m[0];
            $val = (int) $m[1];
            $total += match ($m[2]) {
                'w' => $val * 604800,
                'd' => $val * 86400,
                'h' => $val * 3600,
                'm' => $val * 60,
                's' => $val,
                default => 0,
            };
        }
        if (preg_replace('/\s+/', '', $consumed) !== preg_replace('/\s+/', '', $raw)) {
            return null;
        }
        return $total > 0 ? $total : null;
    }

    public static function parseRateLimitPair(string $rateStr): ?array
    {
        $raw = preg_replace('/\s+/', ' ', trim($rateStr));
        if ($raw === '') {
            return null;
        }
        $tokens = explode(' ', $raw);
        $basePair = $tokens[0] ?? '';
        if (!preg_match('/^(\d+(?:\.\d+)?)\s*([kKmMgG]?)\s*\/\s*(\d+(?:\.\d+)?)\s*([kKmMgG]?)$/', $basePair, $m)) {
            return null;
        }
        $uUnit = $m[2] !== '' ? (strtolower($m[2]) === 'k' ? 'k' : strtoupper($m[2])) : 'M';
        $dUnit = $m[4] !== '' ? (strtolower($m[4]) === 'k' ? 'k' : strtoupper($m[4])) : 'M';
        $upTok = $m[1] . $uUnit;
        $downTok = $m[3] . $dUnit;
        $upK = self::parseRateToKbps($upTok);
        $downK = self::parseRateToKbps($downTok);
        if ($upK <= 0 || $downK <= 0) {
            return null;
        }
        if (count($tokens) > 6) {
            return null;
        }
        $pairRe = '/^\d+(?:\.\d+)?[kKmMgG]?\/\d+(?:\.\d+)?[kKmMgG]?$/';
        for ($i = 1; $i < count($tokens); $i++) {
            $t = $tokens[$i];
            if ($i === 4) {
                if (!ctype_digit($t) || (int) $t < 1 || (int) $t > 8) {
                    return null;
                }
            } elseif ($i === 3) {
                if (!preg_match('/^\d+\/\d+$/', $t)) {
                    return null;
                }
            } else {
                if (!preg_match($pairRe, $t)) {
                    return null;
                }
            }
        }
        $normalized = count($tokens) > 1
            ? ($upTok . '/' . $downTok . ' ' . implode(' ', array_slice($tokens, 1)))
            : "{$upTok}/{$downTok}";

        return [
            'normalized' => $normalized,
            'is_full' => count($tokens) > 1,
            'up_mbps' => max(1, (int) ceil($upK / 1000)),
            'down_mbps' => max(1, (int) ceil($downK / 1000)),
        ];
    }

    public static function buildRateLimitString(array $pkg): string
    {
        $explicitRate = trim((string) ($pkg['rate_limit_str'] ?? ''));
        if ($explicitRate !== '' && str_contains($explicitRate, ' ')) {
            return $explicitRate;
        }
        $burstRaw = trim((string) ($pkg['burst_limit'] ?? ''));
        if ($explicitRate !== '' && ($burstRaw === '' || $burstRaw === '-')) {
            return $explicitRate;
        }
        $down = max(1, (int) ($pkg['speed_down_mbps'] ?? 30));
        $up = max(1, (int) ($pkg['speed_up_mbps'] ?? 15));
        $base = $explicitRate !== '' ? $explicitRate : "{$up}M/{$down}M";

        if ($burstRaw === '' || $burstRaw === '-') {
            return $base;
        }

        $burstUp = (int) round($up * 1.5);
        $burstDown = (int) round($down * 1.5);
        $burstNorm = "{$burstUp}M/{$burstDown}M";
        if (preg_match('/^(\d+)\s*([kKmMgG]?)\s*\/\s*(\d+)\s*([kKmMgG]?)$/', $burstRaw, $m)) {
            $t1 = $m[1] . strtoupper($m[2] ?: 'M');
            $t2 = $m[3] . strtoupper($m[4] ?: 'M');
            $k1 = self::parseRateToKbps($t1);
            $k2 = self::parseRateToKbps($t2);
            if ($k1 > $k2 && $down > $up) {
                [$t1, $t2] = [$t2, $t1];
                [$k1, $k2] = [$k2, $k1];
            }
            $bUpM = max($up, (int) ceil($k1 / 1000));
            $bDownM = max($down, (int) ceil($k2 / 1000));
            $burstNorm = "{$bUpM}M/{$bDownM}M";
        }

        $threshRaw = trim((string) ($pkg['burst_threshold'] ?? ''));
        if (preg_match('/^(\d+)\s*([kKmMgG]?)\s*\/\s*(\d+)\s*([kKmMgG]?)$/', $threshRaw, $tm)) {
            $tk1 = self::parseRateToKbps($tm[1] . strtoupper($tm[2] ?: 'M'));
            $tk2 = self::parseRateToKbps($tm[3] . strtoupper($tm[4] ?: 'M'));
            if ($tk1 > $tk2 && $down > $up) {
                [$tk1, $tk2] = [$tk2, $tk1];
            }
            $tUpM = max(1, min($up, (int) floor($tk1 / 1000)));
            $tDownM = max(1, min($down, (int) floor($tk2 / 1000)));
            $threshNorm = "{$tUpM}M/{$tDownM}M";
        } else {
            $tUp = max(1, (int) round($up * 0.75));
            $tDown = max(1, (int) round($down * 0.75));
            $threshNorm = "{$tUp}M/{$tDown}M";
        }

        $bTime = trim((string) ($pkg['burst_time'] ?? '16/16'));
        if (!preg_match('/^\d+\/\d+$/', $bTime)) {
            $bTime = '16/16';
        }
        $prio = max(1, min(8, (int) ($pkg['priority'] ?? (($pkg['category'] ?? 'pppoe') === 'dedicated' ? 1 : 8))));

        return "{$base} {$burstNorm} {$threshNorm} {$bTime} {$prio}";
    }

    public function testConnection(array $router): array
    {
        if (($router['mode'] ?? 'simulator') === 'simulator') {
            $active = 0;
            $custRx = 0.0;
            $custTx = 0.0;
            if (!empty($router['id'])) {
                $row = $this->db->queryOne(
                    "SELECT COUNT(*) AS c, COALESCE(SUM(current_rx_mbps), 0) AS srx, COALESCE(SUM(current_tx_mbps), 0) AS stx FROM customers WHERE router_id = :rid AND status = 'active' AND is_online = 1",
                    [':rid' => $router['id']]
                );
                $active = (int) ($row['c'] ?? 0);
                $custRx = (float) ($row['srx'] ?? 0);
                $custTx = (float) ($row['stx'] ?? 0);
            }
            if ($active === 0) {
                $cpu = rand(3, 8);
                $ram = rand(15, 24);
                $rx = 0.0;
                $tx = 0.0;
            } else {
                $cpu = max(8, min(78, (int) ($router['cpu_load'] ?? 22) + rand(-4, 5)));
                $ram = max(20, min(84, (int) ($router['ram_usage'] ?? 38) + rand(-3, 4)));
                $rx = round(max(120, $custRx, (float) ($router['rx_mbps'] ?? 500) + rand(-80, 95)), 2);
                $tx = round(max(45, $custTx, (float) ($router['tx_mbps'] ?? 180) + rand(-30, 40)), 2);
            }

            if (!empty($router['id'])) {
                $lat = (float) rand(10, 40) / 10;
                $this->db->update('routers', [
                    'status' => 'online',
                    'cpu_load' => $cpu,
                    'ram_usage' => $ram,
                    'rx_mbps' => $rx,
                    'tx_mbps' => $tx,
                    'active_sessions' => $active,
                    'last_latency_ms' => $lat,
                    'last_status_note' => 'API terautentikasi (simulasi responsif).',
                    'last_sync' => date('Y-m-d H:i:s'),
                ], 'id = :id', [':id' => $router['id']]);
            }

            return [
                'connected' => true,
                'mode' => 'simulator',
                'identity' => $router['name'],
                'version' => 'RouterOS 7.16.2 (ARM64)',
                'cpu_load' => $cpu,
                'ram_usage' => $ram,
                'rx_mbps' => $rx,
                'tx_mbps' => $tx,
                'latency_ms' => $lat ?? 2.0,
                'message' => "Koneksi ke {$router['name']} ({$router['host']}) berhasil [Mode Simulator NOC].",
            ];
        }

        // Live RouterOS API socket handshake
        $t0 = microtime(true);
        $sock = @fsockopen($router['host'], (int) ($router['api_port'] ?? 8728), $errno, $errstr, 3);
        if (!$sock) {
            if (!empty($router['id'])) {
                $this->db->update('routers', [
                    'status' => 'offline',
                    'last_status_note' => "Koneksi timeout/gagal ({$errstr})",
                    'last_sync' => date('Y-m-d H:i:s'),
                ], 'id = :id', [':id' => $router['id']]);
            }
            return [
                'connected' => false,
                'mode' => 'live',
                'message' => "Gagal terhubung ke RouterOS {$router['host']}:{$router['api_port']} — {$errstr} ({$errno})",
            ];
        }

        stream_set_timeout($sock, 3);
        try {
            $loginResp = $this->talk($sock, ['/login', '=name=' . $router['username'], '=password=' . $router['password']]);
            $ok = false;
            foreach ($loginResp as $line) {
                if (str_starts_with($line, '!done')) {
                    $ok = true;
                }
            }
            if (!$ok) {
                fclose($sock);
                return ['connected' => false, 'mode' => 'live', 'message' => 'Autentikasi RouterOS gagal. Periksa username/password API.'];
            }

            // Pull real hardware telemetry from /system/resource/print & active PPP sessions
            $cpuLoad = (int) ($router['cpu_load'] ?? 0);
            $ramUsage = (int) ($router['ram_usage'] ?? 0);
            $uptime = (string) ($router['uptime'] ?? '—');
            $version = 'RouterOS Live';
            $activeCount = (int) ($router['active_sessions'] ?? 0);

            $resRows = $this->parseRows($this->talk($sock, ['/system/resource/print']));
            if (!empty($resRows[0])) {
                $rr = $resRows[0];
                if (isset($rr['cpu-load'])) {
                    $cpuLoad = max(0, min(100, (int) $rr['cpu-load']));
                }
                if (!empty($rr['total-memory']) && isset($rr['free-memory'])) {
                    $totMem = (float) $rr['total-memory'];
                    $freeMem = (float) $rr['free-memory'];
                    if ($totMem > 0) {
                        $ramUsage = max(0, min(100, (int) round((($totMem - $freeMem) / $totMem) * 100)));
                    }
                }
                if (!empty($rr['uptime'])) {
                    $uptime = (string) $rr['uptime'];
                }
                if (!empty($rr['version'])) {
                    $version = 'RouterOS ' . (string) $rr['version'];
                }
            }

            $pppActives = $this->parseRows($this->talk($sock, ['/ppp/active/print']));
            $hsActives = $this->parseRows($this->talk($sock, ['/ip/hotspot/active/print']));
            $activeCount = count($pppActives) + count($hsActives);

            $latency = round((microtime(true) - $t0) * 1000, 1);
            fclose($sock);

            if (!empty($router['id'])) {
                $upd = [
                    'status' => 'online',
                    'cpu_load' => $cpuLoad,
                    'ram_usage' => $ramUsage,
                    'uptime' => $uptime,
                    'active_sessions' => $activeCount,
                    'last_latency_ms' => $latency,
                    'last_status_note' => "API terautentikasi ({$latency} ms • {$version}).",
                    'last_sync' => date('Y-m-d H:i:s'),
                ];
                $this->db->update('routers', $upd, 'id = :id', [':id' => $router['id']]);
            }

            return [
                'connected' => true,
                'mode' => 'live',
                'identity' => $router['name'],
                'version' => $version,
                'ros_version_detected' => $detectedRosKey,
                'cpu_load' => $cpuLoad,
                'ram_usage' => $ramUsage,
                'uptime' => $uptime,
                'active_sessions' => $activeCount,
                'latency_ms' => $latency,
                'message' => "RouterOS Live API terhubung ({$latency} ms • {$version} • CPU {$cpuLoad}% • RAM {$ramUsage}% • {$activeCount} sesi aktif).",
            ];
        } catch (\Throwable $e) {
            @fclose($sock);
            if (!empty($router['id'])) {
                $this->db->update('routers', [
                    'status' => 'offline',
                    'last_status_note' => 'Error RouterOS API: ' . $e->getMessage(),
                ], 'id = :id', [':id' => $router['id']]);
            }
            return ['connected' => false, 'mode' => 'live', 'message' => 'Error RouterOS API: ' . $e->getMessage()];
        }
    }

    public function syncBackupSecrets(array $router, array $customers): array
    {
        $now = date('Y-m-d H:i:s');
        $eligible = array_values(array_filter($customers, fn (array $c): bool => !empty($c['pppoe_username']) && ($c['status'] ?? '') !== 'terminated'));
        $count = count($eligible);

        if (($router['mode'] ?? 'simulator') === 'live') {
            $sock = @fsockopen((string) $router['host'], (int) ($router['api_port'] ?? 8728), $errno, $errstr, 3);
            if (!$sock) {
                throw new \RuntimeException("Gagal terhubung ke RouterOS {$router['host']}:{$router['api_port']} — {$errstr}");
            }
            stream_set_timeout($sock, 4);
            $loginResp = $this->talk($sock, ['/login', '=name=' . ($router['username'] ?? 'admin'), '=password=' . ($router['password'] ?? '')]);
            $ok = false;
            foreach ($loginResp as $line) {
                if (str_starts_with($line, '!done')) {
                    $ok = true;
                }
            }
            if (!$ok) {
                fclose($sock);
                throw new \RuntimeException('Autentikasi RouterOS gagal saat Sync Backup Secret.');
            }
            $pushed = 0;
            $standbyDisabled = empty($router['local_failover_active']) ? 'yes' : 'no';
            foreach ($eligible as $c) {
                $u = (string) $c['pppoe_username'];
                $p = (string) ($c['pppoe_password'] ?: 'VB#1234');
                $prof = ($c['status'] === 'isolated')
                    ? ($router['isolir_profile'] ?: 'ISOLIR-EXPIRED')
                    : ((string) ($c['mikrotik_profile'] ?: 'default'));
                $isHotspot = ($c['service_type'] ?? 'pppoe') === 'hotspot';
                if ($isHotspot) {
                    $existing = $this->talk($sock, ['/ip/hotspot/user/print', '?name=' . $u]);
                    $eid = $this->extractAttr($existing, '=.id=');
                    if ($eid) {
                        $this->talk($sock, ['/ip/hotspot/user/set', '=.id=' . $eid, '=password=' . $p, '=profile=' . $prof, '=disabled=' . $standbyDisabled, '=comment=VizBill-Standby-Backup']);
                    } else {
                        $this->talk($sock, ['/ip/hotspot/user/add', '=name=' . $u, '=password=' . $p, '=profile=' . $prof, '=disabled=' . $standbyDisabled, '=comment=VizBill-Standby-Backup']);
                    }
                } else {
                    $existing = $this->talk($sock, ['/ppp/secret/print', '?name=' . $u]);
                    $eid = $this->extractAttr($existing, '=.id=');
                    if ($eid) {
                        $this->talk($sock, ['/ppp/secret/set', '=.id=' . $eid, '=password=' . $p, '=profile=' . $prof, '=service=pppoe', '=disabled=' . $standbyDisabled, '=comment=VizBill-Standby-Backup']);
                    } else {
                        $this->talk($sock, ['/ppp/secret/add', '=name=' . $u, '=password=' . $p, '=profile=' . $prof, '=service=pppoe', '=disabled=' . $standbyDisabled, '=comment=VizBill-Standby-Backup']);
                    }
                }
                $pushed++;
            }
            fclose($sock);
            $count = $pushed;
        }

        if (!empty($router['id'])) {
            $this->db->update('routers', [
                'backup_synced_count' => $count,
                'backup_last_sync' => $now,
            ], 'id = :id', [':id' => (int) $router['id']]);
        }

        return [
            'ok' => true,
            'synced_count' => $count,
            'backup_last_sync' => $now,
            'mode' => $router['mode'] ?? 'simulator',
            'message' => "Mirror Backup selesai: {$count} secret PPPoE/Hotspot tersimpan standby (disabled) di {$router['name']}.",
        ];
    }

    public function applyLocalFailover(array $router, bool $enableLocal): array
    {
        if (($router['mode'] ?? 'simulator') === 'live') {
            $sock = @fsockopen((string) $router['host'], (int) ($router['api_port'] ?? 8728), $errno, $errstr, 3);
            if (!$sock) {
                throw new \RuntimeException("Gagal terhubung ke RouterOS {$router['host']}:{$router['api_port']} — {$errstr}");
            }
            stream_set_timeout($sock, 4);
            $this->talk($sock, ['/login', '=name=' . ($router['username'] ?? 'admin'), '=password=' . ($router['password'] ?? '')]);
            $flag = $enableLocal ? 'no' : 'yes';
            $pppRows = $this->parseRows($this->talk($sock, ['/ppp/secret/print', '?comment=VizBill-Standby-Backup']));
            foreach ($pppRows as $pr) {
                if (!empty($pr['.id'])) {
                    $this->talk($sock, ['/ppp/secret/set', '=.id=' . $pr['.id'], '=disabled=' . $flag]);
                }
            }
            $hsRows = $this->parseRows($this->talk($sock, ['/ip/hotspot/user/print', '?comment=VizBill-Standby-Backup']));
            foreach ($hsRows as $hr) {
                if (!empty($hr['.id'])) {
                    $this->talk($sock, ['/ip/hotspot/user/set', '=.id=' . $hr['.id'], '=disabled=' . $flag]);
                }
            }
            $this->talk($sock, ['/ppp/aaa/set', '=use-radius=' . ($enableLocal ? 'no' : 'yes')]);
            fclose($sock);
        }

        if (!empty($router['id'])) {
            $this->db->update('routers', [
                'local_failover_active' => $enableLocal ? 1 : 0,
            ], 'id = :id', [':id' => (int) $router['id']]);
        }

        return [
            'ok' => true,
            'local_failover_active' => $enableLocal ? 1 : 0,
            'message' => $enableLocal
                ? "Mode Darurat Lokal AKTIF pada {$router['name']} (PPPoE Secret & Hotspot lokal diaktifkan sementara)."
                : "Router {$router['name']} dikembalikan ke Mode EXRadius Normal (Secret lokal kembali standby disabled).",
        ];
    }

    public function setCustomerProfile(int $customerId, string $profileName, bool $disconnectActive = true): array
    {
        $customer = $this->db->queryOne(
            'SELECT c.*, r.name AS router_name, r.host, r.api_port, r.username AS r_user, r.password AS r_pass, r.mode AS r_mode
             FROM customers c
             LEFT JOIN routers r ON r.id = c.router_id
             WHERE c.id = :id',
            [':id' => $customerId]
        );
        if (!$customer) {
            return ['ok' => false, 'message' => 'Pelanggan tidak ditemukan'];
        }

        $isHotspot = ($customer['service_type'] ?? 'pppoe') === 'hotspot';
        $u = (string) ($customer['pppoe_username'] ?? '');

        if (($customer['r_mode'] ?? 'simulator') === 'live' && !empty($customer['host']) && $u !== '') {
            $sock = @fsockopen($customer['host'], (int) ($customer['api_port'] ?? 8728), $errno, $errstr, 3);
            if ($sock) {
                stream_set_timeout($sock, 3);
                $this->talk($sock, ['/login', '=name=' . $customer['r_user'], '=password=' . $customer['r_pass']]);
                if ($isHotspot) {
                    $hsUsers = $this->talk($sock, ['/ip/hotspot/user/print', '?name=' . $u]);
                    $hsId = $this->extractAttr($hsUsers, '=.id=');
                    if ($hsId) {
                        $this->talk($sock, ['/ip/hotspot/user/set', '=.id=' . $hsId, '=profile=' . $profileName]);
                    }
                    if ($disconnectActive) {
                        $actives = $this->talk($sock, ['/ip/hotspot/active/print', '?user=' . $u]);
                        $activeId = $this->extractAttr($actives, '=.id=');
                        if ($activeId) {
                            $this->talk($sock, ['/ip/hotspot/active/remove', '=.id=' . $activeId]);
                        }
                    }
                } else {
                    $secrets = $this->talk($sock, ['/ppp/secret/print', '?name=' . $u]);
                    $secretId = $this->extractAttr($secrets, '=.id=');
                    if ($secretId) {
                        $this->talk($sock, ['/ppp/secret/set', '=.id=' . $secretId, '=profile=' . $profileName]);
                    }
                    if ($disconnectActive) {
                        $actives = $this->talk($sock, ['/ppp/active/print', '?name=' . $u]);
                        $activeId = $this->extractAttr($actives, '=.id=');
                        if ($activeId) {
                            $this->talk($sock, ['/ppp/active/remove', '=.id=' . $activeId]);
                        }
                    }
                }
                if ($disconnectActive && !empty($customer['bonus_hotspot_enabled']) && !empty($customer['bonus_hotspot_username'])) {
                    $bAct = $this->talk($sock, ['/ip/hotspot/active/print', '?user=' . $customer['bonus_hotspot_username']]);
                    $bActId = $this->extractAttr($bAct, '=.id=');
                    if ($bActId) {
                        $this->talk($sock, ['/ip/hotspot/active/remove', '=.id=' . $bActId]);
                    }
                }
                fclose($sock);
                $lbl = $isHotspot ? 'Hotspot' : 'PPPoE';
                return ['ok' => true, 'mode' => 'live', 'message' => "Profile {$lbl} {$u} diubah ke {$profileName} di {$customer['router_name']}."];
            }
        }

        $lbl = $isHotspot ? 'Hotspot' : 'PPPoE';
        return [
            'ok' => true,
            'mode' => 'simulator',
            'message' => "RouterOS Sync: {$lbl} {$u} → Profile [{$profileName}] di " . ($customer['router_name'] ?? 'Core Router') . ($disconnectActive ? ' (session refreshed)' : ''),
        ];
    }

    public function terminateCustomerOnRouter(int $customerId, string $reason = 'Stop Permanen / Terminasi'): array
    {
        $customer = $this->db->queryOne(
            'SELECT c.*, r.name AS router_name, r.host, r.api_port, r.username AS r_user, r.password AS r_pass, r.mode AS r_mode
             FROM customers c
             LEFT JOIN routers r ON r.id = c.router_id
             WHERE c.id = :id',
            [':id' => $customerId]
        );
        if (!$customer) {
            return ['ok' => false, 'message' => 'Pelanggan tidak ditemukan.'];
        }

        $isHotspot = ($customer['service_type'] ?? 'pppoe') === 'hotspot';
        $u = (string) ($customer['pppoe_username'] ?? '');
        $bonusUser = (string) ($customer['bonus_hotspot_username'] ?? '');
        $routerName = (string) ($customer['router_name'] ?? 'Core Router');

        if (($customer['r_mode'] ?? 'simulator') === 'live' && !empty($customer['host']) && ($u !== '' || $bonusUser !== '')) {
            $sock = @fsockopen($customer['host'], (int) ($customer['api_port'] ?? 8728), $errno, $errstr, 3);
            if ($sock) {
                stream_set_timeout($sock, 3);
                try {
                    $this->talk($sock, ['/login', '=name=' . $customer['r_user'], '=password=' . $customer['r_pass']]);
                    if ($u !== '') {
                        if ($isHotspot) {
                            $hsAct = $this->talk($sock, ['/ip/hotspot/active/print', '?user=' . $u]);
                            if ($actId = $this->extractAttr($hsAct, '=.id=')) {
                                $this->talk($sock, ['/ip/hotspot/active/remove', '=.id=' . $actId]);
                            }
                            $hsUsers = $this->talk($sock, ['/ip/hotspot/user/print', '?name=' . $u]);
                            if ($hsId = $this->extractAttr($hsUsers, '=.id=')) {
                                $this->talk($sock, ['/ip/hotspot/user/set', '=.id=' . $hsId, '=disabled=yes', '=comment=STOP PERMANEN: ' . mb_substr($reason, 0, 80)]);
                            }
                        } else {
                            $pppAct = $this->talk($sock, ['/ppp/active/print', '?name=' . $u]);
                            if ($actId = $this->extractAttr($pppAct, '=.id=')) {
                                $this->talk($sock, ['/ppp/active/remove', '=.id=' . $actId]);
                            }
                            $secrets = $this->talk($sock, ['/ppp/secret/print', '?name=' . $u]);
                            if ($secId = $this->extractAttr($secrets, '=.id=')) {
                                $this->talk($sock, ['/ppp/secret/set', '=.id=' . $secId, '=disabled=yes', '=comment=STOP PERMANEN: ' . mb_substr($reason, 0, 80)]);
                            }
                        }
                    }
                    if ($bonusUser !== '') {
                        $bAct = $this->talk($sock, ['/ip/hotspot/active/print', '?user=' . $bonusUser]);
                        if ($bActId = $this->extractAttr($bAct, '=.id=')) {
                            $this->talk($sock, ['/ip/hotspot/active/remove', '=.id=' . $bActId]);
                        }
                        $bUsr = $this->talk($sock, ['/ip/hotspot/user/print', '?name=' . $bonusUser]);
                        if ($bUsrId = $this->extractAttr($bUsr, '=.id=')) {
                            $this->talk($sock, ['/ip/hotspot/user/set', '=.id=' . $bUsrId, '=disabled=yes', '=comment=STOP PERMANEN']);
                        }
                    }
                    return ['ok' => true, 'mode' => 'live', 'message' => "Akun {$u} diputus & dinonaktifkan permanen pada RouterOS {$routerName}."];
                } catch (\Throwable $e) {
                    return ['ok' => false, 'mode' => 'live', 'message' => "RouterOS live gagal dijangkau ({$e->getMessage()}), RADIUS sudah terhapus."];
                } finally {
                    @fclose($sock);
                }
            }
        }

        return [
            'ok' => true,
            'mode' => 'simulator',
            'message' => "RouterOS Sync: Sesi {$u} diputus & secret lokal dinonaktifkan permanen di {$routerName}.",
        ];
    }

    public function kickSession(int $customerId): array
    {
        $customer = $this->db->queryOne(
            'SELECT c.*, r.name AS router_name, r.host, r.api_port, r.username AS r_user, r.password AS r_pass, r.mode AS r_mode
             FROM customers c
             LEFT JOIN routers r ON r.id = c.router_id
             WHERE c.id = :id',
            [':id' => $customerId]
        );
        if (!$customer) {
            return ['ok' => false, 'message' => 'Pelanggan tidak ditemukan'];
        }

        $channels = [];
        $username = (string) ($customer['pppoe_username'] ?? '');

        // If router is in LIVE RouterOS API mode, remove active PPP/Hotspot session directly
        $liveRemoved = false;
        if (($customer['r_mode'] ?? 'simulator') === 'live' && !empty($customer['host']) && $username !== '') {
            $sock = @fsockopen($customer['host'], (int) ($customer['api_port'] ?? 8728), $errno, $errstr, 3);
            if ($sock) {
                stream_set_timeout($sock, 3);
                try {
                    $this->talk($sock, ['/login', '=name=' . $customer['r_user'], '=password=' . $customer['r_pass']]);
                    $isHotspot = ($customer['service_type'] ?? 'pppoe') === 'hotspot';
                    $printCmd = $isHotspot ? '/ip/hotspot/active/print' : '/ppp/active/print';
                    $removeCmd = $isHotspot ? '/ip/hotspot/active/remove' : '/ppp/active/remove';
                    $queryAttr = $isHotspot ? '?user=' . $username : '?name=' . $username;
                    $actives = $this->talk($sock, [$printCmd, $queryAttr]);
                    $activeId = $this->extractAttr($actives, '=.id=');
                    if ($activeId) {
                        $this->talk($sock, [$removeCmd, '=.id=' . $activeId]);
                        $liveRemoved = true;
                        $channels[] = 'RouterOS Live API';
                    }
                } catch (\Throwable $e) {
                    // Fallback gracefully
                } finally {
                    @fclose($sock);
                }
            }
        }

        $this->db->update('customers', [
            'is_online' => 0,
            'current_rx_mbps' => 0,
            'current_tx_mbps' => 0,
        ], 'id = :id', [':id' => $customerId]);

        $via = $channels ? ' via ' . implode(' + ', $channels) : '';
        return [
            'ok' => true,
            'live_api_removed' => $liveRemoved,
            'message' => "Sesi {$username} berhasil diputus (kicked{$via}).",
        ];
    }

    public function reconnectSession(int $customerId): array
    {
        $customer = $this->db->queryOne(
            'SELECT c.*, p.speed_down_mbps, p.speed_up_mbps FROM customers c LEFT JOIN packages p ON p.id = c.package_id WHERE c.id = :id',
            [':id' => $customerId]
        );
        if (!$customer || $customer['status'] !== 'active') {
            return ['ok' => false, 'message' => 'Hanya pelanggan berstatus Aktif yang dapat direconnect.'];
        }
        $rx = round(max(4.5, ((float) ($customer['speed_down_mbps'] ?? 50)) * (rand(35, 78) / 100)), 2);
        $tx = round(max(1.5, ((float) ($customer['speed_up_mbps'] ?? 20)) * (rand(25, 65) / 100)), 2);
        $this->db->update('customers', [
            'is_online' => 1,
            'current_rx_mbps' => $rx,
            'current_tx_mbps' => $tx,
        ], 'id = :id', [':id' => $customerId]);

        return ['ok' => true, 'message' => "Sesi PPPoE {$customer['pppoe_username']} kembali Online ({$rx} Mbps DL / {$tx} Mbps UL)."];
    }

    public function getLiveTelemetry(): array
    {
        $routers = $this->db->query(
            "SELECT r.*,
                    a.name AS linked_area_name,
                    p.code AS pop_code, p.name AS pop_name,
                    e.full_name AS emp_pic_name, e.position AS emp_pic_role,
                    n.secret AS nas_secret, n.coa_port AS nas_coa_port
             FROM routers r
             LEFT JOIN areas a ON a.id = r.area_id
             LEFT JOIN pops p ON p.id = r.pop_id
             LEFT JOIN employees e ON e.id = r.pic_employee_id
             LEFT JOIN nas n ON n.router_id = r.id
             ORDER BY r.id ASC"
        );
        $totalRx = 0.0;
        $totalTx = 0.0;

        foreach ($routers as &$r) {
            $isSim = ($r['mode'] ?? 'simulator') === 'simulator';
            $cnt = $this->db->queryOne(
                "SELECT COUNT(*) AS total,
                        SUM(CASE WHEN is_online = 1 AND status != 'terminated' THEN 1 ELSE 0 END) AS online_cnt,
                        COALESCE(SUM(CASE WHEN is_online = 1 AND status != 'terminated' THEN current_rx_mbps ELSE 0 END), 0) AS cust_rx,
                        COALESCE(SUM(CASE WHEN is_online = 1 AND status != 'terminated' THEN current_tx_mbps ELSE 0 END), 0) AS cust_tx
                 FROM customers WHERE router_id = :rid AND status != 'terminated'",
                [':rid' => $r['id']]
            );
            $onlineCnt = (int) ($cnt['online_cnt'] ?? 0);
            $custRx = (float) ($cnt['cust_rx'] ?? 0);
            $custTx = (float) ($cnt['cust_tx'] ?? 0);

            if ($r['status'] === 'online') {
                if ($isSim) {
                    if ($onlineCnt === 0) {
                        $r['cpu_load'] = max(3, min(8, (int) ($r['cpu_load'] ?? 5)));
                        $r['ram_usage'] = max(14, min(26, (int) ($r['ram_usage'] ?? 18)));
                        $r['rx_mbps'] = 0.0;
                        $r['tx_mbps'] = 0.0;
                    } else {
                        // Only apply realistic NOC jitter when simulator router actually has active online sessions
                        $r['cpu_load'] = max(9, min(86, (int) ($r['cpu_load'] ?? 22) + rand(-3, 4)));
                        $r['ram_usage'] = max(24, min(88, (int) ($r['ram_usage'] ?? 36) + rand(-2, 2)));
                        $r['rx_mbps'] = round(max(120, $custRx, (float) ($r['rx_mbps'] ?? 450) + rand(-45, 55)), 2);
                        $r['tx_mbps'] = round(max(40, $custTx, (float) ($r['tx_mbps'] ?? 150) + rand(-18, 22)), 2);
                    }
                } else {
                    $r['cpu_load'] = max(0, min(100, (int) ($r['cpu_load'] ?? 0)));
                    $r['ram_usage'] = max(0, min(100, (int) ($r['ram_usage'] ?? 0)));
                    $r['rx_mbps'] = round(max(0, (float) ($r['rx_mbps'] ?? 0)), 2);
                    $r['tx_mbps'] = round(max(0, (float) ($r['tx_mbps'] ?? 0)), 2);
                }
                $totalRx += (float) $r['rx_mbps'];
                $totalTx += (float) $r['tx_mbps'];
            } else {
                $r['cpu_load'] = 0;
                $r['ram_usage'] = 0;
                $r['rx_mbps'] = 0.0;
                $r['tx_mbps'] = 0.0;
            }
            $r['total_customers'] = (int) ($cnt['total'] ?? 0);
            if ($isSim || (int) ($r['active_sessions'] ?? 0) === 0) {
                $r['active_sessions'] = $onlineCnt;
            }
            $odpCnt = (int) ($this->db->queryOne(
                'SELECT COUNT(*) AS c FROM odp_nodes WHERE pop_id = :pid',
                [':pid' => (int) ($r['pop_id'] ?? 1)]
            )['c'] ?? 0);
            $r['total_odps'] = $odpCnt;
            $r['winbox_port'] = (int) ($r['winbox_port'] ?? 8291) ?: 8291;
            $r['area_display'] = trim((string) ($r['linked_area_name'] ?? ''))
                ?: trim((string) ($r['area_name'] ?? ''))
                ?: trim((string) ($r['location'] ?? ''))
                ?: trim((string) ($r['pop_name'] ?? 'Pusat'));
            $r['pic_display_name'] = trim((string) ($r['pic_name'] ?? ''))
                ?: trim((string) ($r['emp_pic_name'] ?? ''))
                ?: 'Admin NOC';
            $r['pic_display_role'] = trim((string) ($r['pic_role'] ?? ''))
                ?: trim((string) ($r['emp_pic_role'] ?? ''))
                ?: 'Admin';
            $r['noc_monitor_source'] = trim((string) ($r['noc_monitor_source'] ?? '')) ?: 'mikrotik_api';
            $r['auto_mirror_backup'] = (int) ($r['auto_mirror_backup'] ?? 0);
            $r['auto_failover'] = (int) ($r['auto_failover'] ?? 0);
            $r['local_failover_active'] = (int) ($r['local_failover_active'] ?? 0);
            $r['backup_synced_count'] = (int) ($r['backup_synced_count'] ?? 0);
            $r['uptime'] = trim((string) ($r['uptime'] ?? '')) ?: '—';
            $r['ros_version'] = trim((string) ($r['ros_version'] ?? '')) ?: 'auto';
            // Security: never leak plaintext RouterOS API password to the browser
            $r['has_password'] = !empty($r['password']);
            unset($r['password']);
        }

        return [
            'timestamp' => date('H:i:s'),
            'total_rx_mbps' => round($totalRx, 2),
            'total_tx_mbps' => round($totalTx, 2),
            'routers' => $routers,
        ];
    }

    private function writeWord($sock, string $word): void
    {
        $len = strlen($word);
        if ($len < 0x80) {
            fwrite($sock, chr($len));
        } elseif ($len < 0x4000) {
            $len |= 0x8000;
            fwrite($sock, chr(($len >> 8) & 0xFF) . chr($len & 0xFF));
        } elseif ($len < 0x200000) {
            $len |= 0xC00000;
            fwrite($sock, chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF));
        } elseif ($len < 0x10000000) {
            $len |= 0xE0000000;
            fwrite($sock, chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF));
        } else {
            fwrite($sock, chr(0xF0) . pack('N', $len));
        }
        fwrite($sock, $word);
    }

    private function readWord($sock): string
    {
        $byte = fread($sock, 1);
        if ($byte === '' || $byte === false) {
            return '';
        }
        $len = ord($byte);
        if (($len & 0x80) === 0x00) {
            $length = $len;
        } elseif (($len & 0xC0) === 0x80) {
            $length = (($len & ~0xC0) << 8) + ord(fread($sock, 1));
        } elseif (($len & 0xE0) === 0xC0) {
            $b = fread($sock, 2);
            if (strlen($b) < 2) return '';
            $length = (($len & ~0xE0) << 16) + (ord($b[0]) << 8) + ord($b[1]);
        } elseif (($len & 0xF0) === 0xE0) {
            $b = fread($sock, 3);
            if (strlen($b) < 3) return '';
            $length = (($len & ~0xF0) << 24) + (ord($b[0]) << 16) + (ord($b[1]) << 8) + ord($b[2]);
        } elseif ($len === 0xF0) {
            $b = fread($sock, 4);
            if (strlen($b) < 4) return '';
            $unpacked = unpack('Nlen', $b);
            $length = (int) ($unpacked['len'] ?? 0);
        } else {
            return '';
        }
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($sock, $length - strlen($data));
            if ($chunk === '' || $chunk === false) {
                break;
            }
            $data .= $chunk;
        }
        return $data;
    }

    private function talk($sock, array $commands): array
    {
        foreach ($commands as $cmd) {
            $this->writeWord($sock, $cmd);
        }
        $this->writeWord($sock, '');

        $responses = [];
        $guard = 0;
        while ($guard++ < 25000) {
            $word = $this->readWord($sock);
            if ($word === '') {
                if (!empty($responses) && (end($responses) === '!done' || str_starts_with((string) end($responses), '!trap'))) {
                    break;
                }
                continue;
            }
            $responses[] = $word;
            if ($word === '!done' || $word === '!fatal') {
                break;
            }
        }
        return $responses;
    }

    public function fetchRouterResources(?int $routerId = null): array
    {
        $profilesMap = [];
        $poolsMap = [];

        // 1. Always collect existing RADIUS / DB packages & radgroupreply entries
        $pkgRows = $this->db->query('SELECT code, name, category, mikrotik_profile, ip_pool, speed_down_mbps, speed_up_mbps FROM packages ORDER BY category ASC, name ASC');
        foreach ($pkgRows as $p) {
            $prof = trim((string) ($p['mikrotik_profile'] ?? ''));
            if ($prof !== '') {
                $profilesMap[$prof] = [
                    'name'       => $prof,
                    'type'       => $p['category'] ?? 'pppoe',
                    'source'     => 'RADIUS / Paket',
                    'rate_limit' => ($p['speed_up_mbps'] ?? 0) . 'M/' . ($p['speed_down_mbps'] ?? 0) . 'M',
                    'pool'       => trim((string) ($p['ip_pool'] ?? '')),
                ];
            }
            $pool = trim((string) ($p['ip_pool'] ?? ''));
            if ($pool !== '' && !isset($poolsMap[$pool])) {
                $poolsMap[$pool] = [
                    'name'     => $pool,
                    'ranges'   => $this->defaultPoolRangeHint($pool),
                    'source'   => 'RADIUS / Paket',
                    'category' => $p['category'] ?? 'pppoe',
                ];
            }
        }

        $radGroups = $this->db->query('SELECT groupname, attribute, value FROM radgroupreply');
        foreach ($radGroups as $rg) {
            $g = trim((string) ($rg['groupname'] ?? ''));
            if ($g !== '' && !isset($profilesMap[$g])) {
                $profilesMap[$g] = [
                    'name'       => $g,
                    'type'       => str_contains(strtoupper($g), 'HS') ? 'hotspot' : (str_contains(strtoupper($g), 'BIZ') ? 'dedicated' : 'pppoe'),
                    'source'     => 'EXRadius',
                    'rate_limit' => '',
                    'pool'       => '',
                ];
            }
            if ($g !== '' && ($rg['attribute'] ?? '') === 'Mikrotik-Rate-Limit') {
                $profilesMap[$g]['rate_limit'] = (string) $rg['value'];
            }
            if (($rg['attribute'] ?? '') === 'Framed-Pool') {
                $pv = trim((string) $rg['value']);
                if ($g !== '' && isset($profilesMap[$g])) {
                    $profilesMap[$g]['pool'] = $pv;
                }
                if ($pv !== '' && !isset($poolsMap[$pv])) {
                    $poolsMap[$pv] = [
                        'name'     => $pv,
                        'ranges'   => $this->defaultPoolRangeHint($pv),
                        'source'   => 'EXRadius',
                        'category' => str_contains(strtoupper($pv), 'HOTSPOT') ? 'hotspot' : (str_contains(strtoupper($pv), 'DEDICATED') ? 'dedicated' : 'pppoe'),
                    ];
                }
            }
        }

        // Baseline standard ISP pools so dropdown is always rich and useful
        $standardPools = [
            ['POOL-PPPOE', '10.10.0.2-10.10.15.254', 'pppoe'],
            ['POOL-HOTSPOT', '10.20.0.2-10.20.7.254', 'hotspot'],
            ['POOL-DEDICATED', '103.145.20.2-103.145.20.254', 'dedicated'],
            ['POOL-ISOLIR', '172.16.99.2-172.16.99.254', 'isolir'],
        ];
        foreach ($standardPools as [$pn, $pr, $pc]) {
            if (!isset($poolsMap[$pn])) {
                $poolsMap[$pn] = [
                    'name'     => $pn,
                    'ranges'   => $pr,
                    'source'   => 'Standar ISP',
                    'category' => $pc,
                ];
            }
        }

        $sourceMode = 'database';
        $routerName = 'Database RADIUS & Paket';
        $message = 'Daftar Profile & IP Pool dimuat dari EXRadius & Paket.';

        if ($routerId && $routerId > 0) {
            $router = $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => $routerId]);
            if ($router) {
                $routerName = (string) $router['name'];
                if (($router['mode'] ?? 'simulator') === 'live' && !empty($router['host'])) {
                    $sock = @fsockopen($router['host'], (int) ($router['api_port'] ?? 8728), $errno, $errstr, 3);
                    if ($sock) {
                        stream_set_timeout($sock, 3);
                        try {
                            $this->talk($sock, ['/login', '=name=' . $router['username'], '=password=' . $router['password']]);
                            $pppRows = $this->parseRows($this->talk($sock, ['/ppp/profile/print']));
                            foreach ($pppRows as $row) {
                                $n = trim((string) ($row['name'] ?? ''));
                                if ($n === '') continue;
                                $profilesMap[$n] = [
                                    'name'       => $n,
                                    'type'       => 'pppoe',
                                    'source'     => 'MikroTik Live (PPP)',
                                    'rate_limit' => (string) ($row['rate-limit'] ?? ''),
                                    'pool'       => (string) ($row['remote-address'] ?? ''),
                                ];
                            }
                            $hsRows = $this->parseRows($this->talk($sock, ['/ip/hotspot/user/profile/print']));
                            foreach ($hsRows as $row) {
                                $n = trim((string) ($row['name'] ?? ''));
                                if ($n === '') continue;
                                $profilesMap[$n] = [
                                    'name'       => $n,
                                    'type'       => 'hotspot',
                                    'source'     => 'MikroTik Live (Hotspot)',
                                    'rate_limit' => (string) ($row['rate-limit'] ?? ''),
                                    'pool'       => (string) ($row['address-pool'] ?? ''),
                                ];
                            }
                            $poolRows = $this->parseRows($this->talk($sock, ['/ip/pool/print']));
                            foreach ($poolRows as $row) {
                                $n = trim((string) ($row['name'] ?? ''));
                                if ($n === '') continue;
                                $poolsMap[$n] = [
                                    'name'     => $n,
                                    'ranges'   => (string) ($row['ranges'] ?? '-'),
                                    'source'   => 'MikroTik Live',
                                    'category' => str_contains(strtoupper($n), 'HS') || str_contains(strtoupper($n), 'HOTSPOT') ? 'hotspot' : 'pppoe',
                                ];
                            }
                            fclose($sock);
                            $sourceMode = 'live';
                            $message = "Berhasil menarik Profile & IP Pool langsung dari {$routerName} (RouterOS Live API).";
                        } catch (\Throwable $e) {
                            @fclose($sock);
                            $sourceMode = 'live_fallback';
                            $message = "Koneksi API {$routerName} gagal ({$e->getMessage()}), menampilkan daftar dari EXRadius/DB.";
                        }
                    } else {
                        $sourceMode = 'live_fallback';
                        $message = "Router {$routerName} ({$router['host']}) tidak terjangkau, menampilkan daftar dari EXRadius/DB.";
                    }
                } else {
                    // Simulator mode: add router-specific realistic pools & isolir profile
                    $tag = strtoupper(preg_replace('/[^A-Z0-9]/', '', substr((string) $router['location'], 0, 5))) ?: 'POP';
                    $simPools = [
                        ["POOL-PPPOE-{$tag}", "10.{$routerId}0.0.2-10.{$routerId}0.15.254", 'pppoe'],
                        ["POOL-HOTSPOT-{$tag}", "10.{$routerId}2.0.2-10.{$routerId}2.7.254", 'hotspot'],
                        ["POOL-DEDICATED-{$tag}", "103.145.{$routerId}0.2-103.145.{$routerId}0.254", 'dedicated'],
                    ];
                    foreach ($simPools as [$pn, $pr, $pc]) {
                        $poolsMap[$pn] = [
                            'name'     => $pn,
                            'ranges'   => $pr,
                            'source'   => "MikroTik ({$routerName})",
                            'category' => $pc,
                        ];
                    }
                    $isolir = trim((string) ($router['isolir_profile'] ?? 'ISOLIR-EXPIRED'));
                    if ($isolir !== '' && !isset($profilesMap[$isolir])) {
                        $profilesMap[$isolir] = [
                            'name'       => $isolir,
                            'type'       => 'isolir',
                            'source'     => "MikroTik ({$routerName})",
                            'rate_limit' => '128k/128k',
                            'pool'       => 'POOL-ISOLIR',
                        ];
                    }
                    $sourceMode = 'simulator';
                    $message = "Sinkronisasi Profile & IP Pool dari {$routerName} berhasil [Mode Simulator + EXRadius].";
                }
            }
        }

        return [
            'source'      => $sourceMode,
            'router_name' => $routerName,
            'message'     => $message,
            'profiles'    => array_values($profilesMap),
            'pools'       => array_values($poolsMap),
        ];
    }

    private function defaultPoolRangeHint(string $poolName): string
    {
        $u = strtoupper($poolName);
        if (str_contains($u, 'HOTSPOT') || str_contains($u, 'HS')) return '10.20.0.2-10.20.7.254';
        if (str_contains($u, 'DEDICATED') || str_contains($u, 'BIZ')) return '103.145.20.2-103.145.20.254';
        if (str_contains($u, 'ISOLIR')) return '172.16.99.2-172.16.99.254';
        return '10.10.0.2-10.10.15.254';
    }

    private function parseRows(array $words): array
    {
        $rows = [];
        $cur = null;
        foreach ($words as $w) {
            if ($w === '!re') {
                if ($cur !== null) {
                    $rows[] = $cur;
                }
                $cur = [];
            } elseif ($w === '!done' || $w === '!trap' || $w === '!fatal') {
                if ($cur !== null) {
                    $rows[] = $cur;
                    $cur = null;
                }
            } elseif ($cur !== null && str_starts_with($w, '=')) {
                $pos = strpos($w, '=', 1);
                if ($pos !== false) {
                    $k = substr($w, 1, $pos - 1);
                    $v = substr($w, $pos + 1);
                    $cur[$k] = $v;
                }
            }
        }
        if ($cur !== null) {
            $rows[] = $cur;
        }
        return $rows;
    }

    /**
     * Pull PPPoE profiles/secrets & Hotspot profiles/users live from RouterOS API for migration.
     *
     * @return list<array<string, mixed>>
     */
    public function pullLiveInventory(array $router, string $entity): array
    {
        if (($router['mode'] ?? 'simulator') === 'simulator') {
            throw new \RuntimeException("Router '{$router['name']}' masih dalam mode Simulator. Untuk tarik data asli, aktifkan mode Live RouterOS API di Data Router Mikrotik atau gunakan file backup .rsc / CSV / EXRadius SQL.");
        }

        $sock = @fsockopen($router['host'], (int) ($router['api_port'] ?? 8728), $errno, $errstr, 5);
        if (!$sock) {
            throw new \RuntimeException("Gagal terhubung ke RouterOS {$router['host']}:{$router['api_port']} — {$errstr} ({$errno})");
        }

        stream_set_timeout($sock, 8);
        try {
            $loginResp = $this->talk($sock, ['/login', '=name=' . $router['username'], '=password=' . $router['password']]);
            $ok = false;
            foreach ($loginResp as $line) {
                if (str_starts_with($line, '!done')) {
                    $ok = true;
                }
            }
            if (!$ok) {
                throw new \RuntimeException('Autentikasi API RouterOS gagal. Periksa username/password router.');
            }

            $out = [];
            if ($entity === 'packages') {
                foreach ($this->parseRows($this->talk($sock, ['/ppp/profile/print'])) as $r) {
                    $nm = trim((string) ($r['name'] ?? ''));
                    if ($nm === '' || in_array(strtolower($nm), ['default', 'default-encryption'], true)) {
                        continue;
                    }
                    $out[] = [
                        'name' => $nm,
                        'mikrotik_profile' => $nm,
                        'category' => 'pppoe',
                        'rate_limit' => (string) ($r['rate-limit'] ?? ''),
                        'ip_pool' => (string) ($r['remote-address'] ?? 'POOL-PPPOE'),
                        'price' => 0,
                        'shared_users' => 1,
                    ];
                }
                foreach ($this->parseRows($this->talk($sock, ['/ip/hotspot/user/profile/print'])) as $r) {
                    $nm = trim((string) ($r['name'] ?? ''));
                    if ($nm === '' || strtolower($nm) === 'default') {
                        continue;
                    }
                    $out[] = [
                        'name' => $nm,
                        'mikrotik_profile' => $nm,
                        'category' => 'hotspot',
                        'rate_limit' => (string) ($r['rate-limit'] ?? ''),
                        'ip_pool' => (string) ($r['address-pool'] ?? 'POOL-HOTSPOT'),
                        'price' => 0,
                        'shared_users' => max(1, (int) ($r['shared-users'] ?? 1)),
                    ];
                }
            } elseif ($entity === 'vouchers') {
                foreach ($this->parseRows($this->talk($sock, ['/ip/hotspot/user/print'])) as $r) {
                    $u = trim((string) ($r['name'] ?? ''));
                    if ($u === '' || str_starts_with($u, 'default-trial')) {
                        continue;
                    }
                    $p = (string) ($r['password'] ?? $u);
                    $out[] = [
                        'code' => $u,
                        'password' => $p,
                        'package_name' => (string) ($r['profile'] ?? 'Hotspot'),
                        'validity_hours' => 24,
                        'status' => (($r['disabled'] ?? 'false') === 'true') ? 'expired' : 'unused',
                        'notes' => (string) ($r['comment'] ?? 'Tarik Live MikroTik'),
                    ];
                }
            } else {
                foreach ($this->parseRows($this->talk($sock, ['/ppp/secret/print'])) as $r) {
                    $u = trim((string) ($r['name'] ?? ''));
                    if ($u === '') {
                        continue;
                    }
                    $cmt = trim((string) ($r['comment'] ?? ''));
                    $out[] = [
                        'full_name' => $cmt !== '' ? $cmt : $u,
                        'pppoe_username' => $u,
                        'pppoe_password' => (string) ($r['password'] ?? ''),
                        'service_type' => (!empty($r['remote-address']) ? 'dedicated' : 'pppoe'),
                        'package_name' => (string) ($r['profile'] ?? 'Default'),
                        'static_ip' => (string) ($r['remote-address'] ?? ''),
                        'mac_address' => (string) ($r['caller-id'] ?? ''),
                        'status' => (($r['disabled'] ?? 'false') === 'true') ? 'isolated' : 'active',
                        'notes' => $cmt,
                    ];
                }
                foreach ($this->parseRows($this->talk($sock, ['/ip/hotspot/user/print'])) as $r) {
                    $u = trim((string) ($r['name'] ?? ''));
                    if ($u === '' || str_starts_with($u, 'default-trial')) {
                        continue;
                    }
                    $cmt = trim((string) ($r['comment'] ?? ''));
                    $out[] = [
                        'full_name' => $cmt !== '' ? $cmt : $u,
                        'pppoe_username' => $u,
                        'pppoe_password' => (string) ($r['password'] ?? $u),
                        'service_type' => 'hotspot',
                        'package_name' => (string) ($r['profile'] ?? 'Hotspot'),
                        'static_ip' => (string) ($r['address'] ?? ''),
                        'mac_address' => (string) ($r['mac-address'] ?? ''),
                        'status' => (($r['disabled'] ?? 'false') === 'true') ? 'isolated' : 'active',
                        'notes' => $cmt,
                    ];
                }
            }
            return $out;
        } finally {
            @fclose($sock);
        }
    }

    public function pingFromRouter(array $router, string $targetIp, int $count = 4): array
    {
        $count = max(1, min(10, $count));
        if (($router['mode'] ?? 'simulator') === 'live' && !empty($router['host'])) {
            $sock = @fsockopen($router['host'], (int) ($router['api_port'] ?? 8728), $errno, $errstr, 3);
            if (!$sock) {
                return [
                    'ok' => false,
                    'mode' => 'live',
                    'message' => "Gagal koneksi API RouterOS {$router['host']}:{$router['api_port']} ({$errstr})",
                    'sent' => $count,
                    'received' => 0,
                    'packet_loss' => 100,
                    'samples' => [],
                ];
            }
            stream_set_timeout($sock, 5);
            try {
                $loginResp = $this->talk($sock, ['/login', '=name=' . $router['username'], '=password=' . $router['password']]);
                $okLogin = false;
                foreach ($loginResp as $line) {
                    if (str_starts_with($line, '!done')) {
                        $okLogin = true;
                    }
                }
                if (!$okLogin) {
                    @fclose($sock);
                    return ['ok' => false, 'mode' => 'live', 'message' => 'Login API RouterOS gagal.', 'sent' => $count, 'received' => 0, 'packet_loss' => 100, 'samples' => []];
                }
                $rows = $this->parseRows($this->talk($sock, ['/ping', '=address=' . $targetIp, '=count=' . $count, '=interval=250ms']));
                @fclose($sock);

                $samples = [];
                $received = 0;
                $avgMs = 0.0;
                foreach ($rows as $row) {
                    $timeStr = (string) ($row['time'] ?? '');
                    $status = (string) ($row['status'] ?? '');
                    $ms = null;
                    if ($timeStr !== '' && preg_match('/^([\d.]+)\s*(ms|us|s)?$/i', trim($timeStr), $m)) {
                        $val = (float) $m[1];
                        $unit = strtolower($m[2] ?? 'ms');
                        if ($unit === 'us') $val /= 1000.0;
                        elseif ($unit === 's') $val *= 1000.0;
                        $ms = round($val, 2);
                        $received++;
                        $avgMs += $ms;
                    }
                    $samples[] = [
                        'seq' => (int) ($row['seq'] ?? count($samples)),
                        'host' => (string) ($row['host'] ?? $targetIp),
                        'time_ms' => $ms,
                        'ttl' => isset($row['ttl']) ? (int) $row['ttl'] : null,
                        'status' => $status !== '' ? $status : ($ms !== null ? 'reply' : 'timeout'),
                    ];
                }
                $sent = max($count, count($samples));
                $loss = $sent > 0 ? round((($sent - $received) / $sent) * 100, 1) : 100.0;
                return [
                    'ok' => $received > 0,
                    'mode' => 'live',
                    'router_name' => (string) ($router['name'] ?? 'RouterOS'),
                    'sent' => $sent,
                    'received' => $received,
                    'packet_loss' => $loss,
                    'avg_ms' => $received > 0 ? round($avgMs / $received, 2) : null,
                    'samples' => $samples,
                    'message' => $received > 0
                        ? "Ping dari {$router['name']} ke {$targetIp}: {$received}/{$sent} reply (avg " . round($avgMs / $received, 2) . " ms)"
                        : "Ping dari {$router['name']} ke {$targetIp}: Request timed out (100% loss)",
                ];
            } catch (\Throwable $e) {
                @fclose($sock);
                return ['ok' => false, 'mode' => 'live', 'message' => 'Error RouterOS ping: ' . $e->getMessage(), 'sent' => $count, 'received' => 0, 'packet_loss' => 100, 'samples' => []];
            }
        }

        // Simulator fallback (clearly labeled)
        $samples = [];
        $sum = 0.0;
        for ($i = 0; $i < $count; $i++) {
            $ms = round(1.4 + (crc32($targetIp . $i) % 35) / 10, 2);
            $sum += $ms;
            $samples[] = ['seq' => $i, 'host' => $targetIp, 'time_ms' => $ms, 'ttl' => 64, 'status' => 'reply'];
        }
        return [
            'ok' => true,
            'mode' => 'simulator',
            'router_name' => (string) ($router['name'] ?? 'Core Simulator'),
            'sent' => $count,
            'received' => $count,
            'packet_loss' => 0.0,
            'avg_ms' => round($sum / $count, 2),
            'samples' => $samples,
            'message' => "Simulasi Ping dari {$router['name']} ke {$targetIp}: {$count}/{$count} reply [Mode Simulator NOC]",
        ];
    }

    public function createOntNatTunnel(array $router, string $targetIp, int $targetPort, int $publicPort, string $comment): array
    {
        $cli = "/ip firewall nat add chain=dstnat protocol=tcp dst-port={$publicPort} action=dst-nat to-addresses={$targetIp} to-ports={$targetPort} comment=\"{$comment}\"";
        if (($router['mode'] ?? 'simulator') === 'live' && !empty($router['host'])) {
            $sock = @fsockopen($router['host'], (int) ($router['api_port'] ?? 8728), $errno, $errstr, 3);
            if (!$sock) {
                return ['ok' => false, 'mode' => 'live', 'cli' => $cli, 'message' => "Gagal koneksi RouterOS {$router['host']}: {$errstr}"];
            }
            stream_set_timeout($sock, 4);
            try {
                $loginResp = $this->talk($sock, ['/login', '=name=' . $router['username'], '=password=' . $router['password']]);
                $okLogin = false;
                foreach ($loginResp as $line) {
                    if (str_starts_with($line, '!done')) {
                        $okLogin = true;
                    }
                }
                if (!$okLogin) {
                    @fclose($sock);
                    return ['ok' => false, 'mode' => 'live', 'cli' => $cli, 'message' => 'Login API RouterOS gagal.'];
                }
                $existing = $this->parseRows($this->talk($sock, ['/ip/firewall/nat/print', '?comment=' . $comment]));
                foreach ($existing as $ex) {
                    if (!empty($ex['.id'])) {
                        $this->talk($sock, ['/ip/firewall/nat/remove', '=.id=' . $ex['.id']]);
                    }
                }
                $addRes = $this->talk($sock, [
                    '/ip/firewall/nat/add',
                    '=chain=dstnat',
                    '=protocol=tcp',
                    '=dst-port=' . $publicPort,
                    '=action=dst-nat',
                    '=to-addresses=' . $targetIp,
                    '=to-ports=' . $targetPort,
                    '=comment=' . $comment,
                ]);
                @fclose($sock);
                foreach ($addRes as $w) {
                    if (str_starts_with($w, '=message=')) {
                        return ['ok' => false, 'mode' => 'live', 'cli' => $cli, 'message' => 'RouterOS NAT Error: ' . substr($w, 9)];
                    }
                }
                return ['ok' => true, 'mode' => 'live', 'cli' => $cli, 'message' => "Rule DST-NAT aktif di {$router['name']} ({$router['host']}:{$publicPort} → {$targetIp}:{$targetPort})."];
            } catch (\Throwable $e) {
                @fclose($sock);
                return ['ok' => false, 'mode' => 'live', 'cli' => $cli, 'message' => 'Error membuat NAT tunnel: ' . $e->getMessage()];
            }
        }
        return ['ok' => true, 'mode' => 'simulator', 'cli' => $cli, 'message' => "Tunnel DST-NAT terdaftar [Mode Simulator] — salin perintah RouterOS jika ingin diterapkan manual."];
    }

    public function removeOntNatTunnel(array $router, string $comment): array
    {
        if (($router['mode'] ?? 'simulator') === 'live' && !empty($router['host']) && $comment !== '') {
            $sock = @fsockopen($router['host'], (int) ($router['api_port'] ?? 8728), $errno, $errstr, 3);
            if ($sock) {
                stream_set_timeout($sock, 3);
                try {
                    $loginResp = $this->talk($sock, ['/login', '=name=' . $router['username'], '=password=' . $router['password']]);
                    $okLogin = false;
                    foreach ($loginResp as $line) {
                        if (str_starts_with($line, '!done')) {
                            $okLogin = true;
                        }
                    }
                    if (!$okLogin) {
                        @fclose($sock);
                        return ['ok' => false, 'mode' => 'live', 'message' => 'Login API RouterOS gagal saat hapus NAT.'];
                    }
                    $rows = $this->parseRows($this->talk($sock, ['/ip/firewall/nat/print', '?comment=' . $comment]));
                    $removed = 0;
                    foreach ($rows as $row) {
                        if (!empty($row['.id'])) {
                            $this->talk($sock, ['/ip/firewall/nat/remove', '=.id=' . $row['.id']]);
                            $removed++;
                        }
                    }
                    @fclose($sock);
                    return ['ok' => true, 'mode' => 'live', 'removed' => $removed, 'message' => "Rule DST-NAT ({$comment}) dihapus dari {$router['name']}."];
                } catch (\Throwable $e) {
                    @fclose($sock);
                    return ['ok' => false, 'mode' => 'live', 'message' => 'Gagal hapus NAT di RouterOS: ' . $e->getMessage()];
                }
            }
        }
        return ['ok' => true, 'mode' => 'simulator', 'removed' => 0, 'message' => "Tunnel NAT ({$comment}) ditutup."];
    }

    private function extractAttr(array $words, string $prefix): ?string
    {
        foreach ($words as $w) {
            if (str_starts_with($w, $prefix)) {
                return substr($w, strlen($prefix));
            }
        }
        return null;
    }
}
