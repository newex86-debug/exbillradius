<?php
namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

/**
 * VizBill Smart Booking, Field Installation & Atomic Activation Engine (PSB Pipeline)
 * - Strict state machine: booked -> survey_scheduled -> installing -> installed_pending_activation -> activated | cancelled
 * - Atomic ODP Port Reservation & Ownership Transfer (prevents double-booking & port count drift)
 * - Smart Pro-Rata + PSB First Invoice Calculation (single source of truth via SmartBillingCycleService)
 * - Full FreeRADIUS + MikroTik + WhatsApp + Payroll PSB Bonus integration
 */
class BookingService
{
    public const STATUSES = [
        'booked',
        'survey_scheduled',
        'installing',
        'installed_pending_activation',
        'activated',
        'cancelled',
    ];

    public const SLOTS = [
        'pagi'      => 'Pagi (08:00 - 11:00)',
        'siang'     => 'Siang (11:00 - 14:00)',
        'sore'      => 'Sore (14:00 - 17:00)',
        'fleksibel' => 'Fleksibel (Menyesuaikan Teknisi)',
    ];

    private Database $db;
    private Auth $auth;
    private BillingService $billing;
    private NotificationService $notifier;
    private SmartBillingCycleService $cycleSvc;

    public function __construct(
        Database $db,
        Auth $auth,
        BillingService $billing,
        NotificationService $notifier,
        SmartBillingCycleService $cycleSvc
    ) {
        $this->db = $db;
        $this->auth = $auth;
        $this->billing = $billing;
        $this->notifier = $notifier;
        $this->cycleSvc = $cycleSvc;
    }

    public static function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/[^0-9]/', '', trim($raw));
        if ($digits === '') {
            return '';
        }
        if (str_starts_with($digits, '0')) {
            $digits = '62' . substr($digits, 1);
        } elseif (!str_starts_with($digits, '62') && strlen($digits) >= 8 && strlen($digits) <= 13) {
            $digits = '62' . $digits;
        }
        return $digits;
    }

    public static function normalizeMac(string $raw): string
    {
        $clean = trim($raw);
        if ($clean === '') {
            return '';
        }
        $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $clean));
        if (strlen($hex) !== 12) {
            throw new \InvalidArgumentException("Format MAC Address '{$raw}' tidak valid (contoh: AA:BB:CC:11:22:33).");
        }
        return implode(':', str_split($hex, 2));
    }

    public static function slotLabel(?string $slot): string
    {
        return self::SLOTS[(string) $slot] ?? (string) ($slot ?: 'Pagi (08:00 - 11:00)');
    }

    public function listBookings(array $filters = [], ?int $popId = null): array
    {
        $where = ['1=1'];
        $params = [];

        if ($popId) {
            $where[] = 'b.pop_id = :pid';
            $params[':pid'] = $popId;
        }
        $status = trim((string) ($filters['status'] ?? ''));
        if ($status === 'ready_group') {
            $where[] = "b.status IN ('installed_pending_activation', 'activated')";
        } elseif ($status !== '' && $status !== 'all' && in_array($status, self::STATUSES, true)) {
            $where[] = 'b.status = :st';
            $params[':st'] = $status;
        }
        $techId = !empty($filters['technician_id']) ? (int) $filters['technician_id'] : 0;
        if ($techId > 0) {
            $where[] = "(b.technician_id = :tid OR REPLACE(REPLACE(REPLACE(COALESCE(b.technician_ids_json, ''), '[', ','), ']', ','), ' ', '') LIKE :tid_like)";
            $params[':tid'] = $techId;
            $params[':tid_like'] = '%,' . $techId . ',%';
        }
        $source = trim((string) ($filters['source_channel'] ?? ''));
        if ($source !== '' && $source !== 'all') {
            $where[] = 'b.source_channel = :src';
            $params[':src'] = $source;
        }
        $serviceType = trim((string) ($filters['service_type'] ?? ''));
        if ($serviceType !== '' && $serviceType !== 'all' && in_array($serviceType, ['pppoe', 'dedicated', 'hotspot'], true)) {
            $where[] = 'b.service_type = :stype';
            $params[':stype'] = $serviceType;
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(b.booking_code LIKE :q OR b.tracking_token LIKE :q2 OR b.full_name LIKE :q3 OR b.phone LIKE :q4 OR b.address LIKE :q5 OR b.area LIKE :q6 OR b.pppoe_username LIKE :q7 OR b.ont_name LIKE :q8 OR b.ont_serial LIKE :q9)';
            $like = '%' . $q . '%';
            $params[':q'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
            $params[':q5'] = $like;
            $params[':q6'] = $like;
            $params[':q7'] = $like;
            $params[':q8'] = $like;
            $params[':q9'] = $like;
        }

        $rows = $this->db->query(
            "SELECT b.*,
                    p.name AS package_name, p.code AS package_code, p.price AS package_price, p.speed_down_mbps, p.speed_up_mbps, p.ppn_included,
                    pop.code AS pop_code, pop.name AS pop_name, pop.city AS pop_city,
                    r.name AS router_name,
                    o.code AS odp_code, o.name AS odp_name, o.total_ports AS odp_total_ports, o.used_ports AS odp_used_ports,
                    c.customer_code, c.status AS customer_status,
                    inv.invoice_no AS first_invoice_no, inv.status AS first_invoice_status, inv.total_amount AS first_invoice_total
             FROM installation_bookings b
             LEFT JOIN packages p ON p.id = b.package_id
             LEFT JOIN pops pop ON pop.id = b.pop_id
             LEFT JOIN routers r ON r.id = b.router_id
             LEFT JOIN odp_nodes o ON o.id = b.odp_id
             LEFT JOIN customers c ON c.id = b.customer_id
             LEFT JOIN invoices inv ON inv.id = b.first_invoice_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY
               CASE b.status
                 WHEN 'installed_pending_activation' THEN 1
                 WHEN 'installing' THEN 2
                 WHEN 'survey_scheduled' THEN 3
                 WHEN 'booked' THEN 4
                 WHEN 'activated' THEN 5
                 ELSE 6
               END ASC,
               b.id DESC",
            $params
        );

        $popWhere = $popId ? ' WHERE pop_id = :pid' : '';
        $popParams = $popId ? [':pid' => $popId] : [];
        $today = date('Y-m-d');
        $monthPrefix = date('Y-m') . '%';
        $now = date('Y-m-d H:i:s');

        $counts = $this->db->queryOne(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN status = 'booked' THEN 1 ELSE 0 END) AS booked_cnt,
                    SUM(CASE WHEN status = 'survey_scheduled' THEN 1 ELSE 0 END) AS scheduled_cnt,
                    SUM(CASE WHEN status = 'installing' THEN 1 ELSE 0 END) AS installing_cnt,
                    SUM(CASE WHEN status = 'installed_pending_activation' THEN 1 ELSE 0 END) AS ready_cnt,
                    SUM(CASE WHEN status = 'activated' THEN 1 ELSE 0 END) AS activated_cnt,
                    SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_cnt,
                    SUM(CASE WHEN status IN ('booked','survey_scheduled','installing','installed_pending_activation') THEN 1 ELSE 0 END) AS open_pipeline_cnt,
                    SUM(CASE WHEN scheduled_date = :today AND status IN ('survey_scheduled','installing') THEN 1 ELSE 0 END) AS today_schedule_cnt,
                    SUM(CASE WHEN status = 'activated' AND activated_at LIKE :m_pref THEN 1 ELSE 0 END) AS activated_month_cnt,
                    SUM(CASE WHEN status IN ('booked','survey_scheduled','installing') AND sla_deadline IS NOT NULL AND sla_deadline < :now THEN 1 ELSE 0 END) AS sla_overdue_cnt
             FROM installation_bookings{$popWhere}",
            array_merge($popParams, [':today' => $today, ':m_pref' => $monthPrefix, ':now' => $now])
        );

        foreach ($rows as &$r) {
            $r['technician_ids'] = $this->decodeBookingTechnicianIds($r);
        }
        unset($r);

        return [
            'items' => $rows,
            'stats' => [
                'total' => (int) ($counts['total'] ?? 0),
                'booked' => (int) ($counts['booked_cnt'] ?? 0),
                'survey_scheduled' => (int) ($counts['scheduled_cnt'] ?? 0),
                'installing' => (int) ($counts['installing_cnt'] ?? 0),
                'installed_pending_activation' => (int) ($counts['ready_cnt'] ?? 0),
                'activated' => (int) ($counts['activated_cnt'] ?? 0),
                'cancelled' => (int) ($counts['cancelled_cnt'] ?? 0),
                'open_pipeline' => (int) ($counts['open_pipeline_cnt'] ?? 0),
                'today_schedule' => (int) ($counts['today_schedule_cnt'] ?? 0),
                'activated_month' => (int) ($counts['activated_month_cnt'] ?? 0),
                'sla_overdue' => (int) ($counts['sla_overdue_cnt'] ?? 0),
            ],
            'technicians' => $this->listTechnicians($popId, $today),
        ];
    }

    public function getBookingDetail(int $id): array
    {
        $b = $this->db->queryOne(
            "SELECT b.*,
                    p.name AS package_name, p.code AS package_code, p.price AS package_price, p.speed_down_mbps, p.speed_up_mbps,
                    p.category AS package_category, p.access_type AS package_access_type, p.shared_users AS package_shared_users,
                    p.mikrotik_profile, p.ppn_included, p.installation_fee AS pkg_installation_fee, p.free_installation AS pkg_free_installation,
                    pop.code AS pop_code, pop.name AS pop_name, pop.city AS pop_city,
                    r.name AS router_name, r.host AS router_host,
                    o.code AS odp_code, o.name AS odp_name, o.olt_name, o.total_ports AS odp_total_ports, o.used_ports AS odp_used_ports,
                    c.customer_code, c.status AS customer_status, c.portal_pin,
                    inv.invoice_no AS first_invoice_no, inv.status AS first_invoice_status, inv.total_amount AS first_invoice_total, inv.paid_amount AS first_invoice_paid,
                    be.full_name AS booking_fee_employee_name, te.full_name AS tech_install_fee_employee_name,
                    bexp.expense_no AS booking_fee_expense_no, texp.expense_no AS tech_install_fee_expense_no
             FROM installation_bookings b
             LEFT JOIN packages p ON p.id = b.package_id
             LEFT JOIN pops pop ON pop.id = b.pop_id
             LEFT JOIN routers r ON r.id = b.router_id
             LEFT JOIN odp_nodes o ON o.id = b.odp_id
             LEFT JOIN customers c ON c.id = b.customer_id
             LEFT JOIN invoices inv ON inv.id = b.first_invoice_id
             LEFT JOIN employees be ON be.id = b.booking_fee_employee_id
             LEFT JOIN employees te ON te.id = b.tech_install_fee_employee_id
             LEFT JOIN expenses bexp ON bexp.id = b.booking_fee_expense_id
             LEFT JOIN expenses texp ON texp.id = b.tech_install_fee_expense_id
             WHERE b.id = :id",
            [':id' => $id]
        );
        if (!$b) {
            throw new \RuntimeException('Data booking tidak ditemukan.');
        }
        $b['technician_ids'] = $this->decodeBookingTechnicianIds($b);

        $logs = $this->db->query(
            'SELECT * FROM installation_logs WHERE booking_id = :id ORDER BY id DESC',
            [':id' => $id]
        );

        $billingPreview = $this->previewActivationBilling($id);
        $employees = $this->listTechnicians(!empty($b['pop_id']) ? (int) $b['pop_id'] : null);
        $cashAccounts = $this->db->query('SELECT id, code, name, account_type, is_default FROM cash_accounts ORDER BY is_default DESC, id ASC');

        return [
            'booking' => $b,
            'logs' => $logs,
            'checklist' => json_decode((string) ($b['checklist_json'] ?? '{}'), true) ?: [],
            'billing_preview' => $billingPreview,
            'global_rules' => $this->cycleSvc->getRules(),
            'employees' => $employees,
            'cash_accounts' => $cashAccounts,
        ];
    }

    public function listTechnicians(?int $popId = null, ?string $date = null): array
    {
        $targetDate = ($date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) ? $date : date('Y-m-d');
        $emps = $this->db->query(
            "SELECT e.id, e.employee_code, e.full_name, e.phone, e.department, e.position, e.pop_id,
                    pop.code AS pop_code, jp.psb_install_bonus
             FROM employees e
             LEFT JOIN pops pop ON pop.id = e.pop_id
             LEFT JOIN job_positions jp ON jp.id = e.position_id
             WHERE e.status = 'active'
             ORDER BY
               CASE WHEN e.department LIKE '%Teknisi%' THEN 1 WHEN e.department LIKE '%NOC%' THEN 2 ELSE 3 END ASC,
               " . ($popId ? "CASE WHEN e.pop_id = " . (int) $popId . " THEN 0 ELSE 1 END ASC," : '') . "
               e.full_name ASC"
        );

        $loadRows = $this->db->query(
            "SELECT technician_id, technician_ids_json, scheduled_slot
             FROM installation_bookings
             WHERE scheduled_date = :d
               AND (technician_id IS NOT NULL OR technician_ids_json IS NOT NULL)
               AND status IN ('survey_scheduled','installing')",
            [':d' => $targetDate]
        );
        $loadMap = [];
        foreach ($loadRows as $lr) {
            $slotKey = (string) ($lr['scheduled_slot'] ?? '');
            foreach ($this->decodeBookingTechnicianIds($lr) as $tid) {
                $loadMap[$tid]['total'] = ($loadMap[$tid]['total'] ?? 0) + 1;
                if ($slotKey !== '') {
                    $loadMap[$tid]['slots'][$slotKey] = ($loadMap[$tid]['slots'][$slotKey] ?? 0) + 1;
                }
            }
        }

        foreach ($emps as &$e) {
            $tid = (int) $e['id'];
            $e['date_load_total'] = $loadMap[$tid]['total'] ?? 0;
            $e['date_slot_loads'] = $loadMap[$tid]['slots'] ?? [];
            $roleBlob = trim((string) ($e['department'] ?? '') . ' ' . (string) ($e['position'] ?? ''));
            $e['is_field_tech'] = preg_match('/teknisi|technician|noc|ftth|splic|instal|engineer|lapangan|network/i', $roleBlob) === 1;
        }

        return $emps;
    }

    private function decodeBookingTechnicianIds(array $row): array
    {
        $ids = [];
        if (!empty($row['technician_ids_json'])) {
            $decoded = is_array($row['technician_ids_json'])
                ? $row['technician_ids_json']
                : json_decode((string) $row['technician_ids_json'], true);
            if (is_array($decoded)) {
                foreach ($decoded as $v) {
                    $id = (int) $v;
                    if ($id > 0 && !in_array($id, $ids, true)) {
                        $ids[] = $id;
                    }
                }
            }
        }
        $leadId = !empty($row['technician_id']) ? (int) $row['technician_id'] : 0;
        if ($leadId > 0 && !in_array($leadId, $ids, true)) {
            array_unshift($ids, $leadId);
        }
        return $ids;
    }

    private function resolveTechniciansInput(array $in, array $existing = [], string $emptyMessage = 'Pilih minimal 1 teknisi lapangan terlebih dahulu.'): array
    {
        $rawIds = [];
        if (array_key_exists('technician_ids', $in)) {
            $src = $in['technician_ids'];
            if (is_string($src)) {
                $trimmed = trim($src);
                if ($trimmed !== '' && $trimmed[0] === '[') {
                    $decoded = json_decode($trimmed, true);
                    $src = is_array($decoded) ? $decoded : [];
                } elseif ($trimmed !== '') {
                    $src = preg_split('/\s*,\s*/', $trimmed) ?: [];
                } else {
                    $src = [];
                }
            }
            if (is_array($src)) {
                foreach ($src as $v) {
                    $id = (int) $v;
                    if ($id > 0 && !in_array($id, $rawIds, true)) {
                        $rawIds[] = $id;
                    }
                }
            }
        }
        if (!$rawIds && !empty($in['technician_id'])) {
            $tid = (int) $in['technician_id'];
            if ($tid > 0) {
                $rawIds[] = $tid;
            }
        }
        if (!$rawIds && !array_key_exists('technician_ids', $in) && empty($in['technician_id']) && $existing) {
            $rawIds = $this->decodeBookingTechnicianIds($existing);
        }
        if (!$rawIds) {
            throw new \InvalidArgumentException($emptyMessage);
        }

        $placeholders = [];
        $params = [];
        foreach (array_values($rawIds) as $idx => $tid) {
            $ph = ':tid_' . $idx;
            $placeholders[] = $ph;
            $params[$ph] = $tid;
        }
        $empRows = $this->db->query(
            'SELECT id, full_name, phone FROM employees WHERE id IN (' . implode(', ', $placeholders) . ')',
            $params
        );
        $empById = [];
        foreach ($empRows as $er) {
            $empById[(int) $er['id']] = $er;
        }
        $orderedEmps = [];
        foreach ($rawIds as $tid) {
            if (!isset($empById[$tid])) {
                throw new \InvalidArgumentException('Salah satu teknisi yang dipilih tidak ditemukan.');
            }
            $orderedEmps[] = $empById[$tid];
        }

        $names = array_map(static fn (array $e): string => (string) $e['full_name'], $orderedEmps);
        return [
            'ids' => $rawIds,
            'lead_id' => $rawIds[0],
            'ids_json' => json_encode(array_values($rawIds)),
            'names_str' => implode(', ', $names),
            'employees' => $orderedEmps,
        ];
    }

    public function getOdpPortMatrix(int $odpId, ?int $excludeBookingId = null, ?int $excludeCustomerId = null): array
    {
        $odp = $this->db->queryOne('SELECT * FROM odp_nodes WHERE id = :id', [':id' => $odpId]);
        if (!$odp) {
            throw new \RuntimeException('Node ODP tidak ditemukan.');
        }
        $totalPorts = max(1, (int) ($odp['total_ports'] ?? 8));

        $custRows = $this->db->query(
            "SELECT id, customer_code, full_name, odp_port FROM customers
             WHERE odp_id = :oid AND status != 'terminated' AND odp_port > 0",
            [':oid' => $odpId]
        );
        $bookRows = $this->db->query(
            "SELECT id, booking_code, full_name, odp_port, status FROM installation_bookings
             WHERE odp_id = :oid AND odp_port_reserved = 1 AND status NOT IN ('activated','cancelled') AND odp_port > 0",
            [':oid' => $odpId]
        );

        $custByPort = [];
        foreach ($custRows as $cr) {
            $custByPort[(int) $cr['odp_port']] = $cr;
        }
        $bookByPort = [];
        foreach ($bookRows as $br) {
            $bookByPort[(int) $br['odp_port']] = $br;
        }

        $ports = [];
        $firstFree = null;
        $freeCount = 0;
        for ($p = 1; $p <= $totalPorts; $p++) {
            if (isset($custByPort[$p])) {
                $isSelfCust = $excludeCustomerId && (int) $custByPort[$p]['id'] === $excludeCustomerId;
                $ports[] = [
                    'port' => $p,
                    'status' => $isSelfCust ? 'self' : 'customer',
                    'owner_code' => $custByPort[$p]['customer_code'],
                    'owner_name' => $custByPort[$p]['full_name'],
                ];
                if ($isSelfCust && $firstFree === null) {
                    $firstFree = $p;
                }
            } elseif (isset($bookByPort[$p])) {
                $isSelf = $excludeBookingId && (int) $bookByPort[$p]['id'] === $excludeBookingId;
                $ports[] = [
                    'port' => $p,
                    'status' => $isSelf ? 'self' : 'booking',
                    'owner_code' => $bookByPort[$p]['booking_code'],
                    'owner_name' => $bookByPort[$p]['full_name'],
                ];
                if ($isSelf && $firstFree === null) {
                    $firstFree = $p;
                }
            } else {
                $ports[] = [
                    'port' => $p,
                    'status' => 'free',
                    'owner_code' => null,
                    'owner_name' => null,
                ];
                $freeCount++;
                if ($firstFree === null) {
                    $firstFree = $p;
                }
            }
        }

        $actualUsed = 0;
        foreach ($ports as $pt) {
            if ($pt['status'] !== 'free') {
                $actualUsed++;
            }
        }
        $actualUsed = min($totalPorts, $actualUsed);
        if ((int) ($odp['used_ports'] ?? 0) !== $actualUsed) {
            $this->db->execute('UPDATE odp_nodes SET used_ports = :u WHERE id = :id', [':u' => $actualUsed, ':id' => $odpId]);
            $odp['used_ports'] = $actualUsed;
        }

        return [
            'odp' => $odp,
            'total_ports' => $totalPorts,
            'used_count' => $actualUsed,
            'free_count' => $freeCount,
            'first_free_port' => $firstFree,
            'ports' => $ports,
        ];
    }

    public function createBooking(array $in, ?array $actor = null, bool $isPublic = false): array
    {
        $fullName = trim((string) ($in['full_name'] ?? ''));
        $phone = self::normalizePhone((string) ($in['phone'] ?? ''));
        $address = trim((string) ($in['address'] ?? ''));
        if ($fullName === '' || strlen($phone) < 9 || $address === '') {
            throw new \InvalidArgumentException('Nama lengkap, nomor WhatsApp valid (min. 9 digit), dan alamat pemasangan wajib diisi.');
        }

        $packageId = (int) ($in['package_id'] ?? 0);
        $pkg = $this->db->queryOne('SELECT * FROM packages WHERE id = :id AND is_active = 1', [':id' => $packageId]);
        if (!$pkg) {
            throw new \InvalidArgumentException('Paket internet yang dipilih tidak ditemukan atau nonaktif.');
        }

        $serviceType = (string) ($in['service_type'] ?? ($pkg['category'] ?? 'pppoe'));
        $pkgAt = strtolower((string) ($pkg['access_type'] ?? ($pkg['category'] ?? 'pppoe')));
        if ($pkgAt === 'hotspot' || ($pkg['category'] ?? '') === 'hotspot') {
            $serviceType = 'hotspot';
        } elseif ($pkgAt === 'static_ip' || ($pkg['category'] ?? '') === 'dedicated') {
            $serviceType = 'dedicated';
        } elseif (!in_array($serviceType, ['pppoe', 'hotspot', 'dedicated'], true)) {
            $serviceType = 'pppoe';
        }
        $isHotspot = $serviceType === 'hotspot';

        // Duplicate open-booking protection for the same WhatsApp number
        $allowDup = !$isPublic && !empty($in['allow_duplicate']);
        if (!$allowDup) {
            $dupBooking = $this->db->queryOne(
                "SELECT booking_code, status FROM installation_bookings
                 WHERE phone = :ph AND status NOT IN ('activated', 'cancelled')
                 ORDER BY id DESC LIMIT 1",
                [':ph' => $phone]
            );
            if ($dupBooking) {
                throw new \RuntimeException("Nomor WhatsApp ini sudah memiliki booking aktif ({$dupBooking['booking_code']} • Status: {$dupBooking['status']}). Lacak atau lanjutkan booking tersebut.");
            }
        }

        $popId = !empty($in['pop_id']) ? (int) $in['pop_id'] : 1;
        $pop = $this->db->queryOne('SELECT id, city, name FROM pops WHERE id = :id', [':id' => $popId]);
        if (!$pop) {
            $pop = $this->db->queryOne('SELECT id, city, name FROM pops ORDER BY id ASC LIMIT 1');
            $popId = $pop ? (int) $pop['id'] : 1;
        }

        $area = trim((string) ($in['area'] ?? ''));
        if ($area === '') {
            $area = trim((string) ($pop['city'] ?? ($pop['name'] ?? 'Pusat'))) ?: 'Pusat';
        }

        $prefDate = trim((string) ($in['preferred_date'] ?? ''));
        if ($prefDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $prefDate)) {
            $prefDate = date('Y-m-d', strtotime('+1 day'));
        }
        $rawPrefSlot = (string) ($in['preferred_slot'] ?? 'pagi');
        $prefSlot = in_array($rawPrefSlot, array_keys(self::SLOTS), true) ? $rawPrefSlot : 'pagi';

        // Security: public callers cannot force complimentary/custom fee/discount
        $isFree = (!$isPublic && !empty($in['is_free'])) ? 1 : 0;
        $freeCat = $isFree ? mb_substr(trim((string) ($in['free_category'] ?? 'Promo / Trial')), 0, 60) : '';
        $freeReason = $isFree ? mb_substr(trim((string) ($in['free_reason'] ?? '')), 0, 250) : '';
        $monthlyDisc = $isPublic ? 0.0 : max(0.0, (float) ($in['monthly_discount'] ?? 0));

        $rawPsbMode = $isPublic ? 'normal' : (string) ($in['installation_fee_mode'] ?? 'normal');
        $psbMode = in_array($rawPsbMode, ['normal', 'free_promo', 'custom'], true) ? $rawPsbMode : 'normal';
        if ($isFree || $psbMode === 'free_promo') {
            $psbFee = 0.0;
            $psbMode = 'free_promo';
        } elseif ($psbMode === 'custom') {
            $psbFee = max(0.0, (float) ($in['installation_fee'] ?? 0));
        } else {
            $psbFee = !empty($pkg['free_installation']) ? 0.0 : (float) ($pkg['installation_fee'] ?? 250000);
            if ($psbFee <= 0) {
                $psbMode = 'free_promo';
            }
        }

        $rawSource = (string) ($in['source_channel'] ?? 'admin');
        $sourceChannel = $isPublic
            ? 'portal_web'
            : (in_array($rawSource, ['admin', 'portal_web', 'whatsapp', 'sales', 'reseller'], true)
                ? $rawSource
                : 'admin');

        $policy = (!$isPublic && in_array((string) ($in['activation_payment_policy'] ?? ''), ['pay_first', 'post_install', 'free_promo'], true))
            ? (string) $in['activation_payment_policy']
            : ($isFree || $psbFee <= 0 ? 'post_install' : 'post_install');

        $routerId = (!$isPublic && !empty($in['router_id'])) ? (int) $in['router_id'] : null;
        if (!$routerId) {
            $rt = $this->db->queryOne('SELECT id FROM routers WHERE pop_id = :pid ORDER BY id ASC LIMIT 1', [':pid' => $popId])
                ?: $this->db->queryOne('SELECT id FROM routers ORDER BY id ASC LIMIT 1');
            $routerId = $rt ? (int) $rt['id'] : null;
        }

        $now = date('Y-m-d H:i:s');
        $ym = date('Ym');
        $seq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM installation_bookings')['m'] ?? 0)) + 1;
        $code = "PSB/{$ym}/" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        while ($this->db->queryOne('SELECT id FROM installation_bookings WHERE booking_code = :c', [':c' => $code])) {
            $seq++;
            $code = "PSB/{$ym}/" . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }

        $token = 'TRK-' . strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));
        while ($this->db->queryOne('SELECT id FROM installation_bookings WHERE tracking_token = :t', [':t' => $token])) {
            $token = 'TRK-' . strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));
        }

        $actorName = $actor['full_name'] ?? ($isPublic ? 'Portal Mandiri' : 'Admin');

        $this->db->beginTransaction();
        try {
            $geo = $this->normalizeGeoPair($in);

            $bookingId = $this->db->insert('installation_bookings', [
                'booking_code' => $code,
                'tracking_token' => $token,
                'full_name' => $fullName,
                'phone' => $phone,
                'email' => trim((string) ($in['email'] ?? '')),
                'identity_no' => trim((string) ($in['identity_no'] ?? '')),
                'address' => $address,
                'area' => $area,
                'latitude' => $geo['latitude'],
                'longitude' => $geo['longitude'],
                'pop_id' => $popId,
                'service_type' => $serviceType,
                'package_id' => $packageId,
                'installation_fee_mode' => $psbMode,
                'installation_fee_enabled' => $psbFee > 0 ? 1 : 0,
                'installation_fee' => $psbFee,
                'booking_fee_enabled' => (!$isPublic && !empty($in['booking_fee_enabled']) && (float) ($in['booking_fee'] ?? 0) > 0) ? 1 : 0,
                'booking_fee' => (!$isPublic && !empty($in['booking_fee_enabled'])) ? max(0.0, round((float) ($in['booking_fee'] ?? 0))) : 0.0,
                'monthly_discount' => $monthlyDisc,
                'billing_cycle_type' => trim((string) ($in['billing_cycle_type'] ?? 'inherit')) ?: 'inherit',
                'payment_mode' => trim((string) ($in['payment_mode'] ?? 'inherit')) ?: 'inherit',
                'due_mode' => trim((string) ($in['due_mode'] ?? 'inherit')) ?: 'inherit',
                'invoice_issue_day' => !empty($in['invoice_issue_day']) ? max(1, min(28, (int) $in['invoice_issue_day'])) : null,
                'prorata_mode' => trim((string) ($in['prorata_mode'] ?? 'inherit')) ?: 'inherit',
                'default_payment_method' => trim((string) ($in['default_payment_method'] ?? 'inherit')) ?: 'inherit',
                'is_free' => $isFree,
                'free_category' => $freeCat,
                'free_reason' => $freeReason,
                'source_channel' => $sourceChannel,
                'reseller_id' => (!$isPublic && !empty($in['reseller_id'])) ? (int) $in['reseller_id'] : null,
                'sales_employee_id' => (!$isPublic && !empty($in['sales_employee_id'])) ? (int) $in['sales_employee_id'] : null,
                'preferred_date' => $prefDate,
                'preferred_slot' => $prefSlot,
                'scheduled_date' => (!$isPublic && !empty($in['scheduled_date'])) ? (string) $in['scheduled_date'] : $prefDate,
                'scheduled_slot' => (!$isPublic && !empty($in['scheduled_slot'])) ? (string) $in['scheduled_slot'] : $prefSlot,
                'router_id' => $routerId,
                'odp_id' => null,
                'odp_port' => 0,
                'odp_port_reserved' => 0,
                'activation_payment_policy' => $policy,
                'status' => 'booked',
                'survey_result' => 'pending',
                'notes' => trim((string) ($in['notes'] ?? '')),
                'sla_deadline' => date('Y-m-d H:i:s', strtotime('+24 hours')),
                'created_by' => $actorName,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->logStep($bookingId, null, 'booked', 'Booking Pasang Baru Diterima', "Booking {$code} masuk via {$sourceChannel} untuk paket {$pkg['name']}.", $actorName);

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        // Optional immediate schedule & technician dispatch right from admin creation modal
        if (!$isPublic && (!empty($in['technician_ids']) || !empty($in['technician_id']))) {
            $this->scheduleBooking($bookingId, $in, $actor ?? ['id' => null, 'full_name' => $actorName], false);
        } elseif ($isPublic || !empty($in['notify_wa'])) {
            $msg = $this->notifier->renderTemplate('BOOKING_CREATED', [
                'nama' => $fullName,
                'booking_code' => $code,
                'tracking_token' => $token,
                'paket' => $pkg['name'],
                'jadwal' => $prefDate . ' (' . self::slotLabel($prefSlot) . ')',
            ]);
            $this->notifier->sendWhatsApp(null, $fullName, $phone, $msg, 'BOOKING_CREATED');
        }

        $this->auth->audit($actor['id'] ?? null, $actorName, 'BOOKING_CREATE', "Booking baru {$code} — {$fullName} ({$pkg['name']}) [{$sourceChannel}]", 'booking', $bookingId);

        return [
            'id' => $bookingId,
            'booking_code' => $code,
            'tracking_token' => $token,
            'status' => (!$isPublic && (!empty($in['technician_ids']) || !empty($in['technician_id']))) ? 'survey_scheduled' : 'booked',
        ];
    }

    public function scheduleBooking(int $id, array $in, array $actor, bool $audit = true): array
    {
        $now = date('Y-m-d H:i:s');
        $warnings = [];

        $this->db->beginTransaction();
        try {
            $b = $this->db->queryOne('SELECT * FROM installation_bookings WHERE id = :id', [':id' => $id]);
            if (!$b) {
                throw new \RuntimeException('Booking tidak ditemukan.');
            }
            if (in_array($b['status'], ['activated', 'cancelled'], true)) {
                throw new \RuntimeException("Booking berstatus '{$b['status']}' tidak dapat dijadwalkan ulang.");
            }

            $schedDate = trim((string) ($in['scheduled_date'] ?? ($b['scheduled_date'] ?: $b['preferred_date'] ?: date('Y-m-d'))));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $schedDate)) {
                throw new \InvalidArgumentException('Format tanggal jadwal harus YYYY-MM-DD.');
            }
            $schedSlot = in_array((string) ($in['scheduled_slot'] ?? ($b['scheduled_slot'] ?: 'pagi')), array_keys(self::SLOTS), true)
                ? (string) ($in['scheduled_slot'] ?? ($b['scheduled_slot'] ?: 'pagi'))
                : 'pagi';

            $resolvedTech = $this->resolveTechniciansInput($in, $b);
            $techIds = $resolvedTech['ids'];
            $techId = $resolvedTech['lead_id'];
            $techNamesStr = $resolvedTech['names_str'];

            // Detect technician slot collision across all assigned technicians (informational warning, not hard block)
            $clashRows = $this->db->query(
                "SELECT booking_code, technician_id, technician_ids_json FROM installation_bookings
                 WHERE scheduled_date = :d AND scheduled_slot = :sl
                   AND id != :bid AND status IN ('survey_scheduled','installing')
                   AND (technician_id IS NOT NULL OR technician_ids_json IS NOT NULL)",
                [':d' => $schedDate, ':sl' => $schedSlot, ':bid' => $id]
            );
            $clashMap = [];
            foreach ($clashRows as $cr) {
                foreach ($this->decodeBookingTechnicianIds($cr) as $cTid) {
                    if (in_array($cTid, $techIds, true)) {
                        $clashMap[$cTid] = ($clashMap[$cTid] ?? 0) + 1;
                    }
                }
            }
            foreach ($resolvedTech['employees'] as $emp) {
                $eid = (int) $emp['id'];
                if (!empty($clashMap[$eid])) {
                    $warnings[] = "{$emp['full_name']} sudah memiliki {$clashMap[$eid]} jadwal lain pada {$schedDate} slot {$schedSlot}.";
                }
            }

            $routerId = array_key_exists('router_id', $in)
                ? (!empty($in['router_id']) ? (int) $in['router_id'] : null)
                : (!empty($b['router_id']) ? (int) $b['router_id'] : null);

            $reqOdpId = array_key_exists('odp_id', $in)
                ? (!empty($in['odp_id']) ? (int) $in['odp_id'] : null)
                : (!empty($b['odp_id']) ? (int) $b['odp_id'] : null);
            $reqPort = array_key_exists('odp_port', $in)
                ? (int) $in['odp_port']
                : (int) ($b['odp_port'] ?? 0);

            $portAlloc = $this->reserveOdpPort($b, $reqOdpId, $reqPort, (string) $b['service_type']);

            $hasSurveyInput = array_key_exists('survey_result', $in) && trim((string) $in['survey_result']) !== '';
            $rawSurvey = $hasSurveyInput ? trim((string) $in['survey_result']) : (string) ($b['survey_result'] ?? 'feasible');
            $surveyRes = in_array($rawSurvey, ['pending', 'feasible', 'need_expansion', 'rejected'], true)
                ? $rawSurvey
                : 'feasible';
            if (!$hasSurveyInput && $surveyRes === 'pending') {
                $surveyRes = 'feasible';
            }

            $geo = $this->normalizeGeoPair($in, $b);

            $nextStatus = $b['status'] === 'booked' ? 'survey_scheduled' : (string) $b['status'];

            $this->db->update('installation_bookings', [
                'latitude' => $geo['latitude'],
                'longitude' => $geo['longitude'],
                'scheduled_date' => $schedDate,
                'scheduled_slot' => $schedSlot,
                'technician_id' => $techId,
                'technician_ids_json' => $resolvedTech['ids_json'],
                'technician_name' => $techNamesStr,
                'router_id' => $routerId,
                'odp_id' => $portAlloc['odp_id'],
                'odp_port' => $portAlloc['odp_port'],
                'odp_port_reserved' => $portAlloc['odp_port_reserved'],
                'distance_meter' => isset($in['distance_meter']) ? max(0, (int) $in['distance_meter']) : (int) ($b['distance_meter'] ?? 0),
                'survey_result' => $surveyRes,
                'survey_notes' => array_key_exists('survey_notes', $in) ? trim((string) $in['survey_notes']) : (string) ($b['survey_notes'] ?? ''),
                'status' => $nextStatus,
                'surveyed_at' => $b['surveyed_at'] ?: $now,
                'updated_at' => $now,
            ], 'id = :id', [':id' => $id]);

            $portNote = $portAlloc['odp_id'] ? " • Reservasi ODP #{$portAlloc['odp_id']} Port {$portAlloc['odp_port']}" : '';
            $this->logStep(
                $id,
                (string) $b['status'],
                $nextStatus,
                'Penjadwalan & Penugasan Teknisi',
                "Teknisi (" . count($techIds) . "): {$techNamesStr} • Jadwal: {$schedDate} (" . self::slotLabel($schedSlot) . "){$portNote}",
                $actor['full_name'] ?? 'Admin'
            );

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        if (!empty($in['notify_wa']) && !empty($b['phone'])) {
            $pkg = $this->db->queryOne('SELECT name FROM packages WHERE id = :id', [':id' => $b['package_id']]);
            $msg = $this->notifier->renderTemplate('BOOKING_SCHEDULED', [
                'nama' => $b['full_name'],
                'booking_code' => $b['booking_code'],
                'teknisi' => $techNamesStr,
                'jadwal' => $schedDate . ' (' . self::slotLabel($schedSlot) . ')',
                'paket' => $pkg['name'] ?? '-',
            ]);
            $this->notifier->sendWhatsApp(null, $b['full_name'], $b['phone'], $msg, 'BOOKING_SCHEDULED');
        }

        if ($audit) {
            $this->auth->audit((int) $actor['id'], $actor['full_name'], 'BOOKING_SCHEDULE', "Jadwalkan PSB {$b['booking_code']} -> {$techNamesStr} ({$schedDate})", 'booking', $id);
        }

        return [
            'id' => $id,
            'status' => $nextStatus,
            'technician_ids' => $techIds,
            'technician_name' => $techNamesStr,
            'warnings' => $warnings,
        ];
    }

    public function startInstallation(int $id, array $in, array $actor): array
    {
        $now = date('Y-m-d H:i:s');
        $this->db->beginTransaction();
        try {
            $b = $this->db->queryOne('SELECT * FROM installation_bookings WHERE id = :id', [':id' => $id]);
            if (!$b) {
                throw new \RuntimeException('Booking tidak ditemukan.');
            }
            if (!in_array($b['status'], ['booked', 'survey_scheduled'], true)) {
                throw new \RuntimeException("Status saat ini '{$b['status']}' tidak bisa memulai instalasi baru.");
            }

            $resolvedTech = $this->resolveTechniciansInput($in, $b, 'Teknisi lapangan harus ditetapkan sebelum memulai instalasi.');
            $techId = $resolvedTech['lead_id'];
            $techNamesStr = $resolvedTech['names_str'];

            $reqOdpId = array_key_exists('odp_id', $in)
                ? (!empty($in['odp_id']) ? (int) $in['odp_id'] : null)
                : (!empty($b['odp_id']) ? (int) $b['odp_id'] : null);
            $reqPort = array_key_exists('odp_port', $in)
                ? (int) $in['odp_port']
                : (int) ($b['odp_port'] ?? 0);

            $portAlloc = $this->reserveOdpPort($b, $reqOdpId, $reqPort, (string) $b['service_type']);

            $this->db->update('installation_bookings', [
                'technician_id' => $techId,
                'technician_ids_json' => $resolvedTech['ids_json'],
                'technician_name' => $techNamesStr,
                'scheduled_date' => $b['scheduled_date'] ?: date('Y-m-d'),
                'odp_id' => $portAlloc['odp_id'],
                'odp_port' => $portAlloc['odp_port'],
                'odp_port_reserved' => $portAlloc['odp_port_reserved'],
                'survey_result' => 'feasible',
                'surveyed_at' => $b['surveyed_at'] ?: $now,
                'install_started_at' => $now,
                'status' => 'installing',
                'updated_at' => $now,
            ], 'id = :id', [':id' => $id]);

            $this->logStep($id, (string) $b['status'], 'installing', 'Instalasi Lapangan Dimulai', "Teknisi {$techNamesStr} memulai penarikan kabel & pemasangan perangkat.", $actor['full_name']);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'BOOKING_INSTALL_START', "Mulai instalasi PSB {$b['booking_code']} ({$techNamesStr})", 'booking', $id);
        return ['id' => $id, 'status' => 'installing'];
    }

    public function completeInstallation(int $id, array $in, array $actor): array
    {
        $now = date('Y-m-d H:i:s');
        $warnings = [];

        $this->db->beginTransaction();
        try {
            $b = $this->db->queryOne('SELECT * FROM installation_bookings WHERE id = :id', [':id' => $id]);
            if (!$b) {
                throw new \RuntimeException('Booking tidak ditemukan.');
            }
            if (!in_array($b['status'], ['survey_scheduled', 'installing', 'installed_pending_activation'], true)) {
                throw new \RuntimeException("Booking berstatus '{$b['status']}' tidak dapat menyelesaikan instalasi.");
            }

            $serviceType = (string) $b['service_type'];
            $isHotspot = $serviceType === 'hotspot';

            $ontSnEnabled = array_key_exists('ont_serial_enabled', $in)
                ? (!empty($in['ont_serial_enabled']) && $in['ont_serial_enabled'] !== '0' && $in['ont_serial_enabled'] !== 'false')
                : ((string) ($b['ont_serial_enabled'] ?? '1') !== '0');
            $macEnabled = array_key_exists('mac_address_enabled', $in)
                ? (!empty($in['mac_address_enabled']) && $in['mac_address_enabled'] !== '0' && $in['mac_address_enabled'] !== 'false')
                : ((string) ($b['mac_address_enabled'] ?? '1') !== '0');

            // Validate MAC only when MAC Address toggle is ON
            $rawMacIn = array_key_exists('mac_address', $in) ? (string) $in['mac_address'] : (string) ($b['mac_address'] ?? '');
            $macClean = $macEnabled ? self::normalizeMac($rawMacIn) : '';

            // Validate optical RX power only when supplied or previously measured (no fabricated fallback)
            $hasRxInput = isset($in['rx_power_dbm']) && $in['rx_power_dbm'] !== '';
            $existingRx = (isset($b['rx_power_dbm']) && $b['rx_power_dbm'] !== '' && $b['rx_power_dbm'] !== null && (float) $b['rx_power_dbm'] !== 0.0)
                ? (float) $b['rx_power_dbm']
                : null;
            $rxPower = $hasRxInput ? (float) $in['rx_power_dbm'] : $existingRx;
            if ($rxPower !== null) {
                if ($rxPower > -5.0 || $rxPower < -42.0) {
                    throw new \InvalidArgumentException("Nilai redaman optik ({$rxPower} dBm) tidak wajar. Rentang normal GPON/EPON adalah -8 dBm s/d -35 dBm.");
                }
                if ($rxPower <= -25.0) {
                    $warnings[] = "Peringatan redaman optik lemah ({$rxPower} dBm). Disarankan cek ulang konektor/splicing sebelum aktivasi.";
                }
            }

            // Preserve existing credentials/static_ip if already stored (provisioning is handled at Activation stage)
            $staticIp = trim((string) ($in['static_ip'] ?? ($b['static_ip'] ?? '')));
            if ($staticIp !== '') {
                if (!filter_var($staticIp, FILTER_VALIDATE_IP)) {
                    throw new \InvalidArgumentException("Format IP Static '{$staticIp}' tidak valid.");
                }
                $dupCustIp = $this->db->queryOne("SELECT full_name FROM customers WHERE static_ip = :ip AND status != 'terminated' LIMIT 1", [':ip' => $staticIp]);
                if ($dupCustIp) {
                    throw new \RuntimeException("IP Static '{$staticIp}' sudah dipakai pelanggan '{$dupCustIp['full_name']}'.");
                }
                $dupBookIp = $this->db->queryOne(
                    "SELECT booking_code FROM installation_bookings WHERE static_ip = :ip AND id != :bid AND status NOT IN ('activated','cancelled') LIMIT 1",
                    [':ip' => $staticIp, ':bid' => $id]
                );
                if ($dupBookIp) {
                    throw new \RuntimeException("IP Static '{$staticIp}' sudah direservasi oleh booking '{$dupBookIp['booking_code']}'.");
                }
            }

            $username = trim((string) ($in['pppoe_username'] ?? ($b['pppoe_username'] ?? '')));
            if ($username !== '') {
                $conflict = $this->findUsernameConflict($username, $id);
                if ($conflict) {
                    throw new \RuntimeException("Username '{$username}' sudah digunakan oleh {$conflict}.");
                }
            }
            $password = trim((string) ($in['pppoe_password'] ?? ($b['pppoe_password'] ?? '')));

            $ontName = mb_substr(trim((string) ($in['ont_name'] ?? ($b['ont_name'] ?? ''))), 0, 120);
            $rawSnIn = array_key_exists('ont_serial', $in) ? trim((string) $in['ont_serial']) : trim((string) ($b['ont_serial'] ?? ''));
            $ontSerial = $ontSnEnabled
                ? ($rawSnIn !== '' ? $rawSnIn : ($this->resolveOntSnPrefix($ontName) . strtoupper(substr(md5($b['full_name'] . microtime(true)), 0, 7))))
                : '';

            $routerId = array_key_exists('router_id', $in)
                ? (!empty($in['router_id']) ? (int) $in['router_id'] : null)
                : (!empty($b['router_id']) ? (int) $b['router_id'] : null);

            $reqOdpId = array_key_exists('odp_id', $in)
                ? (!empty($in['odp_id']) ? (int) $in['odp_id'] : null)
                : (!empty($b['odp_id']) ? (int) $b['odp_id'] : null);
            $reqPort = array_key_exists('odp_port', $in)
                ? (int) $in['odp_port']
                : (int) ($b['odp_port'] ?? 0);

            $portAlloc = $this->reserveOdpPort($b, $reqOdpId, $reqPort, $serviceType);

            $checklistIn = is_array($in['checklist'] ?? null) ? $in['checklist'] : [];
            $hasOdpBound = !empty($portAlloc['odp_id']);
            $checklist = [
                'survey_ok' => !empty($checklistIn['survey_ok']) || !isset($in['checklist']),
                'odp_port_ok' => (!$hasOdpBound && $isHotspot) ? true : (!empty($checklistIn['odp_port_ok']) || !isset($in['checklist'])),
                'dropcore_ok' => !empty($checklistIn['dropcore_ok']) || !isset($in['checklist']),
                'ont_registered' => !empty($checklistIn['ont_registered']) || !isset($in['checklist']),
                'optical_power_ok' => ($usesOpticalOdp ? ($rxPower >= -25.0) : true),
                'speedtest_ok' => !empty($checklistIn['speedtest_ok']) || !isset($in['checklist']),
                'bast_signed' => !empty($checklistIn['bast_signed']),
                'speedtest_down_mbps' => max(0.0, (float) ($checklistIn['speedtest_down_mbps'] ?? ($in['speedtest_down_mbps'] ?? 0))),
                'speedtest_up_mbps' => max(0.0, (float) ($checklistIn['speedtest_up_mbps'] ?? ($in['speedtest_up_mbps'] ?? 0))),
                'technician_notes' => trim((string) ($checklistIn['technician_notes'] ?? ($in['technician_notes'] ?? ''))),
            ];

            $cableUsed = isset($in['cable_used_meter']) ? max(0, (int) $in['cable_used_meter']) : (int) ($b['cable_used_meter'] ?: $b['distance_meter']);
            $geo = $this->normalizeGeoPair($in, $b);

            $this->db->update('installation_bookings', [
                'latitude' => $geo['latitude'],
                'longitude' => $geo['longitude'],
                'router_id' => $routerId,
                'odp_id' => $portAlloc['odp_id'],
                'odp_port' => $portAlloc['odp_port'],
                'odp_port_reserved' => $portAlloc['odp_port_reserved'],
                'cable_used_meter' => $cableUsed,
                'ont_name' => $ontName,
                'ont_serial' => $ontSerial,
                'ont_serial_enabled' => $ontSnEnabled ? 1 : 0,
                'mac_address' => $macClean,
                'mac_address_enabled' => $macEnabled ? 1 : 0,
                'rx_power_dbm' => $rxPower,
                'static_ip' => $staticIp,
                'pppoe_username' => $username,
                'pppoe_password' => $password,
                'checklist_json' => json_encode($checklist, JSON_UNESCAPED_UNICODE),
                'install_started_at' => $b['install_started_at'] ?: $now,
                'installed_at' => $now,
                'status' => 'installed_pending_activation',
                'updated_at' => $now,
            ], 'id = :id', [':id' => $id]);

            $ontLogLabel = $ontName !== ''
                ? ($ontSerial !== '' ? "{$ontName} ({$ontSerial})" : $ontName)
                : ($ontSerial !== '' ? $ontSerial : 'Tanpa SN');
            $this->logStep(
                $id,
                (string) $b['status'],
                'installed_pending_activation',
                'Instalasi Fisik & QA Selesai',
                "ONT/AP: {$ontLogLabel} • Redaman: {$rxPower} dBm • Kabel: {$cableUsed}m — Siap provisioning & aktivasi",
                $actor['full_name']
            );

            if ($ontSerial !== '') {
                (new OntStockService($this->db, $this->auth))->markDeployedBySerial($ontSerial, 0, (string) $b['full_name'], $ontName, $macClean, $now);
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'BOOKING_INSTALL_DONE', "Instalasi selesai {$b['booking_code']} (ONT: " . ($ontLogLabel ?: 'Hotspot') . ", RX: {$rxPower} dBm)", 'booking', $id);
        return [
            'id' => $id,
            'status' => 'installed_pending_activation',
            'ont_name' => $ontName,
            'ont_serial' => $ontSerial,
            'ont_serial_enabled' => $ontSnEnabled ? 1 : 0,
            'mac_address' => $macClean,
            'mac_address_enabled' => $macEnabled ? 1 : 0,
            'rx_power_dbm' => $rxPower,
            'warnings' => $warnings,
        ];
    }

    public function previewActivationBilling(int $bookingId, ?string $activationDate = null, ?string $overrideProrataMode = null, array $feeOverrides = []): array
    {
        $b = $this->db->queryOne(
            'SELECT b.*, p.name AS package_name, p.price AS package_price, p.ppn_included, p.installation_fee AS pkg_psb, p.free_installation AS pkg_free_psb
             FROM installation_bookings b
             LEFT JOIN packages p ON p.id = b.package_id
             WHERE b.id = :id',
            [':id' => $bookingId]
        );
        if (!$b) {
            throw new \RuntimeException('Booking tidak ditemukan.');
        }

        $rules = $this->cycleSvc->getRules();
        $ppnRate = (float) ($rules['ppn_rate'] ?? 11);
        $rawPpnOverride = $feeOverrides['ppn_rate'] ?? null;
        if ($rawPpnOverride !== '' && $rawPpnOverride !== null && ((float) $rawPpnOverride < 0 || (float) $rawPpnOverride > 30)) {
            throw new \InvalidArgumentException('Tarif PPN harus antara 0% sampai 30%.');
        }
        $overridePpnMode = null;
        if (isset($feeOverrides['ppn_mode']) && in_array((string) $feeOverrides['ppn_mode'], ['add_ppn', 'no_ppn', 'inherit'], true)) {
            $overridePpnMode = (string) $feeOverrides['ppn_mode'];
        } elseif (array_key_exists('ppn_enabled', $feeOverrides) && $feeOverrides['ppn_enabled'] !== null) {
            $overridePpnMode = $feeOverrides['ppn_enabled'] ? 'add_ppn' : 'no_ppn';
        }
        $overridePpnRate = ($rawPpnOverride !== '' && $rawPpnOverride !== null) ? round((float) $rawPpnOverride, 2) : null;
        $ppnCfg = SmartBillingCycleService::resolveCustomerPpn($b, $ppnRate, $overridePpnMode, $overridePpnRate);
        $effPpnRate = $ppnCfg['enabled'] ? (float) $ppnCfg['rate'] : 0.0;
        $ppnInputRate = $overridePpnRate ?? (isset($b['ppn_rate']) && $b['ppn_rate'] !== null && (float) $b['ppn_rate'] > 0 ? (float) $b['ppn_rate'] : $ppnRate);
        $actDate = ($activationDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $activationDate)) ? $activationDate : date('Y-m-d');

        $defBookSetting = (float) ($this->db->queryOne("SELECT setting_value FROM settings WHERE setting_key = 'default_booking_fee'")['setting_value'] ?? 100000);
        $defInstSetting = (float) ($this->db->queryOne("SELECT setting_value FROM settings WHERE setting_key = 'default_installation_fee'")['setting_value'] ?? 250000);
        $defTechSetting = (float) ($this->db->queryOne("SELECT setting_value FROM settings WHERE setting_key = 'default_tech_install_fee'")['setting_value'] ?? 100000);
        $suggestedBookingFee = max(0.0, (float) ($b['booking_fee'] ?? 0) > 0 ? (float) $b['booking_fee'] : $defBookSetting);
        $suggestedPsbFee = max(0.0, (float) ($b['installation_fee'] ?? 0) > 0 ? (float) $b['installation_fee'] : ((float) ($b['pkg_psb'] ?? 0) > 0 ? (float) $b['pkg_psb'] : $defInstSetting));
        $suggestedTechFee = max(0.0, (float) ($b['tech_install_fee'] ?? 0) > 0 ? (float) $b['tech_install_fee'] : $defTechSetting);

        // Employee Fee Booking & Fee Instalasi (Payroll incentives — NEVER billed to customer)
        if (isset($feeOverrides['booking_fee']) && $feeOverrides['booking_fee'] !== '' && $feeOverrides['booking_fee'] !== null && (float) $feeOverrides['booking_fee'] < 0) {
            throw new \InvalidArgumentException('Nominal Fee Booking karyawan tidak boleh negatif.');
        }
        if (isset($feeOverrides['tech_install_fee']) && $feeOverrides['tech_install_fee'] !== '' && $feeOverrides['tech_install_fee'] !== null && (float) $feeOverrides['tech_install_fee'] < 0) {
            throw new \InvalidArgumentException('Nominal Fee Instalasi teknisi tidak boleh negatif.');
        }
        $empBookEnabled = array_key_exists('booking_fee_enabled', $feeOverrides) && $feeOverrides['booking_fee_enabled'] !== null
            ? (bool) $feeOverrides['booking_fee_enabled']
            : ((int) ($b['booking_fee_enabled'] ?? 0) === 1 || (float) ($b['booking_fee'] ?? 0) > 0);
        $empBookInput = (array_key_exists('booking_fee', $feeOverrides) && $feeOverrides['booking_fee'] !== '' && $feeOverrides['booking_fee'] !== null)
            ? max(0.0, round((float) $feeOverrides['booking_fee']))
            : max(0.0, round((float) ($b['booking_fee'] ?? 0)));
        $empBookFee = $empBookEnabled ? $empBookInput : 0.0;
        $bookEmpId = array_key_exists('booking_fee_employee_id', $feeOverrides)
            ? (!empty($feeOverrides['booking_fee_employee_id']) ? (int) $feeOverrides['booking_fee_employee_id'] : null)
            : (!empty($b['booking_fee_employee_id']) ? (int) $b['booking_fee_employee_id'] : (!empty($b['sales_employee_id']) ? (int) $b['sales_employee_id'] : null));
        $bookPayoutMode = 'instant';

        $empTechEnabled = array_key_exists('tech_install_fee_enabled', $feeOverrides) && $feeOverrides['tech_install_fee_enabled'] !== null
            ? (bool) $feeOverrides['tech_install_fee_enabled']
            : ((int) ($b['tech_install_fee_enabled'] ?? 0) === 1 || (float) ($b['tech_install_fee'] ?? 0) > 0);
        $empTechInput = (array_key_exists('tech_install_fee', $feeOverrides) && $feeOverrides['tech_install_fee'] !== '' && $feeOverrides['tech_install_fee'] !== null)
            ? max(0.0, round((float) $feeOverrides['tech_install_fee']))
            : max(0.0, round((float) ($b['tech_install_fee'] ?? 0)));
        $empTechFee = $empTechEnabled ? $empTechInput : 0.0;
        $techEmpId = array_key_exists('tech_install_fee_employee_id', $feeOverrides)
            ? (!empty($feeOverrides['tech_install_fee_employee_id']) ? (int) $feeOverrides['tech_install_fee_employee_id'] : null)
            : (!empty($b['tech_install_fee_employee_id']) ? (int) $b['tech_install_fee_employee_id'] : (!empty($b['technician_id']) ? (int) $b['technician_id'] : null));
        $techPayoutMode = 'instant';

        $defaultPayoutMethod = trim((string) ($feeOverrides['fee_payout_method'] ?? '')) ?: 'Transfer Bank';
        $bookPayoutMethod = trim((string) ($feeOverrides['booking_fee_payout_method'] ?? ($b['booking_fee_payout_method'] ?? ''))) ?: $defaultPayoutMethod;
        $techPayoutMethod = trim((string) ($feeOverrides['tech_install_fee_payout_method'] ?? ($b['tech_install_fee_payout_method'] ?? ''))) ?: $defaultPayoutMethod;

        $empInstantTotal = ($bookPayoutMode === 'instant' ? $empBookFee : 0.0) + ($techPayoutMode === 'instant' ? $empTechFee : 0.0);
        $empPayrollTotal = ($bookPayoutMode === 'payroll' ? $empBookFee : 0.0) + ($techPayoutMode === 'payroll' ? $empTechFee : 0.0);

        $isFree = (int) ($b['is_free'] ?? 0) === 1;
        if ($isFree) {
            return [
                'is_free' => true,
                'package_price' => 0,
                'monthly_discount' => 0,
                'prorata_mode' => 'free',
                'prorata_note' => 'Pelanggan Gratis / Complimentary',
                'is_prorata' => false,
                'package_subtotal' => 0,
                'psb_fee_enabled' => false,
                'psb_fee_input' => 0,
                'psb_fee' => 0,
                'suggested_psb_fee' => $suggestedPsbFee,
                'installation_fee_enabled' => false,
                'installation_fee_input' => 0,
                'installation_fee' => 0,
                'suggested_installation_fee' => $suggestedPsbFee,
                'invoice_booking_fee' => 0.0,
                'booking_fee_enabled' => $empBookEnabled,
                'booking_fee_input' => $empBookInput,
                'booking_fee' => $empBookFee,
                'suggested_booking_fee' => $suggestedBookingFee,
                'booking_fee_employee_id' => $bookEmpId,
                'booking_fee_payout_mode' => $bookPayoutMode,
                'booking_fee_payout_method' => $bookPayoutMethod,
                'tech_install_fee_enabled' => $empTechEnabled,
                'tech_install_fee_input' => $empTechInput,
                'tech_install_fee' => $empTechFee,
                'suggested_tech_install_fee' => $suggestedTechFee,
                'tech_install_fee_employee_id' => $techEmpId,
                'tech_install_fee_payout_mode' => $techPayoutMode,
                'tech_install_fee_payout_method' => $techPayoutMethod,
                'fee_payout_method' => $defaultPayoutMethod,
                'employee_fee_instant_total' => $empInstantTotal,
                'employee_fee_payroll_total' => $empPayrollTotal,
                'employee_fee_total' => $empBookFee + $empTechFee,
                'ppn_enabled' => false,
                'ppn_mode' => 'no_ppn',
                'ppn_rate' => 0,
                'ppn_input_rate' => $ppnInputRate,
                'default_system_ppn_rate' => $ppnRate,
                'tax_amount' => 0,
                'unique_code' => 0,
                'total_before_unique' => 0,
                'total_amount' => 0,
            ];
        }

        $rawPsbFee = $feeOverrides['psb_fee'] ?? ($feeOverrides['installation_fee'] ?? null);
        if ($rawPsbFee !== '' && $rawPsbFee !== null && (float) $rawPsbFee < 0) {
            throw new \InvalidArgumentException('Nominal Biaya PSB tidak boleh negatif.');
        }

        if (array_key_exists('psb_fee_enabled', $feeOverrides) && $feeOverrides['psb_fee_enabled'] !== null) {
            $psbFeeEnabled = (bool) $feeOverrides['psb_fee_enabled'];
        } elseif (array_key_exists('installation_fee_enabled', $feeOverrides) && $feeOverrides['installation_fee_enabled'] !== null) {
            $psbFeeEnabled = (bool) $feeOverrides['installation_fee_enabled'];
        } else {
            $psbFeeEnabled = (int) ($b['installation_fee_enabled'] ?? 0) === 1 || (float) ($b['installation_fee'] ?? 0) > 0;
        }
        $psbFeeInput = ($rawPsbFee !== '' && $rawPsbFee !== null)
            ? max(0.0, round((float) $rawPsbFee))
            : max(0.0, round((float) ($b['installation_fee'] ?? 0)));
        $psbFee = $psbFeeEnabled ? $psbFeeInput : 0.0;

        $basePkgPrice = max(0.0, (float) ($b['package_price'] ?? 0) - (float) ($b['monthly_discount'] ?? 0));

        // Resolve per-customer Invoice Model (or inherit from global SmartBillingCycleService rules)
        $modelScope = (string) ($feeOverrides['invoice_model_scope'] ?? '');
        $rawCycleType = (string) ($feeOverrides['billing_cycle_type'] ?? ($b['billing_cycle_type'] ?? 'inherit'));
        if ($modelScope === 'inherit') {
            $rawCycleType = 'inherit';
        }
        $effectiveCycleType = ($rawCycleType === '' || $rawCycleType === 'inherit' || $rawCycleType === 'fixed')
            ? (string) ($rules['cycle_default_type'] ?? 'fixed_date')
            : $rawCycleType;

        $rawPayMode = (string) ($feeOverrides['payment_mode'] ?? ($b['payment_mode'] ?? 'inherit'));
        if ($modelScope === 'inherit') {
            $rawPayMode = 'inherit';
        }
        $effectivePayMode = ($rawPayMode === '' || $rawPayMode === 'inherit')
            ? (string) ($rules['cycle_default_payment_mode'] ?? 'prepaid')
            : (in_array($rawPayMode, ['prepaid', 'postpaid'], true) ? $rawPayMode : 'prepaid');

        $prorataMode = $overrideProrataMode ?: (string) ($feeOverrides['prorata_mode'] ?? ($b['prorata_mode'] ?? 'inherit'));
        if ($modelScope === 'inherit') {
            $prorataMode = 'inherit';
        }
        if ($effectiveCycleType === 'anniversary' || (array_key_exists('prorata_enabled', $feeOverrides) && $feeOverrides['prorata_enabled'] !== null && !$feeOverrides['prorata_enabled'])) {
            $prorataMode = 'full_no_prorata';
        } elseif ($prorataMode === 'inherit' || $prorataMode === '') {
            $prorataMode = !empty($rules['cycle_prorata_enabled']) ? (string) ($rules['cycle_prorata_mode'] ?? 'daily_exact') : 'full_no_prorata';
        }

        $rawDueMode = (string) ($feeOverrides['due_mode'] ?? ($b['due_mode'] ?? 'inherit'));
        if ($modelScope === 'inherit') {
            $rawDueMode = 'inherit';
        }
        $effectiveDueMode = ($rawDueMode === '' || $rawDueMode === 'inherit')
            ? (string) ($rules['cycle_due_mode'] ?? 'fixed_day')
            : (in_array($rawDueMode, ['fixed_day', 'relative_days'], true) ? $rawDueMode : 'fixed_day');

        $effectiveDueDay = !empty($feeOverrides['billing_day'])
            ? max(1, min(31, (int) $feeOverrides['billing_day']))
            : (!empty($b['billing_day']) ? max(1, min(31, (int) $b['billing_day'])) : max(1, min(31, (int) ($rules['cycle_due_day'] ?? 12))));
        $effectiveDueDaysAfter = !empty($feeOverrides['due_days_after'])
            ? max(1, min(60, (int) $feeOverrides['due_days_after']))
            : (!empty($b['due_days_after']) ? max(1, min(60, (int) $b['due_days_after'])) : max(1, min(60, (int) ($rules['cycle_due_days_after'] ?? 7))));
        $effectiveIsolirTime = (!empty($feeOverrides['isolir_time']) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $feeOverrides['isolir_time']))
            ? (string) $feeOverrides['isolir_time']
            : (!empty($b['isolir_time']) ? (string) $b['isolir_time'] : (string) ($rules['cycle_isolir_time'] ?? '23:59'));

        // Compute first invoice due date honoring the customer's chosen model
        $actYm = date('Y-m', strtotime($actDate) ?: time());
        $actDay = (int) date('j', strtotime($actDate) ?: time());
        if ($effectiveDueMode === 'relative_days') {
            $computedFirstDueDate = date('Y-m-d', strtotime($actDate . " +{$effectiveDueDaysAfter} days"));
        } else {
            $computedFirstDueDate = SmartBillingCycleService::computeFixedCalendarDueDate($actYm, $actDay, $effectiveDueDay);
        }

        $rawPayMethod = trim((string) ($feeOverrides['default_payment_method'] ?? ($b['default_payment_method'] ?? 'inherit')));
        if ($modelScope === 'inherit' || $rawPayMethod === '') {
            $rawPayMethod = 'inherit';
        }
        $effectivePayMethod = $rawPayMethod === 'inherit'
            ? (string) ($rules['cycle_default_payment_method'] ?? 'gateway_qris')
            : $rawPayMethod;
        $effectivePayMethodLabel = SmartBillingCycleService::paymentMethodLabel($effectivePayMethod);

        $psbDeferNextCycle = !empty($feeOverrides['psb_defer_to_cycle']) && $feeOverrides['psb_defer_to_cycle'] !== '0';
        $psbFeeOnInvoice = $psbDeferNextCycle ? 0.0 : $psbFee;
        $effectiveIssueDay = ($modelScope !== 'inherit' && !empty($feeOverrides['invoice_issue_day']))
            ? max(1, min(28, (int) $feeOverrides['invoice_issue_day']))
            : (($modelScope !== 'inherit' && !empty($b['invoice_issue_day']))
                ? max(1, min(28, (int) $b['invoice_issue_day']))
                : max(1, min(28, (int) ($rules['cycle_issue_day'] ?? 1))));

        $prorata = $this->cycleSvc->calculateProrata(
            $basePkgPrice,
            $actDate,
            $effPpnRate,
            $prorataMode,
            (int) ($rules['cycle_prorata_cutoff_day'] ?? 25)
        );

        $pkgSub = (float) ($prorata['prorata_subtotal'] ?? 0);
        // Only Package + Biaya PSB (Pasang Baru) are billed to the customer. Employee fees go to payroll!
        $taxableBase = $pkgSub + $psbFeeOnInvoice;
        $tax = $effPpnRate > 0 ? round($taxableBase * ($effPpnRate / 100)) : 0.0;
        $totalNoUnique = $taxableBase + $tax;

        // Build exact coverage dates and next routine monthly invoice timeline so staff never confuse PSB vs routine internet billing
        $actTs = strtotime($actDate) ?: time();
        $daysInActMonth = (int) date('t', $actTs);
        $actEndOfMonth = date('Y-m-t', $actTs);
        $nextMonth1Ym = date('Y-m', strtotime($actYm . '-01 +1 month'));
        $nextMonth2Ym = date('Y-m', strtotime($actYm . '-01 +2 months'));
        $nextMonth1End = date('Y-m-t', strtotime($nextMonth1Ym . '-01'));
        $annivEnd = date('Y-m-d', strtotime($actDate . ' +1 month -1 day'));
        $activeDaysAct = (int) ($prorata['active_days'] ?? 1);
        $fmtShortDate = static function (string $ymd): string {
            $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
            $ts = strtotime($ymd);
            if (!$ts) {
                return $ymd;
            }
            return (int) date('j', $ts) . ' ' . ($months[(int) date('n', $ts) - 1] ?? date('M', $ts)) . ' ' . date('Y', $ts);
        };

        $mergesNextMonth = ($effectiveCycleType !== 'anniversary' && $prorataMode === 'cutoff_merge_next');
        if ($effectiveCycleType === 'anniversary') {
            $coverageStart = $actDate;
            $coverageEnd = $annivEnd;
            $periodCoverageLabel = $fmtShortDate($coverageStart) . ' – ' . $fmtShortDate($coverageEnd) . ' (1 Bln Anniversary)';
        } elseif ($mergesNextMonth) {
            $coverageStart = $actDate;
            $coverageEnd = $nextMonth1End;
            $periodCoverageLabel = $fmtShortDate($coverageStart) . ' – ' . $fmtShortDate($coverageEnd) . " (Pro-Rata {$activeDaysAct} hr + Penuh {$nextMonth1Ym})";
        } elseif ($prorataMode === 'cutoff_free_next' && $actDay > (int) ($rules['cycle_prorata_cutoff_day'] ?? 25)) {
            $coverageStart = $actDate;
            $coverageEnd = $actEndOfMonth;
            $periodCoverageLabel = $fmtShortDate($coverageStart) . ' – ' . $fmtShortDate($coverageEnd) . ' (Gratis Lewat Cut-Off)';
        } elseif ($prorataMode !== 'full_no_prorata' && $pkgSub !== $basePkgPrice) {
            $coverageStart = $actDate;
            $coverageEnd = $actEndOfMonth;
            $periodCoverageLabel = ((int) date('j', $actTs) . '–' . $fmtShortDate($coverageEnd)) . " (Pro-Rata {$activeDaysAct}/{$daysInActMonth} hr)";
        } else {
            $coverageStart = $actYm . '-01';
            $coverageEnd = $actEndOfMonth;
            $periodCoverageLabel = "Periode {$actYm} (Tarif Penuh 1 Bln)";
        }

        $nextRoutinePeriod = $mergesNextMonth ? $nextMonth2Ym : $nextMonth1Ym;
        $daysInNextRoutine = (int) date('t', strtotime($nextRoutinePeriod . '-01') ?: time());
        $nextRoutineIssueDate = $effectiveCycleType === 'anniversary'
            ? ($nextRoutinePeriod . '-' . str_pad((string) min($daysInNextRoutine, max(1, $actDay)), 2, '0', STR_PAD_LEFT))
            : ($nextRoutinePeriod . '-' . str_pad((string) min($daysInNextRoutine, $effectiveIssueDay), 2, '0', STR_PAD_LEFT));
        $nextDueInfo = $this->cycleSvc->resolveDueDateAndMultiplier($nextRoutinePeriod, [
            'billing_cycle_type' => $effectiveCycleType,
            'invoice_issue_day' => $effectiveIssueDay,
            'due_mode' => $effectiveDueMode,
            'due_days_after' => $effectiveDueDaysAfter,
            'billing_day' => $effectiveDueDay,
            'join_date' => $actDate,
        ], $rules);
        $nextRoutineDueDate = (string) ($nextDueInfo['due_date'] ?? $nextRoutineIssueDate);
        $nextPkgBase = $basePkgPrice * (int) ($nextDueInfo['multiplier'] ?? 1);
        $nextPsbExtra = $psbDeferNextCycle ? $psbFee : 0.0;
        $nextTax = $effPpnRate > 0 ? round(($nextPkgBase + $nextPsbExtra) * ($effPpnRate / 100)) : 0.0;
        $nextRoutineAmountEst = round($nextPkgBase + $nextPsbExtra + $nextTax);
        $sameDueWarning = ($effectiveCycleType !== 'anniversary' && !$mergesNextMonth && $computedFirstDueDate === $nextRoutineDueDate);

        return [
            'is_free' => false,
            'activation_date' => $actDate,
            'effective_cycle_type' => $effectiveCycleType,
            'effective_payment_mode' => $effectivePayMode,
            'effective_payment_method' => $effectivePayMethod,
            'effective_payment_method_label' => $effectivePayMethodLabel,
            'effective_gateway_channel' => SmartBillingCycleService::defaultGatewayChannelForMethod($effectivePayMethod),
            'has_unique_code' => ($effectivePayMethod === 'manual_transfer' && $totalNoUnique > 0),
            'effective_issue_day' => $effectiveIssueDay,
            'effective_due_mode' => $effectiveDueMode,
            'effective_due_day' => $effectiveDueDay,
            'effective_due_days_after' => $effectiveDueDaysAfter,
            'effective_isolir_time' => $effectiveIsolirTime,
            'computed_first_due_date' => $computedFirstDueDate,
            'period_start' => $coverageStart,
            'period_end' => $coverageEnd,
            'period_coverage_label' => $periodCoverageLabel,
            'merges_next_month' => $mergesNextMonth,
            'merged_next_period' => $mergesNextMonth ? $nextMonth1Ym : null,
            'next_routine_period' => $nextRoutinePeriod,
            'next_routine_issue_date' => $nextRoutineIssueDate,
            'next_routine_due_date' => $nextRoutineDueDate,
            'next_routine_amount_est' => $nextRoutineAmountEst,
            'same_due_warning' => $sameDueWarning,
            'package_price' => (float) ($b['package_price'] ?? 0),
            'monthly_discount' => (float) ($b['monthly_discount'] ?? 0),
            'prorata_mode' => $prorataMode,
            'prorata_note' => (string) ($prorata['formula_note'] ?? ''),
            'is_prorata' => ($prorataMode !== 'full_no_prorata' && $pkgSub !== $basePkgPrice),
            'package_subtotal' => $pkgSub,
            'psb_fee_enabled' => $psbFeeEnabled,
            'psb_fee_input' => $psbFeeInput,
            'psb_fee' => $psbFee,
            'psb_defer_to_cycle' => $psbDeferNextCycle,
            'psb_fee_on_invoice' => $psbFeeOnInvoice,
            'suggested_psb_fee' => $suggestedPsbFee,
            'installation_fee_enabled' => $psbFeeEnabled,
            'installation_fee_input' => $psbFeeInput,
            'installation_fee' => $psbFee,
            'suggested_installation_fee' => $suggestedPsbFee,
            'invoice_booking_fee' => 0.0,
            'booking_fee_enabled' => $empBookEnabled,
            'booking_fee_input' => $empBookInput,
            'booking_fee' => $empBookFee,
            'suggested_booking_fee' => $suggestedBookingFee,
            'booking_fee_employee_id' => $bookEmpId,
            'booking_fee_payout_mode' => $bookPayoutMode,
            'booking_fee_payout_method' => $bookPayoutMethod,
            'tech_install_fee_enabled' => $empTechEnabled,
            'tech_install_fee_input' => $empTechInput,
            'tech_install_fee' => $empTechFee,
            'suggested_tech_install_fee' => $suggestedTechFee,
            'tech_install_fee_employee_id' => $techEmpId,
            'tech_install_fee_payout_mode' => $techPayoutMode,
            'tech_install_fee_payout_method' => $techPayoutMethod,
            'fee_payout_method' => $defaultPayoutMethod,
            'employee_fee_instant_total' => $empInstantTotal,
            'employee_fee_payroll_total' => $empPayrollTotal,
            'employee_fee_total' => $empBookFee + $empTechFee,
            'ppn_enabled' => $ppnCfg['enabled'],
            'ppn_mode' => $ppnCfg['mode'],
            'ppn_rate' => $effPpnRate,
            'ppn_input_rate' => $ppnInputRate,
            'default_system_ppn_rate' => $ppnRate,
            'tax_amount' => $tax,
            'total_before_unique' => $totalNoUnique,
            'total_amount' => $totalNoUnique,
        ];
    }

    /**
     * Atomic 1-Click Activation & Provisioning:
     * - Creates Customer record (guaranteed idempotent!)
     * - Transfers ODP port reservation cleanly without double-counting used_ports
     * - Generates Pro-Rata + PSB First Invoice (unless no_invoice or is_free)
     * - Optionally settles invoice immediately ('paid_now') OR puts customer in walled-garden ('wait_payment')
     * - Syncs FreeRADIUS + MikroTik + WhatsApp
     */
    public function activateBooking(int $id, array $in, array $actor): array
    {
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');

        $mode = (string) ($in['activation_mode'] ?? 'post_bill');
        if (!in_array($mode, ['post_bill', 'paid_now', 'wait_payment', 'no_invoice'], true)) {
            $mode = 'post_bill';
        }

        $b = $this->db->queryOne(
            'SELECT b.*, p.name AS package_name, p.price AS package_price, p.speed_down_mbps, p.speed_up_mbps,
                    p.category AS package_category, p.access_type AS package_access_type, p.shared_users AS package_shared_users,
                    p.mikrotik_profile, p.ppn_included,
                    r.isolir_profile, r.host AS nas_ip
             FROM installation_bookings b
             LEFT JOIN packages p ON p.id = b.package_id
             LEFT JOIN routers r ON r.id = b.router_id
             WHERE b.id = :id',
            [':id' => $id]
        );
        if (!$b) {
            throw new \RuntimeException('Booking tidak ditemukan.');
        }
        if ($b['status'] === 'activated' || !empty($b['customer_id'])) {
            throw new \RuntimeException("Booking {$b['booking_code']} sudah pernah diaktivasi sebelumnya.");
        }
        if ($b['status'] === 'cancelled') {
            throw new \RuntimeException('Booking yang sudah dibatalkan tidak bisa diaktivasi. Buka kembali terlebih dahulu.');
        }
        if ($b['status'] !== 'installed_pending_activation' && empty($in['force_direct'])) {
            throw new \RuntimeException("Booking harus berada di tahap 'Siap Aktivasi' sebelum diaktifkan.");
        }
        \App\Core\TenantContext::checkQuota($this->db, (($b['service_type'] ?? 'pppoe') === 'hotspot') ? 'hotspot' : 'pppoe');

        $isFree = (int) ($b['is_free'] ?? 0) === 1;
        if ($isFree) {
            $mode = 'no_invoice';
        }

        $serviceType = (string) $b['service_type'];
        $pkgAt = strtolower((string) ($b['package_access_type'] ?? ($b['package_category'] ?? '')));
        if ($pkgAt === 'hotspot' || ($b['package_category'] ?? '') === 'hotspot') {
            $serviceType = 'hotspot';
        } elseif ($pkgAt === 'static_ip' || ($b['package_category'] ?? '') === 'dedicated') {
            $serviceType = 'dedicated';
        }
        $isHotspot = $serviceType === 'hotspot';

        $username = trim((string) ($in['pppoe_username'] ?? ($b['pppoe_username'] ?? '')));
        if ($username === '') {
            $username = $this->generateUniqueUsername((string) $b['full_name'], $serviceType, $id);
        } else {
            if (!preg_match('/^[a-zA-Z0-9._@-]{3,64}$/', $username)) {
                throw new \InvalidArgumentException("Username '{$username}' harus 3-64 karakter (huruf, angka, titik, garis bawah, @, atau - tanpa spasi).");
            }
            $conflict = $this->findUsernameConflict($username, $id);
            if ($conflict) {
                throw new \RuntimeException("Username '{$username}' sudah digunakan oleh {$conflict}. Gunakan username lain atau kosongkan untuk auto-generate.");
            }
        }
        $password = trim((string) ($in['pppoe_password'] ?? ($b['pppoe_password'] ?? '')));
        if ($password === '') {
            $password = ($isHotspot ? 'HS#' : 'VB#') . rand(1000, 9999);
        } elseif (strlen($password) < 4) {
            throw new \InvalidArgumentException('Password akses minimal 4 karakter.');
        }

        $staticIp = trim((string) ($in['static_ip'] ?? ($b['static_ip'] ?? '')));
        if ($staticIp !== '') {
            if (!filter_var($staticIp, FILTER_VALIDATE_IP)) {
                throw new \InvalidArgumentException("Format IP Static '{$staticIp}' tidak valid.");
            }
            $dupIp = $this->db->queryOne("SELECT full_name, customer_code FROM customers WHERE static_ip = :ip AND status != 'terminated' LIMIT 1", [':ip' => $staticIp]);
            if ($dupIp) {
                throw new \RuntimeException("IP Static '{$staticIp}' sudah dipakai pelanggan '{$dupIp['full_name']}' ({$dupIp['customer_code']}).");
            }
            $dupBookIp = $this->db->queryOne(
                "SELECT booking_code, full_name FROM installation_bookings WHERE static_ip = :ip AND id != :bid AND status NOT IN ('activated','cancelled') LIMIT 1",
                [':ip' => $staticIp, ':bid' => $id]
            );
            if ($dupBookIp) {
                throw new \RuntimeException("IP Static '{$staticIp}' sudah direservasi oleh booking '{$dupBookIp['booking_code']}'.");
            }
        }

        $portalPin = trim((string) ($in['portal_pin'] ?? ''));
        if ($portalPin === '') {
            $portalPin = str_pad((string) rand(100000, 999999), 6, '0', STR_PAD_LEFT);
        } elseif (!preg_match('/^\d{6}$/', $portalPin)) {
            throw new \InvalidArgumentException('PIN Portal Pelanggan harus tepat 6 digit angka.');
        }

        // Optional Bonus 1 User Hotspot (isolir mirrors customer's main package!)
        $bonusEnabled = !empty($in['bonus_hotspot_enabled']) && $in['bonus_hotspot_enabled'] !== '0' && $in['bonus_hotspot_enabled'] !== 'false';
        $bonusUser = '';
        $bonusPass = '';
        $bonusPkgId = null;
        if ($bonusEnabled) {
            $rawBonusUser = trim((string) ($in['bonus_hotspot_username'] ?? ''));
            if ($rawBonusUser === '') {
                $bonusUser = $this->generateUniqueUsername($b['full_name'], 'hotspot', $id);
                $guard = 0;
                while ((strcasecmp($bonusUser, $username) === 0 || $this->findUsernameConflict($bonusUser, $id) !== null) && $guard < 12) {
                    $bonusUser = 'hs_' . strtolower(preg_replace('/[^a-z0-9]/', '', substr((string) $b['full_name'], 0, 8)) ?: 'user') . rand(1000, 9999);
                    $guard++;
                }
            } else {
                if (!preg_match('/^[a-zA-Z0-9._@-]{3,64}$/', $rawBonusUser)) {
                    throw new \InvalidArgumentException("Username Hotspot Bonus '{$rawBonusUser}' harus 3-64 karakter (tanpa spasi).");
                }
                if (strcasecmp($rawBonusUser, $username) === 0) {
                    throw new \InvalidArgumentException('Username Hotspot Bonus tidak boleh sama dengan Username utama pelanggan.');
                }
                $bConf = $this->findUsernameConflict($rawBonusUser, $id);
                if ($bConf) {
                    throw new \RuntimeException("Username Hotspot Bonus '{$rawBonusUser}' sudah digunakan oleh {$bConf}.");
                }
                $bonusUser = $rawBonusUser;
            }
            $rawBonusPass = trim((string) ($in['bonus_hotspot_password'] ?? ''));
            if ($rawBonusPass === '') {
                $bonusPass = 'HS#' . rand(1000, 9999);
            } elseif (strlen($rawBonusPass) < 4) {
                throw new \InvalidArgumentException('Password Hotspot Bonus minimal 4 karakter.');
            } else {
                $bonusPass = $rawBonusPass;
            }
            if (!empty($in['bonus_hotspot_package_id'])) {
                $candPkgId = (int) $in['bonus_hotspot_package_id'];
                $hp = $this->db->queryOne("SELECT id FROM packages WHERE id = :id AND (category = 'hotspot' OR access_type = 'hotspot') AND is_active = 1", [':id' => $candPkgId]);
                if ($hp) {
                    $bonusPkgId = (int) $hp['id'];
                }
            }
        }

        $routerId = array_key_exists('router_id', $in)
            ? (!empty($in['router_id']) ? (int) $in['router_id'] : null)
            : (!empty($b['router_id']) ? (int) $b['router_id'] : null);
        if (!$routerId) {
            $rt = $this->db->queryOne('SELECT id, isolir_profile, host FROM routers WHERE pop_id = :pid ORDER BY id ASC LIMIT 1', [':pid' => $b['pop_id']])
                ?: $this->db->queryOne('SELECT id, isolir_profile, host FROM routers ORDER BY id ASC LIMIT 1');
            $routerId = $rt ? (int) $rt['id'] : null;
        } else {
            $rt = $this->db->queryOne('SELECT id, isolir_profile, host FROM routers WHERE id = :id', [':id' => $routerId]);
            if (!$rt) {
                throw new \InvalidArgumentException('Router / NAS yang dipilih tidak ditemukan.');
            }
        }
        $isolirProfile = (string) ($rt['isolir_profile'] ?? ($b['isolir_profile'] ?: 'ISOLIR-EXPIRED'));
        $nasIp = (string) ($rt['host'] ?? ($b['nas_ip'] ?? ''));

        $odpId = !empty($b['odp_id']) ? (int) $b['odp_id'] : null;
        $odpPort = $odpId ? (int) ($b['odp_port'] ?? 0) : 0;
        $ontName = mb_substr(trim((string) ($in['ont_name'] ?? ($b['ont_name'] ?? ''))), 0, 120);
        $ontSnEnabled = array_key_exists('ont_serial_enabled', $in)
            ? (!empty($in['ont_serial_enabled']) && $in['ont_serial_enabled'] !== '0' && $in['ont_serial_enabled'] !== 'false')
            : ((string) ($b['ont_serial_enabled'] ?? '1') !== '0');
        $macEnabled = array_key_exists('mac_address_enabled', $in)
            ? (!empty($in['mac_address_enabled']) && $in['mac_address_enabled'] !== '0' && $in['mac_address_enabled'] !== 'false')
            : ((string) ($b['mac_address_enabled'] ?? '1') !== '0');
        $ontSerial = $ontSnEnabled
            ? ($b['ont_serial'] ?: ($this->resolveOntSnPrefix($ontName) . strtoupper(substr(md5($b['full_name'] . microtime(true)), 0, 7))))
            : '';
        $macAddr = $macEnabled ? (string) ($b['mac_address'] ?? '') : '';
        $rxPower = (isset($b['rx_power_dbm']) && $b['rx_power_dbm'] !== '' && $b['rx_power_dbm'] !== null && (float) $b['rx_power_dbm'] < -1.0)
            ? (float) $b['rx_power_dbm']
            : null;

        // Compute first invoice before transaction (Biaya PSB billed to customer; Fee Booking & Fee Instalasi go to Employee Payroll!)
        $feeOverrides = [];
        foreach (['psb_fee_enabled', 'installation_fee_enabled', 'booking_fee_enabled', 'tech_install_fee_enabled', 'prorata_enabled', 'psb_defer_to_cycle', 'ppn_enabled'] as $flagKey) {
            if (array_key_exists($flagKey, $in)) {
                $feeOverrides[$flagKey] = !empty($in[$flagKey]) && $in[$flagKey] !== '0' && $in[$flagKey] !== 'false';
            }
        }
        foreach (['psb_fee', 'installation_fee', 'booking_fee', 'booking_fee_employee_id', 'booking_fee_payout_mode', 'booking_fee_payout_method', 'tech_install_fee', 'tech_install_fee_employee_id', 'tech_install_fee_payout_mode', 'tech_install_fee_payout_method', 'fee_payout_mode', 'fee_payout_method', 'invoice_model_scope', 'billing_cycle_type', 'payment_mode', 'default_payment_method', 'due_mode', 'billing_day', 'due_days_after', 'isolir_time', 'ppn_mode', 'ppn_rate'] as $optKey) {
            if (array_key_exists($optKey, $in)) {
                $feeOverrides[$optKey] = $in[$optKey];
            }
        }
        foreach (['fee_payout_mode', 'booking_fee_payout_mode', 'tech_install_fee_payout_mode'] as $pmKey) {
            if (isset($in[$pmKey]) && trim((string) $in[$pmKey]) !== '' && !in_array(trim((string) $in[$pmKey]), ['payroll', 'instant'], true)) {
                throw new \InvalidArgumentException("Mode pencairan {$pmKey} harus 'instant' (Cair Saat Aktif) atau 'payroll' (Gabung Gaji).");
            }
        }

        if (isset($in['isolir_time']) && $in['isolir_time'] !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim((string) $in['isolir_time']))) {
            throw new \InvalidArgumentException('Format Jam Isolir WIB harus HH:MM (contoh: 23:59).');
        }
        if (isset($in['billing_day']) && $in['billing_day'] !== '' && ((int) $in['billing_day'] < 1 || (int) $in['billing_day'] > 31)) {
            throw new \InvalidArgumentException('Tanggal jatuh tempo harus antara 1 sampai 31.');
        }
        if (isset($in['due_days_after']) && $in['due_days_after'] !== '' && ((int) $in['due_days_after'] < 1 || (int) $in['due_days_after'] > 60)) {
            throw new \InvalidArgumentException('Batas bayar H+Hari harus antara 1 sampai 60 hari.');
        }

        $modelScope = (string) ($in['invoice_model_scope'] ?? '');
        $prorataModeInput = trim((string) ($in['prorata_mode'] ?? ($b['prorata_mode'] ?? 'inherit')));
        if ($modelScope === 'inherit') {
            $prorataModeInput = 'inherit';
        }
        $calc = $this->previewActivationBilling($id, $today, $prorataModeInput, $feeOverrides);
        // Customer billing fee (Biaya PSB): allow explicit deferral to next routine cycle when mode === 'no_invoice' + psb_defer_to_cycle
        $deferPsbToNextCycle = ($mode === 'no_invoice' && !$isFree && !empty($feeOverrides['psb_defer_to_cycle']) && (float) ($calc['psb_fee'] ?? 0) > 0);
        $finalPsbFeeEnabled = ($deferPsbToNextCycle || ($mode !== 'no_invoice' && !$isFree)) ? (bool) ($calc['psb_fee_enabled'] ?? false) : false;
        $finalPsbFee = ($deferPsbToNextCycle || ($mode !== 'no_invoice' && !$isFree)) ? (float) ($calc['psb_fee'] ?? 0) : 0.0;
        $allowedPayMethods = ['inherit', 'gateway_qris', 'gateway_va_bca', 'gateway_va_mandiri', 'gateway_va_bri', 'gateway_va_bni', 'gateway_ewallet', 'auto_deposit', 'manual_transfer', 'collector_cash'];
        $rawDefPayMethod = trim((string) ($in['default_payment_method'] ?? ($b['default_payment_method'] ?? 'inherit')));
        $storedDefPayMethod = ($modelScope === 'inherit' || !in_array($rawDefPayMethod, $allowedPayMethods, true)) ? 'inherit' : $rawDefPayMethod;
        $finalInstallMode = $finalPsbFee <= 0
            ? 'free_promo'
            : ((float) ($b['installation_fee'] ?? 0) === $finalPsbFee && ($b['installation_fee_mode'] ?? 'normal') !== 'free_promo'
                ? (string) ($b['installation_fee_mode'] ?? 'normal')
                : 'custom');

        // Employee incentives (Fee Booking & Fee Instalasi -> Cair Saat Aktif [instant])
        $finalEmpBookEnabled = (bool) ($calc['booking_fee_enabled'] ?? false);
        $finalEmpBookFee = (float) ($calc['booking_fee'] ?? 0);
        $bookEmpId = !empty($calc['booking_fee_employee_id']) ? (int) $calc['booking_fee_employee_id'] : null;
        $bookPayoutMode = 'instant';
        $bookPayoutMethod = (string) ($calc['booking_fee_payout_method'] ?? 'Transfer Bank');
        if ($bookEmpId !== null && !$this->db->queryOne('SELECT id FROM employees WHERE id = :id', [':id' => $bookEmpId])) {
            throw new \InvalidArgumentException('Karyawan penerima Fee Booking tidak ditemukan.');
        }
        if ($finalEmpBookEnabled && $finalEmpBookFee > 0 && $bookEmpId === null) {
            throw new \InvalidArgumentException('Pilih karyawan penerima Fee Booking terlebih dahulu.');
        }

        $finalEmpTechEnabled = (bool) ($calc['tech_install_fee_enabled'] ?? false);
        $finalEmpTechFee = (float) ($calc['tech_install_fee'] ?? 0);
        $techEmpId = !empty($calc['tech_install_fee_employee_id']) ? (int) $calc['tech_install_fee_employee_id'] : null;
        $techPayoutMode = 'instant';
        $techPayoutMethod = (string) ($calc['tech_install_fee_payout_method'] ?? 'Transfer Bank');
        if ($techEmpId !== null && !$this->db->queryOne('SELECT id FROM employees WHERE id = :id', [':id' => $techEmpId])) {
            throw new \InvalidArgumentException('Teknisi/karyawan penerima Fee Instalasi tidak ditemukan.');
        }
        if ($finalEmpTechEnabled && $finalEmpTechFee > 0 && $techEmpId === null) {
            throw new \InvalidArgumentException('Pilih teknisi/karyawan penerima Fee Instalasi terlebih dahulu.');
        }

        if ($modelScope === 'inherit') {
            $storedCycleType = 'inherit';
            $storedPayMode = 'inherit';
            $storedProrataMode = 'inherit';
            $storedDueMode = 'inherit';
            $storedBillingDay = (int) date('j');
            $storedIssueDay = null;
            $storedDueDaysAfter = null;
            $storedIsolirTime = null;
        } else {
            $rawCycle = trim((string) ($in['billing_cycle_type'] ?? ($b['billing_cycle_type'] ?? 'inherit')));
            $storedCycleType = in_array($rawCycle, ['inherit', 'anniversary', 'fixed_date', 'rolling_30', 'end_of_month', 'custom_day', 'bi_monthly', 'quarterly', 'annual'], true) ? $rawCycle : 'inherit';
            $rawPm = trim((string) ($in['payment_mode'] ?? ($b['payment_mode'] ?? 'inherit')));
            $storedPayMode = in_array($rawPm, ['inherit', 'prepaid', 'postpaid'], true) ? $rawPm : 'inherit';
            if ($storedCycleType === 'anniversary' || (array_key_exists('prorata_enabled', $feeOverrides) && !$feeOverrides['prorata_enabled'])) {
                $storedProrataMode = 'full_no_prorata';
            } else {
                $storedProrataMode = $prorataModeInput ?: 'inherit';
            }
            $rawDm = trim((string) ($in['due_mode'] ?? ($b['due_mode'] ?? 'inherit')));
            $storedDueMode = in_array($rawDm, ['inherit', 'fixed_day', 'relative_days'], true) ? $rawDm : 'inherit';
            $storedBillingDay = max(1, min(31, (int) ($in['billing_day'] ?? ($calc['effective_due_day'] ?? date('j')))));
            $storedIssueDay = $storedCycleType === 'anniversary'
                ? null
                : (!empty($in['invoice_issue_day']) ? max(1, min(28, (int) $in['invoice_issue_day'])) : (int) ($calc['effective_issue_day'] ?? 1));
            $storedDueDaysAfter = $storedDueMode === 'relative_days' ? max(1, min(60, (int) ($in['due_days_after'] ?? ($calc['effective_due_days_after'] ?? 7)))) : null;
            $storedIsolirTime = ($storedDueMode !== 'inherit' && !empty($in['isolir_time'])) ? trim((string) $in['isolir_time']) : null;
        }

        $billingDay = $storedBillingDay;
        $billingCycleType = $storedCycleType;
        $firstDueDate = (string) ($calc['computed_first_due_date'] ?? date('Y-m-d', strtotime('+7 days')));

        $initialCustStatus = $mode === 'wait_payment' ? 'isolated' : 'active';
        $isOnline = 0; // Real session state comes from FreeRADIUS radacct / live RouterOS API only

        $customerId = null;
        $custCode = null;
        $firstInvoiceId = null;
        $firstInvoiceNo = null;
        $firstInvoiceTotal = 0.0;
        $employeeIncentives = [];

        $this->db->beginTransaction();
        try {
            // Re-check inside transaction for atomic idempotency
            $fresh = $this->db->queryOne('SELECT status, customer_id, odp_port_reserved FROM installation_bookings WHERE id = :id', [':id' => $id]);
            if (!$fresh || $fresh['status'] === 'activated' || !empty($fresh['customer_id'])) {
                throw new \RuntimeException('Booking ini sudah diaktivasi oleh sesi lain.');
            }

            // If ODP is set and NOT yet reserved on this booking, ensure port is free & increment used_ports
            if ($odpId && (int) ($fresh['odp_port_reserved'] ?? 0) === 0) {
                $alloc = $this->reserveOdpPort($b, $odpId, $odpPort, $serviceType);
                $odpId = $alloc['odp_id'];
                $odpPort = $alloc['odp_port'];
            }

            $seq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM customers')['m'] ?? 0)) + 1;
            $custCode = 'VB-' . date('Y') . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
            while ($this->db->queryOne('SELECT id FROM customers WHERE customer_code = :c', [':c' => $custCode])) {
                $seq++;
                $custCode = 'VB-' . date('Y') . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
            }

            $rxMbps = 0.0;
            $txMbps = 0.0;

            $customerId = $this->db->insert('customers', [
                'customer_code' => $custCode,
                'full_name' => $b['full_name'],
                'email' => $b['email'] ?? '',
                'phone' => $b['phone'],
                'identity_no' => $b['identity_no'] ?? '',
                'address' => $b['address'] ?? '',
                'area' => $b['area'] ?? '',
                'latitude' => isset($b['latitude']) && $b['latitude'] !== '' && $b['latitude'] !== null ? (float) $b['latitude'] : null,
                'longitude' => isset($b['longitude']) && $b['longitude'] !== '' && $b['longitude'] !== null ? (float) $b['longitude'] : null,
                'service_type' => $serviceType,
                'package_id' => $b['package_id'],
                'pop_id' => $b['pop_id'] ?: 1,
                'router_id' => $routerId,
                'odp_id' => $odpId,
                'odp_port' => $odpPort,
                'pppoe_username' => $username,
                'pppoe_password' => $password,
                'static_ip' => $staticIp,
                'ont_name' => $ontName,
                'ont_serial' => $ontSerial,
                'ont_serial_enabled' => $ontSnEnabled ? 1 : 0,
                'mac_address' => $macAddr,
                'mac_address_enabled' => $macEnabled ? 1 : 0,
                'rx_power_dbm' => $rxPower,
                'billing_day' => $billingDay,
                'invoice_issue_day' => $storedIssueDay ?? null,
                'billing_cycle_type' => $billingCycleType,
                'payment_mode' => $storedPayMode,
                'due_mode' => $storedDueMode,
                'due_days_after' => $storedDueDaysAfter,
                'isolir_time' => $storedIsolirTime,
                'default_payment_method' => $storedDefPayMethod,
                'prorata_mode' => $storedProrataMode,
                'installation_fee_mode' => $finalInstallMode,
                'installation_fee' => $finalPsbFee,
                'booking_fee' => 0.0,
                'installation_paid' => ($mode === 'paid_now' || $finalPsbFee <= 0 || ($mode === 'no_invoice' && !$deferPsbToNextCycle)) ? 1 : 0,
                'monthly_discount' => (float) ($b['monthly_discount'] ?? 0),
                'ppn_mode' => $isFree ? 'no_ppn' : (string) ($calc['ppn_mode'] ?? 'no_ppn'),
                'ppn_rate' => $isFree ? 0.0 : (float) ($calc['ppn_rate'] ?? 0.0),
                'is_free' => $isFree ? 1 : 0,
                'free_category' => $b['free_category'] ?? '',
                'free_reason' => $b['free_reason'] ?? '',
                'auto_isolir_exempt' => $isFree ? 1 : 0,
                'status' => $initialCustStatus,
                'is_online' => $isOnline,
                'current_rx_mbps' => $rxMbps,
                'current_tx_mbps' => $txMbps,
                'join_date' => $today,
                'isolated_at' => $initialCustStatus === 'isolated' ? $now : null,
                'notes' => trim(($b['notes'] ? $b['notes'] . "\n" : '') . "Diaktivasi dari Booking {$b['booking_code']} (Teknisi: " . ($b['technician_name'] ?: '-') . ')'),
                'portal_pin' => $portalPin,
                'bonus_hotspot_enabled' => $bonusEnabled ? 1 : 0,
                'bonus_hotspot_username' => $bonusUser,
                'bonus_hotspot_password' => $bonusPass,
                'bonus_hotspot_package_id' => $bonusPkgId,
                'created_at' => $now,
            ]);

            if ($ontSerial !== '') {
                (new OntStockService($this->db, $this->auth))->markDeployedBySerial($ontSerial, (int) $customerId, (string) $b['full_name'], $ontName, $macAddr, $now);
            }

            // Create First Invoice if applicable
            if ($mode !== 'no_invoice' && ($calc['total_before_unique'] > 0)) {
                $ymCompact = date('Ym');
                $period = date('Y-m');
                $effPayMethodCode = (string) ($calc['effective_payment_method'] ?? 'gateway_qris');
                $uniqueCode = ($mode !== 'paid_now' && $effPayMethodCode === 'manual_transfer') ? rand(101, 599) : 0;
                $firstInvoiceTotal = round($calc['total_before_unique'] + $uniqueCode);

                $invSeq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM invoices')['m'] ?? 0)) + 1001;
                $firstInvoiceNo = "INV/{$ymCompact}/" . str_pad((string) $invSeq, 4, '0', STR_PAD_LEFT);
                while ($this->db->queryOne('SELECT id FROM invoices WHERE invoice_no = :n', [':n' => $firstInvoiceNo])) {
                    $invSeq++;
                    $firstInvoiceNo = "INV/{$ymCompact}/" . str_pad((string) $invSeq, 4, '0', STR_PAD_LEFT);
                }

                $modelDesc = ($calc['effective_cycle_type'] === 'anniversary' ? 'Anniversary' : 'Kalender Serentak')
                    . ' • ' . ($calc['effective_payment_mode'] === 'postpaid' ? 'Pasca Bayar' : 'Prabayar');
                $psbPart = $finalPsbFee > 0 ? ' + Biaya PSB Rp ' . number_format($finalPsbFee, 0, ',', '.') : '';
                $proPart = $calc['is_prorata'] ? " ({$calc['prorata_note']})" : '';
                $coverMarker = !empty($calc['merges_next_month']) && !empty($calc['merged_next_period'])
                    ? " [COVER_NEXT:{$calc['merged_next_period']}]"
                    : '';
                $firstInvoiceId = $this->db->insert('invoices', [
                    'invoice_no' => $firstInvoiceNo,
                    'customer_id' => $customerId,
                    'package_id' => $b['package_id'],
                    'billing_period' => $period,
                    'issue_date' => $today,
                    'due_date' => $firstDueDate,
                    'subtotal' => $calc['package_subtotal'],
                    'booking_fee' => 0.0,
                    'installation_fee' => $finalPsbFee,
                    'is_prorata' => $calc['is_prorata'] ? 1 : 0,
                    'tax_amount' => $calc['tax_amount'],
                    'discount_amount' => $calc['monthly_discount'],
                    'late_fee' => 0,
                    'unique_code' => $uniqueCode,
                    'total_amount' => $firstInvoiceTotal,
                    'paid_amount' => 0,
                    'status' => 'unpaid',
                    'notes' => "Tagihan Aktivasi {$b['package_name']} [{$modelDesc}]{$proPart}{$psbPart} [{$b['booking_code']}]{$coverMarker}",
                    'created_at' => $now,
                ]);
            }

            // Process Employee Fee Booking & Fee Instalasi:
            // - 'instant' -> Direct cash/bank disbursement when active (records into expenses per POP, NEVER adds to payroll)
            // - 'payroll' -> Merges into monthly salary via payroll_adjustments + syncs draft payroll slip (NEVER doubles into expenses)
            $payPeriod = date('Y-m');
            $ymExp = date('Ym');
            $feeItems = [
                [
                    'enabled' => $finalEmpBookEnabled,
                    'amount' => $finalEmpBookFee,
                    'emp_id' => $bookEmpId,
                    'payout_mode' => $bookPayoutMode,
                    'payout_method' => $bookPayoutMethod,
                    'category' => 'Fee Booking PSB',
                    'label' => 'Fee Booking',
                    'title' => "Fee Booking {$b['booking_code']} — {$b['full_name']}",
                    'type' => 'booking_fee',
                ],
                [
                    'enabled' => $finalEmpTechEnabled,
                    'amount' => $finalEmpTechFee,
                    'emp_id' => $techEmpId,
                    'payout_mode' => $techPayoutMode,
                    'payout_method' => $techPayoutMethod,
                    'category' => 'Fee Instalasi Teknisi',
                    'label' => 'Fee Instalasi',
                    'title' => "Fee Instalasi {$b['booking_code']} — {$b['full_name']}",
                    'type' => 'tech_install_fee',
                ],
            ];
            $payoutStates = [
                'booking_fee' => ['status' => 'none', 'expense_id' => null, 'method' => null],
                'tech_install_fee' => ['status' => 'none', 'expense_id' => null, 'method' => null],
            ];
            $instantPayoutWaQueue = [];
            $payrollSyncEmpIds = [];

            foreach ($feeItems as $fi) {
                if (!$fi['enabled'] || $fi['amount'] <= 0 || empty($fi['emp_id'])) {
                    continue;
                }
                $empRow = $this->db->queryOne('SELECT id, full_name, phone, bank_name, bank_account FROM employees WHERE id = :id', [':id' => $fi['emp_id']]);
                if (!$empRow) {
                    continue;
                }

                if ($fi['payout_mode'] === 'instant') {
                    $expTitle = "Pencairan {$fi['label']} {$b['booking_code']} — {$empRow['full_name']} ({$b['full_name']})";
                    $dupExp = $this->db->queryOne(
                        "SELECT id, expense_no FROM expenses WHERE category = 'Komisi & Fee PSB Karyawan' AND title = :t LIMIT 1",
                        [':t' => $expTitle]
                    );
                    if ($dupExp) {
                        $expId = (int) $dupExp['id'];
                        $expNo = (string) $dupExp['expense_no'];
                    } else {
                        $expSeq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM expenses')['m'] ?? 0)) + 101;
                        $expNo = "EXP-FEE-{$ymExp}-" . str_pad((string) $expSeq, 4, '0', STR_PAD_LEFT);
                        while ($this->db->queryOne('SELECT id FROM expenses WHERE expense_no = :no', [':no' => $expNo])) {
                            $expSeq++;
                            $expNo = "EXP-FEE-{$ymExp}-" . str_pad((string) $expSeq, 4, '0', STR_PAD_LEFT);
                        }
                        $bankDesc = !empty($empRow['bank_account']) ? trim("{$empRow['bank_name']} {$empRow['bank_account']}") : 'Kas/Tunai';
                        $expId = $this->db->insert('expenses', [
                            'expense_no' => $expNo,
                            'category' => 'Komisi & Fee PSB Karyawan',
                            'title' => $expTitle,
                            'amount' => $fi['amount'],
                            'expense_date' => $today,
                            'vendor' => "{$empRow['full_name']} ({$bankDesc})",
                            'payment_method' => $fi['payout_method'],
                            'pop_id' => $b['pop_id'] ?: 1,
                            'notes' => "Dicairkan langsung saat Aktivasi {$b['booking_code']} (Pelanggan {$custCode} - {$b['full_name']})",
                            'created_by' => $actor['full_name'] ?? 'Admin',
                            'created_at' => $now,
                        ]);
                    }
                    $payoutStates[$fi['type']] = [
                        'status' => 'disbursed',
                        'expense_id' => $expId,
                        'method' => $fi['payout_method'],
                    ];
                    $employeeIncentives[] = [
                        'type' => $fi['type'],
                        'category' => $fi['category'],
                        'payout_mode' => 'instant',
                        'payout_status' => 'disbursed',
                        'payout_method' => $fi['payout_method'],
                        'employee_id' => (int) $fi['emp_id'],
                        'employee_name' => (string) $empRow['full_name'],
                        'amount' => (float) $fi['amount'],
                        'expense_id' => $expId,
                        'expense_no' => $expNo,
                        'adjustment_id' => null,
                    ];
                    if (!empty($empRow['phone'])) {
                        $instantPayoutWaQueue[] = [
                            'name' => (string) $empRow['full_name'],
                            'phone' => (string) $empRow['phone'],
                            'label' => $fi['label'],
                            'amount' => (float) $fi['amount'],
                            'method' => $fi['payout_method'],
                            'exp_no' => $expNo,
                        ];
                    }
                } else {
                    $dupAdj = $this->db->queryOne(
                        "SELECT id FROM payroll_adjustments WHERE employee_id = :eid AND period = :per AND category = :cat AND title = :t LIMIT 1",
                        [':eid' => $fi['emp_id'], ':per' => $payPeriod, ':cat' => $fi['category'], ':t' => $fi['title']]
                    );
                    $adjId = $dupAdj ? (int) $dupAdj['id'] : $this->db->insert('payroll_adjustments', [
                        'employee_id' => $fi['emp_id'],
                        'period' => $payPeriod,
                        'tx_date' => $today,
                        'adj_type' => 'incentive',
                        'category' => $fi['category'],
                        'title' => $fi['title'],
                        'amount' => $fi['amount'],
                        'notes' => "Digabung ke gaji dari Aktivasi {$b['booking_code']} ({$custCode})",
                        'source_mode' => 'auto',
                        'area_name' => (string) ($b['area'] ?? ''),
                        'customer_id' => $custId,
                        'payout_status' => 'pending_payroll',
                        'created_by' => $actor['full_name'] ?? 'Admin',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $payoutStates[$fi['type']] = [
                        'status' => 'scheduled_payroll',
                        'expense_id' => null,
                        'method' => 'Payroll Bulanan',
                    ];
                    $payrollSyncEmpIds[(int) $fi['emp_id']] = true;
                    $employeeIncentives[] = [
                        'type' => $fi['type'],
                        'category' => $fi['category'],
                        'payout_mode' => 'payroll',
                        'payout_status' => 'scheduled_payroll',
                        'payout_method' => 'Payroll Bulanan',
                        'employee_id' => (int) $fi['emp_id'],
                        'employee_name' => (string) $empRow['full_name'],
                        'amount' => (float) $fi['amount'],
                        'expense_id' => null,
                        'expense_no' => null,
                        'adjustment_id' => $adjId,
                    ];
                }
            }

            $hasDisbursed = ($payoutStates['booking_fee']['status'] === 'disbursed' || $payoutStates['tech_install_fee']['status'] === 'disbursed');

            // Update booking -> activated & release reservation flag (ownership transferred to customer!)
            $this->db->update('installation_bookings', [
                'router_id' => $routerId,
                'odp_id' => $odpId,
                'odp_port' => $odpPort,
                'odp_port_reserved' => 0,
                'pppoe_username' => $username,
                'pppoe_password' => $password,
                'static_ip' => $staticIp,
                'ont_name' => $ontName,
                'ont_serial' => $ontSerial,
                'ont_serial_enabled' => $ontSnEnabled ? 1 : 0,
                'mac_address' => $macAddr,
                'mac_address_enabled' => $macEnabled ? 1 : 0,
                'rx_power_dbm' => $rxPower,
                'billing_cycle_type' => $billingCycleType,
                'payment_mode' => $storedPayMode,
                'prorata_mode' => $storedProrataMode,
                'due_mode' => $storedDueMode,
                'due_days_after' => $storedDueDaysAfter,
                'billing_day' => $billingDay,
                'invoice_issue_day' => $storedIssueDay ?? null,
                'isolir_time' => $storedIsolirTime,
                'booking_fee_enabled' => $finalEmpBookEnabled ? 1 : 0,
                'booking_fee' => $finalEmpBookFee,
                'booking_fee_employee_id' => $bookEmpId,
                'booking_fee_payout_mode' => $bookPayoutMode,
                'booking_fee_payout_status' => $payoutStates['booking_fee']['status'],
                'booking_fee_expense_id' => $payoutStates['booking_fee']['expense_id'],
                'booking_fee_payout_method' => $payoutStates['booking_fee']['method'],
                'tech_install_fee_enabled' => $finalEmpTechEnabled ? 1 : 0,
                'tech_install_fee' => $finalEmpTechFee,
                'tech_install_fee_employee_id' => $techEmpId,
                'tech_install_fee_payout_mode' => $techPayoutMode,
                'tech_install_fee_payout_status' => $payoutStates['tech_install_fee']['status'],
                'tech_install_fee_expense_id' => $payoutStates['tech_install_fee']['expense_id'],
                'tech_install_fee_payout_method' => $payoutStates['tech_install_fee']['method'],
                'fee_payout_at' => $hasDisbursed ? $now : null,
                'installation_fee_enabled' => $finalPsbFeeEnabled ? 1 : 0,
                'installation_fee' => $finalPsbFee,
                'installation_fee_mode' => $finalInstallMode,
                'ppn_mode' => $isFree ? 'no_ppn' : (string) ($calc['ppn_mode'] ?? 'no_ppn'),
                'ppn_rate' => $isFree ? 0.0 : (float) ($calc['ppn_rate'] ?? 0.0),
                'customer_id' => $customerId,
                'bonus_hotspot_enabled' => $bonusEnabled ? 1 : 0,
                'bonus_hotspot_username' => $bonusUser,
                'bonus_hotspot_password' => $bonusPass,
                'bonus_hotspot_package_id' => $bonusPkgId,
                'first_invoice_id' => $firstInvoiceId,
                'activation_payment_policy' => $mode === 'wait_payment' ? 'pay_first' : ($mode === 'no_invoice' ? 'free_promo' : 'post_install'),
                'installed_at' => $b['installed_at'] ?: $now,
                'activated_at' => $now,
                'status' => 'activated',
                'updated_at' => $now,
            ], 'id = :id', [':id' => $id]);

            $this->logStep(
                $id,
                (string) $b['status'],
                'activated',
                'Aktivasi & Provisioning Pelanggan Selesai',
                "Pelanggan {$custCode} dibuat • Status: {$initialCustStatus}"
                    . ($firstInvoiceNo ? " • Invoice: {$firstInvoiceNo} (Rp " . number_format($firstInvoiceTotal, 0, ',', '.') . ')' : ' • Tanpa tagihan awal')
                    . (!empty($employeeIncentives) ? ' • Fee Karyawan: ' . count($employeeIncentives) . ' item (' . ($hasDisbursed ? 'Cair Langsung' : 'Gabung Payroll') . ')' : ''),
                $actor['full_name']
            );

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        // Notify employees whose fee was immediately disbursed on activation
        if (!empty($instantPayoutWaQueue) && (!isset($in['notify_wa']) || !empty($in['notify_wa']))) {
            foreach ($instantPayoutWaQueue as $wq) {
                $msgEmp = "Halo *{$wq['name']}*,\n\nSelamat! Layanan PSB *{$b['booking_code']}* ({$b['full_name']}) telah *AKTIF*.\n*{$wq['label']}* sebesar *Rp " . number_format($wq['amount'], 0, ',', '.') . "* dicairkan langsung via *{$wq['method']}* (Ref: {$wq['exp_no']}).\n\nTerima kasih atas kerja hebat Anda!";
                $this->notifier->sendWhatsApp(null, $wq['name'], $wq['phone'], $msgEmp, 'FEE_INSTANT_DISBURSE');
            }
        }

        // If paid_now selected and invoice exists -> settle via BillingService::payInvoice (outside outer tx so payInvoice manages its own tx cleanly!)
        $paymentRes = null;
        if ($mode === 'paid_now' && $firstInvoiceId) {
            $payMethod = trim((string) ($in['payment_method'] ?? ($calc['effective_payment_method_label'] ?? 'Tunai Teknisi'))) ?: 'Tunai Teknisi';
            $payChannel = trim((string) ($in['payment_channel'] ?? 'PSB Loket / Lapangan')) ?: 'PSB Loket / Lapangan';
            $payMeta = ['source_type' => 'admin'];
            if (!empty($in['cash_account_id'])) {
                $payMeta['cash_account_id'] = (int) $in['cash_account_id'];
            }
            $paymentRes = $this->billing->payInvoice(
                $firstInvoiceId,
                $payMethod,
                $payChannel,
                $actor['full_name'] ?? 'Admin',
                "Pelunasan Aktivasi PSB {$b['booking_code']}",
                isset($actor['id']) ? (int) $actor['id'] : null,
                null,
                'validated',
                $payMeta
            );
            $this->db->update('customers', ['installation_paid' => 1], 'id = :id', [':id' => $customerId]);
        }

        $mikrotikRes = ['ok' => true, 'message' => 'Aktivasi pelanggan selesai di database lokal'];

        // Send WhatsApp activation notification
        if (!isset($in['notify_wa']) || !empty($in['notify_wa'])) {
            $baseUrl = app_base_url();
            $invText = '';
            if ($firstInvoiceNo) {
                $effPayLbl = (string) ($calc['effective_payment_method_label'] ?? 'QRIS / Virtual Account');
                $invText = $mode === 'paid_now'
                    ? "• Invoice Awal: {$firstInvoiceNo} (LUNAS Rp " . number_format($firstInvoiceTotal, 0, ',', '.') . ")\n"
                    : "• Tagihan Awal: {$firstInvoiceNo} — *Rp " . number_format($firstInvoiceTotal, 0, ',', '.') . "* (JT: {$firstDueDate})\n• Pembayaran ({$effPayLbl}): {$baseUrl}/pay.php?invoice_id={$firstInvoiceId}\n";
            } elseif ($deferPsbToNextCycle && $finalPsbFee > 0) {
                $invText = "• Biaya Pasang Baru (PSB): *Rp " . number_format($finalPsbFee, 0, ',', '.') . "* (masuk tagihan siklus rutin berikutnya).\n";
            }
            $msg = $this->notifier->renderTemplate('BOOKING_ACTIVATED', [
                'nama' => $b['full_name'],
                'customer_code' => $custCode,
                'booking_code' => $b['booking_code'],
                'paket' => $b['package_name'] ?? '-',
                'username' => $username,
                'password' => $password,
                'portal_pin' => $portalPin,
                'info_tagihan' => $invText,
            ]);
            if ($bonusEnabled && $bonusUser !== '') {
                $msg .= "\n\n🎁 *Bonus Gratis 1 User Hotspot:*\n• Username: *{$bonusUser}*\n• Password: *{$bonusPass}*\n• Catatan: Aktif/Isolir otomatis mengikuti paket utama Anda.";
            }
            $this->notifier->sendWhatsApp($customerId, $b['full_name'], $b['phone'], $msg, 'BOOKING_ACTIVATED');
        }

        $this->auth->audit(
            (int) $actor['id'],
            $actor['full_name'],
            'BOOKING_ACTIVATE',
            "Aktivasi PSB {$b['booking_code']} -> Pelanggan {$custCode} ({$b['full_name']}) • Mode: {$mode}" . ($firstInvoiceNo ? " • Inv: {$firstInvoiceNo}" : ''),
            'booking',
            $id
        );

        return [
            'booking_id' => $id,
            'customer_id' => $customerId,
            'customer_code' => $custCode,
            'customer_status' => $initialCustStatus,
            'service_type' => $serviceType,
            'pppoe_username' => $username,
            'pppoe_password' => $password,
            'portal_pin' => $portalPin,
            'bonus_hotspot_enabled' => $bonusEnabled ? 1 : 0,
            'bonus_hotspot_username' => $bonusUser,
            'bonus_hotspot_password' => $bonusPass,
            'first_invoice_id' => $firstInvoiceId,
            'first_invoice_no' => $firstInvoiceNo,
            'first_invoice_total' => $firstInvoiceTotal,
            'first_invoice_tax' => (float) ($calc['tax_amount'] ?? 0),
            'first_invoice_due_date' => $firstDueDate,
            'ppn_enabled' => !$isFree && !empty($calc['ppn_enabled']),
            'ppn_mode' => $isFree ? 'no_ppn' : (string) ($calc['ppn_mode'] ?? 'no_ppn'),
            'ppn_rate' => $isFree ? 0.0 : (float) ($calc['ppn_rate'] ?? 0.0),
            'invoice_model' => [
                'scope' => $modelScope ?: ($storedCycleType === 'inherit' && $storedPayMode === 'inherit' && $storedDueMode === 'inherit' ? 'inherit' : 'custom'),
                'cycle_type' => $calc['effective_cycle_type'],
                'payment_mode' => $calc['effective_payment_mode'],
                'default_payment_method' => $calc['effective_payment_method'],
                'default_payment_method_label' => $calc['effective_payment_method_label'],
                'prorata_mode' => $calc['prorata_mode'],
                'due_mode' => $calc['effective_due_mode'],
                'issue_day' => $calc['effective_issue_day'],
                'due_day' => $calc['effective_due_day'],
                'due_days_after' => $calc['effective_due_days_after'],
                'isolir_time' => $calc['effective_isolir_time'],
            ],
            'psb_defer_to_cycle' => $deferPsbToNextCycle,
            'psb_fee' => $finalPsbFee,
            'installation_fee' => $finalPsbFee,
            'booking_fee' => $finalEmpBookFee,
            'booking_fee_employee_id' => $bookEmpId,
            'booking_fee_payout_mode' => $bookPayoutMode,
            'booking_fee_payout_status' => $payoutStates['booking_fee']['status'],
            'booking_fee_expense_id' => $payoutStates['booking_fee']['expense_id'],
            'tech_install_fee' => $finalEmpTechFee,
            'tech_install_fee_employee_id' => $techEmpId,
            'tech_install_fee_payout_mode' => $techPayoutMode,
            'tech_install_fee_payout_status' => $payoutStates['tech_install_fee']['status'],
            'tech_install_fee_expense_id' => $payoutStates['tech_install_fee']['expense_id'],
            'employee_incentives' => $employeeIncentives,
            'payment' => $paymentRes,
        ];
    }

    public function cancelBooking(int $id, string $reason, array $actor): array
    {
        $now = date('Y-m-d H:i:s');
        $cleanReason = mb_substr(trim($reason) ?: 'Dibatalkan oleh admin', 0, 250);

        $this->db->beginTransaction();
        try {
            $b = $this->db->queryOne('SELECT * FROM installation_bookings WHERE id = :id', [':id' => $id]);
            if (!$b) {
                throw new \RuntimeException('Booking tidak ditemukan.');
            }
            if ($b['status'] === 'activated') {
                throw new \RuntimeException('Booking yang sudah aktif menjadi pelanggan tidak dapat dibatalkan.');
            }
            if ($b['status'] === 'cancelled') {
                throw new \RuntimeException('Booking ini sudah berstatus dibatalkan.');
            }

            if ((int) ($b['odp_port_reserved'] ?? 0) === 1 && !empty($b['odp_id'])) {
                $this->db->execute(
                    'UPDATE odp_nodes SET used_ports = CASE WHEN used_ports > 0 THEN used_ports - 1 ELSE 0 END WHERE id = :oid',
                    [':oid' => (int) $b['odp_id']]
                );
            }

            $this->db->update('installation_bookings', [
                'status' => 'cancelled',
                'odp_port_reserved' => 0,
                'cancelled_at' => $now,
                'cancel_reason' => $cleanReason,
                'updated_at' => $now,
            ], 'id = :id', [':id' => $id]);

            $this->logStep(
                $id,
                (string) $b['status'],
                'cancelled',
                'Booking Dibatalkan',
                "Alasan: {$cleanReason}" . ((int) ($b['odp_port_reserved'] ?? 0) === 1 ? ' (Reservasi port ODP dilepas otomatis)' : ''),
                $actor['full_name']
            );

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'BOOKING_CANCEL', "Batalkan booking {$b['booking_code']} — {$cleanReason}", 'booking', $id);
        return ['id' => $id, 'status' => 'cancelled'];
    }

    public function reopenBooking(int $id, array $actor): array
    {
        $now = date('Y-m-d H:i:s');
        $b = $this->db->queryOne('SELECT * FROM installation_bookings WHERE id = :id', [':id' => $id]);
        if (!$b) {
            throw new \RuntimeException('Booking tidak ditemukan.');
        }
        if ($b['status'] !== 'cancelled') {
            throw new \RuntimeException('Hanya booking berstatus dibatalkan yang bisa dibuka kembali.');
        }

        $this->db->update('installation_bookings', [
            'status' => 'booked',
            'odp_id' => null,
            'odp_port' => 0,
            'odp_port_reserved' => 0,
            'cancelled_at' => null,
            'cancel_reason' => null,
            'updated_at' => $now,
        ], 'id = :id', [':id' => $id]);

        $this->logStep($id, 'cancelled', 'booked', 'Booking Dibuka Kembali', 'Booking diaktifkan kembali ke antrean awal untuk penjadwalan ulang.', $actor['full_name']);
        $this->auth->audit((int) $actor['id'], $actor['full_name'], 'BOOKING_REOPEN', "Buka kembali booking {$b['booking_code']}", 'booking', $id);
        return ['id' => $id, 'status' => 'booked'];
    }

    public function trackPublic(string $query): array
    {
        $q = trim($query);
        if ($q === '') {
            throw new \InvalidArgumentException('Masukkan Kode Booking, Token Lacak, atau Nomor WhatsApp.');
        }
        $normPhone = self::normalizePhone($q);

        $b = $this->db->queryOne(
            "SELECT b.id, b.booking_code, b.tracking_token, b.full_name, b.phone, b.area, b.address,
                    b.service_type, b.status, b.preferred_date, b.preferred_slot, b.scheduled_date, b.scheduled_slot,
                    b.technician_name, b.odp_port, b.rx_power_dbm, b.survey_result, b.installation_fee,
                    b.created_at, b.surveyed_at, b.install_started_at, b.installed_at, b.activated_at, b.cancelled_at, b.cancel_reason,
                    b.first_invoice_id, b.customer_id,
                    p.name AS package_name, p.speed_down_mbps, p.speed_up_mbps, p.price AS package_price,
                    pop.name AS pop_name, pop.city AS pop_city,
                    o.code AS odp_code,
                    c.customer_code, c.status AS customer_status,
                    inv.invoice_no AS first_invoice_no, inv.status AS first_invoice_status, inv.total_amount AS first_invoice_total, inv.paid_amount AS first_invoice_paid
             FROM installation_bookings b
             LEFT JOIN packages p ON p.id = b.package_id
             LEFT JOIN pops pop ON pop.id = b.pop_id
             LEFT JOIN odp_nodes o ON o.id = b.odp_id
             LEFT JOIN customers c ON c.id = b.customer_id
             LEFT JOIN invoices inv ON inv.id = b.first_invoice_id
             WHERE UPPER(b.booking_code) = UPPER(:q1)
                OR UPPER(b.tracking_token) = UPPER(:q2)
                OR b.phone = :ph
             ORDER BY b.id DESC LIMIT 1",
            [':q1' => $q, ':q2' => $q, ':ph' => $normPhone ?: '__none__']
        );

        if (!$b) {
            throw new \RuntimeException('Data booking tidak ditemukan. Periksa kembali Kode Booking, Token, atau Nomor WhatsApp Anda.');
        }

        // Mask address & phone partially for public privacy
        $ph = (string) $b['phone'];
        $b['phone_masked'] = strlen($ph) > 6 ? substr($ph, 0, 4) . str_repeat('*', max(3, strlen($ph) - 7)) . substr($ph, -3) : $ph;
        unset($b['phone']);

        $logs = $this->db->query(
            'SELECT to_status, action_title, created_at FROM installation_logs WHERE booking_id = :id ORDER BY id ASC',
            [':id' => $b['id']]
        );

        return [
            'booking' => $b,
            'timeline' => $logs,
        ];
    }

    /**
     * Validates, casts, and normalizes optional GPS coordinate pairs for bookings.
     */
    private function normalizeGeoPair(array $in, array $fallback = []): array
    {
        $parseAxis = static function (string $key, float $min, float $max, string $label) use ($in, $fallback): ?float {
            if (array_key_exists($key, $in)) {
                $raw = $in[$key];
                if ($raw === '' || $raw === null) {
                    return null;
                }
                if (!is_numeric($raw)) {
                    throw new \InvalidArgumentException("Nilai {$label} harus berupa angka desimal valid.");
                }
                $val = round((float) $raw, 7);
            } elseif (isset($fallback[$key]) && $fallback[$key] !== '' && $fallback[$key] !== null && is_numeric($fallback[$key])) {
                $val = round((float) $fallback[$key], 7);
            } else {
                return null;
            }
            if ($val < $min || $val > $max) {
                throw new \InvalidArgumentException("Koordinat {$label} tidak valid (rentang {$min} s/d {$max}).");
            }
            return $val;
        };

        $lat = $parseAxis('latitude', -90.0, 90.0, 'Latitude');
        $lng = $parseAxis('longitude', -180.0, 180.0, 'Longitude');
        if ($lat !== null && $lng !== null && abs($lat) < 0.00001 && abs($lng) < 0.00001) {
            return ['latitude' => null, 'longitude' => null];
        }
        return ['latitude' => $lat, 'longitude' => $lng];
    }

    /**
     * Atomically reserves or transfers ODP port for a booking (must run inside active DB transaction).
     */
    private function reserveOdpPort(array $booking, ?int $newOdpId, int $newPort, string $serviceType): array
    {
        $oldOdpId = !empty($booking['odp_id']) ? (int) $booking['odp_id'] : null;
        $wasReserved = (int) ($booking['odp_port_reserved'] ?? 0) === 1;
        $bookingId = (int) $booking['id'];

        if (!$newOdpId) {
            if ($wasReserved && $oldOdpId) {
                $this->db->execute(
                    'UPDATE odp_nodes SET used_ports = CASE WHEN used_ports > 0 THEN used_ports - 1 ELSE 0 END WHERE id = :oid',
                    [':oid' => $oldOdpId]
                );
            }
            return ['odp_id' => null, 'odp_port' => 0, 'odp_port_reserved' => 0];
        }

        $odp = $this->db->queryOne('SELECT * FROM odp_nodes WHERE id = :id', [':id' => $newOdpId]);
        if (!$odp) {
            throw new \InvalidArgumentException('Node ODP yang dipilih tidak ditemukan.');
        }
        $totalPorts = max(1, (int) ($odp['total_ports'] ?? 8));

        // Release old reservation first if switching to a different ODP
        if ($wasReserved && $oldOdpId && $oldOdpId !== $newOdpId) {
            $this->db->execute(
                'UPDATE odp_nodes SET used_ports = CASE WHEN used_ports > 0 THEN used_ports - 1 ELSE 0 END WHERE id = :oid',
                [':oid' => $oldOdpId]
            );
            $wasReserved = false;
        }

        // Auto-pick first free port if port <= 0
        if ($newPort <= 0) {
            $matrix = $this->getOdpPortMatrix($newOdpId, $bookingId);
            if (!$matrix['first_free_port']) {
                throw new \RuntimeException("Semua port pada ODP {$odp['code']} ({$totalPorts} port) sudah terpakai/direservasi. Pilih ODP lain.");
            }
            $newPort = (int) $matrix['first_free_port'];
        }

        if ($newPort < 1 || $newPort > $totalPorts) {
            throw new \InvalidArgumentException("Nomor port ODP harus antara 1 sampai {$totalPorts}.");
        }

        // Verify port is not held by another customer or another open booking
        $takenCust = $this->db->queryOne(
            "SELECT customer_code, full_name FROM customers WHERE odp_id = :oid AND odp_port = :p AND status != 'terminated' LIMIT 1",
            [':oid' => $newOdpId, ':p' => $newPort]
        );
        if ($takenCust) {
            throw new \RuntimeException("Port {$newPort} pada ODP {$odp['code']} sudah dipakai pelanggan {$takenCust['full_name']} ({$takenCust['customer_code']}).");
        }

        $takenBook = $this->db->queryOne(
            "SELECT booking_code, full_name FROM installation_bookings
             WHERE odp_id = :oid AND odp_port = :p AND odp_port_reserved = 1 AND id != :bid AND status NOT IN ('activated','cancelled') LIMIT 1",
            [':oid' => $newOdpId, ':p' => $newPort, ':bid' => $bookingId]
        );
        if ($takenBook) {
            throw new \RuntimeException("Port {$newPort} pada ODP {$odp['code']} sudah direservasi oleh booking {$takenBook['booking_code']} ({$takenBook['full_name']}).");
        }

        if (!$wasReserved) {
            $freshOdp = $this->db->queryOne('SELECT used_ports, total_ports, code FROM odp_nodes WHERE id = :id', [':id' => $newOdpId]);
            if ((int) ($freshOdp['used_ports'] ?? 0) >= (int) ($freshOdp['total_ports'] ?? 8)) {
                throw new \RuntimeException("Kapasitas port ODP {$freshOdp['code']} penuh ({$freshOdp['used_ports']}/{$freshOdp['total_ports']}).");
            }
            $this->db->execute('UPDATE odp_nodes SET used_ports = used_ports + 1 WHERE id = :oid', [':oid' => $newOdpId]);
        }

        return [
            'odp_id' => $newOdpId,
            'odp_port' => $newPort,
            'odp_port_reserved' => 1,
        ];
    }

    public function suggestCredentials(int $bookingId): array
    {
        $b = $this->db->queryOne(
            'SELECT b.id, b.full_name, b.service_type, b.pppoe_username, b.pppoe_password, p.category AS pkg_cat, p.access_type AS pkg_at
             FROM installation_bookings b
             LEFT JOIN packages p ON p.id = b.package_id
             WHERE b.id = :id',
            [':id' => $bookingId]
        );
        if (!$b) {
            throw new \RuntimeException('Booking tidak ditemukan.');
        }
        $stype = (string) ($b['service_type'] ?? 'pppoe');
        if (strtolower((string) ($b['pkg_at'] ?? '')) === 'hotspot' || strtolower((string) ($b['pkg_cat'] ?? '')) === 'hotspot') {
            $stype = 'hotspot';
        } elseif (strtolower((string) ($b['pkg_at'] ?? '')) === 'static_ip' || strtolower((string) ($b['pkg_cat'] ?? '')) === 'dedicated') {
            $stype = 'dedicated';
        }
        $isHotspot = $stype === 'hotspot';
        $username = $this->generateUniqueUsername((string) $b['full_name'], $stype, $bookingId);
        $password = ($isHotspot ? 'HS#' : 'VB#') . rand(1000, 9999);
        $pin = str_pad((string) rand(100000, 999999), 6, '0', STR_PAD_LEFT);
        $bonusUser = $this->generateUniqueUsername((string) $b['full_name'], 'hotspot', $bookingId);
        $guard = 0;
        while ((strcasecmp($bonusUser, $username) === 0 || $this->findUsernameConflict($bonusUser, $bookingId) !== null) && $guard < 12) {
            $bonusUser = 'hs_' . strtolower(preg_replace('/[^a-z0-9]/', '', substr((string) $b['full_name'], 0, 8)) ?: 'user') . rand(1000, 9999);
            $guard++;
        }
        $bonusPass = 'HS#' . rand(1000, 9999);

        return [
            'pppoe_username' => $username,
            'pppoe_password' => $password,
            'portal_pin' => $pin,
            'bonus_hotspot_username' => $bonusUser,
            'bonus_hotspot_password' => $bonusPass,
        ];
    }

    public function checkCredentialAvailability(int $bookingId, string $username = '', string $staticIp = '', string $bonusUsername = ''): array
    {
        $u = trim($username);
        $ip = trim($staticIp);
        $bu = trim($bonusUsername);

        $userOk = true;
        $userMsg = 'Siap digunakan (auto-generate jika kosong)';
        if ($u !== '') {
            if (!preg_match('/^[a-zA-Z0-9._@-]{3,64}$/', $u)) {
                $userOk = false;
                $userMsg = 'Format tidak valid (3-64 karakter, tanpa spasi)';
            } else {
                $conflict = $this->findUsernameConflict($u, $bookingId);
                if ($conflict) {
                    $userOk = false;
                    $userMsg = "Sudah digunakan oleh {$conflict}";
                } else {
                    $userMsg = "Tersedia & Unik ({$u})";
                }
            }
        }

        $bonusOk = true;
        $bonusMsg = 'Siap digunakan (auto-generate jika kosong)';
        if ($bu !== '') {
            if (!preg_match('/^[a-zA-Z0-9._@-]{3,64}$/', $bu)) {
                $bonusOk = false;
                $bonusMsg = 'Format tidak valid (3-64 karakter, tanpa spasi)';
            } elseif ($u !== '' && strcasecmp($bu, $u) === 0) {
                $bonusOk = false;
                $bonusMsg = 'Tidak boleh sama dengan Username utama';
            } else {
                $bConf = $this->findUsernameConflict($bu, $bookingId);
                if ($bConf) {
                    $bonusOk = false;
                    $bonusMsg = "Sudah digunakan oleh {$bConf}";
                } else {
                    $bonusMsg = "Tersedia & Unik ({$bu})";
                }
            }
        }

        $ipOk = true;
        $ipMsg = 'Dynamic IP Pool (otomatis)';
        if ($ip !== '') {
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                $ipOk = false;
                $ipMsg = 'Format IP tidak valid';
            } else {
                $dupCust = $this->db->queryOne("SELECT full_name, customer_code FROM customers WHERE static_ip = :ip AND status != 'terminated' LIMIT 1", [':ip' => $ip]);
                $dupBook = $this->db->queryOne(
                    "SELECT booking_code, full_name FROM installation_bookings WHERE static_ip = :ip AND id != :bid AND status NOT IN ('activated','cancelled') LIMIT 1",
                    [':ip' => $ip, ':bid' => $bookingId]
                );
                if ($dupCust) {
                    $ipOk = false;
                    $ipMsg = "Dipakai oleh {$dupCust['full_name']} ({$dupCust['customer_code']})";
                } elseif ($dupBook) {
                    $ipOk = false;
                    $ipMsg = "Direservasi booking {$dupBook['booking_code']}";
                } else {
                    $ipMsg = "IP Static tersedia ({$ip})";
                }
            }
        }

        return [
            'username_available' => $userOk,
            'username_message' => $userMsg,
            'bonus_username_available' => $bonusOk,
            'bonus_username_message' => $bonusMsg,
            'static_ip_available' => $ipOk,
            'static_ip_message' => $ipMsg,
        ];
    }

    private function findUsernameConflict(string $username, ?int $excludeBookingId = null): ?string
    {
        $cust = $this->db->queryOne(
            'SELECT full_name, customer_code FROM customers WHERE LOWER(pppoe_username) = LOWER(:u) OR LOWER(bonus_hotspot_username) = LOWER(:u2) LIMIT 1',
            [':u' => $username, ':u2' => $username]
        );
        if ($cust) {
            return "pelanggan {$cust['full_name']} ({$cust['customer_code']})";
        }
        $vcr = $this->db->queryOne('SELECT code FROM vouchers WHERE LOWER(code) = LOWER(:u) LIMIT 1', [':u' => $username]);
        if ($vcr) {
            return "voucher hotspot {$vcr['code']}";
        }
        $book = $excludeBookingId
            ? $this->db->queryOne(
                "SELECT booking_code, full_name FROM installation_bookings WHERE (LOWER(pppoe_username) = LOWER(:u) OR LOWER(bonus_hotspot_username) = LOWER(:u2)) AND id != :bid AND status NOT IN ('activated','cancelled') LIMIT 1",
                [':u' => $username, ':u2' => $username, ':bid' => $excludeBookingId]
            )
            : $this->db->queryOne(
                "SELECT booking_code, full_name FROM installation_bookings WHERE (LOWER(pppoe_username) = LOWER(:u) OR LOWER(bonus_hotspot_username) = LOWER(:u2)) AND status NOT IN ('activated','cancelled') LIMIT 1",
                [':u' => $username, ':u2' => $username]
            );
        if ($book) {
            return "booking {$book['booking_code']} ({$book['full_name']})";
        }
        return null;
    }

    private function generateUniqueUsername(string $fullName, string $serviceType, ?int $excludeBookingId = null): string
    {
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $fullName));
        if ($slug === '') {
            $slug = 'user';
        }
        $slug = substr($slug, 0, 14);
        $prefix = match ($serviceType) {
            'hotspot' => 'hs_',
            'dedicated' => 'biz_',
            default => '',
        };
        for ($i = 0; $i < 20; $i++) {
            $cand = $prefix . $slug . rand(100, 999);
            if ($this->findUsernameConflict($cand, $excludeBookingId) === null) {
                return $cand;
            }
        }
        return $prefix . $slug . substr((string) time(), -4);
    }

    private function resolveOntSnPrefix(string $ontName): string
    {
        $u = strtoupper($ontName);
        if (str_contains($u, 'HUAWEI')) {
            return 'HWTC';
        }
        if (str_contains($u, 'FIBERHOME')) {
            return 'FHTT';
        }
        if (str_contains($u, 'TP-LINK') || str_contains($u, 'TPLINK')) {
            return 'TPLK';
        }
        if (str_contains($u, 'CDAT')) {
            return 'CDAT';
        }
        if (str_contains($u, 'NOKIA') || str_contains($u, 'ALCATEL')) {
            return 'ALCL';
        }
        return 'ZTEGC';
    }

    private function logStep(int $bookingId, ?string $fromStatus, string $toStatus, string $title, string $notes, string $actorName): void
    {
        $this->db->insert('installation_logs', [
            'booking_id' => $bookingId,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'action_title' => $title,
            'notes' => $notes,
            'actor_name' => $actorName,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
