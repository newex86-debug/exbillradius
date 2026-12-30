<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Multi-Generation MikroTik RouterOS Script Engine
 * Supports Universal Auto-Detect, RouterOS v7 (7.1 .. 7.18+), and RouterOS v6 (6.30 .. 6.49.18+)
 * across WireGuard, SSTP, OpenVPN, L2TP/IPSec, and Direct Public IP transports.
 */
final class MikroTikScriptService
{
    public const DEFAULT_KEY = 'v7_16_plus';

    /** @var array<string, array{major:int,group:string,label:string,short:string,regex:string,wireguard:bool,sstp_modern:bool,sstp_cert_addr:bool,ovpn_modern:bool,l2tp:bool,note:string}> */
    public const VERSION_META = [
        'auto' => [
            'major' => 0,
            'group' => 'Universal (Otomatis)',
            'label' => 'Auto-Detect Universal (Semua RouterOS v6.40+ & v7.x)',
            'short' => 'Auto v6/v7',
            'regex' => '',
            'wireguard' => true,
            'sstp_modern' => true,
            'sstp_cert_addr' => true,
            'ovpn_modern' => true,
            'l2tp' => true,
            'note' => 'Deteksi otomatis versi RouterOS saat dijalankan: menyesuaikan sintaks v6 atau v7 secara dinamis.',
        ],
        'v7_16_plus' => [
            'major' => 7,
            'group' => 'Seri RouterOS v7',
            'label' => 'RouterOS 7.16+ – 7.18+ (Terbaru / Stable)',
            'short' => 'ROS 7.16+',
            'regex' => '^7[.](1[6-9]|[2-9][0-9])([^0-9]|$)',
            'wireguard' => true,
            'sstp_modern' => true,
            'sstp_cert_addr' => true,
            'ovpn_modern' => true,
            'l2tp' => true,
            'note' => 'Cocok untuk RouterOS 7.16, 7.17, 7.18+ (CCR2004, RB5009, L009, hEX refresh, CHR).',
        ],
        'v7_15' => [
            'major' => 7,
            'group' => 'Seri RouterOS v7',
            'label' => 'RouterOS 7.15 – 7.15.x',
            'short' => 'ROS 7.15',
            'regex' => '^7[.]15([^0-9]|$)',
            'wireguard' => true,
            'sstp_modern' => true,
            'sstp_cert_addr' => true,
            'ovpn_modern' => true,
            'l2tp' => true,
            'note' => 'Sintaks RouterOS 7.15.x dengan WireGuard, SSTP modern, OpenVPN TCP SHA256 & L2TP.',
        ],
        'v7_13_14' => [
            'major' => 7,
            'group' => 'Seri RouterOS v7',
            'label' => 'RouterOS 7.13 – 7.14.x (Stabil Menengah)',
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
            'label' => 'RouterOS 7.7 – 7.12.x (v7 Standar)',
            'short' => 'ROS 7.7–12',
            'regex' => '^7[.]([7-9]|1[0-2])([^0-9]|$)',
            'wireguard' => true,
            'sstp_modern' => true,
            'sstp_cert_addr' => true,
            'ovpn_modern' => true,
            'l2tp' => true,
            'note' => 'Cocok untuk RouterOS 7.7 s/d 7.12.x (mis. 7.11.2 LTS / 7.12.1) termasuk fallback SSTP.',
        ],
        'v7_1_6' => [
            'major' => 7,
            'group' => 'Seri RouterOS v7',
            'label' => 'RouterOS 7.1 – 7.6.x (v7 Awal / Legacy)',
            'short' => 'ROS 7.1–7.6',
            'regex' => '^7[.][1-6]([^0-9]|$)',
            'wireguard' => true,
            'sstp_modern' => true,
            'sstp_cert_addr' => true,
            'ovpn_modern' => false,
            'l2tp' => true,
            'note' => 'Mendukung RouterOS 7.1 – 7.6.x awal: WireGuard aktif, OpenVPN memakai parameter kompatibel SHA1/AES128.',
        ],
        'v6_49_18_plus' => [
            'major' => 6,
            'group' => 'Seri RouterOS v6',
            'label' => 'RouterOS 6.49.18+ (v6 Terakhir)',
            'short' => 'ROS 6.49.18+',
            'regex' => '^6[.]49[.](1[89]|[2-9][0-9])([^0-9]|$)',
            'wireguard' => false,
            'sstp_modern' => false,
            'sstp_cert_addr' => true,
            'ovpn_modern' => false,
            'l2tp' => true,
            'note' => 'RouterOS v6 terbaru (6.49.18+). Untuk VPN gunakan SSTP, OpenVPN, atau L2TP (tanpa WireGuard).',
        ],
        'v6_49_x' => [
            'major' => 6,
            'group' => 'Seri RouterOS v6',
            'label' => 'RouterOS 6.49 – 6.49.17 (Long-Term)',
            'short' => 'ROS 6.49.x',
            'regex' => '^6[.]49([.]([0-9]|1[0-7]))?([^0-9]|$)',
            'wireguard' => false,
            'sstp_modern' => false,
            'sstp_cert_addr' => true,
            'ovpn_modern' => false,
            'l2tp' => true,
            'note' => 'Cocok untuk RB750Gr3/CCR1009/RB1100 pada cabang Long-Term 6.49 – 6.49.17.',
        ],
        'v6_45_48' => [
            'major' => 6,
            'group' => 'Seri RouterOS v6',
            'label' => 'RouterOS 6.45 – 6.48.x (Klasik LTS)',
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
            'label' => 'RouterOS 6.40 – 6.44.x (Legacy)',
            'short' => 'ROS 6.40–44',
            'regex' => '^6[.]4[0-4]([^0-9]|$)',
            'wireguard' => false,
            'sstp_modern' => false,
            'sstp_cert_addr' => false,
            'ovpn_modern' => false,
            'l2tp' => true,
            'note' => 'Kompatibel RouterOS 6.40 – 6.44.x dengan parameter SSTP/OVPN legacy tanpa atribut cert baru.',
        ],
        'v6_older' => [
            'major' => 6,
            'group' => 'Seri RouterOS v6',
            'label' => 'RouterOS 6.30 – 6.39.x (Ultra Legacy)',
            'short' => 'ROS 6.30–39',
            'regex' => '^6[.]3[0-9]([^0-9]|$)',
            'wireguard' => false,
            'sstp_modern' => false,
            'sstp_cert_addr' => false,
            'ovpn_modern' => false,
            'l2tp' => true,
            'note' => 'Router v6 sangat lawas (6.3x). Disarankan pakai IP Publik atau L2TP karena keterbatasan cipher TLS.',
        ],
    ];

    /**
     * Backward-compatible aliases (e.g. legacy '6' / '7').
     */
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

    /**
     * Classify raw RouterOS version string or last_status_note (e.g. "RouterOS 6.48.6 (MIPSBE)") into catalog key.
     */
    public static function detectFromVersionString(string $raw): string
    {
        if (!preg_match('/(?:RouterOS\s+)?(6|7)\.(\d+)(?:\.(\d+))?/i', $raw, $m)) {
            return '';
        }
        $maj = (int) $m[1];
        $min = (int) $m[2];
        $patch = isset($m[3]) ? (int) $m[3] : 0;

        if ($maj === 7) {
            if ($min >= 16) return 'v7_16_plus';
            if ($min === 15) return 'v7_15';
            if ($min >= 13) return 'v7_13_14';
            if ($min >= 7) return 'v7_7_12';
            return 'v7_1_6';
        }
        if ($min >= 49) {
            return ($patch >= 18) ? 'v6_49_18_plus' : 'v6_49_x';
        }
        if ($min >= 45) return 'v6_45_48';
        if ($min >= 40) return 'v6_40_44';
        if ($min >= 30) return 'v6_older';
        return 'v6_older';
    }

    /**
     * Expose lightweight catalog for dropdowns & router/NAS forms.
     *
     * @return array<int, array<string, mixed>>
     */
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
                'sstp' => true,
                'openvpn' => true,
                'l2tp' => $meta['l2tp'],
                'note' => $meta['note'],
            ];
        }
        return $out;
    }

    public static function labelFor(string|int|null $key): string
    {
        $k = self::normalizeVersionKey($key, 'auto');
        return self::VERSION_META[$k]['short'] ?? 'Auto';
    }

    public function variants(array $router, array $config, string $secret): array
    {
        $scripts = [];
        foreach (self::VERSION_META as $key => $meta) {
            $scripts[$key] = $this->render($router, $config, $secret, $key, $meta);
        }
        return $scripts;
    }

    private function render(array $router, array $config, string $secret, string $key, array $meta): array
    {
        $label = $meta['label'];
        $major = (int) $meta['major'];
        $vpn = ($router['connection_type'] ?? 'public_ip') === 'vpn';
        $protocol = ($router['vpn_type'] ?? '') ?: 'wireguard';

        $basePayload = [
            'key' => $key,
            'group' => $meta['group'],
            'major' => $major,
            'short' => $meta['short'],
            'label' => $label,
            'wireguard' => (bool) $meta['wireguard'],
            'version_note' => $meta['note'],
        ];

        if (!$vpn && ($config['connection_mode'] ?? '') === 'vpn') {
            return $basePayload + $this->unavailable($label, 'Server RADIUS ini hanya menerima koneksi VPN. Pilih jalur VPN yang didukung.');
        }
        if ($vpn && ($config['connection_mode'] ?? '') === 'public_ip') {
            return $basePayload + $this->unavailable($label, 'Server RADIUS ini hanya menerima koneksi IP Public. Ubah ke mode Hybrid / VPN di Pengaturan Server jika ingin memakai tunnel.');
        }
        if ($vpn && $protocol === 'wireguard' && !$meta['wireguard']) {
            return $basePayload + $this->unavailable($label, "WireGuard hanya tersedia di RouterOS v7+. Untuk {$meta['short']}, pilih protokol SSTP, OpenVPN, atau L2TP/IPSec.");
        }
        if ($vpn && !in_array($protocol, ['wireguard', 'sstp', 'openvpn', 'l2tp'], true)) {
            return $basePayload + $this->unavailable($label, 'Script tunnel otomatis tersedia untuk WireGuard, SSTP, OpenVPN, dan L2TP/IPSec.');
        }

        $server = $vpn
            ? ($config['vpn_ips'][$protocol] ?? $config['vpn_ip'] ?? '')
            : ($config['public_ip'] ?? $config['active_server_ip'] ?? '');
        $source = $vpn ? ($router['vpn_ip'] ?? $router['host'] ?? '') : ($router['host'] ?? '');
        $sample = empty($router['id']);
        if ($vpn && $sample) {
            $source = 'ISI_IP_TUNNEL_NAS';
        }
        if (($vpn && !filter_var($server, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))
            || (!$vpn && !filter_var($server, FILTER_VALIDATE_IP) && !filter_var($server, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
            return $basePayload + $this->unavailable($label, 'Alamat server RADIUS belum dikonfigurasi dengan benar.');
        }
        if (!$sample && !filter_var($source, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $basePayload + $this->unavailable($label, 'Simpan alamat IPv4 NAS pada data router sebelum menyalin script.');
        }
        if ($secret === '') {
            return $basePayload + $this->unavailable($label, 'Shared secret NAS RADIUS belum tersedia.');
        }

        $name = preg_replace('/[\r\n\x00-\x1f]/', ' ', (string) ($router['name'] ?? 'Template'));
        $id = (int) ($router['id'] ?? 0);
        $suffix = $id ?: 'template';

        $units = [
            ':local exVersion [/system resource get version]',
            ':local exIsV7 ($exVersion ~ "^7[.]")',
        ];
        if ($meta['regex'] !== '') {
            $units[] = ':if (!($exVersion ~ ' . $this->literal($meta['regex']) . ')) do={ :error ("Gunakan " . ' . $this->literal($label) . ' . " untuk script ini. Terdeteksi RouterOS: " . $exVersion) }';
        }
        $units[] = ':local exServer ' . $this->literal($server);
        $units[] = ':local exNas ' . $this->literal($source);
        $units[] = ':local exSecret ' . $this->literal($secret);
        $units[] = ':local exTag ' . $this->literal("EXRadius NAS $suffix");

        if (!$vpn && !filter_var($server, FILTER_VALIDATE_IP)) {
            $units[] = ':set exServer [:resolve $exServer]';
        }
        if ($vpn && $sample) {
            $units[] = ':if (!([:typeof [:toip $exNas]] = "ip")) do={ :error "Isi IP tunnel dari data NAS EXRadius." }';
        }

        $needsPassword = $vpn && $protocol !== 'wireguard';
        $warnings = [$meta['note']];

        if ($vpn) {
            $host = $config['vpn_host'] ?? $config['public_ip'] ?? '';
            if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                return $basePayload + $this->unavailable($label, 'Hostname VPN belum tersedia di pengaturan server.');
            }
            $ifacePrefix = match ($protocol) {
                'wireguard' => 'wg',
                'openvpn' => 'ovpn',
                'l2tp' => 'l2tp',
                default => $protocol,
            };
            $interface = "exr-{$ifacePrefix}-{$suffix}";
            $units[] = ':local exTunnel ' . $this->literal($interface);
            $units[] = ':local exRouteTag ' . $this->literal("EXRadius tunnel $suffix");

            if ($protocol === 'wireguard') {
                if ($key === 'auto') {
                    $units[] = ':if (!$exIsV7) do={ :error "WireGuard membutuhkan RouterOS v7+. Pada RouterOS v6 gunakan SSTP, OpenVPN, atau L2TP." }';
                }
                $wgKey = trim((string) ($config['wireguard_public_key'] ?? ''));
                if (!preg_match('~^[A-Za-z0-9+/]{43}=$~D', $wgKey)) {
                    $wgKey = 'ISI_PUBLIC_KEY_VPS';
                    $warnings[] = 'Isi public key WireGuard VPS sebelum menjalankan script.';
                }
                $port = (int) ($config['vpn_port'] ?? 51820);
                $units[] = ':local exServerKey ' . $this->literal($wgKey);
                $units[] = ':if ($exServerKey = "ISI_PUBLIC_KEY_VPS") do={ :error "Isi public key WireGuard VPS." }';
                $units[] = ':if ([:len [/interface wireguard find where name=$exTunnel]] = 0) do={ /interface wireguard add name=$exTunnel }';
                $units[] = ':local exNasCidr ($exNas . "/32")';
                $units[] = $this->upsert('/ip address', 'comment=$exRouteTag', 'address=$exNasCidr interface=$exTunnel comment=$exRouteTag');
                $units[] = $this->upsert(
                    '/interface wireguard peers',
                    'comment=$exRouteTag',
                    'interface=$exTunnel public-key=$exServerKey endpoint-address=' . $this->literal($host)
                    . " endpoint-port=$port" . ' allowed-address=($exServer . "/32") persistent-keepalive=25s comment=$exRouteTag'
                );
                $units[] = ':put ("Public key router: " . [/interface wireguard get [find where name=$exTunnel] public-key])';
                $warnings[] = 'Daftarkan public key router sebagai peer di VPS dengan IP NAS yang sudah disimpan.';
            } else {
                $defaultPort = match ($protocol) {
                    'sstp' => 443,
                    'openvpn' => 1194,
                    'l2tp' => 1701,
                    default => 443,
                };
                $port = (int) ($config['vpn_ports'][$protocol] ?? $defaultPort);
                $units[] = ':local exVpnUser ' . $this->literal(($router['vpn_account'] ?? '') ?: 'ISI_USERNAME_VPN');
                $units[] = ':local exVpnPassword "ISI_PASSWORD_VPN"';
                $units[] = ':if (($exVpnUser = "ISI_USERNAME_VPN") || ($exVpnPassword = "ISI_PASSWORD_VPN")) do={ :error "Isi username dan password akun VPN." }';

                if ($protocol === 'sstp') {
                    $client = '/interface sstp-client';
                    $creds = 'name=$exTunnel user=$exVpnUser password=$exVpnPassword add-default-route=no disabled=no';
                    $certAddr = $meta['sstp_cert_addr'] ? ' verify-server-address-from-certificate=yes' : '';
                    $authLegacy = " authentication=mschap2 verify-server-certificate=yes{$certAddr} {$creds}";
                    $legacyCmd = $this->upsert($client, 'name=$exTunnel', 'connect-to=' . $this->literal("$host:$port") . $authLegacy);
                    $modernCmd = $this->upsert($client, 'name=$exTunnel', 'connect-to=' . $this->literal($host) . " port=$port authentication=mschap2 verify-server-certificate=yes verify-server-address-from-certificate=yes {$creds}");

                    if ($key === 'auto') {
                        $units[] = ':if ($exIsV7) do={ :do { :local exApplySstp [:parse ' . $this->literal($modernCmd)
                            . ']; $exApplySstp exTunnel=$exTunnel exVpnUser=$exVpnUser exVpnPassword=$exVpnPassword } on-error={ ' . $legacyCmd . ' } } else={ ' . $legacyCmd . ' }';
                    } elseif ($meta['sstp_modern']) {
                        $units[] = ':do { :local exApplySstp [:parse ' . $this->literal($modernCmd)
                            . ']; $exApplySstp exTunnel=$exTunnel exVpnUser=$exVpnUser exVpnPassword=$exVpnPassword } on-error={ ' . $legacyCmd . ' }';
                    } else {
                        $units[] = $legacyCmd;
                    }
                    $warnings[] = 'Pastikan RouterOS mempercayai CA sertifikat server dan jam router/SNTP sudah benar.';
                } elseif ($protocol === 'openvpn') {
                    $client = '/interface ovpn-client';
                    $creds = 'name=$exTunnel user=$exVpnUser password=$exVpnPassword add-default-route=no disabled=no';
                    $legacyOvpn = $this->upsert($client, 'name=$exTunnel', 'connect-to=' . $this->literal($host) . " port=$port mode=ip verify-server-certificate=yes auth=sha1 cipher=aes128 {$creds}");
                    $modernOvpn = $this->upsert($client, 'name=$exTunnel', 'connect-to=' . $this->literal($host) . " port=$port mode=ip verify-server-certificate=yes protocol=tcp auth=sha256 cipher=aes128-cbc route-nopull=yes {$creds}");
                    if ($key === 'auto') {
                        $units[] = ':if ($exIsV7) do={ :do { :local exApplyOvpn [:parse ' . $this->literal($modernOvpn)
                            . ']; $exApplyOvpn exTunnel=$exTunnel exVpnUser=$exVpnUser exVpnPassword=$exVpnPassword } on-error={ ' . $legacyOvpn . ' } } else={ ' . $legacyOvpn . ' }';
                    } elseif ($meta['ovpn_modern']) {
                        $units[] = $modernOvpn;
                    } else {
                        $units[] = $legacyOvpn;
                    }
                    $warnings[] = 'Pastikan sertifikat CA server sudah diimpor dan jam router sinkron.';
                } else {
                    // L2TP Client (kompatibel v6.30+ s/d v7 terbaru)
                    $client = '/interface l2tp-client';
                    $creds = 'name=$exTunnel connect-to=' . $this->literal($host) . ' user=$exVpnUser password=$exVpnPassword allow=mschap2 add-default-route=no disabled=no';
                    $units[] = $this->upsert($client, 'name=$exTunnel', $creds);
                    $warnings[] = 'Mode L2TP: bila server L2TP memakai IPSec Pre-Shared Key, aktifkan use-ipsec=yes & ipsec-secret di interface L2TP.';
                }
            }
            $units[] = $this->upsert('/ip route', 'comment=$exRouteTag', 'dst-address=($exServer . "/32") gateway=$exTunnel comment=$exRouteTag');
        }

        // RouterOS v6 requires ms unit reliably across older 6.3x-6.48; 3000ms works on ALL v6 & v7 versions.
        $timeoutToken = ($major === 7) ? '3s' : '3000ms';
        $radiusParams = 'service=ppp,hotspot address=$exServer secret=$exSecret authentication-port=' . (int) ($config['auth_port'] ?? 1812)
            . ' accounting-port=' . (int) ($config['acct_port'] ?? 1813) . " timeout={$timeoutToken} disabled=no comment=\$exTag"
            . ($source !== '' ? ' src-address=$exNas' : '');
        $findLegacy = $sample ? '' : ':if ([:len $exExisting] = 0) do={ :set exExisting [/radius find where comment='
            . $this->literal('VizBill RADIUS (' . ($router['name'] ?? '') . ')') . '] }';
        $units[] = ':local exExisting [/radius find where comment=$exTag]';
        if ($findLegacy !== '') {
            $units[] = $findLegacy;
        }
        $units[] = ':if ([:len $exExisting] > 1) do={ :error "Entri RADIUS EXRadius ganda. Periksa /radius print." }';
        $units[] = ':if ([:len $exExisting] = 0) do={ /radius add ' . $radiusParams . ' } else={ /radius set $exExisting ' . $radiusParams . ' }';
        if ($vpn) {
            $units[] = ':if ([/ping address=$exServer src-address=$exNas count=3 interval=1s] = 0) do={ :error "Tunnel belum menjangkau server. Setelah tunnel aktif, jalankan ulang script untuk mengaktifkan AAA." }';
        }
        $units[] = '/ppp aaa set use-radius=yes accounting=yes interim-update=5m';
        $units[] = ':foreach exHotspot in=[/ip hotspot find where disabled=no] do={ :local exProfile [/ip hotspot get $exHotspot profile]; /ip hotspot profile set [find where name=$exProfile] use-radius=yes radius-accounting=yes radius-interim-update=5m }';
        $units[] = ':put "Entri RADIUS EXRadius berhasil diterapkan. Cek /radius print & uji autentikasi."';

        $coaPort = (int) ($config['coa_port'] ?? 3799);
        $intro = "# EXRadius | $name | $label | " . ($vpn ? strtoupper($protocol) : 'IP PUBLIK') . "\n"
            . "# Salin blok utuh ke New Terminal Winbox/SSH atau import sebagai file .rsc.\n"
            . "# CoA/PoD: izinkan UDP $coaPort dari IP server RADIUS ($server), lalu jalankan /radius incoming set accept=yes port=$coaPort.\n";
        $script = $intro . "{\n    " . implode("\n    ", $units) . "\n}\n";

        return $basePayload + [
            'script' => $script,
            'notice' => implode(' ', array_unique($warnings)),
            'vpn_password' => $needsPassword,
            'nas_address' => $vpn && $sample,
        ];
    }

    private function upsert(string $menu, string $match, string $options): string
    {
        $find = '[' . $menu . ' find where ' . $match . ']';
        return ':if ([:len ' . $find . '] = 0) do={ ' . $menu . ' add ' . $options
            . ' } else={ ' . $menu . ' set ' . $find . ' ' . $options . ' }';
    }

    private function unavailable(string $label, string $notice): array
    {
        return ['label' => $label, 'script' => '', 'notice' => $notice, 'vpn_password' => false, 'nas_address' => false];
    }

    private function literal(string $value): string
    {
        $value = strtr($value, ['\\' => '\\\\', '"' => '\\"', '$' => '\\$']);
        $value = preg_replace_callback('/[\x00-\x1f\x7f-\xff?]/', static fn (array $m): string => '\\' . strtoupper(bin2hex($m[0])), $value);
        return '"' . $value . '"';
    }
}
