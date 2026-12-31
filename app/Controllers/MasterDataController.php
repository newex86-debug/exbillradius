<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;
use App\Services\MigrationService;
use App\Services\OntStockService;

class MasterDataController
{
    private Database $db;
    private Auth $auth;
    private MigrationService $migration;
    private OntStockService $ontStock;

    public function __construct(Database $db, Auth $auth, ?MigrationService $migration = null, ?OntStockService $ontStock = null)
    {
        $this->db = $db;
        $this->auth = $auth;
        $this->migration = $migration ?? new MigrationService($db, $auth);
        $this->ontStock = $ontStock ?? new OntStockService($db, $auth);
    }

    public function references(?int $popScope = null): never
    {
        $areas = $this->db->query(
            'SELECT a.id, a.code, a.name, a.village, a.district, a.pop_id, p.code AS pop_code, p.city AS pop_city
             FROM areas a
             LEFT JOIN pops p ON p.id = a.pop_id
             WHERE a.is_active = 1' . ($popScope ? ' AND (a.pop_id = :pid OR a.pop_id IS NULL)' : '') . '
             ORDER BY a.name ASC',
            $popScope ? [':pid' => $popScope] : []
        );
        $ontModels = $this->db->query(
            'SELECT id, vendor, model_name, category, sn_prefix
             FROM ont_models
             WHERE is_active = 1
             ORDER BY vendor ASC, model_name ASC'
        );
        $ontStockReady = $this->ontStock->listStock($popScope, 'ready');
        Response::ok([
            'areas'           => $areas,
            'ont_models'      => $ontModels,
            'ont_stock_ready' => $ontStockReady,
        ]);
    }

    public function overview(?int $popScope = null): never
    {
        $areas = $this->db->query(
            "SELECT a.*, p.code AS pop_code, p.city AS pop_city,
                    (SELECT COUNT(*) FROM customers c WHERE LOWER(TRIM(COALESCE(c.area, ''))) = LOWER(TRIM(a.name)) AND c.status != 'terminated') AS customer_count,
                    (SELECT COUNT(*) FROM odp_nodes o WHERE LOWER(TRIM(COALESCE(o.area, ''))) = LOWER(TRIM(a.name))) AS odp_count
             FROM areas a
             LEFT JOIN pops p ON p.id = a.pop_id
             WHERE 1=1" . ($popScope ? ' AND (a.pop_id = :pid OR a.pop_id IS NULL)' : '') . '
             ORDER BY a.is_active DESC, a.name ASC',
            $popScope ? [':pid' => $popScope] : []
        );

        $ontModels = $this->db->query(
            "SELECT m.*,
                    (SELECT COUNT(*) FROM customers c WHERE LOWER(TRIM(COALESCE(c.ont_name, ''))) = LOWER(TRIM(m.model_name)) AND c.status != 'terminated') AS deployed_count
             FROM ont_models m
             ORDER BY m.is_active DESC, m.vendor ASC, m.model_name ASC"
        );

        $pops = $this->db->query(
            'SELECT p.*,
                    (SELECT COUNT(*) FROM customers c WHERE c.pop_id = p.id) AS customers_count,
                    (SELECT COUNT(*) FROM routers r WHERE r.pop_id = p.id) AS routers_count,
                    (SELECT COUNT(*) FROM odp_nodes o WHERE o.pop_id = p.id) AS odps_count
             FROM pops p' . ($popScope ? ' WHERE p.id = :pid' : '') . ' ORDER BY p.code ASC',
            $popScope ? [':pid' => $popScope] : []
        );

        $packages = $this->db->query(
            "SELECT pkg.*,
                    (SELECT COUNT(*) FROM customers c WHERE c.package_id = pkg.id AND c.status != 'terminated') AS subscriber_count
             FROM packages pkg
             ORDER BY pkg.is_active DESC, pkg.price ASC"
        );

        $employees = $this->db->query(
            'SELECT e.*, p.code AS pop_code
             FROM employees e LEFT JOIN pops p ON p.id = e.pop_id'
            . ($popScope ? ' WHERE (e.pop_id = :pid OR e.pop_id IS NULL)' : '') . '
             ORDER BY e.full_name ASC',
            $popScope ? [':pid' => $popScope] : []
        );
        $positions = $this->db->query(
            "SELECT jp.*, jp.name AS title, jp.default_base_salary AS base_salary,
                    (SELECT COUNT(*) FROM employees e WHERE (e.position_id = jp.id OR e.position = jp.name) AND COALESCE(e.status, 'active') != 'terminated') AS headcount
             FROM job_positions jp
             ORDER BY jp.department ASC, jp.hierarchy_rank ASC, jp.name ASC"
        );

        $routers = $this->db->query(
            'SELECT r.id, r.name, r.host, r.mode, r.status, r.isolir_profile, p.code AS pop_code
             FROM routers r LEFT JOIN pops p ON p.id = r.pop_id'
            . ($popScope ? ' WHERE r.pop_id = :pid' : '') . ' ORDER BY r.id ASC',
            $popScope ? [':pid' => $popScope] : []
        );
        $odps = $this->db->query(
            'SELECT o.*, p.code AS pop_code FROM odp_nodes o LEFT JOIN pops p ON p.id = o.pop_id'
            . ($popScope ? ' WHERE o.pop_id = :pid' : '') . ' ORDER BY o.code ASC',
            $popScope ? [':pid' => $popScope] : []
        );
        $resellers = $this->db->query(
            'SELECT r.id, r.code, r.name, r.owner_name, r.phone, r.area, r.pop_id, r.agent_type, r.voucher_discount_pct, r.credit_limit, r.bank_info, r.address, r.tier, r.status, r.balance, p.code AS pop_code
             FROM resellers r LEFT JOIN pops p ON p.id = r.pop_id'
            . ($popScope ? ' WHERE r.pop_id = :pid' : '') . ' ORDER BY r.name ASC',
            $popScope ? [':pid' => $popScope] : []
        );
        $users = $this->db->query(
            "SELECT id, username, full_name, role, email, pop_id, is_active, CASE WHEN COALESCE(is_active, 1) = 1 THEN 'active' ELSE 'inactive' END AS status, last_login AS last_login_at
             FROM users"
            . ($popScope ? ' WHERE (pop_id = :pid OR pop_id IS NULL)' : '')
            . ' ORDER BY id ASC',
            $popScope ? [':pid' => $popScope] : []
        );
        $ontStock = $this->ontStock->listStock($popScope, null);
        $ontStockReadyCount = count(array_filter($ontStock, static fn ($u) => ($u['status'] ?? '') === 'ready'));

        Response::ok([
            'summary' => [
                'areas_count'           => count($areas),
                'ont_models_count'      => count($ontModels),
                'ont_stock_count'       => count($ontStock),
                'ont_stock_ready_count' => $ontStockReadyCount,
                'pops_count'            => count($pops),
                'packages_count'        => count($packages),
                'employees_count'       => count($employees),
                'positions_count'       => count($positions),
                'routers_count'         => count($routers),
                'odps_count'            => count($odps),
                'resellers_count'       => count($resellers),
                'users_count'           => count($users),
            ],
            'areas'      => $areas,
            'ont_models' => $ontModels,
            'ont_stock'  => $ontStock,
            'pops'       => $pops,
            'packages'   => $packages,
            'employees'  => $employees,
            'positions'  => $positions,
            'routers'    => $routers,
            'odps'       => $odps,
            'resellers'  => $resellers,
            'users'      => $users,
        ]);
    }

    public function saveArea(array $actor, ?int $popScope = null): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        $in = Response::input();
        $id = !empty($in['id']) ? (int) $in['id'] : null;
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 120);
        if ($name === '') {
            Response::error('Nama wilayah / area wajib diisi.', 400);
        }
        $code = strtoupper(mb_substr(trim((string) ($in['code'] ?? '')), 0, 40));
        if ($code === '') {
            $seq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM areas')['m'] ?? 0)) + 1;
            $code = 'AREA-' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
        }
        $dupCode = $id
            ? $this->db->queryOne('SELECT id FROM areas WHERE UPPER(code) = :c AND id != :id', [':c' => $code, ':id' => $id])
            : $this->db->queryOne('SELECT id FROM areas WHERE UPPER(code) = :c', [':c' => $code]);
        if ($dupCode) {
            Response::error("Kode wilayah '{$code}' sudah digunakan.", 400);
        }
        $dupName = $id
            ? $this->db->queryOne('SELECT id FROM areas WHERE LOWER(name) = LOWER(:n) AND id != :id', [':n' => $name, ':id' => $id])
            : $this->db->queryOne('SELECT id FROM areas WHERE LOWER(name) = LOWER(:n)', [':n' => $name]);
        if ($dupName) {
            Response::error("Nama wilayah '{$name}' sudah ada di Master Data.", 400);
        }

        $now = date('Y-m-d H:i:s');
        $popId = $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : null);
        $data = [
            'code'       => $code,
            'name'       => $name,
            'village'    => mb_substr(trim((string) ($in['village'] ?? '')), 0, 120),
            'district'   => mb_substr(trim((string) ($in['district'] ?? '')), 0, 120),
            'pop_id'     => $popId,
            'notes'      => mb_substr(trim((string) ($in['notes'] ?? '')), 0, 300),
            'is_active'  => array_key_exists('is_active', $in) ? (!empty($in['is_active']) ? 1 : 0) : 1,
            'updated_at' => $now,
        ];

        if ($id) {
            $old = $this->db->queryOne('SELECT id, name, pop_id FROM areas WHERE id = :id', [':id' => $id]);
            if (!$old) {
                Response::error('Data wilayah tidak ditemukan.', 404);
            }
            if ($popScope && !empty($old['pop_id']) && (int) $old['pop_id'] !== $popScope) {
                Response::error('Akses ditolak: wilayah ini milik POP cabang lain.', 403);
            }
            $this->db->update('areas', $data, 'id = :id', [':id' => $id]);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'MASTER_AREA_UPDATE', "Update master wilayah {$code} ({$name})", 'area', $id);
            Response::ok(['id' => $id, 'code' => $code, 'name' => $name], "Wilayah '{$name}' berhasil diperbarui.");
        }

        $data['created_at'] = $now;
        $newId = $this->db->insert('areas', $data);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'MASTER_AREA_CREATE', "Tambah master wilayah {$code} ({$name})", 'area', $newId);
        Response::ok(['id' => $newId, 'code' => $code, 'name' => $name], "Wilayah '{$name}' ditambahkan ke Master Data.");
    }

    public function deleteArea(int $id, array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        $row = $this->db->queryOne('SELECT id, code, name FROM areas WHERE id = :id', [':id' => $id]);
        if (!$row) {
            Response::error('Data wilayah tidak ditemukan.', 404);
        }
        $this->db->execute('DELETE FROM areas WHERE id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'MASTER_AREA_DELETE', "Hapus master wilayah {$row['code']} ({$row['name']})", 'area', $id);
        Response::ok(null, "Wilayah '{$row['name']}' dihapus dari Master Data.");
    }

    public function saveOntModel(array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        $in = Response::input();
        $id = !empty($in['id']) ? (int) $in['id'] : null;
        $vendor = mb_substr(trim((string) ($in['vendor'] ?? '')), 0, 60);
        $model = mb_substr(trim((string) ($in['model_name'] ?? '')), 0, 120);
        if ($vendor === '' || $model === '') {
            Response::error('Vendor dan Nama/Tipe Model ONT wajib diisi.', 400);
        }
        $dup = $id
            ? $this->db->queryOne('SELECT id FROM ont_models WHERE LOWER(model_name) = LOWER(:m) AND id != :id', [':m' => $model, ':id' => $id])
            : $this->db->queryOne('SELECT id FROM ont_models WHERE LOWER(model_name) = LOWER(:m)', [':m' => $model]);
        if ($dup) {
            Response::error("Model ONT '{$model}' sudah ada di Master Data.", 400);
        }

        $data = [
            'vendor'     => $vendor,
            'model_name' => $model,
            'category'   => mb_substr(trim((string) ($in['category'] ?? 'ONT GPON')) ?: 'ONT GPON', 0, 60),
            'sn_prefix'  => strtoupper(mb_substr(trim((string) ($in['sn_prefix'] ?? '')), 0, 30)),
            'is_active'  => array_key_exists('is_active', $in) ? (!empty($in['is_active']) ? 1 : 0) : 1,
        ];

        if ($id) {
            $ex = $this->db->queryOne('SELECT id FROM ont_models WHERE id = :id', [':id' => $id]);
            if (!$ex) {
                Response::error('Model ONT tidak ditemukan.', 404);
            }
            $this->db->update('ont_models', $data, 'id = :id', [':id' => $id]);
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'MASTER_ONT_UPDATE', "Update tipe ONT {$model}", 'ont_model', $id);
            Response::ok(['id' => $id, 'model_name' => $model], "Tipe ONT '{$model}' berhasil diperbarui.");
        }

        $data['created_at'] = date('Y-m-d H:i:s');
        $newId = $this->db->insert('ont_models', $data);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'MASTER_ONT_CREATE', "Tambah tipe ONT {$model}", 'ont_model', $newId);
        Response::ok(['id' => $newId, 'model_name' => $model], "Tipe ONT '{$model}' ditambahkan ke Master Data.");
    }

    public function deleteOntModel(int $id, array $actor): never
    {
        $this->auth->requireRole($actor, ['superadmin', 'admin']);
        $row = $this->db->queryOne('SELECT id, model_name FROM ont_models WHERE id = :id', [':id' => $id]);
        if (!$row) {
            Response::error('Model ONT tidak ditemukan.', 404);
        }
        $this->db->execute('DELETE FROM ont_models WHERE id = :id', [':id' => $id]);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'MASTER_ONT_DELETE', "Hapus tipe ONT {$row['model_name']}", 'ont_model', $id);
        Response::ok(null, "Tipe ONT '{$row['model_name']}' dihapus dari Master Data.");
    }

    public function saveOntStock(array $actor, ?int $popScope = null): never
    {
        try {
            $res = $this->ontStock->saveUnit(Response::input(), $actor, $popScope);
            Response::ok($res, "Unit ONT '{$res['ont_serial']}' ({$res['status']}) berhasil disimpan ke Stok Gudang.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function deleteOntStock(int $id, array $actor, ?int $popScope = null): never
    {
        try {
            $res = $this->ontStock->deleteUnit($id, $actor, $popScope);
            Response::ok(null, "Unit ONT '{$res['ont_serial']}' dihapus dari Stok Gudang.");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
    }

    public function migrationOverview(?int $popScope = null): never
    {
        Response::ok($this->migration->getOverview($popScope));
    }

    public function migrationPreview(?int $popScope = null): never
    {
        try {
            Response::ok($this->migration->preview(Response::input(), $popScope));
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function migrationExecute(array $actor, ?int $popScope = null): never
    {
        try {
            $res = $this->migration->execute(Response::input(), $actor, $popScope);
            Response::ok($res, "Migrasi {$res['batch_no']} selesai! Masuk: {$res['inserted']} baru, {$res['updated']} update, {$res['skipped']} dilewati.");
        } catch (\InvalidArgumentException $e) {
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function migrationRollback(array $actor): never
    {
        try {
            $in = Response::input();
            $id = (int) ($in['id'] ?? ($_GET['id'] ?? 0));
            $res = $this->migration->rollbackBatch($id, $actor);
            Response::ok($res, "Batch {$res['batch_no']} berhasil di-rollback ({$res['removed_count']} data & RADIUS dibersihkan).");
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400);
        }
    }

    public function migrationTemplate(): never
    {
        $entity = trim((string) ($_GET['entity'] ?? 'customers'));
        $tpl = MigrationService::getCsvTemplate($entity);
        Response::csv($tpl['filename'], $tpl['headers'], $tpl['rows']);
    }
}
