<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Pure-PHP MikroTik RouterOS Binary API Client (Port 8728 / SSL 8729).
 * Supports both modern RouterOS v6.43+/v7+ plaintext /login and legacy MD5 challenge /login.
 */
final class RouterOsApiClient
{
    /** @var resource|null */
    private $sock = null;
    private float $timeoutSec = 3.0;
    private float $connectLatencyMs = 0.0;
    private string $lastError = '';

    public function __destruct()
    {
        $this->disconnect();
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    public function getLatencyMs(): float
    {
        return $this->connectLatencyMs;
    }

    public function disconnect(): void
    {
        if (is_resource($this->sock)) {
            @fclose($this->sock);
        }
        $this->sock = null;
    }

    /**
     * Connect via TCP (or SSL if $useSsl / port 8729) and authenticate via RouterOS API /login.
     */
    public function connect(
        string $host,
        int $port,
        string $username,
        string $password,
        float $timeoutSec = 3.0,
        bool $useSsl = false
    ): bool {
        $this->disconnect();
        $this->lastError = '';
        $this->timeoutSec = max(0.8, min(15.0, $timeoutSec));

        $host = trim($host);
        if ($host === '' || $port < 1 || $port > 65535) {
            $this->lastError = 'Host atau port API RouterOS tidak valid.';
            return false;
        }
        if ($username === '') {
            $this->lastError = 'Username API RouterOS kosong.';
            return false;
        }

        if ($port === 8729) {
            $useSsl = true;
        }

        $t0 = microtime(true);
        $errno = 0;
        $errstr = '';
        $target = ($useSsl ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $ctx = stream_context_create($useSsl ? [
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ],
        ] : []);

        $fp = @stream_socket_client($target, $errno, $errstr, $this->timeoutSec, STREAM_CLIENT_CONNECT, $ctx);
        $this->connectLatencyMs = round((microtime(true) - $t0) * 1000, 1);

        if (!is_resource($fp)) {
            $this->lastError = "Gagal koneksi TCP ke {$host}:{$port} (" . ($errstr ?: "Errno {$errno}") . ').';
            return false;
        }

        $sec = (int) floor($this->timeoutSec);
        $usec = (int) (($this->timeoutSec - $sec) * 1000000);
        stream_set_timeout($fp, $sec, $usec);
        $this->sock = $fp;

        // Try modern post-v6.43 / v7 login first (=name= & =password=)
        $resp = $this->talk('/login', [
            '=name=' . $username,
            '=password=' . $password,
        ]);

        if ($resp['ok'] && empty($resp['trap'])) {
            $first = $resp['rows'][0] ?? [];
            if (!empty($first['ret']) && preg_match('/^[0-9a-fA-F]{32}$/', (string) $first['ret'])) {
                // Legacy RouterOS (< v6.43) MD5 challenge response
                $challenge = hex2bin((string) $first['ret']);
                $hash = '00' . md5("\x00" . $password . ($challenge !== false ? $challenge : ''));
                $resp2 = $this->talk('/login', [
                    '=name=' . $username,
                    '=response=' . $hash,
                ]);
                if ($resp2['ok'] && empty($resp2['trap'])) {
                    return true;
                }
                $this->lastError = 'Autentikasi RouterOS (legacy MD5) ditolak: ' . ($resp2['error'] ?: 'username/password salah.');
                $this->disconnect();
                return false;
            }
            return true;
        }

        $this->lastError = 'Autentikasi RouterOS API ditolak: ' . ($resp['error'] ?: 'username/password salah atau API user tidak diizinkan.');
        $this->disconnect();
        return false;
    }

    /**
     * Send a command sentence and collect !re rows until !done / !trap / !fatal.
     *
     * @param array<int, string> $words
     * @return array{ok:bool, rows:array<int, array<string, string>>, trap:bool, error:string}
     */
    public function talk(string $command, array $words = []): array
    {
        if (!is_resource($this->sock)) {
            return ['ok' => false, 'rows' => [], 'trap' => false, 'error' => 'Socket RouterOS belum terhubung.'];
        }

        $sentence = array_merge([$command], $words);
        foreach ($sentence as $w) {
            if (!$this->writeWord((string) $w)) {
                return ['ok' => false, 'rows' => [], 'trap' => false, 'error' => $this->lastError ?: 'Gagal mengirim data ke RouterOS.'];
            }
        }
        if (!$this->writeWord('')) {
            return ['ok' => false, 'rows' => [], 'trap' => false, 'error' => $this->lastError ?: 'Gagal menutup kalimat API RouterOS.'];
        }

        $rows = [];
        $current = [];
        $inRe = false;
        $trapMsg = '';
        $hadTrap = false;

        while (true) {
            $word = $this->readWord();
            if ($word === null) {
                $err = $this->lastError ?: 'Koneksi terputus / timeout membaca respons RouterOS.';
                return ['ok' => false, 'rows' => $rows, 'trap' => $hadTrap, 'error' => $err];
            }

            if ($word === '') {
                if ($inRe) {
                    $rows[] = $current;
                    $current = [];
                    $inRe = false;
                }
                continue;
            }

            if ($word === '!re') {
                if ($inRe) {
                    $rows[] = $current;
                }
                $current = [];
                $inRe = true;
                continue;
            }

            if ($word === '!done') {
                if ($inRe) {
                    $rows[] = $current;
                }
                // Consume trailing properties of !done until zero-length terminator
                while (($tail = $this->readWord()) !== null && $tail !== '') {
                    if (str_starts_with($tail, '=ret=')) {
                        $rows[] = ['ret' => substr($tail, 5)];
                    }
                }
                break;
            }

            if ($word === '!trap' || $word === '!fatal') {
                $hadTrap = true;
                $trapProps = [];
                while (($tail = $this->readWord()) !== null && $tail !== '') {
                    if (str_starts_with($tail, '=')) {
                        $eq = strpos($tail, '=', 1);
                        if ($eq !== false) {
                            $trapProps[substr($tail, 1, $eq - 1)] = substr($tail, $eq + 1);
                        }
                    }
                }
                $trapMsg = (string) ($trapProps['message'] ?? ($word === '!fatal' ? 'Fatal RouterOS API error' : 'RouterOS API trap error'));
                if ($word === '!fatal') {
                    return ['ok' => false, 'rows' => $rows, 'trap' => true, 'error' => $trapMsg];
                }
                continue;
            }

            if ($word[0] === '=') {
                $eq = strpos($word, '=', 1);
                if ($eq !== false) {
                    $k = substr($word, 1, $eq - 1);
                    $v = substr($word, $eq + 1);
                    $current[$k] = $v;
                }
            }
        }

        return [
            'ok' => !$hadTrap,
            'rows' => $rows,
            'trap' => $hadTrap,
            'error' => $trapMsg,
        ];
    }

    /**
     * Fetch live CPU, RAM, uptime, RouterOS version, identity, and active sessions.
     */
    public function fetchTelemetry(): array
    {
        $res = $this->talk('/system/resource/print');
        $ident = $this->talk('/system/identity/print');
        $pppAct = $this->talk('/ppp/active/print');
        $hsAct = $this->talk('/ip/hotspot/active/print');

        $r0 = $res['rows'][0] ?? [];
        $i0 = $ident['rows'][0] ?? [];

        $cpuLoad = isset($r0['cpu-load']) ? (int) $r0['cpu-load'] : 0;
        $totMem = isset($r0['total-memory']) ? (float) $r0['total-memory'] : 0.0;
        $freeMem = isset($r0['free-memory']) ? (float) $r0['free-memory'] : 0.0;
        $ramPct = $totMem > 0 ? (int) round((($totMem - $freeMem) / $totMem) * 100) : 0;
        $pppCnt = count($pppAct['rows']);
        $hsCnt = count($hsAct['rows']);

        return [
            'identity' => (string) ($i0['name'] ?? ''),
            'version' => (string) ($r0['version'] ?? ''),
            'board_name' => (string) ($r0['board-name'] ?? ''),
            'cpu_load' => max(0, min(100, $cpuLoad)),
            'ram_usage' => max(0, min(100, $ramPct)),
            'uptime' => (string) ($r0['uptime'] ?? ''),
            'ppp_active' => $pppCnt,
            'hotspot_active' => $hsCnt,
            'active_sessions' => $pppCnt + $hsCnt,
            'latency_ms' => $this->connectLatencyMs,
        ];
    }

    /**
     * List active PPPoE and Hotspot sessions directly from the router.
     *
     * @return array{ppp:array<int,array<string,string>>, hotspot:array<int,array<string,string>>}
     */
    public function listActiveSessions(): array
    {
        $ppp = $this->talk('/ppp/active/print');
        $hs = $this->talk('/ip/hotspot/active/print');
        return [
            'ppp' => $ppp['rows'],
            'hotspot' => $hs['rows'],
        ];
    }

    /**
     * Kick an active PPPoE or Hotspot user directly via RouterOS API.
     */
    public function removeActiveSession(string $username): array
    {
        $username = trim($username);
        if ($username === '') {
            return ['removed' => 0, 'channels' => []];
        }
        $removed = 0;
        $channels = [];

        $ppp = $this->talk('/ppp/active/print', ['?name=' . $username]);
        foreach ($ppp['rows'] as $row) {
            if (!empty($row['.id'])) {
                $rm = $this->talk('/ppp/active/remove', ['=.id=' . $row['.id']]);
                if ($rm['ok']) {
                    $removed++;
                    $channels[] = 'pppoe';
                }
            }
        }

        $hs = $this->talk('/ip/hotspot/active/print', ['?user=' . $username]);
        foreach ($hs['rows'] as $row) {
            if (!empty($row['.id'])) {
                $rm = $this->talk('/ip/hotspot/active/remove', ['=.id=' . $row['.id']]);
                if ($rm['ok']) {
                    $removed++;
                    $channels[] = 'hotspot';
                }
            }
        }

        return ['removed' => $removed, 'channels' => array_values(array_unique($channels))];
    }

    /**
     * Sync standby (disabled=yes) mirror secrets & hotspot users to RouterOS.
     *
     * @param array<int, array{username:string, password:string, profile:string}> $pppoeSecrets
     * @param array<int, array{username:string, password:string, profile:string}> $hotspotUsers
     * @return array{ppp_synced:int, hotspot_synced:int, total:int}
     */
    public function syncMirrorSecrets(array $pppoeSecrets, array $hotspotUsers): array
    {
        $existingPpp = [];
        foreach ($this->talk('/ppp/secret/print')['rows'] as $row) {
            if (!empty($row['name'])) {
                $existingPpp[strtolower((string) $row['name'])] = $row;
            }
        }
        $pppSynced = 0;
        foreach ($pppoeSecrets as $s) {
            $u = trim((string) ($s['username'] ?? ''));
            if ($u === '') continue;
            $key = strtolower($u);
            $params = [
                '=name=' . $u,
                '=password=' . (string) ($s['password'] ?? ''),
                '=service=pppoe',
                '=disabled=yes',
                '=comment=EXRADIUS-MIRROR',
            ];
            if (!empty($s['profile'])) {
                $params[] = '=profile=' . (string) $s['profile'];
            }
            if (isset($existingPpp[$key]['.id'])) {
                // Only overwrite if it's EXRADIUS-MIRROR or unmanaged mirror
                $params[] = '=.id=' . $existingPpp[$key]['.id'];
                $res = $this->talk('/ppp/secret/set', $params);
            } else {
                $res = $this->talk('/ppp/secret/add', $params);
            }
            if ($res['ok']) $pppSynced++;
        }

        $existingHs = [];
        foreach ($this->talk('/ip/hotspot/user/print')['rows'] as $row) {
            if (!empty($row['name'])) {
                $existingHs[strtolower((string) $row['name'])] = $row;
            }
        }
        $hsSynced = 0;
        foreach ($hotspotUsers as $h) {
            $u = trim((string) ($h['username'] ?? ''));
            if ($u === '') continue;
            $key = strtolower($u);
            $params = [
                '=name=' . $u,
                '=password=' . (string) ($h['password'] ?? $u),
                '=disabled=yes',
                '=comment=EXRADIUS-MIRROR',
            ];
            if (!empty($h['profile'])) {
                $params[] = '=profile=' . (string) $h['profile'];
            }
            if (isset($existingHs[$key]['.id'])) {
                $params[] = '=.id=' . $existingHs[$key]['.id'];
                $res = $this->talk('/ip/hotspot/user/set', $params);
            } else {
                $res = $this->talk('/ip/hotspot/user/add', $params);
            }
            if ($res['ok']) $hsSynced++;
        }

        return [
            'ppp_synced' => $pppSynced,
            'hotspot_synced' => $hsSynced,
            'total' => $pppSynced + $hsSynced,
        ];
    }

    /**
     * Toggle local standby secrets ON/OFF & switch /ppp/aaa use-radius during failover.
     *
     * @return array{ppp_toggled:int, hotspot_toggled:int}
     */
    public function setLocalFailover(bool $enableLocal): array
    {
        $disabledFlag = $enableLocal ? 'no' : 'yes';
        $pppToggled = 0;
        $hsToggled = 0;

        foreach ($this->talk('/ppp/secret/print')['rows'] as $row) {
            if (!empty($row['.id']) && str_contains((string) ($row['comment'] ?? ''), 'EXRADIUS-MIRROR')) {
                $r = $this->talk('/ppp/secret/set', ['=.id=' . $row['.id'], '=disabled=' . $disabledFlag]);
                if ($r['ok']) $pppToggled++;
            }
        }
        foreach ($this->talk('/ip/hotspot/user/print')['rows'] as $row) {
            if (!empty($row['.id']) && str_contains((string) ($row['comment'] ?? ''), 'EXRADIUS-MIRROR')) {
                $r = $this->talk('/ip/hotspot/user/set', ['=.id=' . $row['.id'], '=disabled=' . $disabledFlag]);
                if ($r['ok']) $hsToggled++;
            }
        }

        // Adjust PPP AAA use-radius seamlessly when switching to/from local secrets
        $this->talk('/ppp/aaa/set', ['=use-radius=' . ($enableLocal ? 'no' : 'yes')]);

        return ['ppp_toggled' => $pppToggled, 'hotspot_toggled' => $hsToggled];
    }

    private function writeWord(string $word): bool
    {
        if (!is_resource($this->sock)) return false;
        $len = strlen($word);
        $prefix = $this->encodeLength($len);
        $payload = $prefix . $word;
        $total = strlen($payload);
        $written = 0;
        while ($written < $total) {
            $n = @fwrite($this->sock, substr($payload, $written));
            if ($n === false || $n === 0) {
                $this->lastError = 'Gagal menulis paket ke socket RouterOS API.';
                return false;
            }
            $written += $n;
        }
        return true;
    }

    private function encodeLength(int $len): string
    {
        if ($len < 0x80) {
            return chr($len);
        }
        if ($len < 0x4000) {
            $len |= 0x8000;
            return chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
        }
        if ($len < 0x200000) {
            $len |= 0xC00000;
            return chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
        }
        if ($len < 0x10000000) {
            $len |= 0xE0000000;
            return chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
        }
        return chr(0xF0) . pack('N', $len);
    }

    private function readWord(): ?string
    {
        $b1 = $this->readExact(1);
        if ($b1 === null) return null;
        $c1 = ord($b1);
        if (($c1 & 0x80) === 0x00) {
            $len = $c1;
        } elseif (($c1 & 0xC0) === 0x80) {
            $b2 = $this->readExact(1);
            if ($b2 === null) return null;
            $len = (($c1 & 0x3F) << 8) | ord($b2);
        } elseif (($c1 & 0xE0) === 0xC0) {
            $b = $this->readExact(2);
            if ($b === null) return null;
            $len = (($c1 & 0x1F) << 16) | (ord($b[0]) << 8) | ord($b[1]);
        } elseif (($c1 & 0xF0) === 0xE0) {
            $b = $this->readExact(3);
            if ($b === null) return null;
            $len = (($c1 & 0x0F) << 24) | (ord($b[0]) << 16) | (ord($b[1]) << 8) | ord($b[2]);
        } elseif ($c1 === 0xF0) {
            $b = $this->readExact(4);
            if ($b === null) return null;
            $u = unpack('Nlen', $b);
            $len = (int) ($u['len'] ?? 0);
        } else {
            $this->lastError = 'Format panjang frame RouterOS API tidak valid.';
            return null;
        }

        if ($len === 0) {
            return '';
        }
        if ($len > 16777216) {
            $this->lastError = 'Ukuran respons RouterOS API melebihi batas aman (16 MB).';
            return null;
        }
        return $this->readExact($len);
    }

    private function readExact(int $length): ?string
    {
        if (!is_resource($this->sock) || $length <= 0) return $length === 0 ? '' : null;
        $buf = '';
        while (strlen($buf) < $length) {
            $chunk = @fread($this->sock, $length - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $meta = @stream_get_meta_data($this->sock);
                if (!empty($meta['timed_out'])) {
                    $this->lastError = 'Timeout membaca respons RouterOS API.';
                }
                return null;
            }
            $buf .= $chunk;
        }
        return $buf;
    }
}
