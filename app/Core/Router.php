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
}
