<?php
namespace App\Core;

class Response
{
    public static function json(array $payload, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function safeExceptionMessage(\Throwable $e): string
    {
        $debug = strtolower((string) ($_ENV['APP_DEBUG'] ?? $_SERVER['APP_DEBUG'] ?? getenv('APP_DEBUG') ?: '')) === 'true';
        if ($debug) {
            return $e->getMessage();
        }
        if ($e instanceof \InvalidArgumentException || $e instanceof \DomainException) {
            return $e->getMessage();
        }
        $msg = (string) $e->getMessage();
        $looksSensitive = (bool) preg_match('/SQLSTATE|PDOException|syntax error|Unknown column|no such table|Stack trace|c:\\\\|\/var\/www/i', $msg);
        if (!$looksSensitive && $e instanceof \RuntimeException && $msg !== '') {
            return $msg;
        }
        return 'Terjadi kesalahan internal server. Silakan coba lagi atau hubungi administrator.';
    }

    public static function ok(mixed $data = null, string $message = 'OK', array $extra = []): never
    {
        self::json(array_merge([
            'success' => true,
            'message' => $message,
            'data'    => $data,
        ], $extra), 200);
    }

    public static function error(string $message, int $status = 400, array $errors = []): never
    {
        self::json([
            'success' => false,
            'message' => $message,
            'errors'  => $errors,
        ], $status);
    }

    public static function input(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw !== false && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return $_POST;
    }

    public static function csv(string $filename, array $headers, array $rows): never
    {
        $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename) ?: 'export.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // UTF-8 BOM for Excel
        $sanitizeCell = static function ($cell): mixed {
            if (!is_string($cell) || $cell === '' || is_numeric($cell)) {
                return $cell;
            }
            if (in_array($cell[0], ['=', '+', '@', "\t", "\r"], true) || ($cell[0] === '-' && !preg_match('/^-[0-9.,\s]+$/', $cell))) {
                return "'" . $cell;
            }
            return $cell;
        };
        fputcsv($out, array_map($sanitizeCell, $headers));
        foreach ($rows as $row) {
            fputcsv($out, array_map($sanitizeCell, (array) $row));
        }
        fclose($out);
        exit;
    }
}
