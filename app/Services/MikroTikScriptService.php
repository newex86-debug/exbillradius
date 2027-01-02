<?php
declare(strict_types=1);

namespace App\Services;

/**
 * EXRadius Multi-Generation MikroTik RouterOS Script Engine
 * - Universal Auto-Detect (v6.40+ & v7.0–v7.25+) + explicit version presets
 * - Supports OpenVPN, WireGuard, SSTP, L2TP/IPSec, and Direct Public IP
 * - Flexible Multi-WAN (2+ ISP) Smart Routing:
 *     1) single              : Single WAN (1 ISP) standard route
 *     2) failover_pin        : Multi-WAN Pinning EXRadius/VPN ke ISP 1 + Auto-Failover ISP 2/3
 *     3) load_balance_bypass : Bypass PCC/ECMP Load Balance Mangle agar sesi AAA/VPN tetap konsisten
 *     4) recursive_watchdog  : Recursive Ping Watchdog (8.8.8.8 / 1.1.1.1) + Netwatch Auto-Switch
 * - Filterable script modes: full, nat_ont, vpn_failover, multi_wan, force
 */
final class MikroTikScriptService
{
    public const DEFAULT_KEY = 'auto';

    /** @var array<string, array{major:int,group:string,label:string,short:string,regex:string,wireguard:bool,sstp_modern:bool,sstp_cert_addr:bool,ovpn_modern:bool,l2tp:bool,note:string}> */
    public const VERSION_META = [
        'auto' => [
            'major' => 0,
            'group' => 'Otomatis (Disarankan)',
            'label' => 'Otomatis — Semua Versi RouterOS v6 & v7 (Cerdas Auto-Detect)',
            'short' => 'Auto v6/v7',
            'regex' => '',
            'wireguard' => true,
            'sstp_modern' => true,
            'sstp_cert_addr' => true,
            'ovpn_modern' => true,
            'l2tp' => true,
            'note' => 'Cerdas mendeteksi versi RouterOS langsung di router (/system resource get version) saat script di-paste: cocok untuk semua ROS v6.x maupun v7.0–7.25+.',
        ],
        'v7_16_plus' => [
            'major' => 7,
            'group' => 'Seri RouterOS v7',
            'label' => 'RouterOS v7.15+ – v7.25+ (Message-Authenticator + Syntax Baru)',
            'short' => 'ROS 7.15+',
            'regex' => '^7[.](1[5-9]|[2-9][0-9])([^0-9]|$)',
            'wireguard' => true,
            'sstp_modern' => true,
            'sstp_cert_addr' => true,
            'ovpn_modern' => true,
            'l2tp' => true,
            'note' => 'Optimal untuk RouterOS 7.15+ s/d 7.25+ dengan WireGuard, OpenVPN TCP SHA256/AES, & Message-Authenticator.',
        ],
        'v7_13_14' => [
            'major' => 7,
            'group' => 'Seri RouterOS v7',
            'label' => 'RouterOS v7.13 – v7.14.x (Stabil Menengah)',
            'short' => 'ROS 7.13–14',
            'regex' => '^7[.]1[34]([^0-9]|$)',
            'wireguard' => true,
            'sstp_modern' => true,
            'sstp_cert_addr' => true,
            'ovpn_modern' => true,
            'l2tp' => true,
            'note' => 'Cocok untuk RouterOS 7.13 – 7.14.x dengan dukungan WireGuard, SSTP & OpenVPN v7.',
        ],
        'v7_7_12' => [
            'major' => 7,
            'group' => 'Seri RouterOS v7',
            'label' => 'RouterOS v7.7 – v7.12.x (v7 Standar)',
            'short' => 'ROS 7.7–12',
            'regex' => '^7[.]([7-9]|1[0-2])([^0-9]|$)',
            'wireguard' => true,
            'sstp_modern' => true,
            'sstp_cert_addr' => true,
            'ovpn_modern' => true,
            'l2tp' => true,
            'note' => 'Cocok untuk RouterOS 7.7 s/d 7.12.x termasuk fallback SSTP/OpenVPN.',
        ],
        'v7_1_6' => [
            'major' => 7,
            'group' => 'Seri RouterOS v7',
            'label' => 'RouterOS v7.1 – v7.6.x (v7 Awal)',
            'short' => 'ROS 7.1–7.6',
            'regex' => '^7[.][1-6]([^0-9]|$)',
            'wireguard' => true,
            'sstp_modern' => true,
            'sstp_cert_addr' => true,
            'ovpn_modern' => false,
            'l2tp' => true,
            'note' => 'Mendukung RouterOS 7.1 – 7.6.x awal: WireGuard aktif, OpenVPN memakai cipher kompatibel SHA1/AES128.',
        ],
        'v6_49_18_plus' => [
            'major' => 6,
            'group' => 'Seri RouterOS v6',
            'label' => 'RouterOS v6.49.18+ (v6 Terakhir)',
            'short' => 'ROS 6.49.18+',
            'regex' => '^6[.]49[.](1[89]|[2-9][0-9])([^0-9]|$)',
            'wireguard' => false,
            'sstp_modern' => false,
            'sstp_cert_addr' => true,
            'ovpn_modern' => false,
            'l2tp' => true,
            'note' => 'RouterOS v6 terbaru. Untuk VPN gunakan OpenVPN, SSTP, atau L2TP (tanpa WireGuard).',
        ],
        'v6_49_x' => [
            'major' => 6,
            'group' => 'Seri RouterOS v6',
            'label' => 'RouterOS v6.49 – v6.49.17 (Long-Term)',
            'short' => 'ROS 6.49.x',
            'regex' => '^6[.]49([.]([0-9]|1[0-7]))?([^0-9]|$)',
            'wireguard' => false,
            'sstp_modern' => false,
            'sstp_cert_addr' => true,
            'ovpn_modern' => false,
            'l2tp' => true,
            'note' => 'Cocok untuk RB750Gr3/CCR1009/RB1100 pada cabang Long-Term 6.49.x.',
        ],
        'v6_45_48' => [
            'major' => 6,
            'group' => 'Seri RouterOS v6',
            'label' => 'RouterOS v6.45 – v6.48.x (Klasik LTS)',
            'short' => 'ROS 6.45–48',
            'regex' => '^6[.]4[5-8]([^0-9]|$)',
            'wireguard' => false,
            'sstp_modern' => false,
            'sstp_cert_addr' => true,
            'ovpn_modern' => false,
            'l2tp' => true,
            'note' => 'Cocok untuk router lapangan populer seperti 6.45.9, 6.47.10, dan 6.48.6.',
        ],
        'v6_40_44' => [
            'major' => 6,
            'group' => 'Seri RouterOS v6',
            'label' => 'RouterOS v6.40 – v6.44.x (Legacy)',
            'short' => 'ROS 6.40–44',
            'regex' => '^6[.]4[0-4]([^0-9]|$)',
            'wireguard' => false,
            'sstp_modern' => false,
            'sstp_cert_addr' => false,
            'ovpn_modern' => false,
            'l2tp' => true,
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
        if ($val === '') {
            return $fallback;
        }
        if ($val === '7' || $val === 'v7') {
            return 'v7_16_plus';
        }
        if ($val === '6' || $val === 'v6') {
            return 'v6_49_18_plus';
        }
        if (isset(self::VERSION_META[$val])) {
            return $val;
        }
        $detected = self::detectFromVersionString($val);
        return $detected !== '' ? $detected : $fallback;
    }

    public static function detectFromVersionString(string $raw): string
    {
        if (!preg_match('/(?:RouterOS\s+)?(6|7)\.(\d+)(?:\.(\d+))?/i', $raw, $m)) {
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
        if ($min >= 49) return ($patch >= 18) ? 'v6_49_18_plus' : 'v6_49_x';
        if ($min >= 45) return 'v6_45_48';
        return 'v6_40_44';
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
     * @param array<string, mixed> $opts ['ros_version', 'wan_mode', 'wan_gw_1', 'wan_gw_2', 'wan_gw_3', 'vps_ip', 'snippet_mode', 'force']
     */
    public function generate(array $router, array $config, string $secret, array $opts = []): array
    {
        $key = self::normalizeVersionKey($opts['ros_version'] ?? ($router['ros_version'] ?? 'auto'), 'auto');
        $meta = self::VERSION_META[$key] ?? self::VERSION_META['auto'];
        $rawWan = (string) ($opts['wan_mode'] ?? ($router['wan_mode'] ?? 'single'));
        $wanMode = isset(self::MULTI_WAN_MODES[$rawWan]) ? $rawWan : 'single';
        $rawSnip = (string) ($opts['snippet_mode'] ?? 'full');
        $snippet = in_array($rawSnip, ['full', 'nat_ont', 'vpn_failover', 'multi_wan', 'force'], true) ? $rawSnip : 'full';
        $force = !empty($opts['force']) || $snippet === 'force';

        $gw1 = $this->sanitizeToken((string) ($opts['wan_gw_1'] ?? ($router['wan_gw_1'] ?? ''))) ?: '192.168.1.1';
        $gw2 = $this->sanitizeToken((string) ($opts['wan_gw_2'] ?? ($router['wan_gw_2'] ?? ''))) ?: '192.168.2.1';
        $gw3 = $this->sanitizeToken((string) ($opts['wan_gw_3'] ?? ($router['wan_gw_3'] ?? '')));

        $label = $meta['label'];
        $major = (int) $meta['major'];
        $connType = ($router['connection_type'] ?? 'public_ip') === 'vpn' ? 'vpn' : 'public_ip';
        $vpn = $connType === 'vpn';
        $protocol = ($router['vpn_type'] ?? '') ?: 'sstp';

        $server = trim((string) ($opts['vps_ip'] ?? ''));
        if ($server === '') {
            $server = $vpn
                ? (string) ($config['vpn_ips'][$protocol] ?? $config['vpn_ip'] ?? $config['public_ip'] ?? '10.218.42.1')
                : (string) ($config['public_ip'] ?? $config['active_server_ip'] ?? '157.66.140.29');
        }
        $remoteEndpointHost = (string) ($config['vpn_host'] ?? $config['public_ip'] ?? $config['active_server_ip'] ?? '157.66.140.29');
        $source = $vpn
            ? (string) ($router['vpn_ip'] ?? $router['nasname'] ?? $router['host'] ?? '')
            : (string) ($router['public_ip'] ?? $router['nasname'] ?? $router['host'] ?? '');
        $id = (int) ($router['id'] ?? 0);
        $name = preg_replace('/[\r\n\x00-\x1f]/', ' ', (string) ($router['name'] ?? ($router['shortname'] ?? 'EXRADIUS-ROUTER')));
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $name) ?: 'router');
        $tag = "EXRADIUS NAS " . ($id ?: $slug);
        $apiUser = trim((string) ($router['username'] ?? '')) ?: 'exradius_api';
        $apiPass = trim((string) ($router['password'] ?? '')) ?: substr(hash('sha256', $secret . '|' . $name), 0, 14);
        $apiPort = (int) ($router['api_port'] ?? 8728) ?: 8728;
        $authPort = (int) ($config['auth_port'] ?? 1812);
        $acctPort = (int) ($config['acct_port'] ?? 1813);
        $coaPort = (int) ($config['coa_port'] ?? ($router['coa_port'] ?? 3799)) ?: 3799;

        $basePayload = [
            'key' => $key,
            'group' => $meta['group'],
            'major' => $major,
            'short' => $meta['short'],
            'label' => $label,
            'version_note' => $meta['note'],
            'wan_mode' => $wanMode,
            'wan_mode_label' => self::MULTI_WAN_MODES[$wanMode]['label'],
            'snippet_mode' => $snippet,
            'filename' => "exradius-{$slug}-" . ($snippet !== 'full' ? $snippet : ($wanMode !== 'single' ? $wanMode : 'script')) . '.rsc',
            'import_cmd' => "/import file-name=exradius-{$slug}.rsc",
        ];

        if ($vpn && $protocol === 'wireguard' && !$meta['wireguard']) {
            return $basePayload + [
                'script' => "# Tidak tersedia: WireGuard memerlukan RouterOS v7+.\n# Pilih seri RouterOS v7 atau gunakan OpenVPN/SSTP/L2TP.",
                'notice' => "WireGuard hanya tersedia di RouterOS v7+. Untuk {$meta['short']}, pilih OpenVPN, SSTP, atau L2TP.",
            ];
        }

        // Snippet 1: NAT Remote ONT Saja
        if ($snippet === 'nat_ont') {
            $script = $this->renderNatOntSnippet($name, $label);
            return $basePayload + ['script' => $script, 'notice' => 'Snippet NAT Remote ONT port 8088 siap tempel di New Terminal Winbox.'];
        }

        // Snippet 2: Multi-WAN Route Saja
        if ($snippet === 'multi_wan') {
            $modeUse = $wanMode === 'single' ? 'failover_pin' : $wanMode;
            $script = $this->renderMultiWanSnippet($name, $label, $modeUse, $server, $remoteEndpointHost, $gw1, $gw2, $gw3, $major, $authPort, $acctPort, $coaPort);
            return $basePayload + ['script' => $script, 'notice' => 'Script Multi-WAN (2+ ISP) terpisah siap menjaga jalur RADIUS & VPN tetap stabil.'];
        }

        // Snippet 3: Failover VPN Saja
        if ($snippet === 'vpn_failover') {
            $script = $this->renderVpnFailoverSnippet($name, $label, $protocol, $server, $remoteEndpointHost, $source, $gw1, $gw2, $major, $id ?: 1);
            return $basePayload + ['script' => $script, 'notice' => 'Script tunnel VPN & Netwatch auto-failover siap dijalankan secara independen.'];
        }

        // Full Script (or Force Script)
        $units = [];
        $units[] = ':local exVersion [/system resource get version]';
        $units[] = ':local exIsV7 ($exVersion ~ "^7[.]")';
        if ($meta['regex'] !== '') {
            $units[] = ':if (!($exVersion ~ ' . $this->literal($meta['regex']) . ')) do={ :put ("PERINGATAN: Script dibuat untuk ' . str_replace('"', '', $meta['short']) . ', router terdeteksi " . $exVersion) }';
        }
        $units[] = ':local exServer ' . $this->literal($server);
        $units[] = ':local exRemoteHost ' . $this->literal($remoteEndpointHost);
        $units[] = ':local exNas ' . $this->literal($source ?: '0.0.0.0');
        $units[] = ':local exSecret ' . $this->literal($secret);
        $units[] = ':local exTag ' . $this->literal($tag);
        $units[] = '/system identity set name=' . $this->literal($name);
        $units[] = '/ip dns set allow-remote-requests=yes';

        $units[] = '### 1. USER API EXRADIUS (MONITORING, PROVISIONING & AUTO-ISOLIR) ###';
        $units[] = ':if ([:len [/user group find where name="EXRADIUS-API"]] = 0) do={ /user group add name="EXRADIUS-API" policy=read,write,api,test,sensitive } else={ /user group set [find where name="EXRADIUS-API"] policy=read,write,api,test,sensitive }';
        $units[] = ':if ([:len [/user find where name=' . $this->literal($apiUser) . ']] = 0) do={ /user add name=' . $this->literal($apiUser) . ' password=' . $this->literal($apiPass) . ' group="EXRADIUS-API" comment="EXRadius Core API" } else={ /user set [find where name=' . $this->literal($apiUser) . '] password=' . $this->literal($apiPass) . ' group="EXRADIUS-API" }';
        $units[] = '/ip service set api port=' . $apiPort . ' disabled=no';

        $units[] = '### 2. KEAMANAN REMOTE & NAT ONT HELPER ###';
        $units[] = ':local exOntIds [/ip firewall nat find where comment="EXRadius ONT"]';
        $units[] = ':if ([:len $exOntIds] = 0) do={ /ip firewall nat add chain=dstnat protocol=tcp dst-port=8088 dst-address-type=local action=dst-nat to-addresses=192.168.1.1 to-ports=80 disabled=yes comment="EXRadius ONT" }';

        if ($wanMode !== 'single') {
            $units[] = '### 3. SMART MULTI-WAN (2+ ISP) PINNING & FAILOVER ###';
            foreach ($this->buildMultiWanUnits($wanMode, $remoteEndpointHost, $server, $gw1, $gw2, $gw3, $major, $authPort, $acctPort, $coaPort) as $mwUnit) {
                $units[] = $mwUnit;
            }
        }

        if ($vpn) {
            $units[] = '### 4. TUNNEL VPN KE SERVER EXRADIUS (' . strtoupper($protocol) . ') ###';
            $vpnUser = trim((string) ($router['vpn_account'] ?? ''));
            $vpnPass = trim((string) ($router['vpn_password'] ?? ''));
            if ($vpnUser === '') {
                $vpnUser = 'exr-pending-' . ($id ?: $slug);
            }
            if ($vpnPass === '') {
                $vpnPass = '<TUNGGU-SYNC-VPN-10DTK-LALU-REFRESH>';
            }
            $sstpPort = (int) ($config['sstp_port'] ?? 4443);
            $ovpnPort = (int) ($config['openvpn_port'] ?? 1194);
            $wgPort = (int) ($config['wireguard_port'] ?? 51820);
            $wgPubKey = trim((string) ($config['wireguard_public_key'] ?? ''));
            $tunnelName = 'exradius-' . $protocol;
            $units[] = ':local exTunnel ' . $this->literal($tunnelName);
            if ($protocol === 'openvpn') {
                $units[] = ':local exVpnCmdV7 ("/interface ovpn-client add name=\\"" . $exTunnel . "\\" connect-to=\\"" . $exRemoteHost . "\\" port=' . $ovpnPort . ' user=\\"' . $vpnUser . '\\" password=\\"' . $vpnPass . '\\" auth=sha256 cipher=aes256-cbc add-default-route=no disabled=no comment=\\"$exTag\\"")';
                $units[] = ':if ([:len [/interface ovpn-client find where name=$exTunnel]] = 0) do={ :if ($exIsV7) do={ :execute $exVpnCmdV7 } else={ /interface ovpn-client add name=$exTunnel connect-to=$exRemoteHost port=' . $ovpnPort . ' user=' . $this->literal($vpnUser) . ' password=' . $this->literal($vpnPass) . ' auth=sha1 cipher=aes128 add-default-route=no disabled=no comment=$exTag } } else={ /interface ovpn-client set [find where name=$exTunnel] connect-to=$exRemoteHost port=' . $ovpnPort . ' user=' . $this->literal($vpnUser) . ' password=' . $this->literal($vpnPass) . ' disabled=no }';
            } elseif ($protocol === 'sstp') {
                $sstpTarget = $sstpPort !== 443 ? ($remoteEndpointHost . ':' . $sstpPort) : $remoteEndpointHost;
                $units[] = ':local exSstpConnect ' . $this->literal($sstpTarget);
                $units[] = ':if ([:len [/interface sstp-client find where name=$exTunnel]] = 0) do={ /interface sstp-client add name=$exTunnel connect-to=$exSstpConnect user=' . $this->literal($vpnUser) . ' password=' . $this->literal($vpnPass) . ' authentication=mschap2 add-default-route=no disabled=no comment=$exTag } else={ /interface sstp-client set [find where name=$exTunnel] connect-to=$exSstpConnect user=' . $this->literal($vpnUser) . ' password=' . $this->literal($vpnPass) . ' disabled=no }';
            } elseif ($protocol === 'l2tp') {
                $units[] = ':if ([:len [/interface l2tp-client find where name=$exTunnel]] = 0) do={ /interface l2tp-client add name=$exTunnel connect-to=$exRemoteHost user=' . $this->literal($vpnUser) . ' password=' . $this->literal($vpnPass) . ' allow=mschap2 add-default-route=no disabled=no comment=$exTag }';
            } else {
                // WireGuard v7
                $units[] = ':if ($exIsV7) do={ :if ([:len [/interface wireguard find where name=$exTunnel]] = 0) do={ /interface wireguard add name=$exTunnel listen-port=' . $wgPort . ' comment=$exTag } } else={ :put "WireGuard butuh RouterOS v7+" }';
                if ($wgPubKey !== '' && $source !== '') {
                    $units[] = ':if ($exIsV7) do={ :if ([:len [/ip address find where address=' . $this->literal($source . '/24') . ']] = 0) do={ /ip address add address=' . $this->literal($source . '/24') . ' interface=$exTunnel comment=$exTag } }';
                    $units[] = ':if ($exIsV7) do={ :if ([:len [/interface wireguard peers find where interface=$exTunnel]] = 0) do={ /interface wireguard peers add interface=$exTunnel public-key=' . $this->literal($wgPubKey) . ' endpoint-address=$exRemoteHost endpoint-port=' . $wgPort . ' allowed-address=10.218.40.0/24 persistent-keepalive=25s comment=$exTag } }';
                }
            }
            $units[] = ':local exRouteTag ("EXRADIUS-TUNNEL-" . ' . $this->literal((string) ($id ?: 1)) . ')';
            $units[] = ':if ([:len [/ip route find where comment=$exRouteTag]] = 0) do={ /ip route add dst-address=($exServer . "/32") gateway=$exTunnel comment=$exRouteTag } else={ /ip route set [find where comment=$exRouteTag] dst-address=($exServer . "/32") gateway=$exTunnel }';
        }

        $units[] = '### 5. EXRADIUS CLIENT, COA INCOMING (' . $coaPort . ') & AAA ###';
        $timeoutToken = ($major === 7) ? '3s' : '3000ms';
        $srcAttr = ($source !== '' && filter_var($source, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) ? ' src-address=$exNas' : '';
        $radParams = "service=ppp,hotspot address=\$exServer secret=\$exSecret authentication-port={$authPort} accounting-port={$acctPort} timeout={$timeoutToken} disabled=no comment=\$exTag{$srcAttr}";

        if ($force) {
            $units[] = '/radius remove [find where comment~$exTag or address=$exServer]';
            $units[] = '/radius add ' . $radParams;
        } else {
            $units[] = ':local exExisting [/radius find where comment=$exTag]';
            $units[] = ':if ([:len $exExisting] = 0) do={ /radius add ' . $radParams . ' } else={ /radius set $exExisting ' . $radParams . ' }';
        }
        $units[] = ':do { /radius move [find where comment=$exTag] 0 } on-error={}';
        $units[] = '/radius incoming set accept=yes port=' . $coaPort;
        $units[] = ':if ([:len [/ip firewall filter find where comment="EXRADIUS COA"]] = 0) do={ /ip firewall filter add chain=input protocol=udp dst-port=' . $coaPort . ' src-address=$exServer action=accept place-before=0 comment="EXRADIUS COA" }';
        $units[] = '/ppp aaa set use-radius=yes accounting=yes interim-update=5m';
        $units[] = ':foreach exHp in=[/ip hotspot find where disabled=no] do={ :local exProf [/ip hotspot get $exHp profile]; /ip hotspot profile set [find where name=$exProf] use-radius=yes radius-accounting=yes radius-interim-update=5m }';
        $units[] = ':put "=== SELESAI: EXRADIUS BERHASIL DITERAPKAN PADA ROUTER ' . str_replace('"', '', $name) . ' ==="';

        $intro = "# EXRADIUS — {$label}\n"
            . "# Router: {$name} (" . ($vpn ? strtoupper($protocol) . " VPN: {$source}" : "NAS IP: {$source}") . ") | WAN Mode: " . self::MULTI_WAN_MODES[$wanMode]['short'] . "\n"
            . "# Simpan backup; cukup copy-paste ke New Terminal Winbox satu kali atau /import file-name={$basePayload['filename']}\n";
        $script = $intro . "{\n    " . implode("\n    ", $units) . "\n}\n";

        $notices = [$meta['note']];
        if ($wanMode !== 'single') {
            $notices[] = self::MULTI_WAN_MODES[$wanMode]['desc'];
        }
        return $basePayload + [
            'script' => $script,
            'notice' => implode(' ', $notices),
        ];
    }

    private function renderNatOntSnippet(string $name, string $label): string
    {
        return "# EXRADIUS NAT HELPER REMOTE ONT — {$name} ({$label})\n"
            . "{\n"
            . "    :if ([:len [/ip firewall address-list find where list=\"EXRADIUS-ONT-ADMINS\"]] = 0) do={\n"
            . "        /ip firewall address-list add list=\"EXRADIUS-ONT-ADMINS\" address=10.218.42.0/24 comment=\"EXRadius SoftEther VPN Admin\"\n"
            . "        /ip firewall address-list add list=\"EXRADIUS-ONT-ADMINS\" address=10.218.40.0/24 comment=\"EXRadius WireGuard VPN Admin\"\n"
            . "    }\n"
            . "    :local exOnt [/ip firewall nat find where comment=\"EXRadius ONT\"]\n"
            . "    :if ([:len \$exOnt] = 0) do={\n"
            . "        /ip firewall nat add chain=dstnat protocol=tcp dst-port=8088 dst-address-type=local action=dst-nat to-addresses=192.168.1.1 to-ports=80 comment=\"EXRadius ONT\"\n"
            . "    } else={\n"
            . "        /ip firewall nat set \$exOnt disabled=no\n"
            . "    }\n"
            . "    :put \"Rule NAT Remote ONT EXRadius (Port 8088) aktif.\"\n"
            . "}\n";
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
            ':local exVersion [/system resource get version]',
            ':local exIsV7 ($exVersion ~ "^7[.]")',
            ':local exServer ' . $this->literal($exServer),
            ':local exRemoteHost ' . $this->literal($remoteHost),
        ];
        foreach ($this->buildMultiWanUnits($wanMode, $remoteHost, $exServer, $gw1, $gw2, $gw3, $major, $authPort, $acctPort, $coaPort) as $u) {
            $units[] = $u;
        }
        $units[] = ':put "=== MULTI-WAN EXRADIUS (' . strtoupper($wanMode) . ') SIAP ==="';
        return "# EXRADIUS SMART MULTI-WAN (2+ ISP) — {$name} | {$label}\n"
            . "# Mode: " . self::MULTI_WAN_MODES[$wanMode]['label'] . "\n"
            . "# Gateway ISP1={$gw1} | ISP2={$gw2}" . ($gw3 !== '' ? " | ISP3={$gw3}" : '') . "\n"
            . "{\n    " . implode("\n    ", $units) . "\n}\n";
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
            . "    :local exServer " . $this->literal($exServer) . "\n"
            . "    :local exGw1 " . $this->literal($gw1) . "\n"
            . "    :local exGw2 " . $this->literal($gw2) . "\n"
            . "    :local exHost " . $this->literal($remoteHost) . "\n"
            . "    :if ([:len [/ip route find where comment=\"EXRADIUS-VPN-ISP1\"]] = 0) do={ /ip route add dst-address=(\$exHost . \"/32\") gateway=\$exGw1 distance=1 check-gateway=ping comment=\"EXRADIUS-VPN-ISP1\" }\n"
            . "    :if ([:len [/ip route find where comment=\"EXRADIUS-VPN-ISP2\"]] = 0) do={ /ip route add dst-address=(\$exHost . \"/32\") gateway=\$exGw2 distance=2 check-gateway=ping comment=\"EXRADIUS-VPN-ISP2\" }\n"
            . "    :if ([:len [/tool netwatch find where comment=\"EXRADIUS-WATCHDOG\"]] = 0) do={\n"
            . "        /tool netwatch add host=\$exServer interval=15s timeout=2s down-script=\"/log warning \\\"EXRadius tunnel down - switching backup route\\\"; :do { /ip firewall connection remove [find where dst-address~\\\"1194|1812|1813\\\"] } on-error={}\" up-script=\"/log info \\\"EXRadius tunnel UP\\\"\" comment=\"EXRADIUS-WATCHDOG\"\n"
            . "    }\n"
            . "    :put \"Failover VPN EXRadius ({$protocol}) & Netwatch Watchdog diterapkan.\"\n"
            . "}\n";
    }

    /**
     * Build RouterOS v6/v7-compatible Multi-WAN units for 2 or more ISPs.
     *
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
        $hosts = array_unique(array_filter([$remoteHost, $exServer], static fn (string $h): bool => filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false));
        if (empty($hosts)) {
            $hosts = [$exServer];
        }

        // Bypass PCC / ECMP mangle for EXRadius & VPN packets so source IP never flaps across ISPs
        $units[] = ':if ([:len [/ip firewall address-list find where list="EXRADIUS-SERVERS"]] = 0) do={ /ip firewall address-list add list="EXRADIUS-SERVERS" address=' . $this->literal($hosts[0]) . ' comment="EXRadius VPS Target" }';
        foreach (array_slice($hosts, 1) as $extraIp) {
            $units[] = ':if ([:len [/ip firewall address-list find where list="EXRADIUS-SERVERS" and address=' . $this->literal($extraIp) . ']] = 0) do={ /ip firewall address-list add list="EXRADIUS-SERVERS" address=' . $this->literal($extraIp) . ' comment="EXRadius Server" }';
        }
        $units[] = ':if ([:len [/ip firewall mangle find where comment="EXRADIUS BYPASS LB OUT"]] = 0) do={ /ip firewall mangle add chain=output dst-address-list="EXRADIUS-SERVERS" action=accept place-before=0 comment="EXRADIUS BYPASS LB OUT" }';
        $units[] = ':if ([:len [/ip firewall mangle find where comment="EXRADIUS BYPASS LB PRE"]] = 0) do={ /ip firewall mangle add chain=prerouting dst-address-list="EXRADIUS-SERVERS" action=accept place-before=0 comment="EXRADIUS BYPASS LB PRE" }';

        if ($wanMode === 'load_balance_bypass') {
            $units[] = ':if ([:len [/ip firewall mangle find where comment="EXRADIUS BYPASS UDP AAA"]] = 0) do={ /ip firewall mangle add chain=output protocol=udp dst-port=' . "{$authPort},{$acctPort},{$coaPort},1194,51820" . ' action=accept place-before=0 comment="EXRADIUS BYPASS UDP AAA" }';
        }

        if ($wanMode === 'failover_pin' || $wanMode === 'load_balance_bypass') {
            foreach ($gws as $idx => $gw) {
                $dist = $idx + 1;
                $cmt = 'EXRADIUS-WAN-' . ($idx + 1);
                $units[] = ':local exGw' . ($idx + 1) . ' ' . $this->literal($gw);
                $units[] = ':if ([:len [/ip route find where comment=' . $this->literal($cmt) . ']] = 0) do={ /ip route add dst-address=' . $this->literal($hosts[0] . '/32') . ' gateway=$exGw' . ($idx + 1) . " distance={$dist} check-gateway=ping comment=" . $this->literal($cmt) . ' } else={ /ip route set [find where comment=' . $this->literal($cmt) . '] gateway=$exGw' . ($idx + 1) . " distance={$dist} }";
            }
        }

        if ($wanMode === 'recursive_watchdog') {
            $probe1 = '1.1.1.1';
            $probe2 = '8.8.8.8';
            $units[] = ':if ([:len [/ip route find where comment="EXRADIUS-REC-PROBE1"]] = 0) do={ /ip route add dst-address=' . $probe1 . '/32 gateway=' . $this->literal($gw1) . ' scope=10 comment="EXRADIUS-REC-PROBE1" }';
            $units[] = ':if ([:len [/ip route find where comment="EXRADIUS-REC-PROBE2"]] = 0) do={ /ip route add dst-address=' . $probe2 . '/32 gateway=' . $this->literal($gw2) . ' scope=10 comment="EXRADIUS-REC-PROBE2" }';
            $units[] = ':if ([:len [/ip route find where comment="EXRADIUS-REC-ISP1"]] = 0) do={ /ip route add dst-address=' . $this->literal($hosts[0] . '/32') . ' gateway=' . $probe1 . ' distance=1 target-scope=10 check-gateway=ping comment="EXRADIUS-REC-ISP1" }';
            $units[] = ':if ([:len [/ip route find where comment="EXRADIUS-REC-ISP2"]] = 0) do={ /ip route add dst-address=' . $this->literal($hosts[0] . '/32') . ' gateway=' . $probe2 . ' distance=2 target-scope=10 check-gateway=ping comment="EXRADIUS-REC-ISP2" }';
            if ($gw3 !== '') {
                $units[] = ':if ([:len [/ip route find where comment="EXRADIUS-REC-ISP3"]] = 0) do={ /ip route add dst-address=' . $this->literal($hosts[0] . '/32') . ' gateway=' . $this->literal($gw3) . ' distance=3 check-gateway=ping comment="EXRADIUS-REC-ISP3" }';
            }
            $units[] = ':if ([:len [/tool netwatch find where comment="EXRADIUS-MULTIWAN-WATCHDOG"]] = 0) do={ /tool netwatch add host=' . $probe1 . ' interval=10s timeout=2s down-script="/log warning \\"ISP1 EXRadius down -> fallback ISP2\\"; :do { /ip firewall connection remove [find where dst-address~\\"1194|1812|1813|3799\\"] } on-error={}" up-script="/log info \\"ISP1 EXRadius pulih\\"" comment="EXRADIUS-MULTIWAN-WATCHDOG" }';
        }

        // RouterOS v7 isolated routing table optional bind for Multi-WAN pinning
        if ($major === 0) {
            $units[] = ':if ($exIsV7) do={ :do { /routing table add name="EXRADIUS-WAN" fib comment="EXRadius Multi-WAN Table" } on-error={} }';
        } elseif ($major === 7) {
            $units[] = ':do { /routing table add name="EXRADIUS-WAN" fib comment="EXRadius Multi-WAN Table" } on-error={}';
        }

        return $units;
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
