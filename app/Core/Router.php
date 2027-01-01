<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Modular action router supporting public and authenticated route groups.
 */
class Router
{
    /** @var array<string, array{auth: bool, handler: callable(Container, ?array, ?int): void}> */
    private array $routes = [];

    /** @param callable(Container, ?array, ?int): void $handler */
    public function publicRoute(string $action, callable $handler): void
    {
        $this->routes[$action] = ['auth' => false, 'handler' => $handler];
    }

    /** @param callable(Container, array, ?int): void $handler */
    public function authRoute(string $action, callable $handler): void
    {
        $this->routes[$action] = ['auth' => true, 'handler' => $handler];
    }

    public function has(string $action): bool
    {
        return isset($this->routes[$action]);
    }

    /** @return list<string> */
    public function actions(): array
    {
        return array_keys($this->routes);
    }

    public function dispatch(string $action, Container $container): never
    {
        if (!isset($this->routes[$action])) {
            Response::error("Endpoint tidak dikenal: {$action}", 404);
        }

        $ctx = TenantContext::current();
        $bypassSuspend = [
            'auth_me', 'auth_login', 'auth_logout',
            'saas_subscription_status', 'saas_public_plans', 'saas_public_register',
            'saas_registration_submit', 'saas_registration_status',
            'saas_tenant_plan_change', 'saas_tenant_pg_create', 'saas_tenant_pg_confirm', 'saas_tenant_manual_transfer',
            'health',
        ];
        if (!empty($ctx['suspended']) && !in_array($action, $bypassSuspend, true)) {
            Response::json([
                'success' => false,
                'ok' => false,
                'tenant_suspended' => true,
                'message' => $ctx['suspend_reason'] ?: 'Layanan sewa SaaS tenant ini sedang ditangguhkan atau masa aktif berakhir.',
            ], 402);
        }

        $route = $this->routes[$action];
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $this->enforceSameOrigin($route['auth']);
        }
        $actor = null;
        $popScope = null;
        if ($route['auth']) {
            /** @var Auth $auth */
            $auth = $container->get('auth');
            $actor = $auth->requireAuth();
            $auth->requireActionPermission($actor, $action);
            $popScope = $auth->resolvePopScope($actor);
            // Release PHP session file lock early so parallel API requests execute concurrently
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
        }

        ($route['handler'])($container, $actor, $popScope);
        exit;
    }

    public static function idParam(string $key = 'id'): int
    {
        if (isset($_GET[$key]) && $_GET[$key] !== '') {
            return (int) $_GET[$key];
        }
        $in = Response::input();
        return (int) ($in[$key] ?? 0);
    }

    private function enforceSameOrigin(bool $requireForAuth): void
    {
        if (!$requireForAuth || PHP_SAPI === 'cli') {
            return;
        }
        $serverHost = strtolower(preg_replace('/:\d+$/', '', trim((string) ($_SERVER['HTTP_HOST'] ?? ''))));
        if ($serverHost === '') {
            return;
        }
        $header = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
        if ($header === '') {
            $header = trim((string) ($_SERVER['HTTP_REFERER'] ?? ''));
        }
        if ($header === '') {
            return;
        }
        $reqHost = strtolower((string) (parse_url($header, PHP_URL_HOST) ?? ''));
        if ($reqHost === '') {
            return;
        }
        $localLoop = ['localhost', '127.0.0.1', '::1'];
        $same = ($reqHost === $serverHost) || (in_array($reqHost, $localLoop, true) && in_array($serverHost, $localLoop, true));
        if (!$same) {
            Response::error('Permintaan lintas-origin tidak diizinkan (verifikasi keamanan CSRF).', 403);
        }
    }
}
