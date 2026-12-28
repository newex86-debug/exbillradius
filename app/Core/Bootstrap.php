<?php
/**
 * NexaBill ISP Pro — Bootstrap & Autoloader
 */
date_default_timezone_set('Asia/Jakarta');

spl_autoload_register(function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
    $file = __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

if (!function_exists('app_base_url')) {
    function app_base_url(): string
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https')
            || ((int) ($_SERVER['SERVER_PORT'] ?? 80) === 443);
        $scheme = $https ? 'https' : 'http';
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
        $scriptDir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php')));
        $requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (is_string($requestPath) && str_ends_with($scriptDir, '/public') && !str_starts_with($requestPath, $scriptDir . '/')) {
            $scriptDir = substr($scriptDir, 0, -strlen('/public'));
        }
        $basePath = ($scriptDir === '/' || $scriptDir === '.' || $scriptDir === '') ? '' : rtrim($scriptDir, '/');
        if (str_ends_with($basePath, '/app/Core') || str_ends_with($basePath, '/app/Controllers')) {
            $basePath = '';
        }
        return "{$scheme}://{$host}{$basePath}";
    }
}
