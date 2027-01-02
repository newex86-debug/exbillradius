<?php
namespace App\Core;

class Auth
{
    private Database $db;
    private ?array $roleMatrixCache = null;
    private ?array $currentActor = null;

    public const MODULE_CATALOG = [
        'dashboard' => 'Dashboard / Command Center',
        'crm'       => 'Pelanggan, Monitor, PSB & Tiket',
        'billing'   => 'Tagihan, Setoran & Siklus',
        'finance'   => 'Buku Kas, Gateway & Pajak',
        'hr'        => 'SDM, Gaji, Insentif & BPJS',
        'hotspot'   => 'Hotspot, Voucher, Mitra & Kas',
        'network'   => 'EXRadius, Router, OLT & FTTH',
        'master'    => 'POP / Cabang & Master Data',
        'settings'  => 'Pengaturan, Staff, Role & Audit',
        'saas'      => 'Sewa SaaS / Langganan Cloud',
        'money'     => 'Tampil Nominal Uang (Rp)',
    ];

    public const DEFAULT_ROLES = [
        'superadmin' => [
            'label'   => 'Superadmin',
            'desc'    => 'Akses penuh seluruh modul pusat, semua cabang POP, manajemen role & platform SaaS.',
            'badge'   => 'danger',
            'locked'  => true,
            'modules' => ['dashboard', 'crm', 'billing', 'finance', 'hr', 'hotspot', 'network', 'master', 'settings', 'saas', 'money'],
        ],
        'admin' => [
            'label'   => 'Admin Billing',
            'desc'    => 'Operasional menyeluruh pelanggan, tagihan, voucher, jaringan, SDM, cabang & pengaturan non-superadmin.',
            'badge'   => 'info',
            'locked'  => false,
            'modules' => ['dashboard', 'crm', 'billing', 'finance', 'hr', 'hotspot', 'network', 'master', 'settings', 'saas', 'money'],
        ],
        'noc' => [
            'label'   => 'NOC Engineer',
            'desc'    => 'Kelola Router MikroTik, EXRadius, Remote OLT, ODP & Peta FTTH, Monitor Pelanggan & Tiket SLA.',
            'badge'   => 'purple',
            'locked'  => false,
            'modules' => ['dashboard', 'crm', 'network', 'master', 'money'],
        ],
        'finance' => [
            'label'   => 'Finance / Kasir',
            'desc'    => 'Kelola Tagihan, Validasi Setoran, Buku Kas, Payment Gateway, Pajak, Payroll & Keuangan Mitra.',
            'badge'   => 'success',
            'locked'  => false,
            'modules' => ['dashboard', 'billing', 'finance', 'hr', 'hotspot', 'money'],
        ],
        'collector' => [
            'label'   => 'Collector / Penagih',
            'desc'    => 'Terima setoran pelanggan & kasbon reseller di lapangan serta cek lokasi & status tunggakan.',
            'badge'   => 'warning',
            'locked'  => false,
            'modules' => ['dashboard', 'crm', 'billing', 'hotspot', 'network', 'money'],
        ],
        'sales' => [
            'label'   => 'Sales / Marketing',
            'desc'    => 'Input prospek & booking PSB pelanggan baru, pantau pemasangan, serta kelola POS voucher & mitra.',
            'badge'   => 'info',
            'locked'  => false,
            'modules' => ['dashboard', 'crm', 'hotspot', 'money'],
        ],
        'technician' => [
            'label'   => 'Teknisi Lapangan',
            'desc'    => 'Tangani survey/instalasi PSB, tiket gangguan SLA, ODP/Radar Tikor & diagnosa redaman OLT.',
            'badge'   => 'warning',
            'locked'  => false,
            'modules' => ['dashboard', 'crm', 'network', 'money'],
        ],
        'cs' => [
            'label'   => 'Customer Service',
            'desc'    => 'Layani pendaftaran pelanggan, antrean booking PSB, tiket gangguan, cek tagihan & POS voucher.',
            'badge'   => 'info',
            'locked'  => false,
            'modules' => ['dashboard', 'crm', 'billing', 'hotspot', 'money'],
        ],
        'koordinator' => [
            'label'   => 'Koordinator Wilayah',
            'desc'    => 'Koordinator area/POP untuk pantau pelanggan, status tagihan, PSB, tiket SLA & jaringan (nominal uang disembunyikan secara default).',
            'badge'   => 'purple',
            'locked'  => false,
            'modules' => ['dashboard', 'crm', 'network', 'master'],
        ],
    ];

    public function __construct(Database $db)
    {
        $this->db = $db;
        self::startSessionSafe(TenantContext::sessionName());
    }

    public static function startSessionSafe(string $sessionName): void
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @ini_set('session.use_strict_mode', '1');
            @ini_set('session.cookie_httponly', '1');
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https')
                || ((int) ($_SERVER['SERVER_PORT'] ?? 80) === 443);
            session_set_cookie_params([
                'lifetime' => 0,
                'path'     => '/',
                'secure'   => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_name($sessionName);
            session_start();
        }
    }

    public function getRoleMatrix(): array
    {
        if ($this->roleMatrixCache !== null) {
            return $this->roleMatrixCache;
        }
        $overrides = [];
        try {
            $row = $this->db->queryOne("SELECT setting_value FROM settings WHERE setting_key = 'rbac_role_permissions' LIMIT 1");
            if ($row && !empty($row['setting_value'])) {
                $decoded = json_decode((string) $row['setting_value'], true);
                if (is_array($decoded)) {
                    $overrides = $decoded;
                }
            }
        } catch (\Throwable $e) {
            $overrides = [];
        }

        $validMods = array_keys(self::MODULE_CATALOG);
        $hasCapsV2 = !empty($overrides['_caps_v2']);
        $matrix = [];
        foreach (self::DEFAULT_ROLES as $roleKey => $meta) {
            $mods = $meta['modules'];
            if (empty($meta['locked']) && isset($overrides[$roleKey]) && is_array($overrides[$roleKey])) {
                $filtered = array_values(array_unique(array_intersect(array_map('strval', $overrides[$roleKey]), $validMods)));
                if (!in_array('dashboard', $filtered, true)) {
                    array_unshift($filtered, 'dashboard');
                }
                if (!$hasCapsV2 && $roleKey !== 'koordinator' && in_array('money', $meta['modules'], true) && !in_array('money', $filtered, true)) {
                    $filtered[] = 'money';
                }
                $mods = $filtered;
            }
            $matrix[$roleKey] = array_merge($meta, [
                'role'       => $roleKey,
                'modules'    => $mods,
                'is_custom'  => empty($meta['locked']) && isset($overrides[$roleKey]),
            ]);
        }
        $this->roleMatrixCache = $matrix;
        return $matrix;
    }

    public function saveRoleMatrix(array $input, bool $resetDefault = false): array
    {
        $now = date('Y-m-d H:i:s');
        if ($resetDefault) {
            $this->db->execute("DELETE FROM settings WHERE setting_key = 'rbac_role_permissions'");
            $this->roleMatrixCache = null;
            return $this->getRoleMatrix();
        }

        $validMods = array_keys(self::MODULE_CATALOG);
        $clean = [];
        foreach (self::DEFAULT_ROLES as $roleKey => $meta) {
            if (!empty($meta['locked'])) {
                continue;
            }
            if (isset($input[$roleKey]) && is_array($input[$roleKey])) {
                $mods = array_values(array_unique(array_intersect(array_map('strval', $input[$roleKey]), $validMods)));
                if (!in_array('dashboard', $mods, true)) {
                    array_unshift($mods, 'dashboard');
                }
                $clean[$roleKey] = $mods;
            }
        }
        $clean['_caps_v2'] = true;
        $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ex = $this->db->queryOne("SELECT setting_key FROM settings WHERE setting_key = 'rbac_role_permissions'");
        if ($ex) {
            $this->db->update('settings', ['setting_value' => $json, 'updated_at' => $now], "setting_key = 'rbac_role_permissions'");
        } else {
            $this->db->insert('settings', [
                'setting_key'   => 'rbac_role_permissions',
                'setting_value' => $json,
                'setting_group' => 'security',
                'updated_at'    => $now,
            ]);
        }
        $this->roleMatrixCache = null;
        return $this->getRoleMatrix();
    }

    /** @return list<string> */
    public function resolveUserPermissions(array $user): array
    {
        $role = strtolower(trim((string) ($user['role'] ?? '')));
        $matrix = $this->getRoleMatrix();
        if ($role === 'superadmin') {
            return array_keys(self::MODULE_CATALOG);
        }
        if (isset($matrix[$role])) {
            return $matrix[$role]['modules'];
        }
        return ['dashboard'];
    }

    public function canViewMoney(?array $user = null): bool
    {
        $target = $user ?? $this->currentActor ?? $this->user();
        if (!$target) {
            return false;
        }
        $role = strtolower(trim((string) ($target['role'] ?? '')));
        if ($role === 'superadmin') {
            return true;
        }
        $perms = $target['permissions'] ?? $this->resolveUserPermissions($target);
        return in_array('money', $perms, true);
    }

    private function decorateUser(array $user): array
    {
        $role = strtolower(trim((string) ($user['role'] ?? '')));
        $matrix = $this->getRoleMatrix();
        $user['permissions'] = $this->resolveUserPermissions($user);
        $user['role_label'] = $matrix[$role]['label'] ?? ucfirst($role ?: 'Staff');
        $user['can_view_money'] = $this->canViewMoney($user);
        return $user;
    }

    public static function actionToModule(string $action): ?string
    {
        if (in_array($action, [
            'health', 'auth_login', 'auth_me', 'auth_logout', 'nav_badges', 'dashboard',
            'pops', 'packages', 'odps', 'router_resources', 'master_references',
            'branding_get', 'system_guide', 'whatsapp_send',
            'saas_subscription_status', 'saas_public_plans', 'saas_public_register',
            'saas_registration_submit', 'saas_registration_status',
            'portal_login', 'portal_logout', 'portal_dashboard', 'portal_pay', 'portal_upload_proof', 'portal_ticket',
            'pg_public_channels', 'pg_public_create', 'pg_public_status', 'pg_public_simulate',
            'hotspot_portal_catalog', 'hotspot_portal_buy',
            'booking_public_catalog', 'booking_public_create', 'booking_public_track',
            'roles_matrix',
        ], true)) {
            return null;
        }
        if (str_starts_with($action, 'billing_stop_')) return 'crm';
        if (str_starts_with($action, 'customer') || str_starts_with($action, 'booking') || str_starts_with($action, 'ticket')) return 'crm';
        if (str_starts_with($action, 'invoice') || str_starts_with($action, 'promise_') || str_starts_with($action, 'auto_isolir') || str_starts_with($action, 'cycle_') || str_starts_with($action, 'billing_')) return 'billing';
        if (str_starts_with($action, 'finance') || str_starts_with($action, 'global_cashbook') || str_starts_with($action, 'cash_') || str_starts_with($action, 'cashbook_') || str_starts_with($action, 'tax_') || str_starts_with($action, 'expense_') || str_starts_with($action, 'pg_') || $action === 'export_csv') return 'finance';
        if (str_starts_with($action, 'payroll')) return 'hr';
        if (str_starts_with($action, 'voucher') || str_starts_with($action, 'reseller') || str_starts_with($action, 'biller')) return 'hotspot';
        if (str_starts_with($action, 'radius') || str_starts_with($action, 'router') || str_starts_with($action, 'olt_') || str_starts_with($action, 'odp') || str_starts_with($action, 'radar') || str_starts_with($action, 'ftth')) return 'network';
        if (str_starts_with($action, 'master_') || str_starts_with($action, 'pop_') || str_starts_with($action, 'package_')) return 'master';
        if (in_array($action, ['settings', 'settings_save', 'branding_save', 'branding_upload', 'branding_delete', 'branding_copy_to_invoice', 'user_create', 'user_toggle_active', 'user_update_role', 'roles_matrix_save'], true)) return 'settings';
        if (str_starts_with($action, 'saas_')) return 'saas';
        return null;
    }

    public function requireActionPermission(array $actor, string $action): void
    {
        if (($actor['role'] ?? '') === 'superadmin') {
            return;
        }
        $module = self::actionToModule($action);
        if ($module === null) {
            return;
        }
        $perms = $actor['permissions'] ?? $this->resolveUserPermissions($actor);
        if (!in_array($module, $perms, true)) {
            $modLabel = self::MODULE_CATALOG[$module] ?? ucfirst($module);
            Response::error("Akses ditolak: Role Anda tidak memiliki izin pada modul {$modLabel}.", 403);
        }
    }

    public function login(string $username, string $password): ?array
    {
        $user = $this->db->queryOne(
            'SELECT * FROM users WHERE (username = :u OR email = :u2) AND is_active = 1 LIMIT 1',
            [':u' => trim($username), ':u2' => trim($username)]
        );
        if (!$user || !password_verify($password, $user['password_hash'])) {
            return null;
        }

        $this->db->update('users', ['last_login' => date('Y-m-d H:i:s')], 'id = :id', [':id' => $user['id']]);
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            @session_regenerate_id(true);
        }
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['role'] = $user['role'];

        $this->audit((int) $user['id'], $user['full_name'], 'AUTH_LOGIN', 'Login berhasil ke VizBill Console');
        unset($user['password_hash']);
        $this->currentActor = $this->decorateUser($user);
        return $this->currentActor;
    }

    public function logout(): void
    {
        if (!empty($_SESSION['user_id'])) {
            $u = $this->user();
            if ($u) {
                $this->audit((int) $u['id'], $u['full_name'], 'AUTH_LOGOUT', 'Logout dari sistem');
            }
        }
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public function user(): ?array
    {
        if (empty($_SESSION['user_id'])) {
            return null;
        }
        $user = $this->db->queryOne(
            'SELECT u.id, u.username, u.full_name, u.email, u.role, u.phone, u.avatar_color, u.pop_id, u.is_active, u.last_login, u.created_at,
                    p.code AS pop_code, p.name AS pop_name
             FROM users u
             LEFT JOIN pops p ON p.id = u.pop_id
             WHERE u.id = :id AND u.is_active = 1',
            [':id' => (int) $_SESSION['user_id']]
        );
        $this->currentActor = $user ? $this->decorateUser($user) : null;
        return $this->currentActor;
    }

    /**
     * Resolve effective POP scope for the current request:
     * - Branch users (pop_id set & non-superadmin) are strictly locked to their POP.
     * - HQ / Superadmin users may filter by ?pop_id=N or view all POPs (null).
     */
    public function resolvePopScope(array $actor): ?int
    {
        if (!empty($actor['pop_id']) && ($actor['role'] ?? '') !== 'superadmin') {
            return (int) $actor['pop_id'];
        }
        $req = isset($_GET['pop_id']) ? (int) $_GET['pop_id'] : 0;
        return $req > 0 ? $req : null;
    }

    public function requireAuth(array $roles = []): array
    {
        $user = $this->user();
        if (!$user) {
            Response::error('Sesi berakhir atau belum login. Silakan masuk kembali.', 401);
        }
        $this->requireRole($user, $roles);
        return $user;
    }

    public function requireRole(array $actor, array $roles = []): void
    {
        $role = (string) ($actor['role'] ?? '');
        if (!empty($roles) && !in_array($role, $roles, true) && $role !== 'superadmin') {
            Response::error('Anda tidak memiliki izin akses untuk tindakan ini.', 403);
        }
    }

    public function audit(?int $userId, string $actorName, string $action, string $details, ?string $entityType = null, ?int $entityId = null): void
    {
        try {
            $this->db->insert('audit_logs', [
                'user_id'     => $userId,
                'actor_name'  => $actorName,
                'action'      => $action,
                'entity_type' => $entityType,
                'entity_id'   => $entityId,
                'details'     => $details,
                'ip_address'  => RateLimiter::clientIp(),
                'created_at'  => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // Non-blocking audit logging
        }
    }
}
