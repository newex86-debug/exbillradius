<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\TenantContext;

/**
 * Smart Billing & FreeRADIUS Migration Engine
 * Supports importing Packages, PPPoE/Hotspot Customers, Hotspot Vouchers & ODP Nodes from:
 * - RLRadius / RadiusKu / MixRadius / Mikhmon / DaloRADIUS / PHPNuxBill / Splynx CSV
 * - MikroTik RouterOS Backup Script (.rsc)
 * - FreeRADIUS SQL Dump (radcheck / radusergroup / radreply / radgroupreply)
 * - Live MikroTik RouterOS API Pull
 * - JSON Backups
 */
class MigrationService
{
    public const ENTITIES = ['customers', 'packages', 'vouchers', 'odp'];

    private Database $db;
    private Auth $auth;
    private MikroTikService $mikrotik;
    private RadiusService $radius;

    public function __construct(
        Database $db,
        Auth $auth,
        ?MikroTikService $mikrotik = null,
        ?RadiusService $radius = null
    ) {
        $this->db = $db;
        $this->auth = $auth;
        $this->mikrotik = $mikrotik ?? new MikroTikService($db);
        $this->radius = $radius ?? new RadiusService($db);
    }

    public function getOverview(?int $popScope = null): array
    {
        $routers = $this->db->query(
            'SELECT id, name, host, api_port, mode, status, pop_id FROM routers'
            . ($popScope ? ' WHERE pop_id = :pid' : '') . ' ORDER BY id ASC',
            $popScope ? [':pid' => $popScope] : []
        );
        $packages = $this->db->query('SELECT id, code, name, category, mikrotik_profile, price FROM packages ORDER BY category ASC, name ASC');
        $pops = $this->db->query('SELECT id, code, name FROM pops ORDER BY id ASC');
        $odps = $this->db->query(
            'SELECT id, code, name, area, pop_id FROM odp_nodes'
            . ($popScope ? ' WHERE pop_id = :pid' : '') . ' ORDER BY code ASC',
            $popScope ? [':pid' => $popScope] : []
        );
        $logs = $this->db->query(
            'SELECT * FROM migration_logs'
            . ($popScope ? ' WHERE pop_id = :pid' : '') . ' ORDER BY id DESC LIMIT 40',
            $popScope ? [':pid' => $popScope] : []
        );

        return [
            'routers' => $routers,
            'packages' => $packages,
            'pops' => $pops,
            'odps' => $odps,
            'logs' => $logs,
            'target_fields' => self::targetFieldsMap(),
        ];
    }

    public function preview(array $in, ?int $popScope = null): array
    {
        $parsed = $this->parseSourceAndPlan($in, $popScope);
        return [
            'source_system' => $parsed['source_system'],
            'detected_format' => $parsed['detected_format'],
            'entity_type' => $parsed['entity_type'],
            'headers' => $parsed['headers'],
            'suggested_map' => $parsed['column_map'],
            'target_fields' => self::targetFieldsMap()[$parsed['entity_type']] ?? [],
            'stats' => $parsed['stats'],
            'quota_error' => $parsed['quota_error'],
            'new_packages' => array_values($parsed['new_packages']),
            'preview_rows' => array_slice($parsed['items'], 0, 30),
        ];
    }

    public function execute(array $in, array $actor, ?int $popScope = null): array
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        $parsed = $this->parseSourceAndPlan($in, $popScope);
        $entity = $parsed['entity_type'];
        $items = $parsed['items'];
        $conflictMode = (($in['conflict_mode'] ?? 'skip') === 'update') ? 'update' : 'skip';
        $autoCreatePkg = !array_key_exists('auto_create_packages', $in) || !empty($in['auto_create_packages']);
        $syncRadius = !array_key_exists('sync_radius', $in) || !empty($in['sync_radius']);
        $defaultPkgId = !empty($in['default_package_id']) ? (int) $in['default_package_id'] : 0;
        $defaultRouterId = !empty($in['router_id']) ? (int) $in['router_id'] : 0;
        $defaultPopId = $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : 1);

        if ($parsed['quota_error'] !== '') {
            throw new \RuntimeException($parsed['quota_error']);
        }

        // Enforce SaaS quota strictly before opening transaction
        if ($entity === 'customers') {
            $newPppoe = 0;
            $newHs = 0;
            foreach ($items as $it) {
                if ($it['_action'] === 'insert') {
                    if (($it['service_type'] ?? 'pppoe') === 'hotspot') {
                        $newHs++;
                    } else {
                        $newPppoe++;
                    }
                }
            }
            if ($newPppoe > 0) {
                TenantContext::checkQuota($this->db, 'pppoe', $newPppoe);
            }
            if ($newHs > 0) {
                TenantContext::checkQuota($this->db, 'hotspot', $newHs);
            }
        } elseif ($entity === 'vouchers') {
            $newV = 0;
            foreach ($items as $it) {
                if ($it['_action'] === 'insert' && in_array($it['status'] ?? 'unused', ['unused', 'active'], true)) {
                    $newV++;
                }
            }
            if ($newV > 0) {
                TenantContext::checkQuota($this->db, 'vouchers', $newV);
            }
        }

        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $inserted = 0;
        $updated = 0;
        $skipped = 0;
        $errors = 0;
        $createdIds = [];
        $createdPkgIds = [];
        $pkgCache = $this->loadPackageCache();
        $odpCache = $this->loadOdpCache();
        $fallbackPkgId = $defaultPkgId > 0 ? $defaultPkgId : ($this->findFallbackPackageId('pppoe') ?: 0);

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            foreach ($items as $it) {
                if ($it['_action'] === 'error') {
                    $errors++;
                    continue;
                }
                if ($it['_action'] === 'skip' || ($it['_action'] === 'conflict' && $conflictMode === 'skip')) {
                    $skipped++;
                    continue;
                }

                if ($entity === 'packages') {
                    $res = $this->persistPackageRow($it, $conflictMode, $syncRadius, $now);
                    if ($res['action'] === 'insert') {
                        $inserted++;
                        $createdIds[] = $res['id'];
                    } elseif ($res['action'] === 'update') {
                        $updated++;
                    } else {
                        $skipped++;
                    }
                } elseif ($entity === 'odp') {
                    $res = $this->persistOdpRow($it, $conflictMode, $defaultPopId, $now);
                    if ($res['action'] === 'insert') {
                        $inserted++;
                        $createdIds[] = $res['id'];
                    } elseif ($res['action'] === 'update') {
                        $updated++;
                    } else {
                        $skipped++;
                    }
                } elseif ($entity === 'vouchers') {
                    $pkgId = $this->resolveOrCreatePackage(
                        (string) ($it['package_name'] ?? ''),
                        'hotspot',
                        (float) ($it['price'] ?? 5000),
                        (string) ($it['rate_limit'] ?? ''),
                        $autoCreatePkg,
                        $pkgCache,
                        $createdPkgIds,
                        $syncRadius,
                        $now
                    ) ?: ($fallbackPkgId ?: 1);

                    $res = $this->persistVoucherRow($it, $pkgId, $defaultRouterId ?: null, $conflictMode, $syncRadius, $now);
                    if ($res['action'] === 'insert') {
                        $inserted++;
                        $createdIds[] = $res['id'];
                    } elseif ($res['action'] === 'update') {
                        $updated++;
                    } else {
                        $skipped++;
                    }
                } else {
                    // customers
                    $stype = in_array($it['service_type'] ?? 'pppoe', ['pppoe', 'hotspot', 'dedicated'], true)
                        ? (string) $it['service_type']
                        : 'pppoe';
                    $pkgId = $this->resolveOrCreatePackage(
                        (string) ($it['package_name'] ?? ''),
                        $stype,
                        (float) ($it['package_price'] ?? 150000),
                        (string) ($it['rate_limit'] ?? ''),
                        $autoCreatePkg,
                        $pkgCache,
                        $createdPkgIds,
                        $syncRadius,
                        $now
                    ) ?: ($this->findFallbackPackageId($stype) ?: $fallbackPkgId);

                    $odpId = null;
                    $odpName = strtolower(trim((string) ($it['odp_name'] ?? '')));
                    if ($odpName !== '' && isset($odpCache[$odpName])) {
                        $odpId = (int) $odpCache[$odpName];
                    }

                    $res = $this->persistCustomerRow($it, $pkgId, $defaultRouterId ?: null, $odpId, $defaultPopId, $conflictMode, $syncRadius, $today, $now);
                    if ($res['action'] === 'insert') {
                        $inserted++;
                        $createdIds[] = $res['id'];
                    } elseif ($res['action'] === 'update') {
                        $updated++;
                    } else {
                        $skipped++;
                    }
                }
            }

            $batchNo = 'MIG-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(2)));
            $logId = $this->db->insert('migration_logs', [
                'batch_no' => $batchNo,
                'source_system' => (string) $parsed['source_system'],
                'source_format' => (string) $parsed['detected_format'],
                'entity_type' => $entity,
                'total_rows' => count($items),
                'inserted_count' => $inserted,
                'updated_count' => $updated,
                'skipped_count' => $skipped,
                'error_count' => $errors,
                'created_ids_json' => json_encode($createdIds),
                'created_pkg_ids_json' => json_encode($createdPkgIds),
                'status' => 'completed',
                'notes' => trim((string) ($in['notes'] ?? '')),
                'pop_id' => $defaultPopId,
                'created_by' => (string) ($actor['full_name'] ?? 'Admin'),
                'created_at' => $now,
            ]);

            $pdo->commit();

            $this->auth->audit(
                (int) $actor['id'],
                (string) $actor['full_name'],
                'MIGRATION_IMPORT',
                "Migrasi {$entity} ({$parsed['source_system']}/{$parsed['detected_format']}): {$inserted} baru, {$updated} update, {$skipped} skip",
                'migration_logs',
                $logId
            );

            return [
                'log_id' => $logId,
                'batch_no' => $batchNo,
                'entity_type' => $entity,
                'inserted' => $inserted,
                'updated' => $updated,
                'skipped' => $skipped,
                'errors' => $errors,
                'auto_created_packages' => count($createdPkgIds),
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function rollbackBatch(int $logId, array $actor): array
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        $log = $this->db->queryOne('SELECT * FROM migration_logs WHERE id = :id', [':id' => $logId]);
        if (!$log) {
            throw new \RuntimeException('Riwayat migrasi tidak ditemukan.');
        }
        if ($log['status'] === 'rolled_back') {
            throw new \RuntimeException('Batch migrasi ini sudah pernah di-rollback.');
        }

        $ids = array_values(array_filter(array_map('intval', json_decode((string) ($log['created_ids_json'] ?? '[]'), true) ?: [])));
        $pkgIds = array_values(array_filter(array_map('intval', json_decode((string) ($log['created_pkg_ids_json'] ?? '[]'), true) ?: [])));
        $entity = (string) $log['entity_type'];
        $removedCount = 0;

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            if (!empty($ids)) {
                $ph = implode(',', $ids);
                if ($entity === 'customers') {
                    $custs = $this->db->query("SELECT id, pppoe_username, bonus_hotspot_username FROM customers WHERE id IN ({$ph})");
                    foreach ($custs as $c) {
                        if (!empty($c['pppoe_username'])) {
                            $this->radius->deleteCustomerRadius((string) $c['pppoe_username']);
                        }
                        if (!empty($c['bonus_hotspot_username'])) {
                            $this->radius->deleteCustomerRadius((string) $c['bonus_hotspot_username']);
                        }
                    }
                    $this->db->execute("DELETE FROM customers WHERE id IN ({$ph})");
                    $removedCount = count($custs);
                } elseif ($entity === 'vouchers') {
                    $vs = $this->db->query("SELECT id, code FROM vouchers WHERE id IN ({$ph})");
                    foreach ($vs as $v) {
                        if (!empty($v['code'])) {
                            $this->radius->deleteVoucherRadius((string) $v['code']);
                        }
                    }
                    $this->db->execute("DELETE FROM vouchers WHERE id IN ({$ph})");
                    $removedCount = count($vs);
                } elseif ($entity === 'packages') {
                    $ps = $this->db->query("SELECT id, mikrotik_profile FROM packages WHERE id IN ({$ph})");
                    foreach ($ps as $p) {
                        $used = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM customers WHERE package_id = :pid', [':pid' => $p['id']])['c'] ?? 0);
                        if ($used === 0) {
                            if (!empty($p['mikrotik_profile'])) {
                                $this->radius->removePackageGroup((string) $p['mikrotik_profile']);
                            }
                            $this->db->execute('DELETE FROM packages WHERE id = :id', [':id' => $p['id']]);
                            $removedCount++;
                        }
                    }
                } elseif ($entity === 'odp') {
                    $this->db->execute("DELETE FROM odp_nodes WHERE id IN ({$ph})");
                    $removedCount = count($ids);
                }
            }

            foreach ($pkgIds as $pid) {
                $usedC = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM customers WHERE package_id = :pid', [':pid' => $pid])['c'] ?? 0);
                $usedV = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM vouchers WHERE package_id = :pid', [':pid' => $pid])['c'] ?? 0);
                if ($usedC === 0 && $usedV === 0) {
                    $pkRow = $this->db->queryOne('SELECT mikrotik_profile FROM packages WHERE id = :id', [':id' => $pid]);
                    if ($pkRow && !empty($pkRow['mikrotik_profile'])) {
                        $this->radius->removePackageGroup((string) $pkRow['mikrotik_profile']);
                    }
                    $this->db->execute('DELETE FROM packages WHERE id = :id', [':id' => $pid]);
                }
            }

            $this->db->update('migration_logs', [
                'status' => 'rolled_back',
                'notes' => trim(($log['notes'] ? $log['notes'] . ' | ' : '') . 'Rollback oleh ' . ($actor['full_name'] ?? 'Admin') . ' pada ' . date('Y-m-d H:i')),
            ], 'id = :id', [':id' => $logId]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->auth->audit((int) $actor['id'], (string) $actor['full_name'], 'MIGRATION_ROLLBACK', "Rollback batch {$log['batch_no']} ({$removedCount} item dihapus)", 'migration_logs', $logId);
        return ['batch_no' => $log['batch_no'], 'removed_count' => $removedCount];
    }

    public static function getCsvTemplate(string $entity): array
    {
        return match ($entity) {
            'packages' => [
                'filename' => 'template_migrasi_paket_internet.csv',
                'headers' => ['code', 'name', 'category', 'rate_limit', 'price', 'mikrotik_profile', 'ip_pool', 'validity_days', 'shared_users'],
                'rows' => [
                    ['PKG-20M', 'Home Fiber 20 Mbps', 'pppoe', '10M/20M', '175000', 'PROF-HOME-20M', 'POOL-PPPOE', '30', '1'],
                    ['HS-HARIAN', 'Hotspot Harian 5Rb', 'hotspot', '2M/5M', '5000', 'PROF-HS-5K', 'POOL-HOTSPOT', '1', '1'],
                ],
            ],
            'vouchers' => [
                'filename' => 'template_migrasi_voucher_hotspot.csv',
                'headers' => ['batch_code', 'code', 'password', 'package_name', 'price', 'validity_hours', 'status', 'notes'],
                'rows' => [
                    ['MIG-BATCH1', 'WIFI7781', 'WIFI7781', 'Hotspot Harian 5Rb', '5000', '24', 'unused', 'Migrasi dari billing lama'],
                    ['MIG-BATCH1', 'WIFI7782', '991204', 'Hotspot Harian 5Rb', '5000', '24', 'unused', 'Separate user/pass'],
                ],
            ],
            'odp' => [
                'filename' => 'template_migrasi_odp_ftth.csv',
                'headers' => ['code', 'name', 'olt_name', 'odc_code', 'area', 'total_ports', 'address', 'latitude', 'longitude'],
                'rows' => [
                    ['ODP-CIB-01', 'ODP Cibinong Raya 01', 'OLT-PUSAT-01', 'ODC-CIB-A', 'Cibinong', '16', 'Jl. Raya Cibinong No. 12', '-6.4812', '106.8541'],
                    ['ODP-CIB-02', 'ODP Cibinong Raya 02', 'OLT-PUSAT-01', 'ODC-CIB-A', 'Cibinong', '8', 'Gg. Melati Blok B', '-6.4820', '106.8555'],
                ],
            ],
            default => [
                'filename' => 'template_migrasi_pelanggan_pppoe_hotspot.csv',
                'headers' => ['customer_code', 'full_name', 'pppoe_username', 'pppoe_password', 'service_type', 'package_name', 'package_price', 'rate_limit', 'phone', 'area', 'address', 'static_ip', 'mac_address', 'odp_name', 'billing_day', 'status'],
                'rows' => [
                    ['MIG-0001', 'Budi Santoso', 'budi.fiber', '123456', 'pppoe', 'Home Fiber 20 Mbps', '175000', '10M/20M', '081234567890', 'Cibinong', 'Perum Asri Blok A1', '', '', 'ODP-CIB-01', '10', 'active'],
                    ['MIG-0002', 'Warung Kopi Senja', 'member.senja', 'senja88', 'hotspot', 'Member WiFi 10 Mbps', '100000', '5M/10M', '085611223344', 'Sentul', 'Ruko Niaga No. 5', '', 'AA:BB:CC:11:22:33', '', '5', 'active'],
                ],
            ],
        };
    }

    /** @return array<string, mixed> */
    private function parseSourceAndPlan(array $in, ?int $popScope): array
    {
        $sourceSystem = trim((string) ($in['source_system'] ?? 'rlradius')) ?: 'rlradius';
        $entity = in_array((string) ($in['entity_type'] ?? 'customers'), self::ENTITIES, true)
            ? (string) $in['entity_type']
            : 'customers';
        $rawFormat = strtolower(trim((string) ($in['source_format'] ?? 'auto')));
        $rawContent = (string) ($in['raw_content'] ?? '');
        $conflictMode = (($in['conflict_mode'] ?? 'skip') === 'update') ? 'update' : 'skip';
        $autoCreatePkg = !array_key_exists('auto_create_packages', $in) || !empty($in['auto_create_packages']);
        $customMap = is_array($in['column_map'] ?? null) ? $in['column_map'] : [];

        $headers = [];
        $rawRows = [];
        $detectedFormat = $rawFormat;

        if ($sourceSystem === 'mikrotik_live' || $rawFormat === 'live') {
            $routerId = (int) ($in['router_id'] ?? 0);
            if ($routerId <= 0) {
                throw new \InvalidArgumentException('Pilih Router MikroTik sumber terlebih dahulu.');
            }
            $router = $this->db->queryOne('SELECT * FROM routers WHERE id = :id', [':id' => $routerId]);
            if (!$router) {
                throw new \RuntimeException('Router MikroTik tidak ditemukan.');
            }
            $detectedFormat = 'live';
            $rawRows = $this->mikrotik->pullLiveInventory($router, $entity === 'odp' ? 'customers' : $entity);
            if (!empty($rawRows)) {
                $headers = array_keys($rawRows[0]);
            }
        } else {
            // Strip UTF-8 BOM
            $cleanText = preg_replace('/^\xEF\xBB\xBF/', '', $rawContent) ?? $rawContent;
            if (trim($cleanText) === '') {
                throw new \InvalidArgumentException('Tempelkan isi file atau upload file backup dari billing sebelah terlebih dahulu.');
            }
            if ($detectedFormat === 'auto' || $detectedFormat === '') {
                $detectedFormat = $this->detectFormat($cleanText, $sourceSystem);
            }
            if ($detectedFormat === 'json') {
                [$headers, $rawRows] = $this->parseJson($cleanText, $entity);
            } elseif ($detectedFormat === 'rsc') {
                [$headers, $rawRows] = $this->parseMikrotikRsc($cleanText, $entity);
            } elseif ($detectedFormat === 'sql') {
                [$headers, $rawRows] = $this->parseFreeRadiusSql($cleanText, $entity);
            } else {
                $detectedFormat = 'csv';
                [$headers, $rawRows] = $this->parseCsv($cleanText);
            }
        }

        if (empty($rawRows)) {
            throw new \InvalidArgumentException('Tidak ada baris data yang berhasil dibaca dari sumber (' . strtoupper($detectedFormat) . '). Periksa format isi file.');
        }

        $autoMap = $this->autoMapColumns($headers, $entity);
        $colMap = $autoMap;
        foreach ($customMap as $targetField => $srcCol) {
            if (is_string($targetField) && is_string($srcCol)) {
                $colMap[$targetField] = $srcCol;
            }
        }

        $existingKeys = $this->loadExistingKeys($entity);
        $pkgCache = $this->loadPackageCache();
        $newPackages = [];
        $items = [];
        $stats = ['total' => 0, 'insert' => 0, 'conflict' => 0, 'error' => 0, 'new_pppoe' => 0, 'new_hotspot' => 0, 'new_vouchers' => 0];

        foreach ($rawRows as $idx => $raw) {
            $mapped = $this->applyMap($raw, $colMap, $headers);
            $norm = $this->normalizeRow($mapped, $entity, $idx + 1, $existingKeys, $conflictMode);
            $items[] = $norm;
            $stats['total']++;
            if ($norm['_action'] === 'error') {
                $stats['error']++;
            } elseif ($norm['_action'] === 'conflict') {
                $stats['conflict']++;
            } elseif ($norm['_action'] === 'insert') {
                $stats['insert']++;
                if ($entity === 'customers') {
                    if (($norm['service_type'] ?? 'pppoe') === 'hotspot') {
                        $stats['new_hotspot']++;
                    } else {
                        $stats['new_pppoe']++;
                    }
                } elseif ($entity === 'vouchers' && in_array($norm['status'] ?? 'unused', ['unused', 'active'], true)) {
                    $stats['new_vouchers']++;
                }
            }
            if ($autoCreatePkg && in_array($entity, ['customers', 'vouchers'], true)) {
                $pName = trim((string) ($norm['package_name'] ?? ''));
                if ($pName !== '' && !isset($pkgCache[strtolower($pName)])) {
                    $newPackages[strtolower($pName)] = $pName;
                }
            }
        }

        // Pre-flight SaaS Tenant quota check
        $quotaErr = '';
        try {
            if ($entity === 'customers') {
                if ($stats['new_pppoe'] > 0) {
                    TenantContext::checkQuota($this->db, 'pppoe', $stats['new_pppoe']);
                }
                if ($stats['new_hotspot'] > 0) {
                    TenantContext::checkQuota($this->db, 'hotspot', $stats['new_hotspot']);
                }
            } elseif ($entity === 'vouchers' && $stats['new_vouchers'] > 0) {
                TenantContext::checkQuota($this->db, 'vouchers', $stats['new_vouchers']);
            }
        } catch (\RuntimeException $qe) {
            $quotaErr = $qe->getMessage();
        }

        return [
            'source_system' => $sourceSystem,
            'detected_format' => $detectedFormat,
            'entity_type' => $entity,
            'headers' => $headers,
            'column_map' => $colMap,
            'stats' => $stats,
            'quota_error' => $quotaErr,
            'new_packages' => $newPackages,
            'items' => $items,
        ];
    }

    private function detectFormat(string $text, string $sourceSystem): string
    {
        $t = ltrim($text);
        if (str_starts_with($t, '[') || str_starts_with($t, '{')) {
            return 'json';
        }
        if (preg_match('/^\s*\/(ppp|ip\s+hotspot)\b/m', $text)) {
            return 'rsc';
        }
        if (preg_match('/\bINSERT\s+INTO\s+[`"]?(radcheck|radusergroup|radreply|radgroupreply)/i', $text)) {
            return 'sql';
        }
        if ($sourceSystem === 'mikrotik_rsc') {
            return 'rsc';
        }
        if ($sourceSystem === 'freeradius_sql') {
            return 'sql';
        }
        return 'csv';
    }

    /** @return array{0: list<string>, 1: list<array<string, mixed>>} */
    private function parseJson(string $text, string $entity): array
    {
        $decoded = json_decode($text, true);
        if (!is_array($decoded)) {
            throw new \InvalidArgumentException('Format JSON tidak valid.');
        }
        if (!array_is_list($decoded)) {
            $decoded = $decoded[$entity] ?? ($decoded['data'] ?? ($decoded['rows'] ?? [$decoded]));
        }
        if (!is_array($decoded) || empty($decoded)) {
            return [[], []];
        }
        $rows = [];
        $headerSet = [];
        foreach ($decoded as $r) {
            if (!is_array($r)) {
                continue;
            }
            $rows[] = $r;
            foreach (array_keys($r) as $k) {
                $headerSet[(string) $k] = true;
            }
        }
        return [array_keys($headerSet), $rows];
    }

    /** @return array{0: list<string>, 1: list<array<string, string>>} */
    private function parseCsv(string $text): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $text) ?: [];
        $nonEmpty = array_values(array_filter($lines, fn ($l) => trim($l) !== ''));
        if (count($nonEmpty) < 2) {
            throw new \InvalidArgumentException('File CSV minimal harus memiliki 1 baris header kolom dan 1 baris data.');
        }
        $first = $nonEmpty[0];
        $semi = substr_count($first, ';');
        $comma = substr_count($first, ',');
        $tab = substr_count($first, "\t");
        $delim = ',';
        if ($tab > $comma && $tab > $semi) {
            $delim = "\t";
        } elseif ($semi > $comma) {
            $delim = ';';
        }

        $rawHeaders = str_getcsv($first, $delim);
        $headers = array_values(array_map(fn ($h) => trim((string) $h), $rawHeaders));
        $rows = [];
        for ($i = 1; $i < count($nonEmpty); $i++) {
            $vals = str_getcsv($nonEmpty[$i], $delim);
            if (count($vals) === 1 && trim((string) $vals[0]) === '') {
                continue;
            }
            $row = [];
            foreach ($headers as $colIdx => $hName) {
                if ($hName === '') {
                    continue;
                }
                $row[$hName] = trim((string) ($vals[$colIdx] ?? ''));
            }
            if (!empty(array_filter($row, fn ($v) => $v !== ''))) {
                $rows[] = $row;
            }
        }
        return [$headers, $rows];
    }

    /** @return array{0: list<string>, 1: list<array<string, string>>} */
    private function parseMikrotikRsc(string $text, string $entity): array
    {
        $joined = preg_replace('/\\\\\r?\n\s*/', ' ', $text) ?? $text;
        $lines = preg_split('/\r\n|\n|\r/', $joined) ?: [];
        $section = '';
        $rows = [];
        $headers = [];

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, '/ppp profile')) {
                $section = 'ppp_profile';
                $line = trim(substr($line, strlen('/ppp profile')));
            } elseif (str_starts_with($line, '/ppp secret')) {
                $section = 'ppp_secret';
                $line = trim(substr($line, strlen('/ppp secret')));
            } elseif (str_starts_with($line, '/ip hotspot user profile')) {
                $section = 'hs_profile';
                $line = trim(substr($line, strlen('/ip hotspot user profile')));
            } elseif (str_starts_with($line, '/ip hotspot user')) {
                $section = 'hs_user';
                $line = trim(substr($line, strlen('/ip hotspot user')));
            } elseif (str_starts_with($line, '/')) {
                $section = '';
                continue;
            }

            if ($line === '' || (!str_starts_with($line, 'add ') && !str_contains($line, '='))) {
                continue;
            }
            $attrs = [];
            if (preg_match_all('/([a-zA-Z0-9_-]+)=("(?:\\\\.|[^"])*"|\S+)/', $line, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $k = strtolower($m[1]);
                    $v = $m[2];
                    if (strlen($v) >= 2 && $v[0] === '"' && substr($v, -1) === '"') {
                        $v = stripcslashes(substr($v, 1, -1));
                    }
                    $attrs[$k] = $v;
                }
            }
            if (empty($attrs) || empty($attrs['name'])) {
                continue;
            }

            $uName = trim((string) $attrs['name']);
            if ($entity === 'packages' && in_array($section, ['ppp_profile', 'hs_profile'], true)) {
                if (in_array(strtolower($uName), ['default', 'default-encryption'], true)) {
                    continue;
                }
                $rows[] = [
                    'name' => $uName,
                    'mikrotik_profile' => $uName,
                    'category' => $section === 'hs_profile' ? 'hotspot' : 'pppoe',
                    'rate_limit' => (string) ($attrs['rate-limit'] ?? ''),
                    'ip_pool' => (string) ($attrs['remote-address'] ?? ($attrs['address-pool'] ?? '')),
                    'shared_users' => (string) ($attrs['shared-users'] ?? '1'),
                ];
            } elseif ($entity === 'vouchers' && $section === 'hs_user') {
                if (str_starts_with($uName, 'default-trial')) {
                    continue;
                }
                $rows[] = [
                    'code' => $uName,
                    'password' => (string) ($attrs['password'] ?? $uName),
                    'package_name' => (string) ($attrs['profile'] ?? 'Hotspot'),
                    'status' => (($attrs['disabled'] ?? 'no') === 'yes') ? 'expired' : 'unused',
                    'notes' => (string) ($attrs['comment'] ?? 'Import .rsc MikroTik'),
                ];
            } elseif ($entity === 'customers' && in_array($section, ['ppp_secret', 'hs_user', ''], true)) {
                $cmt = trim((string) ($attrs['comment'] ?? ''));
                $isHs = $section === 'hs_user';
                $rows[] = [
                    'full_name' => $cmt !== '' ? $cmt : $uName,
                    'pppoe_username' => $uName,
                    'pppoe_password' => (string) ($attrs['password'] ?? ''),
                    'service_type' => $isHs ? 'hotspot' : (!empty($attrs['remote-address']) ? 'dedicated' : 'pppoe'),
                    'package_name' => (string) ($attrs['profile'] ?? ($isHs ? 'Hotspot' : 'Default')),
                    'static_ip' => (string) ($attrs['remote-address'] ?? ($attrs['address'] ?? '')),
                    'mac_address' => (string) ($attrs['caller-id'] ?? ($attrs['mac-address'] ?? '')),
                    'status' => (($attrs['disabled'] ?? 'no') === 'yes') ? 'isolated' : 'active',
                    'notes' => $cmt,
                ];
            }
        }

        if (!empty($rows)) {
            $headers = array_keys($rows[0]);
        }
        return [$headers, $rows];
    }

    /** @return array{0: list<string>, 1: list<array<string, string>>} */
    private function parseFreeRadiusSql(string $text, string $entity): array
    {
        $users = [];
        $groups = [];

        if (preg_match_all('/INSERT\s+INTO\s+[`"]?(radcheck|radreply|radusergroup|radgroupreply)[`"]?\s*(?:\(([^)]*)\))?\s*VALUES\s*(.+?);/is', $text, $stmts, PREG_SET_ORDER)) {
            foreach ($stmts as $st) {
                $tbl = strtolower($st[1]);
                $colsRaw = trim((string) ($st[2] ?? ''));
                $cols = $colsRaw !== ''
                    ? array_map(fn ($c) => strtolower(trim($c, " \t\n\r`\"")), explode(',', $colsRaw))
                    : null;
                $tuples = $this->parseSqlValueTuples($st[3]);

                foreach ($tuples as $vals) {
                    $assoc = [];
                    if ($cols && count($cols) <= count($vals)) {
                        foreach ($cols as $i => $cName) {
                            $assoc[$cName] = $vals[$i] ?? '';
                        }
                    } else {
                        // Standard FreeRADIUS positional fallback: (id, username, attribute, op, value) or (username, groupname, priority)
                        if ($tbl === 'radusergroup') {
                            $assoc = ['username' => $vals[0] ?? '', 'groupname' => $vals[1] ?? ''];
                        } else {
                            $offset = (count($vals) >= 5 && is_numeric($vals[0])) ? 1 : 0;
                            $assoc = [
                                ($tbl === 'radgroupreply' ? 'groupname' : 'username') => $vals[$offset] ?? '',
                                'attribute' => $vals[$offset + 1] ?? '',
                                'op' => $vals[$offset + 2] ?? ':=',
                                'value' => $vals[$offset + 3] ?? '',
                            ];
                        }
                    }

                    if ($tbl === 'radgroupreply') {
                        $gn = trim((string) ($assoc['groupname'] ?? ''));
                        if ($gn === '') {
                            continue;
                        }
                        if (!isset($groups[$gn])) {
                            $groups[$gn] = ['name' => $gn, 'mikrotik_profile' => $gn, 'rate_limit' => '', 'ip_pool' => ''];
                        }
                        $attr = (string) ($assoc['attribute'] ?? '');
                        $val = (string) ($assoc['value'] ?? '');
                        if ($attr === 'Mikrotik-Rate-Limit') {
                            $groups[$gn]['rate_limit'] = $val;
                        } elseif ($attr === 'Framed-Pool') {
                            $groups[$gn]['ip_pool'] = $val;
                        }
                    } else {
                        $un = trim((string) ($assoc['username'] ?? ''));
                        if ($un === '') {
                            continue;
                        }
                        if (!isset($users[$un])) {
                            $users[$un] = ['username' => $un, 'password' => '', 'group' => '', 'static_ip' => '', 'mac_address' => '', 'rate_limit' => ''];
                        }
                        if ($tbl === 'radusergroup') {
                            $users[$un]['group'] = trim((string) ($assoc['groupname'] ?? ''));
                        } else {
                            $attr = (string) ($assoc['attribute'] ?? '');
                            $val = (string) ($assoc['value'] ?? '');
                            if (in_array($attr, ['Cleartext-Password', 'User-Password'], true)) {
                                $users[$un]['password'] = $val;
                            } elseif ($attr === 'Framed-IP-Address') {
                                $users[$un]['static_ip'] = $val;
                            } elseif ($attr === 'Calling-Station-Id') {
                                $users[$un]['mac_address'] = $val;
                            } elseif ($attr === 'Mikrotik-Rate-Limit') {
                                $users[$un]['rate_limit'] = $val;
                            }
                        }
                    }
                }
            }
        }

        $rows = [];
        if ($entity === 'packages') {
            foreach ($groups as $g) {
                $rows[] = [
                    'name' => $g['name'],
                    'mikrotik_profile' => $g['mikrotik_profile'],
                    'category' => str_contains(strtoupper($g['name']), 'HS') ? 'hotspot' : 'pppoe',
                    'rate_limit' => $g['rate_limit'],
                    'ip_pool' => $g['ip_pool'],
                ];
            }
        } elseif ($entity === 'vouchers') {
            foreach ($users as $u) {
                $rows[] = [
                    'code' => $u['username'],
                    'password' => $u['password'] ?: $u['username'],
                    'package_name' => $u['group'] ?: 'Hotspot',
                    'rate_limit' => $u['rate_limit'],
                    'status' => 'unused',
                ];
            }
        } else {
            foreach ($users as $u) {
                $isHs = str_contains(strtoupper($u['group']), 'HS') || str_contains(strtoupper($u['group']), 'HOTSPOT');
                $rows[] = [
                    'full_name' => $u['username'],
                    'pppoe_username' => $u['username'],
                    'pppoe_password' => $u['password'] ?: '123456',
                    'service_type' => !empty($u['static_ip']) ? 'dedicated' : ($isHs ? 'hotspot' : 'pppoe'),
                    'package_name' => $u['group'] ?: 'Default',
                    'rate_limit' => $u['rate_limit'] ?: ($groups[$u['group']]['rate_limit'] ?? ''),
                    'static_ip' => $u['static_ip'],
                    'mac_address' => $u['mac_address'],
                    'status' => 'active',
                ];
            }
        }
        $headers = !empty($rows) ? array_keys($rows[0]) : [];
        return [$headers, $rows];
    }

    /** @return list<list<string>> */
    private function parseSqlValueTuples(string $valuesStr): array
    {
        $tuples = [];
        $len = strlen($valuesStr);
        $i = 0;
        while ($i < $len) {
            if ($valuesStr[$i] === '(') {
                $i++;
                $vals = [];
                $cur = '';
                $inQuote = false;
                $quoteChar = '';
                while ($i < $len) {
                    $ch = $valuesStr[$i];
                    if ($inQuote) {
                        if ($ch === '\\' && $i + 1 < $len) {
                            $cur .= $valuesStr[$i + 1];
                            $i += 2;
                            continue;
                        }
                        if ($ch === $quoteChar) {
                            $inQuote = false;
                        } else {
                            $cur .= $ch;
                        }
                    } else {
                        if ($ch === '\'' || $ch === '"') {
                            $inQuote = true;
                            $quoteChar = $ch;
                        } elseif ($ch === ',') {
                            $vals[] = trim($cur);
                            $cur = '';
                        } elseif ($ch === ')') {
                            $vals[] = trim($cur);
                            $tuples[] = $vals;
                            break;
                        } else {
                            $cur .= $ch;
                        }
                    }
                    $i++;
                }
            }
            $i++;
        }
        return $tuples;
    }

    private static function targetFieldsMap(): array
    {
        return [
            'customers' => [
                'customer_code' => 'Kode Pelanggan / ID',
                'full_name' => 'Nama Pelanggan *',
                'pppoe_username' => 'Username PPPoE / Hotspot *',
                'pppoe_password' => 'Password Layanan',
                'service_type' => 'Tipe (pppoe/hotspot/dedicated)',
                'package_name' => 'Nama Paket / Profil',
                'package_price' => 'Harga Paket (Rp)',
                'rate_limit' => 'Bandwidth (mis: 10M/20M)',
                'phone' => 'No. HP / WhatsApp',
                'email' => 'Email',
                'area' => 'Wilayah / Area',
                'address' => 'Alamat Lengkap',
                'static_ip' => 'IP Static / Framed-IP',
                'mac_address' => 'MAC Address / Caller-ID',
                'odp_name' => 'Nama / Kode ODP',
                'billing_day' => 'Tanggal Jatuh Tempo (1-28)',
                'status' => 'Status (active/isolated)',
                'notes' => 'Catatan',
            ],
            'packages' => [
                'code' => 'Kode Paket',
                'name' => 'Nama Paket *',
                'category' => 'Kategori (pppoe/hotspot/dedicated)',
                'rate_limit' => 'Rate Limit (up/down, mis 10M/20M)',
                'speed_down_mbps' => 'Download (Mbps)',
                'speed_up_mbps' => 'Upload (Mbps)',
                'price' => 'Harga Bulanan / Voucher (Rp)',
                'mikrotik_profile' => 'Nama Profil MikroTik / RADIUS',
                'ip_pool' => 'IP Pool',
                'validity_days' => 'Masa Aktif (Hari)',
                'shared_users' => 'Shared Users',
            ],
            'vouchers' => [
                'batch_code' => 'Kode Batch',
                'code' => 'Kode / Username Voucher *',
                'password' => 'Password Voucher',
                'package_name' => 'Profil / Paket Hotspot',
                'price' => 'Harga Jual (Rp)',
                'rate_limit' => 'Rate Limit',
                'validity_hours' => 'Durasi (Jam)',
                'status' => 'Status (unused/active/expired)',
                'notes' => 'Catatan',
            ],
            'odp' => [
                'code' => 'Kode ODP *',
                'name' => 'Nama ODP',
                'olt_name' => 'Nama OLT',
                'odc_code' => 'Kode ODC',
                'area' => 'Area / Wilayah',
                'total_ports' => 'Jumlah Port',
                'address' => 'Alamat ODP',
                'latitude' => 'Latitude',
                'longitude' => 'Longitude',
            ],
        ];
    }

    /** @return array<string, string> */
    private function autoMapColumns(array $headers, string $entity): array
    {
        $aliases = [
            'customers' => [
                'customer_code' => ['customer_code', 'id_pelanggan', 'kode_pelanggan', 'cid', 'cust_id', 'kode'],
                'full_name' => ['full_name', 'nama_pelanggan', 'nama_lengkap', 'nama', 'name', 'customer_name', 'fullname', 'pelanggan'],
                'pppoe_username' => ['pppoe_username', 'username', 'user', 'pppoe_user', 'user_pppoe', 'secret', 'login', 'akun'],
                'pppoe_password' => ['pppoe_password', 'password', 'pass', 'pwd', 'secret_pass', 'sandi'],
                'service_type' => ['service_type', 'tipe', 'type', 'layanan', 'mode', 'service'],
                'package_name' => ['package_name', 'paket', 'nama_paket', 'profile', 'profil', 'plan', 'groupname', 'package'],
                'package_price' => ['package_price', 'harga', 'price', 'tarif', 'biaya', 'amount', 'abonemen'],
                'rate_limit' => ['rate_limit', 'bandwidth', 'speed', 'limit', 'rate'],
                'phone' => ['phone', 'hp', 'no_hp', 'whatsapp', 'wa', 'no_wa', 'telp', 'telepon', 'mobile'],
                'email' => ['email', 'mail', 'surel'],
                'area' => ['area', 'wilayah', 'zona', 'kecamatan', 'desa', 'cluster'],
                'address' => ['address', 'alamat', 'lokasi'],
                'static_ip' => ['static_ip', 'ip', 'ip_address', 'framed_ip', 'remote_address', 'ip_static'],
                'mac_address' => ['mac_address', 'mac', 'caller_id'],
                'odp_name' => ['odp_name', 'odp', 'kode_odp', 'nama_odp'],
                'billing_day' => ['billing_day', 'jatuh_tempo', 'tgl_tagih', 'due_day'],
                'status' => ['status', 'state', 'aktif'],
                'notes' => ['notes', 'catatan', 'keterangan', 'comment'],
            ],
            'packages' => [
                'code' => ['code', 'kode', 'kode_paket'],
                'name' => ['name', 'nama', 'nama_paket', 'paket', 'profile'],
                'category' => ['category', 'kategori', 'type', 'tipe', 'jenis'],
                'rate_limit' => ['rate_limit', 'bandwidth', 'speed', 'limit'],
                'speed_down_mbps' => ['speed_down_mbps', 'download', 'down_mbps', 'dl'],
                'speed_up_mbps' => ['speed_up_mbps', 'upload', 'up_mbps', 'ul'],
                'price' => ['price', 'harga', 'tarif', 'nominal'],
                'mikrotik_profile' => ['mikrotik_profile', 'profile', 'profil', 'groupname'],
                'ip_pool' => ['ip_pool', 'pool', 'address_pool'],
                'validity_days' => ['validity_days', 'masa_aktif', 'hari', 'days'],
                'shared_users' => ['shared_users', 'shared'],
            ],
            'vouchers' => [
                'batch_code' => ['batch_code', 'batch', 'kode_batch'],
                'code' => ['code', 'kode', 'username', 'user', 'voucher', 'pin'],
                'password' => ['password', 'pass', 'pwd', 'sandi'],
                'package_name' => ['package_name', 'paket', 'profile', 'profil', 'plan'],
                'price' => ['price', 'harga', 'tarif', 'nominal'],
                'rate_limit' => ['rate_limit', 'bandwidth', 'speed'],
                'validity_hours' => ['validity_hours', 'durasi', 'jam', 'hours', 'validity'],
                'status' => ['status', 'state'],
                'notes' => ['notes', 'catatan', 'comment'],
            ],
            'odp' => [
                'code' => ['code', 'kode', 'kode_odp', 'odp_code'],
                'name' => ['name', 'nama', 'nama_odp'],
                'olt_name' => ['olt_name', 'olt', 'nama_olt'],
                'odc_code' => ['odc_code', 'odc', 'kode_odc'],
                'area' => ['area', 'wilayah', 'lokasi'],
                'total_ports' => ['total_ports', 'ports', 'kapasitas', 'jumlah_port'],
                'address' => ['address', 'alamat'],
                'latitude' => ['latitude', 'lat'],
                'longitude' => ['longitude', 'lng', 'lon'],
            ],
        ];

        $normHdrs = [];
        foreach ($headers as $h) {
            $normHdrs[strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', trim($h)) ?? '')] = $h;
        }
        $map = [];
        foreach (($aliases[$entity] ?? []) as $field => $cands) {
            $map[$field] = '';
            foreach ($cands as $alias) {
                if (isset($normHdrs[$alias])) {
                    $map[$field] = $normHdrs[$alias];
                    break;
                }
            }
        }
        return $map;
    }

    private function applyMap(array $raw, array $colMap, array $headers): array
    {
        $out = [];
        foreach ($colMap as $target => $srcHeader) {
            if ($srcHeader !== '' && array_key_exists($srcHeader, $raw)) {
                $out[$target] = trim((string) $raw[$srcHeader]);
            } elseif (array_key_exists($target, $raw)) {
                $out[$target] = trim((string) $raw[$target]);
            } else {
                $out[$target] = '';
            }
        }
        return $out;
    }

    private function normalizeRow(array $m, string $entity, int $rowNo, array $existingKeys, string $conflictMode): array
    {
        $m['_row'] = $rowNo;
        if ($entity === 'packages') {
            $name = trim((string) ($m['name'] ?? ''));
            if ($name === '') {
                $m['_action'] = 'error';
                $m['_reason'] = 'Nama paket kosong';
                return $m;
            }
            $code = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($m['code'] ?? '')) ?? '');
            if ($code === '') {
                $code = 'PKG-' . strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name) ?: 'X', 0, 10));
            }
            $m['code'] = $code;
            $dupKey = strtolower($code);
            $isDup = isset($existingKeys[$dupKey]) || isset($existingKeys[strtolower($name)]);
            $m['_action'] = $isDup ? 'conflict' : 'insert';
            $m['_reason'] = $isDup ? ($conflictMode === 'update' ? 'Update paket yang sudah ada' : 'Sudah ada (lewati)') : 'Paket baru siap import';
            return $m;
        }

        if ($entity === 'odp') {
            $code = strtoupper(trim((string) ($m['code'] ?? '')));
            $name = trim((string) ($m['name'] ?? '')) ?: $code;
            if ($code === '' && $name === '') {
                $m['_action'] = 'error';
                $m['_reason'] = 'Kode / Nama ODP kosong';
                return $m;
            }
            if ($code === '') {
                $code = 'ODP-' . strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name), 0, 10));
            }
            $m['code'] = $code;
            $m['name'] = $name;
            $isDup = isset($existingKeys[strtolower($code)]);
            $m['_action'] = $isDup ? 'conflict' : 'insert';
            $m['_reason'] = $isDup ? ($conflictMode === 'update' ? 'Update ODP' : 'ODP sudah ada') : 'ODP baru';
            return $m;
        }

        if ($entity === 'vouchers') {
            $code = trim((string) ($m['code'] ?? ''));
            if ($code === '') {
                $m['_action'] = 'error';
                $m['_reason'] = 'Kode voucher kosong';
                return $m;
            }
            $m['password'] = trim((string) ($m['password'] ?? '')) ?: $code;
            $st = strtolower(trim((string) ($m['status'] ?? 'unused')));
            $m['status'] = in_array($st, ['unused', 'active', 'expired'], true) ? $st : 'unused';
            $isDup = isset($existingKeys[strtolower($code)]);
            $m['_action'] = $isDup ? 'conflict' : 'insert';
            $m['_reason'] = $isDup ? ($conflictMode === 'update' ? 'Update voucher' : 'Voucher duplikat') : 'Voucher siap import';
            return $m;
        }

        // customers
        $user = trim((string) ($m['pppoe_username'] ?? ''));
        $name = trim((string) ($m['full_name'] ?? '')) ?: $user;
        if ($user === '' && $name === '') {
            $m['_action'] = 'error';
            $m['_reason'] = 'Nama dan Username kosong';
            return $m;
        }
        $stypeRaw = strtolower(trim((string) ($m['service_type'] ?? '')));
        if (str_contains($stypeRaw, 'hotspot') || str_contains($stypeRaw, 'member')) {
            $m['service_type'] = 'hotspot';
        } elseif (str_contains($stypeRaw, 'dedic') || str_contains($stypeRaw, 'static')) {
            $m['service_type'] = 'dedicated';
        } else {
            $m['service_type'] = !empty($m['static_ip']) && $user === '' ? 'dedicated' : 'pppoe';
        }
        $m['full_name'] = $name;
        $m['pppoe_username'] = $user;
        $m['phone'] = $this->normalizePhone((string) ($m['phone'] ?? ''));
        $stRaw = strtolower(trim((string) ($m['status'] ?? 'active')));
        $m['status'] = in_array($stRaw, ['isolated', 'isolir', 'disabled', 'block', 'suspended'], true)
            ? ($stRaw === 'suspended' ? 'suspended' : 'isolated')
            : 'active';

        $dup = ($user !== '' && isset($existingKeys[strtolower($user)]))
            || (!empty($m['customer_code']) && isset($existingKeys[strtolower((string) $m['customer_code'])]));
        $m['_action'] = $dup ? 'conflict' : 'insert';
        $m['_reason'] = $dup ? ($conflictMode === 'update' ? 'Update pelanggan' : 'Username sudah terdaftar') : 'Pelanggan siap import';
        return $m;
    }

    private function loadExistingKeys(string $entity): array
    {
        $keys = [];
        if ($entity === 'packages') {
            foreach ($this->db->query('SELECT code, name FROM packages') as $r) {
                $keys[strtolower((string) $r['code'])] = true;
                $keys[strtolower((string) $r['name'])] = true;
            }
        } elseif ($entity === 'odp') {
            foreach ($this->db->query('SELECT code FROM odp_nodes') as $r) {
                $keys[strtolower((string) $r['code'])] = true;
            }
        } elseif ($entity === 'vouchers') {
            foreach ($this->db->query('SELECT code FROM vouchers') as $r) {
                $keys[strtolower((string) $r['code'])] = true;
            }
        } else {
            foreach ($this->db->query('SELECT customer_code, pppoe_username FROM customers') as $r) {
                if (!empty($r['pppoe_username'])) {
                    $keys[strtolower((string) $r['pppoe_username'])] = true;
                }
                if (!empty($r['customer_code'])) {
                    $keys[strtolower((string) $r['customer_code'])] = true;
                }
            }
        }
        return $keys;
    }

    private function loadPackageCache(): array
    {
        $map = [];
        foreach ($this->db->query('SELECT id, code, name, mikrotik_profile FROM packages') as $p) {
            foreach (['name', 'code', 'mikrotik_profile'] as $k) {
                $v = strtolower(trim((string) ($p[$k] ?? '')));
                if ($v !== '') {
                    $map[$v] = (int) $p['id'];
                }
            }
        }
        return $map;
    }

    private function loadOdpCache(): array
    {
        $map = [];
        foreach ($this->db->query('SELECT id, code, name FROM odp_nodes') as $o) {
            $map[strtolower((string) $o['code'])] = (int) $o['id'];
            $map[strtolower((string) $o['name'])] = (int) $o['id'];
        }
        return $map;
    }

    private function findFallbackPackageId(string $category): int
    {
        $row = $this->db->queryOne('SELECT id FROM packages WHERE category = :c ORDER BY id ASC LIMIT 1', [':c' => $category])
            ?: $this->db->queryOne('SELECT id FROM packages ORDER BY id ASC LIMIT 1');
        return (int) ($row['id'] ?? 0);
    }

    private function resolveOrCreatePackage(
        string $pkgName,
        string $category,
        float $priceHint,
        string $rateLimit,
        bool $autoCreate,
        array &$pkgCache,
        array &$createdPkgIds,
        bool $syncRadius,
        string $now
    ): int {
        $clean = trim($pkgName);
        if ($clean === '') {
            return 0;
        }
        $key = strtolower($clean);
        if (isset($pkgCache[$key])) {
            return (int) $pkgCache[$key];
        }
        if (!$autoCreate) {
            return 0;
        }

        [$upMbps, $downMbps, $normRate] = $this->extractSpeeds($rateLimit, 10, 10);
        $code = 'MIG-' . strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $clean) ?: 'PKG', 0, 8)) . '-' . random_int(10, 99);
        $prof = 'PROF-' . strtoupper(substr(preg_replace('/[^A-Za-z0-9_-]/', '', str_replace(' ', '-', $clean)) ?: 'MIG', 0, 20));
        $id = $this->db->insert('packages', [
            'code' => $code,
            'name' => $clean,
            'category' => in_array($category, ['pppoe', 'hotspot', 'dedicated'], true) ? $category : 'pppoe',
            'speed_down_mbps' => $downMbps,
            'speed_up_mbps' => $upMbps,
            'rate_limit_str' => $normRate,
            'price' => max(0.0, $priceHint),
            'mikrotik_profile' => $prof,
            'validity_days' => $category === 'hotspot' ? 1 : 30,
            'shared_users' => 1,
            'is_active' => 1,
            'created_at' => $now,
        ]);
        $pkgCache[$key] = $id;
        $pkgCache[strtolower($code)] = $id;
        $pkgCache[strtolower($prof)] = $id;
        $createdPkgIds[] = $id;

        if ($syncRadius) {
            $pkgRow = $this->db->queryOne('SELECT * FROM packages WHERE id = :id', [':id' => $id]);
            if ($pkgRow) {
                $this->radius->syncPackageGroup($pkgRow);
            }
        }
        return $id;
    }

    /** @return array{action: string, id: int} */
    private function persistPackageRow(array $it, string $conflictMode, bool $syncRadius, string $now): array
    {
        $code = (string) $it['code'];
        $name = (string) $it['name'];
        $ex = $this->db->queryOne('SELECT id FROM packages WHERE LOWER(code) = LOWER(:c) OR LOWER(name) = LOWER(:n) LIMIT 1', [':c' => $code, ':n' => $name]);
        [$upMbps, $downMbps, $normRate] = $this->extractSpeeds((string) ($it['rate_limit'] ?? ''), (int) ($it['speed_up_mbps'] ?? 10), (int) ($it['speed_down_mbps'] ?? 10));
        $cat = in_array(strtolower((string) ($it['category'] ?? 'pppoe')), ['pppoe', 'hotspot', 'dedicated'], true)
            ? strtolower((string) $it['category'])
            : 'pppoe';
        $vDays = (isset($it['validity_days']) && is_numeric($it['validity_days']) && (int) $it['validity_days'] > 0)
            ? (int) $it['validity_days']
            : ($cat === 'hotspot' ? 1 : 30);
        $shUsr = (isset($it['shared_users']) && is_numeric($it['shared_users']) && (int) $it['shared_users'] > 0)
            ? (int) $it['shared_users']
            : 1;
        $payload = [
            'name' => $name,
            'category' => $cat,
            'speed_down_mbps' => $downMbps,
            'speed_up_mbps' => $upMbps,
            'rate_limit_str' => $normRate,
            'price' => (isset($it['price']) && is_numeric($it['price'])) ? max(0.0, (float) $it['price']) : 0.0,
            'mikrotik_profile' => trim((string) ($it['mikrotik_profile'] ?? '')) ?: ('PROF-' . strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', $code))),
            'ip_pool' => trim((string) ($it['ip_pool'] ?? '')) ?: ($cat === 'hotspot' ? 'POOL-HOTSPOT' : 'POOL-PPPOE'),
            'validity_days' => max(1, $vDays),
            'shared_users' => max(1, $shUsr),
            'is_active' => 1,
        ];
        if ($ex) {
            if ($conflictMode !== 'update') {
                return ['action' => 'skip', 'id' => (int) $ex['id']];
            }
            $this->db->update('packages', $payload, 'id = :id', [':id' => (int) $ex['id']]);
            if ($syncRadius) {
                $pkgRow = $this->db->queryOne('SELECT * FROM packages WHERE id = :id', [':id' => (int) $ex['id']]);
                if ($pkgRow) {
                    $this->radius->syncPackageGroup($pkgRow);
                }
            }
            return ['action' => 'update', 'id' => (int) $ex['id']];
        }
        $payload['code'] = $code;
        $payload['created_at'] = $now;
        $newId = $this->db->insert('packages', $payload);
        if ($syncRadius) {
            $pkgRow = $this->db->queryOne('SELECT * FROM packages WHERE id = :id', [':id' => $newId]);
            if ($pkgRow) {
                $this->radius->syncPackageGroup($pkgRow);
            }
        }
        return ['action' => 'insert', 'id' => $newId];
    }

    /** @return array{action: string, id: int} */
    private function persistCustomerRow(array $it, int $pkgId, ?int $routerId, ?int $odpId, int $popId, string $conflictMode, bool $syncRadius, string $today, string $now): array
    {
        $user = trim((string) ($it['pppoe_username'] ?? ''));
        $code = trim((string) ($it['customer_code'] ?? ''));
        $ex = null;
        if ($user !== '') {
            $ex = $this->db->queryOne('SELECT id, customer_code FROM customers WHERE LOWER(pppoe_username) = LOWER(:u) LIMIT 1', [':u' => $user]);
        }
        if (!$ex && $code !== '') {
            $ex = $this->db->queryOne('SELECT id, customer_code FROM customers WHERE LOWER(customer_code) = LOWER(:c) LIMIT 1', [':c' => $code]);
        }

        $rawBDay = (isset($it['billing_day']) && is_numeric($it['billing_day']) && (int) $it['billing_day'] > 0)
            ? (int) $it['billing_day']
            : 10;
        $bDay = max(1, min(28, $rawBDay));
        $payload = [
            'full_name' => mb_substr((string) ($it['full_name'] ?? $user), 0, 150),
            'phone' => (string) ($it['phone'] ?? '62800000000'),
            'email' => (string) ($it['email'] ?? ''),
            'area' => (string) ($it['area'] ?? ''),
            'address' => (string) ($it['address'] ?? ''),
            'service_type' => (string) ($it['service_type'] ?? 'pppoe'),
            'package_id' => $pkgId > 0 ? $pkgId : null,
            'router_id' => $routerId,
            'odp_id' => $odpId,
            'pppoe_username' => $user,
            'pppoe_password' => trim((string) ($it['pppoe_password'] ?? '')) ?: '123456',
            'static_ip' => (string) ($it['static_ip'] ?? ''),
            'mac_address' => (string) ($it['mac_address'] ?? ''),
            'billing_day' => $bDay,
            'status' => (string) ($it['status'] ?? 'active'),
            'notes' => trim((string) ($it['notes'] ?? 'Migrasi Billing')),
            'pop_id' => $popId,
        ];

        if ($ex) {
            if ($conflictMode !== 'update') {
                return ['action' => 'skip', 'id' => (int) $ex['id']];
            }
            $this->db->update('customers', $payload, 'id = :id', [':id' => (int) $ex['id']]);
            if ($syncRadius && $user !== '') {
                $this->radius->syncCustomer((int) $ex['id']);
            }
            return ['action' => 'update', 'id' => (int) $ex['id']];
        }

        if ($code === '') {
            $code = 'MIG-' . date('ym') . '-' . strtoupper(bin2hex(random_bytes(3)));
        }
        $payload['customer_code'] = $code;
        $payload['join_date'] = $today;
        $payload['created_at'] = $now;
        $newId = $this->db->insert('customers', $payload);
        if ($syncRadius && $user !== '') {
            $this->radius->syncCustomer($newId);
        }
        return ['action' => 'insert', 'id' => $newId];
    }

    /** @return array{action: string, id: int} */
    private function persistVoucherRow(array $it, int $pkgId, ?int $routerId, string $conflictMode, bool $syncRadius, string $now): array
    {
        $code = trim((string) ($it['code'] ?? ''));
        $ex = $this->db->queryOne('SELECT id FROM vouchers WHERE LOWER(code) = LOWER(:c) LIMIT 1', [':c' => $code]);
        $pkgRow = $this->db->queryOne('SELECT name, mikrotik_profile, price FROM packages WHERE id = :id', [':id' => $pkgId]);
        $pass = trim((string) ($it['password'] ?? '')) ?: $code;
        $vPrice = (isset($it['price']) && is_numeric($it['price']) && (float) $it['price'] > 0)
            ? (float) $it['price']
            : (float) ($pkgRow['price'] ?? 0);
        $vHrs = (isset($it['validity_hours']) && is_numeric($it['validity_hours']) && (int) $it['validity_hours'] > 0)
            ? (int) $it['validity_hours']
            : 24;
        $payload = [
            'batch_code' => trim((string) ($it['batch_code'] ?? '')) ?: ('MIG-' . date('Ymd')),
            'password' => $pass,
            'package_id' => $pkgId,
            'router_id' => $routerId,
            'profile_name' => (string) ($pkgRow['mikrotik_profile'] ?? ($it['package_name'] ?? 'Hotspot')),
            'price' => $vPrice,
            'validity_hours' => max(1, $vHrs),
            'status' => (string) ($it['status'] ?? 'unused'),
            'user_mode' => $pass === $code ? 'same' : 'separate',
            'comment' => mb_substr(trim((string) ($it['notes'] ?? 'Migrasi Voucher')), 0, 160),
        ];

        if ($ex) {
            if ($conflictMode !== 'update') {
                return ['action' => 'skip', 'id' => (int) $ex['id']];
            }
            $this->db->update('vouchers', $payload, 'id = :id', [':id' => (int) $ex['id']]);
            if ($syncRadius) {
                $vRow = $this->db->queryOne('SELECT * FROM vouchers WHERE id = :id', [':id' => (int) $ex['id']]);
                if ($vRow) {
                    $this->radius->syncVoucher($vRow);
                }
            }
            return ['action' => 'update', 'id' => (int) $ex['id']];
        }

        $payload['code'] = $code;
        $payload['created_at'] = $now;
        $newId = $this->db->insert('vouchers', $payload);
        if ($syncRadius) {
            $vRow = $this->db->queryOne('SELECT * FROM vouchers WHERE id = :id', [':id' => $newId]);
            if ($vRow) {
                $this->radius->syncVoucher($vRow);
            }
        }
        return ['action' => 'insert', 'id' => $newId];
    }

    /** @return array{action: string, id: int} */
    private function persistOdpRow(array $it, string $conflictMode, int $popId, string $now): array
    {
        $code = (string) $it['code'];
        $ex = $this->db->queryOne('SELECT id FROM odp_nodes WHERE LOWER(code) = LOWER(:c) LIMIT 1', [':c' => $code]);
        $payload = [
            'name' => (string) ($it['name'] ?: $code),
            'olt_name' => trim((string) ($it['olt_name'] ?? '')) ?: 'OLT-MIGRASI',
            'odc_code' => (string) ($it['odc_code'] ?? ''),
            'area' => (string) ($it['area'] ?? ''),
            'address' => (string) ($it['address'] ?? ''),
            'total_ports' => max(2, min(64, (isset($it['total_ports']) && is_numeric($it['total_ports']) && (int) $it['total_ports'] > 0) ? (int) $it['total_ports'] : 8)),
            'latitude' => is_numeric($it['latitude'] ?? '') ? (float) $it['latitude'] : null,
            'longitude' => is_numeric($it['longitude'] ?? '') ? (float) $it['longitude'] : null,
            'status' => 'healthy',
            'pop_id' => $popId,
        ];
        if ($ex) {
            if ($conflictMode !== 'update') {
                return ['action' => 'skip', 'id' => (int) $ex['id']];
            }
            $this->db->update('odp_nodes', $payload, 'id = :id', [':id' => (int) $ex['id']]);
            return ['action' => 'update', 'id' => (int) $ex['id']];
        }
        $payload['code'] = $code;
        $payload['created_at'] = $now;
        $newId = $this->db->insert('odp_nodes', $payload);
        return ['action' => 'insert', 'id' => $newId];
    }

    /** @return array{0: int, 1: int, 2: string} [upMbps, downMbps, normalizedRate] */
    private function extractSpeeds(string $rateLimit, int $defUp = 10, int $defDown = 10): array
    {
        $parsed = $rateLimit !== '' ? RadiusService::parseRateLimitPair($rateLimit) : null;
        if ($parsed) {
            $up = max(1, (int) ($parsed['up_mbps'] ?? $defUp));
            $down = max(1, (int) ($parsed['down_mbps'] ?? $defDown));
            return [$up, $down, $parsed['normalized']];
        }
        $u = max(1, $defUp);
        $d = max(1, $defDown);
        return [$u, $d, "{$u}M/{$d}M"];
    }

    private function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            return '62800000000';
        }
        if (str_starts_with($digits, '0')) {
            return '62' . substr($digits, 1);
        }
        return $digits;
    }
}
