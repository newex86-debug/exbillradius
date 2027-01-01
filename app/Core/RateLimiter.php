<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Lightweight atomic file-backed sliding-window rate limiter for login & public endpoints.
 */
final class RateLimiter
{
    private static function storageDir(): string
    {
        $dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'ratelimit';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    public static function clientIp(): string
    {
        $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
        if (in_array($remote, ['127.0.0.1', '::1'], true) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $first = trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
            if (filter_var($first, FILTER_VALIDATE_IP)) {
                return $first;
            }
        }
        return filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '0.0.0.0';
    }

    private static function filePath(string $bucket, string $key): string
    {
        $hash = hash('sha256', $bucket . '|' . strtolower(trim($key)));
        return self::storageDir() . DIRECTORY_SEPARATOR . $hash . '.json';
    }

    /** @return list<int> */
    private static function readTimestamps(string $path, int $windowSeconds, int $now): array
    {
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return [];
        }
        $cutoff = $now - max(1, $windowSeconds);
        $valid = [];
        foreach ($decoded as $ts) {
            $t = (int) $ts;
            if ($t > $cutoff && $t <= $now + 5) {
                $valid[] = $t;
            }
        }
        sort($valid);
        return $valid;
    }

    public static function retryAfter(string $bucket, string $key, int $maxAttempts, int $windowSeconds): int
    {
        $now = time();
        $tsList = self::readTimestamps(self::filePath($bucket, $key), $windowSeconds, $now);
        if (count($tsList) < $maxAttempts) {
            return 0;
        }
        $oldestBlocking = $tsList[count($tsList) - $maxAttempts];
        return max(1, ($oldestBlocking + $windowSeconds) - $now);
    }

    public static function check(string $bucket, string $key, int $maxAttempts, int $windowSeconds): bool
    {
        return self::retryAfter($bucket, $key, $maxAttempts, $windowSeconds) === 0;
    }

    public static function hit(string $bucket, string $key, int $windowSeconds): int
    {
        $path = self::filePath($bucket, $key);
        $now = time();
        $fp = @fopen($path, 'c+');
        if ($fp === false) {
            return 0;
        }
        try {
            if (@flock($fp, LOCK_EX)) {
                $raw = stream_get_contents($fp);
                $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
                $cutoff = $now - max(1, $windowSeconds);
                $tsList = [];
                if (is_array($decoded)) {
                    foreach ($decoded as $ts) {
                        $t = (int) $ts;
                        if ($t > $cutoff && $t <= $now + 5) {
                            $tsList[] = $t;
                        }
                    }
                }
                $tsList[] = $now;
                ftruncate($fp, 0);
                rewind($fp);
                fwrite($fp, json_encode(array_values($tsList)));
                fflush($fp);
                @flock($fp, LOCK_UN);
                return count($tsList);
            }
        } finally {
            @fclose($fp);
        }
        return 0;
    }

    public static function clear(string $bucket, string $key): void
    {
        $path = self::filePath($bucket, $key);
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
