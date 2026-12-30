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
    private const LANDLORD_SCHEMA_VERSION = '2026_12_27_003_saas_cycle_pg';
    /** @var array<string, bool> */
    private static array $landlordReady = [];

    private const RESERVED_SUBDOMAINS = [
        'www', 'app', 'panel', 'admin', 'owner', 'landlord', 'saas', 'billing', 'api', 'mail', 'localhost',
    ];

    public const UNIFIED_SAAS_FEATURES = [
        'Full Fitur Billing ISP, CRM FTTH, OLT/ODP & Auto-Isolir MikroTik',
        'FreeRADIUS 3.x (VPN & IP Public) + Auto-Mirror Failover Router',
        'Hotspot Portal, POS Voucher, Reseller Kasbon & Konsinyasi',
        'Payment Gateway (QRIS/VA), WhatsApp Reminder & Buku Kas Global',
        'Remote ONT via IP, Payroll Teknisi, Laporan PPN/BHP/USO & AI Insights',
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
                    p.max_customers, p.max_pppoe, p.max_hotspot, p.max_vouchers, p.max_routers, p.max_users
             FROM saas_tenants t
             LEFT JOIN saas_plans p ON p.id = t.plan_id
             WHERE LOWER(t.slug) = LOWER(:s)
             LIMIT 1',
            [':s' => $slug]
        );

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

    public static function checkQuota(Database $tenantDb, string $resource, int $addQty = 1): void
    {
        $ctx = self::current();
        if (!empty($ctx['is_landlord']) || empty($ctx['tenant'])) {
            return;
        }
        $t = $ctx['tenant'];
        $planName = (string) ($t['plan_name'] ?? 'SaaS');
        $qty = max(1, $addQty);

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
                $cur = (int) ($tenantDb->queryOne('SELECT COUNT(*) AS c FROM routers')['c'] ?? 0);
                if (($cur + $qty) > $max) {
                    throw new \RuntimeException("Kuota Router MikroTik Paket {$planName} sudah penuh ({$cur}/{$max}). Hubungi admin SaaS untuk upgrade paket.");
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
                self::$landlordReady[$ck] = true;
                return;
            }
        } catch (\Throwable $e) {
            // Fresh landlord DB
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
        if ($cnt === 0) {
            $now = date('Y-m-d H:i:s');
            $plans = [
                [
                    'code' => 'STARTER',
                    'name' => 'Starter ISP',
                    'tagline' => 'Full Fitur Lengkap • Kapasitas 200 PPPoE, 50 Hotspot, 1.000 Voucher & 2 Router',
                    'price_monthly' => 150000,
                    'price_yearly' => 1500000,
                    'max_customers' => 250,
                    'max_pppoe' => 200,
                    'max_hotspot' => 50,
                    'max_vouchers' => 1000,
                    'max_routers' => 2,
                    'max_users' => 0,
                    'trial_days' => 7,
                    'badge_label' => 'Hemat',
                    'features_json' => $unifiedJson,
                    'is_active' => 1,
                    'created_at' => $now,
                ],
                [
                    'code' => 'PRO',
                    'name' => 'Business Pro',
                    'tagline' => 'Full Fitur Lengkap • Kapasitas 750 PPPoE, 250 Hotspot, 5.000 Voucher & 8 Router',
                    'price_monthly' => 350000,
                    'price_yearly' => 3500000,
                    'max_customers' => 1000,
                    'max_pppoe' => 750,
                    'max_hotspot' => 250,
                    'max_vouchers' => 5000,
                    'max_routers' => 8,
                    'max_users' => 0,
                    'trial_days' => 7,
                    'badge_label' => 'Terlaris',
                    'features_json' => $unifiedJson,
                    'is_active' => 1,
                    'created_at' => $now,
                ],
                [
                    'code' => 'ENTERPRISE',
                    'name' => 'Enterprise Unlimited',
                    'tagline' => 'Full Fitur Lengkap • Kapasitas PPPoE, Hotspot, Voucher & Router Unlimited',
                    'price_monthly' => 750000,
                    'price_yearly' => 7500000,
                    'max_customers' => 0,
                    'max_pppoe' => 0,
                    'max_hotspot' => 0,
                    'max_vouchers' => 0,
                    'max_routers' => 0,
                    'max_users' => 0,
                    'trial_days' => 14,
                    'badge_label' => 'Unlimited',
                    'features_json' => $unifiedJson,
                    'is_active' => 1,
                    'created_at' => $now,
                ],
            ];
            foreach ($plans as $pl) {
                $db->insert('saas_plans', $pl);
            }
        } else {
            // Backfill sensible limits & unified equal features across seeded Starter/Pro/Enterprise once
            $stRow = $db->queryOne("SELECT id, max_pppoe, max_hotspot, max_vouchers FROM saas_plans WHERE code = 'STARTER'");
            if ($stRow && (int) $stRow['max_pppoe'] === 0 && (int) $stRow['max_hotspot'] === 0 && (int) $stRow['max_vouchers'] === 0) {
                $db->update('saas_plans', ['max_pppoe' => 200, 'max_hotspot' => 50, 'max_vouchers' => 1000], 'id = :id', [':id' => $stRow['id']]);
            }
            $prRow = $db->queryOne("SELECT id, max_pppoe, max_hotspot, max_vouchers FROM saas_plans WHERE code = 'PRO'");
            if ($prRow && (int) $prRow['max_pppoe'] === 0 && (int) $prRow['max_hotspot'] === 0 && (int) $prRow['max_vouchers'] === 0) {
                $db->update('saas_plans', ['max_pppoe' => 750, 'max_hotspot' => 250, 'max_vouchers' => 5000], 'id = :id', [':id' => $prRow['id']]);
            }
            $uniDone = $db->queryOne("SELECT setting_key FROM saas_settings WHERE setting_key = 'unified_features_v1'");
            if (!$uniDone) {
                $db->execute(
                    "UPDATE saas_plans SET features_json = :fj, max_users = 0 WHERE code IN ('STARTER', 'PRO', 'ENTERPRISE')",
                    [':fj' => $unifiedJson]
                );
                $db->update('saas_plans', ['tagline' => 'Full Fitur Lengkap • Kapasitas 200 PPPoE, 50 Hotspot, 1.000 Voucher & 2 Router'], "code = 'STARTER'", []);
                $db->update('saas_plans', ['tagline' => 'Full Fitur Lengkap • Kapasitas 750 PPPoE, 250 Hotspot, 5.000 Voucher & 8 Router'], "code = 'PRO'", []);
                $db->update('saas_plans', ['tagline' => 'Full Fitur Lengkap • Kapasitas PPPoE, Hotspot, Voucher & Router Unlimited'], "code = 'ENTERPRISE'", []);
                $db->insert('saas_settings', ['setting_key' => 'unified_features_v1', 'setting_value' => '1', 'updated_at' => date('Y-m-d H:i:s')]);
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
