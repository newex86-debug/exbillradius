<?php
/**
 * NexaBill ISP Pro — Application & Database Configuration
 * Supports automatic MySQL (XAMPP) detection with seamless SQLite fallback.
 */

return [
    'app_name'    => 'VizBill',
    'app_version' => '4.2.0 Enterprise',
    'timezone'    => 'Asia/Jakarta',
    'currency'    => 'IDR',
    'session_key' => 'nexabill_isp_session_v4',

    'db' => [
        // 'auto' tries MySQL first (XAMPP default), falls back to SQLite if MySQL is offline.
        // Change to 'mysql' or 'sqlite' to force a specific driver.
        'driver'   => getenv('NEXABILL_DB_DRIVER') ?: 'auto',
        'host'     => getenv('NEXABILL_DB_HOST') ?: '127.0.0.1',
        'port'     => getenv('NEXABILL_DB_PORT') ?: '3306',
        'database' => getenv('NEXABILL_DB_NAME') ?: 'nexabill_isp',
        'username' => getenv('NEXABILL_DB_USER') ?: 'root',
        'password' => getenv('NEXABILL_DB_PASS') ?: '',
        'charset'  => 'utf8mb4',
        'sqlite_path' => __DIR__ . '/../storage/database/nexabill.sqlite',
    ],
];
