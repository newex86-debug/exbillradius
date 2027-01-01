<?php
/**
 * NexaBill ISP Pro — Bootstrap & Autoloader
 */
date_default_timezone_set('Asia/Jakarta');

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(self), camera=(), microphone=()');
}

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
        if (!empty($_SERVER['HTTP_HOST'])) {
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https')
                || ((int) ($_SERVER['SERVER_PORT'] ?? 80) === 443);
            $scheme = $https ? 'https' : 'http';
            $host = trim((string) $_SERVER['HTTP_HOST']) ?: 'localhost';
            $scriptDir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php')));
            $basePath = ($scriptDir === '/' || $scriptDir === '.' || $scriptDir === '') ? '' : rtrim($scriptDir, '/');
            if (str_ends_with($basePath, '/app/Core') || str_ends_with($basePath, '/app/Controllers')) {
                $basePath = '';
            }
            return "{$scheme}://{$host}{$basePath}";
        }

        static $cliUrl = null;
        if ($cliUrl === null) {
            $envUrl = trim((string) ($_ENV['APP_URL'] ?? $_SERVER['APP_URL'] ?? getenv('APP_URL') ?: ''));
            if ($envUrl === '') {
                $envFile = __DIR__ . '/../../.env';
                if (is_file($envFile)) {
                    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                        $line = trim($line);
                        if ($line === '' || str_starts_with($line, '#')) {
                            continue;
                        }
                        if (str_starts_with($line, 'APP_URL=')) {
                            $envUrl = trim(substr($line, 8), " \t\n\r\0\x0B\"'");
                            break;
                        }
                    }
                }
            }
            $cliUrl = $envUrl !== '' ? rtrim($envUrl, '/') : 'http://localhost';
        }
        return $cliUrl;
    }
}
