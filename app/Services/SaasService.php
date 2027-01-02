<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\TenantContext;

/**
 * Commercial ISP Billing SaaS Landlord & Provisioning Engine
 * - Manages SaaS Plans, Tenants (Database-per-Tenant / Subdomain), Quotas & Rental Invoices.
 */
class SaasService
{
    private Database $landlord;
    private array $baseDbCfg;
    private SaasDomainService $domainSvc;

    public function __construct(?Database $landlordDb = null, ?array $baseDbCfg = null)
    {
        $cfg = $baseDbCfg ?? (require __DIR__ . '/../../config/config.php')['db'];
        $this->baseDbCfg = $cfg;
        $this->landlord = $landlordDb ?? TenantContext::landlordDb($cfg);
        TenantContext::ensureLandlordSchema($this->landlord);
        $this->domainSvc = new SaasDomainService($this->landlord);
    }

    public function getDomainConfig(bool $maskSecrets = true): array
    {
        return $this->domainSvc->getConfig($maskSecrets);
    }

    public function saveDomainConfig(array $in): array
    {
        return $this->domainSvc->saveConfig($in);
    }

    public function testDomainConnection(array $in = []): array
    {
        return $this->domainSvc->testConnection($in);
    }

    public function syncTenantDns(int $tenantId): array
    {
        $t = $this->landlord->queryOne('SELECT * FROM saas_tenants WHERE id = :id', [':id' => $tenantId]);
        if (!$t) {
            throw new \RuntimeException('Penyewa tidak ditemukan.');
        }
        $dns = $this->domainSvc->provisionSubdomain((string) $t['slug'], $t);
        $this->landlord->update('saas_tenants', [
            'subdomain_url' => $dns['subdomain_url'],
            'dns_provider' => $dns['dns_provider'],
            'dns_status' => $dns['dns_status'],
            'dns_record_id' => $dns['dns_record_id'],
            'dns_error' => $dns['dns_error'],
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = :id', [':id' => $tenantId]);
        return $dns;
    }

    public function getOverview(): array
    {
        $plans = $this->listPlans();
        $tenants = $this->landlord->query(
            'SELECT t.*, p.code AS plan_code, p.name AS plan_name, p.price_monthly, p.price_yearly,
                    p.max_customers, p.max_pppoe, p.max_hotspot, p.max_vouchers, p.max_routers, p.max_users,
                    p.max_storage_accounts, p.max_online_users
             FROM saas_tenants t
             LEFT JOIN saas_plans p ON p.id = t.plan_id
             ORDER BY t.id DESC'
        );

        $today = date('Y-m-d');
        $activeCount = 0;
        $trialCount = 0;
        $suspendedCount = 0;
        $mrr = 0.0;

        foreach ($tenants as &$t) {
            $t = TenantContext::applyEffectiveLimits($t);
            $exp = substr((string) ($t['expires_at'] ?? ''), 0, 10);
            $isExp = ($exp !== '' && $exp < $today);
            $st = (string) ($t['status'] ?? 'trial');
            if ($st === 'suspended' || $isExp || $st === 'expired') {
                $suspendedCount++;
                $t['effective_status'] = $st === 'suspended' ? 'suspended' : 'expired';
            } elseif ($st === 'trial') {
                $trialCount++;
                $t['effective_status'] = 'trial';
            } else {
                $activeCount++;
                $t['effective_status'] = 'active';
                $mrr += ($t['billing_cycle'] ?? 'monthly') === 'yearly'
                    ? ((float) ($t['price_yearly'] ?? 0) / 12.0)
                    : (float) ($t['price_monthly'] ?? 0);
            }
            $t['days_left'] = $exp !== '' ? (int) floor((strtotime($exp) - strtotime($today)) / 86400) : 0;
            $t['usage'] = $this->inspectTenantUsage($t);
            $t['unpaid_invoices'] = (int) ($this->landlord->queryOne(
                "SELECT COUNT(*) AS c FROM saas_invoices WHERE tenant_id = :tid AND status = 'unpaid'",
                [':tid' => (int) $t['id']]
            )['c'] ?? 0);
        }
        unset($t);

        $invoices = $this->landlord->query(
            "SELECT i.*, t.slug AS tenant_slug, t.company_name, t.owner_name, t.phone AS tenant_phone,
                    p.name AS plan_name, p.code AS plan_code
             FROM saas_invoices i
             LEFT JOIN saas_tenants t ON t.id = i.tenant_id
             LEFT JOIN saas_plans p ON p.id = i.plan_id
             ORDER BY CASE i.status WHEN 'pending_verification' THEN 0 WHEN 'unpaid' THEN 1 ELSE 2 END, i.id DESC
             LIMIT 120"
        );

        $unpaidTotal = 0.0;
        $paidThisMonth = 0.0;
        $pendingVerifyCount = 0;
        $curMonth = date('Y-m');
        foreach ($invoices as $inv) {
            if ($inv['status'] === 'pending_verification') {
                $pendingVerifyCount++;
                $unpaidTotal += (float) $inv['amount'];
            } elseif ($inv['status'] === 'unpaid') {
                $unpaidTotal += (float) $inv['amount'];
            } elseif ($inv['status'] === 'paid' && str_starts_with((string) ($inv['paid_at'] ?? ''), $curMonth)) {
                $paidThisMonth += (float) $inv['amount'];
            }
        }

        $registrations = $this->listRegistrations();
        $pendingRegCount = 0;
        foreach ($registrations as $rg) {
            if (($rg['status'] ?? '') === 'pending') {
                $pendingRegCount++;
            }
        }

        return [
            'stats' => [
                'total_tenants' => count($tenants),
                'active_tenants' => $activeCount,
                'trial_tenants' => $trialCount,
                'suspended_tenants' => $suspendedCount,
                'pending_verify_count' => $pendingVerifyCount,
                'pending_registrations' => $pendingRegCount,
                'mrr_amount' => round($mrr),
                'paid_this_month' => round($paidThisMonth),
                'unpaid_total' => round($unpaidTotal),
            ],
            'tenants' => $tenants,
            'plans' => $plans,
            'invoices' => $invoices,
            'registrations' => $registrations,
            'calc_config' => $this->getCalculatorConfig(),
            'domain_config' => $this->domainSvc->getConfig(true),
            'billing_cycle_config' => $this->getBillingCycleConfig(),
            'payment_gateway_config' => $this->getPaymentGatewayConfig(true),
            'context' => [
                'slug' => TenantContext::current()['slug'] ?? 'default',
                'is_landlord' => !empty(TenantContext::current()['is_landlord']),
                'driver' => strtoupper($this->landlord->driver()),
            ],
        ];
    }

    public function listPlans(bool $onlyActive = false): array
    {
        $sql = 'SELECT * FROM saas_plans' . ($onlyActive ? ' WHERE is_active = 1' : '') . ' ORDER BY price_monthly ASC, id ASC';
        $rows = $this->landlord->query($sql);
        foreach ($rows as &$r) {
            $r['features'] = json_decode((string) ($r['features_json'] ?? '[]'), true) ?: [];
        }
        return $rows;
    }

    public function savePlan(array $in): array
    {
        $id = !empty($in['id']) ? (int) $in['id'] : null;
        $code = strtoupper(preg_replace('/[^A-Z0-9_-]/', '', strtoupper(trim((string) ($in['code'] ?? '')))) ?? '');
        $name = trim((string) ($in['name'] ?? ''));
        if ($code === '' || $name === '') {
            throw new \InvalidArgumentException('Kode dan Nama Paket SaaS wajib diisi.');
        }

        $featuresRaw = $in['features'] ?? ($in['features_text'] ?? []);
        if (is_string($featuresRaw)) {
            $features = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $featuresRaw) ?: [])));
        } else {
            $features = is_array($featuresRaw) ? array_values($featuresRaw) : [];
        }
        if (empty($features)) {
            $features = TenantContext::UNIFIED_SAAS_FEATURES;
        }

        $existingPlan = $id ? $this->landlord->queryOne('SELECT * FROM saas_plans WHERE id = :id', [':id' => $id]) : null;
        $maxPppoe = array_key_exists('max_pppoe', $in) ? max(0, (int) $in['max_pppoe']) : (int) ($existingPlan['max_pppoe'] ?? 0);
        $maxHotspot = array_key_exists('max_hotspot', $in) ? max(0, (int) $in['max_hotspot']) : (int) ($existingPlan['max_hotspot'] ?? 0);
        $maxVouchers = array_key_exists('max_vouchers', $in) ? max(0, (int) $in['max_vouchers']) : (int) ($existingPlan['max_vouchers'] ?? 0);
        $maxRouters = array_key_exists('max_routers', $in) ? max(0, (int) $in['max_routers']) : (int) ($existingPlan['max_routers'] ?? 0);
        $maxStorage = array_key_exists('max_storage_accounts', $in) ? max(0, (int) $in['max_storage_accounts']) : (int) ($existingPlan['max_storage_accounts'] ?? 0);
        $maxOnline = array_key_exists('max_online_users', $in) ? max(0, (int) $in['max_online_users']) : (int) ($existingPlan['max_online_users'] ?? 0);
        $maxCust = isset($in['max_customers']) && $in['max_customers'] !== ''
            ? max(0, (int) $in['max_customers'])
            : (($maxPppoe === 0 || $maxHotspot === 0) ? 0 : ($maxPppoe + $maxHotspot));

        $tagline = trim((string) ($in['tagline'] ?? ''));
        if ($tagline === '') {
            $rTxt = $maxRouters === 0 ? '> 30 Router MikroTik' : ($maxRouters . ' Router MikroTik');
            $pTxt = $maxPppoe === 0 ? '> 5.000 PPPoE/DHCP' : (number_format($maxPppoe, 0, ',', '.') . ' PPPoE/DHCP');
            $vTxt = $maxVouchers === 0 ? '> 100.000 Voucher' : (number_format($maxVouchers, 0, ',', '.') . ' Voucher');
            $oTxt = $maxOnline === 0 ? '> 6.000 User Online' : (number_format($maxOnline, 0, ',', '.') . ' User Online');
            $tagline = "{$rTxt} • {$pTxt} • {$vTxt} • {$oTxt}";
        }

        $data = [
            'code' => $code,
            'name' => $name,
            'tagline' => $tagline,
            'price_monthly' => max(0, round((float) ($in['price_monthly'] ?? 0))),
            'price_yearly' => max(0, round((float) ($in['price_yearly'] ?? 0))),
            'max_customers' => $maxCust,
            'max_pppoe' => $maxPppoe,
            'max_hotspot' => $maxHotspot,
            'max_vouchers' => $maxVouchers,
            'max_storage_accounts' => $maxStorage,
            'max_online_users' => $maxOnline,
            'max_routers' => $maxRouters,
            'max_users' => max(0, (int) ($in['max_users'] ?? 0)),
            'trial_days' => max(0, (int) ($in['trial_days'] ?? 7)),
            'badge_label' => trim((string) ($in['badge_label'] ?? '')),
            'features_json' => json_encode($features),
            'is_active' => array_key_exists('is_active', $in) ? (!empty($in['is_active']) ? 1 : 0) : 1,
        ];

        if ($id) {
            $this->landlord->update('saas_plans', $data, 'id = :id', [':id' => $id]);
            return ['id' => $id];
        }
        $dup = $this->landlord->queryOne('SELECT id FROM saas_plans WHERE UPPER(code) = :c', [':c' => $code]);
        if ($dup) {
            throw new \InvalidArgumentException("Kode paket '{$code}' sudah digunakan.");
        }
        $data['created_at'] = date('Y-m-d H:i:s');
        $newId = $this->landlord->insert('saas_plans', $data);
        return ['id' => $newId];
    }

    public function deletePlan(int $id): void
    {
        $plan = $this->landlord->queryOne('SELECT id, code, name FROM saas_plans WHERE id = :id', [':id' => $id]);
        if (!$plan) {
            throw new \RuntimeException('Paket sewa SaaS tidak ditemukan.');
        }
        $totalPlans = (int) ($this->landlord->queryOne('SELECT COUNT(*) AS c FROM saas_plans')['c'] ?? 0);
        if ($totalPlans <= 1) {
            throw new \RuntimeException('Minimal 1 paket sewa SaaS harus tetap tersedia.');
        }
        $usedTenants = (int) ($this->landlord->queryOne('SELECT COUNT(*) AS c FROM saas_tenants WHERE plan_id = :pid', [':pid' => $id])['c'] ?? 0);
        if ($usedTenants > 0) {
            throw new \RuntimeException("Paket '{$plan['name']}' sedang digunakan oleh {$usedTenants} penyewa. Pindahkan penyewa ke paket lain terlebih dahulu atau nonaktifkan tampilannya.");
        }
        $this->landlord->execute('DELETE FROM saas_plans WHERE id = :id', [':id' => $id]);
    }

    public function saveTenant(array $in): array
    {
        $id = !empty($in['id']) ? (int) $in['id'] : null;
        $rawSlug = TenantContext::cleanSlug((string) ($in['slug'] ?? ''));
        $company = trim((string) ($in['company_name'] ?? ''));
        $owner = trim((string) ($in['owner_name'] ?? ''));
        $phone = trim((string) ($in['phone'] ?? ''));
        $email = trim((string) ($in['email'] ?? ''));
        $planId = (int) ($in['plan_id'] ?? 1);

        if ($company === '' || $owner === '') {
            throw new \InvalidArgumentException('Nama ISP / Perusahaan dan Nama Owner wajib diisi.');
        }

        $plan = $this->landlord->queryOne('SELECT * FROM saas_plans WHERE id = :id', [':id' => $planId]);
        if (!$plan) {
            throw new \InvalidArgumentException('Paket sewa SaaS tidak ditemukan.');
        }

        $bcCfg = $this->getBillingCycleConfig();
        $defaultCycle = (string) ($bcCfg['default_cycle'] ?? 'monthly');
        $cycle = in_array((string) ($in['billing_cycle'] ?? $defaultCycle), ['monthly', 'yearly'], true)
            ? (string) ($in['billing_cycle'] ?? $defaultCycle)
            : 'monthly';

        $parseOverride = static function (array $src, string $key): ?int {
            if (!array_key_exists($key, $src)) {
                return null;
            }
            $raw = trim((string) ($src[$key] ?? ''));
            if ($raw === '') {
                return null;
            }
            return max(0, (int) $raw);
        };
        $custMaxRouters = $parseOverride($in, 'custom_max_routers');
        $custMaxPppoe = $parseOverride($in, 'custom_max_pppoe');
        $custMaxVouchers = $parseOverride($in, 'custom_max_vouchers');
        $custMaxStorage = $parseOverride($in, 'custom_max_storage_accounts');
        $custMaxOnline = $parseOverride($in, 'custom_max_online_users');

        if ($id) {
            $existing = $this->landlord->queryOne('SELECT * FROM saas_tenants WHERE id = :id', [':id' => $id]);
            if (!$existing) {
                throw new \RuntimeException('Data penyewa tidak ditemukan.');
            }
            $status = in_array((string) ($in['status'] ?? $existing['status']), ['trial', 'active', 'suspended', 'expired'], true)
                ? (string) ($in['status'] ?? $existing['status'])
                : (string) $existing['status'];
            $expiresAt = trim((string) ($in['expires_at'] ?? $existing['expires_at']));

            $updTenant = [
                'company_name' => $company,
                'owner_name' => $owner,
                'phone' => $phone,
                'email' => $email,
                'plan_id' => $planId,
                'status' => $status,
                'billing_cycle' => $cycle,
                'expires_at' => $expiresAt !== '' ? $expiresAt : $existing['expires_at'],
                'notes' => trim((string) ($in['notes'] ?? ($existing['notes'] ?? ''))),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if (array_key_exists('custom_max_routers', $in)) {
                $updTenant['custom_max_routers'] = $custMaxRouters;
            }
            if (array_key_exists('custom_max_pppoe', $in)) {
                $updTenant['custom_max_pppoe'] = $custMaxPppoe;
            }
            if (array_key_exists('custom_max_vouchers', $in)) {
                $updTenant['custom_max_vouchers'] = $custMaxVouchers;
            }
            if (array_key_exists('custom_max_storage_accounts', $in)) {
                $updTenant['custom_max_storage_accounts'] = $custMaxStorage;
            }
            if (array_key_exists('custom_max_online_users', $in)) {
                $updTenant['custom_max_online_users'] = $custMaxOnline;
            }
            $this->landlord->update('saas_tenants', $updTenant, 'id = :id', [':id' => $id]);

            $prevStatus = (string) ($existing['status'] ?? 'active');
            $nextRow = array_merge($existing, $updTenant);
            if (in_array($status, ['suspended', 'expired'], true)) {
                $this->syncTenantRadiusSuspension($nextRow, true, 'Status tenant diubah menjadi ' . strtoupper($status));
            } elseif (in_array($prevStatus, ['suspended', 'expired'], true) && in_array($status, ['active', 'trial'], true)) {
                $this->syncTenantRadiusSuspension($nextRow, false);
            }

            return ['id' => $id, 'slug' => $existing['slug']];
        }

        if ($rawSlug === '' || strlen($rawSlug) < 3 || in_array($rawSlug, ['default', 'owner', 'admin', 'www', 'api', 'app', 'panel', 'localhost'], true)) {
            throw new \InvalidArgumentException('Subdomain / Slug penyewa minimal 3 huruf/angka dan tidak boleh memakai nama sistem.');
        }
        $dup = $this->landlord->queryOne('SELECT id FROM saas_tenants WHERE LOWER(slug) = LOWER(:s)', [':s' => $rawSlug]);
        if ($dup) {
            throw new \InvalidArgumentException("Subdomain '{$rawSlug}' sudah dipakai penyewa lain. Pilih slug lain.");
        }

        $adminUser = trim((string) ($in['admin_username'] ?? 'admin')) ?: 'admin';
        $adminPass = (string) ($in['admin_password'] ?? 'admin123');
        if (strlen($adminPass) < 6) {
            throw new \InvalidArgumentException('Password Admin penyewa minimal 6 karakter.');
        }

        $initStatus = in_array((string) ($in['status'] ?? 'trial'), ['trial', 'active'], true)
            ? (string) ($in['status'] ?? 'trial')
            : 'trial';
        $trialDays = !empty($bcCfg['override_plan_trial'])
            ? max(1, (int) ($bcCfg['default_trial_days'] ?? 7))
            : max(1, (int) ($plan['trial_days'] ?? ($bcCfg['default_trial_days'] ?? 7)));
        $startedAt = date('Y-m-d');
        $expiresAt = trim((string) ($in['expires_at'] ?? ''));
        if ($expiresAt === '') {
            $expiresAt = $initStatus === 'trial'
                ? date('Y-m-d', strtotime("+{$trialDays} days"))
                : date('Y-m-d', strtotime($cycle === 'yearly' ? '+1 year' : '+1 month'));
        }

        $dbCfg = TenantContext::buildTenantDbConfig($this->baseDbCfg, $rawSlug);
        $seqIdx = ((int) ($this->landlord->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM saas_tenants')['m'] ?? 0)) + 1;
        $vpnSubnet = '10.' . (90 + ($seqIdx % 100)) . '.0.0/24';
        $authPort = 1812 + ($seqIdx * 10);
        $acctPort = 1813 + ($seqIdx * 10);
        $coaPort = 3799 + $seqIdx;

        $now = date('Y-m-d H:i:s');
        $tenantId = $this->landlord->insert('saas_tenants', [
            'slug' => $rawSlug,
            'company_name' => $company,
            'owner_name' => $owner,
            'phone' => $phone,
            'email' => $email,
            'plan_id' => $planId,
            'status' => $initStatus,
            'billing_cycle' => $cycle,
            'started_at' => $startedAt,
            'expires_at' => $expiresAt,
            'admin_username' => $adminUser,
            'db_name' => $dbCfg['database'],
            'sqlite_path' => $dbCfg['sqlite_path'],
            'radius_auth_port' => $authPort,
            'radius_acct_port' => $acctPort,
            'radius_coa_port' => $coaPort,
            'vpn_subnet' => $vpnSubnet,
            'custom_max_routers' => $custMaxRouters,
            'custom_max_pppoe' => $custMaxPppoe,
            'custom_max_vouchers' => $custMaxVouchers,
            'custom_max_storage_accounts' => $custMaxStorage,
            'custom_max_online_users' => $custMaxOnline,
            'notes' => trim((string) ($in['notes'] ?? '')),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Auto-provision full isolated database + admin user + ISP branding
        $tenantRow = $this->landlord->queryOne('SELECT * FROM saas_tenants WHERE id = :id', [':id' => $tenantId]);
        try {
            $this->provisionTenantDatabase($tenantRow, $adminUser, $adminPass, $email, $phone);
        } catch (\Throwable $e) {
            $this->landlord->execute('DELETE FROM saas_tenants WHERE id = :id', [':id' => $tenantId]);
            throw $e;
        }

        // Auto-provision subdomain DNS via configured provider (Wildcard / Cloudflare API / Webhook)
        $dns = $this->domainSvc->provisionSubdomain($rawSlug, ['company_name' => $company]);
        $this->landlord->update('saas_tenants', [
            'subdomain_url' => $dns['subdomain_url'],
            'dns_provider' => $dns['dns_provider'],
            'dns_status' => $dns['dns_status'],
            'dns_record_id' => $dns['dns_record_id'],
            'dns_error' => $dns['dns_error'],
        ], 'id = :id', [':id' => $tenantId]);

        // If started as active paid (not trial) or requested invoice, create first invoice
        if ($initStatus === 'active' || !empty($in['create_invoice'])) {
            $amt = $cycle === 'yearly' ? (float) $plan['price_yearly'] : (float) $plan['price_monthly'];
            if ($amt > 0) {
                $this->createInvoice([
                    'tenant_id' => $tenantId,
                    'plan_id' => $planId,
                    'cycle' => $cycle,
                    'amount' => $amt,
                    'due_date' => date('Y-m-d', strtotime('+3 days')),
                    'mark_paid' => !empty($in['mark_paid']),
                    'payment_method' => trim((string) ($in['payment_method'] ?? 'Transfer Bank')),
                ]);
            }
        }

        return [
            'id' => $tenantId,
            'slug' => $rawSlug,
            'company_name' => $company,
            'status' => $initStatus,
            'expires_at' => $expiresAt,
            'admin_username' => $adminUser,
            'db_name' => $dbCfg['database'],
            'fqdn' => $dns['fqdn'],
            'subdomain_url' => $dns['subdomain_url'],
            'dns_provider' => $dns['dns_provider'],
            'dns_status' => $dns['dns_status'],
            'dns_error' => $dns['dns_error'],
            'preview_url' => './?tenant=' . urlencode($rawSlug),
        ];
    }

    private function provisionTenantDatabase(array $tenant, string $adminUser, string $adminPass, string $email, string $phone): void
    {
        $dbCfg = TenantContext::buildTenantDbConfig($this->baseDbCfg, (string) $tenant['slug'], $tenant);
        $tenantDb = Database::createIsolatedConnection($dbCfg, true);
        $now = date('Y-m-d H:i:s');

        // Configure tenant branding in settings table via BrandingService
        $brandSvc = new BrandingService($tenantDb);
        $brandSvc->saveStyleSettings([
            'isp_name' => (string) $tenant['company_name'],
            'isp_tagline' => 'ISP Billing & RADIUS Management — ' . $tenant['company_name'],
        ]);
        foreach (['isp_phone' => ($phone ?: '-'), 'isp_legal_name' => (string) $tenant['company_name']] as $sk => $sv) {
            $exS = $tenantDb->queryOne('SELECT setting_key FROM settings WHERE setting_key = :k', [':k' => $sk]);
            if ($exS) {
                $tenantDb->execute('UPDATE settings SET setting_value = :v, updated_at = :u WHERE setting_key = :k', [':v' => $sv, ':u' => $now, ':k' => $sk]);
            } else {
                $tenantDb->insert('settings', ['setting_key' => $sk, 'setting_value' => $sv, 'setting_group' => 'branding', 'updated_at' => $now]);
            }
        }

        // Update or insert the subscriber's primary superadmin login
        $hash = password_hash($adminPass, PASSWORD_BCRYPT);
        $existingAdmin = $tenantDb->queryOne('SELECT id FROM users WHERE LOWER(username) = LOWER(:u) LIMIT 1', [':u' => $adminUser]);
        if ($existingAdmin) {
            $tenantDb->update('users', [
                'full_name' => $tenant['owner_name'],
                'email' => $email ?: ($adminUser . '@' . $tenant['slug'] . '.local'),
                'password_hash' => $hash,
                'role' => 'superadmin',
                'phone' => $phone,
                'is_active' => 1,
            ], 'id = :id', [':id' => $existingAdmin['id']]);
        } else {
            // Rename seeded superadmin or create custom username cleanly
            $seeded = $tenantDb->queryOne("SELECT id FROM users WHERE role = 'superadmin' ORDER BY id ASC LIMIT 1");
            if ($seeded && strtolower($adminUser) !== 'admin') {
                $tenantDb->insert('users', [
                    'username' => $adminUser,
                    'full_name' => $tenant['owner_name'],
                    'email' => $email ?: ($adminUser . '@' . $tenant['slug'] . '.local'),
                    'password_hash' => $hash,
                    'role' => 'superadmin',
                    'phone' => $phone,
                    'avatar_color' => '#00d4ff',
                    'is_active' => 1,
                    'created_at' => $now,
                ]);
            } elseif ($seeded) {
                $tenantDb->update('users', [
                    'full_name' => $tenant['owner_name'],
                    'email' => $email ?: ($adminUser . '@' . $tenant['slug'] . '.local'),
                    'password_hash' => $hash,
                    'phone' => $phone,
                ], 'id = :id', [':id' => $seeded['id']]);
            }
        }
    }

    public function setTenantStatus(int $id, string $action, int $extendDays = 30): array
    {
        $t = $this->landlord->queryOne('SELECT * FROM saas_tenants WHERE id = :id', [':id' => $id]);
        if (!$t) {
            throw new \RuntimeException('Penyewa tidak ditemukan.');
        }

        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $curExp = substr((string) ($t['expires_at'] ?? ''), 0, 10);
        $baseDate = ($curExp !== '' && $curExp >= $today) ? $curExp : $today;

        if ($action === 'suspend') {
            $this->landlord->update('saas_tenants', ['status' => 'suspended', 'updated_at' => $now], 'id = :id', [':id' => $id]);
            $this->syncTenantRadiusSuspension($t, true, 'Suspended oleh Pengelola SaaS');
            return ['id' => $id, 'status' => 'suspended', 'expires_at' => $t['expires_at'], 'message' => "Tenant {$t['company_name']} ditangguhkan (Suspended) & akses EXRadius dikunci."];
        }
        if ($action === 'activate') {
            $nextExp = ($curExp !== '' && $curExp >= $today) ? $curExp : date('Y-m-d', strtotime('+30 days'));
            $this->landlord->update('saas_tenants', ['status' => 'active', 'expires_at' => $nextExp, 'updated_at' => $now], 'id = :id', [':id' => $id]);
            $t['status'] = 'active';
            $t['expires_at'] = $nextExp;
            $this->syncTenantRadiusSuspension($t, false);
            return ['id' => $id, 'status' => 'active', 'expires_at' => $nextExp, 'message' => "Tenant {$t['company_name']} diaktifkan hingga {$nextExp} & EXRadius dipulihkan."];
        }
        if ($action === 'extend') {
            $days = max(1, min(730, $extendDays));
            $nextExp = date('Y-m-d', strtotime($baseDate . " +{$days} days"));
            $this->landlord->update('saas_tenants', ['status' => 'active', 'expires_at' => $nextExp, 'updated_at' => $now], 'id = :id', [':id' => $id]);
            $t['status'] = 'active';
            $t['expires_at'] = $nextExp;
            $this->syncTenantRadiusSuspension($t, false);
            return ['id' => $id, 'status' => 'active', 'expires_at' => $nextExp, 'message' => "Masa sewa {$t['company_name']} diperpanjang +{$days} hari (s/d {$nextExp}) & EXRadius dipulihkan."];
        }
        throw new \InvalidArgumentException('Aksi status tenant tidak dikenal.');
    }

    public function deleteTenant(int $id): void
    {
        $t = $this->landlord->queryOne('SELECT * FROM saas_tenants WHERE id = :id', [':id' => $id]);
        if (!$t) {
            throw new \RuntimeException('Penyewa tidak ditemukan.');
        }
        try {
            $this->domainSvc->deleteSubdomain($t);
        } catch (\Throwable $e) {
            // Non-blocking DNS cleanup
        }
        $this->landlord->execute('UPDATE saas_finance_entries SET tenant_id = NULL, invoice_id = NULL WHERE tenant_id = :tid', [':tid' => $id]);
        $this->landlord->execute('DELETE FROM saas_invoices WHERE tenant_id = :tid', [':tid' => $id]);
        $this->landlord->execute('DELETE FROM saas_tenants WHERE id = :id', [':id' => $id]);

        // Clean up SQLite tenant file if stored in storage/tenants/ (preserve safety)
        $sqlitePath = (string) ($t['sqlite_path'] ?? '');
        if ($sqlitePath !== '' && str_contains(str_replace('\\', '/', $sqlitePath), '/storage/tenants/') && is_file($sqlitePath)) {
            @unlink($sqlitePath);
            @unlink($sqlitePath . '-wal');
            @unlink($sqlitePath . '-shm');
        }
    }

    public function createInvoice(array $in): array
    {
        $tenantId = (int) ($in['tenant_id'] ?? 0);
        $t = $this->landlord->queryOne(
            'SELECT t.*, p.price_monthly, p.price_yearly FROM saas_tenants t LEFT JOIN saas_plans p ON p.id = t.plan_id WHERE t.id = :id',
            [':id' => $tenantId]
        );
        if (!$t) {
            throw new \InvalidArgumentException('Penyewa SaaS tidak ditemukan.');
        }
        $planId = !empty($in['plan_id']) ? (int) $in['plan_id'] : (int) $t['plan_id'];
        $plan = $this->landlord->queryOne('SELECT * FROM saas_plans WHERE id = :id', [':id' => $planId]) ?: $t;
        $cycle = in_array((string) ($in['cycle'] ?? ($t['billing_cycle'] ?? 'monthly')), ['monthly', 'yearly'], true)
            ? (string) ($in['cycle'] ?? ($t['billing_cycle'] ?? 'monthly'))
            : 'monthly';
        $amount = isset($in['amount']) && (float) $in['amount'] > 0
            ? round((float) $in['amount'])
            : ($cycle === 'yearly' ? (float) ($plan['price_yearly'] ?? 0) : (float) ($plan['price_monthly'] ?? 0));
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Nominal tagihan sewa harus lebih besar dari 0.');
        }

        $ym = date('Ym');
        $seq = ((int) ($this->landlord->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM saas_invoices')['m'] ?? 0)) + 1;
        $invNo = "SAAS/{$ym}/" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        while ($this->landlord->queryOne('SELECT id FROM saas_invoices WHERE invoice_no = :n', [':n' => $invNo])) {
            $seq++;
            $invNo = "SAAS/{$ym}/" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }

        $extendDays = array_key_exists('extend_days', $in)
            ? max(0, (int) $in['extend_days'])
            : ($cycle === 'yearly' ? 365 : 30);
        $changeType = in_array((string) ($in['change_type'] ?? 'renew'), ['upgrade', 'downgrade', 'renew', 'new'], true)
            ? (string) ($in['change_type'] ?? 'renew')
            : 'renew';

        $invId = $this->landlord->insert('saas_invoices', [
            'invoice_no' => $invNo,
            'tenant_id' => $tenantId,
            'plan_id' => $planId,
            'period' => trim((string) ($in['period'] ?? date('Y-m'))) ?: date('Y-m'),
            'cycle' => $cycle,
            'amount' => $amount,
            'status' => 'unpaid',
            'change_type' => $changeType,
            'extend_days' => $extendDays,
            'payment_mode' => 'manual',
            'due_date' => trim((string) ($in['due_date'] ?? date('Y-m-d', strtotime('+7 days')))),
            'notes' => trim((string) ($in['notes'] ?? '')),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        if (!empty($in['mark_paid'])) {
            return $this->markInvoicePaid($invId, (string) ($in['payment_method'] ?? 'Transfer Bank'));
        }

        return ['id' => $invId, 'invoice_no' => $invNo, 'status' => 'unpaid', 'amount' => $amount, 'change_type' => $changeType, 'extend_days' => $extendDays];
    }

    public function markInvoicePaid(int $invId, string $method = 'Transfer Bank', string $ref = ''): array
    {
        $inv = $this->landlord->queryOne('SELECT * FROM saas_invoices WHERE id = :id', [':id' => $invId]);
        if (!$inv) {
            throw new \RuntimeException('Tagihan SaaS tidak ditemukan.');
        }
        if ($inv['status'] === 'paid') {
            return ['id' => $invId, 'status' => 'paid', 'already_paid' => true];
        }

        $tenantId = (int) $inv['tenant_id'];
        $tenant = $this->landlord->queryOne('SELECT * FROM saas_tenants WHERE id = :id', [':id' => $tenantId]);
        if (!$tenant) {
            throw new \RuntimeException('Penyewa SaaS tidak ditemukan.');
        }
        $targetPlanId = (int) ($inv['plan_id'] ?: $tenant['plan_id']);
        $targetPlan = $this->landlord->queryOne('SELECT * FROM saas_plans WHERE id = :id', [':id' => $targetPlanId]);

        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $curExp = substr((string) ($tenant['expires_at'] ?? ''), 0, 10);
        $baseDate = ($curExp !== '' && $curExp >= $today) ? $curExp : $today;

        $extendDays = isset($inv['extend_days'])
            ? max(0, (int) $inv['extend_days'])
            : (($inv['cycle'] ?? 'monthly') === 'yearly' ? 365 : 30);
        $nextExp = $extendDays > 0
            ? date('Y-m-d', strtotime($baseDate . " +{$extendDays} days"))
            : $baseDate;

        $effRef = $ref !== '' ? $ref : (string) ($inv['pg_reference'] ?: $inv['payment_ref'] ?: '');

        $this->landlord->update('saas_invoices', [
            'status' => 'paid',
            'paid_at' => $now,
            'payment_method' => $method ?: 'Transfer Bank',
            'payment_ref' => $effRef,
            'reject_reason' => '',
        ], 'id = :id', [':id' => $invId]);

        $this->landlord->update('saas_tenants', [
            'plan_id' => $targetPlanId,
            'billing_cycle' => ($inv['cycle'] ?? $tenant['billing_cycle']) ?: 'monthly',
            'status' => 'active',
            'expires_at' => $nextExp,
            'updated_at' => $now,
        ], 'id = :id', [':id' => $tenantId]);

        $tenant['plan_id'] = $targetPlanId;
        $tenant['status'] = 'active';
        $tenant['expires_at'] = $nextExp;
        $this->syncTenantRadiusSuspension($tenant, false);

        $planLabel = $targetPlan ? $targetPlan['name'] : 'Paket SaaS';
        $this->recordInvoicePaymentToFinance([
            'id' => $invId,
            'invoice_no' => $inv['invoice_no'],
            'tenant_id' => $tenantId,
            'company_name' => $tenant['company_name'] ?? '',
            'plan_name' => $planLabel,
            'cycle' => $inv['cycle'] ?? 'monthly',
            'amount' => (float) ($inv['amount'] ?? 0),
            'paid_at' => $now,
            'payment_method' => $method ?: 'Transfer Bank',
            'payment_ref' => $effRef,
        ]);

        return [
            'id' => $invId,
            'invoice_no' => $inv['invoice_no'],
            'status' => 'paid',
            'plan_name' => $planLabel,
            'tenant_expires_at' => $nextExp,
            'message' => "Tagihan {$inv['invoice_no']} LUNAS! Paket '{$planLabel}' aktif otomatis hingga {$nextExp}.",
        ];
    }

    public function rejectManualTransfer(int $invId, string $reason = ''): array
    {
        $inv = $this->landlord->queryOne('SELECT * FROM saas_invoices WHERE id = :id', [':id' => $invId]);
        if (!$inv) {
            throw new \RuntimeException('Tagihan SaaS tidak ditemukan.');
        }
        if ($inv['status'] === 'paid') {
            throw new \RuntimeException('Tagihan yang sudah lunas tidak bisa ditolak.');
        }
        $cleanReason = trim($reason) ?: 'Bukti transfer tidak terbaca / dana belum masuk rekening.';
        $this->landlord->update('saas_invoices', [
            'status' => 'unpaid',
            'reject_reason' => $cleanReason,
        ], 'id = :id', [':id' => $invId]);
        return ['id' => $invId, 'status' => 'unpaid', 'reject_reason' => $cleanReason];
    }

    public function cancelInvoice(int $invId): void
    {
        $this->landlord->update('saas_invoices', ['status' => 'cancelled'], 'id = :id', [':id' => $invId]);
    }

    public function getLandlordPaymentOptions(): array
    {
        $pg = $this->getPaymentGatewayConfig(false);
        $activeChannels = array_values(array_map(static function (array $ch) use ($pg): array {
            return [
                'code' => (string) ($ch['code'] ?? 'QRIS'),
                'name' => (string) ($ch['name'] ?? 'Channel'),
                'channel_type' => (string) ($ch['channel_type'] ?? 'va'),
                'fee_flat' => (float) ($ch['fee_flat'] ?? 0),
                'fee_percent' => (float) ($ch['fee_percent'] ?? 0),
                'fee_bearer' => ($pg['pg_fee_bearer'] ?? 'tenant') === 'owner' ? 'merchant' : 'customer',
            ];
        }, array_filter($pg['channels'] ?? [], static fn (array $ch): bool => !empty($ch['is_active']))));

        $bankAccounts = [];
        $bankLabels = [];
        foreach (($pg['manual_banks'] ?? []) as $b) {
            if (empty($b['is_active'])) {
                continue;
            }
            $bName = trim((string) ($b['bank_name'] ?? ''));
            $accNo = trim((string) ($b['account_no'] ?? ''));
            $accName = trim((string) ($b['account_name'] ?? ''));
            if ($bName === '' || $accNo === '') {
                continue;
            }
            $bankAccounts[] = [
                'bank_name' => $bName,
                'account_no' => $accNo,
                'account_name' => $accName,
            ];
            $bankLabels[] = trim("{$bName} {$accNo}" . ($accName !== '' ? " a.n {$accName}" : ''));
        }

        $settingsRows = [];
        try {
            $settingsRows = $this->landlord->query('SELECT setting_key, setting_value FROM settings');
        } catch (\Throwable $e) {
            $settingsRows = [];
        }
        $map = [];
        foreach ($settingsRows as $r) {
            $map[(string) $r['setting_key']] = (string) ($r['setting_value'] ?? '');
        }

        return [
            'pg_enabled' => !empty($pg['pg_enabled']) && !empty($activeChannels),
            'pg_provider' => (string) ($pg['pg_provider'] ?? 'tripay'),
            'pg_mode' => (string) ($pg['pg_mode'] ?? 'sandbox'),
            'pg_expiry_hours' => (int) ($pg['pg_expiry_hours'] ?? 24),
            'pg_fee_bearer' => (string) ($pg['pg_fee_bearer'] ?? 'tenant'),
            'auto_approve_pg' => !empty($pg['auto_approve_pg']),
            'channels' => $activeChannels,
            'manual_transfer_enabled' => !empty($pg['manual_transfer_enabled']) && !empty($bankLabels),
            'banks' => $bankLabels,
            'bank_accounts' => $bankAccounts,
            'owner_whatsapp' => $map['isp_whatsapp'] ?? '',
            'owner_name' => $map['isp_legal_name'] ?? ($map['isp_name'] ?? 'Owner SaaS'),
        ];
    }

    public function getTenantSubscriptionStatus(Database $tenantDb): array
    {
        $ctx = TenantContext::current();
        if (!empty($ctx['is_landlord']) || empty($ctx['tenant'])) {
            return ['is_landlord' => true, 'slug' => 'default'];
        }
        $t = TenantContext::applyEffectiveLimits($ctx['tenant']);
        $usage = TenantContext::collectUsageCounts($tenantDb);

        $plans = $this->listPlans(true);
        $curPlanId = (int) ($t['plan_id'] ?? 0);
        $curPlanPrice = (float) ($t['price_monthly'] ?? 0);
        $today = date('Y-m-d');
        $exp = substr((string) ($t['expires_at'] ?? ''), 0, 10);
        $rawDaysDiff = $exp !== '' ? (int) floor((strtotime($exp) - strtotime($today)) / 86400) : 0;
        $daysLeft = $exp !== '' ? max(0, $rawDaysDiff) : 0;

        foreach ($plans as &$pl) {
            $blockers = $this->checkPlanFit($usage, $pl);
            $pl['can_fit'] = empty($blockers);
            $pl['blockers'] = $blockers;
            $pl['is_current'] = ((int) $pl['id'] === $curPlanId);
            if ($pl['is_current']) {
                $pl['relation'] = 'current';
            } elseif ((float) $pl['price_monthly'] > $curPlanPrice) {
                $pl['relation'] = 'upgrade';
                $diffMo = max(0.0, (float) $pl['price_monthly'] - $curPlanPrice);
                $pl['prorata_estimate'] = ($t['status'] === 'active' && $daysLeft > 0)
                    ? max(10000, round(($diffMo * min(30, $daysLeft)) / 30 / 1000) * 1000)
                    : round((float) $pl['price_monthly']);
            } else {
                $pl['relation'] = 'downgrade';
                $pl['prorata_estimate'] = 0;
            }
        }
        unset($pl);

        $invoices = $this->landlord->query(
            "SELECT i.*, p.name AS plan_name, p.code AS plan_code
             FROM saas_invoices i
             LEFT JOIN saas_plans p ON p.id = i.plan_id
             WHERE i.tenant_id = :tid AND i.status != 'cancelled'
             ORDER BY CASE i.status WHEN 'unpaid' THEN 0 WHEN 'pending_verification' THEN 1 ELSE 2 END, i.id DESC
             LIMIT 25",
            [':tid' => (int) $t['id']]
        );
        $openUnpaid = array_values(array_filter($invoices, fn ($i) => ($i['status'] ?? '') === 'unpaid'));
        $pendingVerify = array_values(array_filter($invoices, fn ($i) => ($i['status'] ?? '') === 'pending_verification'));
        $unpaid = array_values(array_filter($invoices, fn ($i) => in_array($i['status'], ['unpaid', 'pending_verification'], true)));
        $bcCfg = $this->getBillingCycleConfig();
        $graceDays = (int) ($bcCfg['grace_period_days'] ?? 3);

        $unpaidTotal = array_sum(array_map(fn ($i) => (float) ($i['amount'] ?? 0), $openUnpaid));
        $primaryUnpaid = $openUnpaid[0] ?? null;
        $hasOverdueUnpaid = false;
        foreach ($openUnpaid as $ui) {
            $uDue = substr((string) ($ui['due_date'] ?? ''), 0, 10);
            if ($uDue !== '' && $uDue <= $today) {
                $hasOverdueUnpaid = true;
                break;
            }
        }
        $isSuspended = !empty($ctx['suspended']);
        $graceRem = ($exp !== '' && $rawDaysDiff < 0) ? max(0, $graceDays + $rawDaysDiff) : $graceDays;
        $unpaidCount = count($openUnpaid);
        $pendingCount = count($pendingVerify);

        $alertSeverity = 'none';
        $alertTitle = '';
        $alertMessage = '';
        $alertCta = 'Lihat Tagihan';
        $alertDismissible = true;

        if ($isSuspended || $rawDaysDiff < 0 || $hasOverdueUnpaid) {
            $alertSeverity = 'danger';
            $alertDismissible = false;
            if ($isSuspended) {
                $alertTitle = 'Akses Workspace Ditangguhkan';
                $alertMessage = (string) ($ctx['suspend_reason'] ?: 'Masa sewa berakhir atau tagihan belum diselesaikan. Lakukan pembayaran untuk mengaktifkan kembali akses.');
            } elseif ($rawDaysDiff < 0) {
                $overDays = abs($rawDaysDiff);
                $alertTitle = "Masa Aktif Berakhir ({$overDays} hari lalu)";
                $alertMessage = $graceRem > 0
                    ? "Anda sedang dalam masa toleransi (sisa {$graceRem} hari sebelum auto-suspend)." . ($unpaidCount > 0 ? " Segera lunasi {$unpaidCount} tagihan sebesar Rp " . number_format($unpaidTotal, 0, ',', '.') . '.' : '')
                    : 'Segera selesaikan perpanjangan sewa agar layanan tidak terhenti otomatis.';
            } else {
                $dueStr = substr((string) ($primaryUnpaid['due_date'] ?? $today), 0, 10);
                $alertTitle = "Tagihan Jatuh Tempo ({$dueStr})";
                $alertMessage = "Terdapat {$unpaidCount} tagihan sewa belum dibayar total Rp " . number_format($unpaidTotal, 0, ',', '.') . '. Segera bayar agar layanan tetap aktif.';
            }
            $alertCta = $unpaidCount > 0 ? 'Bayar & Aktifkan' : 'Perpanjang Sekarang';
        } elseif ($unpaidCount > 0 || $rawDaysDiff <= 3) {
            $alertSeverity = 'warning';
            $alertDismissible = ($unpaidCount === 0);
            if ($unpaidCount > 0) {
                $dueStr = substr((string) ($primaryUnpaid['due_date'] ?? $exp), 0, 10);
                $alertTitle = $unpaidCount === 1
                    ? "Tagihan Sewa Menunggu Pembayaran ({$primaryUnpaid['invoice_no']})"
                    : "{$unpaidCount} Tagihan Sewa Belum Dibayar";
                $alertMessage = "Total tagihan Rp " . number_format($unpaidTotal, 0, ',', '.') . ($dueStr !== '' ? " • Jatuh tempo {$dueStr}" : '') . ($exp !== '' ? " • Masa aktif sisa {$daysLeft} hari." : '.');
                $alertCta = 'Bayar Sekarang';
            } else {
                $dayLbl = $daysLeft === 0 ? 'hari ini' : "{$daysLeft} hari lagi";
                $alertTitle = "Masa Aktif Paket Berakhir {$dayLbl}";
                $alertMessage = "Paket {$t['plan_name']} berakhir pada {$exp}. Lakukan perpanjangan lebih awal agar operasional ISP tetap lancar.";
                $alertCta = 'Perpanjang Paket';
            }
        } elseif ($pendingCount > 0) {
            $alertSeverity = 'pending';
            $alertDismissible = true;
            $pendInv = $pendingVerify[0];
            $alertTitle = "Konfirmasi Transfer Sedang Diverifikasi ({$pendInv['invoice_no']})";
            $alertMessage = 'Bukti transfer Anda sedang ditinjau oleh Admin Platform SaaS. Paket akan aktif otomatis setelah disetujui.';
            $alertCta = 'Cek Status';
        } elseif ($exp !== '' && ($rawDaysDiff <= 7 || (($t['status'] ?? '') === 'trial' && $rawDaysDiff <= 5))) {
            $alertSeverity = 'info';
            $alertDismissible = true;
            $isTrial = (($t['status'] ?? '') === 'trial');
            $alertTitle = $isTrial
                ? "Masa Uji Coba Berakhir {$daysLeft} Hari Lagi"
                : "Pengingat Perpanjangan ({$daysLeft} Hari Lagi)";
            $alertMessage = "Paket {$t['plan_name']} aktif hingga {$exp}. Anda dapat memperpanjang kapan saja sebelum jatuh tempo.";
            $alertCta = 'Lihat Paket & Tagihan';
        }

        $billingAlert = [
            'show' => $alertSeverity !== 'none',
            'severity' => $alertSeverity,
            'title' => $alertTitle,
            'message' => $alertMessage,
            'cta_label' => $alertCta,
            'dismissible' => $alertDismissible,
            'primary_invoice_id' => $primaryUnpaid ? (int) $primaryUnpaid['id'] : 0,
            'primary_invoice_no' => $primaryUnpaid ? (string) ($primaryUnpaid['invoice_no'] ?? '') : '',
            'unpaid_count' => $unpaidCount,
            'unpaid_total' => round($unpaidTotal, 2),
            'pending_count' => $pendingCount,
            'raw_days_diff' => $rawDaysDiff,
            'grace_remaining_days' => $graceRem,
        ];

        return [
            'is_landlord' => false,
            'tenant_id' => (int) $t['id'],
            'slug' => $t['slug'],
            'company_name' => $t['company_name'],
            'plan_id' => $curPlanId,
            'plan_name' => $t['plan_name'],
            'plan_code' => $t['plan_code'],
            'billing_cycle' => $t['billing_cycle'] ?? 'monthly',
            'status' => $t['status'],
            'suspended' => $isSuspended,
            'suspend_reason' => (string) ($ctx['suspend_reason'] ?? ''),
            'expires_at' => $t['expires_at'],
            'days_left' => $daysLeft,
            'billing_alert' => $billingAlert,
            'limits' => [
                'max_customers' => (int) ($t['max_customers'] ?? 0),
                'max_pppoe' => (int) ($t['max_pppoe'] ?? 0),
                'max_hotspot' => (int) ($t['max_hotspot'] ?? 0),
                'max_vouchers' => (int) ($t['max_vouchers'] ?? 0),
                'max_storage_accounts' => (int) ($t['max_storage_accounts'] ?? 0),
                'max_online_users' => (int) ($t['max_online_users'] ?? 0),
                'max_routers' => (int) ($t['max_routers'] ?? 0),
                'max_users' => (int) ($t['max_users'] ?? 0),
                'has_custom_limits' => !empty($t['has_custom_limits']),
            ],
            'usage' => $usage,
            'available_plans' => $plans,
            'invoices' => $invoices,
            'unpaid_invoices' => $unpaid,
            'payment_options' => $this->getLandlordPaymentOptions(),
            'billing_rules' => (static function (array $bc): array {
                return [
                    'billing_mode' => $bc['billing_mode'] ?? 'anniversary',
                    'default_cycle' => $bc['default_cycle'] ?? 'monthly',
                    'due_days_after_issue' => (int) ($bc['due_days_after_issue'] ?? 7),
                    'grace_period_days' => (int) ($bc['grace_period_days'] ?? 3),
                    'allow_prorata_upgrade' => !empty($bc['allow_prorata_upgrade']),
                    'allow_direct_downgrade' => !empty($bc['allow_direct_downgrade']),
                    'late_fee_enabled' => !empty($bc['late_fee_enabled']),
                    'late_fee_amount' => (float) ($bc['late_fee_amount'] ?? 0),
                ];
            })($bcCfg),
        ];
    }

    public function requestTenantPlanChange(Database $tenantDb, array $in): array
    {
        $ctx = TenantContext::current();
        if (!empty($ctx['is_landlord']) || empty($ctx['tenant'])) {
            throw new \InvalidArgumentException('Menu ini khusus untuk workspace penyewa SaaS.');
        }
        $t = $ctx['tenant'];
        $tenantId = (int) $t['id'];
        $targetPlanId = (int) ($in['plan_id'] ?? 0);
        $plan = $this->landlord->queryOne('SELECT * FROM saas_plans WHERE id = :id AND is_active = 1', [':id' => $targetPlanId]);
        if (!$plan) {
            throw new \InvalidArgumentException('Paket sewa tujuan tidak ditemukan.');
        }

        // Strict usage safety check before downgrade
        $usage = [
            'customers' => (int) ($tenantDb->queryOne("SELECT COUNT(*) AS c FROM customers WHERE status != 'terminated'")['c'] ?? 0),
            'pppoe' => (int) ($tenantDb->queryOne("SELECT COUNT(*) AS c FROM customers WHERE status != 'terminated' AND COALESCE(service_type, 'pppoe') != 'hotspot'")['c'] ?? 0),
            'hotspot' => (int) ($tenantDb->queryOne("SELECT COUNT(*) AS c FROM customers WHERE status != 'terminated' AND service_type = 'hotspot'")['c'] ?? 0),
            'vouchers' => (int) ($tenantDb->queryOne("SELECT COUNT(*) AS c FROM vouchers WHERE status IN ('unused', 'active')")['c'] ?? 0),
            'routers' => (int) ($tenantDb->queryOne('SELECT COUNT(*) AS c FROM routers')['c'] ?? 0),
            'users' => (int) ($tenantDb->queryOne('SELECT COUNT(*) AS c FROM users WHERE is_active = 1')['c'] ?? 0),
        ];
        $blockers = $this->checkPlanFit($usage, $plan);
        if (!empty($blockers)) {
            throw new \InvalidArgumentException('Tidak dapat pindah ke paket ' . $plan['name'] . ' karena pemakaian saat ini melebihi kuota: ' . implode(', ', $blockers));
        }

        $bcCfg = $this->getBillingCycleConfig();
        $cycle = in_array((string) ($in['cycle'] ?? ($t['billing_cycle'] ?? 'monthly')), ['monthly', 'yearly'], true)
            ? (string) ($in['cycle'] ?? ($t['billing_cycle'] ?? 'monthly'))
            : 'monthly';
        $billingMode = ((string) ($in['billing_mode'] ?? 'full')) === 'prorata' ? 'prorata' : 'full';
        $applyDirectDowngrade = !empty($in['apply_direct']);

        if ($billingMode === 'prorata' && empty($bcCfg['allow_prorata_upgrade'])) {
            throw new \InvalidArgumentException('Upgrade pro-rata saat ini dinonaktifkan oleh pengelola platform SaaS. Silakan gunakan perpanjangan siklus penuh.');
        }
        if ($applyDirectDowngrade && empty($bcCfg['allow_direct_downgrade'])) {
            throw new \InvalidArgumentException('Downgrade langsung tanpa tagihan tidak diaktifkan pada kebijakan billing saat ini.');
        }

        $curPlanId = (int) ($t['plan_id'] ?? 0);
        $curPlanPriceMo = (float) ($t['price_monthly'] ?? 0);
        $newPlanPriceMo = (float) ($plan['price_monthly'] ?? 0);
        $newFullPrice = $cycle === 'yearly' ? (float) ($plan['price_yearly'] ?? 0) : $newPlanPriceMo;
        $oldFullPrice = $cycle === 'yearly' ? (float) ($t['price_yearly'] ?? ($curPlanPriceMo * 10)) : $curPlanPriceMo;

        $today = date('Y-m-d');
        $exp = substr((string) ($t['expires_at'] ?? ''), 0, 10);
        $isActivePaid = ($t['status'] === 'active' && $exp >= $today);
        $daysLeft = $exp !== '' ? max(0, (int) floor((strtotime($exp) - strtotime($today)) / 86400)) : 0;

        $changeType = 'renew';
        if ($targetPlanId !== $curPlanId) {
            $changeType = $newPlanPriceMo >= $curPlanPriceMo ? 'upgrade' : 'downgrade';
        }

        // Active paid tenant doing direct downgrade without extending cycle -> apply immediately without charge
        if ($applyDirectDowngrade && $changeType === 'downgrade' && $isActivePaid) {
            $this->landlord->update('saas_tenants', [
                'plan_id' => $targetPlanId,
                'updated_at' => date('Y-m-d H:i:s'),
            ], 'id = :id', [':id' => $tenantId]);
            return [
                'applied_immediately' => true,
                'change_type' => 'downgrade',
                'plan_name' => $plan['name'],
                'message' => "Downgrade ke paket {$plan['name']} berhasil diterapkan! Batas kuota baru langsung berlaku hingga {$exp}.",
            ];
        }

        // Clean up older stale unpaid self-service invoices so tenant has one crisp active bill
        $this->landlord->execute(
            "UPDATE saas_invoices SET status = 'cancelled' WHERE tenant_id = :tid AND status = 'unpaid'",
            [':tid' => $tenantId]
        );

        $extendDays = $cycle === 'yearly' ? 365 : 30;
        $amount = $newFullPrice;
        $note = ucfirst($changeType) . " Paket {$plan['name']} (" . ($cycle === 'yearly' ? 'Tahunan +365 Hr' : 'Bulanan +30 Hr') . ')';

        if ($billingMode === 'prorata' && $isActivePaid && $daysLeft > 0 && $newFullPrice > $oldFullPrice) {
            $cycleDays = $cycle === 'yearly' ? 365 : 30;
            $diff = $newFullPrice - $oldFullPrice;
            $amount = max(10000, round(($diff * min($cycleDays, $daysLeft)) / $cycleDays / 1000) * 1000);
            $extendDays = 0;
            $note = "Upgrade Pro-Rata ke {$plan['name']} (sisa {$daysLeft} hari s/d {$exp})";
        }

        $dueDays = max(1, (int) ($bcCfg['due_days_after_issue'] ?? 3));
        $inv = $this->createInvoice([
            'tenant_id' => $tenantId,
            'plan_id' => $targetPlanId,
            'cycle' => $cycle,
            'amount' => $amount,
            'change_type' => $changeType,
            'extend_days' => $extendDays,
            'due_date' => date('Y-m-d', strtotime("+{$dueDays} days")),
            'notes' => $note,
        ]);

        return [
            'applied_immediately' => false,
            'invoice' => $this->landlord->queryOne('SELECT i.*, p.name AS plan_name FROM saas_invoices i LEFT JOIN saas_plans p ON p.id = i.plan_id WHERE i.id = :id', [':id' => (int) $inv['id']]),
            'message' => "Tagihan {$inv['invoice_no']} (Rp " . number_format($amount, 0, ',', '.') . ") siap dibayar via Payment Gateway atau Transfer Manual.",
        ];
    }

    public function createTenantPgTransaction(int $invId, string $channelCode): array
    {
        $inv = $this->requireTenantOwnedInvoice($invId);
        if ($inv['status'] === 'paid') {
            throw new \RuntimeException('Tagihan ini sudah Lunas.');
        }

        $opts = $this->getLandlordPaymentOptions();
        if (empty($opts['pg_enabled'])) {
            throw new \RuntimeException('Payment Gateway SaaS sedang dinonaktifkan oleh Owner. Silakan gunakan Transfer Manual.');
        }
        $code = strtoupper(trim($channelCode));
        $channel = null;
        foreach ($opts['channels'] as $ch) {
            if (strtoupper((string) $ch['code']) === $code) {
                $channel = $ch;
                break;
            }
        }
        if (!$channel) {
            throw new \InvalidArgumentException("Channel Payment Gateway '{$code}' tidak aktif.");
        }

        $amount = (float) ($inv['amount'] ?? 0);
        $flat = (float) ($channel['fee_flat'] ?? 0);
        $pct = (float) ($channel['fee_percent'] ?? 0);
        $fee = round($flat + ($amount * ($pct / 100)));
        $totalPay = (($channel['fee_bearer'] ?? 'customer') === 'customer') ? ($amount + $fee) : $amount;

        $ref = 'SAASPG-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $payCode = ($channel['channel_type'] === 'qris')
            ? ('00020101021226680016ID.CO.QRIS.SAAS.WWW0215' . $ref . '520448145303360540' . (int) $totalPay . '5802ID6304A1B2')
            : ('8808' . str_pad((string) $invId, 6, '0', STR_PAD_LEFT) . rand(100000, 999999));
        $expiryHours = max(1, min(168, (int) ($opts['pg_expiry_hours'] ?? 24)));
        $expiresAt = date('Y-m-d H:i:s', time() + ($expiryHours * 3600));

        $this->landlord->update('saas_invoices', [
            'status' => 'unpaid',
            'payment_mode' => 'gateway',
            'pg_provider' => $opts['pg_provider'],
            'pg_channel' => $code,
            'pg_reference' => $ref,
            'pg_pay_code' => $payCode,
            'pg_fee' => $fee,
            'pg_expires_at' => $expiresAt,
        ], 'id = :id', [':id' => $invId]);

        return [
            'invoice_id' => $invId,
            'invoice_no' => $inv['invoice_no'],
            'pg_provider' => $opts['pg_provider'],
            'pg_mode' => $opts['pg_mode'],
            'channel' => $channel,
            'amount' => $amount,
            'fee' => $fee,
            'total_pay' => $totalPay,
            'pg_reference' => $ref,
            'pg_pay_code' => $payCode,
            'pg_expires_at' => $expiresAt,
        ];
    }

    public function confirmTenantPgSandboxPayment(int $invId): array
    {
        $inv = $this->requireTenantOwnedInvoice($invId);
        $opts = $this->getLandlordPaymentOptions();
        if (($opts['pg_mode'] ?? 'sandbox') !== 'sandbox') {
            throw new \RuntimeException('Simulasi PG hanya tersedia pada mode Sandbox. Di mode Production, konfirmasi pembayaran menunggu webhook resmi Payment Gateway.');
        }
        if (empty($inv['pg_reference'])) {
            throw new \RuntimeException('Buat transaksi Payment Gateway terlebih dahulu sebelum konfirmasi.');
        }
        return $this->markInvoicePaid($invId, 'PG ' . ($inv['pg_channel'] ?: 'QRIS') . ' (Instan)', (string) $inv['pg_reference']);
    }

    public function submitTenantManualTransfer(int $invId, array $in): array
    {
        $opts = $this->getLandlordPaymentOptions();
        if (empty($opts['manual_transfer_enabled'])) {
            throw new \RuntimeException('Transfer Bank Manual sedang dinonaktifkan oleh Owner SaaS. Silakan bayar instan via Payment Gateway.');
        }
        $inv = $this->requireTenantOwnedInvoice($invId);
        if ($inv['status'] === 'paid') {
            throw new \RuntimeException('Tagihan ini sudah Lunas.');
        }

        $senderName = trim((string) ($in['sender_name'] ?? ''));
        $transferBank = trim((string) ($in['transfer_bank'] ?? ''));
        if ($senderName === '' || $transferBank === '') {
            throw new \InvalidArgumentException('Nama Pengirim Rekening dan Bank Tujuan wajib diisi.');
        }

        $this->landlord->update('saas_invoices', [
            'status' => 'pending_verification',
            'payment_mode' => 'manual_transfer',
            'sender_name' => mb_substr($senderName, 0, 120),
            'transfer_bank' => mb_substr($transferBank, 0, 120),
            'proof_url' => '',
            'payment_ref' => mb_substr(trim((string) ($in['payment_ref'] ?? '')), 0, 100),
            'reject_reason' => '',
            'notes' => trim((string) ($in['notes'] ?? ($inv['notes'] ?? ''))),
        ], 'id = :id', [':id' => $invId]);

        return [
            'id' => $invId,
            'invoice_no' => $inv['invoice_no'],
            'status' => 'pending_verification',
            'proof_url' => '',
            'message' => "Konfirmasi transfer {$inv['invoice_no']} berhasil dikirim! Menunggu validasi Admin Owner SaaS.",
        ];
    }

    private function requireTenantOwnedInvoice(int $invId): array
    {
        $ctx = TenantContext::current();
        $inv = $this->landlord->queryOne('SELECT * FROM saas_invoices WHERE id = :id', [':id' => $invId]);
        if (!$inv) {
            throw new \RuntimeException('Tagihan SaaS tidak ditemukan.');
        }
        if (empty($ctx['is_landlord'])) {
            $curTid = (int) ($ctx['tenant']['id'] ?? 0);
            if ($curTid <= 0 || (int) $inv['tenant_id'] !== $curTid) {
                throw new \RuntimeException('Akses ditolak: Tagihan ini bukan milik workspace Anda.');
            }
        }
        return $inv;
    }

    /** @return list<string> */
    private function checkPlanFit(array $usage, array $plan): array
    {
        $checks = [
            ['Router MikroTik', $usage['routers'] ?? 0, (int) ($plan['max_routers'] ?? 0)],
            ['PPPoE/DHCP', $usage['pppoe'] ?? 0, (int) ($plan['max_pppoe'] ?? 0)],
            ['Voucher', $usage['vouchers'] ?? 0, (int) ($plan['max_vouchers'] ?? 0)],
            ['User Online', $usage['online_users'] ?? 0, (int) ($plan['max_online_users'] ?? 0)],
            ['Storage Username', $usage['storage_accounts'] ?? 0, (int) ($plan['max_storage_accounts'] ?? 0)],
            ['Member Hotspot', $usage['hotspot'] ?? 0, (int) ($plan['max_hotspot'] ?? 0)],
            ['Total Pelanggan', $usage['customers'] ?? 0, (int) ($plan['max_customers'] ?? 0)],
            ['Akun Staff', $usage['users'] ?? 0, (int) ($plan['max_users'] ?? 0)],
        ];
        $blockers = [];
        foreach ($checks as [$lbl, $cur, $max]) {
            if ($max > 0 && $cur > $max) {
                $blockers[] = "{$lbl}: {$cur}/{$max}";
            }
        }
        return $blockers;
    }

    public function generateInfraGuide(int $tenantId): array
    {
        $t = $this->landlord->queryOne('SELECT * FROM saas_tenants WHERE id = :id', [':id' => $tenantId]);
        if (!$t) {
            throw new \RuntimeException('Penyewa tidak ditemukan.');
        }
        $slug = $t['slug'];
        $domCfg = $this->domainSvc->getConfig(false);
        $dom = !empty($domCfg['root_domain']) ? $domCfg['root_domain'] : 'billinganda.com';
        $nginx = <<<NGINX
# /etc/nginx/sites-available/vizbill-saas.conf (Wildcard Subdomain VPS)
server {
    listen 80;
    listen 443 ssl http2;
    server_name *.{$dom} {$dom};
    root /var/www/vizbill;
    index index.php;

    # Wildcard SSL (Certbot DNS-01 / Cloudflare Origin Certificate)
    # ssl_certificate /etc/letsencrypt/live/{$dom}/fullchain.pem;
    # ssl_certificate_key /etc/letsencrypt/live/{$dom}/privkey.pem;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    location ~ \\.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        # Tenant otomatis terdeteksi dari subdomain HTTP_HOST ({$slug}.{$dom})
    }
}
NGINX;

        $freeradius = <<<FR
# /etc/freeradius/3.0/mods-available/sql_{$slug}
# Isolasi EXRadius (FreeRADIUS SQL) Tenant: {$t['company_name']} ({$slug})
sql sql_{$slug} {
    driver = "rlm_sql_mysql"
    dialect = "mysql"
    server = "127.0.0.1"
    login = "root"
    password = ""
    radius_db = "{$t['db_name']}"
    read_clients = yes
    client_table = "nas"
}
# Auth Port: {$t['radius_auth_port']} | Acct Port: {$t['radius_acct_port']} | CoA Port: {$t['radius_coa_port']}
# Dedicated VPN Subnet: {$t['vpn_subnet']}
FR;

        return [
            'tenant' => $t,
            'nginx_conf' => $nginx,
            'freeradius_conf' => $freeradius,
        ];
    }

    public function getCalculatorConfig(): array
    {
        $defaults = [
            'vps_app_cost' => 250000,
            'vps_radius_cost' => 150000,
            'domain_ssl_backup_cost' => 50000,
            'scale_step_tenants' => 21,
            'scale_step_cost' => 250000,
            'online_per_scale_node' => 3000,
            'online_concurrency_pct' => 40,
            'auto_scale_from_vps' => true,
            'wa_cost_per_tenant' => 10000,
            'pg_fee_per_invoice' => 2500,
            'support_cost_per_tenant' => 15000,
            'commission_pct' => 10,
            'tax_reserve_pct' => 0,
            'capex_setup' => 3000000,
            'target_margin_pct' => 60,
            'promo_discount_pct' => 0,
            'quota_rates' => [
                'base_fee' => 55000,
                'per_router' => 20000,
                'per_pppoe' => 100,
                'per_voucher' => 2,
                'per_online' => 100,
                'per_storage' => 0,
            ],
            'vps_spec' => [
                'preset' => '4c_8g',
                'cpu_cores' => 4,
                'ram_gb' => 8,
                'disk_gb' => 120,
                'bandwidth_tb' => 4,
            ],
            'counts_by_code' => ['STARTER' => 10, 'PRO' => 6, 'BUSINESS' => 3, 'SCALE' => 2, 'ISP_30' => 1, 'ENTERPRISE' => 1],
            'extra_expenses' => [],
        ];
        try {
            $row = $this->landlord->queryOne("SELECT setting_value FROM saas_settings WHERE setting_key = 'calculator_config'");
            if ($row && !empty($row['setting_value'])) {
                $decoded = json_decode((string) $row['setting_value'], true);
                if (is_array($decoded)) {
                    $merged = array_merge($defaults, $decoded);
                    $merged['quota_rates'] = array_merge(
                        $defaults['quota_rates'],
                        is_array($decoded['quota_rates'] ?? null) ? $decoded['quota_rates'] : []
                    );
                    $merged['vps_spec'] = array_merge(
                        $defaults['vps_spec'],
                        is_array($decoded['vps_spec'] ?? null) ? $decoded['vps_spec'] : []
                    );
                    $merged['counts_by_code'] = array_merge(
                        $defaults['counts_by_code'],
                        is_array($decoded['counts_by_code'] ?? null) ? $decoded['counts_by_code'] : []
                    );
                    return $merged;
                }
            }
        } catch (\Throwable $e) {
            // Fallback to defaults cleanly
        }
        return $defaults;
    }

    public function saveCalculatorConfig(array $in): array
    {
        $cur = $this->getCalculatorConfig();
        $numKeys = [
            'vps_app_cost', 'vps_radius_cost', 'domain_ssl_backup_cost',
            'scale_step_tenants', 'scale_step_cost', 'online_per_scale_node', 'online_concurrency_pct',
            'wa_cost_per_tenant', 'pg_fee_per_invoice', 'support_cost_per_tenant',
            'commission_pct', 'tax_reserve_pct', 'capex_setup', 'target_margin_pct',
            'promo_discount_pct',
        ];
        foreach ($numKeys as $k) {
            if (array_key_exists($k, $in)) {
                $cur[$k] = max(0, (float) $in[$k]);
            }
        }
        $cur['scale_step_tenants'] = max(1, (int) ($cur['scale_step_tenants'] ?? 25));
        $cur['online_per_scale_node'] = max(100, (int) ($cur['online_per_scale_node'] ?? 3000));
        $cur['online_concurrency_pct'] = min(100, max(10, (int) ($cur['online_concurrency_pct'] ?? 40)));
        $cur['commission_pct'] = min(80, (float) ($cur['commission_pct'] ?? 0));
        $cur['tax_reserve_pct'] = min(50, (float) ($cur['tax_reserve_pct'] ?? 0));
        $cur['target_margin_pct'] = min(95, max(5, (float) ($cur['target_margin_pct'] ?? 60)));
        $cur['promo_discount_pct'] = min(90, (float) ($cur['promo_discount_pct'] ?? 0));
        if (array_key_exists('auto_scale_from_vps', $in)) {
            $cur['auto_scale_from_vps'] = filter_var($in['auto_scale_from_vps'], FILTER_VALIDATE_BOOLEAN);
        }

        if (!empty($in['quota_rates']) && is_array($in['quota_rates'])) {
            $qr = $cur['quota_rates'] ?? ['base_fee' => 55000, 'per_router' => 20000, 'per_pppoe' => 100, 'per_voucher' => 2, 'per_online' => 100, 'per_storage' => 0];
            foreach (['base_fee', 'per_router', 'per_pppoe', 'per_voucher', 'per_online', 'per_storage'] as $rk) {
                if (array_key_exists($rk, $in['quota_rates'])) {
                    $qr[$rk] = max(0, round((float) $in['quota_rates'][$rk]));
                }
            }
            $cur['quota_rates'] = $qr;
        }

        if (!empty($in['vps_spec']) && is_array($in['vps_spec'])) {
            $vs = $cur['vps_spec'] ?? ['preset' => '4c_8g', 'cpu_cores' => 4, 'ram_gb' => 8, 'disk_gb' => 120, 'bandwidth_tb' => 4];
            if (isset($in['vps_spec']['preset'])) {
                $vs['preset'] = preg_replace('/[^a-z0-9_]/i', '', (string) $in['vps_spec']['preset']) ?: 'custom';
            }
            $vs['cpu_cores'] = max(1, min(256, (int) ($in['vps_spec']['cpu_cores'] ?? $vs['cpu_cores'])));
            $vs['ram_gb'] = max(1, min(1024, (int) ($in['vps_spec']['ram_gb'] ?? $vs['ram_gb'])));
            $vs['disk_gb'] = max(20, min(20000, (int) ($in['vps_spec']['disk_gb'] ?? $vs['disk_gb'])));
            $vs['bandwidth_tb'] = max(0, min(1000, (int) ($in['vps_spec']['bandwidth_tb'] ?? $vs['bandwidth_tb'])));
            $cur['vps_spec'] = $vs;
        }

        if (!empty($in['counts_by_code']) && is_array($in['counts_by_code'])) {
            $cleanCounts = [];
            foreach ($in['counts_by_code'] as $code => $qty) {
                $cleanCounts[strtoupper(trim((string) $code))] = max(0, (int) $qty);
            }
            $cur['counts_by_code'] = $cleanCounts;
        }

        if (array_key_exists('extra_expenses', $in) && is_array($in['extra_expenses'])) {
            $cleanExp = [];
            foreach ($in['extra_expenses'] as $ex) {
                if (!is_array($ex)) {
                    continue;
                }
                $nm = mb_substr(trim((string) ($ex['name'] ?? '')), 0, 80);
                $tp = in_array((string) ($ex['type'] ?? 'fixed_monthly'), ['fixed_monthly', 'per_tenant', 'one_time'], true)
                    ? (string) $ex['type']
                    : 'fixed_monthly';
                $amt = max(0, round((float) ($ex['amount'] ?? 0)));
                if ($nm !== '' || $amt > 0) {
                    $cleanExp[] = ['name' => $nm ?: 'Pengeluaran Tambahan', 'type' => $tp, 'amount' => $amt];
                }
            }
            $cur['extra_expenses'] = $cleanExp;
        }

        $now = date('Y-m-d H:i:s');
        $json = json_encode($cur);
        $exists = $this->landlord->queryOne("SELECT setting_key FROM saas_settings WHERE setting_key = 'calculator_config'");
        if ($exists) {
            $this->landlord->execute(
                "UPDATE saas_settings SET setting_value = :v, updated_at = :u WHERE setting_key = 'calculator_config'",
                [':v' => $json, ':u' => $now]
            );
        } else {
            $this->landlord->insert('saas_settings', [
                'setting_key' => 'calculator_config',
                'setting_value' => $json,
                'updated_at' => $now,
            ]);
        }
        return $cur;
    }

    public const FINANCE_IN_CATEGORIES = [
        'Pendapatan Sewa SaaS',
        'Biaya Setup / Instalasi SaaS',
        'Jasa Custom Domain / White-Label',
        'Pemasukan Lain Bisnis SaaS',
    ];

    public const FINANCE_OUT_CATEGORIES = [
        'Sewa VPS & Server Cloud',
        'Domain, SSL & Backup Storage',
        'WhatsApp Gateway SaaS',
        'Payment Gateway / Fee Bank',
        'Komisi Sales / Mitra SaaS',
        'Gaji / Support & Tim SaaS',
        'Marketing & Promosi SaaS',
        'Prive / Dividen Owner SaaS',
        'Operasional Lain SaaS',
    ];

    public function syncPaidInvoicesToFinance(): void
    {
        $rows = $this->landlord->query(
            "SELECT i.*, t.company_name, p.name AS plan_name
             FROM saas_invoices i
             LEFT JOIN saas_tenants t ON t.id = i.tenant_id
             LEFT JOIN saas_plans p ON p.id = i.plan_id
             WHERE i.status = 'paid' AND i.amount > 0
               AND NOT EXISTS (
                   SELECT 1 FROM saas_finance_entries fe
                   WHERE fe.invoice_id = i.id AND fe.status = 'posted'
               )
             ORDER BY i.id ASC"
        );
        foreach ($rows as $r) {
            $this->recordInvoicePaymentToFinance($r);
        }
    }

    private function recordInvoicePaymentToFinance(array $inv): void
    {
        $invId = (int) ($inv['id'] ?? 0);
        $amt = round((float) ($inv['amount'] ?? 0), 2);
        if ($invId <= 0 || $amt <= 0) {
            return;
        }
        $exists = $this->landlord->queryOne(
            "SELECT id FROM saas_finance_entries WHERE invoice_id = :iid AND status = 'posted' LIMIT 1",
            [':iid' => $invId]
        );
        if ($exists) {
            return;
        }
        $paidDt = substr((string) ($inv['paid_at'] ?? date('Y-m-d')), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidDt)) {
            $paidDt = date('Y-m-d');
        }
        $ym = substr($paidDt, 0, 7);
        $entryNo = $this->nextFinanceEntryNo('IN');
        $comp = trim((string) ($inv['company_name'] ?? 'Penyewa'));
        $plan = trim((string) ($inv['plan_name'] ?? 'Paket SaaS'));
        $invNo = trim((string) ($inv['invoice_no'] ?? ('#' . $invId)));
        $cycleLbl = (($inv['cycle'] ?? 'monthly') === 'yearly') ? 'Tahunan' : 'Bulanan';

        $this->landlord->insert('saas_finance_entries', [
            'entry_no' => $entryNo,
            'tx_date' => $paidDt,
            'period' => $ym,
            'direction' => 'in',
            'category' => 'Pendapatan Sewa SaaS',
            'title' => "Sewa {$plan} ({$cycleLbl}) — {$comp} [{$invNo}]",
            'method' => trim((string) ($inv['payment_method'] ?? 'Transfer Bank')) ?: 'Transfer Bank',
            'reference_no' => trim((string) ($inv['payment_ref'] ?? $invNo)),
            'invoice_id' => $invId,
            'tenant_id' => !empty($inv['tenant_id']) ? (int) $inv['tenant_id'] : null,
            'amount' => $amt,
            'status' => 'posted',
            'notes' => "Otomatis dari pelunasan invoice {$invNo}",
            'created_by' => 'Sistem SaaS Billing',
            'created_at' => (string) ($inv['paid_at'] ?? date('Y-m-d H:i:s')),
        ]);
    }

    public function getFinanceOverview(array $filters = []): array
    {
        $this->syncPaidInvoicesToFinance();

        $curMonth = date('Y-m');
        $curYear = date('Y');
        $period = trim((string) ($filters['period'] ?? $curMonth));
        if ($period === '') {
            $period = $curMonth;
        }
        $year = preg_match('/^\d{4}$/', (string) ($filters['year'] ?? ''))
            ? (string) $filters['year']
            : ($period !== 'all' ? substr($period, 0, 4) : $curYear);
        $dirFilter = in_array((string) ($filters['direction'] ?? 'all'), ['all', 'in', 'out'], true)
            ? (string) ($filters['direction'] ?? 'all')
            : 'all';
        $catFilter = trim((string) ($filters['category'] ?? 'all')) ?: 'all';
        $q = strtolower(trim((string) ($filters['q'] ?? '')));

        $allPosted = $this->landlord->query(
            "SELECT * FROM saas_finance_entries WHERE status = 'posted' ORDER BY tx_date ASC, id ASC"
        );

        $allTimeIn = 0.0;
        $allTimeOut = 0.0;
        $openingBalance = 0.0;
        $periodIn = 0.0;
        $periodOut = 0.0;
        $periodInvCount = 0;
        $inCats = [];
        $outCats = [];
        $periodSet = [$curMonth => true];
        $monthlyMap = [];
        for ($m = 1; $m <= 12; $m++) {
            $ymKey = sprintf('%s-%02d', $year, $m);
            $monthlyMap[$ymKey] = [
                'ym' => $ymKey,
                'label' => date('M', strtotime($ymKey . '-01')),
                'in' => 0.0,
                'out' => 0.0,
                'profit' => 0.0,
                'paid_count' => 0,
            ];
        }

        $runningBal = 0.0;
        $filteredDesc = [];
        foreach ($allPosted as $r) {
            $amt = round((float) ($r['amount'] ?? 0), 2);
            $dir = ($r['direction'] ?? 'in') === 'out' ? 'out' : 'in';
            $ym = (string) ($r['period'] ?: substr((string) ($r['tx_date'] ?? ''), 0, 7));
            if ($ym !== '') {
                $periodSet[$ym] = true;
            }
            $delta = $dir === 'in' ? $amt : -$amt;
            $runningBal = round($runningBal + $delta, 2);

            if ($dir === 'in') {
                $allTimeIn += $amt;
            } else {
                $allTimeOut += $amt;
            }

            if (isset($monthlyMap[$ym])) {
                if ($dir === 'in') {
                    $monthlyMap[$ym]['in'] += $amt;
                    if (!empty($r['invoice_id'])) {
                        $monthlyMap[$ym]['paid_count']++;
                    }
                } else {
                    $monthlyMap[$ym]['out'] += $amt;
                }
                $monthlyMap[$ym]['profit'] = round($monthlyMap[$ym]['in'] - $monthlyMap[$ym]['out'], 2);
            }

            if ($period !== 'all' && $ym < $period) {
                $openingBalance = round($openingBalance + $delta, 2);
            }
            if ($period === 'all' || $ym === $period) {
                $cat = (string) ($r['category'] ?? 'Lainnya');
                if ($dir === 'in') {
                    $periodIn += $amt;
                    if (!empty($r['invoice_id'])) {
                        $periodInvCount++;
                    }
                    $inCats[$cat] = ($inCats[$cat] ?? 0.0) + $amt;
                } else {
                    $periodOut += $amt;
                    $outCats[$cat] = ($outCats[$cat] ?? 0.0) + $amt;
                }

                if ($dirFilter !== 'all' && $dir !== $dirFilter) {
                    continue;
                }
                if ($catFilter !== 'all' && $cat !== $catFilter) {
                    continue;
                }
                if ($q !== '') {
                    $hay = strtolower(($r['entry_no'] ?? '') . ' ' . ($r['category'] ?? '') . ' ' . ($r['title'] ?? '') . ' ' . ($r['method'] ?? '') . ' ' . ($r['reference_no'] ?? '') . ' ' . ($r['notes'] ?? ''));
                    if (!str_contains($hay, $q)) {
                        continue;
                    }
                }

                $r['delta'] = $delta;
                $r['running_balance'] = $runningBal;
                $filteredDesc[] = $r;
            }
        }
        $ledger = array_reverse($filteredDesc);

        $periodNet = round($periodIn - $periodOut, 2);
        $marginPct = $periodIn > 0 ? round(($periodNet / $periodIn) * 100, 1) : 0.0;
        $closingBalance = round($openingBalance + $periodNet, 2);
        if ($period === 'all') {
            $openingBalance = 0.0;
            $closingBalance = round($allTimeIn - $allTimeOut, 2);
        }

        // Outstanding SaaS receivables & plan revenue breakdown
        $unpaidAmt = 0.0;
        $pendingVerifyAmt = 0.0;
        $pendingVerifyCnt = 0;
        foreach ($this->landlord->query("SELECT amount, status FROM saas_invoices WHERE status IN ('unpaid', 'pending_verification')") as $iv) {
            if ($iv['status'] === 'pending_verification') {
                $pendingVerifyAmt += (float) $iv['amount'];
                $pendingVerifyCnt++;
            } else {
                $unpaidAmt += (float) $iv['amount'];
            }
        }

        $planRows = $this->landlord->query(
            "SELECT COALESCE(p.name, 'Lainnya') AS plan_name, COUNT(*) AS inv_cnt, COALESCE(SUM(i.amount), 0) AS total_amt
             FROM saas_invoices i
             LEFT JOIN saas_plans p ON p.id = i.plan_id
             WHERE i.status = 'paid'" . ($period !== 'all' ? ' AND SUBSTR(COALESCE(i.paid_at, i.created_at), 1, 7) = :per' : '') . '
             GROUP BY p.id, p.name ORDER BY total_amt DESC',
            $period !== 'all' ? [':per' => $period] : []
        );

        $periods = array_keys($periodSet);
        rsort($periods);
        arsort($inCats);
        arsort($outCats);

        return [
            'filters' => [
                'period' => $period,
                'year' => $year,
                'direction' => $dirFilter,
                'category' => $catFilter,
                'q' => $q,
            ],
            'periods' => $periods,
            'summary' => [
                'all_time_balance' => round($allTimeIn - $allTimeOut, 2),
                'all_time_in' => round($allTimeIn, 2),
                'all_time_out' => round($allTimeOut, 2),
                'opening_balance' => $openingBalance,
                'closing_balance' => $closingBalance,
                'period_in' => round($periodIn, 2),
                'period_out' => round($periodOut, 2),
                'net_profit' => $periodNet,
                'margin_pct' => $marginPct,
                'paid_invoice_count' => $periodInvCount,
                'unpaid_receivables' => round($unpaidAmt, 2),
                'pending_verify_amount' => round($pendingVerifyAmt, 2),
                'pending_verify_count' => $pendingVerifyCnt,
            ],
            'in_breakdown' => $this->mapCatRows($inCats, $periodIn),
            'out_breakdown' => $this->mapCatRows($outCats, $periodOut),
            'plan_breakdown' => $planRows,
            'monthly_series' => array_values($monthlyMap),
            'ledger' => $ledger,
            'in_categories' => self::FINANCE_IN_CATEGORIES,
            'out_categories' => self::FINANCE_OUT_CATEGORIES,
        ];
    }

    public function addFinanceEntry(array $in, array $actor): array
    {
        $dir = (($in['direction'] ?? 'out') === 'in') ? 'in' : 'out';
        $title = trim((string) ($in['title'] ?? ''));
        $cat = trim((string) ($in['category'] ?? ''));
        $amt = round((float) ($in['amount'] ?? 0), 2);
        $txDate = trim((string) ($in['tx_date'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $txDate)) {
            $txDate = date('Y-m-d');
        }
        if ($title === '' || $amt <= 0) {
            throw new \InvalidArgumentException('Keterangan transaksi dan Nominal (> Rp 0) wajib diisi.');
        }
        if ($cat === '') {
            $cat = $dir === 'in' ? 'Pemasukan Lain Bisnis SaaS' : 'Operasional Lain SaaS';
        }
        $entryNo = $this->nextFinanceEntryNo($dir === 'in' ? 'IN' : 'OUT');
        $id = $this->landlord->insert('saas_finance_entries', [
            'entry_no' => $entryNo,
            'tx_date' => $txDate,
            'period' => substr($txDate, 0, 7),
            'direction' => $dir,
            'category' => mb_substr($cat, 0, 100),
            'title' => mb_substr($title, 0, 200),
            'method' => trim((string) ($in['method'] ?? 'Transfer Bank')) ?: 'Transfer Bank',
            'reference_no' => mb_substr(trim((string) ($in['reference_no'] ?? '')), 0, 120),
            'invoice_id' => null,
            'tenant_id' => null,
            'amount' => $amt,
            'status' => 'posted',
            'notes' => trim((string) ($in['notes'] ?? '')),
            'created_by' => (string) ($actor['full_name'] ?? 'Admin'),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return $this->landlord->queryOne('SELECT * FROM saas_finance_entries WHERE id = :id', [':id' => $id]) ?: ['id' => $id, 'entry_no' => $entryNo];
    }

    public function voidFinanceEntry(int $entryId, array $actor): array
    {
        $row = $this->landlord->queryOne('SELECT * FROM saas_finance_entries WHERE id = :id', [':id' => $entryId]);
        if (!$row) {
            throw new \RuntimeException('Catatan kas SaaS tidak ditemukan.');
        }
        if ($row['status'] === 'void') {
            throw new \RuntimeException('Catatan ini sudah dibatalkan sebelumnya.');
        }
        if (!empty($row['invoice_id'])) {
            throw new \RuntimeException('Entri berasal dari invoice sewa SaaS lunas dan tidak bisa di-void manual.');
        }
        $this->landlord->update('saas_finance_entries', [
            'status' => 'void',
            'notes' => trim(($row['notes'] ? $row['notes'] . ' | ' : '') . 'Void oleh ' . ($actor['full_name'] ?? 'Admin') . ' pada ' . date('Y-m-d H:i')),
        ], 'id = :id', [':id' => $entryId]);
        return ['id' => $entryId, 'entry_no' => $row['entry_no']];
    }

    private function nextFinanceEntryNo(string $prefix): string
    {
        $ym = date('Ym');
        $seq = ((int) ($this->landlord->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM saas_finance_entries')['m'] ?? 0)) + 1;
        $code = "SF-{$prefix}-{$ym}-" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        while ($this->landlord->queryOne('SELECT id FROM saas_finance_entries WHERE entry_no = :n', [':n' => $code])) {
            $seq++;
            $code = "SF-{$prefix}-{$ym}-" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }
        return $code;
    }

    /** @return list<array{category: string, amount: float, pct: float}> */
    private function mapCatRows(array $map, float $total): array
    {
        $out = [];
        foreach ($map as $k => $v) {
            $out[] = [
                'category' => (string) $k,
                'amount' => round((float) $v, 2),
                'pct' => $total > 0 ? round(($v / $total) * 100, 1) : 0.0,
            ];
        }
        return $out;
    }

    private function readJsonSetting(string $key, array $defaults = []): array
    {
        try {
            $row = $this->landlord->queryOne('SELECT setting_value FROM saas_settings WHERE setting_key = :k', [':k' => $key]);
            if ($row && !empty($row['setting_value'])) {
                $decoded = json_decode((string) $row['setting_value'], true);
                if (is_array($decoded)) {
                    return array_merge($defaults, $decoded);
                }
            }
        } catch (\Throwable $e) {
        }
        return $defaults;
    }

    private function writeJsonSetting(string $key, array $val): void
    {
        $now = date('Y-m-d H:i:s');
        $json = json_encode($val, JSON_UNESCAPED_UNICODE);
        $exists = $this->landlord->queryOne('SELECT setting_key FROM saas_settings WHERE setting_key = :k', [':k' => $key]);
        if ($exists) {
            $this->landlord->execute(
                'UPDATE saas_settings SET setting_value = :v, updated_at = :u WHERE setting_key = :k',
                [':v' => $json, ':u' => $now, ':k' => $key]
            );
        } else {
            $this->landlord->insert('saas_settings', [
                'setting_key' => $key,
                'setting_value' => $json,
                'updated_at' => $now,
            ]);
        }
    }

    private function maskSecret(string $val): string
    {
        $val = trim($val);
        if ($val === '') {
            return '';
        }
        if (strlen($val) <= 6) {
            return '••••';
        }
        return '••••••' . substr($val, -4);
    }

    public function getBillingCycleConfig(): array
    {
        $defaults = [
            'default_cycle' => 'monthly',
            'billing_mode' => 'anniversary',
            'fixed_issue_day' => 1,
            'fixed_due_day' => 10,
            'default_trial_days' => 7,
            'override_plan_trial' => false,
            'auto_generate_invoices' => true,
            'issue_days_before_expiry' => 7,
            'due_days_after_issue' => 7,
            'grace_period_days' => 3,
            'auto_suspend_overdue' => true,
            'allow_prorata_upgrade' => true,
            'allow_direct_downgrade' => true,
            'late_fee_enabled' => false,
            'late_fee_amount' => 25000,
            'send_wa_reminder' => true,
            'reminder_schedule' => 'H-7, H-3, H-1',
            'last_automation_run_at' => '',
            'last_automation_summary' => '',
        ];
        return $this->readJsonSetting('billing_cycle_config', $defaults);
    }

    public function saveBillingCycleConfig(array $in): array
    {
        $cur = $this->getBillingCycleConfig();
        $cur['default_cycle'] = in_array((string) ($in['default_cycle'] ?? $cur['default_cycle']), ['monthly', 'yearly'], true)
            ? (string) $in['default_cycle']
            : 'monthly';
        $cur['billing_mode'] = in_array((string) ($in['billing_mode'] ?? $cur['billing_mode']), ['anniversary', 'fixed_date', 'rolling_30'], true)
            ? (string) $in['billing_mode']
            : 'anniversary';

        $cur['fixed_issue_day'] = max(1, min(28, (int) ($in['fixed_issue_day'] ?? $cur['fixed_issue_day'])));
        $cur['fixed_due_day'] = max(1, min(28, (int) ($in['fixed_due_day'] ?? $cur['fixed_due_day'])));
        if ($cur['fixed_due_day'] < $cur['fixed_issue_day']) {
            $cur['fixed_due_day'] = $cur['fixed_issue_day'];
        }
        $cur['default_trial_days'] = max(1, min(90, (int) ($in['default_trial_days'] ?? $cur['default_trial_days'])));
        $cur['issue_days_before_expiry'] = max(1, min(30, (int) ($in['issue_days_before_expiry'] ?? $cur['issue_days_before_expiry'])));
        $cur['due_days_after_issue'] = max(1, min(30, (int) ($in['due_days_after_issue'] ?? $cur['due_days_after_issue'])));
        $cur['grace_period_days'] = max(0, min(30, (int) ($in['grace_period_days'] ?? $cur['grace_period_days'])));

        foreach ([
            'override_plan_trial', 'auto_generate_invoices', 'auto_suspend_overdue',
            'allow_prorata_upgrade', 'allow_direct_downgrade', 'late_fee_enabled', 'send_wa_reminder',
        ] as $bk) {
            if (array_key_exists($bk, $in)) {
                $cur[$bk] = filter_var($in[$bk], FILTER_VALIDATE_BOOLEAN);
            }
        }
        $cur['late_fee_amount'] = max(0, min(10000000, round((float) ($in['late_fee_amount'] ?? $cur['late_fee_amount']))));
        $cur['reminder_schedule'] = mb_substr(trim((string) ($in['reminder_schedule'] ?? $cur['reminder_schedule'])), 0, 80) ?: 'H-7, H-3, H-1';

        $this->writeJsonSetting('billing_cycle_config', $cur);
        return $cur;
    }

    public function runBillingCycleAutomation(): array
    {
        $cfg = $this->getBillingCycleConfig();
        $today = date('Y-m-d');
        $todayDay = (int) date('j');
        $issueThreshold = date('Y-m-d', strtotime('+' . (int) $cfg['issue_days_before_expiry'] . ' days'));
        $graceCutoff = date('Y-m-d', strtotime('-' . (int) $cfg['grace_period_days'] . ' days'));

        $tenants = $this->landlord->query(
            "SELECT t.*, p.name AS plan_name, p.price_monthly, p.price_yearly
             FROM saas_tenants t
             LEFT JOIN saas_plans p ON p.id = t.plan_id
             WHERE t.status IN ('active', 'trial')"
        );

        $generated = 0;
        $lateFees = 0;
        $suspended = 0;
        $details = [];

        if (!empty($cfg['auto_generate_invoices'])) {
            foreach ($tenants as $t) {
                $tid = (int) $t['id'];
                $exp = substr((string) ($t['expires_at'] ?? ''), 0, 10);
                if ($exp === '') {
                    continue;
                }
                $cycle = ($t['billing_cycle'] ?? 'monthly') === 'yearly' ? 'yearly' : 'monthly';
                $price = $cycle === 'yearly' ? (float) ($t['price_yearly'] ?? 0) : (float) ($t['price_monthly'] ?? 0);
                if ($price <= 0) {
                    continue;
                }

                $targetPeriod = $cycle === 'yearly' ? date('Y', strtotime($exp)) : date('Y-m', strtotime($exp));
                $shouldIssue = false;
                if ($cfg['billing_mode'] === 'fixed_date' && ($t['status'] ?? '') === 'active' && $cycle === 'monthly') {
                    $targetPeriod = date('Y-m');
                    if ($todayDay >= (int) $cfg['fixed_issue_day']) {
                        $paidThisPeriod = $this->landlord->queryOne(
                            "SELECT id FROM saas_invoices WHERE tenant_id = :tid AND period = :per AND status = 'paid' LIMIT 1",
                            [':tid' => $tid, ':per' => $targetPeriod]
                        );
                        if (!$paidThisPeriod && $exp <= date('Y-m-t')) {
                            $shouldIssue = true;
                        }
                    }
                } else {
                    $shouldIssue = ($exp <= $issueThreshold);
                }

                if (!$shouldIssue) {
                    continue;
                }

                $openInv = $this->landlord->queryOne(
                    "SELECT id FROM saas_invoices WHERE tenant_id = :tid AND status IN ('unpaid', 'pending_verification') LIMIT 1",
                    [':tid' => $tid]
                );
                if ($openInv) {
                    continue;
                }

                $dueDate = $cfg['billing_mode'] === 'fixed_date'
                    ? date('Y-m-') . str_pad((string) $cfg['fixed_due_day'], 2, '0', STR_PAD_LEFT)
                    : max($exp, date('Y-m-d', strtotime('+' . (int) $cfg['due_days_after_issue'] . ' days')));
                if ($dueDate < $today) {
                    $dueDate = date('Y-m-d', strtotime('+' . (int) $cfg['due_days_after_issue'] . ' days'));
                }

                $created = $this->createInvoice([
                    'tenant_id' => $tid,
                    'plan_id' => (int) $t['plan_id'],
                    'period' => $targetPeriod,
                    'cycle' => $cycle,
                    'amount' => $price,
                    'change_type' => ($t['status'] ?? '') === 'trial' ? 'new' : 'renew',
                    'extend_days' => $cycle === 'yearly' ? 365 : 30,
                    'due_date' => $dueDate,
                    'notes' => 'Terbit Otomatis Siklus Sewa (' . strtoupper((string) $cfg['billing_mode']) . ' • ' . $targetPeriod . ')',
                ]);
                $generated++;
                $details[] = "Invoice {$created['invoice_no']} terbit untuk {$t['company_name']} (JT {$dueDate})";
            }
        }

        if (!empty($cfg['late_fee_enabled']) && (float) ($cfg['late_fee_amount'] ?? 0) > 0) {
            $lfAmt = round((float) $cfg['late_fee_amount']);
            $overdueInvs = $this->landlord->query(
                "SELECT i.*, t.company_name FROM saas_invoices i
                 LEFT JOIN saas_tenants t ON t.id = i.tenant_id
                 WHERE i.status = 'unpaid' AND COALESCE(i.due_date, '') != '' AND i.due_date < :td AND COALESCE(i.late_fee, 0) <= 0",
                [':td' => $today]
            );
            foreach ($overdueInvs as $oi) {
                $newAmt = round((float) $oi['amount'] + $lfAmt);
                $noteSuffix = ' + Denda Terlambat Rp ' . number_format($lfAmt, 0, ',', '.');
                $this->landlord->update('saas_invoices', [
                    'late_fee' => $lfAmt,
                    'amount' => $newAmt,
                    'notes' => trim((string) ($oi['notes'] ?? '')) . $noteSuffix,
                ], 'id = :id', [':id' => (int) $oi['id']]);
                $lateFees++;
                $details[] = "Denda keterlambatan diterapkan ke {$oi['invoice_no']} ({$oi['company_name']})";
            }
        }

        if (!empty($cfg['auto_suspend_overdue'])) {
            foreach ($tenants as $t) {
                $exp = substr((string) ($t['expires_at'] ?? ''), 0, 10);
                // Trial tenants have 0 grace days (matching TenantContext::resolve); active tenants use graceCutoff
                $deadline = (($t['status'] ?? '') === 'trial') ? $today : $graceCutoff;
                if ($exp !== '' && $exp < $deadline) {
                    $this->landlord->update('saas_tenants', [
                        'status' => 'suspended',
                        'updated_at' => date('Y-m-d H:i:s'),
                    ], 'id = :id', [':id' => (int) $t['id']]);
                    $this->syncTenantRadiusSuspension($t, true, "Auto-Suspend expired {$exp}");
                    $suspended++;
                    $details[] = "Auto-Suspend {$t['company_name']} (expired {$exp}) + EXRadius dikunci";
                }
            }
        }

        // Ensure already-suspended/expired tenants also stay locked in FreeRADIUS (idempotent)
        $alreadyLockedRows = $this->landlord->query(
            "SELECT t.* FROM saas_tenants t WHERE t.status IN ('suspended', 'expired')"
        );
        foreach ($alreadyLockedRows as $st) {
            $this->syncTenantRadiusSuspension($st, true, 'Tenant berstatus ' . strtoupper((string) $st['status']));
        }

        $now = date('Y-m-d H:i:s');
        $cfg['last_automation_run_at'] = $now;
        $cfg['last_automation_summary'] = "{$generated} invoice terbit, {$lateFees} denda, {$suspended} auto-suspend";
        $this->writeJsonSetting('billing_cycle_config', $cfg);

        return [
            'invoices_generated' => $generated,
            'late_fees_applied' => $lateFees,
            'tenants_suspended' => $suspended,
            'run_at' => $now,
            'details' => $details,
        ];
    }

    private function connectTenantDbIfReady(array $tenant): ?Database
    {
        $slug = (string) ($tenant['slug'] ?? '');
        if ($slug === '' || $slug === 'default') {
            return null;
        }
        $tCfg = TenantContext::buildTenantDbConfig($this->baseDbCfg, $slug, $tenant);
        if (($tCfg['driver'] ?? 'sqlite') !== 'mysql') {
            $p = (string) ($tCfg['sqlite_path'] ?? '');
            if ($p === '' || !is_file($p)) {
                return null;
            }
        }
        try {
            $tDb = Database::createIsolatedConnection($tCfg, false);
            $tDb->queryOne('SELECT 1 FROM radcheck LIMIT 1');
            return $tDb;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Lock or restore FreeRADIUS (radcheck + CoA PoD disconnect) when a SaaS tenant is suspended or reactivated.
     */
    public function syncTenantRadiusSuspension(array $tenant, bool $suspend, string $reason = ''): array
    {
        $tDb = $this->connectTenantDbIfReady($tenant);
        if (!$tDb) {
            return ['synced' => false, 'reason' => 'tenant_db_unavailable'];
        }

        $lockFlag = '';
        try {
            $row = $tDb->queryOne("SELECT setting_value FROM settings WHERE setting_key = 'saas_radius_locked'");
            $lockFlag = (string) ($row['setting_value'] ?? '');
        } catch (\Throwable $e) {
            $lockFlag = '';
        }

        $radSvc = new RadiusService($tDb);
        $now = date('Y-m-d H:i:s');

        if ($suspend) {
            $openSessions = [];
            try {
                $openSessions = $tDb->query('SELECT radacctid, username FROM radacct WHERE acctstoptime IS NULL');
            } catch (\Throwable $e) {
                $openSessions = [];
            }

            if ($lockFlag === '1' && empty($openSessions)) {
                return ['synced' => true, 'mode' => 'already_locked', 'accounts_locked' => 0, 'sessions_disconnected' => 0];
            }

            $usernames = [];
            try {
                foreach ($tDb->query("SELECT pppoe_username, bonus_hotspot_enabled, bonus_hotspot_username FROM customers WHERE status != 'terminated'") as $c) {
                    $pu = trim((string) ($c['pppoe_username'] ?? ''));
                    if ($pu !== '') $usernames[strtolower($pu)] = $pu;
                    if (!empty($c['bonus_hotspot_enabled']) && !empty($c['bonus_hotspot_username'])) {
                        $bh = trim((string) $c['bonus_hotspot_username']);
                        if ($bh !== '') $usernames[strtolower($bh)] = $bh;
                    }
                }
            } catch (\Throwable $e) {}
            try {
                foreach ($tDb->query("SELECT code FROM vouchers WHERE status IN ('unused', 'active')") as $v) {
                    $vc = trim((string) ($v['code'] ?? ''));
                    if ($vc !== '') $usernames[strtolower($vc)] = $vc;
                }
            } catch (\Throwable $e) {}

            $lockedCnt = 0;
            foreach ($usernames as $u) {
                $tDb->execute("DELETE FROM radcheck WHERE LOWER(username) = LOWER(:u) AND attribute = 'Auth-Type'", [':u' => $u]);
                $tDb->insert('radcheck', ['username' => $u, 'attribute' => 'Auth-Type', 'op' => ':=', 'value' => 'Reject']);
                $lockedCnt++;
            }

            $discCnt = 0;
            foreach ($openSessions as $os) {
                try {
                    $radSvc->disconnectSession((int) $os['radacctid'], (string) ($os['username'] ?? ''), ['id' => 1, 'full_name' => 'SaaS Auto-Suspend']);
                    $discCnt++;
                } catch (\Throwable $e) {
                }
            }

            $this->upsertTenantSetting($tDb, 'saas_radius_locked', '1', $now);
            $this->upsertTenantSetting($tDb, 'saas_radius_lock_reason', $reason ?: 'Tenant Suspended / Expired', $now);
            return ['synced' => true, 'mode' => 'locked', 'accounts_locked' => $lockedCnt, 'sessions_disconnected' => $discCnt];
        }

        // Unsuspend / reactivate: remove Reject ONLY from active/isolated customers & valid vouchers
        $activeUsers = [];
        $suspendedUsers = [];
        try {
            foreach ($tDb->query('SELECT status, pppoe_username, bonus_hotspot_enabled, bonus_hotspot_username FROM customers') as $c) {
                $isActiveState = in_array((string) ($c['status'] ?? ''), ['active', 'isolated'], true);
                foreach (['pppoe_username', 'bonus_hotspot_username'] as $col) {
                    if ($col === 'bonus_hotspot_username' && empty($c['bonus_hotspot_enabled'])) continue;
                    $u = trim((string) ($c[$col] ?? ''));
                    if ($u === '') continue;
                    if ($isActiveState) $activeUsers[strtolower($u)] = $u;
                    else $suspendedUsers[strtolower($u)] = $u;
                }
            }
        } catch (\Throwable $e) {}
        try {
            foreach ($tDb->query('SELECT code, status FROM vouchers') as $v) {
                $vc = trim((string) ($v['code'] ?? ''));
                if ($vc === '') continue;
                if (in_array((string) ($v['status'] ?? ''), ['unused', 'active'], true)) {
                    $activeUsers[strtolower($vc)] = $vc;
                } else {
                    $suspendedUsers[strtolower($vc)] = $vc;
                }
            }
        } catch (\Throwable $e) {}

        $restoredCnt = 0;
        foreach ($activeUsers as $u) {
            $tDb->execute("DELETE FROM radcheck WHERE LOWER(username) = LOWER(:u) AND attribute = 'Auth-Type'", [':u' => $u]);
            $restoredCnt++;
        }
        foreach ($suspendedUsers as $u) {
            if (isset($activeUsers[strtolower($u)])) continue;
            $tDb->execute("DELETE FROM radcheck WHERE LOWER(username) = LOWER(:u) AND attribute = 'Auth-Type'", [':u' => $u]);
            $tDb->insert('radcheck', ['username' => $u, 'attribute' => 'Auth-Type', 'op' => ':=', 'value' => 'Reject']);
        }

        try {
            $radSvc->syncAccountsToRadius();
        } catch (\Throwable $e) {
        }
        $this->upsertTenantSetting($tDb, 'saas_radius_locked', '0', $now);
        $this->upsertTenantSetting($tDb, 'saas_radius_lock_reason', '', $now);
        return ['synced' => true, 'mode' => 'unlocked', 'accounts_restored' => $restoredCnt];
    }

    /**
     * Enforce tenant package max_online_users cap on active radacct sessions (via CoA PoD & session close).
     */
    public function enforceTenantOnlineQuota(array $tenant): array
    {
        $eff = TenantContext::applyEffectiveLimits($tenant);
        $maxOnline = (int) ($eff['max_online_users'] ?? 0);
        if ($maxOnline <= 0) {
            return ['checked' => true, 'limit' => 0, 'active' => 0, 'disconnected' => 0];
        }
        $tDb = $this->connectTenantDbIfReady($tenant);
        if (!$tDb) {
            return ['checked' => false, 'limit' => $maxOnline, 'active' => 0, 'disconnected' => 0];
        }
        $open = $tDb->query('SELECT radacctid, username FROM radacct WHERE acctstoptime IS NULL ORDER BY radacctid ASC');
        $total = count($open);
        if ($total <= $maxOnline) {
            return ['checked' => true, 'limit' => $maxOnline, 'active' => $total, 'disconnected' => 0];
        }

        $excess = array_slice($open, $maxOnline);
        $radSvc = new RadiusService($tDb);
        $disc = 0;
        foreach ($excess as $row) {
            try {
                $radSvc->disconnectSession((int) $row['radacctid'], (string) ($row['username'] ?? ''), ['id' => 1, 'full_name' => 'SaaS Online Cap']);
                $disc++;
            } catch (\Throwable $e) {
            }
        }
        return ['checked' => true, 'limit' => $maxOnline, 'active' => $total, 'disconnected' => $disc];
    }

    private function upsertTenantSetting(Database $tDb, string $key, string $val, string $now): void
    {
        try {
            $ex = $tDb->queryOne('SELECT setting_key FROM settings WHERE setting_key = :k', [':k' => $key]);
            if ($ex) {
                $tDb->update('settings', ['setting_value' => $val, 'updated_at' => $now], 'setting_key = :k', [':k' => $key]);
            } else {
                $tDb->insert('settings', ['setting_key' => $key, 'setting_value' => $val, 'setting_group' => 'saas', 'updated_at' => $now]);
            }
        } catch (\Throwable $e) {
        }
    }

    public static function defaultPgChannels(): array
    {
        return [
            ['code' => 'QRIS', 'name' => 'QRIS All E-Wallet & Mobile Banking', 'channel_type' => 'qris', 'fee_flat' => 750, 'fee_percent' => 0.7, 'is_active' => true],
            ['code' => 'BCAVA', 'name' => 'BCA Virtual Account', 'channel_type' => 'va', 'fee_flat' => 4500, 'fee_percent' => 0, 'is_active' => true],
            ['code' => 'BRIVA', 'name' => 'BRI Virtual Account', 'channel_type' => 'va', 'fee_flat' => 4000, 'fee_percent' => 0, 'is_active' => true],
            ['code' => 'MANDIRIVA', 'name' => 'Mandiri Virtual Account', 'channel_type' => 'va', 'fee_flat' => 4000, 'fee_percent' => 0, 'is_active' => true],
            ['code' => 'BNIVA', 'name' => 'BNI Virtual Account', 'channel_type' => 'va', 'fee_flat' => 4000, 'fee_percent' => 0, 'is_active' => true],
            ['code' => 'PERMATAVA', 'name' => 'Permata Virtual Account', 'channel_type' => 'va', 'fee_flat' => 4000, 'fee_percent' => 0, 'is_active' => false],
            ['code' => 'BSIVA', 'name' => 'BSI Virtual Account', 'channel_type' => 'va', 'fee_flat' => 4000, 'fee_percent' => 0, 'is_active' => false],
            ['code' => 'DANA', 'name' => 'DANA E-Wallet', 'channel_type' => 'ewallet', 'fee_flat' => 1000, 'fee_percent' => 1.5, 'is_active' => true],
            ['code' => 'OVO', 'name' => 'OVO / ShopeePay', 'channel_type' => 'ewallet', 'fee_flat' => 1000, 'fee_percent' => 1.8, 'is_active' => false],
            ['code' => 'ALFAMART', 'name' => 'Alfamart / Indomaret', 'channel_type' => 'retail', 'fee_flat' => 5000, 'fee_percent' => 0, 'is_active' => false],
        ];
    }

    public function getPaymentGatewayConfig(bool $maskSecrets = true): array
    {
        $defaults = [
            'pg_enabled' => true,
            'pg_provider' => 'tripay',
            'pg_mode' => 'sandbox',
            'pg_merchant_code' => '',
            'pg_api_key' => '',
            'pg_private_key' => '',
            'pg_expiry_hours' => 24,
            'pg_fee_bearer' => 'tenant',
            'auto_approve_pg' => true,
            'manual_transfer_enabled' => true,
            'manual_banks' => [
                [
                    'bank_name' => 'BCA',
                    'account_no' => '882-094-1120',
                    'account_name' => 'EXRadius Cloud Platform',
                    'is_active' => true,
                ],
            ],
            'channels' => self::defaultPgChannels(),
        ];

        $cfg = $this->readJsonSetting('payment_gateway_config', $defaults);
        $byCode = [];
        foreach (($cfg['channels'] ?? []) as $ch) {
            if (is_array($ch) && !empty($ch['code'])) {
                $byCode[strtoupper((string) $ch['code'])] = $ch;
            }
        }
        $mergedCh = [];
        foreach (self::defaultPgChannels() as $defCh) {
            $c = strtoupper($defCh['code']);
            $mergedCh[] = isset($byCode[$c]) ? array_merge($defCh, $byCode[$c]) : $defCh;
        }
        $cfg['channels'] = $mergedCh;

        if ($maskSecrets) {
            $apiRaw = (string) ($cfg['pg_api_key'] ?? '');
            $privRaw = (string) ($cfg['pg_private_key'] ?? '');
            $cfg['has_pg_api_key'] = $apiRaw !== '';
            $cfg['pg_api_key_masked'] = $this->maskSecret($apiRaw);
            $cfg['has_pg_private_key'] = $privRaw !== '';
            $cfg['pg_private_key_masked'] = $this->maskSecret($privRaw);
            $cfg['pg_api_key'] = '';
            $cfg['pg_private_key'] = '';
        }
        return $cfg;
    }

    public function savePaymentGatewayConfig(array $in): array
    {
        $cur = $this->getPaymentGatewayConfig(false);

        $cur['pg_enabled'] = array_key_exists('pg_enabled', $in) ? filter_var($in['pg_enabled'], FILTER_VALIDATE_BOOLEAN) : (bool) $cur['pg_enabled'];
        $cur['manual_transfer_enabled'] = array_key_exists('manual_transfer_enabled', $in)
            ? filter_var($in['manual_transfer_enabled'], FILTER_VALIDATE_BOOLEAN)
            : (bool) $cur['manual_transfer_enabled'];
        $cur['auto_approve_pg'] = array_key_exists('auto_approve_pg', $in)
            ? filter_var($in['auto_approve_pg'], FILTER_VALIDATE_BOOLEAN)
            : (bool) $cur['auto_approve_pg'];

        if (!$cur['pg_enabled'] && !$cur['manual_transfer_enabled']) {
            throw new \InvalidArgumentException('Minimal satu metode pembayaran (Payment Gateway atau Transfer Manual) harus aktif.');
        }

        $prov = strtolower(trim((string) ($in['pg_provider'] ?? $cur['pg_provider'])));
        if (!in_array($prov, ['tripay', 'midtrans', 'xendit', 'duitku'], true)) {
            $prov = 'tripay';
        }
        $cur['pg_provider'] = $prov;
        $cur['pg_mode'] = ((string) ($in['pg_mode'] ?? $cur['pg_mode'])) === 'production' ? 'production' : 'sandbox';
        $cur['pg_merchant_code'] = trim((string) ($in['pg_merchant_code'] ?? ($cur['pg_merchant_code'] ?? '')));
        $cur['pg_expiry_hours'] = max(1, min(168, (int) ($in['pg_expiry_hours'] ?? $cur['pg_expiry_hours'])));
        $cur['pg_fee_bearer'] = ((string) ($in['pg_fee_bearer'] ?? $cur['pg_fee_bearer'])) === 'owner' ? 'owner' : 'tenant';

        if (!empty($in['clear_pg_api_key'])) {
            $cur['pg_api_key'] = '';
        } elseif (array_key_exists('pg_api_key', $in)) {
            $v = trim((string) $in['pg_api_key']);
            if ($v !== '' && !str_contains($v, '••')) {
                $cur['pg_api_key'] = $v;
            }
        }
        if (!empty($in['clear_pg_private_key'])) {
            $cur['pg_private_key'] = '';
        } elseif (array_key_exists('pg_private_key', $in)) {
            $v = trim((string) $in['pg_private_key']);
            if ($v !== '' && !str_contains($v, '••')) {
                $cur['pg_private_key'] = $v;
            }
        }

        if (array_key_exists('channels', $in) && is_array($in['channels'])) {
            $submitted = [];
            foreach ($in['channels'] as $ch) {
                if (is_array($ch) && !empty($ch['code'])) {
                    $submitted[strtoupper(trim((string) $ch['code']))] = $ch;
                }
            }
            $newChannels = [];
            foreach (self::defaultPgChannels() as $defCh) {
                $code = strtoupper($defCh['code']);
                $src = $submitted[$code] ?? [];
                $newChannels[] = [
                    'code' => $code,
                    'name' => trim((string) ($src['name'] ?? $defCh['name'])) ?: $defCh['name'],
                    'channel_type' => (string) $defCh['channel_type'],
                    'fee_flat' => max(0, round((float) ($src['fee_flat'] ?? $defCh['fee_flat']))),
                    'fee_percent' => max(0, min(10, round((float) ($src['fee_percent'] ?? $defCh['fee_percent']), 2))),
                    'is_active' => array_key_exists('is_active', $src) ? filter_var($src['is_active'], FILTER_VALIDATE_BOOLEAN) : (bool) $defCh['is_active'],
                ];
            }
            $cur['channels'] = $newChannels;
        }

        if (array_key_exists('manual_banks', $in) && is_array($in['manual_banks'])) {
            $banks = [];
            foreach ($in['manual_banks'] as $b) {
                if (!is_array($b)) {
                    continue;
                }
                $bn = mb_substr(trim((string) ($b['bank_name'] ?? '')), 0, 50);
                $ano = mb_substr(trim((string) ($b['account_no'] ?? '')), 0, 50);
                $anm = mb_substr(trim((string) ($b['account_name'] ?? '')), 0, 100);
                if ($bn === '' && $ano === '') {
                    continue;
                }
                $banks[] = [
                    'bank_name' => $bn ?: 'Bank',
                    'account_no' => $ano,
                    'account_name' => $anm,
                    'is_active' => array_key_exists('is_active', $b) ? filter_var($b['is_active'], FILTER_VALIDATE_BOOLEAN) : true,
                ];
            }
            $cur['manual_banks'] = $banks;
        }

        $activeChannelCount = count(array_filter($cur['channels'], static fn (array $c): bool => !empty($c['is_active'])));
        if ($cur['pg_enabled'] && $activeChannelCount === 0) {
            throw new \InvalidArgumentException('Pilih minimal 1 channel Payment Gateway (misal QRIS / VA) jika Payment Gateway diaktifkan.');
        }

        $activeBankCount = count(array_filter($cur['manual_banks'], static fn (array $b): bool => !empty($b['is_active']) && trim((string) ($b['account_no'] ?? '')) !== ''));
        if ($cur['manual_transfer_enabled'] && $activeBankCount === 0) {
            throw new \InvalidArgumentException('Tambahkan minimal 1 rekening bank tujuan yang aktif jika Transfer Manual diaktifkan.');
        }

        if ($cur['pg_enabled'] && $cur['pg_mode'] === 'production') {
            if ($cur['pg_merchant_code'] === '' || $cur['pg_api_key'] === '' || $cur['pg_private_key'] === '') {
                throw new \InvalidArgumentException('Mode Production membutuhkan Merchant Code, API Key, dan Private/Server Key yang lengkap.');
            }
        }

        $this->writeJsonSetting('payment_gateway_config', $cur);
        return $this->getPaymentGatewayConfig(true);
    }

    public function testPaymentGatewayConfig(array $in = []): array
    {
        $cur = $this->getPaymentGatewayConfig(false);
        $prov = strtolower(trim((string) ($in['pg_provider'] ?? $cur['pg_provider'])));
        $mode = ((string) ($in['pg_mode'] ?? $cur['pg_mode'])) === 'production' ? 'production' : 'sandbox';
        $merchant = trim((string) ($in['pg_merchant_code'] ?? $cur['pg_merchant_code']));
        $apiKey = trim((string) ($in['pg_api_key'] ?? ''));
        if ($apiKey === '' || str_contains($apiKey, '••')) {
            $apiKey = (string) $cur['pg_api_key'];
        }
        $privKey = trim((string) ($in['pg_private_key'] ?? ''));
        if ($privKey === '' || str_contains($privKey, '••')) {
            $privKey = (string) $cur['pg_private_key'];
        }

        $channels = is_array($in['channels'] ?? null) ? $in['channels'] : $cur['channels'];
        $activeChannels = array_values(array_map(static fn (array $c): string => (string) $c['code'], array_filter($channels, static fn (array $c): bool => !empty($c['is_active']))));
        $banks = is_array($in['manual_banks'] ?? null) ? $in['manual_banks'] : $cur['manual_banks'];
        $activeBanks = count(array_filter($banks, static fn (array $b): bool => !empty($b['is_active']) && trim((string) ($b['account_no'] ?? '')) !== ''));

        $issues = [];
        if ($mode === 'production') {
            if ($merchant === '') $issues[] = 'Merchant Code / Client Key belum diisi.';
            if ($apiKey === '') $issues[] = 'API Key belum diisi.';
            if ($privKey === '') $issues[] = 'Private Key / Callback Token belum diisi.';
        }
        if (empty($activeChannels) && $activeBanks === 0) {
            $issues[] = 'Tidak ada channel Payment Gateway maupun rekening bank manual yang aktif.';
        }

        $ok = empty($issues);
        return [
            'ok' => $ok,
            'provider' => strtoupper($prov),
            'mode' => strtoupper($mode),
            'active_channels' => $activeChannels,
            'active_banks' => $activeBanks,
            'webhook_path' => "api.php?action=saas_pg_webhook&provider={$prov}",
            'message' => $ok
                ? "Konfigurasi {$prov} ({$mode}) VALID & siap melayani " . count($activeChannels) . " channel PG + {$activeBanks} rekening manual."
                : ('Konfigurasi belum lengkap: ' . implode(' ', $issues)),
        ];
    }

    public function handleSaasPgWebhook(string $provider, string $rawBody, array $headers = []): array
    {
        $pg = $this->getPaymentGatewayConfig(false);
        $prov = strtolower(trim($provider ?: $pg['pg_provider']));
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('Payload webhook JSON tidak valid.');
        }

        $normHeaders = [];
        foreach ($headers as $k => $v) {
            $normHeaders[strtolower((string) $k)] = (string) $v;
        }
        if (empty($normHeaders['x-callback-signature']) && !empty($_SERVER['HTTP_X_CALLBACK_SIGNATURE'])) {
            $normHeaders['x-callback-signature'] = (string) $_SERVER['HTTP_X_CALLBACK_SIGNATURE'];
        }
        if (empty($normHeaders['x-callback-token']) && !empty($_SERVER['HTTP_X_CALLBACK_TOKEN'])) {
            $normHeaders['x-callback-token'] = (string) $_SERVER['HTTP_X_CALLBACK_TOKEN'];
        }

        if (($pg['pg_mode'] ?? 'sandbox') === 'production') {
            $priv = (string) ($pg['pg_private_key'] ?? '');
            if ($prov === 'tripay') {
                $sig = $normHeaders['x-callback-signature'] ?? '';
                $expected = hash_hmac('sha256', $rawBody, $priv);
                if (!hash_equals($expected, $sig)) {
                    throw new \RuntimeException('Signature webhook Tripay tidak valid.', 403);
                }
            } elseif ($prov === 'xendit') {
                $tok = $normHeaders['x-callback-token'] ?? '';
                if ($priv === '' || !hash_equals($priv, $tok)) {
                    throw new \RuntimeException('Token webhook Xendit tidak valid.', 403);
                }
            } elseif ($prov === 'midtrans') {
                $oid = (string) ($payload['order_id'] ?? '');
                $sc = (string) ($payload['status_code'] ?? '');
                $ga = (string) ($payload['gross_amount'] ?? '');
                $expected = hash('sha512', $oid . $sc . $ga . $priv);
                if (!hash_equals($expected, (string) ($payload['signature_key'] ?? ''))) {
                    throw new \RuntimeException('Signature webhook Midtrans tidak valid.', 403);
                }
            } elseif ($prov === 'duitku') {
                $mc = (string) ($pg['pg_merchant_code'] ?? '');
                $amt = (string) ($payload['amount'] ?? '');
                $mo = (string) ($payload['merchantOrderId'] ?? '');
                $expected = md5($mc . $amt . $mo . $priv);
                if (!hash_equals($expected, (string) ($payload['signature'] ?? ''))) {
                    throw new \RuntimeException('Signature webhook Duitku tidak valid.', 403);
                }
            }
        }

        $ref = trim((string) ($payload['reference'] ?? ($payload['merchant_ref'] ?? ($payload['order_id'] ?? ($payload['merchantOrderId'] ?? ($payload['external_id'] ?? ''))))));
        if ($ref === '') {
            throw new \InvalidArgumentException('Referensi transaksi/invoice tidak ditemukan pada webhook.');
        }

        $inv = $this->landlord->queryOne(
            'SELECT * FROM saas_invoices WHERE pg_reference = :r1 OR invoice_no = :r2 LIMIT 1',
            [':r1' => $ref, ':r2' => $ref]
        );
        if (!$inv) {
            throw new \RuntimeException("Tagihan SaaS dengan referensi '{$ref}' tidak ditemukan.", 404);
        }

        $st = strtoupper(trim((string) ($payload['status'] ?? ($payload['transaction_status'] ?? ($payload['resultCode'] ?? 'PAID')))));
        if (in_array($st, ['PAID', 'SETTLEMENT', 'CAPTURE', 'SUCCEEDED', '00'], true)) {
            $res = $this->markInvoicePaid((int) $inv['id'], 'Webhook PG ' . strtoupper($prov) . ' (' . ($inv['pg_channel'] ?: 'ONLINE') . ')', $ref);
            return array_merge($res, ['webhook_verified' => true, 'provider' => $prov]);
        }

        return ['id' => (int) $inv['id'], 'status' => $inv['status'], 'webhook_status' => $st, 'message' => "Status webhook {$st} dicatat."];
    }

    private function inspectTenantUsage(array $tenant): array
    {
        try {
            $cfg = TenantContext::buildTenantDbConfig($this->baseDbCfg, (string) $tenant['slug'], $tenant);
            if ($this->landlord->driver() === 'sqlite' && !is_file((string) $cfg['sqlite_path'])) {
                return ['customers' => 0, 'pppoe' => 0, 'hotspot' => 0, 'vouchers' => 0, 'storage_accounts' => 0, 'online_users' => 0, 'routers' => 0, 'users' => 0, 'db_ready' => false];
            }
            $tDb = Database::createIsolatedConnection($cfg, false);
            return TenantContext::collectUsageCounts($tDb) + ['db_ready' => true];
        } catch (\Throwable $e) {
            return ['customers' => 0, 'pppoe' => 0, 'hotspot' => 0, 'vouchers' => 0, 'storage_accounts' => 0, 'online_users' => 0, 'routers' => 0, 'users' => 0, 'db_ready' => false];
        }
    }

    private function normalizePhoneDigits(string $raw): string
    {
        $digits = preg_replace('/[^0-9]/', '', $raw) ?? '';
        if (str_starts_with($digits, '0')) {
            $digits = '62' . substr($digits, 1);
        }
        return $digits;
    }

    private function buildRegistrationActivationUrl(string $token): string
    {
        $domCfg = $this->domainSvc->getConfig(false);
        $rootDomain = trim((string) ($domCfg['root_domain'] ?? ''));
        $proto = ($domCfg['protocol'] ?? 'https') === 'http' ? 'http' : 'https';
        if ($rootDomain !== '') {
            return "{$proto}://{$rootDomain}/?reg_token=" . urlencode($token) . '#daftar';
        }
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($host !== '') {
            $reqProto = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) ? 'https' : 'http';
            $scriptDir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
            return "{$reqProto}://{$host}{$scriptDir}/?reg_token=" . urlencode($token) . '#daftar';
        }
        return './?reg_token=' . urlencode($token) . '#daftar';
    }

    private function validateCandidateSlug(string $rawSlug, ?int $ignoreRegId = null): string
    {
        $slug = TenantContext::cleanSlug($rawSlug);
        $reserved = ['default', 'owner', 'admin', 'www', 'api', 'app', 'panel', 'localhost', 'mail', 'ftp'];
        if ($slug === '' || strlen($slug) < 3 || in_array($slug, $reserved, true)) {
            throw new \InvalidArgumentException('Subdomain / Slug minimal 3 huruf atau angka dan tidak boleh memakai nama sistem.');
        }
        $dupTenant = $this->landlord->queryOne('SELECT id FROM saas_tenants WHERE LOWER(slug) = LOWER(:s)', [':s' => $slug]);
        if ($dupTenant) {
            throw new \InvalidArgumentException("Subdomain '{$slug}' sudah terdaftar sebagai penyewa aktif. Pilih subdomain lain.");
        }
        $dupReg = $this->landlord->queryOne(
            "SELECT id, reg_code, phone, status FROM saas_registrations
             WHERE LOWER(desired_slug) = LOWER(:s) AND status IN ('pending', 'approved', 'completing') LIMIT 1",
            [':s' => $slug]
        );
        if ($dupReg && (int) $dupReg['id'] !== (int) $ignoreRegId) {
            throw new \InvalidArgumentException("Subdomain '{$slug}' sedang dalam antrean pendaftaran lain ({$dupReg['reg_code']}). Pilih subdomain lain atau cek status pendaftaran Anda.");
        }
        return $slug;
    }

    public function listRegistrations(): array
    {
        $rows = $this->landlord->query(
            "SELECT r.*, p.name AS plan_name, p.code AS plan_code, p.price_monthly, p.price_yearly,
                    t.slug AS tenant_slug, t.subdomain_url
             FROM saas_registrations r
             LEFT JOIN saas_plans p ON p.id = r.plan_id
             LEFT JOIN saas_tenants t ON t.id = r.approved_tenant_id
             ORDER BY CASE r.status WHEN 'pending' THEN 0 WHEN 'approved' THEN 1 WHEN 'completing' THEN 1 WHEN 'completed' THEN 2 ELSE 3 END, r.id DESC
             LIMIT 200"
        );
        foreach ($rows as &$r) {
            $r['activation_url'] = (($r['status'] ?? '') === 'approved' && !empty($r['approval_token']))
                ? $this->buildRegistrationActivationUrl((string) $r['approval_token'])
                : '';
        }
        unset($r);
        return $rows;
    }

    public function submitRegistrationRequest(array $in, string $ip = ''): array
    {
        $company = trim((string) ($in['company_name'] ?? ''));
        $owner = trim((string) ($in['owner_name'] ?? ''));
        $phone = trim((string) ($in['phone'] ?? ''));
        $email = trim((string) ($in['email'] ?? ''));
        $city = trim((string) ($in['city'] ?? ''));
        $notes = trim((string) ($in['notes'] ?? ''));
        $planId = (int) ($in['plan_id'] ?? 0);
        $cycle = in_array((string) ($in['billing_cycle'] ?? 'monthly'), ['monthly', 'yearly'], true)
            ? (string) $in['billing_cycle']
            : 'monthly';

        if ($company === '' || $owner === '') {
            throw new \InvalidArgumentException('Nama ISP / Perusahaan dan Nama Pemilik wajib diisi.');
        }
        $phoneDigits = $this->normalizePhoneDigits($phone);
        if (strlen($phoneDigits) < 8) {
            throw new \InvalidArgumentException('Nomor WhatsApp aktif wajib diisi minimal 8 digit.');
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Format alamat email tidak valid.');
        }

        $plan = $this->landlord->queryOne('SELECT * FROM saas_plans WHERE id = :id AND is_active = 1', [':id' => $planId]);
        if (!$plan) {
            $plan = $this->landlord->queryOne('SELECT * FROM saas_plans WHERE is_active = 1 ORDER BY id ASC LIMIT 1');
        }
        if (!$plan) {
            throw new \InvalidArgumentException('Paket sewa SaaS belum tersedia.');
        }

        $rawSlug = trim((string) ($in['desired_slug'] ?? ($in['slug'] ?? $company)));
        $slug = TenantContext::cleanSlug($rawSlug);

        // If the same phone already has a pending/approved registration for this slug, guide them cleanly
        $existingSame = $this->landlord->queryOne(
            "SELECT * FROM saas_registrations WHERE LOWER(desired_slug) = LOWER(:s) AND status IN ('pending', 'approved') LIMIT 1",
            [':s' => $slug]
        );
        if ($existingSame && $this->normalizePhoneDigits((string) $existingSame['phone']) === $phoneDigits) {
            throw new \InvalidArgumentException(
                "Pengajuan Anda dengan kode {$existingSame['reg_code']} sudah tercatat (status: "
                . strtoupper((string) $existingSame['status'])
                . "). Gunakan fitur Cek Status di bawah untuk melanjutkan."
            );
        }

        $slug = $this->validateCandidateSlug($slug);
        $regCode = 'REG-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
        $approvalToken = bin2hex(random_bytes(24));
        $now = date('Y-m-d H:i:s');

        $id = $this->landlord->insert('saas_registrations', [
            'reg_code' => $regCode,
            'approval_token' => $approvalToken,
            'plan_id' => (int) $plan['id'],
            'billing_cycle' => $cycle,
            'company_name' => $company,
            'desired_slug' => $slug,
            'owner_name' => $owner,
            'phone' => $phone,
            'email' => $email,
            'city' => $city,
            'notes' => $notes,
            'status' => 'pending',
            'reject_reason' => '',
            'reviewed_by' => '',
            'reviewed_at' => null,
            'approved_tenant_id' => null,
            'completed_at' => null,
            'ip_address' => substr($ip, 0, 60),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return [
            'id' => $id,
            'reg_code' => $regCode,
            'status' => 'pending',
            'company_name' => $company,
            'desired_slug' => $slug,
            'owner_name' => $owner,
            'phone' => $phone,
            'email' => $email,
            'city' => $city,
            'plan_id' => (int) $plan['id'],
            'plan_name' => $plan['name'],
            'billing_cycle' => $cycle,
            'created_at' => $now,
        ];
    }

    public function checkRegistrationStatus(array $in): array
    {
        $token = trim((string) ($in['token'] ?? ($in['reg_token'] ?? '')));
        $regCode = strtoupper(trim((string) ($in['reg_code'] ?? '')));
        $phone = $this->normalizePhoneDigits((string) ($in['phone'] ?? ''));

        $row = null;
        if ($token !== '') {
            $row = $this->landlord->queryOne(
                'SELECT r.*, p.name AS plan_name, p.code AS plan_code, t.slug AS tenant_slug, t.subdomain_url
                 FROM saas_registrations r
                 LEFT JOIN saas_plans p ON p.id = r.plan_id
                 LEFT JOIN saas_tenants t ON t.id = r.approved_tenant_id
                 WHERE r.approval_token = :tok LIMIT 1',
                [':tok' => $token]
            );
        } elseif ($regCode !== '' && $phone !== '') {
            $cand = $this->landlord->queryOne(
                'SELECT r.*, p.name AS plan_name, p.code AS plan_code, t.slug AS tenant_slug, t.subdomain_url
                 FROM saas_registrations r
                 LEFT JOIN saas_plans p ON p.id = r.plan_id
                 LEFT JOIN saas_tenants t ON t.id = r.approved_tenant_id
                 WHERE UPPER(r.reg_code) = :rc LIMIT 1',
                [':rc' => $regCode]
            );
            if ($cand && $this->normalizePhoneDigits((string) ($cand['phone'] ?? '')) === $phone) {
                $row = $cand;
            }
        } else {
            throw new \InvalidArgumentException('Masukkan Kode Pengajuan dan Nomor WhatsApp (atau buka link persetujuan dari Admin Owner).');
        }

        if (!$row) {
            throw new \InvalidArgumentException('Data pengajuan tidak ditemukan atau Nomor WhatsApp tidak cocok.');
        }

        // Release stale completing lock older than 120 seconds
        if (($row['status'] ?? '') === 'completing' && strtotime((string) ($row['updated_at'] ?? '')) < (time() - 120)) {
            $this->landlord->update('saas_registrations', [
                'status' => 'approved',
                'updated_at' => date('Y-m-d H:i:s'),
            ], 'id = :id', [':id' => (int) $row['id']]);
            $row['status'] = 'approved';
        }

        $st = (string) ($row['status'] ?? 'pending');
        $out = [
            'reg_code' => $row['reg_code'],
            'status' => $st,
            'company_name' => $row['company_name'],
            'desired_slug' => $row['desired_slug'],
            'plan_id' => (int) $row['plan_id'],
            'plan_name' => $row['plan_name'] ?? '-',
            'plan_code' => $row['plan_code'] ?? '',
            'billing_cycle' => $row['billing_cycle'] ?? 'monthly',
            'created_at' => $row['created_at'],
            'reviewed_at' => $row['reviewed_at'] ?? null,
            'reject_reason' => $st === 'rejected' ? (string) ($row['reject_reason'] ?? '') : '',
        ];

        // Prefill payload & approval_token are ONLY returned once Admin Owner has approved
        if ($st === 'approved') {
            $out['approval_token'] = (string) $row['approval_token'];
            $out['owner_name'] = (string) $row['owner_name'];
            $out['phone'] = (string) $row['phone'];
            $out['email'] = (string) ($row['email'] ?? '');
            $out['city'] = (string) ($row['city'] ?? '');
        } elseif ($st === 'completed') {
            $slug = (string) ($row['tenant_slug'] ?: $row['desired_slug']);
            $out['slug'] = $slug;
            $out['subdomain_url'] = (string) ($row['subdomain_url'] ?? '');
            $out['preview_url'] = './?tenant=' . urlencode($slug);
            $out['completed_at'] = $row['completed_at'] ?? null;
        }

        return $out;
    }

    public function approveRegistration(int $id, array $in, string $reviewer = 'Admin Owner'): array
    {
        $row = $this->landlord->queryOne('SELECT * FROM saas_registrations WHERE id = :id LIMIT 1', [':id' => $id]);
        if (!$row) {
            throw new \RuntimeException('Data pengajuan pendaftaran tidak ditemukan.');
        }
        if (($row['status'] ?? '') === 'completed') {
            throw new \InvalidArgumentException('Pengajuan ini sudah diaktifkan menjadi workspace.');
        }

        $planId = !empty($in['plan_id']) ? (int) $in['plan_id'] : (int) $row['plan_id'];
        $plan = $this->landlord->queryOne('SELECT * FROM saas_plans WHERE id = :id AND is_active = 1', [':id' => $planId]);
        if (!$plan) {
            throw new \InvalidArgumentException('Paket sewa SaaS yang dipilih tidak valid / nonaktif.');
        }

        $cycle = in_array((string) ($in['billing_cycle'] ?? $row['billing_cycle']), ['monthly', 'yearly'], true)
            ? (string) ($in['billing_cycle'] ?? $row['billing_cycle'])
            : (string) $row['billing_cycle'];
        $desiredSlug = trim((string) ($in['slug'] ?? ($in['desired_slug'] ?? $row['desired_slug'])));
        $cleanSlug = $this->validateCandidateSlug($desiredSlug, $id);
        $now = date('Y-m-d H:i:s');

        if (!empty($in['provision_now'])) {
            $prevStatus = (string) ($row['status'] ?? 'pending');
            $locked = $this->landlord->execute(
                "UPDATE saas_registrations SET status = 'completing', updated_at = :now WHERE id = :id AND status IN ('pending', 'approved', 'rejected')",
                [':now' => $now, ':id' => $id]
            );
            if ($locked !== 1) {
                throw new \InvalidArgumentException('Pengajuan sedang diproses atau sudah diaktifkan.');
            }

            try {
                $company = trim((string) ($in['company_name'] ?? '')) ?: (string) $row['company_name'];
                $owner = trim((string) ($in['owner_name'] ?? '')) ?: (string) $row['owner_name'];
                $phone = trim((string) ($in['phone'] ?? '')) ?: (string) $row['phone'];
                $email = array_key_exists('email', $in) ? trim((string) $in['email']) : (string) ($row['email'] ?? '');
                $adminUser = trim((string) ($in['admin_username'] ?? 'admin')) ?: 'admin';
                $adminPass = (string) ($in['admin_password'] ?? '');
                $initStatus = in_array((string) ($in['status'] ?? 'trial'), ['trial', 'active'], true)
                    ? (string) ($in['status'] ?? 'trial')
                    : 'trial';

                $res = $this->saveTenant([
                    'id' => 0,
                    'plan_id' => $planId,
                    'billing_cycle' => $cycle,
                    'company_name' => $company,
                    'slug' => $cleanSlug,
                    'owner_name' => $owner,
                    'phone' => $phone,
                    'email' => $email,
                    'admin_username' => $adminUser,
                    'admin_password' => $adminPass,
                    'status' => $initStatus,
                    'create_invoice' => !empty($in['create_invoice']),
                    'mark_paid' => !empty($in['mark_paid']),
                    'notes' => trim("Dari pengajuan {$row['reg_code']} (disetujui {$reviewer})"),
                ]);

                $doneAt = date('Y-m-d H:i:s');
                $this->landlord->update('saas_registrations', [
                    'plan_id' => $planId,
                    'billing_cycle' => $cycle,
                    'company_name' => $company,
                    'desired_slug' => $res['slug'],
                    'owner_name' => $owner,
                    'phone' => $phone,
                    'email' => $email,
                    'status' => 'completed',
                    'reject_reason' => '',
                    'reviewed_by' => $reviewer,
                    'reviewed_at' => $doneAt,
                    'approved_tenant_id' => (int) $res['id'],
                    'completed_at' => $doneAt,
                    'updated_at' => $doneAt,
                ], 'id = :id', [':id' => $id]);

                return array_merge($res, [
                    'reg_code' => $row['reg_code'],
                    'reg_status' => 'completed',
                    'plan_id' => $planId,
                    'plan_name' => $plan['name'],
                    'billing_cycle' => $cycle,
                    'owner_name' => $owner,
                    'phone' => $phone,
                    'email' => $email,
                    'message' => "Pengajuan {$row['reg_code']} disetujui & workspace '{$res['slug']}' berhasil diaktifkan!",
                ]);
            } catch (\Throwable $e) {
                $this->landlord->update('saas_registrations', [
                    'status' => in_array($prevStatus, ['pending', 'approved', 'rejected'], true) ? $prevStatus : 'pending',
                    'updated_at' => date('Y-m-d H:i:s'),
                ], 'id = :id', [':id' => $id]);
                throw $e;
            }
        }

        $this->landlord->update('saas_registrations', [
            'plan_id' => $planId,
            'billing_cycle' => $cycle,
            'desired_slug' => $cleanSlug,
            'status' => 'approved',
            'reject_reason' => '',
            'reviewed_by' => $reviewer,
            'reviewed_at' => $now,
            'updated_at' => $now,
        ], 'id = :id', [':id' => $id]);

        $activationUrl = $this->buildRegistrationActivationUrl((string) $row['approval_token']);
        return [
            'id' => $id,
            'reg_code' => $row['reg_code'],
            'status' => 'approved',
            'plan_id' => $planId,
            'plan_name' => $plan['name'],
            'billing_cycle' => $cycle,
            'desired_slug' => $cleanSlug,
            'company_name' => $row['company_name'],
            'owner_name' => $row['owner_name'],
            'phone' => $row['phone'],
            'activation_url' => $activationUrl,
            'message' => "Pengajuan {$row['reg_code']} ({$row['company_name']}) disetujui! Pendaftar kini dapat melengkapi form pembuatan database.",
        ];
    }

    public function rejectRegistration(int $id, string $reason = '', string $reviewer = 'Admin Owner'): array
    {
        $row = $this->landlord->queryOne('SELECT * FROM saas_registrations WHERE id = :id LIMIT 1', [':id' => $id]);
        if (!$row) {
            throw new \RuntimeException('Data pengajuan pendaftaran tidak ditemukan.');
        }
        if (($row['status'] ?? '') === 'completed') {
            throw new \InvalidArgumentException('Tidak dapat menolak pengajuan yang sudah aktif menjadi workspace.');
        }
        $now = date('Y-m-d H:i:s');
        $cleanReason = trim($reason) !== '' ? trim($reason) : 'Pengajuan belum memenuhi verifikasi Admin Owner.';
        $this->landlord->update('saas_registrations', [
            'status' => 'rejected',
            'reject_reason' => $cleanReason,
            'reviewed_by' => $reviewer,
            'reviewed_at' => $now,
            'updated_at' => $now,
        ], 'id = :id', [':id' => $id]);

        return [
            'id' => $id,
            'reg_code' => $row['reg_code'],
            'status' => 'rejected',
            'message' => "Pengajuan {$row['reg_code']} ditolak.",
        ];
    }

    public function deleteRegistration(int $id): void
    {
        $row = $this->landlord->queryOne('SELECT id, reg_code FROM saas_registrations WHERE id = :id LIMIT 1', [':id' => $id]);
        if (!$row) {
            throw new \RuntimeException('Data pengajuan pendaftaran tidak ditemukan.');
        }
        $this->landlord->execute('DELETE FROM saas_registrations WHERE id = :id', [':id' => $id]);
    }

    public function completeApprovedRegistration(array $in): array
    {
        $token = trim((string) ($in['approval_token'] ?? ''));
        if ($token === '') {
            throw new \InvalidArgumentException('Pendaftaran wajib melalui persetujuan Admin Owner terlebih dahulu.');
        }

        $reg = $this->landlord->queryOne('SELECT * FROM saas_registrations WHERE approval_token = :tok LIMIT 1', [':tok' => $token]);
        if (!$reg) {
            throw new \InvalidArgumentException('Token persetujuan pendaftaran tidak valid atau kedaluwarsa.');
        }

        $st = (string) ($reg['status'] ?? '');
        if ($st === 'pending') {
            throw new \InvalidArgumentException('Pengajuan Anda masih menunggu persetujuan Admin Owner.');
        }
        if ($st === 'rejected') {
            throw new \InvalidArgumentException('Pengajuan ini ditolak oleh Admin Owner: ' . ($reg['reject_reason'] ?: 'Hubungi Admin Owner.'));
        }
        if ($st === 'completed') {
            throw new \InvalidArgumentException('Workspace untuk pengajuan ini sudah pernah dibuat. Silakan langsung login ke workspace Anda.');
        }

        $now = date('Y-m-d H:i:s');
        if ($st === 'completing') {
            if (strtotime((string) ($reg['updated_at'] ?? '')) >= (time() - 60)) {
                throw new \InvalidArgumentException('Aktivasi workspace sedang diproses, harap tunggu sebentar.');
            }
            $this->landlord->update('saas_registrations', ['status' => 'approved', 'updated_at' => $now], 'id = :id', [':id' => (int) $reg['id']]);
        }

        $locked = $this->landlord->execute(
            "UPDATE saas_registrations SET status = 'completing', updated_at = :now WHERE id = :id AND status = 'approved'",
            [':now' => $now, ':id' => (int) $reg['id']]
        );
        if ($locked !== 1) {
            throw new \InvalidArgumentException('Status persetujuan telah berubah atau sedang diproses.');
        }

        try {
            // Enforce Admin-Owner-approved plan & cycle while allowing confirmed/prefilled contact & admin credentials
            $payload = [
                'id' => 0,
                'status' => 'trial',
                'plan_id' => (int) $reg['plan_id'],
                'billing_cycle' => (string) $reg['billing_cycle'],
                'company_name' => trim((string) ($in['company_name'] ?? '')) ?: (string) $reg['company_name'],
                'slug' => trim((string) ($in['slug'] ?? '')) ?: (string) $reg['desired_slug'],
                'owner_name' => trim((string) ($in['owner_name'] ?? '')) ?: (string) $reg['owner_name'],
                'phone' => trim((string) ($in['phone'] ?? '')) ?: (string) $reg['phone'],
                'email' => array_key_exists('email', $in) ? trim((string) $in['email']) : (string) ($reg['email'] ?? ''),
                'admin_username' => trim((string) ($in['admin_username'] ?? 'admin')) ?: 'admin',
                'admin_password' => (string) ($in['admin_password'] ?? ''),
                'notes' => trim("Dari pengajuan disetujui {$reg['reg_code']} oleh {$reg['reviewed_by']}"),
            ];
            $res = $this->saveTenant($payload);

            $doneAt = date('Y-m-d H:i:s');
            $this->landlord->update('saas_registrations', [
                'status' => 'completed',
                'desired_slug' => $res['slug'],
                'approved_tenant_id' => (int) $res['id'],
                'completed_at' => $doneAt,
                'updated_at' => $doneAt,
            ], 'id = :id', [':id' => (int) $reg['id']]);

            $res['reg_code'] = $reg['reg_code'];
            return $res;
        } catch (\Throwable $e) {
            // Release lock back to 'approved' so user can fix input validation and retry cleanly
            $this->landlord->update('saas_registrations', [
                'status' => 'approved',
                'updated_at' => date('Y-m-d H:i:s'),
            ], 'id = :id', [':id' => (int) $reg['id']]);
            throw $e;
        }
    }
}
