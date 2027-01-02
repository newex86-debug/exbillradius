<?php
declare(strict_types=1);

namespace App\Services;

/**
 * EXRadius Enterprise MikroTik RouterOS Script Engine
 * - Universal Auto-Detect (v6.40+ & v7.0–v7.25+) + explicit version presets
 * - Preflight safety guards (ROS version, IPv6 firewall, ONT NAT rule, SNMP community conflict check)
 * - Complete setup: API User (IP-locked), RADIUS + CoA 3799, IP Pool, Hotspot & PPP Profiles,
 *   ISOLIR Web Proxy Redirect (8097) + Firewall Bypass/Drop, Safe Remote ONT (8088 -> 80),
 *   Real VPN Tunnel (SoftEther SSTP/OpenVPN / WireGuard / L2TP) + Scheduler Failover Watchdog,
 *   Multi-WAN (2+ ISP) Smart Routing, and SNMPv3 Read-Only Collector Hardening.
 */
final class MikroTikScriptService
{
    public const DEFAULT_KEY = 'auto';

    /** @var array<string, array{major:int,group:string,label:string,short:string,regex:string,wireguard:bool,note:string}> */
    public const VERSION_META = [
        'auto' => [
            'major' => 0,
            'group' => 'Otomatis (Disarankan)',
            'label' => 'Otomatis — Semua Versi RouterOS v6 & v7 (Cerdas Auto-Detect)',
            'short' => 'Auto v6/v7',
            'regex' => '',
            'wireguard' => true,
            'note' => 'Mendeteksi RouterOS 6.40+ atau 7.x langsung saat script dijalankan.',
        ],
        'v7_16_plus' => [
            'major' => 7,
            'group' => 'Seri RouterOS v7',
            'label' => 'RouterOS v7.15+ – v7.25+ (Message-Authenticator + Syntax Baru)',
            'short' => 'ROS 7.15+',
            'regex' => '^7[.](1[5-9]|[2-9][0-9]|[1-9][0-9][0-9]+)([^0-9]|$)',
            'wireguard' => true,
            'note' => 'Mendukung WireGuard dan verifikasi RADIUS Message-Authenticator pada RouterOS 7.15+.',
        ],
        'v7_13_14' => [
            'major' => 7,
            'group' => 'Seri RouterOS v7',
            'label' => 'RouterOS v7.13 – v7.14.x (Stabil Menengah)',
            'short' => 'ROS 7.13–14',
            'regex' => '^7[.]1[34]([^0-9]|$)',
            'wireguard' => true,
            'note' => 'Cocok untuk RouterOS 7.13 – 7.14.x dengan dukungan WireGuard, SSTP & OpenVPN v7.',
        ],
        'v7_7_12' => [
            'major' => 7,
            'group' => 'Seri RouterOS v7',
            'label' => 'RouterOS v7.7 – v7.12.x (v7 Standar)',
            'short' => 'ROS 7.7–12',
            'regex' => '^7[.]([7-9]|1[0-2])([^0-9]|$)',
            'wireguard' => true,
            'note' => 'Cocok untuk RouterOS 7.7 s/d 7.12.x termasuk fallback SSTP/OpenVPN.',
        ],
        'v7_1_6' => [
            'major' => 7,
            'group' => 'Seri RouterOS v7',
            'label' => 'RouterOS v7.0 – v7.6.x (v7 Awal)',
            'short' => 'ROS 7.0–7.6',
            'regex' => '^7[.][0-6]([^0-9]|$)',
            'wireguard' => true,
            'note' => 'Mendukung WireGuard, SSTP, dan OpenVPN TCP pada RouterOS 7.0 – 7.6.x.',
        ],
        'v6_49_18_plus' => [
            'major' => 6,
            'group' => 'Seri RouterOS v6',
            'label' => 'RouterOS v6.49.18+ (v6 Terakhir)',
            'short' => 'ROS 6.49.18+',
            'regex' => '^6[.](49[.](1[89]|[2-9][0-9]|[1-9][0-9][0-9]+)|[5-9][0-9])([^0-9]|$)',
            'wireguard' => false,
            'note' => 'RouterOS v6 terbaru. Untuk VPN gunakan OpenVPN, SSTP, atau L2TP (tanpa WireGuard).',
        ],
        'v6_49_x' => [
            'major' => 6,
            'group' => 'Seri RouterOS v6',
            'label' => 'RouterOS v6.49 – v6.49.17 (Long-Term)',
            'short' => 'ROS 6.49.x',
            'regex' => '^6[.]49([.]([0-9]|1[0-7])([^0-9]|$)|([^0-9.]|$))',
            'wireguard' => false,
            'note' => 'Cocok untuk RB750Gr3/CCR1009/RB1100 pada cabang Long-Term 6.49.x.',
        ],
        'v6_45_48' => [
            'major' => 6,
            'group' => 'Seri RouterOS v6',
            'label' => 'RouterOS v6.45 – v6.48.x (Klasik LTS)',
            'short' => 'ROS 6.45–48',
            'regex' => '^6[.]4[5-8]([^0-9]|$)',
            'wireguard' => false,
            'note' => 'Cocok untuk router lapangan populer seperti 6.45.9, 6.47.10, dan 6.48.6.',
        ],
        'v6_40_44' => [
            'major' => 6,
            'group' => 'Seri RouterOS v6',
            'label' => 'RouterOS v6.40 – v6.44.x (Legacy)',
            'short' => 'ROS 6.40–44',
            'regex' => '^6[.]4[0-4]([^0-9]|$)',
            'wireguard' => false,
            'note' => 'Kompatibel RouterOS 6.40 – 6.44.x dengan parameter OpenVPN/SSTP legacy.',
        ],
    ];

    /** @var array<string, array{label:string,short:string,desc:string}> */
    public const MULTI_WAN_MODES = [
        'single' => [
            'label' => 'Single WAN (1 ISP Standar)',
            'short' => '1 ISP',
            'desc' => 'Jalur default tunggal tanpa rule routing Multi-WAN.',
        ],
        'failover_pin' => [
            'label' => 'Multi-WAN (2+ ISP): Pinning EXRadius & VPN ke ISP Utama + Auto-Failover',
            'short' => '2+ ISP Failover Pin',
            'desc' => 'Mengunci trafik EXRadius & VPN ke Gateway ISP 1 agar sumber IP stabil, dan otomatis pindah ke ISP 2 / ISP 3 jika ISP 1 putus.',
        ],
        'load_balance_bypass' => [
            'label' => 'Multi-WAN (2+ ISP): Bypass PCC / ECMP Load Balance (Anti-Ganti IP)',
            'short' => '2+ ISP Bypass PCC',
            'desc' => 'Menambahkan rule Mangle prioritas teratas agar Load Balance PCC/ECMP tidak memecah paket UDP RADIUS (1812/1813/3799) & VPN ke 2 ISP berbeda.',
        ],
        'recursive_watchdog' => [
            'label' => 'Multi-WAN (2+ ISP): Recursive Ping Watchdog + Netwatch Tunnel Switch',
            'short' => '2+ ISP Recursive Watchdog',
            'desc' => 'Memantau koneksi internet riil ke DNS publik (1.1.1.1 / 8.8.8.8) & otomatis flush/switch tunnel EXRadius bila modem ISP utama hang.',
        ],
    ];

    public static function normalizeVersionKey(string|int|null $raw, string $fallback = self::DEFAULT_KEY): string
    {
        $val = trim((string) ($raw ?? ''));
        if ($val === '' || $val === 'detect') return $fallback;
        if ($val === '7' || $val === 'v7' || $val === 'v7_15_plus') return 'v7_16_plus';
        if ($val === '6' || $val === 'v6') return 'v6_49_18_plus';
        if (isset(self::VERSION_META[$val])) return $val;
        $detected = self::detectFromVersionString($val);
        return $detected !== '' ? $detected : $fallback;
    }

    /**
     * Extract detected RouterOS version & mapped preset key from status note telemetry (e.g. "ROS 7.16.2 (stable)").
     *
     * @return array{raw:string,key:string,short:string,label:string}|null
     */
    public static function detectMetaFromNote(?string $note): ?array
    {
        $rawNote = trim((string) ($note ?? ''));
        if ($rawNote === '' || !preg_match('/ROS\s+([67]\.\d+(?:\.\d+)?(?:\s*\([^)]+\)|[a-z0-9.\-]+)?)/i', $rawNote, $m)) {
            return null;
        }
        $rawVer = trim($m[1]);
        $key = self::detectFromVersionString($rawVer);
        if ($key === '') {
            return null;
        }
        $meta = self::VERSION_META[$key] ?? self::VERSION_META['auto'];
        return [
            'raw' => $rawVer,
            'key' => $key,
            'short' => $meta['short'],
            'label' => $meta['label'],
        ];
    }

    public static function detectFromVersionString(string $raw): string
    {
        if (!preg_match('/\b([67])\.(\d+)(?:\.(\d+))?/', $raw, $m)) {
            return '';
        }
        $maj = (int) $m[1];
        $min = (int) $m[2];
        $patch = isset($m[3]) ? (int) $m[3] : 0;

        if ($maj === 7) {
            if ($min >= 15) return 'v7_16_plus';
            if ($min >= 13) return 'v7_13_14';
            if ($min >= 7) return 'v7_7_12';
            return 'v7_1_6';
        }
        if ($min >= 49) return ($min > 49 || $patch >= 18) ? 'v6_49_18_plus' : 'v6_49_x';
        if ($min >= 45) return 'v6_45_48';
        return $min >= 40 ? 'v6_40_44' : '';
    }

    public static function versionCatalog(): array
    {
        $out = [];
        foreach (self::VERSION_META as $key => $meta) {
            $out[] = [
                'key' => $key,
                'major' => $meta['major'],
                'group' => $meta['group'],
                'label' => $meta['label'],
                'short' => $meta['short'],
                'wireguard' => $meta['wireguard'],
                'note' => $meta['note'],
            ];
        }
        return $out;
    }

    public static function multiWanCatalog(): array
    {
        $out = [];
        foreach (self::MULTI_WAN_MODES as $k => $m) {
            $out[] = ['key' => $k, 'label' => $m['label'], 'short' => $m['short'], 'desc' => $m['desc']];
        }
        return $out;
    }

    public static function labelFor(string|int|null $key): string
    {
        $k = self::normalizeVersionKey($key, 'auto');
        return self::VERSION_META[$k]['short'] ?? 'Auto';
    }

    /**
     * Render EXRadius RouterOS script for given NAS/Router, version preset, Multi-WAN mode & snippet filter.
     *
     * @param array<string, mixed> $router
     * @param array<string, mixed> $config
     * @param array<string, mixed> $opts
     */
    public function generate(array $router, array $config, string $secret, array $opts = []): array
    {
        $key = self::normalizeVersionKey($opts['ros_version'] ?? ($router['ros_version'] ?? 'auto'), 'auto');
        $meta = self::VERSION_META[$key] ?? self::VERSION_META['auto'];
        $rawWan = (string) ($opts['wan_mode'] ?? ($router['wan_mode'] ?? 'single'));
        $wanMode = isset(self::MULTI_WAN_MODES[$rawWan]) ? $rawWan : 'single';
        $rawSnip = (string) ($opts['snippet_mode'] ?? 'full');
        $snippet = in_array($rawSnip, ['full', 'radius', 'isolir', 'snmp', 'nat_ont', 'vpn_failover', 'multi_wan', 'force'], true) ? $rawSnip : 'full';
        $force = !empty($opts['force']) || $snippet === 'force';
        $snmpEnabled = !array_key_exists('snmp_enabled', $opts) || !empty($opts['snmp_enabled']);
        $snmpIface = $this->sanitizeToken((string) ($opts['snmp_interface'] ?? ''));

        $gw1 = $this->sanitizeToken((string) ($opts['wan_gw_1'] ?? ($router['wan_gw_1'] ?? ''))) ?: '192.168.1.1';
        $gw2 = $this->sanitizeToken((string) ($opts['wan_gw_2'] ?? ($router['wan_gw_2'] ?? ''))) ?: '192.168.2.1';
        $gw3 = $this->sanitizeToken((string) ($opts['wan_gw_3'] ?? ($router['wan_gw_3'] ?? '')));

        $label = $meta['label'];
        $major = (int) $meta['major'];
        $connType = ($router['connection_type'] ?? 'public_ip') === 'vpn' ? 'vpn' : 'public_ip';
        $vpn = $connType === 'vpn';
        $protocol = ($router['vpn_type'] ?? '') ?: 'sstp';

        $publicIp = trim((string) ($config['public_ip'] ?? '157.66.140.29'));
        if (!filter_var($publicIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $publicIp = '157.66.140.29';
        }
        $vpnHost = trim((string) ($config['vpn_host'] ?? $publicIp)) ?: $publicIp;
        if (!filter_var($vpnHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $vpnHost = $publicIp;
        }
        $vpsOverride = trim((string) ($opts['vps_ip'] ?? ''));
        $isPrivateOverride = $vpsOverride !== '' && preg_match('/^(10\.|172\.(1[6-9]|2\d|3[01])\.|192\.168\.|127\.)/', $vpsOverride) === 1;
        $remoteEndpointHost = ($vpsOverride !== '' && filter_var($vpsOverride, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && (!$vpn || !$isPrivateOverride))
            ? $vpsOverride
            : $vpnHost;
        if ($vpn) {
            $defaultVpnGw = $protocol === 'wireguard' ? '10.218.40.1' : '10.218.42.1';
            $server = trim((string) ($config['vpn_ips'][$protocol] ?? $config['vpn_ip'] ?? $defaultVpnGw));
            if ($server === '' || $server === $publicIp || $server === $remoteEndpointHost) {
                $server = $defaultVpnGw;
            }
        } else {
            $server = $vpsOverride !== ''
                ? $vpsOverride
                : (trim((string) ($config['public_ip'] ?? $config['active_server_ip'] ?? '157.66.140.29')) ?: '157.66.140.29');
        }
        $source = trim((string) ($router['nasname'] ?? ''))
            ?: (trim((string) ($router[$vpn ? 'vpn_ip' : 'public_ip'] ?? '')) ?: trim((string) ($router['host'] ?? '')));
        $id = (int) ($router['id'] ?? 0);
        $name = preg_replace('/[\r\n\x00-\x1f]/', ' ', (string) ($router['name'] ?? ($router['shortname'] ?? 'EXRADIUS-ROUTER')));
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $name) ?: 'router');
        $tag = 'EXRADIUS-' . ($id ?: $slug);
        $apiUser = trim((string) ($router['username'] ?? '')) ?: 'exradius_api';
        $apiPass = trim((string) ($router['password'] ?? '')) ?: substr(hash('sha256', $secret . '|' . $name), 0, 14);
        $apiPort = (int) ($router['api_port'] ?? 8728) ?: 8728;
        $authPort = (int) ($config['auth_port'] ?? 1812);
        $acctPort = (int) ($config['acct_port'] ?? 1813);
        $coaPort = (int) ($router['coa_port'] ?? 0) ?: ((int) ($config['coa_port'] ?? 3799) ?: 3799);

        $isolirPool = trim((string) ($config['isolir_pool'] ?? 'POOL-ISOLIR')) ?: 'POOL-ISOLIR';
        $isolirRate = trim((string) ($config['isolir_rate'] ?? '128k/128k')) ?: '128k/128k';
        $isolirUrl = trim((string) ($config['isolir_url'] ?? 'https://ex-radius.com/portal.php?isolir=1'));
        $packages = is_array($config['packages'] ?? null) ? $config['packages'] : [];
        $packageNotice = $packages === []
            ? 'Router ini belum memiliki paket aktif yang terhubung. Script membuat profil standar dan profil isolir.'
            : 'Script menyertakan profil paket aktif yang terhubung ke router ini.';
        $snmpPass = trim((string) ($config['snmp_pass'] ?? substr(hash('sha256', 'snmp|' . $secret), 0, 16)));
        $collectorIps = $this->collectServerIps($config, $server, $publicIp, $vpn);

        $detectedInfo = self::detectMetaFromNote((string) ($router['last_status_note'] ?? ''))
            ?? (!empty($router['detected_ros_raw']) ? self::detectMetaFromNote('ROS ' . (string) $router['detected_ros_raw']) : null);
        $filename = "exradius-{$slug}-" . ($snippet !== 'full' ? $snippet : ($wanMode !== 'single' ? $wanMode : 'script')) . '.rsc';
        $basePayload = [
            'key' => $key,
            'group' => $meta['group'],
            'major' => $major,
            'short' => $meta['short'],
            'label' => $label,
            'version_note' => $meta['note'],
            'detected_ros_raw' => $detectedInfo['raw'] ?? null,
            'detected_ros_key' => $detectedInfo['key'] ?? null,
            'detected_ros_short' => $detectedInfo['short'] ?? null,
            'wan_mode' => $wanMode,
            'wan_mode_label' => self::MULTI_WAN_MODES[$wanMode]['label'],
            'snippet_mode' => $snippet,
            'filename' => $filename,
            'import_cmd' => "/import file-name={$filename}",
        ];

        if ($snippet === 'nat_ont') {
            $script = $this->renderStandaloneHeader($name, $label, 'REMOTE ONT SAFE NAT')
                . "{\n" . $this->indentUnits($this->buildOntUnits($collectorIps)) . "}\n";
            return $basePayload + ['script' => $script, 'notice' => 'Snippet Safe Remote ONT port 8088 (dengan preflight guard) siap tempel di New Terminal Winbox.'];
        }

        if ($snippet === 'isolir') {
            $script = $this->renderStandaloneHeader($name, $label, 'IP POOL, PROFIL PPPOE/HOTSPOT & FILTER + NAT ISOLIR')
                . "{\n" . $this->indentUnits(array_merge(
                    $this->buildPoolAndProfilesUnits($isolirPool, $isolirRate, $packages),
                    $this->buildIsolirUnits($collectorIps, $vpnHost, $isolirUrl, $publicIp)
                )) . "}\n";
            return $basePayload + ['script' => $script, 'notice' => $packageNotice];
        }

        if ($snippet === 'snmp') {
            $script = $this->renderStandaloneHeader($name, $label, 'SNMPv3 READ-ONLY NOC HARDENED')
                . "{\n" . $this->indentUnits(array_merge(
                    [':local exVersion [/system resource get version];'],
                    $this->buildSnmpPreflightUnits($snmpIface, true, $major),
                    $this->buildSnmpV3Units($collectorIps, $snmpPass)
                )) . "}\n";
            return $basePayload + ['script' => $script, 'notice' => 'Snippet SNMPv3 Read-Only (SHA1 + AES) dengan preflight firewall & IPv6 guard siap diterapkan.'];
        }

        if ($snippet === 'multi_wan') {
            $modeUse = $wanMode === 'single' ? 'failover_pin' : $wanMode;
            $script = $this->renderMultiWanSnippet($name, $label, $modeUse, $server, $remoteEndpointHost, $gw1, $gw2, $gw3, $major, $authPort, $acctPort, $coaPort);
            return $basePayload + ['script' => $script, 'notice' => 'Script Multi-WAN (2+ ISP) terpisah siap menjaga jalur RADIUS & VPN tetap stabil.'];
        }

        if ($snippet === 'vpn_failover') {
            $script = $this->renderVpnFailoverSnippet($name, $label, $protocol, $server, $remoteEndpointHost, $source, $gw1, $gw2, $major, $id ?: 1);
            return $basePayload + ['script' => $script, 'notice' => 'Script tunnel VPN & Scheduler Watchdog Failover siap dijalankan secara independen.'];
        }

        if ($vpn) {
            $vpnCredentialsPending = $protocol !== 'wireguard' && (
                trim((string) ($router['vpn_account'] ?? $router['vpn_username'] ?? '')) === ''
                || trim((string) ($router['vpn_password'] ?? '')) === ''
            );
            $vpnError = match (true) {
                $protocol === 'wireguard' && !$meta['wireguard'] => 'WireGuard memerlukan RouterOS v7. Untuk RouterOS v6, pilih SSTP atau OpenVPN.',
                !filter_var($source, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || $source === '0.0.0.0' => 'IP NAS untuk tunnel belum valid. Simpan kembali router untuk menyiapkan alamat VPN.',
                $protocol === 'wireguard' && trim((string) ($config['wireguard_public_key'] ?? '')) === '' => 'Public key WireGuard server belum diatur di Pengaturan Server EXRadius.',
                $vpnCredentialsPending => 'Akun VPN belum siap. Script akan dimuat ulang saat server menyiapkannya.',
                default => null,
            };
            if ($vpnError !== null) {
                return $basePayload + [
                    'script' => ':error ' . $this->literal($vpnError) . ";\n",
                    'notice' => $vpnError,
                    'vpn_credentials_pending' => $vpnCredentialsPending,
                ];
            }
        }

        $units = [
            ':local exVersion [/system resource get version];',
            ':local exIsV7 ($exVersion ~ "^7[.]");',
        ];
        $versionPattern = $meta['regex'] ?: '^([7][.]|6[.]([4-9][0-9])([^0-9]|$))';
        $units[] = ':if (!($exVersion ~ ' . $this->literal($versionPattern) . ')) do={ :error ('
            . $this->literal('Pilih preset ' . $meta['short'] . ' yang sesuai di EXRadius. Versi router: ') . ' . $exVersion) };';
        if ($vpn && $protocol === 'wireguard' && $major === 0) {
            $units[] = ':if (!$exIsV7) do={ :error "WireGuard memerlukan RouterOS v7. Gunakan SSTP atau OpenVPN di RouterOS v6." };';
        }
        $units[] = ':local exServer ' . $this->literal($server) . ';';
        $units[] = ':local exRemoteHost ' . $this->literal($remoteEndpointHost) . ';';
        $units[] = ':local exNas ' . $this->literal($source ?: '0.0.0.0') . ';';
        $units[] = ':local exSecret ' . $this->literal($secret) . ';';
        $units[] = ':local exTag ' . $this->literal($tag) . ';';
        $tunnelUnits = $vpn ? $this->buildVpnAndSchedulerUnits($router, $config, $protocol, $server, $remoteEndpointHost, $source, $id, $major) : [];
        $radiusUnits = $this->buildRadiusUnits($authPort, $acctPort, $coaPort, $force, $vpn, $major);

        if ($snippet === 'radius') {
            $script = $this->renderStandaloneHeader($name, $label, 'VPN & RADIUS') . "{\n"
                . $this->indentUnits(array_merge($units, $tunnelUnits, $radiusUnits)) . "}\n";
            return $basePayload + [
                'script' => $script,
                'notice' => 'Memasang koneksi RADIUS dan tunnel VPN router. Uji login PPPoE atau Hotspot, lalu periksa /radius monitor di terminal.',
            ];
        }

        $units = array_merge($units, $this->buildOntPreflightUnits());
        $units[] = '/system identity set name=' . $this->literal($name) . ';';
        $units[] = '/ip dns set allow-remote-requests=yes;';

        // 1. User API & Collector List (IP-restricted to EXRadius server IPs)
        $units[] = '### 1. USER API EXRADIUS (MONITORING, PROVISIONING, MIRROR BACKUP & AUTO-ISOLIR) ###';
        $units[] = '/ip firewall address-list remove [find list="EXRADIUS-TRUSTED" comment="EXRADIUS SERVER"];';
        foreach ($collectorIps as $cIp) {
            $units[] = '/ip firewall address-list add list="EXRADIUS-TRUSTED" address=' . $this->literal($cIp) . ' comment="EXRADIUS SERVER";';
        }
        $units[] = ':if ([:len [/user group find where name="EXRADIUS-API"]] = 0) do={ /user group add name="EXRADIUS-API" policy=read,write,api,test,sensitive } else={ /user group set [find where name="EXRADIUS-API"] policy=read,write,api,test,sensitive };';
        $apiAllowList = implode(',', array_map(static fn (string $ip): string => $ip . '/32', $collectorIps));
        $units[] = '/user remove [find comment~"EXRadius Core API" and name!=' . $this->literal($apiUser) . '];';
        $units[] = ':if ([:len [/user find where name=' . $this->literal($apiUser) . ']] = 0) do={ /user add name=' . $this->literal($apiUser) . ' password=' . $this->literal($apiPass) . ' group="EXRADIUS-API" address=' . $apiAllowList . ' comment="EXRadius Core API (DONT CHANGE)" } else={ /user set [find where name=' . $this->literal($apiUser) . '] password=' . $this->literal($apiPass) . ' group="EXRADIUS-API" address=' . $apiAllowList . ' comment="EXRadius Core API (DONT CHANGE)" };';
        $units[] = '/ip service set api disabled=no port=' . $apiPort . ';';

        if ($wanMode !== 'single') {
            $units = array_merge($units, $this->buildMultiWanUnits($wanMode, $remoteEndpointHost, $server, $gw1, $gw2, $gw3, $major, $authPort, $acctPort, $coaPort));
        }
        $units = array_merge($units, $tunnelUnits, $radiusUnits);

        // 3 & 4 & 5. IP Pool, Hotspot Profile & User Profiles, PPP Profiles (+ ISOLIR-EXPIRED)
        foreach ($this->buildPoolAndProfilesUnits($isolirPool, $isolirRate, $packages) as $pu) {
            $units[] = $pu;
        }

        // 6. Sistem Isolir (Web Proxy Redirect + Firewall Filter/NAT + Bypass)
        foreach ($this->buildIsolirUnits($collectorIps, $vpnHost, $isolirUrl, $publicIp) as $iu) {
            $units[] = $iu;
        }

        // 7. Remote ONT Safe NAT Helper (tcp 8088 -> 80)
        foreach ($this->buildOntBodyUnits() as $onu) {
            $units[] = $onu;
        }

        // 10. SNMPv3 NOC Read-Only Collector Hardening
        if ($snmpEnabled) {
            $units[] = ':do { ' . implode("\n", array_merge(
                $this->buildSnmpPreflightUnits($snmpIface, true, $major),
                $this->buildSnmpV3Units($collectorIps, $snmpPass)
            )) . ' } on-error={ :put "SNMP dilewati. Periksa konfigurasi SNMP secara terpisah." };';
        }

        $units[] = ':if ($exOntReady) do={ :put ' . $this->literal('=== KONFIGURASI EXRADIUS SELESAI PADA ROUTER ' . $name . ' ===')
            . '; :put "Klik Cek Koneksi EXRadius untuk menguji akses API." } else={ :put "Konfigurasi selesai dengan peringatan ONT. Periksa rule NAT di Winbox." };';

        $intro = "# EXRADIUS ENTERPRISE — {$label}\n"
            . "# Router: {$name} (" . ($vpn ? strtoupper($protocol) . " VPN: {$source}" : "NAS IP: {$source}") . ") | WAN Mode: " . self::MULTI_WAN_MODES[$wanMode]['short'] . "\n"
            . "# Simpan backup router; copy-paste seluruh script ini ke New Terminal Winbox satu kali atau /import file-name={$basePayload['filename']}\n";
        $script = $intro . "{\n" . $this->indentUnits($units) . "}\n";

        $notices = [$meta['note'], $packageNotice];
        if ($wanMode !== 'single') {
            $notices[] = self::MULTI_WAN_MODES[$wanMode]['desc'];
        }
        if ($snmpEnabled) {
            $notices[] = 'Termasuk hardening SNMPv3 NOC (hanya izinkan UDP 161 dari server EXRadius).';
        }
        return $basePayload + [
            'script' => $script,
            'notice' => implode(' ', $notices),
        ];
    }

    private function buildRadiusUnits(int $authPort, int $acctPort, int $coaPort, bool $force, bool $vpn, int $major): array
    {
        $src = $vpn ? '$exNas' : '0.0.0.0';
        $params = 'service=ppp,hotspot address=$exServer secret=$exSecret comment=$exTag disabled=no timeout=3s'
            . " authentication-port={$authPort} accounting-port={$acctPort} src-address={$src}";
        $coaRule = 'chain=input protocol=udp dst-port=' . $coaPort . ' src-address=($exServer . "/32") src-address-list="" action=accept';
        $units = ['### EXRADIUS CLIENT, COA & AAA ###'];
        if ($force) {
            $units[] = '/radius remove [find where comment=$exTag];';
        }
        $units[] = ':local exExisting [/radius find where comment=$exTag];';
        $units[] = ':if ([:len $exExisting] > 1) do={ /radius remove $exExisting; :set exExisting [/radius find where comment=$exTag] };';
        $units[] = ':if ([:len $exExisting] = 0) do={ /radius add ' . $params . ' } else={ /radius set $exExisting ' . $params . ' };';
        if ($major !== 6) {
            $units[] = ':if ($exVersion ~ ' . $this->literal(self::VERSION_META['v7_16_plus']['regex']) . ') do={ :do { '
                . '[[:parse ("/radius set [find where comment=\"" . $exTag . "\"] require-message-auth=yes-for-request-resp")]]'
                . ' } on-error={ :put "Periksa opsi require-message-auth pada entri RADIUS EXRadius." } };';
        }
        $units[] = ':do { :local exRadTop [:pick [/radius find] 0]; :local exRadId [:pick [/radius find where comment=$exTag] 0]; :if ($exRadTop != $exRadId) do={ /radius move $exRadId destination=$exRadTop } } on-error={};';
        $units[] = ':if ([:len [/ip firewall filter find where comment="EXRADIUS COA"]] = 0) do={ /ip firewall filter add '
            . $coaRule . ' comment="EXRADIUS COA" } else={ /ip firewall filter set [find where comment="EXRADIUS COA"] '
            . $coaRule . ' disabled=no };';
        $units[] = $this->moveRuleToTopExpr('/ip firewall filter', 'EXRADIUS COA');
        $units[] = '/radius incoming set accept=yes port=' . $coaPort . ';';
        $units[] = '/ppp aaa set use-radius=yes accounting=yes interim-update=1m;';
        $units[] = ':do { [[:parse "/ip hotspot profile set [find] use-radius=yes radius-accounting=yes radius-interim-update=5m"]] } on-error={ :put "Pengaturan Hotspot dilewati. Periksa paket atau profil Hotspot jika digunakan." };';
        if ($vpn) {
            $units[] = ':if ([/interface get [find where name=$exTunnel] running] = false) do={ :put "VPN masih menyambung. Cek status interface dan log PPP sebelum menguji RADIUS." } else={ '
                . ':local exHasNas false; :foreach exAddr in=[/ip address find where interface=$exTunnel] do={ :local exCidr [:tostr [/ip address get $exAddr address]]; '
                . ':if ([:pick $exCidr 0 [:find $exCidr "/"]] = $exNas) do={ :set exHasNas true } }; '
                . ':if (!$exHasNas) do={ :put ("IP yang diterima VPN berbeda dari IP NAS EXRadius: " . $exNas) } };';
        }
        $units[] = ':put "Uji login PPPoE atau Hotspot, lalu cek /radius monitor pada entri EXRadius.";';
        return $units;
    }

    /**
     * Collect unique server IPv4s for Firewall Bypass, API lock, and SNMP collector ACL.
     *
     * @return array<int, string>
     */
    private function collectServerIps(array $config, string $activeServer, string $publicIp, bool $includeVpnDefaults = false): array
    {
        $cands = [
            $publicIp,
            $activeServer,
            (string) ($config['vpn_ips']['sstp'] ?? ($includeVpnDefaults ? '10.218.42.1' : '')),
            (string) ($config['vpn_ips']['wireguard'] ?? ($includeVpnDefaults ? '10.218.40.1' : '')),
            (string) ($config['vpn_ips']['openvpn'] ?? ''),
        ];
        $valid = [];
        foreach ($cands as $ip) {
            $ip = trim($ip);
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !in_array($ip, $valid, true)) {
                $valid[] = $ip;
            }
        }
        return !empty($valid) ? $valid : ['157.66.140.29'];
    }

    private function buildSnmpPreflightUnits(string $snmpIface, bool $enabled, int $major = 0): array
    {
        $units = [
            ':local exSnmpV6 false;',
            ':do { [[:parse ":local exV6c [:len [/ipv6 firewall filter find]]"]]; :set exSnmpV6 true } on-error={ :set exSnmpV6 false };',
        ];
        if (!$enabled) {
            return $units;
        }
        if ($major !== 7) {
            $units[] = ':if (($exVersion ~ "^6[.]") && (!($exVersion ~ "^6[.](4[6-9]|[5-9][0-9]|[1-9][0-9][0-9]+)([.]|[a-z]| |\$)"))) do={ :put "CATATAN SNMP: Disarankan ROS 6.46+ atau v7 untuk SNMPv3 AES/SHA1." };';
        }
        if ($snmpIface !== '') {
            $units[] = ':if ([:len [/interface find name=' . $this->literal($snmpIface) . ']] = 0) do={ :error ("SNMP dibatalkan: interface uplink ' . str_replace('"', '', $snmpIface) . ' tidak ditemukan.") };';
        }
        $units[] = ':local exSnmpIds [/snmp community find name="exradius-noc"];';
        $units[] = ':if ([:len $exSnmpIds] > 1) do={ :error "SNMP dibatalkan: community exradius-noc duplikat." };';
        $units[] = ':if ([:len $exSnmpIds] = 1) do={ :local exSnmpId [:pick $exSnmpIds 0]; :if ([/snmp community get $exSnmpId comment] != "EXRADIUS SNMPv3") do={ :error "SNMP dibatalkan: community exradius-noc dipakai konfigurasi lain." } };';
        $units[] = ':foreach exSnmpE in=[/ip firewall address-list find list="EXRADIUS-SNMP-COLLECTORS"] do={ :if ([/ip firewall address-list get $exSnmpE comment] != "EXRADIUS SNMPv3") do={ :error "SNMP dibatalkan: address-list EXRADIUS-SNMP-COLLECTORS dipakai konfigurasi lain." } };';
        return $units;
    }

    private function buildOntPreflightUnits(): array
    {
        return [
            ':local exOntNatIds [/ip firewall nat find where comment="EXRadius ONT"];',
            ':local exOntReady true;',
            ':if ([:len $exOntNatIds] > 1) do={ :set exOntReady false; :put "PERINGATAN: rule EXRadius ONT duplikat. Persiapan ONT dilewati; periksa NAT di Winbox." };',
            ':if ([:len $exOntNatIds] = 1) do={ :local exOntId [:pick $exOntNatIds 0]; :if (([/ip firewall nat get $exOntId chain] != "dstnat") || ([/ip firewall nat get $exOntId action] != "dst-nat") || ([/ip firewall nat get $exOntId protocol] != "tcp") || ([/ip firewall nat get $exOntId dst-port] != "8088") || ([/ip firewall nat get $exOntId to-ports] != "80") || ([/ip firewall nat get $exOntId dst-address-type] != "local") || (([/ip firewall nat get $exOntId src-address-list] != "") && ([/ip firewall nat get $exOntId src-address-list] != "EXRADIUS-ONT-ADMINS"))) do={ :set exOntReady false; :put "PERINGATAN: rule EXRadius ONT berbeda dari standar. Persiapan ONT dilewati; periksa NAT di Winbox." } };',
        ];
    }

    private function buildPoolAndProfilesUnits(string $isolirPool, string $isolirRate, array $packages = []): array
    {
        $isIpRange = preg_match('/\d+\.\d+\.\d+\.\d+/', $isolirPool) === 1;
        $isolirPoolName = $isIpRange ? 'POOL-ISOLIR' : ($isolirPool !== '' ? $isolirPool : 'POOL-ISOLIR');
        $isolirPoolRange = ($isIpRange && strpos($isolirPool, '-') !== false) ? $isolirPool : '10.201.0.2-10.201.15.254';

        $units = [];
        $units[] = '### 3. IP POOL PELANGGAN & POOL ISOLIR ###';
        $units[] = ':if ([:len [/ip pool find name="EXRADIUSPOOL"]] = 0) do={ /ip pool add name="EXRADIUSPOOL" ranges=10.200.192.2-10.200.207.254 comment="Network: 10.200.192.0/20 (EXRadius)" } else={ /ip pool set [find name="EXRADIUSPOOL"] ranges=10.200.192.2-10.200.207.254 comment="Network: 10.200.192.0/20 (EXRadius)" };';
        $units[] = ':if ([:len [/ip pool find name=' . $this->literal($isolirPoolName) . ']] = 0) do={ /ip pool add name=' . $this->literal($isolirPoolName) . ' ranges=' . $isolirPoolRange . ' comment="Network: 10.201.0.0/20 (EXRadius Isolir)" } else={ /ip pool set [find name=' . $this->literal($isolirPoolName) . '] ranges=' . $isolirPoolRange . ' };';

        $units[] = '### 4. HOTSPOT PROFILE & USER PROFILE ###';
        $units[] = ':do {';
        $units[] = '  [[:parse "/ip hotspot profile set [find] login-by=http-chap,http-pap,cookie,mac-cookie http-cookie-lifetime=4w2d"]];';
        $eIsoRate = $this->escapeInner($isolirRate);
        foreach ([
            ['EXRADIUS', 'mac-cookie-timeout=1w status-autorefresh=1m keepalive-timeout=2m shared-users=1'],
            ['EXRADIUS-Short', 'mac-cookie-timeout=1w status-autorefresh=1m keepalive-timeout=2m shared-users=1'],
            ['EXRADIUS-Long', 'mac-cookie-timeout=4w2d status-autorefresh=6d10m keepalive-timeout=6d shared-users=1'],
            ['ISOLIR-EXPIRED', 'address-list=EXRADIUSISOLIR rate-limit=\\"' . $eIsoRate . '\\" status-autorefresh=1m keepalive-timeout=2m shared-users=1'],
        ] as [$hsName, $hsOpts]) {
            $units[] = '  [[:parse ":if ([:len [/ip hotspot user profile find name=\\"' . $hsName . '\\"]] = 0) do={ /ip hotspot user profile add name=' . $hsName . ' ' . $hsOpts . ' } else={ /ip hotspot user profile set [find name=\\"' . $hsName . '\\"] ' . $hsOpts . ' };"]];';
        }
        $seenHs = ['exradius' => true, 'exradius-short' => true, 'exradius-long' => true, 'isolir-expired' => true, 'default' => true];
        $seenPpp = ['exradius' => true, 'exradius-short' => true, 'exradius-long' => true, 'isolir-expired' => true];
        $pppPkgRows = [];
        foreach ($packages as $pkg) {
            if ((int) ($pkg['is_active'] ?? 1) !== 1) {
                continue;
            }
            $grp = ProfileSyncService::resolveGroupName($pkg);
            $cat = (string) ($pkg['category'] ?? 'pppoe');
            $rate = BandwidthHelper::buildRateLimitString($pkg);
            $shared = max(1, (int) ($pkg['shared_users'] ?? 1));
            $addrList = !empty($pkg['use_address_list']) ? trim((string) ($pkg['address_list'] ?? '')) : '';
            if ($cat === 'hotspot') {
                $lk = strtolower($grp);
                if (isset($seenHs[$lk])) {
                    continue;
                }
                $seenHs[$lk] = true;
                $sessSec = ProfileSyncService::resolveSessionTimeoutSeconds($pkg);
                $sessMt = ProfileSyncService::formatMikrotikTimeout($sessSec, (string) ($pkg['session_duration'] ?? ''));
                $eGrp = $this->escapeInner($grp);
                $hsAttr = 'keepalive-timeout=2m status-autorefresh=1m shared-users=' . $shared . ' session-timeout=' . $sessMt;
                if ($rate !== '') {
                    $hsAttr .= ' rate-limit=\\"' . $this->escapeInner($rate) . '\\"';
                }
                if ($addrList !== '') {
                    $hsAttr .= ' address-list=\\"' . $this->escapeInner($addrList) . '\\"';
                }
                $units[] = '  [[:parse ":if ([:len [/ip hotspot user profile find name=\\"' . $eGrp . '\\"]] = 0) do={ /ip hotspot user profile add name=\\"' . $eGrp . '\\" ' . $hsAttr . ' } else={ /ip hotspot user profile set [find name=\\"' . $eGrp . '\\"] ' . $hsAttr . ' };"]];';
            } else {
                $lk = strtolower($grp);
                if (!isset($seenPpp[$lk])) {
                    $seenPpp[$lk] = true;
                    $pppPkgRows[] = [$pkg, $grp, $rate, $shared, $addrList];
                }
            }
        }
        $units[] = '  [[:parse ":do { /ip hotspot user profile set [find default=yes] keepalive-timeout=2m mac-cookie-timeout=1w shared-users=1 status-autorefresh=1m; } on-error={};"]];';
        $units[] = '} on-error={ :log warning "EXRADIUS: Konfigurasi Hotspot dilewati (paket hotspot tidak aktif)" };';

        $units[] = '### 5. PPP PROFILE STANDAR & PROFILE AUTO-ISOLIR ###';
        foreach (['EXRADIUS', 'EXRADIUS-Short', 'EXRADIUS-Long'] as $pName) {
            $units[] = ":if ([:len [/ppp profile find name=\"{$pName}\"]] = 0) do={ /ppp profile add name=\"{$pName}\" insert-queue-before=first local-address=10.200.192.1 remote-address=\"EXRADIUSPOOL\" only-one=default } else={ /ppp profile set [/ppp profile find name=\"{$pName}\"] insert-queue-before=first local-address=10.200.192.1 remote-address=\"EXRADIUSPOOL\" only-one=default };";
        }
        $hasCustomPool = false;
        foreach ($pppPkgRows as [$pkgTmp]) {
            $puTmp = trim((string) ($pkgTmp['ip_pool'] ?? '')) ?: 'EXRADIUSPOOL';
            if ($puTmp !== 'EXRADIUSPOOL' && $puTmp !== $isolirPoolName) {
                $hasCustomPool = true;
                break;
            }
        }
        if ($hasCustomPool) {
            $units[] = ':local exPoolPkg "EXRADIUSPOOL";';
        }
        foreach ($pppPkgRows as [$pkg, $grp, $rate, $shared, $addrList]) {
            $poolUse = trim((string) ($pkg['ip_pool'] ?? '')) ?: 'EXRADIUSPOOL';
            $onlyOne = $shared <= 1 ? 'yes' : 'no';
            $cmt = mb_substr('EXRadius: ' . (string) ($pkg['name'] ?? $grp), 0, 80);
            $litGrp = $this->literal($grp);
            if ($poolUse === 'EXRADIUSPOOL' || $poolUse === $isolirPoolName) {
                $attr = 'insert-queue-before=first remote-address=' . $this->literal($poolUse) . ' only-one=' . $onlyOne . ' comment=' . $this->literal($cmt);
                if ($poolUse === 'EXRADIUSPOOL') {
                    $attr .= ' local-address=10.200.192.1';
                }
            } else {
                $litPoolUse = $this->literal($poolUse);
                $units[] = ":if ([:len [/ip pool find name={$litPoolUse}]] > 0) do={ :set exPoolPkg {$litPoolUse} } else={ :set exPoolPkg \"EXRADIUSPOOL\" };";
                $attr = 'insert-queue-before=first local-address=10.200.192.1 remote-address=$exPoolPkg only-one=' . $onlyOne . ' comment=' . $this->literal($cmt);
            }
            if ($rate !== '') {
                $attr .= ' rate-limit=' . $this->literal($rate);
            }
            if ($addrList !== '') {
                $attr .= ' address-list=' . $this->literal($addrList);
            }
            $units[] = ":if ([:len [/ppp profile find name={$litGrp}]] = 0) do={ /ppp profile add name={$litGrp} {$attr} } else={ /ppp profile set [find name={$litGrp}] {$attr} };";
        }
        $units[] = ':if ([:len [/ppp profile find name="ISOLIR-EXPIRED"]] = 0) do={ /ppp profile add name="ISOLIR-EXPIRED" insert-queue-before=first local-address=10.201.0.1 remote-address=' . $this->literal($isolirPoolName) . ' address-list="EXRADIUSISOLIR" rate-limit=' . $this->literal($isolirRate) . ' only-one=default comment="Auto-Isolir EXRadius" } else={ /ppp profile set [/ppp profile find name="ISOLIR-EXPIRED"] insert-queue-before=first local-address=10.201.0.1 remote-address=' . $this->literal($isolirPoolName) . ' address-list="EXRADIUSISOLIR" rate-limit=' . $this->literal($isolirRate) . ' only-one=default comment="Auto-Isolir EXRadius" };';
        return $units;
    }

    private function buildIsolirUnits(array $collectorIps, string $vpnHost, string $isolirUrl, string $publicIp): array
    {
        $units = [];
        $units[] = '### 6. SISTEM ISOLIR OTOMATIS (WEB PROXY REDIRECT 8097 + FIREWALL FILTER & NAT) ###';
        $units[] = '/ip firewall address-list remove [find list=EXRADIUSBYPASS];';
        $addedBypass = [];
        foreach ($collectorIps as $ip) {
            $units[] = '/ip firewall address-list add address=' . $this->literal($ip) . ' comment="DEFAULT BY EXRADIUS (DONT CHANGE)" list=EXRADIUSBYPASS;';
            $addedBypass[strtolower($ip)] = true;
        }
        if ($vpnHost !== '' && !isset($addedBypass[strtolower($vpnHost)])) {
            $units[] = '/ip firewall address-list add address=' . $this->literal($vpnHost) . ' comment="DEFAULT BY EXRADIUS (DONT CHANGE)" list=EXRADIUSBYPASS;';
            $addedBypass[strtolower($vpnHost)] = true;
        }
        $isolirHost = trim((string) (parse_url($isolirUrl, PHP_URL_HOST) ?: ''));
        if ($isolirHost !== '' && !isset($addedBypass[strtolower($isolirHost)])) {
            $units[] = '/ip firewall address-list add address=' . $this->literal($isolirHost) . ' comment="DEFAULT BY EXRADIUS (DONT CHANGE)" list=EXRADIUSBYPASS;';
        }
        $units[] = ':do {';
        $units[] = '  /ip proxy set enabled=yes port=8097;';
        $units[] = '  /ip proxy access remove [find comment~"EXRADIUS"];';
        $units[] = '  /ip proxy access add action=deny redirect-to=' . $this->literal($isolirUrl) . ' comment="EXRADIUS ISOLIR PROXY REDIRECT" dst-address=!' . $publicIp . ' local-port=8097;';
        $units[] = '} on-error={ :log warning "EXRADIUS: Konfigurasi Web Proxy dilewati" };';
        if ($isolirHost !== '') {
            $eIsoHost = $this->escapeInner($isolirHost);
            $ePubIp = $this->escapeInner($publicIp);
            $units[] = ':do { [[:parse ":if ([:len [/ip hotspot walled-garden find where dst-host=\\"' . $eIsoHost . '\\"]] = 0) do={ /ip hotspot walled-garden add dst-host=\\"' . $eIsoHost . '\\" action=allow comment=\\"EXRADIUS ISOLIR PORTAL\\" }"]] } on-error={};';
            $units[] = ':do { [[:parse ":if ([:len [/ip hotspot walled-garden ip find where dst-address=\\"' . $ePubIp . '\\"]] = 0) do={ /ip hotspot walled-garden ip add dst-address=\\"' . $ePubIp . '\\" action=accept comment=\\"EXRADIUS ISOLIR SERVER\\" }"]] } on-error={};';
        }
        $units[] = '/ip firewall nat remove [find comment="EXRADIUSISOLIR"];';
        $units[] = '/ip firewall nat add action=redirect chain=dstnat comment="EXRADIUSISOLIR" dst-address-list=!EXRADIUSBYPASS dst-port=80 protocol=tcp src-address-list=EXRADIUSISOLIR to-ports=8097;';
        $units[] = $this->moveRuleToTopExpr('/ip firewall nat', 'EXRADIUSISOLIR');
        $units[] = '/ip firewall filter remove [find comment="EXRADIUSISOLIR"];';
        $units[] = '/ip firewall filter add action=drop chain=forward comment="EXRADIUSISOLIR" dst-address-list=!EXRADIUSBYPASS dst-port=!53,5353 protocol=udp src-address-list=EXRADIUSISOLIR;';
        $units[] = '/ip firewall filter add action=drop chain=forward comment="EXRADIUSISOLIR" dst-address-list=!EXRADIUSBYPASS protocol=tcp src-address-list=EXRADIUSISOLIR;';
        $units[] = '/ip firewall filter add action=accept chain=forward comment="EXRADIUSISOLIR" dst-address-list=EXRADIUSBYPASS src-address-list=EXRADIUSISOLIR;';
        $units[] = '/ip firewall filter add action=accept chain=input comment="EXRADIUSISOLIR" dst-port=8097 protocol=tcp src-address-list=EXRADIUSISOLIR;';
        $units[] = $this->moveRuleToTopExpr('/ip firewall filter', 'EXRADIUSISOLIR');
        return $units;
    }

    private function buildOntUnits(array $collectorIps): array
    {
        return array_merge(
            $this->buildOntPreflightUnits(),
            [
                ':if ([:len [/ip firewall address-list find where list="EXRADIUS-ONT-ADMINS"]] = 0) do={',
                '  /ip firewall address-list add list="EXRADIUS-ONT-ADMINS" address=10.218.42.0/24 comment="EXRadius SoftEther VPN Admin";',
                '  /ip firewall address-list add list="EXRADIUS-ONT-ADMINS" address=10.218.40.0/24 comment="EXRadius WireGuard VPN Admin";',
                '}',
            ],
            $this->buildOntBodyUnits()
        );
    }

    private function buildOntBodyUnits(): array
    {
        return [
            '### 7. REMOTE ONT SAFE NAT — TCP 8088 KE 80 (NONAKTIF SAMPAI AKSI REMOTE) ###',
            ':if ($exOntReady) do={',
            '  :if ([:len $exOntNatIds] = 0) do={',
            '    /ip firewall nat add chain=dstnat action=dst-nat protocol=tcp dst-port=8088 dst-address-type=local to-addresses=192.0.2.1 to-ports=80 disabled=yes comment="EXRadius ONT";',
            '    ' . $this->moveRuleToTopExpr('/ip firewall nat', 'EXRadius ONT'),
            '  } else={ :put "EXRadius ONT sudah ada: status dan tujuan dipertahankan." };',
            '};',
        ];
    }

    private function buildVpnAndSchedulerUnits(array $router, array $config, string $protocol, string $server, string $remoteEndpointHost, string $source, int $id, int $major): array
    {
        $units = [];

        $vpnUser = trim((string) ($router['vpn_account'] ?? ($router['vpn_username'] ?? '')));
        $vpnPass = trim((string) ($router['vpn_password'] ?? ''));
        $pppOptions = 'profile=EXRADIUSVPN user=' . $this->literal($vpnUser)
            . ' password=' . $this->literal($vpnPass) . ' add-default-route=no disabled=no';

        $sstpPort = (int) ($config['sstp_port'] ?? 4443);
        $ovpnPort = (int) ($config['openvpn_port'] ?? 1194);
        $wgPort = (int) ($config['wireguard_port'] ?? 51820);
        $wgPubKey = trim((string) ($config['wireguard_public_key'] ?? ''));
        $tunnelName = 'exradius-' . $protocol;

        $units[] = '### 8. TUNNEL VPN REAL KE SERVER EXRADIUS (' . strtoupper($protocol) . ') ###';
        if ($protocol !== 'wireguard') {
            $units[] = ':if ([:len [/ppp profile find name="EXRADIUSVPN"]] = 0) do={ /ppp profile add name="EXRADIUSVPN" change-tcp-mss=yes only-one=default use-encryption=no comment="DEFAULT BY EXRADIUS (DONT CHANGE)" } else={ /ppp profile set [find name="EXRADIUSVPN"] change-tcp-mss=yes only-one=default use-encryption=no };';
        }
        $units[] = ':local exTunnel ' . $this->literal($tunnelName) . ';';

        if ($protocol === 'openvpn') {
            // SoftEther's OpenVPN profile uses TCP with AES-128-CBC and SHA1.
            $path = '/interface ovpn-client';
            $options = $pppOptions . ' connect-to=' . $this->literal($remoteEndpointHost)
                . ' port=' . $ovpnPort . ' mode=ip auth=sha1';
            $v6 = $this->upsertPppClient($path, $tunnelName, $options . ' cipher=aes128', $source);
            $v7 = $this->upsertPppClient($path, $tunnelName, $options . ' cipher=aes128-cbc', $source);
            $v7 .= ' :do { [[:parse ' . $this->literal($path . ' set [find where name=' . $this->literal($tunnelName) . '] protocol=tcp') . ']] } on-error={};';
            if ($major === 6) {
                $units[] = $v6;
            } elseif ($major === 7) {
                $units[] = $v7;
            } else {
                $units[] = ':if ($exIsV7) do={ [[:parse ' . $this->literal($v7)
                    . ']] } else={ [[:parse ' . $this->literal($v6) . ']] };';
            }
        } elseif ($protocol === 'sstp') {
            $path = '/interface sstp-client';
            $options = $pppOptions . ' authentication=mschap2 verify-server-certificate=no';
            $v6 = $this->upsertPppClient($path, $tunnelName, $options
                . ' connect-to=' . $this->literal($remoteEndpointHost . ':' . $sstpPort), $source);
            $v7 = $this->upsertPppClient($path, $tunnelName, $options
                . ' connect-to=' . $this->literal($remoteEndpointHost) . ' port=' . $sstpPort, $source);
            // Older RouterOS accepts host:port. Newer releases can expose port as a separate argument.
            $combined = '[[:parse ' . $this->literal($v6) . ']]';
            $split = '[[:parse ' . $this->literal($v7) . ']]';
            $legacyFirst = ':do { ' . $combined . ' } on-error={ ' . $split . ' };';
            $modernFirst = ':do { ' . $split . ' } on-error={ ' . $combined . ' };';
            $units[] = match ($major) {
                6 => $legacyFirst,
                7 => $modernFirst,
                default => ':if ($exIsV7) do={ ' . $modernFirst . ' } else={ ' . $legacyFirst . ' };',
            };
        } elseif ($protocol === 'l2tp') {
            $l2tpPsk = trim((string) ($config['l2tp_ipsec_psk'] ?? ''));
            $ipsecArgs = $l2tpPsk !== ''
                ? (' use-ipsec=yes ipsec-secret=' . $this->literal($l2tpPsk))
                : ' use-ipsec=no';
            $units[] = ':if ([:len [/interface l2tp-client find where name=$exTunnel]] = 0) do={ /interface l2tp-client add name=$exTunnel profile=EXRADIUSVPN connect-to=$exRemoteHost user=' . $this->literal($vpnUser) . ' password=' . $this->literal($vpnPass) . $ipsecArgs . ' allow=mschap2 add-default-route=no disabled=no comment=' . $this->literal("EXRadius L2TP {$source}") . ' } else={ /interface l2tp-client set [find where name=$exTunnel] connect-to=$exRemoteHost user=' . $this->literal($vpnUser) . ' password=' . $this->literal($vpnPass) . $ipsecArgs . ' allow=mschap2 add-default-route=no profile=EXRADIUSVPN disabled=no };';
        } else {
            $wgPrivKey = trim((string) ($router['wireguard_router_private_key'] ?? ''));
            $ePub = $this->escapeInner($wgPubKey);
            $ePriv = $this->escapeInner($wgPrivKey);
            $eAddr = $this->escapeInner($source . '/24');
            if ($major === 7) {
                $privArg = $wgPrivKey !== '' ? (' private-key=' . $this->literal($wgPrivKey)) : '';
                $units[] = ':if ([:len [/interface wireguard find where name=$exTunnel]] = 0) do={ /interface wireguard add name=$exTunnel' . $privArg . ' listen-port=' . $wgPort . ' disabled=no comment=$exTag } else={ /interface wireguard set [find where name=$exTunnel]' . $privArg . ' listen-port=' . $wgPort . ' disabled=no };';
                if ($wgPubKey !== '' && $source !== '') {
                    $units[] = ':if ([:len [/ip address find where address=' . $this->literal($source . '/24') . ']] = 0) do={ /ip address add address=' . $this->literal($source . '/24') . ' interface=$exTunnel disabled=no comment=$exTag };';
                    $units[] = ':if ([:len [/interface wireguard peers find where interface=$exTunnel]] = 0) do={ /interface wireguard peers add interface=$exTunnel public-key=' . $this->literal($wgPubKey) . ' endpoint-address=$exRemoteHost endpoint-port=' . $wgPort . ' allowed-address=10.218.40.0/24 persistent-keepalive=25s disabled=no comment=$exTag } else={ /interface wireguard peers set [find where interface=$exTunnel] public-key=' . $this->literal($wgPubKey) . ' endpoint-address=$exRemoteHost endpoint-port=' . $wgPort . ' allowed-address=10.218.40.0/24 persistent-keepalive=25s disabled=no };';
                } elseif ($wgPubKey === '') {
                    $units[] = ':put "CATATAN WireGuard: Public key server belum diatur di Pengaturan Server EXRadius.";';
                }
                if ($wgPrivKey === '') {
                    $units[] = ':put "CATATAN WireGuard: Menunggu sinkronisasi kunci router server (10 detik), lalu muat ulang script.";';
                }
            } else {
                $privParseArg = $wgPrivKey !== '' ? (' private-key=\\"' . $ePriv . '\\"') : '';
                $units[] = ':if ($exIsV7) do={';
                $units[] = '  [[:parse (":if ([:len [/interface wireguard find where name=\\"" . $exTunnel . "\\"]] = 0) do={ /interface wireguard add name=\\"" . $exTunnel . "\\"' . $privParseArg . ' listen-port=' . $wgPort . ' disabled=no comment=\\"" . $exTag . "\\" } else={ /interface wireguard set [find where name=\\"" . $exTunnel . "\\"]' . $privParseArg . ' listen-port=' . $wgPort . ' disabled=no }")]];';
                if ($wgPubKey !== '' && $source !== '') {
                    $units[] = '  [[:parse (":if ([:len [/ip address find where address=\\"' . $eAddr . '\\"]] = 0) do={ /ip address add address=\\"' . $eAddr . '\\" interface=\\"" . $exTunnel . "\\" disabled=no comment=\\"" . $exTag . "\\" }")]];';
                    $units[] = '  [[:parse (":if ([:len [/interface wireguard peers find where interface=\\"" . $exTunnel . "\\"]] = 0) do={ /interface wireguard peers add interface=\\"" . $exTunnel . "\\" public-key=\\"' . $ePub . '\\" endpoint-address=\\"" . $exRemoteHost . "\\" endpoint-port=' . $wgPort . ' allowed-address=10.218.40.0/24 persistent-keepalive=25s disabled=no comment=\\"" . $exTag . "\\" } else={ /interface wireguard peers set [find where interface=\\"" . $exTunnel . "\\"] public-key=\\"' . $ePub . '\\" endpoint-address=\\"" . $exRemoteHost . "\\" endpoint-port=' . $wgPort . ' allowed-address=10.218.40.0/24 persistent-keepalive=25s disabled=no }")]];';
                } elseif ($wgPubKey === '') {
                    $units[] = '  :put "CATATAN WireGuard: Public key server belum diatur di Pengaturan Server EXRadius.";';
                }
                if ($wgPrivKey === '') {
                    $units[] = '  :put "CATATAN WireGuard: Menunggu sinkronisasi kunci router server (10 detik), lalu muat ulang script.";';
                }
                $units[] = '} else={ :put "WireGuard butuh RouterOS v7+" };';
            }
        }

        $units[] = '### 9. STATIC ROUTE EXRADIUS & SCHEDULER WATCHDOG TUNNEL (20 DETIK) ###';
        $routeCmt = 'STATIC ROUTE BY EXRADIUS-' . ($id ?: 1);
        $units[] = '/ip route remove [find comment=' . $this->literal("EXRADIUS-TUNNEL-" . ($id ?: 1)) . '];';
        $units[] = ':local exRids [/ip route find where comment=' . $this->literal($routeCmt) . '];';
        $units[] = ':if ([:len $exRids] = 0) do={ /ip route add dst-address=($exServer . "/32") gateway=$exTunnel comment=' . $this->literal($routeCmt) . ' } else={ /ip route set $exRids dst-address=($exServer . "/32") gateway=$exTunnel disabled=no };';

        if ($protocol !== 'wireguard' && $source !== '') {
            $schedName = 'exradiusfailovervpn';
            $onEv = "{\r\n"
                . ":global exVpnCooldown\r\n"
                . ":global exVpnFailures\r\n"
                . ":if ([:typeof \\\$exVpnCooldown] != \"num\") do={ :set exVpnCooldown 2 }\r\n"
                . ":if ([:typeof \\\$exVpnFailures] != \"num\") do={ :set exVpnFailures 0 }\r\n"
                . ":local tName \"{$tunnelName}\"\r\n"
                . ":local rIds [/ip route find where comment=\"{$routeCmt}\" and dst-address=\"{$server}/32\"]\r\n"
                . ":if ([:len \\\$rIds] = 1) do={ :if ([/ip route get [:pick \\\$rIds 0] disabled] = false) do={\r\n"
                . "  :if (\\\$exVpnCooldown > 0) do={ :set exVpnCooldown (\\\$exVpnCooldown - 1) } else={\r\n"
                . "    :local pRes 0\r\n"
                . "    :if ([:len [/interface find where name=\\\$tName]] = 1) do={ :if ([/interface get [find where name=\\\$tName] running] = true) do={ :do { :set pRes [/ping address={$server} src-address={$source} interface=\\\$tName count=3 interval=500ms] } on-error={ :set pRes 0 } } }\r\n"
                . "    :if (\\\$pRes > 0) do={ :set exVpnFailures 0 } else={ :set exVpnFailures (\\\$exVpnFailures + 1) }\r\n"
                . "    :if (\\\$exVpnFailures >= 2) do={ /interface disable [find where name=\\\$tName]; :delay 1s; /interface enable [find where name=\\\$tName]; :set exVpnCooldown 3; :set exVpnFailures 0; :log warning (\"EXRADIUS VPN RECONNECT -> \" . \\\$tName) }\r\n"
                . "  }\r\n"
                . "} }\r\n"
                . "}";
            $units[] = ':global exVpnCooldown; :set exVpnCooldown 2; :global exVpnFailures; :set exVpnFailures 0;';
            $units[] = '/system scheduler remove [find name="' . $schedName . '"];';
            $units[] = '/system scheduler add interval=20s name=' . $schedName . ' start-time=startup policy=read,write,test on-event="' . str_replace(["\r", "\n", '"'], ['\r', '\n', '\"'], str_replace(["\r\n"], ["\n"], $onEv)) . '";';
        }
        return $units;
    }

    private function upsertPppClient(string $path, string $name, string $options, string $source): string
    {
        $target = $this->literal($name);
        return ':local exClient [' . $path . ' find where name=' . $target . ']; '
            . ':if ([:len $exClient] = 0) do={ ' . $path . ' add name=' . $target . ' ' . $options
            . ' comment=' . $this->literal('EXRadius VPN ' . $source)
            . ' } else={ ' . $path . ' set $exClient ' . $options . ' };';
    }

    private function buildSnmpV3Units(array $collectorIps, string $snmpPass): array
    {
        $cidrs = implode(',', array_map(static fn (string $ip): string => $ip . '/32', $collectorIps));
        $units = [];
        $units[] = '### 10. SNMPv3 NOC READ-ONLY — UDP 161 HANYA DARI KOLEKTOR EXRADIUS ###';
        $units[] = ':foreach exSnmpEntry in=[/ip firewall address-list find list="EXRADIUS-SNMP-COLLECTORS" comment="EXRADIUS SNMPv3"] do={ /ip firewall address-list remove $exSnmpEntry };';
        foreach ($collectorIps as $ip) {
            $units[] = '/ip firewall address-list add list="EXRADIUS-SNMP-COLLECTORS" address=' . $ip . '/32 comment="EXRADIUS SNMPv3";';
        }
        $units[] = ':if ([:len [/ip firewall filter find comment="EXRADIUS SNMP BLOCK"]] = 0) do={ /ip firewall filter add chain=input action=drop protocol=udp dst-port=161 src-address-list="!EXRADIUS-SNMP-COLLECTORS" comment="EXRADIUS SNMP BLOCK" } else={ /ip firewall filter set [find comment="EXRADIUS SNMP BLOCK"] chain=input action=drop protocol=udp dst-port=161 src-address-list="!EXRADIUS-SNMP-COLLECTORS" disabled=no };';
        $units[] = $this->moveRuleToTopExpr('/ip firewall filter', 'EXRADIUS SNMP BLOCK');
        $units[] = ':if ([:len [/ip firewall filter find comment="EXRADIUS SNMP ALLOW"]] = 0) do={ /ip firewall filter add chain=input action=accept protocol=udp dst-port=161 src-address-list="EXRADIUS-SNMP-COLLECTORS" comment="EXRADIUS SNMP ALLOW" } else={ /ip firewall filter set [find comment="EXRADIUS SNMP ALLOW"] chain=input action=accept protocol=udp dst-port=161 src-address-list="EXRADIUS-SNMP-COLLECTORS" disabled=no };';
        $units[] = $this->moveRuleToTopExpr('/ip firewall filter', 'EXRADIUS SNMP ALLOW');
        $units[] = ':if ($exSnmpV6) do={ [[:parse ":if ([:len [/ipv6 firewall filter find comment=\\"EXRADIUS SNMP BLOCK IPv6\\"]] = 0) do={ /ipv6 firewall filter add chain=input action=drop protocol=udp dst-port=161 comment=\\"EXRADIUS SNMP BLOCK IPv6\\" } else={ /ipv6 firewall filter set [find comment=\\"EXRADIUS SNMP BLOCK IPv6\\"] chain=input action=drop protocol=udp dst-port=161 disabled=no }; :do { :local exV6Top [:pick [/ipv6 firewall filter find where dynamic=no] 0]; :if ([:len \$exV6Top] > 0) do={ /ipv6 firewall filter move [find where comment=\\"EXRADIUS SNMP BLOCK IPv6\\"] destination=\$exV6Top } } on-error={};"]] };';
        $eSnmpPass = $this->escapeInner($snmpPass);
        $units[] = ':local exSnmpCmdV3 ("name=\\"exradius-noc\\" addresses=' . $cidrs . ' security=private read-access=yes write-access=no authentication-protocol=SHA1 authentication-password=\\"' . $eSnmpPass . '\\" encryption-protocol=AES encryption-password=\\"' . $eSnmpPass . '\\" comment=\\"EXRADIUS SNMPv3\\" disabled=no");';
        $units[] = ':do { :if ([:len [/snmp community find name="exradius-noc"]] = 0) do={ [[:parse ("/snmp community add " . $exSnmpCmdV3)]] } else={ [[:parse ("/snmp community set [find name=\\"exradius-noc\\"] " . $exSnmpCmdV3)]] }; /snmp set enabled=yes } on-error={ :put "CATATAN SNMP: SHA1/AES butuh ROS 6.46+ atau v7; SNMPv3 dilewati tanpa mengganggu script." };';
        return $units;
    }

    private function renderStandaloneHeader(string $name, string $label, string $title): string
    {
        return "# EXRADIUS {$title} — {$name} ({$label})\n# Copy-paste ke New Terminal Winbox satu kali.\n";
    }

    /**
     * @param array<int, string> $units
     */
    private function indentUnits(array $units): string
    {
        return '    ' . implode("\n    ", $units) . "\n";
    }

    private function renderMultiWanSnippet(
        string $name,
        string $label,
        string $wanMode,
        string $exServer,
        string $remoteHost,
        string $gw1,
        string $gw2,
        string $gw3,
        int $major,
        int $authPort,
        int $acctPort,
        int $coaPort
    ): string {
        $units = [
            ':local exVersion [/system resource get version];',
            ':local exIsV7 ($exVersion ~ "^7[.]");',
            ':local exServer ' . $this->literal($exServer) . ';',
            ':local exRemoteHost ' . $this->literal($remoteHost) . ';',
        ];
        foreach ($this->buildMultiWanUnits($wanMode, $remoteHost, $exServer, $gw1, $gw2, $gw3, $major, $authPort, $acctPort, $coaPort) as $u) {
            $units[] = $u;
        }
        $units[] = ':put "=== MULTI-WAN EXRADIUS (' . strtoupper($wanMode) . ') SIAP ===";';
        return "# EXRADIUS SMART MULTI-WAN (2+ ISP) — {$name} | {$label}\n"
            . "# Mode: " . self::MULTI_WAN_MODES[$wanMode]['label'] . "\n"
            . "# Gateway ISP1={$gw1} | ISP2={$gw2}" . ($gw3 !== '' ? " | ISP3={$gw3}" : '') . "\n"
            . "{\n" . $this->indentUnits($units) . "}\n";
    }

    private function renderVpnFailoverSnippet(
        string $name,
        string $label,
        string $protocol,
        string $exServer,
        string $remoteHost,
        string $source,
        string $gw1,
        string $gw2,
        int $major,
        int $id
    ): string {
        return "# EXRADIUS VPN FAILOVER WATCHDOG — {$name} ({$label})\n"
            . "{\n"
            . "    :local exServer " . $this->literal($exServer) . ";\n"
            . "    :local exGw1 " . $this->literal($gw1) . ";\n"
            . "    :local exGw2 " . $this->literal($gw2) . ";\n"
            . "    :local exHost " . $this->literal($remoteHost) . ";\n"
            . "    :if ([:len [/ip route find where comment=\"EXRADIUS-VPN-ISP1\"]] = 0) do={ /ip route add dst-address=(\$exHost . \"/32\") gateway=\$exGw1 distance=1 check-gateway=ping comment=\"EXRADIUS-VPN-ISP1\" };\n"
            . "    :if ([:len [/ip route find where comment=\"EXRADIUS-VPN-ISP2\"]] = 0) do={ /ip route add dst-address=(\$exHost . \"/32\") gateway=\$exGw2 distance=2 check-gateway=ping comment=\"EXRADIUS-VPN-ISP2\" };\n"
            . "    :if ([:len [/tool netwatch find where comment=\"EXRADIUS-WATCHDOG\"]] = 0) do={\n"
            . "        /tool netwatch add host=\$exServer interval=15s timeout=2s down-script=\"/log warning \\\"EXRadius tunnel down - switching backup route\\\"; :do { /ip firewall connection remove [find where dst-address~\\\"1194|1812|1813\\\"] } on-error={}\" up-script=\"/log info \\\"EXRadius tunnel UP\\\"\" comment=\"EXRADIUS-WATCHDOG\";\n"
            . "    }\n"
            . "    :put \"Failover VPN EXRadius ({$protocol}) & Netwatch Watchdog diterapkan.\";\n"
            . "}\n";
    }

    /**
     * @return array<int, string>
     */
    private function buildMultiWanUnits(
        string $wanMode,
        string $remoteHost,
        string $exServer,
        string $gw1,
        string $gw2,
        string $gw3,
        int $major,
        int $authPort,
        int $acctPort,
        int $coaPort
    ): array {
        $units = [];
        $gws = array_values(array_filter([$gw1, $gw2, $gw3], static fn (string $g): bool => $g !== ''));
        $hosts = array_values(array_unique(array_filter([$remoteHost, $exServer], static fn (string $h): bool => filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false)));
        if (empty($hosts)) {
            $hosts = [$exServer];
        }

        $units[] = ':if ([:len [/ip firewall address-list find where list="EXRADIUS-SERVERS"]] = 0) do={ /ip firewall address-list add list="EXRADIUS-SERVERS" address=' . $this->literal($hosts[0]) . ' comment="EXRadius VPS Target" };';
        foreach (array_slice($hosts, 1) as $extraIp) {
            $units[] = ':if ([:len [/ip firewall address-list find where list="EXRADIUS-SERVERS" and address=' . $this->literal($extraIp) . ']] = 0) do={ /ip firewall address-list add list="EXRADIUS-SERVERS" address=' . $this->literal($extraIp) . ' comment="EXRadius Server" };';
        }
        $units[] = ':if ([:len [/ip firewall mangle find where comment="EXRADIUS BYPASS LB OUT"]] = 0) do={ /ip firewall mangle add chain=output dst-address-list="EXRADIUS-SERVERS" action=accept comment="EXRADIUS BYPASS LB OUT" };';
        $units[] = $this->moveRuleToTopExpr('/ip firewall mangle', 'EXRADIUS BYPASS LB OUT');
        $units[] = ':if ([:len [/ip firewall mangle find where comment="EXRADIUS BYPASS LB PRE"]] = 0) do={ /ip firewall mangle add chain=prerouting dst-address-list="EXRADIUS-SERVERS" action=accept comment="EXRADIUS BYPASS LB PRE" };';
        $units[] = $this->moveRuleToTopExpr('/ip firewall mangle', 'EXRADIUS BYPASS LB PRE');

        if ($wanMode === 'load_balance_bypass') {
            $units[] = ':if ([:len [/ip firewall mangle find where comment="EXRADIUS BYPASS UDP AAA"]] = 0) do={ /ip firewall mangle add chain=output protocol=udp dst-port=' . "{$authPort},{$acctPort},{$coaPort},1194,4443,51820" . ' action=accept comment="EXRADIUS BYPASS UDP AAA" };';
            $units[] = $this->moveRuleToTopExpr('/ip firewall mangle', 'EXRADIUS BYPASS UDP AAA');
        }

        if ($wanMode === 'failover_pin' || $wanMode === 'load_balance_bypass') {
            foreach ($gws as $idx => $gw) {
                $dist = $idx + 1;
                $cmt = 'EXRADIUS-WAN-' . ($idx + 1);
                $units[] = ':local exGw' . ($idx + 1) . ' ' . $this->literal($gw) . ';';
                $units[] = ':if ([:len [/ip route find where comment=' . $this->literal($cmt) . ']] = 0) do={ /ip route add dst-address=' . $this->literal($hosts[0] . '/32') . ' gateway=$exGw' . ($idx + 1) . " distance={$dist} check-gateway=ping comment=" . $this->literal($cmt) . ' } else={ /ip route set [find where comment=' . $this->literal($cmt) . '] gateway=$exGw' . ($idx + 1) . " distance={$dist} };";
            }
        }

        if ($wanMode === 'recursive_watchdog') {
            $probe1 = '1.1.1.1';
            $probe2 = '8.8.8.8';
            $probeScope = 'scope=10 target-scope=10';
            $recTargetScope = 'target-scope=10';
            if ($major === 0) {
                $units[] = ':local exRecursiveScope 10; :if ($exIsV7) do={ :set exRecursiveScope 11 };';
                $recTargetScope = 'target-scope=$exRecursiveScope';
            } elseif ($major === 7) {
                $recTargetScope = 'target-scope=11';
            }
            $units[] = ':if ([:len [/ip route find where comment="EXRADIUS-REC-PROBE1"]] = 0) do={ /ip route add dst-address=' . $probe1 . '/32 gateway=' . $this->literal($gw1) . ' ' . $probeScope . ' comment="EXRADIUS-REC-PROBE1" } else={ /ip route set [find where comment="EXRADIUS-REC-PROBE1"] gateway=' . $this->literal($gw1) . ' ' . $probeScope . ' disabled=no };';
            $units[] = ':if ([:len [/ip route find where comment="EXRADIUS-REC-PROBE2"]] = 0) do={ /ip route add dst-address=' . $probe2 . '/32 gateway=' . $this->literal($gw2) . ' ' . $probeScope . ' comment="EXRADIUS-REC-PROBE2" } else={ /ip route set [find where comment="EXRADIUS-REC-PROBE2"] gateway=' . $this->literal($gw2) . ' ' . $probeScope . ' disabled=no };';
            $units[] = ':if ([:len [/ip route find where comment="EXRADIUS-REC-ISP1"]] = 0) do={ /ip route add dst-address=' . $this->literal($hosts[0] . '/32') . ' gateway=' . $probe1 . ' distance=1 ' . $recTargetScope . ' check-gateway=ping comment="EXRADIUS-REC-ISP1" } else={ /ip route set [find where comment="EXRADIUS-REC-ISP1"] dst-address=' . $this->literal($hosts[0] . '/32') . ' gateway=' . $probe1 . ' distance=1 ' . $recTargetScope . ' check-gateway=ping disabled=no };';
            $units[] = ':if ([:len [/ip route find where comment="EXRADIUS-REC-ISP2"]] = 0) do={ /ip route add dst-address=' . $this->literal($hosts[0] . '/32') . ' gateway=' . $probe2 . ' distance=2 ' . $recTargetScope . ' check-gateway=ping comment="EXRADIUS-REC-ISP2" } else={ /ip route set [find where comment="EXRADIUS-REC-ISP2"] dst-address=' . $this->literal($hosts[0] . '/32') . ' gateway=' . $probe2 . ' distance=2 ' . $recTargetScope . ' check-gateway=ping disabled=no };';
            if ($gw3 !== '') {
                $units[] = ':if ([:len [/ip route find where comment="EXRADIUS-REC-ISP3"]] = 0) do={ /ip route add dst-address=' . $this->literal($hosts[0] . '/32') . ' gateway=' . $this->literal($gw3) . ' distance=3 check-gateway=ping comment="EXRADIUS-REC-ISP3" } else={ /ip route set [find where comment="EXRADIUS-REC-ISP3"] dst-address=' . $this->literal($hosts[0] . '/32') . ' gateway=' . $this->literal($gw3) . ' distance=3 check-gateway=ping disabled=no };';
            }
            $units[] = ':if ([:len [/tool netwatch find where comment="EXRADIUS-MULTIWAN-WATCHDOG"]] = 0) do={ /tool netwatch add host=' . $probe1 . ' interval=10s timeout=2s down-script="/log warning \\"ISP1 EXRadius down -> fallback ISP2\\"; :do { /ip firewall connection remove [find where dst-address~\\"1194|1812|1813|3799\\"] } on-error={}" up-script="/log info \\"ISP1 EXRadius pulih\\"" comment="EXRADIUS-MULTIWAN-WATCHDOG" };';
        }

        if ($major === 0) {
            $units[] = ':if ($exIsV7) do={ :do { [[:parse "/routing table add name=\\"EXRADIUS-WAN\\" fib comment=\\"EXRadius Multi-WAN Table\\""]] } on-error={} };';
        } elseif ($major === 7) {
            $units[] = ':do { /routing table add name="EXRADIUS-WAN" fib comment="EXRadius Multi-WAN Table" } on-error={};';
        }

        return $units;
    }

    private function moveRuleToTopExpr(string $tablePath, string $comment): string
    {
        return ':do { :local exMvTop [:pick [' . $tablePath . ' find where dynamic=no] 0]; :if ([:len $exMvTop] > 0) do={ ' . $tablePath . ' move [find where comment=' . $this->literal($comment) . '] destination=$exMvTop } } on-error={};';
    }

    private function escapeInner(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '"' => '\\"', '$' => '\\$']);
    }

    private function sanitizeToken(string $val): string
    {
        return preg_replace('/[^a-zA-Z0-9._\-\/:]/', '', trim($val)) ?: '';
    }

    private function literal(string $value): string
    {
        $value = strtr($value, ['\\' => '\\\\', '"' => '\\"', '$' => '\\$']);
        $value = preg_replace_callback('/[\x00-\x1f\x7f-\xff?]/', static fn (array $m): string => '\\' . strtoupper(bin2hex($m[0])), $value);
        return '"' . $value . '"';
    }
}
