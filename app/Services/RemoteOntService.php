<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

class RemoteOntService
{
    private Database $db;
    private Auth $auth;
    private MikroTikService $mikrotik;

    public function __construct(Database $db, Auth $auth, MikroTikService $mikrotik)
    {
        $this->db = $db;
        $this->auth = $auth;
        $this->mikrotik = $mikrotik;
    }

    /**
     * Strict IPv4 validation with SSRF guard:
     * Allows ISP private/CGNAT/public ranges (10.x, 100.64.x, 172.16.x, 192.168.x, public)
     * while blocking loopback, link-local / cloud metadata (169.254.x.x), 0.0.0.0/8, and multicast/reserved.
     */
    public static function validateTargetIp(string $rawIp): string
    {
        $ip = trim($rawIp);
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new \InvalidArgumentException('Format IPv4 tidak valid (contoh: 10.10.12.50 atau 100.64.1.25).');
        }
        $long = ip2long($ip);
        if ($long === false) {
            throw new \InvalidArgumentException('Alamat IP tidak valid.');
        }
        $u = (int) sprintf('%u', $long);

        // 0.0.0.0/8
        if ($u <= 0x00FFFFFF) {
            throw new \InvalidArgumentException('IP 0.0.0.0/8 tidak diperbolehkan untuk remote ONT.');
        }
        // 127.0.0.0/8 (Loopback)
        if ($u >= 0x7F000000 && $u <= 0x7FFFFFFF) {
            throw new \InvalidArgumentException('IP loopback 127.x.x.x diblokir demi keamanan server.');
        }
        // 169.254.0.0/16 (Link-local / Cloud Metadata)
        if ($u >= 0xA9FE0000 && $u <= 0xA9FEFFFF) {
            throw new \InvalidArgumentException('IP link-local / metadata 169.254.x.x diblokir.');
        }
        // 224.0.0.0/4 & 240.0.0.0/4 (Multicast, Reserved & Broadcast)
        if ($u >= 0xE0000000) {
            throw new \InvalidArgumentException('IP multicast / broadcast / reserved tidak valid untuk ONT.');
        }

        return $ip;
    }

    public static function validatePort(int $port): int
    {
        if ($port < 1 || $port > 65535) {
            throw new \InvalidArgumentException('Port ONT harus di antara 1 sampai 65535.');
        }
        return $port;
    }

    public static function validateScheme(string $scheme): string
    {
        $s = strtolower(trim($scheme));
        return $s === 'https' ? 'https' : 'http';
    }

    public function overview(?int $popScope = null, array $filters = []): array
    {
        $where = ["c.status != 'terminated'"];
        $params = [];
        if ($popScope) {
            $where[] = 'COALESCE(c.pop_id, r.pop_id, 1) = CAST(:pid AS SIGNED)';
            $params[':pid'] = $popScope;
        }

        $customers = $this->db->query(
            "SELECT c.id, c.customer_code, c.full_name, c.phone, c.service_type, c.pppoe_username,
                    c.static_ip, c.ont_mgmt_ip, c.ont_mgmt_port, c.ont_mgmt_scheme,
                    c.ont_name, c.ont_serial, c.mac_address, c.rx_power_dbm, c.status, c.is_online,
                    c.router_id, p.name AS package_name,
                    r.name AS router_name, r.host AS router_host, r.mode AS router_mode,
                    o.code AS odp_code, c.odp_port
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id
             LEFT JOIN routers r ON r.id = c.router_id
             LEFT JOIN odp_nodes o ON o.id = c.odp_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY c.is_online DESC, c.id DESC
             LIMIT 1000",
            $params
        );

        // Map open / latest radacct IP by lowercase username
        $acctRows = $this->db->query(
            "SELECT LOWER(username) AS uname, framedipaddress, acctstoptime, radacctid
             FROM radacct
             WHERE framedipaddress IS NOT NULL AND framedipaddress != ''
             ORDER BY (acctstoptime IS NULL) DESC, radacctid DESC"
        );
        $ipByUser = [];
        foreach ($acctRows as $ar) {
            $u = (string) ($ar['uname'] ?? '');
            if ($u !== '' && !isset($ipByUser[$u])) {
                $ipByUser[$u] = (string) $ar['framedipaddress'];
            }
        }

        $onlineWithIp = 0;
        $staticCount = 0;
        foreach ($customers as &$c) {
            $uKey = strtolower(trim((string) ($c['pppoe_username'] ?? '')));
            $radIp = $uKey !== '' ? ($ipByUser[$uKey] ?? '') : '';
            $mgmtIp = trim((string) ($c['ont_mgmt_ip'] ?? ''));
            $staticIp = trim((string) ($c['static_ip'] ?? ''));
            $resolvedIp = $mgmtIp !== '' ? $mgmtIp : ($radIp !== '' ? $radIp : $staticIp);

            $c['resolved_ip'] = $resolvedIp;
            $c['radacct_ip'] = $radIp;
            $c['ont_mgmt_port'] = (int) ($c['ont_mgmt_port'] ?: 80);
            $c['ont_mgmt_scheme'] = self::validateScheme((string) ($c['ont_mgmt_scheme'] ?? 'http'));
            if ((int) ($c['is_online'] ?? 0) === 1 && $resolvedIp !== '') {
                $onlineWithIp++;
            }
            if ($staticIp !== '' || $mgmtIp !== '') {
                $staticCount++;
            }
        }
        unset($c);

        $routers = $this->db->query(
            'SELECT id, name, host, public_ip, connection_type, api_port, mode, status, pop_id FROM routers'
            . ($popScope ? ' WHERE pop_id = :pid' : '')
            . ' ORDER BY id ASC',
            $popScope ? [':pid' => $popScope] : []
        );

        $tunnelWhere = ["s.tunnel_status = 'active'"];
        $tunnelParams = [];
        if ($popScope) {
            $tunnelWhere[] = 'COALESCE(c.pop_id, r.pop_id, 1) = CAST(:pid AS SIGNED)';
            $tunnelParams[':pid'] = $popScope;
        }
        $activeTunnels = $this->db->query(
            "SELECT s.*, c.full_name, c.customer_code, r.name AS router_name, r.host AS router_host, r.public_ip AS router_public_ip, r.connection_type AS router_connection_type, r.mode AS router_mode
             FROM ont_remote_sessions s
             LEFT JOIN customers c ON c.id = s.customer_id
             LEFT JOIN routers r ON r.id = COALESCE(s.tunnel_router_id, s.router_id)
             WHERE " . implode(' AND ', $tunnelWhere) . "
             ORDER BY s.id DESC",
            $tunnelParams
        );

        $recentWhere = $popScope ? 'WHERE COALESCE(c.pop_id, r.pop_id, 1) = CAST(:pid AS SIGNED)' : '';
        $recentSessions = $this->db->query(
            "SELECT s.*, c.full_name, c.customer_code, r.name AS router_name
             FROM ont_remote_sessions s
             LEFT JOIN customers c ON c.id = s.customer_id
             LEFT JOIN routers r ON r.id = COALESCE(s.tunnel_router_id, s.router_id)
             {$recentWhere}
             ORDER BY s.id DESC
             LIMIT 30",
            $popScope ? [':pid' => $popScope] : []
        );

        $onlineCount = 0;
        foreach ($customers as $c) {
            if ((int) ($c['is_online'] ?? 0) === 1) {
                $onlineCount++;
            }
        }

        return [
            'summary' => [
                'total_customers' => count($customers),
                'online_count' => $onlineCount,
                'online_with_ip' => $onlineWithIp,
                'static_or_mgmt_count' => $staticCount,
                'active_tunnels_count' => count($activeTunnels),
                'recent_count' => count($recentSessions),
            ],
            'customers' => $customers,
            'routers' => $routers,
            'active_tunnels' => $activeTunnels,
            'recent_sessions' => $recentSessions,
        ];
    }

    public function resolveByIp(string $rawIp, ?int $popScope = null): array
    {
        $ip = self::validateTargetIp($rawIp);
        $customer = $this->findCustomerByIp($ip, $popScope);
        return [
            'ip' => $ip,
            'matched' => $customer !== null,
            'customer' => $customer,
        ];
    }

    public function probeIp(array $in, array $actor, ?int $popScope = null): array
    {
        $ip = self::validateTargetIp((string) ($in['ip'] ?? ''));
        $port = self::validatePort((int) ($in['port'] ?? 80));
        $scheme = self::validateScheme((string) ($in['scheme'] ?? ($port === 443 || $port === 8443 ? 'https' : 'http')));
        $scanPorts = !empty($in['scan_ports']);
        $customerId = !empty($in['customer_id']) ? (int) $in['customer_id'] : null;

        $customer = $customerId ? $this->loadCustomer($customerId, $popScope) : $this->findCustomerByIp($ip, $popScope);
        if ($customerId && !$customer) {
            throw new \RuntimeException('Data pelanggan tidak ditemukan atau di luar akses POP Anda.');
        }
        $router = $this->resolveRouter(!empty($in['router_id']) ? (int) $in['router_id'] : (int) ($customer['router_id'] ?? 0), $popScope);

        // 1. Direct TCP connect probe from PHP server
        $t0 = microtime(true);
        $errno = 0;
        $errstr = '';
        $sock = @fsockopen($ip, $port, $errno, $errstr, 1.6);
        $latencyMs = round((microtime(true) - $t0) * 1000, 1);
        $tcpOpen = $sock !== false;
        if ($sock) {
            @fclose($sock);
        }

        // 2. Optional quick multi-port scan for ONT common management ports
        $portResults = [];
        if ($scanPorts) {
            $candidates = array_values(array_unique([$port, 80, 443, 8080, 8443, 7547]));
            foreach ($candidates as $p) {
                $pt0 = microtime(true);
                $ps = @fsockopen($ip, (int) $p, $pe, $pes, 0.45);
                $pOpen = $ps !== false;
                if ($ps) {
                    @fclose($ps);
                }
                $portResults[] = [
                    'port' => (int) $p,
                    'open' => $pOpen,
                    'latency_ms' => round((microtime(true) - $pt0) * 1000, 1),
                    'label' => $this->portLabel((int) $p),
                ];
            }
        }

        // 3. HTTP/HTTPS banner & vendor fingerprint (only if TCP open)
        $httpStatus = 0;
        $title = '';
        $serverHeader = '';
        $detectedVendor = $this->guessVendorFromModel((string) ($customer['ont_name'] ?? ''));
        $httpSnippetError = '';
        if ($tcpOpen) {
            $jar = [];
            $resp = $this->fetchProxyHttp([
                'ip' => $ip,
                'port' => $port,
                'scheme' => $scheme,
            ], '/', 'GET', null, '', $jar, 2);
            $httpStatus = (int) ($resp['status'] ?? 0);
            $serverHeader = (string) ($resp['headers']['server'] ?? '');
            $httpSnippetError = (string) ($resp['error'] ?? '');
            $body = (string) ($resp['body'] ?? '');
            if ($body !== '' && preg_match('/<title[^>]*>(.*?)<\/title>/is', $body, $m)) {
                $title = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $title = mb_substr(preg_replace('/\s+/', ' ', $title) ?? '', 0, 180);
            }
            $fp = $this->detectVendorFromFingerprint($title, $serverHeader, $body);
            if ($fp !== '') {
                $detectedVendor = $fp;
            }
        }

        $routerHost = trim((string) ($router['public_ip'] ?? '')) ?: (string) ($router['host'] ?? 'IP-ROUTER-MIKROTIK');
        $suggestedPort = $this->pickAvailableTunnelPort(!empty($router['id']) ? (int) $router['id'] : null);
        $natCli = "/ip firewall nat add chain=dstnat protocol=tcp dst-port={$suggestedPort} action=dst-nat to-addresses={$ip} to-ports={$port} comment=\"VIZBILL-ONT-{$ip}\"";

        $sessionId = $this->db->insert('ont_remote_sessions', [
            'customer_id' => $customer ? (int) $customer['id'] : null,
            'router_id' => $router ? (int) $router['id'] : null,
            'target_ip' => $ip,
            'target_port' => $port,
            'scheme' => $scheme,
            'ont_vendor' => $detectedVendor,
            'ont_model' => (string) ($customer['ont_name'] ?? ''),
            'access_mode' => 'probe',
            'reachable' => $tcpOpen ? 1 : 0,
            'latency_ms' => $latencyMs,
            'http_status' => $httpStatus,
            'detected_title' => $title,
            'tunnel_status' => 'none',
            'notes' => $tcpOpen ? "TCP {$port} terbuka ({$latencyMs} ms)" : ($errstr ?: 'Tidak terjangkau langsung dari server PHP'),
            'actor_id' => (int) $actor['id'],
            'actor_name' => (string) $actor['full_name'],
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->auth->audit(
            (int) $actor['id'],
            (string) $actor['full_name'],
            'REMOTE_ONT_PROBE',
            "Probe ONT {$scheme}://{$ip}:{$port} (" . ($tcpOpen ? "OPEN {$latencyMs}ms" : 'UNREACHABLE') . ')',
            'ont_remote',
            $sessionId
        );

        return [
            'session_id' => $sessionId,
            'ip' => $ip,
            'port' => $port,
            'scheme' => $scheme,
            'direct_url' => "{$scheme}://{$ip}" . (($port === 80 && $scheme === 'http') || ($port === 443 && $scheme === 'https') ? '' : ":{$port}") . '/',
            'reachable' => $tcpOpen,
            'latency_ms' => $latencyMs,
            'socket_error' => $tcpOpen ? '' : ($errstr !== '' ? "{$errstr} ({$errno})" : 'Connection timed out / refused'),
            'http_status' => $httpStatus,
            'http_error' => $httpSnippetError,
            'server_header' => $serverHeader,
            'detected_title' => $title,
            'detected_vendor' => $detectedVendor,
            'default_creds_hint' => $this->vendorDefaultHint($detectedVendor),
            'port_scan' => $portResults,
            'customer' => $customer,
            'router' => $router,
            'routeros_nat_cli' => $natCli,
            'suggested_tunnel_port' => $suggestedPort,
            'router_host' => $routerHost,
        ];
    }

    public function pingFromRouter(array $in, array $actor, ?int $popScope = null): array
    {
        $ip = self::validateTargetIp((string) ($in['ip'] ?? ''));
        $customerId = !empty($in['customer_id']) ? (int) $in['customer_id'] : null;
        $customer = $customerId ? $this->loadCustomer($customerId, $popScope) : $this->findCustomerByIp($ip, $popScope);
        if ($customerId && !$customer) {
            throw new \RuntimeException('Data pelanggan tidak ditemukan atau di luar akses POP Anda.');
        }
        $router = $this->resolveRouter(!empty($in['router_id']) ? (int) $in['router_id'] : (int) ($customer['router_id'] ?? 0), $popScope);
        if (!$router) {
            throw new \RuntimeException('Router MikroTik belum dipilih atau tidak ditemukan.');
        }

        $ping = $this->mikrotik->pingFromRouter($router, $ip, (int) ($in['count'] ?? 4));

        $this->db->insert('ont_remote_sessions', [
            'customer_id' => $customer ? (int) $customer['id'] : null,
            'router_id' => (int) $router['id'],
            'target_ip' => $ip,
            'target_port' => 0,
            'scheme' => 'icmp',
            'ont_vendor' => $this->guessVendorFromModel((string) ($customer['ont_name'] ?? '')),
            'ont_model' => (string) ($customer['ont_name'] ?? ''),
            'access_mode' => 'ping',
            'reachable' => !empty($ping['ok']) ? 1 : 0,
            'latency_ms' => (float) ($ping['avg_ms'] ?? 0),
            'tunnel_status' => 'none',
            'notes' => (string) ($ping['message'] ?? ''),
            'actor_id' => (int) $actor['id'],
            'actor_name' => (string) $actor['full_name'],
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return array_merge($ping, ['ip' => $ip, 'router_id' => (int) $router['id']]);
    }

    public function createNatTunnel(array $in, array $actor, ?int $popScope = null): array
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician']);
        $ip = self::validateTargetIp((string) ($in['ip'] ?? ''));
        $targetPort = self::validatePort((int) ($in['port'] ?? 80));
        $scheme = self::validateScheme((string) ($in['scheme'] ?? ($targetPort === 443 || $targetPort === 8443 ? 'https' : 'http')));
        $customerId = !empty($in['customer_id']) ? (int) $in['customer_id'] : null;
        $customer = $customerId ? $this->loadCustomer($customerId, $popScope) : $this->findCustomerByIp($ip, $popScope);
        if ($customerId && !$customer) {
            throw new \RuntimeException('Data pelanggan tidak ditemukan atau di luar akses POP Anda.');
        }
        $router = $this->resolveRouter(!empty($in['router_id']) ? (int) $in['router_id'] : (int) ($customer['router_id'] ?? 0), $popScope);
        if (!$router) {
            throw new \RuntimeException('Router MikroTik untuk tunnel NAT tidak ditemukan.');
        }

        $publicPort = !empty($in['public_port']) ? (int) $in['public_port'] : $this->pickAvailableTunnelPort((int) $router['id']);
        if ($publicPort < 1024 || $publicPort > 65535) {
            throw new \InvalidArgumentException('Port publik tunnel harus antara 1024 sampai 65535.');
        }

        $dup = $this->db->queryOne(
            "SELECT id FROM ont_remote_sessions WHERE tunnel_status = 'active' AND tunnel_router_id = :rid AND tunnel_public_port = :p",
            [':rid' => (int) $router['id'], ':p' => $publicPort]
        );
        if ($dup) {
            throw new \InvalidArgumentException("Port publik {$publicPort} pada {$router['name']} sedang dipakai tunnel lain.");
        }

        $comment = 'VIZBILL-ONT-' . substr(str_replace('.', '-', $ip) . '-' . $publicPort . '-' . date('His'), 0, 48);
        $natRes = $this->mikrotik->createOntNatTunnel($router, $ip, $targetPort, $publicPort, $comment);
        if (empty($natRes['ok'])) {
            throw new \RuntimeException((string) ($natRes['message'] ?? 'Gagal membuat tunnel DST-NAT.'));
        }

        $sessionId = $this->db->insert('ont_remote_sessions', [
            'customer_id' => $customer ? (int) $customer['id'] : null,
            'router_id' => (int) $router['id'],
            'target_ip' => $ip,
            'target_port' => $targetPort,
            'scheme' => $scheme,
            'ont_vendor' => $this->guessVendorFromModel((string) ($customer['ont_name'] ?? '')),
            'ont_model' => (string) ($customer['ont_name'] ?? ''),
            'access_mode' => 'nat_tunnel',
            'reachable' => 1,
            'tunnel_router_id' => (int) $router['id'],
            'tunnel_public_port' => $publicPort,
            'tunnel_status' => 'active',
            'tunnel_rule_comment' => $comment,
            'notes' => (string) $natRes['message'],
            'actor_id' => (int) $actor['id'],
            'actor_name' => (string) $actor['full_name'],
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->auth->audit(
            (int) $actor['id'],
            (string) $actor['full_name'],
            'REMOTE_ONT_TUNNEL_CREATE',
            "Buat tunnel DST-NAT {$router['host']}:{$publicPort} -> {$ip}:{$targetPort} ({$comment})",
            'ont_remote',
            $sessionId
        );

        $publicHost = trim((string) ($router['public_ip'] ?? '')) ?: (string) $router['host'];
        return [
            'session_id' => $sessionId,
            'tunnel_url' => "{$scheme}://{$publicHost}:{$publicPort}/",
            'public_port' => $publicPort,
            'router_name' => $router['name'],
            'router_host' => $router['host'],
            'router_public_ip' => $router['public_ip'] ?? '',
            'connection_type' => $router['connection_type'] ?? 'public_ip',
            'mode' => $natRes['mode'] ?? 'simulator',
            'comment' => $comment,
            'cli' => $natRes['cli'] ?? '',
            'message' => $natRes['message'] ?? 'Tunnel DST-NAT dibuat.',
        ];
    }

    public function closeNatTunnel(int $sessionId, array $actor, ?int $popScope = null): array
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician']);
        $row = $this->db->queryOne(
            "SELECT s.*, COALESCE(c.pop_id, r.pop_id, 1) AS effective_pop_id
             FROM ont_remote_sessions s
             LEFT JOIN customers c ON c.id = s.customer_id
             LEFT JOIN routers r ON r.id = COALESCE(s.tunnel_router_id, s.router_id)
             WHERE s.id = :id",
            [':id' => $sessionId]
        );
        if (!$row || ($popScope && (int) ($row['effective_pop_id'] ?? 1) !== $popScope)) {
            throw new \RuntimeException('Data sesi tunnel ONT tidak ditemukan atau di luar akses POP Anda.');
        }

        $rid = (int) ($row['tunnel_router_id'] ?: $row['router_id'] ?: 0);
        $router = $rid > 0 ? $this->resolveRouter($rid, $popScope) : null;
        $rmRes = ['ok' => true, 'message' => 'Tunnel ditutup.'];
        if ($router && !empty($row['tunnel_rule_comment'])) {
            $rmRes = $this->mikrotik->removeOntNatTunnel($router, (string) $row['tunnel_rule_comment']);
        }

        $this->db->update('ont_remote_sessions', [
            'tunnel_status' => 'closed',
            'closed_at' => date('Y-m-d H:i:s'),
        ], 'id = :id', [':id' => $sessionId]);

        $this->auth->audit(
            (int) $actor['id'],
            (string) $actor['full_name'],
            'REMOTE_ONT_TUNNEL_CLOSE',
            "Tutup tunnel DST-NAT #{$sessionId} ({$row['tunnel_rule_comment']})",
            'ont_remote',
            $sessionId
        );

        return ['session_id' => $sessionId, 'message' => $rmRes['message'] ?? 'Tunnel ditutup & dibersihkan.'];
    }

    public function saveCustomerTarget(array $in, array $actor, ?int $popScope = null): array
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician']);
        $customerId = (int) ($in['customer_id'] ?? 0);
        if ($customerId <= 0) {
            throw new \InvalidArgumentException('Pelanggan wajib dipilih untuk menyimpan target IP/Port ONT.');
        }
        $cust = $this->loadCustomer($customerId, $popScope);
        if (!$cust) {
            throw new \RuntimeException('Data pelanggan tidak ditemukan atau di luar akses POP Anda.');
        }

        $rawIp = trim((string) ($in['ont_mgmt_ip'] ?? ''));
        $ip = $rawIp !== '' ? self::validateTargetIp($rawIp) : '';
        $port = self::validatePort((int) ($in['ont_mgmt_port'] ?? 80));
        $scheme = self::validateScheme((string) ($in['ont_mgmt_scheme'] ?? ($port === 443 || $port === 8443 ? 'https' : 'http')));

        $this->db->update('customers', [
            'ont_mgmt_ip' => $ip,
            'ont_mgmt_port' => $port,
            'ont_mgmt_scheme' => $scheme,
        ], 'id = :id', [':id' => $customerId]);

        $this->auth->audit(
            (int) $actor['id'],
            (string) $actor['full_name'],
            'REMOTE_ONT_TARGET_SAVE',
            "Simpan target Remote ONT {$cust['full_name']}: {$scheme}://" . ($ip !== '' ? $ip : 'Dynamic/Auto') . ":{$port}",
            'customer',
            $customerId
        );

        return [
            'customer_id' => $customerId,
            'ont_mgmt_ip' => $ip,
            'ont_mgmt_port' => $port,
            'ont_mgmt_scheme' => $scheme,
            'message' => "Konfigurasi Remote ONT untuk {$cust['full_name']} tersimpan ({$scheme}, port {$port}).",
        ];
    }

    public function issueProxySession(array $in, array $actor, ?int $popScope = null): array
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin', 'noc', 'technician']);
        $ip = self::validateTargetIp((string) ($in['ip'] ?? ''));
        $port = self::validatePort((int) ($in['port'] ?? 80));
        $scheme = self::validateScheme((string) ($in['scheme'] ?? ($port === 443 || $port === 8443 ? 'https' : 'http')));
        $customerId = !empty($in['customer_id']) ? (int) $in['customer_id'] : null;
        $customer = $customerId ? $this->loadCustomer($customerId, $popScope) : $this->findCustomerByIp($ip, $popScope);
        if ($customerId && !$customer) {
            throw new \RuntimeException('Data pelanggan tidak ditemukan atau di luar akses POP Anda.');
        }

        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @session_start();
        }
        if (!isset($_SESSION['ont_proxy_tokens']) || !is_array($_SESSION['ont_proxy_tokens'])) {
            $_SESSION['ont_proxy_tokens'] = [];
        }

        // Purge expired tokens & keep map bounded
        $now = time();
        foreach ($_SESSION['ont_proxy_tokens'] as $tk => $meta) {
            if (($meta['expires_at'] ?? 0) < $now) {
                unset($_SESSION['ont_proxy_tokens'][$tk]);
            }
        }
        if (count($_SESSION['ont_proxy_tokens']) > 25) {
            $_SESSION['ont_proxy_tokens'] = array_slice($_SESSION['ont_proxy_tokens'], -20, null, true);
        }

        $token = bin2hex(random_bytes(20));
        $_SESSION['ont_proxy_tokens'][$token] = [
            'ip' => $ip,
            'port' => $port,
            'scheme' => $scheme,
            'customer_id' => $customer ? (int) $customer['id'] : null,
            'customer_name' => $customer ? (string) $customer['full_name'] : '',
            'actor_id' => (int) $actor['id'],
            'cookies' => [],
            'expires_at' => $now + 1800,
        ];

        $this->db->insert('ont_remote_sessions', [
            'customer_id' => $customer ? (int) $customer['id'] : null,
            'router_id' => $customer && !empty($customer['router_id']) ? (int) $customer['router_id'] : null,
            'target_ip' => $ip,
            'target_port' => $port,
            'scheme' => $scheme,
            'ont_vendor' => $this->guessVendorFromModel((string) ($customer['ont_name'] ?? '')),
            'ont_model' => (string) ($customer['ont_name'] ?? ''),
            'access_mode' => 'proxy',
            'reachable' => 1,
            'tunnel_status' => 'none',
            'notes' => "Sesi WebUI Proxy dimulai ({$scheme}://{$ip}:{$port})",
            'actor_id' => (int) $actor['id'],
            'actor_name' => (string) $actor['full_name'],
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->auth->audit(
            (int) $actor['id'],
            (string) $actor['full_name'],
            'REMOTE_ONT_PROXY_START',
            "Buka WebUI Proxy ke {$scheme}://{$ip}:{$port}",
            'ont_remote',
            $customer ? (int) $customer['id'] : null
        );

        return [
            'token' => $token,
            'proxy_url' => "ont_proxy.php?token={$token}&p=" . rawurlencode('/'),
            'ip' => $ip,
            'port' => $port,
            'scheme' => $scheme,
            'expires_in' => 1800,
        ];
    }

    /**
     * Safe HTTP/HTTPS fetcher locked strictly to validated IP + port + path (no redirect SSRF).
     */
    public function fetchProxyHttp(
        array $target,
        string $path = '/',
        string $method = 'GET',
        ?string $rawBody = null,
        string $contentType = '',
        array &$cookieJar = [],
        int $timeoutSec = 6
    ): array {
        $ip = self::validateTargetIp((string) ($target['ip'] ?? ''));
        $port = self::validatePort((int) ($target['port'] ?? 80));
        $scheme = self::validateScheme((string) ($target['scheme'] ?? 'http'));

        $cleanPath = '/' . ltrim($path, '/');
        // Prevent CRLF or host smuggling
        $cleanPath = str_replace(["\r", "\n"], '', $cleanPath);
        $url = "{$scheme}://{$ip}:{$port}{$cleanPath}";
        $method = strtoupper($method);
        if (!in_array($method, ['GET', 'POST', 'PUT', 'DELETE', 'HEAD'], true)) {
            $method = 'GET';
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $reqHeaders = [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'User-Agent: VizBill-RemoteONT/1.0',
            ];
            if ($contentType !== '') {
                $reqHeaders[] = 'Content-Type: ' . str_replace(["\r", "\n"], '', $contentType);
            }
            if (!empty($cookieJar)) {
                $pairs = [];
                foreach ($cookieJar as $ck => $cv) {
                    $pairs[] = "{$ck}={$cv}";
                }
                $reqHeaders[] = 'Cookie: ' . implode('; ', $pairs);
            }

            $respHeaders = [];
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $reqHeaders,
                CURLOPT_CONNECTTIMEOUT => min(4, $timeoutSec),
                CURLOPT_TIMEOUT => $timeoutSec,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_HEADERFUNCTION => static function ($curl, $headerLine) use (&$respHeaders, &$cookieJar): int {
                    $len = strlen($headerLine);
                    $parts = explode(':', $headerLine, 2);
                    if (count($parts) === 2) {
                        $hName = strtolower(trim($parts[0]));
                        $hVal = trim($parts[1]);
                        if ($hName === 'set-cookie') {
                            $seg = explode(';', $hVal, 2)[0];
                            $kv = explode('=', $seg, 2);
                            if (count($kv) === 2) {
                                $cookieJar[trim($kv[0])] = trim($kv[1]);
                            }
                        } else {
                            $respHeaders[$hName] = $hVal;
                        }
                    }
                    return $len;
                },
            ]);
            if ($rawBody !== null && $rawBody !== '' && in_array($method, ['POST', 'PUT', 'DELETE'], true)) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
            }

            $body = curl_exec($ch);
            $err = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($body === false) {
                return ['ok' => false, 'status' => 0, 'headers' => $respHeaders, 'body' => '', 'error' => $err ?: 'Gagal terhubung ke ONT'];
            }
            return ['ok' => true, 'status' => $status, 'headers' => $respHeaders, 'body' => (string) $body, 'error' => ''];
        }

        // Stream fallback if curl extension is unavailable
        $hdrLines = [
            'User-Agent: VizBill-RemoteONT/1.0',
            'Connection: close',
        ];
        if ($contentType !== '') {
            $hdrLines[] = 'Content-Type: ' . str_replace(["\r", "\n"], '', $contentType);
        }
        $ctxOpts = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $hdrLines),
                'timeout' => $timeoutSec,
                'ignore_errors' => true,
                'follow_location' => 0,
                'content' => ($rawBody !== null && in_array($method, ['POST', 'PUT', 'DELETE'], true)) ? $rawBody : '',
            ],
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ],
        ];
        $ctx = stream_context_create($ctxOpts);
        $body = @file_get_contents($url, false, $ctx);
        $respHeaders = [];
        $status = 0;
        if (!empty($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $line) {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/i', $line, $m)) {
                    $status = (int) $m[1];
                } elseif (str_contains($line, ':')) {
                    [$hn, $hv] = explode(':', $line, 2);
                    $respHeaders[strtolower(trim($hn))] = trim($hv);
                }
            }
        }
        if ($body === false) {
            return ['ok' => false, 'status' => $status, 'headers' => $respHeaders, 'body' => '', 'error' => 'Timeout atau koneksi ditolak oleh ONT'];
        }
        return ['ok' => true, 'status' => $status, 'headers' => $respHeaders, 'body' => (string) $body, 'error' => ''];
    }

    private function loadCustomer(int $id, ?int $popScope = null): ?array
    {
        $c = $this->db->queryOne(
            "SELECT c.id, c.customer_code, c.full_name, c.phone, c.service_type, c.pppoe_username,
                    c.static_ip, c.ont_mgmt_ip, c.ont_mgmt_port, c.ont_mgmt_scheme,
                    c.ont_name, c.ont_serial, c.mac_address, c.rx_power_dbm, c.status, c.is_online,
                    c.router_id, c.pop_id, p.name AS package_name, r.name AS router_name, r.host AS router_host, r.mode AS router_mode,
                    o.code AS odp_code, c.odp_port
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id
             LEFT JOIN routers r ON r.id = c.router_id
             LEFT JOIN odp_nodes o ON o.id = c.odp_id
             WHERE c.id = :id" . ($popScope ? ' AND COALESCE(c.pop_id, r.pop_id, 1) = CAST(:pid AS SIGNED)' : ''),
            array_merge([':id' => $id], $popScope ? [':pid' => $popScope] : [])
        );
        if (!$c) {
            return null;
        }
        $acct = $this->db->queryOne(
            "SELECT framedipaddress FROM radacct WHERE LOWER(username) = LOWER(:u) AND framedipaddress IS NOT NULL AND framedipaddress != '' ORDER BY (acctstoptime IS NULL) DESC, radacctid DESC LIMIT 1",
            [':u' => (string) ($c['pppoe_username'] ?? '')]
        );
        $radIp = (string) ($acct['framedipaddress'] ?? '');
        $c['radacct_ip'] = $radIp;
        $c['resolved_ip'] = trim((string) ($c['ont_mgmt_ip'] ?? '')) ?: ($radIp !== '' ? $radIp : trim((string) ($c['static_ip'] ?? '')));
        return $c;
    }

    private function findCustomerByIp(string $ip, ?int $popScope = null): ?array
    {
        $row = $this->db->queryOne(
            "SELECT id FROM customers WHERE (ont_mgmt_ip = :ip1 OR static_ip = :ip2) AND status != 'terminated'"
            . ($popScope ? ' AND pop_id = :pid' : '')
            . ' ORDER BY is_online DESC, id DESC LIMIT 1',
            array_merge([':ip1' => $ip, ':ip2' => $ip], $popScope ? [':pid' => $popScope] : [])
        );
        if ($row) {
            return $this->loadCustomer((int) $row['id']);
        }
        $acct = $this->db->queryOne(
            "SELECT username FROM radacct WHERE framedipaddress = :ip ORDER BY (acctstoptime IS NULL) DESC, radacctid DESC LIMIT 1",
            [':ip' => $ip]
        );
        if ($acct && !empty($acct['username'])) {
            $cust = $this->db->queryOne(
                "SELECT id FROM customers WHERE LOWER(pppoe_username) = LOWER(:u) AND status != 'terminated'"
                . ($popScope ? ' AND pop_id = :pid' : '')
                . ' LIMIT 1',
                array_merge([':u' => (string) $acct['username']], $popScope ? [':pid' => $popScope] : [])
            );
            if ($cust) {
                return $this->loadCustomer((int) $cust['id']);
            }
        }
        return null;
    }

    private function resolveRouter(int $routerId, ?int $popScope = null): ?array
    {
        if ($routerId > 0) {
            $r = $this->db->queryOne(
                'SELECT * FROM routers WHERE id = :id' . ($popScope ? ' AND pop_id = :pid' : ''),
                array_merge([':id' => $routerId], $popScope ? [':pid' => $popScope] : [])
            );
            if ($r) {
                return $r;
            }
        }
        return $this->db->queryOne(
            'SELECT * FROM routers' . ($popScope ? ' WHERE pop_id = :pid' : '') . ' ORDER BY id ASC LIMIT 1',
            $popScope ? [':pid' => $popScope] : []
        );
    }

    private function pickAvailableTunnelPort(?int $routerId = null): int
    {
        $sql = "SELECT tunnel_public_port FROM ont_remote_sessions WHERE tunnel_status = 'active' AND tunnel_public_port IS NOT NULL";
        $params = [];
        if ($routerId !== null && $routerId > 0) {
            $sql .= ' AND tunnel_router_id = :rid';
            $params[':rid'] = $routerId;
        }
        $used = $this->db->query($sql, $params);
        $usedSet = [];
        foreach ($used as $u) {
            $usedSet[(int) $u['tunnel_public_port']] = true;
        }
        for ($p = 18080; $p <= 18999; $p++) {
            if (!isset($usedSet[$p])) {
                return $p;
            }
        }
        return rand(19000, 19999);
    }

    private function portLabel(int $port): string
    {
        return match ($port) {
            80 => 'HTTP WebUI',
            443 => 'HTTPS WebUI',
            8080 => 'Alt HTTP',
            8443 => 'Alt HTTPS',
            7547 => 'TR-069 / CWMP',
            default => "TCP {$port}",
        };
    }

    private function guessVendorFromModel(string $model): string
    {
        $m = strtolower($model);
        if ($m === '') return 'Generic ONT';
        if (str_contains($m, 'zte') || str_contains($m, 'f609') || str_contains($m, 'f670') || str_contains($m, 'f663')) return 'ZTE';
        if (str_contains($m, 'huawei') || str_contains($m, 'hg8') || str_contains($m, 'eg8')) return 'Huawei';
        if (str_contains($m, 'fiberhome') || str_contains($m, 'hg6')) return 'FiberHome';
        if (str_contains($m, 'tp-link') || str_contains($m, 'tplink') || str_contains($m, 'xx230')) return 'TP-Link';
        if (str_contains($m, 'mikrotik') || str_contains($m, 'hap')) return 'MikroTik';
        if (str_contains($m, 'ruijie') || str_contains($m, 'reyee')) return 'Ruijie';
        return 'Generic ONT';
    }

    private function detectVendorFromFingerprint(string $title, string $server, string $body): string
    {
        $hay = strtolower($title . ' ' . $server . ' ' . substr($body, 0, 4096));
        if (str_contains($hay, 'zte') || str_contains($hay, 'f609') || str_contains($hay, 'f670')) return 'ZTE';
        if (str_contains($hay, 'huawei') || str_contains($hay, 'echolife') || str_contains($hay, 'optixstar')) return 'Huawei';
        if (str_contains($hay, 'fiberhome') || str_contains($hay, 'an5506') || str_contains($hay, 'hg6145')) return 'FiberHome';
        if (str_contains($hay, 'tp-link') || str_contains($hay, 'aginet') || str_contains($hay, 'xx230')) return 'TP-Link';
        if (str_contains($hay, 'routeros') || str_contains($hay, 'mikrotik') || str_contains($hay, 'webfig')) return 'MikroTik';
        if (str_contains($hay, 'ruijie') || str_contains($hay, 'reyee')) return 'Ruijie';
        return '';
    }

    private function vendorDefaultHint(string $vendor): string
    {
        return match ($vendor) {
            'ZTE' => 'Default ZTE umum: user/user atau admin/Telkomdso123 (cek stiker ONT)',
            'Huawei' => 'Default Huawei umum: telecomadmin / admintelecom atau root / adminHW',
            'FiberHome' => 'Default FiberHome umum: admin / admin atau user / user1234',
            'TP-Link' => 'Default TP-Link/Aginet: admin / admin atau user custom saat PSB',
            'MikroTik' => 'WebFig RouterOS: login menggunakan akun admin MikroTik',
            default => 'Gunakan kredensial remote WAN admin ONT / cek stiker perangkat',
        };
    }
}
