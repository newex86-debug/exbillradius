<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Pure-PHP database-backed background job queue (MySQL/MariaDB & SQLite).
 * Designed for VPS systemd/Supervisor workers and scheduled cron batches without requiring Redis/Composer.
 */
class QueueService
{
    private Container $container;
    private Database $db;

    public function __construct(Container $container)
    {
        $this->container = $container;
        $this->db = $container->get('db');
    }

    public function enqueue(string $jobType, array $payload = [], string $queueName = 'default', int $delaySeconds = 0, int $maxAttempts = 3): int
    {
        $now = date('Y-m-d H:i:s');
        $avail = date('Y-m-d H:i:s', time() + max(0, $delaySeconds));
        return $this->db->insert('background_jobs', [
            'queue_name'   => mb_substr(trim($queueName) ?: 'default', 0, 40),
            'job_type'     => mb_substr(trim($jobType), 0, 80),
            'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            'status'       => 'pending',
            'attempts'     => 0,
            'max_attempts' => max(1, min(10, $maxAttempts)),
            'available_at' => $avail,
            'created_at'   => $now,
        ]);
    }

    public function reserveNext(string $queueName = 'default'): ?array
    {
        $now = date('Y-m-d H:i:s');
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $job = $this->db->queryOne(
                "SELECT * FROM background_jobs WHERE queue_name = :q AND status = 'pending' AND available_at <= :now ORDER BY id ASC LIMIT 1",
                [':q' => $queueName, ':now' => $now]
            );
            if (!$job) {
                $pdo->commit();
                return null;
            }
            $updated = $this->db->execute(
                "UPDATE background_jobs SET status = 'processing', reserved_at = :now, attempts = attempts + 1 WHERE id = :id AND status = 'pending'",
                [':now' => $now, ':id' => (int) $job['id']]
            );
            if ($updated < 1) {
                $pdo->rollBack();
                return null;
            }
            $pdo->commit();
            $job['attempts'] = (int) $job['attempts'] + 1;
            $job['status'] = 'processing';
            return $job;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function processNext(string $queueName = 'default'): array
    {
        $job = $this->reserveNext($queueName);
        if (!$job) {
            return ['processed' => false, 'reason' => 'empty'];
        }
        $id = (int) $job['id'];
        $type = (string) $job['job_type'];
        $payload = json_decode((string) $job['payload_json'], true);
        if (!is_array($payload)) {
            $payload = [];
        }

        try {
            $result = $this->dispatch($type, $payload);
            $this->db->update('background_jobs', [
                'status'       => 'completed',
                'completed_at' => date('Y-m-d H:i:s'),
                'last_error'   => null,
            ], 'id = :id', [':id' => $id]);

            return ['processed' => true, 'job_id' => $id, 'job_type' => $type, 'status' => 'completed', 'result' => $result];
        } catch (\Throwable $e) {
            $attempts = (int) $job['attempts'];
            $max = (int) $job['max_attempts'];
            if ($attempts < $max) {
                $backoffSec = (int) (pow(2, $attempts) * 15);
                $this->db->update('background_jobs', [
                    'status'       => 'pending',
                    'available_at' => date('Y-m-d H:i:s', time() + $backoffSec),
                    'last_error'   => mb_substr($e->getMessage(), 0, 500),
                ], 'id = :id', [':id' => $id]);
                return ['processed' => true, 'job_id' => $id, 'job_type' => $type, 'status' => 'retrying', 'error' => $e->getMessage()];
            }

            $this->db->update('background_jobs', [
                'status'       => 'failed',
                'completed_at' => date('Y-m-d H:i:s'),
                'last_error'   => mb_substr($e->getMessage(), 0, 500),
            ], 'id = :id', [':id' => $id]);
            return ['processed' => true, 'job_id' => $id, 'job_type' => $type, 'status' => 'failed', 'error' => $e->getMessage()];
        }
    }

    public function processBatch(int $limit = 20, string $queueName = 'default'): array
    {
        $summary = ['processed' => 0, 'completed' => 0, 'retrying' => 0, 'failed' => 0, 'items' => []];
        $max = max(1, min(200, $limit));
        for ($i = 0; $i < $max; $i++) {
            $res = $this->processNext($queueName);
            if (empty($res['processed'])) {
                break;
            }
            $summary['processed']++;
            $st = (string) ($res['status'] ?? 'completed');
            if (isset($summary[$st])) {
                $summary[$st]++;
            }
            $summary['items'][] = $res;
        }
        return $summary;
    }

    public function stats(): array
    {
        $rows = $this->db->query('SELECT status, COUNT(*) AS cnt FROM background_jobs GROUP BY status');
        $map = ['pending' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0];
        foreach ($rows as $r) {
            $map[(string) $r['status']] = (int) $r['cnt'];
        }
        return $map;
    }

    public function recentJobs(int $limit = 25): array
    {
        return $this->db->query(
            'SELECT id, queue_name, job_type, status, attempts, max_attempts, available_at, completed_at, last_error, created_at FROM background_jobs ORDER BY id DESC LIMIT ' . max(1, min(100, $limit))
        );
    }

    private function dispatch(string $jobType, array $payload): array
    {
        return match ($jobType) {
            'wa_send' => $this->container->get('notifier')->sendWhatsApp(
                isset($payload['customer_id']) ? (int) $payload['customer_id'] : null,
                (string) ($payload['name'] ?? 'Pelanggan'),
                (string) ($payload['phone'] ?? ''),
                (string) ($payload['message'] ?? ''),
                isset($payload['template_code']) ? (string) $payload['template_code'] : null
            ),
            'radius_sync_all' => $this->container->get('radius')->syncAll(),
            'billing_cycle_run' => $this->container->get('cycleSvc')->runDailyCycle(
                (string) ($payload['period'] ?? date('Y-m')),
                $payload['actor'] ?? ['id' => 1, 'full_name' => 'Queue Worker', 'role' => 'superadmin'],
                !empty($payload['dry_run']),
                isset($payload['pop_id']) ? (int) $payload['pop_id'] : null,
                'queue_worker'
            ),
            default => throw new \RuntimeException("Tipe background job tidak dikenal: {$jobType}"),
        };
    }
}
