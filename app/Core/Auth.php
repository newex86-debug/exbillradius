<?php
namespace App\Core;

class Auth
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            $sessName = TenantContext::sessionName();
            session_name($sessName);
            session_start();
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
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['staff_auth_stamp'] = self::credentialStamp($user);

        $this->audit((int) $user['id'], $user['full_name'], 'AUTH_LOGIN', 'Login berhasil ke VizBill Console');
        unset($user['password_hash']);
        return $user;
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
            'SELECT u.id, u.username, u.full_name, u.email, u.role, u.phone, u.avatar_color, u.pop_id, u.is_active, u.last_login, u.created_at, u.password_hash,
                    p.code AS pop_code, p.name AS pop_name
             FROM users u
             LEFT JOIN pops p ON p.id = u.pop_id
             WHERE u.id = :id AND u.is_active = 1',
            [':id' => (int) $_SESSION['user_id']]
        );
        if (!$user) {
            return null;
        }

        $stamp = $_SESSION['staff_auth_stamp'] ?? null;
        if (($user['role'] === 'superadmin' || $stamp !== null)
            && (!is_string($stamp) || !hash_equals(self::credentialStamp($user), $stamp))) {
            unset($_SESSION['user_id'], $_SESSION['role'], $_SESSION['staff_auth_stamp']);
            return null;
        }

        unset($user['password_hash']);
        return $user;
    }

    private static function credentialStamp(array $user): string
    {
        return hash('sha256', $user['username'] . "\n" . $user['password_hash']);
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
                'ip_address'  => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
                'created_at'  => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // Non-blocking audit logging
        }
    }
}
