<?php
/**
 * NexaBill ISP Pro — Application & Database Configuration
 * Supports automatic MySQL (XAMPP) detection with seamless SQLite fallback.
 */

$envVal = static function (string $key, string $default): string {
    if (array_key_exists($key, $_SERVER) && $_SERVER[$key] !== null) {
        return (string) $_SERVER[$key];
    }
    if (array_key_exists($key, $_ENV) && $_ENV[$key] !== null) {
        return (string) $_ENV[$key];
    }
    $v = getenv($key);
    return $v !== false ? (string) $v : $default;
};

return [
    'app_name'    => 'VizBill',
    'app_version' => '4.2.0 Enterprise',
    'timezone'    => 'Asia/Jakarta',
    'currency'    => 'IDR',
    'session_key' => 'nexabill_isp_session_v4',

    'db' => [
        // 'auto' tries MySQL first (XAMPP default), falls back to SQLite if MySQL is offline.
        // Change to 'mysql' or 'sqlite' to force a specific driver.
        'driver'   => $envVal('NEXABILL_DB_DRIVER', 'auto'),
        'host'     => $envVal('NEXABILL_DB_HOST', '127.0.0.1'),
        'port'     => $envVal('NEXABILL_DB_PORT', '3306'),
        'database' => $envVal('NEXABILL_DB_NAME', 'nexabill_isp'),
        'username' => $envVal('NEXABILL_DB_USER', 'root'),
        'password' => $envVal('NEXABILL_DB_PASS', ''),
        'charset'  => 'utf8mb4',
        'sqlite_path' => __DIR__ . '/../storage/database/nexabill.sqlite',
    ],
];
