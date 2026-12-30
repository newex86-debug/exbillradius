<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\GuideManifestBuilder;

class SystemGuideService
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function getGuidePayload(?int $popScope = null, bool $forceSync = false): array
    {
        $rootDir = dirname(__DIR__, 2);
        $manifest = GuideManifestBuilder::loadOrRefresh($rootDir, $forceSync);

        // Live system settings & billing cycle rules introspection
        $setRows = $this->db->query("SELECT setting_key, setting_value FROM settings WHERE setting_group IN ('company', 'cycle', 'billing')");
        $setMap = [];
        foreach ($setRows as $sr) {
            $setMap[(string) $sr['setting_key']] = (string) ($sr['setting_value'] ?? '');
        }
        $ispName = trim($setMap['isp_name'] ?? 'VizBill') ?: 'VizBill';
        $payMode = ($setMap['cycle_default_payment_mode'] ?? 'prepaid') === 'postpaid' ? 'Pascabayar' : 'Prabayar';
        $cycleType = (string) ($setMap['cycle_default_type'] ?? 'fixed_date');
        $cycleLabel = match ($cycleType) {
            'anniversary'  => 'Anniversary (Tanggal Pasang)',
            'rolling_30'   => 'Rolling 30 Hari',
            'end_of_month' => 'Akhir Bulan (EOM)',
            default        => 'Tanggal Tetap Bulanan',
        };
        $prorataOn = ($setMap['cycle_prorata_enabled'] ?? '1') === '1';
        $issueDay = max(1, min(28, (int) ($setMap['cycle_issue_day'] ?? 1)));
        $dueDay = max(1, min(31, (int) ($setMap['cycle_due_day'] ?? 12)));
        $isolirTime = (string) ($setMap['cycle_isolir_time'] ?? '23:59');
        $ppnRate = (float) ($setMap['ppn_rate'] ?? 11);

        // Live cash & bank accounts introspection
        $accounts = $this->db->query(
            'SELECT id, name, account_type, bank_name, account_number, is_default FROM cash_accounts WHERE is_active = 1 ORDER BY is_default DESC, id ASC'
        );
        $accSummaryList = [];
        foreach ($accounts as $ac) {
            $t = strtoupper((string) ($ac['account_type'] ?? 'cash'));
            $accSummaryList[] = [
                'name'       => (string) $ac['name'],
                'type'       => $t,
                'bank'       => (string) ($ac['bank_name'] ?? ''),
                'is_default' => !empty($ac['is_default']),
            ];
        }

        // Live counts
        $popJoin = $popScope ? ' AND pop_id = :pid' : '';
        $popArg = $popScope ? [':pid' => $popScope] : [];
        $resellerCnt = (int) (($this->db->queryOne("SELECT COUNT(*) c FROM resellers WHERE status = 'active'{$popJoin}", $popArg)['c'] ?? 0));
        $hotspotPkgCnt = (int) (($this->db->queryOne("SELECT COUNT(*) c FROM packages WHERE is_active = 1 AND price > 0 AND (category = 'hotspot' OR access_type = 'hotspot')")['c'] ?? 0));
        $custCnt = (int) (($this->db->queryOne("SELECT COUNT(*) c FROM customers WHERE status IN ('active', 'isolated'){$popJoin}", $popArg)['c'] ?? 0));

        // Route count introspection
        $routeCount = 0;
        foreach (glob($rootDir . '/app/Routes/*.php') ?: [] as $rf) {
            $src = (string) @file_get_contents($rf);
            if ($src !== '') {
                $routeCount += preg_match_all('/->(?:authRoute|publicRoute)\(/', $src) ?: 0;
            }
        }

        $recentMods = $manifest['recent_modules'] ?? [];
        $verTag = 'v' . ($manifest['app_version'] ?? '11.62');

        $sections = [
            [
                'id'            => 'flow-voucher-saldo',
                'module_key'    => 'voucher_saldo',
                'category'      => 'Voucher & Reseller',
                'icon'          => '💳',
                'title'         => 'Alur Keuangan Voucher & Saldo Mitra (Penagihan → Keuangan)',
                'updated_badge' => $recentMods['voucher_saldo'] ?? '',
                'summary'       => 'Menjelaskan aliran dana dari Pendaftaran Mitra, Isi Saldo (Tunai/Transfer/Portal/Kasbon), Order Batch Voucher, Penagihan Reseller, Pelunasan & Validasi hingga Buku Kas Global.',
                'steps' => [
                    [
                        'no'    => 1,
                        'title' => 'Isi Saldo Deposit (Tunai / Transfer / Pengajuan Portal)',
                        'actor' => 'Admin / Mitra Reseller',
                        'menu'  => 'Mitra & Biller → Riwayat Isi Saldo',
                        'desc'  => 'Admin input top-up Tunai/Transfer atau menyetujui pengajuan Top-Up Portal yang wajib melampirkan bukti transfer. Saldo mitra langsung bertambah dan kas masuk langsung tercatat di Buku Kas Global sebagai "Top-Up Reseller" (tidak perlu tunggu pemakaian voucher).',
                    ],
                    [
                        'no'    => 2,
                        'title' => 'Isi Saldo Kasbon (Tempo / Bayar Nanti)',
                        'actor' => 'Admin / Kasir',
                        'menu'  => 'Mitra & Biller → Riwayat Isi Saldo (+ Pakai Kasbon)',
                        'desc'  => 'Saldo dompet mitra langsung bertambah agar mitra bisa langsung bertransaksi, tetapi belum dihitung sebagai uang masuk di Buku Kas Global. Otomatis dibuatkan tagihan piutang (INV-...) bertipe topup_credit di menu Penagihan Reseller sesuai Tanggal Jatuh Tempo & PIC.',
                    ],
                    [
                        'no'    => 3,
                        'title' => 'Generate / Order Batch Voucher oleh Reseller',
                        'actor' => 'Admin / Reseller Portal',
                        'menu'  => 'Hotspot & Voucher → Data Voucher / Penjualan Voucher',
                        'desc'  => 'Tersedia 4 skema: (a) Potong Saldo Deposit: memotong balance mitra (non-kas di Buku Kas agar tidak dobel dengan Top-Up); (b) Tunai Kasir: uang diterima saat cetak dan langsung masuk Buku Kas Global; (c) Kasbon & (d) Konsinyasi: membuat status unpaid & otomatis masuk Penagihan Reseller.',
                    ],
                    [
                        'no'    => 4,
                        'title' => 'Penagihan Reseller (Input Setoran Penagih — Pending)',
                        'actor' => 'Penagih / PIC Lapangan',
                        'menu'  => 'Penagihan & Keuangan Mitra → Penagihan Reseller',
                        'desc'  => 'Penagih menginput pembayaran penuh atau bayar sebagian (cicilan) untuk tagihan Kasbon, Konsinyasi, maupun Isi Saldo Kasbon. Status masuk antrean "Menunggu Validasi" di Pelunasan Reseller (belum mengubah Buku Kas Global).',
                    ],
                    [
                        'no'    => 5,
                        'title' => 'Validasi Setoran → Pelunasan Tagihan & Masuk Buku Kas Global',
                        'actor' => 'Admin / Keuangan',
                        'menu'  => 'Penagihan & Keuangan Mitra → Pelunasan & Validasi',
                        'desc'  => 'Saat Admin klik "Validasi", status setoran berubah menjadi Tervalidasi, paid_amount tagihan bertambah (partial/paid), batch voucher kasbon/konsinyasi lunas menjadi kasbon_status = paid, mutasi ledger tercatat, dan (selain metode Potong Saldo Deposit) dana otomatis masuk Buku Kas Global sebagai "Pelunasan Reseller".',
                    ],
                ],
                'mapping_rules' => [
                    ['skema' => 'Top-Up Deposit (Cash / Transfer)', 'saldo_mitra' => '+ Bertambah saat Top-Up', 'penagihan' => 'Tidak ada tagihan', 'keuangan_kas' => 'Langsung masuk Buku Kas Global (Top-Up Reseller)'],
                    ['skema' => 'Isi Saldo Kasbon (Tempo)', 'saldo_mitra' => '+ Bertambah saat dibuat', 'penagihan' => 'Masuk Penagihan Reseller (topup_credit)', 'keuangan_kas' => 'Masuk Buku Kas Global SETELAH Validasi di Pelunasan Reseller'],
                    ['skema' => 'Order Voucher: Potong Saldo', 'saldo_mitra' => '- Dipotong sebesar Modal Net ISP', 'penagihan' => 'Tidak ada tagihan', 'keuangan_kas' => 'Tidak masuk lagi (sudah dihitung saat Top-Up) — anti double counting'],
                    ['skema' => 'Order Voucher: Tunai Kasir', 'saldo_mitra' => 'Tidak berubah', 'penagihan' => 'Lunas langsung', 'keuangan_kas' => 'Langsung masuk Buku Kas Global (Voucher Reseller Tunai)'],
                    ['skema' => 'Order Voucher: Kasbon / Konsinyasi', 'saldo_mitra' => 'Tidak berubah', 'penagihan' => 'Masuk Penagihan Reseller (INV-...)', 'keuangan_kas' => 'Masuk Buku Kas Global SETELAH Validasi (kecuali bayar via Saldo Deposit)'],
                ],
                'audit_notes' => [
                    'Keuangan Voucher kini mengecualikan Potong Saldo Deposit dari Kas Masuk Terkonfirmasi dan menggantikannya dengan Top-Up Saldo nyata + Pelunasan Reseller (termasuk topup_credit) + Arsip Perpanjang Voucher (ARC-), sehingga angka kas sinkron 100% dengan Buku Kas Global.',
                    'Pembelian voucher via Portal Reseller (purchaseVoucherBatch) selalu mengunci reseller_pay_method = saldo dan sale_channel = reseller_saldo.',
                ],
            ],
            [
                'id'            => 'flow-office-voucher',
                'module_key'    => 'office_voucher',
                'category'      => 'Kas Kantor',
                'icon'          => '🏢',
                'title'         => 'Alur Penjualan Voucher dari Kantor & System ke Keuangan',
                'updated_badge' => $recentMods['office_voucher'] ?? '',
                'summary'       => 'Alur kasir kantor (tunai, transfer, QRIS, kasbon internal), portal beli mandiri hotspot, stok fisik terpakai di RADIUS, hingga arsip siklus saat perpanjang.',
                'steps' => [
                    [
                        'no'    => 1,
                        'title' => 'POS Penjualan Kantor (Generate Baru atau Ambil Stok Siap Jual)',
                        'actor' => 'Kasir / Admin Kantor',
                        'menu'  => 'Hotspot & Voucher → Penjualan Voucher (+ Jual Voucher Kantor / System)',
                        'desc'  => 'Pilih Generate Baru atau Ambil Stok Kantor (unused). Untuk pembayaran lunas langsung (kantor_cash, kantor_transfer, kantor_qris, system_portal), dana otomatis terhitung di Buku Kas Global walaupun voucher belum login (activateNow = false) maupun sudah aktif.',
                    ],
                    [
                        'no'    => 2,
                        'title' => 'Voucher Stok Fisik / Portal Beli Mandiri (/hotspot/beli)',
                        'actor' => 'Pembeli Hotspot',
                        'menu'  => 'Data Voucher (Generate Umum) / Portal Beli Mandiri',
                        'desc'  => 'Voucher stok kantor biasa baru dianggap terjual dan masuk Buku Kas Global setelah statusnya menjadi active / used / expired sesuai tanggal pemakaian (used_at). Pembelian Portal Mandiri otomatis berstatus active & masuk kanal System / Portal.',
                    ],
                    [
                        'no'    => 3,
                        'title' => 'Kasbon Internal Kantor → Konfirmasi Lunas',
                        'actor' => 'Kasir Kantor',
                        'menu'  => 'Penjualan Voucher → Tombol ✅ Lunas',
                        'desc'  => 'Voucher dengan channel kasbon_kantor (is_kasbon = 1, unpaid) belum masuk kas selama belum dibayar. Saat klik "✅ Lunas", sistem mengisi kasbon_status = paid dan kasbon_paid_at dengan tetap mempertahankan flag is_kasbon = 1 agar tanggal masuk kas tercatat akurat pada tanggal pelunasan (bukan tanggal cetak).',
                    ],
                    [
                        'no'    => 4,
                        'title' => 'Perpanjang Voucher (Timer Reset 0) & Arsip Kas',
                        'actor' => 'Admin / Reseller',
                        'menu'  => 'Monitor Sesi / Data Voucher → Tombol Perpanjang',
                        'desc'  => 'Sebelum baris voucher di-reset ke siklus & harga baru (RNW-...), siklus lama yang bernilai kas otomatis diarsipkan sebagai transaksi ARC-... di cashbook_entries. Baik Buku Kas Global maupun Keuangan Voucher tetap menghitung omzet historis siklus lama tersebut.',
                    ],
                ],
                'mapping_rules' => [
                    ['skema' => 'kantor_cash (Kasir Tunai)', 'saldo_mitra' => '-', 'penagihan' => 'Lunas', 'keuangan_kas' => 'Masuk Akun Kas Tunai (Buku Kas Global & Keuangan Voucher)'],
                    ['skema' => 'kantor_transfer (Transfer Bank)', 'saldo_mitra' => '-', 'penagihan' => 'Lunas', 'keuangan_kas' => 'Masuk Akun Bank Default'],
                    ['skema' => 'kantor_qris / system_portal', 'saldo_mitra' => '-', 'penagihan' => 'Lunas', 'keuangan_kas' => 'Masuk Akun Payment Gateway / Bank'],
                    ['skema' => 'kasbon_kantor (Bayar Nanti)', 'saldo_mitra' => '-', 'penagihan' => 'Pending sampai klik ✅ Lunas', 'keuangan_kas' => 'Masuk Buku Kas pada tanggal pelunasan (kasbon_paid_at)'],
                    ['skema' => 'Stok Fisik Kantor (unused)', 'saldo_mitra' => '-', 'penagihan' => 'Belum terjual', 'keuangan_kas' => 'Masuk Buku Kas saat voucher dipakai login (active/used/expired)'],
                ],
                'audit_notes' => [
                    'Retur penjualan kasir (tombol ↩ di Penjualan Voucher) hanya diizinkan sebelum voucher dipakai login di radacct dan otomatis mengembalikan voucher ke stok unused.',
                ],
            ],
            [
                'id'            => 'flow-customer-billing',
                'module_key'    => 'customer_billing',
                'category'      => 'Tagihan Pelanggan',
                'icon'          => '📄',
                'title'         => "Alur Tagihan Pelanggan ISP ({$payMode} • {$cycleLabel})",
                'updated_badge' => $recentMods['customer_billing'] ?? '',
                'summary'       => "Konfigurasi aktif saat ini: Skema {$payMode}, Siklus {$cycleLabel}, Terbit tgl {$issueDay}, Jatuh Tempo tgl {$dueDay}, Isolir jam {$isolirTime} WIB, PPN {$ppnRate}%, Prorata " . ($prorataOn ? 'AKTIF' : 'NONAKTIF') . '.',
                'steps' => [
                    [
                        'no'    => 1,
                        'title' => 'Booking → Instalasi → Aktivasi & Biaya PSB',
                        'actor' => 'Sales / Teknisi / NOC',
                        'menu'  => 'Booking & Instalasi',
                        'desc'  => 'Pelanggan dipilih ODP & Port via Radar Tikor, SN ONT dicatat saat aktivasi. Pada skema Prabayar dengan Invoice Serentak + Prorata aktif, invoice pertama memotong prorata hari berjalan + biaya pasang baru (jika aktif) sesuai aturan.',
                    ],
                    [
                        'no'    => 2,
                        'title' => 'Generate Invoice Bulanan & Auto-Isolir',
                        'actor' => 'Sistem Otomatis / Admin',
                        'menu'  => 'Tagihan & Invoice / Pengaturan Invoice',
                        'desc'  => "Invoice terbit otomatis (tgl {$issueDay} atau anniversary). Jika melewati jatuh tempo tanpa Janji Bayar / Shield aktif, Auto-Isolir memutus PPPoE via MikroTik/FreeRADIUS pada jam {$isolirTime} WIB.",
                    ],
                    [
                        'no'    => 3,
                        'title' => 'Terima Setoran / Bayar Sebagian / Diskon / Client Area',
                        'actor' => 'Penagih / Pelanggan',
                        'menu'  => 'Terima Setoran / Portal Pelanggan',
                        'desc'  => 'Penagih menginput pelunasan penuh, bayar sebagian (pilih Internet Nyala / Mati + diskon bila perlu), atau pelanggan unggah bukti transfer di Portal. Data berstatus pending di tabel payments dan terproteksi agar tidak bisa dilunasi ganda.',
                    ],
                    [
                        'no'    => 4,
                        'title' => 'Validasi Setoran / Revisi / Rollback → Buku Kas Global',
                        'actor' => 'Admin Keuangan',
                        'menu'  => 'Validasi Setoran & Revisi Kesalahan',
                        'desc'  => 'Saat divalidasi, invoice terupdate lunas/partial, Auto-Unisolir berjalan otomatis jika memenuhi syarat, dan pembayaran non-Saldo-Deposit langsung masuk ke Buku Kas Global sebagai "Tagihan Pelanggan". Salah klik nama pelanggan dapat dikoreksi via menu Revisi / Rollback.',
                    ],
                ],
                'mapping_rules' => [
                    ['skema' => 'Bayar Penagih / Transfer (Pending)', 'saldo_mitra' => '-', 'penagihan' => 'Masuk Validasi Setoran (pending)', 'keuangan_kas' => 'Masuk KPI Dana Menunggu Validasi (belum masuk kas)'],
                    ['skema' => 'Validasi Setoran / Payment Gateway QRIS-VA', 'saldo_mitra' => '-', 'penagihan' => 'Invoice lunas/partial + Auto-Unisolir', 'keuangan_kas' => 'Masuk Buku Kas Global pada Rekening Kas/Bank/Gateway terpilih'],
                    ['skema' => 'Auto-Deduct Saldo Deposit Pelanggan', 'saldo_mitra' => '- Saldo pelanggan berkurang', 'penagihan' => 'Invoice langsung lunas', 'keuangan_kas' => 'Tidak dobel di Buku Kas (uang sudah masuk saat Top-Up Saldo Pelanggan)'],
                ],
                'audit_notes' => [
                    'Semua pembayaran pelanggan di Buku Kas Global menggunakan COALESCE(validated_at, paid_at) untuk menjaga periode pencatatan kas tetap akurat saat divalidasi.',
                ],
            ],
            [
                'id'            => 'flow-biller-ppob',
                'module_key'    => 'biller_ppob',
                'category'      => 'Biller PPOB',
                'icon'          => '🧾',
                'title'         => 'Alur Loket Biller PPOB & Komisi Reseller + Biller',
                'updated_badge' => $recentMods['biller_ppob'] ?? '',
                'summary'       => 'Mitra bertipe Loket Biller atau Reseller+Biller (termasuk Master Biller) dapat menerima pembayaran tagihan internet pelanggan secara instan menggunakan saldo dompet mitra.',
                'steps' => [
                    [
                        'no'    => 1,
                        'title' => 'Pendaftaran Mitra & Penetapan Tarif Fee Biller',
                        'actor' => 'Admin',
                        'menu'  => 'Mitra & Biller → Pendaftaran Mitra & Master Biller',
                        'desc'  => 'Mitra didaftarkan dengan tipe Loket Biller / Reseller+Biller (atau Master Biller yang menaungi sub-mitra). Fee Biller bisa diset Flat (Rp) atau Persentase (%) per paket maupun default.',
                    ],
                    [
                        'no'    => 2,
                        'title' => 'Pembayaran Tagihan Pelanggan via POS Loket Biller',
                        'actor' => 'Mitra Biller / Admin POS',
                        'menu'  => 'Mitra & Biller → Master Biller (POS Loket Bayar Tagihan)',
                        'desc'  => 'Saldo mitra dipotong Net Debit = (Tagihan - Fee Biller). Invoice pelanggan langsung lunas, pelanggan otomatis di-Unisolir jika sedang terisolir, dan terbit resi MTX/...',
                    ],
                    [
                        'no'    => 3,
                        'title' => 'Dampak ke Keuangan & Kas',
                        'actor' => 'Sistem Otomatis',
                        'menu'  => 'Keuangan & Buku Kas Global',
                        'desc'  => 'Karena saldo dompet Biller sudah masuk ke Buku Kas saat Top-Up Reseller, pembayaran pelanggan via Biller tercatat di payments dengan metode Saldo Mitra / Loket agar tidak menggandakan arus kas masuk (hanya mengurangi saldo Biller & mencatat histori komisi).',
                    ],
                ],
                'mapping_rules' => [],
                'audit_notes' => [
                    'Pastikan Biller melakukan Top-Up Deposit sebelum membuka transaksi POS agar daya beli mencukupi.',
                ],
            ],
            [
                'id'            => 'flow-cashbook-sync',
                'module_key'    => 'cashbook_audit',
                'category'      => 'Audit & Sinkron',
                'icon'          => '🏦',
                'title'         => 'Pemetaan Akun Kas/Bank & Aturan Anti Double-Counting',
                'updated_badge' => $recentMods['cashbook_audit'] ?? '',
                'summary'       => 'Daftar rekening aktif di perusahaan beserta aturan resmi pencocokan angka antara Buku Kas Global, Keuangan Voucher, Penjualan Voucher, dan Penagihan Reseller.',
                'steps' => [
                    [
                        'no'    => 1,
                        'title' => 'Pemetaan Metode Pembayaran → Rekening Kas/Bank Aktif',
                        'actor' => 'Otomatis oleh GlobalCashbookService',
                        'menu'  => 'Keuangan & Buku Kas Global',
                        'desc'  => 'Pembayaran QRIS / VA / Gateway dipetakan ke rekening bertipe GATEWAY (atau Bank jika tidak ada); kata kunci Transfer / Bank / BCA / Mandiri / BRI / BNI dipetakan ke rekening BANK; Cash / Tunai dipetakan ke rekening CASH.',
                    ],
                    [
                        'no'    => 2,
                        'title' => 'Rekonsiliasi Keuangan Voucher vs Buku Kas Global',
                        'actor' => 'Admin Audit',
                        'menu'  => 'Keuangan Voucher ↔ Buku Kas Global',
                        'desc'  => 'Rumus tetap berlaku setiap saat: Kas Masuk Terkonfirmasi di Keuangan Voucher = Top-Up Reseller + Pelunasan Reseller (tunai/transfer/QRIS) + Penjualan Voucher Kantor/Retail (non-saldo) + Arsip Siklus Perpanjang Voucher (ARC-).',
                    ],
                ],
                'mapping_rules' => array_map(static fn (array $a): array => [
                    'skema'        => ($a['is_default'] ? '★ ' : '') . $a['name'],
                    'saldo_mitra'  => 'Tipe: ' . $a['type'],
                    'penagihan'    => $a['bank'] !== '' ? $a['bank'] : 'Kas Internal / Otomatis',
                    'keuangan_kas' => $a['type'] === 'CASH'
                        ? 'Menerima Kas Tunai, Voucher Retail/Tunai & Koreksi Cash'
                        : ($a['type'] === 'GATEWAY' ? 'Menerima QRIS, Payment Gateway & Portal' : 'Menerima Transfer Bank, Top-Up Bank & Setoran Transfer'),
                ], $accSummaryList),
                'audit_notes' => [
                    'Kategori Pemasukan Manual aktif: ' . implode(', ', GlobalCashbookService::MANUAL_IN_CATEGORIES) . '.',
                    'Kategori Biaya Voucher aktif: ' . implode(', ', VoucherFinanceService::EXPENSE_CATEGORIES) . '.',
                ],
            ],
        ];

        return [
            'meta' => [
                'isp_name'       => $ispName,
                'app_version'    => $manifest['app_version'] ?? '11.62',
                'schema_version' => $manifest['schema_version'] ?? '',
                'generated_at'   => $manifest['generated_at'] ?? date('Y-m-d H:i:s'),
                'fingerprint'    => $manifest['fingerprint'] ?? '',
                'latest_mtime'   => $manifest['latest_mtime'] ?? '',
                'service_count'  => (int) ($manifest['service_count'] ?? 0),
                'view_count'     => (int) ($manifest['view_count'] ?? 0),
                'route_count'    => $routeCount,
            ],
            'live_config' => [
                'payment_mode'      => $payMode,
                'cycle_label'       => $cycleLabel,
                'prorata_enabled'   => $prorataOn,
                'issue_day'         => $issueDay,
                'due_day'           => $dueDay,
                'isolir_time'       => $isolirTime,
                'ppn_rate'          => $ppnRate,
                'accounts'          => $accSummaryList,
                'active_resellers'  => $resellerCnt,
                'active_customers'  => $custCnt,
                'hotspot_packages'  => $hotspotPkgCnt,
            ],
            'sections' => $sections,
            'changelog' => $manifest['commits'] ?? [],
        ];
    }
}
