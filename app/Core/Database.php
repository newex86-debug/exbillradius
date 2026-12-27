<?php
namespace App\Core;

use PDO;
use PDOException;

class Database
{
    private static ?Database $instance = null;
    /** @var array<string, array{ok: bool, ts: int}> */
    private static array $mysqlProbeCache = [];
    private PDO $pdo;
    private string $driver; // 'mysql' or 'sqlite'
    private array $config;

    private function __construct(array $config)
    {
        $this->config = $config['db'];
        $preferred = $this->config['driver'] ?? 'auto';

        if ($preferred === 'mysql' || $preferred === 'auto') {
            if ($this->tryConnectMysql($preferred === 'auto')) {
                return;
            }
            if ($preferred === 'mysql') {
                throw new \RuntimeException('Koneksi MySQL gagal. Pastikan service MySQL XAMPP aktif.');
            }
        }

        $this->connectSqlite();
    }

    public function cacheKey(): string
    {
        return ($this->driver ?? 'db') . '|' . (string) ($this->config['database'] ?? '') . '|' . (string) ($this->config['sqlite_path'] ?? '');
    }

    private function isMysqlPortReachable(string $host, int $port): bool
    {
        $key = "{$host}:{$port}";
        $now = time();
        if (isset(self::$mysqlProbeCache[$key])) {
            $cached = self::$mysqlProbeCache[$key];
            if (($now - $cached['ts']) < ($cached['ok'] ? 5 : 30)) {
                return $cached['ok'];
            }
        }

        $cacheDir = __DIR__ . '/../../storage/cache';
        $cacheFile = $cacheDir . '/mysql_probe_' . md5($key) . '.json';
        if (is_file($cacheFile)) {
            $raw = @file_get_contents($cacheFile);
            $decoded = $raw !== false ? json_decode($raw, true) : null;
            if (is_array($decoded) && isset($decoded['ok'], $decoded['ts'])) {
                $ttl = !empty($decoded['ok']) ? 5 : 30;
                if (($now - (int) $decoded['ts']) < $ttl) {
                    $ok = (bool) $decoded['ok'];
                    self::$mysqlProbeCache[$key] = ['ok' => $ok, 'ts' => (int) $decoded['ts']];
                    return $ok;
                }
            }
        }

        set_error_handler(static fn (): bool => true);
        try {
            $fp = @stream_socket_client("tcp://{$host}:{$port}", $en, $es, 0.15, STREAM_CLIENT_CONNECT);
        } catch (\Throwable $e) {
            $fp = false;
        } finally {
            restore_error_handler();
        }
        $ok = ($fp !== false);
        if ($fp !== false) {
            fclose($fp);
        }
        self::$mysqlProbeCache[$key] = ['ok' => $ok, 'ts' => $now];
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        @file_put_contents($cacheFile, json_encode(['ok' => $ok, 'ts' => $now]), LOCK_EX);
        return $ok;
    }

    /**
     * Create a standalone Database connection without touching the global singleton or TenantContext.
     */
    public static function createIsolatedConnection(array $dbConfig, bool $initTenantSchema = false): Database
    {
        $inst = new self(['db' => $dbConfig]);
        if ($initTenantSchema) {
            Schema::ensureInitialized($inst);
        }
        return $inst;
    }

    private function tryConnectMysql(bool $useFastProbe = false): bool
    {
        if (!extension_loaded('pdo_mysql')) {
            return false;
        }
        $host = (string) $this->config['host'];
        $port = (string) $this->config['port'];
        if ($useFastProbe && !$this->isMysqlPortReachable($host, (int) $port)) {
            return false;
        }
        try {
            $user = $this->config['username'];
            $pass = $this->config['password'];
            $dbName = $this->config['database'];
            $charset = $this->config['charset'] ?? 'utf8mb4';
            $safeDb = preg_replace('/[^a-zA-Z0-9_]/', '', $dbName);

            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 2,
            ];

            try {
                $this->pdo = new PDO("mysql:host={$host};port={$port};dbname={$safeDb};charset={$charset}", $user, $pass, $options);
            } catch (PDOException $dbMissing) {
                $rootPdo = new PDO("mysql:host={$host};port={$port};charset={$charset}", $user, $pass, $options);
                $rootPdo->exec("CREATE DATABASE IF NOT EXISTS `{$safeDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                $this->pdo = new PDO("mysql:host={$host};port={$port};dbname={$safeDb};charset={$charset}", $user, $pass, $options);
            }
            $this->driver = 'mysql';
            return true;
        } catch (PDOException $e) {
            return false;
        }
    }

    private function connectSqlite(): void
    {
        $path = $this->config['sqlite_path'];
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA synchronous = NORMAL');
        $this->pdo->exec('PRAGMA temp_store = MEMORY');
        $this->pdo->exec('PRAGMA cache_size = -16000');
        $this->driver = 'sqlite';
    }

    public static function getInstance(?array $config = null): Database
    {
        if (self::$instance === null) {
            $cfg = $config ?? require __DIR__ . '/../../config/config.php';
            $ctx = TenantContext::resolve($cfg);
            if (!empty($ctx['db_config'])) {
                $cfg['db'] = $ctx['db_config'];
            }
            self::$instance = new self($cfg);
            Schema::ensureInitialized(self::$instance);
        }
        return self::$instance;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function driver(): string
    {
        return $this->driver;
    }

    public function query(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function queryOne(string $sql, array $params = []): ?array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function execute(string $sql, array $params = []): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $placeholders = array_map(fn($c) => ':' . $c, $cols);
        $colList = implode(', ', $cols);
        $valList = implode(', ', $placeholders);
        $sql = "INSERT INTO {$table} ({$colList}) VALUES ({$valList})";
        $stmt = $this->pdo->prepare($sql);
        foreach ($data as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->execute();
        return (int) $this->pdo->lastInsertId();
    }

    public function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        $sets = [];
        $params = [];
        foreach ($data as $k => $v) {
            $key = ':set_' . $k;
            $sets[] = "{$k} = {$key}";
            $params[$key] = $v;
        }
        $sql = "UPDATE {$table} SET " . implode(', ', $sets) . " WHERE {$where}";
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        foreach ($whereParams as $k => $v) {
            $stmt->bindValue(is_string($k) ? (str_starts_with($k, ':') ? $k : ':' . $k) : $k, $v);
        }
        $stmt->execute();
        return $stmt->rowCount();
    }

    public function beginTransaction(): void
    {
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
        }
    }

    public function commit(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->commit();
        }
    }

    public function rollBack(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }
}
