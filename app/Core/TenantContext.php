<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Multi-Tenant / SaaS Subdomain & Database Context Resolver.
 * - Keeps default single-tenant mode working seamlessly on localhost/root domain.
 * - Resolves tenant slug from wildcard subdomain (e.g. isp1.domain.com, isp1.localhost)
 *   or explicit ?tenant=<slug> / VIZBILL_TENANT cookie for easy local preview & testing.
 */
class TenantContext
{
    private static ?array $resolved = null;
    private static ?Database $landlordDb = null;
    private static bool $previewMode = false;
    private const LANDLORD_SCHEMA_VERSION = '2027_01_02_007_saas_registrations_ensure';
    /** @var array<string, bool> */
    private static array $landlordReady = [];

    private const RESERVED_SUBDOMAINS = [
        'www', 'app', 'panel', 'admin', 'owner', 'landlord', 'saas', 'billing', 'api', 'mail', 'localhost',
    ];

    public const UNIFIED_SAAS_FEATURES = [
        'Full Fitur Billing ISP, CRM FTTH, OLT/ODP & Auto-Isolir MikroTik',
        'EXRadius (VPN & IP Public) + Auto-Mirror Failover Router',
        'Hotspot Portal, POS Voucher, Reseller Kasbon & Konsinyasi',
        'Payment Gateway (QRIS/VA), WhatsApp Reminder & Buku Kas Global',
        'Payroll Teknisi, Laporan PPN/BHP/USO & AI Insights',
    ];

    public static function resolve(?array $baseConfig = null): array
    {
        if (self::$resolved !== null) {
            return self::$resolved;
        }

        $cfg = $baseConfig ?? require __DIR__ . '/../../config/config.php';
        $baseDb = $cfg['db'];

        $slug = self::detectSlug();
        $landlord = self::landlordDb($baseDb);
        self::ensureLandlordSchema($landlord);

        if ($slug === '' || $slug === 'default') {
            self::$resolved = [
                'slug' => 'default',
                'is_landlord' => true,
                'tenant' => null,
                'suspended' => false,
                'suspend_reason' => '',
                'session_name' => 'NEXABILL_SESSID',
                'db_config' => $baseDb,
            ];
            return self::$resolved;
        }

        $tenant = $landlord->queryOne(
            'SELECT t.*, p.code AS plan_code, p.name AS plan_name, p.price_monthly, p.price_yearly,
                    p.max_customers, p.max_pppoe, p.max_hotspot, p.max_vouchers, p.max_routers, p.max_users,
                    p.max_storage_accounts, p.max_online_users
             FROM saas_tenants t
             LEFT JOIN saas_plans p ON p.id = t.plan_id
             WHERE LOWER(t.slug) = LOWER(:s)
             LIMIT 1',
            [':s' => $slug]
        );
        if ($tenant) {
            $tenant = self::applyEffectiveLimits($tenant);
        }

        if (!$tenant) {
            // Unknown slug -> safely fall back to default host unless running CLI test
            self::$resolved = [
                'slug' => 'default',
                'is_landlord' => true,
                'tenant' => null,
                'unknown_slug' => $slug,
                'suspended' => false,
                'suspend_reason' => '',
                'session_name' => 'NEXABILL_SESSID',
                'db_config' => $baseDb,
            ];
            return self::$resolved;
        }

        $tenantDb = self::buildTenantDbConfig($baseDb, (string) $tenant['slug'], $tenant);
        $status = (string) ($tenant['status'] ?? 'active');
        $expiresAt = substr((string) ($tenant['expires_at'] ?? ''), 0, 10);
        $today = date('Y-m-d');
        $graceDays = 0;
        try {
            $bcRow = $landlord->queryOne("SELECT setting_value FROM saas_settings WHERE setting_key = 'billing_cycle_config'");
            if ($bcRow && !empty($bcRow['setting_value'])) {
                $bcCfg = json_decode((string) $bcRow['setting_value'], true);
                if (is_array($bcCfg)) {
                    $graceDays = max(0, min(30, (int) ($bcCfg['grace_period_days'] ?? 0)));
                }
            }
        } catch (\Throwable $e) {
            $graceDays = 0;
        }
        $effectiveDeadline = ($expiresAt !== '' && $graceDays > 0 && $status === 'active')
            ? date('Y-m-d', strtotime($expiresAt . " +{$graceDays} days"))
            : $expiresAt;
        $isExpired = ($effectiveDeadline !== '' && $effectiveDeadline < $today);
        $suspended = in_array($status, ['suspended', 'expired'], true) || $isExpired;
        $reason = '';
        if ($status === 'suspended') {
            $reason = "Layanan billing ISP {$tenant['company_name']} sedang ditangguhkan sementara oleh Pengelola SaaS.";
        } elseif ($status === 'expired' || $isExpired) {
            $reason = "Masa aktif sewa billing ({$tenant['plan_name']}) berakhir pada {$expiresAt}. Silakan lakukan perpanjangan tagihan.";
        }

        self::$resolved = [
            'slug' => (string) $tenant['slug'],
            'is_landlord' => false,
            'tenant' => $tenant,
            'suspended' => $suspended,
            'suspend_reason' => $reason,
            'session_name' => 'NEXABILL_SESS_' . strtoupper(preg_replace('/[^a-zA-Z0-9]/', '_', (string) $tenant['slug'])),
            'db_config' => $tenantDb,
        ];
        return self::$resolved;
    }

    public static function current(): array
    {
        return self::$resolved ?? self::resolve();
    }

    public static function isPreviewMode(): bool
    {
        self::current();
        return self::$previewMode;
    }

    public static function isSubdomainHost(): bool
    {
        if (PHP_SAPI === 'cli') {
            return false;
        }
        $rawHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $host = preg_replace('/:\d+$/', '', $rawHost);
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }
        $parts = explode('.', $host);
        if ((count($parts) === 2 && $parts[1] === 'localhost') || count($parts) >= 3) {
            $sub = self::cleanSlug($parts[0]);
            return $sub !== '' && !in_array($sub, self::RESERVED_SUBDOMAINS, true);
        }
        return false;
    }

    private static function cookieOptions(int $expires = 0): array
    {
        $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || ((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        return [
            'expires' => $expires,
            'path' => '/',
            'samesite' => 'Lax',
            'httponly' => true,
            'secure' => $isHttps,
        ];
    }

    public static function clearPreviewCookie(): bool
    {
        $hadCookie = !empty($_COOKIE['VIZBILL_TENANT']) || self::$previewMode;
        if (!self::isSubdomainHost()) {
            if (!headers_sent()) {
                setcookie('VIZBILL_TENANT', '', self::cookieOptions(time() - 3600));
            }
            unset($_COOKIE['VIZBILL_TENANT']);
            self::$previewMode = false;
            return $hadCookie;
        }
        return false;
    }

    public static function reset(): void
    {
        self::$resolved = null;
        self::$previewMode = false;
    }

    public static function sessionName(): string
    {
        $ctx = self::current();
        return (string) ($ctx['session_name'] ?? 'NEXABILL_SESSID');
    }

    public static function enforceSuspendedPortalGate(array $brand = [], string $portalTitle = 'Portal Layanan', bool $isJson = false): void
    {
        $ctx = self::current();
        if (empty($ctx['suspended'])) {
            return;
        }
        $reason = trim((string) ($ctx['suspend_reason'] ?? ''))
            ?: 'Layanan billing & portal penyewa ini sementara ditangguhkan karena masa aktif berakhir.';
        if ($isJson) {
            Response::json([
                'success' => false,
                'ok' => false,
                'tenant_suspended' => true,
                'message' => $reason,
            ], 402);
        }
        http_response_code(402);
        $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $ispName = $h((string) ($brand['isp_name'] ?? ($ctx['tenant']['company_name'] ?? 'EXRadius')));
        $safeTitle = $h($portalTitle);
        $safeReason = $h($reason);
        $slug = $h((string) ($ctx['slug'] ?? 'tenant'));
        echo <<<HTML
<!DOCTYPE html>
<html lang="id" data-theme="light">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>{$safeTitle} — Layanan Terkunci ({$ispName})</title>
  <link rel="stylesheet" href="assets/css/nexabill.css?v=12.15">
</head>
<body style="min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background:var(--bg-app);color:var(--text-primary);margin:0;">
  <div style="max-width:520px;width:100%;padding:28px;border-radius:18px;background:var(--bg-card);border:1px solid rgba(244,63,94,0.35);box-shadow:0 20px 50px rgba(15,23,42,0.12);text-align:center;">
    <div style="display:inline-flex;align-items:center;gap:6px;padding:5px 12px;border-radius:99px;background:rgba(244,63,94,0.12);color:#e11d48;font-size:11.5px;font-weight:800;margin-bottom:14px;">🔒 AKSES PORTAL DITANGGUHKAN (HTTP 402)</div>
    <h2 style="margin:0 0 8px;font-size:20px;font-weight:800;">{$safeTitle} — {$ispName}</h2>
    <p style="margin:0 0 18px;font-size:13.5px;line-height:1.6;color:var(--text-secondary);">{$safeReason}</p>
    <div style="padding:12px 14px;border-radius:12px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12px;color:var(--text-muted);margin-bottom:18px;">
      Workspace: <b class="mono">{$slug}</b> • Akses akan otomatis pulih begitu Admin ISP menyelesaikan pembayaran perpanjangan sewa.
    </div>
    <a href="index.php" class="btn btn-primary" style="display:inline-block;padding:10px 20px;text-decoration:none;font-weight:700;">🔑 Masuk Admin Panel untuk Perpanjang</a>
  </div>
</body>
</html>
HTML;
        exit;
    }

    public static function landlordDb(?array $baseDb = null): Database
    {
        if (self::$landlordDb !== null) {
            return self::$landlordDb;
        }
        $cfg = $baseDb ? ['db' => $baseDb] : (require __DIR__ . '/../../config/config.php');
        $db = $cfg['db'];
        $landlordCfg = $db;
        $landlordCfg['database'] = preg_replace('/[^a-zA-Z0-9_]/', '', (string) ($db['database'] ?? 'nexabill_isp')) . '_saas';
        $sqliteDir = dirname((string) ($db['sqlite_path'] ?? (__DIR__ . '/../../storage/database/nexabill.sqlite')));
        $landlordCfg['sqlite_path'] = $sqliteDir . DIRECTORY_SEPARATOR . 'saas_master.sqlite';
        self::$landlordDb = Database::createIsolatedConnection($landlordCfg, false);
        self::ensureLandlordSchema(self::$landlordDb);
        return self::$landlordDb;
    }

    public static function buildTenantDbConfig(array $baseDb, string $slug, array $tenantRow = []): array
    {
        $safe = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', $slug));
        $cfg = $baseDb;
        $cfg['database'] = !empty($tenantRow['db_name'])
            ? preg_replace('/[^a-zA-Z0-9_]/', '', (string) $tenantRow['db_name'])
            : ('nexabill_tenant_' . $safe);
        $baseDir = dirname(dirname((string) ($baseDb['sqlite_path'] ?? (__DIR__ . '/../../storage/database/nexabill.sqlite'))));
        $tenantsDir = $baseDir . DIRECTORY_SEPARATOR . 'tenants';
        $cfg['sqlite_path'] = !empty($tenantRow['sqlite_path'])
            ? (string) $tenantRow['sqlite_path']
            : ($tenantsDir . DIRECTORY_SEPARATOR . $safe . '.sqlite');
        return $cfg;
    }

    public static function applyEffectiveLimits(array $row): array
    {
        $hasCustom = false;
        foreach ([
            'max_routers' => 'custom_max_routers',
            'max_pppoe' => 'custom_max_pppoe',
            'max_vouchers' => 'custom_max_vouchers',
            'max_storage_accounts' => 'custom_max_storage_accounts',
            'max_online_users' => 'custom_max_online_users',
        ] as $planCol => $custCol) {
            $raw = $row[$custCol] ?? null;
            if ($raw !== null && $raw !== '') {
                $row[$planCol] = max(0, (int) $raw);
                $hasCustom = true;
            } else {
                $row[$planCol] = max(0, (int) ($row[$planCol] ?? 0));
            }
        }
        $row['has_custom_limits'] = $hasCustom;
        return $row;
    }

    public static function collectUsageCounts(Database $db): array
    {
        $cust = (int) ($db->queryOne("SELECT COUNT(*) AS c FROM customers WHERE status != 'terminated'")['c'] ?? 0);
        $ppp = (int) ($db->queryOne("SELECT COUNT(*) AS c FROM customers WHERE status != 'terminated' AND COALESCE(service_type, 'pppoe') != 'hotspot'")['c'] ?? 0);
        $hs = (int) ($db->queryOne("SELECT COUNT(*) AS c FROM customers WHERE status != 'terminated' AND service_type = 'hotspot'")['c'] ?? 0);
        $vch = (int) ($db->queryOne("SELECT COUNT(*) AS c FROM vouchers WHERE status IN ('unused', 'active')")['c'] ?? 0);
        $rtr = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM routers')['c'] ?? 0);
        $nas = 0;
        try {
            $nas = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM nas')['c'] ?? 0);
        } catch (\Throwable $e) {
            $nas = 0;
        }
        $online = 0;
        try {
            $online = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM radacct WHERE acctstoptime IS NULL')['c'] ?? 0);
        } catch (\Throwable $e) {
            $online = 0;
        }
        $usr = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM users WHERE is_active = 1')['c'] ?? 0);

        return [
            'customers' => $cust,
            'pppoe' => $ppp,
            'hotspot' => $hs,
            'vouchers' => $vch,
            'storage_accounts' => $cust + $vch,
            'online_users' => $online,
            'routers' => max($rtr, $nas),
            'routers_raw' => $rtr,
            'nas_raw' => $nas,
            'users' => $usr,
        ];
    }

    public static function checkQuota(Database $tenantDb, string $resource, int $addQty = 1): void
    {
        $ctx = self::current();
        if (!empty($ctx['is_landlord']) || empty($ctx['tenant'])) {
            return;
        }
        $t = self::applyEffectiveLimits($ctx['tenant']);
        $planName = (string) ($t['plan_name'] ?? 'SaaS');
        $qty = max(1, $addQty);

        if (in_array($resource, ['customers', 'pppoe', 'hotspot', 'vouchers'], true)) {
            $maxStorage = (int) ($t['max_storage_accounts'] ?? 0);
            if ($maxStorage > 0) {
                $curCust = (int) ($tenantDb->queryOne("SELECT COUNT(*) AS c FROM customers WHERE status != 'terminated'")['c'] ?? 0);
                $curVch = (int) ($tenantDb->queryOne("SELECT COUNT(*) AS c FROM vouchers WHERE status IN ('unused', 'active')")['c'] ?? 0);
                $curStorage = $curCust + $curVch;
                if (($curStorage + $qty) > $maxStorage) {
                    $sisa = max(0, $maxStorage - $curStorage);
                    throw new \RuntimeException(
                        "Kuota Storage Username Paket {$planName} tidak mencukupi ({$curStorage}/"
                        . number_format($maxStorage, 0, ',', '.') . ", sisa {$sisa}). "
                        . 'Hapus voucher expired / nonaktifkan akun lama atau upgrade paket sewa SaaS Anda.'
                    );
                }
            }
        }

        if (in_array($resource, ['customers', 'pppoe', 'hotspot'], true)) {
            $maxCust = (int) ($t['max_customers'] ?? 0);
            if ($maxCust > 0) {
                $curCust = (int) ($tenantDb->queryOne("SELECT COUNT(*) AS c FROM customers WHERE status != 'terminated'")['c'] ?? 0);
                if (($curCust + $qty) > $maxCust) {
                    throw new \RuntimeException("Kuota Total Pelanggan Paket {$planName} penuh ({$curCust}/{$maxCust}). Upgrade paket sewa SaaS Anda untuk menambah kapasitas.");
                }
            }
            if ($resource === 'pppoe') {
                $maxPpp = (int) ($t['max_pppoe'] ?? 0);
                if ($maxPpp > 0) {
                    $curPpp = (int) ($tenantDb->queryOne("SELECT COUNT(*) AS c FROM customers WHERE status != 'terminated' AND COALESCE(service_type, 'pppoe') != 'hotspot'")['c'] ?? 0);
                    if (($curPpp + $qty) > $maxPpp) {
                        throw new \RuntimeException("Kuota PPPoE / Dedicated Paket {$planName} penuh ({$curPpp}/{$maxPpp}). Upgrade paket sewa untuk menambah user PPPoE.");
                    }
                }
            } elseif ($resource === 'hotspot') {
                $maxHs = (int) ($t['max_hotspot'] ?? 0);
                if ($maxHs > 0) {
                    $curHs = (int) ($tenantDb->queryOne("SELECT COUNT(*) AS c FROM customers WHERE status != 'terminated' AND service_type = 'hotspot'")['c'] ?? 0);
                    if (($curHs + $qty) > $maxHs) {
                        throw new \RuntimeException("Kuota Member / Hotspot Paket {$planName} penuh ({$curHs}/{$maxHs}). Upgrade paket sewa untuk menambah Member WiFi.");
                    }
                }
            }
        } elseif ($resource === 'vouchers') {
            $maxVch = (int) ($t['max_vouchers'] ?? 0);
            if ($maxVch > 0) {
                $curVch = (int) ($tenantDb->queryOne("SELECT COUNT(*) AS c FROM vouchers WHERE status IN ('unused', 'active')")['c'] ?? 0);
                if (($curVch + $qty) > $maxVch) {
                    $sisa = max(0, $maxVch - $curVch);
                    throw new \RuntimeException("Kuota Voucher Paket {$planName} tidak cukup ({$curVch}/{$maxVch} stok/aktif, sisa {$sisa}). Hapus voucher expired atau upgrade paket sewa.");
                }
            }
        } elseif ($resource === 'routers') {
            $max = (int) ($t['max_routers'] ?? 0);
            if ($max > 0) {
                $rtrCnt = (int) ($tenantDb->queryOne('SELECT COUNT(*) AS c FROM routers')['c'] ?? 0);
                $nasCnt = 0;
                try {
                    $nasCnt = (int) ($tenantDb->queryOne('SELECT COUNT(*) AS c FROM nas')['c'] ?? 0);
                } catch (\Throwable $e) {
                    $nasCnt = 0;
                }
                $cur = max($rtrCnt, $nasCnt);
                if (($cur + $qty) > $max) {
                    throw new \RuntimeException("Kuota Router / NAS Paket {$planName} sudah penuh ({$cur}/{$max} Slot MIKROTIK(NAS)). Upgrade paket sewa untuk menambah Router/NAS.");
                }
            }
        } elseif ($resource === 'online') {
            $maxOnline = (int) ($t['max_online_users'] ?? 0);
            if ($maxOnline > 0) {
                $curOnline = (int) ($tenantDb->queryOne('SELECT COUNT(*) AS c FROM radacct WHERE acctstoptime IS NULL')['c'] ?? 0);
                if (($curOnline + $qty) > $maxOnline) {
                    throw new \RuntimeException("Batas User Online HS/PPP Paket {$planName} penuh ({$curOnline}/{$maxOnline} Online). Putuskan sesi tidak aktif atau upgrade paket sewa SaaS.");
                }
            }
        } elseif ($resource === 'users') {
            $max = (int) ($t['max_users'] ?? 0);
            if ($max > 0) {
                $cur = (int) ($tenantDb->queryOne('SELECT COUNT(*) AS c FROM users WHERE is_active = 1')['c'] ?? 0);
                if (($cur + $qty) > $max) {
                    throw new \RuntimeException("Kuota Staff/Admin Paket {$planName} sudah penuh ({$cur}/{$max}). Hubungi admin SaaS untuk upgrade paket.");
                }
            }
        }
    }

    private static function detectSlug(): string
    {
        if (PHP_SAPI === 'cli') {
            $envSlug = getenv('NEXABILL_TENANT');
            return $envSlug ? self::cleanSlug((string) $envSlug) : 'default';
        }

        // 1. Explicit ?tenant=slug or X-Tenant header (session-scoped preview switching on root domain / IP VPS)
        $paramSlug = trim((string) ($_GET['tenant'] ?? ($_SERVER['HTTP_X_TENANT'] ?? '')));
        if ($paramSlug !== '') {
            $clean = self::cleanSlug($paramSlug);
            if ($clean === 'default' || $clean === 'owner') {
                if (!headers_sent()) {
                    setcookie('VIZBILL_TENANT', '', self::cookieOptions(time() - 3600));
                }
                unset($_COOKIE['VIZBILL_TENANT']);
                self::$previewMode = false;
                return 'default';
            }
            if ($clean !== '') {
                if (!headers_sent()) {
                    setcookie('VIZBILL_TENANT', $clean, self::cookieOptions(0));
                }
                $_COOKIE['VIZBILL_TENANT'] = $clean;
                self::$previewMode = true;
                return $clean;
            }
        }

        // 2. HTTP Host subdomain (e.g. mitra1.domain.com or mitra1.localhost)
        $rawHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $host = preg_replace('/:\d+$/', '', $rawHost);
        if ($host !== '' && !filter_var($host, FILTER_VALIDATE_IP)) {
            $parts = explode('.', $host);
            if ((count($parts) === 2 && $parts[1] === 'localhost') || count($parts) >= 3) {
                $sub = self::cleanSlug($parts[0]);
                if ($sub !== '' && !in_array($sub, self::RESERVED_SUBDOMAINS, true)) {
                    self::$previewMode = false;
                    return $sub;
                }
            }
        }

        // 3. Preview session cookie from prior ?tenant= selection (auto-clears on browser restart / logout)
        if (!empty($_COOKIE['VIZBILL_TENANT'])) {
            $cookieSlug = self::cleanSlug((string) $_COOKIE['VIZBILL_TENANT']);
            if ($cookieSlug !== '' && $cookieSlug !== 'default') {
                self::$previewMode = true;
                return $cookieSlug;
            }
        }

        return 'default';
    }

    public static function cleanSlug(string $raw): string
    {
        $s = strtolower(trim($raw));
        $s = preg_replace('/[^a-z0-9_-]/', '', $s) ?? '';
        return substr($s, 0, 32);
    }

    public static function ensureLandlordSchema(Database $db): void
    {
        $ck = $db->cacheKey();
        if (!empty(self::$landlordReady[$ck])) {
            return;
        }
        try {
            $vRow = $db->queryOne("SELECT setting_value FROM saas_settings WHERE setting_key = 'landlord_schema_version'");
            if ($vRow && ($vRow['setting_value'] ?? '') === self::LANDLORD_SCHEMA_VERSION) {
                $db->queryOne('SELECT 1 FROM saas_registrations LIMIT 1');
                $db->queryOne('SELECT 1 FROM saas_finance_entries LIMIT 1');
                self::$landlordReady[$ck] = true;
                return;
            }
        } catch (\Throwable $e) {
            // Fresh or partially migrated landlord DB — run full idempotent schema sync below
        }

        $isMysql = $db->driver() === 'mysql';
        $pk = $isMysql ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $str = fn (int $n): string => $isMysql ? "VARCHAR({$n})" : 'TEXT';
        $txt = $isMysql ? 'TEXT' : 'TEXT';
        $int = $isMysql ? 'INT' : 'INTEGER';
        $dec = $isMysql ? 'DECIMAL(15,2)' : 'REAL';
        $dt = $isMysql ? 'DATETIME' : 'TEXT';
        $tiny = $isMysql ? 'TINYINT(1)' : 'INTEGER';
        $engine = $isMysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

        $db->execute("CREATE TABLE IF NOT EXISTS saas_plans (
            id {$pk},
            code {$str(40)} UNIQUE NOT NULL,
            name {$str(100)} NOT NULL,
            tagline {$str(180)} DEFAULT '',
            price_monthly {$dec} NOT NULL DEFAULT 0,
            price_yearly {$dec} NOT NULL DEFAULT 0,
            max_customers {$int} NOT NULL DEFAULT 250,
            max_routers {$int} NOT NULL DEFAULT 2,
            max_users {$int} NOT NULL DEFAULT 3,
            trial_days {$int} NOT NULL DEFAULT 7,
            badge_label {$str(40)} DEFAULT '',
            features_json {$txt},
            is_active {$tiny} NOT NULL DEFAULT 1,
            created_at {$dt}
        ){$engine}");

        $db->execute("CREATE TABLE IF NOT EXISTS saas_tenants (
            id {$pk},
            slug {$str(40)} UNIQUE NOT NULL,
            company_name {$str(140)} NOT NULL,
            owner_name {$str(120)} NOT NULL,
            phone {$str(40)} DEFAULT '',
            email {$str(120)} DEFAULT '',
            plan_id {$int} NOT NULL,
            status {$str(25)} NOT NULL DEFAULT 'trial',
            billing_cycle {$str(20)} NOT NULL DEFAULT 'monthly',
            started_at {$str(20)},
            expires_at {$str(20)},
            admin_username {$str(60)} DEFAULT 'admin',
            db_name {$str(100)} DEFAULT '',
            sqlite_path {$txt},
            radius_auth_port {$int} DEFAULT 1812,
            radius_acct_port {$int} DEFAULT 1813,
            radius_coa_port {$int} DEFAULT 3799,
            vpn_subnet {$str(60)} DEFAULT '',
            notes {$txt},
            created_at {$dt},
            updated_at {$dt}
        ){$engine}");

        $db->execute("CREATE TABLE IF NOT EXISTS saas_registrations (
            id {$pk},
            reg_code {$str(32)} UNIQUE NOT NULL,
            approval_token {$str(80)} UNIQUE NOT NULL,
            plan_id {$int} NOT NULL,
            billing_cycle {$str(20)} NOT NULL DEFAULT 'monthly',
            company_name {$str(140)} NOT NULL,
            desired_slug {$str(40)} NOT NULL,
            owner_name {$str(120)} NOT NULL,
            phone {$str(40)} NOT NULL,
            email {$str(120)} DEFAULT '',
            city {$str(100)} DEFAULT '',
            notes {$txt},
            status {$str(25)} NOT NULL DEFAULT 'pending',
            reject_reason {$txt},
            reviewed_by {$str(120)} DEFAULT '',
            reviewed_at {$dt},
            approved_tenant_id {$int},
            completed_at {$dt},
            ip_address {$str(64)} DEFAULT '',
            created_at {$dt},
            updated_at {$dt}
        ){$engine}");

        $db->execute("CREATE TABLE IF NOT EXISTS saas_invoices (
            id {$pk},
            invoice_no {$str(60)} UNIQUE NOT NULL,
            tenant_id {$int} NOT NULL,
            plan_id {$int} NOT NULL,
            period {$str(30)} NOT NULL,
            cycle {$str(20)} NOT NULL DEFAULT 'monthly',
            amount {$dec} NOT NULL DEFAULT 0,
            status {$str(20)} NOT NULL DEFAULT 'unpaid',
            due_date {$str(20)},
            paid_at {$dt},
            payment_method {$str(60)} DEFAULT '',
            payment_ref {$str(100)} DEFAULT '',
            notes {$txt},
            created_at {$dt}
        ){$engine}");

        $db->execute("CREATE TABLE IF NOT EXISTS saas_settings (
            setting_key {$str(80)} PRIMARY KEY,
            setting_value {$txt},
            updated_at {$dt}
        ){$engine}");

        $db->execute("CREATE TABLE IF NOT EXISTS saas_finance_entries (
            id {$pk},
            entry_no {$str(50)} UNIQUE NOT NULL,
            tx_date {$str(20)} NOT NULL,
            period {$str(20)} NOT NULL,
            direction {$str(15)} NOT NULL,
            category {$str(100)} NOT NULL,
            title {$str(200)} NOT NULL,
            method {$str(60)} DEFAULT 'Transfer Bank',
            reference_no {$str(120)} DEFAULT '',
            invoice_id {$int},
            tenant_id {$int},
            amount {$dec} NOT NULL DEFAULT 0,
            status {$str(20)} NOT NULL DEFAULT 'posted',
            notes {$txt},
            created_by {$str(120)},
            created_at {$dt}
        ){$engine}");

        Schema::ensureColumnExists($db, 'saas_plans', 'max_pppoe', $isMysql ? 'INT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0');
        Schema::ensureColumnExists($db, 'saas_plans', 'max_hotspot', $isMysql ? 'INT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0');
        Schema::ensureColumnExists($db, 'saas_plans', 'max_vouchers', $isMysql ? 'INT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0');
        Schema::ensureColumnExists($db, 'saas_plans', 'max_storage_accounts', $isMysql ? 'INT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0');
        Schema::ensureColumnExists($db, 'saas_plans', 'max_online_users', $isMysql ? 'INT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0');
        Schema::ensureColumnExists($db, 'saas_tenants', 'custom_max_routers', $isMysql ? 'INT NULL DEFAULT NULL' : 'INTEGER NULL DEFAULT NULL');
        Schema::ensureColumnExists($db, 'saas_tenants', 'custom_max_pppoe', $isMysql ? 'INT NULL DEFAULT NULL' : 'INTEGER NULL DEFAULT NULL');
        Schema::ensureColumnExists($db, 'saas_tenants', 'custom_max_vouchers', $isMysql ? 'INT NULL DEFAULT NULL' : 'INTEGER NULL DEFAULT NULL');
        Schema::ensureColumnExists($db, 'saas_tenants', 'custom_max_storage_accounts', $isMysql ? 'INT NULL DEFAULT NULL' : 'INTEGER NULL DEFAULT NULL');
        Schema::ensureColumnExists($db, 'saas_tenants', 'custom_max_online_users', $isMysql ? 'INT NULL DEFAULT NULL' : 'INTEGER NULL DEFAULT NULL');
        Schema::ensureColumnExists($db, 'saas_tenants', 'subdomain_url', $isMysql ? "VARCHAR(200) DEFAULT ''" : "TEXT DEFAULT ''");
        Schema::ensureColumnExists($db, 'saas_tenants', 'dns_provider', $isMysql ? "VARCHAR(30) DEFAULT 'local'" : "TEXT DEFAULT 'local'");
        Schema::ensureColumnExists($db, 'saas_tenants', 'dns_status', $isMysql ? "VARCHAR(30) DEFAULT 'local_preview'" : "TEXT DEFAULT 'local_preview'");
        Schema::ensureColumnExists($db, 'saas_tenants', 'dns_record_id', $isMysql ? "VARCHAR(120) DEFAULT ''" : "TEXT DEFAULT ''");
        Schema::ensureColumnExists($db, 'saas_tenants', 'dns_error', $isMysql ? 'TEXT' : 'TEXT');
        Schema::ensureColumnExists($db, 'saas_invoices', 'change_type', $isMysql ? "VARCHAR(25) DEFAULT 'renew'" : "TEXT DEFAULT 'renew'");
        Schema::ensureColumnExists($db, 'saas_invoices', 'extend_days', $isMysql ? 'INT NOT NULL DEFAULT 30' : 'INTEGER NOT NULL DEFAULT 30');
        Schema::ensureColumnExists($db, 'saas_invoices', 'payment_mode', $isMysql ? "VARCHAR(30) DEFAULT 'manual'" : "TEXT DEFAULT 'manual'");
        Schema::ensureColumnExists($db, 'saas_invoices', 'pg_provider', $isMysql ? "VARCHAR(40) DEFAULT ''" : "TEXT DEFAULT ''");
        Schema::ensureColumnExists($db, 'saas_invoices', 'pg_channel', $isMysql ? "VARCHAR(40) DEFAULT ''" : "TEXT DEFAULT ''");
        Schema::ensureColumnExists($db, 'saas_invoices', 'pg_reference', $isMysql ? "VARCHAR(100) DEFAULT ''" : "TEXT DEFAULT ''");
        Schema::ensureColumnExists($db, 'saas_invoices', 'pg_pay_code', $isMysql ? "VARCHAR(120) DEFAULT ''" : "TEXT DEFAULT ''");
        Schema::ensureColumnExists($db, 'saas_invoices', 'pg_qr_url', $isMysql ? "VARCHAR(255) DEFAULT ''" : "TEXT DEFAULT ''");
        Schema::ensureColumnExists($db, 'saas_invoices', 'pg_fee', $isMysql ? 'DECIMAL(15,2) NOT NULL DEFAULT 0' : 'REAL NOT NULL DEFAULT 0');
        Schema::ensureColumnExists($db, 'saas_invoices', 'late_fee', $isMysql ? 'DECIMAL(15,2) NOT NULL DEFAULT 0' : 'REAL NOT NULL DEFAULT 0');
        Schema::ensureColumnExists($db, 'saas_invoices', 'pg_expires_at', $isMysql ? 'DATETIME NULL' : 'TEXT NULL');
        Schema::ensureColumnExists($db, 'saas_invoices', 'proof_url', $isMysql ? "VARCHAR(255) DEFAULT ''" : "TEXT DEFAULT ''");
        Schema::ensureColumnExists($db, 'saas_invoices', 'sender_name', $isMysql ? "VARCHAR(120) DEFAULT ''" : "TEXT DEFAULT ''");
        Schema::ensureColumnExists($db, 'saas_invoices', 'transfer_bank', $isMysql ? "VARCHAR(120) DEFAULT ''" : "TEXT DEFAULT ''");
        Schema::ensureColumnExists($db, 'saas_invoices', 'reject_reason', $isMysql ? 'TEXT' : 'TEXT');

        $cnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM saas_plans')['c'] ?? 0);
        $unifiedJson = json_encode(self::UNIFIED_SAAS_FEATURES);
        $now = date('Y-m-d H:i:s');
        $sixTiers = [
            [
                'code' => 'STARTER',
                'name' => 'Starter',
                'tagline' => '2 Router MikroTik • 200 PPPoE/DHCP • 5.000 Voucher • 250 User Online',
                'price_monthly' => 150000,
                'price_yearly' => 1500000,
                'max_routers' => 2,
                'max_pppoe' => 200,
                'max_vouchers' => 5000,
                'max_online_users' => 250,
                'max_storage_accounts' => 0,
                'trial_days' => 7,
                'badge_label' => 'Hemat',
            ],
            [
                'code' => 'PRO',
                'name' => 'Pro',
                'tagline' => '5 Router MikroTik • 500 PPPoE/DHCP • 15.000 Voucher • 600 User Online',
                'price_monthly' => 300000,
                'price_yearly' => 3000000,
                'max_routers' => 5,
                'max_pppoe' => 500,
                'max_vouchers' => 15000,
                'max_online_users' => 600,
                'max_storage_accounts' => 0,
                'trial_days' => 7,
                'badge_label' => 'Terlaris',
            ],
            [
                'code' => 'BUSINESS',
                'name' => 'Business',
                'tagline' => '10 Router MikroTik • 1.200 PPPoE/DHCP • 35.000 Voucher • 1.500 User Online',
                'price_monthly' => 550000,
                'price_yearly' => 5500000,
                'max_routers' => 10,
                'max_pppoe' => 1200,
                'max_vouchers' => 35000,
                'max_online_users' => 1500,
                'max_storage_accounts' => 0,
                'trial_days' => 7,
                'badge_label' => 'Populer',
            ],
            [
                'code' => 'SCALE',
                'name' => 'Scale',
                'tagline' => '18 Router MikroTik • 2.500 PPPoE/DHCP • 60.000 Voucher • 3.000 User Online',
                'price_monthly' => 850000,
                'price_yearly' => 8500000,
                'max_routers' => 18,
                'max_pppoe' => 2500,
                'max_vouchers' => 60000,
                'max_online_users' => 3000,
                'max_storage_accounts' => 0,
                'trial_days' => 7,
                'badge_label' => 'ISP Menengah',
            ],
            [
                'code' => 'ISP_30',
                'name' => 'ISP Pro',
                'tagline' => '30 Router MikroTik • 5.000 PPPoE/DHCP • 100.000 Voucher • 6.000 User Online',
                'price_monthly' => 1400000,
                'price_yearly' => 14000000,
                'max_routers' => 30,
                'max_pppoe' => 5000,
                'max_vouchers' => 100000,
                'max_online_users' => 6000,
                'max_storage_accounts' => 0,
                'trial_days' => 14,
                'badge_label' => 'ISP Besar',
            ],
            [
                'code' => 'ENTERPRISE',
                'name' => 'Enterprise Custom',
                'tagline' => '> 30 Router MikroTik • > 5.000 PPPoE/DHCP • > 100.000 Voucher • > 6.000 User Online',
                'price_monthly' => 2500000,
                'price_yearly' => 25000000,
                'max_routers' => 0,
                'max_pppoe' => 0,
                'max_vouchers' => 0,
                'max_online_users' => 0,
                'max_storage_accounts' => 0,
                'trial_days' => 14,
                'badge_label' => 'Unlimited / Custom',
            ],
        ];

        if ($cnt === 0) {
            foreach ($sixTiers as $tier) {
                $db->insert('saas_plans', $tier + [
                    'max_customers' => 0,
                    'max_hotspot' => 0,
                    'max_users' => 0,
                    'features_json' => $unifiedJson,
                    'is_active' => 1,
                    'created_at' => $now,
                ]);
            }
            $db->insert('saas_settings', ['setting_key' => 'unified_features_v1', 'setting_value' => '1', 'updated_at' => $now]);
            $db->insert('saas_settings', ['setting_key' => 'quota_model_v2_storage_online', 'setting_value' => '1', 'updated_at' => $now]);
            $db->insert('saas_settings', ['setting_key' => 'quota_model_v3_six_tiers', 'setting_value' => '1', 'updated_at' => $now]);
            $db->insert('saas_settings', ['setting_key' => 'quota_model_v4_four_specs', 'setting_value' => '1', 'updated_at' => $now]);
        } else {
            $uniDone = $db->queryOne("SELECT setting_key FROM saas_settings WHERE setting_key = 'unified_features_v1'");
            if (!$uniDone) {
                $db->execute(
                    "UPDATE saas_plans SET features_json = :fj, max_users = 0 WHERE code IN ('STARTER', 'PRO', 'ENTERPRISE')",
                    [':fj' => $unifiedJson]
                );
                $db->insert('saas_settings', ['setting_key' => 'unified_features_v1', 'setting_value' => '1', 'updated_at' => $now]);
            }
            $qm4Done = $db->queryOne("SELECT setting_key FROM saas_settings WHERE setting_key = 'quota_model_v4_four_specs'");
            if (!$qm4Done) {
                foreach ($sixTiers as $tier) {
                    $ex = $db->queryOne('SELECT id FROM saas_plans WHERE UPPER(code) = :c LIMIT 1', [':c' => $tier['code']]);
                    if ($ex) {
                        $db->update('saas_plans', $tier + [
                            'max_customers' => 0,
                            'max_hotspot' => 0,
                            'max_users' => 0,
                            'features_json' => $unifiedJson,
                            'is_active' => 1,
                        ], 'id = :id', [':id' => (int) $ex['id']]);
                    } else {
                        $db->insert('saas_plans', $tier + [
                            'max_customers' => 0,
                            'max_hotspot' => 0,
                            'max_users' => 0,
                            'features_json' => $unifiedJson,
                            'is_active' => 1,
                            'created_at' => $now,
                        ]);
                    }
                }
                if (!$db->queryOne("SELECT setting_key FROM saas_settings WHERE setting_key = 'quota_model_v3_six_tiers'")) {
                    $db->insert('saas_settings', ['setting_key' => 'quota_model_v3_six_tiers', 'setting_value' => '1', 'updated_at' => $now]);
                }
                $db->insert('saas_settings', ['setting_key' => 'quota_model_v4_four_specs', 'setting_value' => '1', 'updated_at' => $now]);
            }
        }

        $nowVer = date('Y-m-d H:i:s');
        $hasVer = $db->queryOne("SELECT setting_key FROM saas_settings WHERE setting_key = 'landlord_schema_version'");
        if ($hasVer) {
            $db->execute("UPDATE saas_settings SET setting_value = :v, updated_at = :u WHERE setting_key = 'landlord_schema_version'", [
                ':v' => self::LANDLORD_SCHEMA_VERSION, ':u' => $nowVer,
            ]);
        } else {
            $db->insert('saas_settings', [
                'setting_key' => 'landlord_schema_version',
                'setting_value' => self::LANDLORD_SCHEMA_VERSION,
                'updated_at' => $nowVer,
            ]);
        }
        self::$landlordReady[$ck] = true;
    }
}
