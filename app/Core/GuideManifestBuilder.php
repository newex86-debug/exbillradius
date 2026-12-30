<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Automatically builds & refreshes storage/system_guide_manifest.json from repository metadata,
 * file modification timestamps, app version constants, and recent git commit history.
 */
class GuideManifestBuilder
{
    public static function manifestPath(string $rootDir): string
    {
        return rtrim($rootDir, '/\\') . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'system_guide_manifest.json';
    }

    public static function detectAppVersion(string $rootDir): string
    {
        foreach ([
            $rootDir . '/assets/js/app.js',
            $rootDir . '/public/assets/js/app.js',
            $rootDir . '/sw.js',
            $rootDir . '/public/sw.js',
        ] as $path) {
            if (!is_file($path)) {
                continue;
            }
            $raw = (string) file_get_contents($path);
            if (preg_match("/const\s+VERSION\s*=\s*['\"]([^'\"]+)['\"]/", $raw, $m)) {
                return $m[1];
            }
            if (preg_match('/exradius-shell-v([0-9]+\.[0-9]+[^\s\'"]*)/', $raw, $m)) {
                return $m[1];
            }
            if (preg_match('/\?v=([0-9]+\.[0-9]+)/', $raw, $m)) {
                return $m[1];
            }
        }
        return '11.62';
    }

    public static function computeCodeFingerprint(string $rootDir): array
    {
        $files = array_merge(
            glob($rootDir . '/app/Services/*.php') ?: [],
            glob($rootDir . '/app/Controllers/*.php') ?: [],
            glob($rootDir . '/app/Routes/*.php') ?: [],
            glob($rootDir . '/assets/js/views/*.js') ?: [],
            glob($rootDir . '/public/assets/js/views/*.js') ?: []
        );
        $files = array_values(array_unique(array_filter($files, 'is_file')));
        sort($files);

        $maxMtime = 0;
        $sigParts = [];
        $routeFiles = 0;
        $serviceFiles = 0;
        $viewFiles = 0;
        foreach ($files as $f) {
            $mt = (int) @filemtime($f);
            if ($mt > $maxMtime) {
                $maxMtime = $mt;
            }
            $norm = str_replace('\\', '/', $f);
            if (str_contains($norm, '/app/Routes/')) {
                $routeFiles++;
            } elseif (str_contains($norm, '/app/Services/')) {
                $serviceFiles++;
            } elseif (str_contains($norm, '/views/')) {
                $viewFiles++;
            }
            $sigParts[] = basename($f) . ':' . $mt . ':' . @filesize($f);
        }

        return [
            'fingerprint'   => substr(sha1(implode('|', $sigParts)), 0, 12),
            'latest_mtime'  => $maxMtime > 0 ? date('Y-m-d H:i:s', $maxMtime) : date('Y-m-d H:i:s'),
            'service_count' => $serviceFiles,
            'route_files'   => $routeFiles,
            'view_count'    => $viewFiles,
        ];
    }

    private static function classifyModulesFromText(string $text): array
    {
        $low = strtolower($text);
        $mods = [];
        $rules = [
            'voucher_saldo'   => ['reseller', 'saldo', 'topup', 'kasbon', 'konsinyasi', 'voucher_finance', 'voucher', 'setoran'],
            'office_voucher'  => ['voucher_sales', 'kantor', 'voucher_monitor', 'extend', 'perpanjang', 'portal'],
            'customer_billing'=> ['billing', 'invoice', 'isolir', 'prorata', 'promise', 'customer', 'pembayaran', 'rollback'],
            'biller_ppob'     => ['biller', 'loket', 'ppob', 'fee'],
            'cashbook_audit'  => ['cashbook', 'global_cashbook', 'finance', 'audit', 'tax', 'buku kas'],
        ];
        foreach ($rules as $key => $kws) {
            foreach ($kws as $kw) {
                if (str_contains($low, $kw)) {
                    $mods[] = $key;
                    break;
                }
            }
        }
        return !empty($mods) ? array_values(array_unique($mods)) : ['system_core'];
    }

    public static function readRecentGitCommits(string $rootDir, int $limit = 15): array
    {
        if (!is_dir($rootDir . '/.git') || !function_exists('shell_exec')) {
            return [];
        }
        $cmd = 'git -C ' . escapeshellarg($rootDir) . ' log -n ' . max(1, min(30, $limit)) . ' --date=format:"%Y-%m-%d %H:%M" --pretty=format:"%H%x1f%h%x1f%ad%x1f%s" 2>&1';
        $out = @shell_exec($cmd);
        if (!is_string($out) || trim($out) === '' || str_contains($out, 'fatal:')) {
            return [];
        }
        $commits = [];
        foreach (preg_split('/\r?\n/', trim($out)) ?: [] as $line) {
            $parts = explode("\x1f", $line);
            if (count($parts) < 4) {
                continue;
            }
            [$fullHash, $shortHash, $dateStr, $subject] = $parts;
            $verMatch = '';
            if (preg_match('/v(1[01]\.[0-9]+)/i', $subject, $vm)) {
                $verMatch = 'v' . $vm[1];
            }
            $filesOut = @shell_exec('git -C ' . escapeshellarg($rootDir) . ' diff-tree --no-commit-id --name-only -r ' . escapeshellarg($fullHash) . ' 2>&1');
            $changedFiles = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) $filesOut) ?: [])));
            $changedFiles = array_slice($changedFiles, 0, 8);
            $mods = self::classifyModulesFromText($subject . ' ' . implode(' ', $changedFiles));
            $commits[] = [
                'hash'          => trim($shortHash),
                'version'       => $verMatch,
                'date'          => trim($dateStr),
                'title'         => trim($subject),
                'modules'       => $mods,
                'changed_files' => $changedFiles,
            ];
        }
        return $commits;
    }

    public static function buildAndSave(string $rootDir): array
    {
        $fp = self::computeCodeFingerprint($rootDir);
        $appVer = self::detectAppVersion($rootDir);
        $commits = self::readRecentGitCommits($rootDir, 15);
        $existing = self::readRawManifest($rootDir);
        if (empty($commits) && !empty($existing['commits'])) {
            $commits = $existing['commits'];
        }

        $recentModules = [];
        foreach (array_slice($commits, 0, 3) as $c) {
            foreach ($c['modules'] ?? [] as $m) {
                $recentModules[$m] = $c['version'] ?: ('v' . $appVer);
            }
        }

        $manifest = [
            'app_version'     => $appVer,
            'schema_version'  => Schema::SCHEMA_VERSION,
            'generated_at'    => date('Y-m-d H:i:s'),
            'fingerprint'     => $fp['fingerprint'],
            'latest_mtime'    => $fp['latest_mtime'],
            'service_count'   => $fp['service_count'],
            'route_files'     => $fp['route_files'],
            'view_count'      => $fp['view_count'],
            'recent_modules'  => $recentModules,
            'commits'         => $commits,
        ];

        $path = self::manifestPath($rootDir);
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($path, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        return $manifest;
    }

    private static function readRawManifest(string $rootDir): array
    {
        $path = self::manifestPath($rootDir);
        if (!is_file($path)) {
            return [];
        }
        $dec = json_decode((string) file_get_contents($path), true);
        return is_array($dec) ? $dec : [];
    }

    public static function loadOrRefresh(string $rootDir, bool $force = false): array
    {
        if ($force) {
            return self::buildAndSave($rootDir);
        }
        $existing = self::readRawManifest($rootDir);
        $fp = self::computeCodeFingerprint($rootDir);
        $appVer = self::detectAppVersion($rootDir);
        $needsRefresh = empty($existing)
            || ($existing['fingerprint'] ?? '') !== $fp['fingerprint']
            || ($existing['app_version'] ?? '') !== $appVer
            || ($existing['schema_version'] ?? '') !== Schema::SCHEMA_VERSION;
        if ($needsRefresh) {
            return self::buildAndSave($rootDir);
        }
        return $existing;
    }
}
