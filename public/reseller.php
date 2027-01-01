<?php
/**
 * VizBill — Portal Mandiri Mitra Reseller Voucher & Loket Biller (Smart POS)
 */
require_once file_exists(__DIR__ . '/app/Core/Bootstrap.php')
    ? __DIR__ . '/app/Core/Bootstrap.php'
    : __DIR__ . '/../app/Core/Bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Response;
use App\Services\BandwidthHelper;
use App\Services\BillingService;
use App\Services\BrandingService;
use App\Services\NotificationService;
use App\Services\PaymentGatewayService;
use App\Services\ResellerService;

$db = Database::getInstance();
$auth = new Auth($db);
$notifier = new NotificationService($db);
$billing = new BillingService($db, $notifier, $auth);
$resellerSvc = new ResellerService($db, $auth, $billing);
$pg = new PaymentGatewayService($db, $billing, $auth, $resellerSvc);
$brand = (new BrandingService($db))->getConfig();
$settings = $notifier->getSettings();

// Built-in JSON AJAX API for Mitra POS Portal
$ajax = trim((string) ($_GET['ajax'] ?? ''));
if ($ajax !== '') {
    try {
        if ($ajax === 'login') {
            $in = Response::input();
            $agent = $resellerSvc->authenticateReseller((string) ($in['identifier'] ?? ''), (string) ($in['pin'] ?? ''));
            if (!$agent) {
                Response::error('Kode Mitra / No HP atau PIN salah, atau akun sedang nonaktif.', 401);
            }
            $_SESSION['reseller_id'] = (int) $agent['id'];
            Response::ok($agent, "Selamat datang kembali, {$agent['name']}!");
        }
        if ($ajax === 'logout') {
            unset($_SESSION['reseller_id']);
            Response::ok(null, 'Berhasil keluar dari Portal Mitra.');
        }

        $rid = (int) ($_SESSION['reseller_id'] ?? 0);
        $agent = $rid > 0 ? $resellerSvc->getAgentById($rid) : null;
        if (!$agent || $agent['status'] !== 'active') {
            unset($_SESSION['reseller_id']);
            Response::error('Sesi Mitra berakhir. Silakan login kembali.', 401);
        }
        $actor = ['id' => 0, 'full_name' => "{$agent['owner_name']} ({$agent['code']})"];

        switch ($ajax) {
            case 'state':
                $hsPkgs = $db->query("SELECT * FROM packages WHERE is_active = 1 AND category = 'hotspot' AND COALESCE(is_unlimited_free, 0) = 0 AND COALESCE(is_free_customer_profile, 0) = 0 AND price > 0 ORDER BY price ASC");
                if (empty($hsPkgs)) {
                    $hsPkgs = $db->query('SELECT * FROM packages WHERE is_active = 1 ORDER BY price ASC LIMIT 12');
                }
                if (!empty($agent['allowed_package_ids']) && is_array($agent['allowed_package_ids'])) {
                    $allowedSet = array_flip(array_map('intval', $agent['allowed_package_ids']));
                    $hsPkgs = array_values(array_filter($hsPkgs, static fn (array $p): bool => isset($allowedSet[(int) $p['id']])));
                }
                $hsPkgs = array_map(static function (array $p): array {
                    $valNum = max(1, (int) ($p['validity_days'] ?? 1));
                    $defaultSec = (($p['validity_unit'] ?? 'days') === 'hours') ? ($valNum * 3600) : ($valNum * 86400);
                    $p['dur_seconds'] = !empty($p['session_duration'])
                        ? (BandwidthHelper::parseMikrotikDurationToSeconds((string) $p['session_duration']) ?: $defaultSec)
                        : $defaultSec;
                    return $p;
                }, $hsPkgs);
                $ledger = $resellerSvc->getLedger(null, ['reseller_id' => $rid, 'limit' => 100]);
                $topups = $db->query('SELECT * FROM reseller_topup_requests WHERE reseller_id = :id ORDER BY id DESC LIMIT 20', [':id' => $rid]);
                $pgTopups = $db->query('SELECT * FROM payment_gateway_transactions WHERE reseller_id = :id ORDER BY id DESC LIMIT 15', [':id' => $rid]);
                $pgSt = $pg->getSettings();
                $stats = $resellerSvc->getAgentStats($rid);
                $myVouchers = in_array($agent['agent_type'], ['both', 'voucher'], true)
                    ? $resellerSvc->getAgentVouchers($rid, ['batch' => $_GET['vbatch'] ?? 'all', 'status' => $_GET['vstatus'] ?? 'all', 'q' => $_GET['vq'] ?? ''])
                    : ['items' => [], 'batches' => [], 'summary' => ['unused' => 0, 'active' => 0, 'used' => 0, 'stock_value' => 0]];
                $hasCompletedTopup = (bool) $db->queryOne(
                    "SELECT id FROM reseller_transactions WHERE reseller_id = :id AND tx_type = 'topup' AND status = 'completed' LIMIT 1",
                    [':id' => $rid]
                );
                Response::ok([
                    'agent' => $agent,
                    'stats' => $stats,
                    'has_completed_topup' => $hasCompletedTopup,
                    'packages' => $hsPkgs,
                    'ledger' => $ledger,
                    'topups' => $topups,
                    'pg_topups' => $pgTopups,
                    'pg_channels' => $pg->listChannels(true),
                    'pg_provider' => strtolower((string) ($pgSt['pg_active_provider'] ?? 'tripay')),
                    'pg_mode' => strtolower((string) ($pgSt['pg_mode'] ?? 'sandbox')),
                    'my_vouchers' => $myVouchers,
                    'isp_name' => (string) ($brand['isp_name'] ?? 'VizBill'),
                    'banks' => array_values(array_filter([
                        trim((string) ($settings['bank_primary'] ?? '')),
                        trim((string) ($settings['bank_secondary'] ?? '')),
                    ])),
                ]);

            case 'search_bills':
                if (!in_array($agent['agent_type'], ['both', 'biller'], true)) {
                    Response::error('Akun Anda tidak memiliki akses Loket Biller.', 403);
                }
                $q = trim((string) ($_GET['q'] ?? ''));
                Response::ok($resellerSvc->searchPayableInvoices($q, null, true));

            case 'pay_bill':
                $in = Response::input();
                $invId = (int) ($in['invoice_id'] ?? 0);
                $payAmt = (isset($in['pay_amount']) && $in['pay_amount'] !== '') ? (float) $in['pay_amount'] : null;
                $notes = trim((string) ($in['notes'] ?? ''));
                $res = $resellerSvc->collectBillPayment($rid, $invId, $payAmt, $notes, $actor);
                Response::ok($res, "Tagihan {$res['invoice_no']} berhasil dibayar! Fee Anda: Rp " . number_format($res['fee_earned'], 0, ',', '.'));

            case 'buy_voucher':
                $in = Response::input();
                // Security: allowOverride = false enforces authoritative DB price, discount %, duration & shared users
                $res = $resellerSvc->purchaseVoucherBatch($rid, $in, $actor, false);
                Response::ok($res, "{$res['count']} voucher siap cetak (Batch {$res['batch_code']})! Profit Anda: Rp " . number_format($res['commission_earned'], 0, ',', '.'));

            case 'my_vouchers':
                if (!in_array($agent['agent_type'], ['both', 'voucher'], true)) {
                    Response::error('Akun Anda tidak memiliki akses stok voucher.', 403);
                }
                $res = $resellerSvc->getAgentVouchers($rid, [
                    'batch' => $_GET['batch'] ?? 'all',
                    'status' => $_GET['status'] ?? 'all',
                    'q' => $_GET['q'] ?? '',
                ]);
                Response::ok($res);

            case 'mark_voucher_sold':
                $in = Response::input();
                $res = $resellerSvc->markOwnVoucherSold($rid, (int) ($in['id'] ?? 0));
                Response::ok($res, "Voucher {$res['code']} ditandai terjual & aktif!");

            case 'request_topup':
                $isMultipart = !empty($_FILES['proof']);
                $in = $isMultipart ? $_POST : Response::input();
                $res = $resellerSvc->createTopupRequest(
                    $rid,
                    (float) ($in['amount'] ?? 0),
                    (string) ($in['bank_channel'] ?? ''),
                    (string) ($in['sender_name'] ?? $agent['owner_name']),
                    (string) ($in['transfer_note'] ?? ''),
                    $isMultipart ? $_FILES['proof'] : null,
                    (string) ($in['proof_data_url'] ?? '')
                );
                Response::ok($res, "Pengajuan Top-up {$res['request_no']} beserta bukti transfer terkirim! Menunggu verifikasi Admin Finance.");

            case 'create_pg_topup':
                $in = Response::input();
                $tx = $pg->createResellerTopupTransaction(
                    $rid,
                    (float) ($in['amount'] ?? 0),
                    (string) ($in['channel_code'] ?? 'QRIS')
                );
                Response::ok($tx, "Kode pembayaran {$tx['channel_name']} berhasil dibuat ({$tx['reference']})! Silakan selesaikan pembayaran agar saldo otomatis masuk.");

            case 'sim_pg_topup':
                $in = Response::input();
                $ref = trim((string) ($in['reference'] ?? ''));
                $pgSt = $pg->getSettings();
                if (strtolower((string) ($pgSt['pg_mode'] ?? 'sandbox')) === 'production') {
                    Response::error('Simulasi bayar dinonaktifkan pada mode Production.', 403);
                }
                $txRow = $db->queryOne('SELECT * FROM payment_gateway_transactions WHERE reference = :r AND reseller_id = :rid', [':r' => $ref, ':rid' => $rid]);
                if (!$txRow) {
                    Response::error('Transaksi top-up tidak ditemukan untuk akun Anda.', 404);
                }
                $wRes = $pg->processWebhook((string) $txRow['provider'], ['reference' => $ref, 'status' => 'PAID'], [], true);
                if (!$wRes['ok']) {
                    Response::error($wRes['message'] ?? 'Gagal memproses simulasi.', 422);
                }
                Response::ok($wRes['data'] ?? null, $wRes['message'] ?? 'Top-up berhasil diselesaikan!');

            case 'change_pin':
                $in = Response::input();
                $resellerSvc->changePin($rid, (string) ($in['old_pin'] ?? ''), (string) ($in['new_pin'] ?? ''));
                Response::ok(null, 'PIN keamanan Portal Mitra berhasil diperbarui!');

            default:
                Response::error('Aksi tidak dikenali.', 404);
        }
    } catch (\Throwable $e) {
        Response::error($e->getMessage(), 422);
    }
}

$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$ispName = $brand['isp_name'] ?? 'VizBill';
$defaultTheme = 'light';
$isLoggedIn = !empty($_SESSION['reseller_id']);
?>
<!DOCTYPE html>
<html lang="id" data-theme="light">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Portal Mitra Reseller &amp; Biller — <?= $h($ispName) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/css/nexabill.css?v=10.30">
  <style>
    body { min-height: 100vh; background: var(--bg-app); color: var(--text-primary); margin: 0; }
    .pos-shell { max-width: 1240px; margin: 0 auto; padding: 16px 16px 48px; }
    .pos-topbar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; padding: 12px 18px; border-radius: 16px; background: var(--bg-card); border: 1px solid var(--border); margin-bottom: 14px; box-shadow: var(--shadow-card); }
    .pos-login-wrap { min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; }
    .pos-login-card { width: 100%; max-width: 440px; padding: 28px; border-radius: 20px; background: var(--bg-card); border: 1px solid var(--border); box-shadow: 0 24px 64px rgba(0,0,0,0.45); }
    .pos-tabs { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 16px; }
    .bill-item { cursor: pointer; padding: 10px 12px; border-radius: 11px; border: 1px solid var(--border); background: rgba(255,255,255,0.02); transition: all 0.15s; }
    .bill-item:hover, .bill-item.active { border-color: var(--accent); background: rgba(56,189,248,0.1); }
    .pos-toast { position: fixed; bottom: 20px; right: 20px; z-index: 9999; display: flex; flex-direction: column; gap: 8px; }
    .pos-toast-item { padding: 11px 16px; border-radius: 12px; font-size: 13px; font-weight: 600; box-shadow: 0 12px 30px rgba(0,0,0,0.35); border: 1px solid var(--border); background: var(--bg-card); color: var(--text-primary); max-width: 390px; }
    .pos-modal-bg { position: fixed; inset: 0; background: rgba(2,6,23,0.72); backdrop-filter: blur(6px); z-index: 9990; display: flex; align-items: center; justify-content: center; padding: 16px; }
    .pos-modal-card { width: 100%; max-width: 440px; background: var(--bg-card); border: 1px solid var(--border-strong); border-radius: 18px; padding: 22px; box-shadow: 0 24px 60px rgba(0,0,0,0.5); }
    .theme-pill { display: flex; align-items: center; gap: 8px; padding: 8px 10px; border-radius: 10px; border: 1px solid var(--border); background: rgba(255,255,255,0.02); cursor: pointer; font-size: 12px; font-weight: 700; color: var(--text-primary); }
    .theme-pill:hover, .theme-pill.active { border-color: var(--accent); background: rgba(56,189,248,0.12); }
    @media (max-width: 820px) { .grid-2, .grid-4 { grid-template-columns: 1fr !important; } }
  </style>
</head>
<body>
  <div id="posToast" class="pos-toast"></div>
  <div id="posModalRoot"></div>

  <!-- LOGIN VIEW -->
  <div id="loginView" class="pos-login-wrap" style="display:<?= $isLoggedIn ? 'none' : 'flex' ?>;">
    <div class="pos-login-card">
      <div class="brand-mark" style="margin-bottom:20px;">
        <?= \App\Services\BrandingService::renderAppBrandHtml($brand, 'auth') ?>
      </div>
      <div style="display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border-radius:99px;background:rgba(56,189,248,0.12);color:var(--accent);font-size:11px;font-weight:800;margin-bottom:10px;">
        🏪 PORTAL MITRA RESELLER &amp; LOKET BILLER
      </div>
      <h2 style="margin:0 0 6px;font-size:20px;font-weight:800;">Masuk ke Aplikasi Kasir Mitra</h2>
      <p class="text-muted" style="margin:0 0 18px;font-size:13px;">Jual voucher WiFi hotspot &amp; terima pembayaran tagihan internet pelanggan secara instan.</p>

      <form id="posLoginForm">
        <div class="form-group">
          <label class="form-label">Email, Kode Mitra, atau No. HP</label>
          <input class="input mono" id="posIdInput" name="identifier" placeholder="reseller@contoh.com / AGN-JKT-001" required autocomplete="username">
        </div>
        <div class="form-group">
          <label class="form-label">Password / PIN Login Portal</label>
          <input class="input mono" id="posPinInput" type="password" name="pin" placeholder="••••••" required autocomplete="current-password">
        </div>
        <div id="posLoginErr" style="color:var(--rose);font-size:12.5px;margin-bottom:10px;display:none;"></div>
        <button type="submit" class="btn btn-primary" style="width:100%;height:42px;font-weight:800;font-size:14px;">Masuk ke Portal Mitra →</button>
      </form>

      <div style="margin-top:16px;padding:12px;border-radius:12px;background:rgba(255,255,255,0.03);border:1px dashed var(--border);font-size:12px;">
        <div style="font-weight:700;margin-bottom:6px;color:var(--gold);">⚡ Akun Demo Siap Uji:</div>
        <div class="mono text-muted" style="font-size:11.5px;margin-bottom:8px;">
          • <b>AGN-JKT-001</b> (Warung Kopi Barokah — Voucher &amp; Biller)<br>
          • <b>AGN-JKT-002</b> (Konter Jaya Cell — Platinum)<br>
          • PIN Demo: <b>123456</b>
        </div>
        <button type="button" class="btn btn-ghost btn-sm" style="width:100%;" onclick="fillDemoLogin()">Isi Otomatis Akun Demo (AGN-JKT-001)</button>
      </div>

      <div style="margin-top:14px;text-align:center;">
        <a href="index.php" class="text-muted" style="font-size:12px;text-decoration:none;">← Kembali ke Admin Command Center</a>
      </div>
    </div>
  </div>

  <!-- POS DASHBOARD VIEW -->
  <div id="posView" class="pos-shell" style="display:<?= $isLoggedIn ? 'block' : 'none' ?>;">
    <header class="pos-topbar">
      <div style="display:flex;align-items:center;gap:14px;">
        <div class="brand-mark" style="margin:0;">
          <?= \App\Services\BrandingService::renderAppBrandHtml($brand, 'sidebar') ?>
        </div>
        <div style="border-left:1px solid var(--border);padding-left:14px;">
          <div id="agName" style="font-weight:800;font-size:15px;">Memuat Mitra...</div>
          <div id="agMeta" class="text-muted" style="font-size:11.5px;">-</div>
        </div>
      </div>
      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
        <button class="btn btn-ghost btn-sm" onclick="refreshPortal()" title="Muat ulang saldo &amp; data terbaru">🔄 Refresh</button>
        <button class="btn btn-ghost btn-sm" onclick="openChangePinModal()" title="Ubah PIN login Anda">🔐 PIN</button>
        <button class="btn btn-ghost btn-sm" onclick="openThemeModal()" title="Pilih dari 8 tema tampilan">🎨 Tema</button>
        <button class="btn btn-danger btn-sm" onclick="posLogout()">Keluar</button>
      </div>
    </header>

    <!-- 4 Compact Horizontal KPI Cards -->
    <div class="grid-4">
      <div class="kpi-card">
        <div class="kpi-label">Saldo Deposit Anda</div>
        <div id="kBalance" class="kpi-value" style="color:var(--emerald);margin-top:4px;">Rp 0</div>
        <div id="kCredit" class="text-muted" style="font-size:11.5px;margin-top:3px;">Limit Kasbon: Rp 0</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Total Daya Beli Aktif</div>
        <div id="kAvail" class="kpi-value" style="color:var(--accent);margin-top:4px;">Rp 0</div>
        <div id="kToday" class="text-muted" style="font-size:11.5px;margin-top:3px;">Omzet hari ini: Rp 0</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Akumulasi Profit / Komisi</div>
        <div id="kComm" class="kpi-value" style="color:var(--gold);margin-top:4px;">Rp 0</div>
        <div id="kRates" class="text-muted" style="font-size:11.5px;margin-top:3px;">-</div>
      </div>
      <div class="kpi-card" style="cursor:pointer;" onclick="switchPosTab('topup')">
        <div class="kpi-label">Top-up Deposit Cepat</div>
        <div style="font-size:15px;font-weight:800;color:var(--purple);margin-top:7px;">+ Ajukan Top-up Saldo →</div>
        <div id="kPending" class="text-muted" style="font-size:11.5px;margin-top:4px;">Transfer &amp; konfirmasi instan</div>
      </div>
    </div>

    <!-- Main POS Card -->
    <div class="card">
      <div id="posTabsBar" class="pos-tabs"></div>
      <div id="posTabBody"></div>
    </div>
  </div>

  <script>
    const fmtRp = v => 'Rp ' + Math.round(Number(v || 0)).toLocaleString('id-ID');
    const esc = s => String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
    const escJs = s => String(s ?? '').replace(/\\/g,'\\\\').replace(/'/g,"\\'").replace(/\r?\n/g,' ').replace(/&/g,'&amp;').replace(/"/g,'&quot;');
    const fmtDur = h => { const n = Number(h || 0); return n <= 0 ? '-' : (n % 720 === 0 ? `${n/720} Bulan` : (n % 24 === 0 ? `${n/24} Hari` : `${n} Jam`)); };
    const fmtDurSec = sec => {
      const s = Number(sec || 0);
      if (s <= 0) return '-';
      if (s < 3600) return `${Math.max(1, Math.round(s / 60))} Menit`;
      if (s % 3600 !== 0) {
        const hrs = Math.floor(s / 3600);
        const mins = Math.round((s % 3600) / 60);
        return `${hrs} Jam ${mins} Menit`;
      }
      return fmtDur(s / 3600);
    };

    const POS_THEMES = [
      ['dark', 'Obsidian Cyber', '#00d4ff'],
      ['emerald', 'Emerald NOC', '#10b981'],
      ['royal', 'Royal Indigo', '#818cf8'],
      ['sunset', 'Amber Dusk', '#f59e0b'],
      ['crimson', 'Crimson Ops', '#f43f5e'],
      ['light', 'Frost Daylight', '#0284c7'],
      ['ocean', 'Ocean Breeze', '#0ea5e9'],
      ['sand', 'Warm Sand', '#d97706'],
    ];

    // Restore saved theme if user changed it
    (() => {
      const saved = localStorage.getItem('vizbill_pos_theme');
      if (saved && POS_THEMES.some(t => t[0] === saved)) {
        document.documentElement.setAttribute('data-theme', saved);
      }
    })();

    let POS = {
      tab: 'biller',
      state: null,
      bills: [],
      billQuery: '',
      selectedBill: null,
      lastReceipt: null,
      lastVoucher: null,
      vFilter: { batch: 'all', status: 'all', q: '' },
      lFilter: { type: 'all', q: '' },
      topupMode: 'pg',
      pgChannel: 'QRIS',
      activePgTx: null,
      sampleSeed: Math.random(),
    };

    function posToast(msg, type = 'info') {
      const box = document.getElementById('posToast');
      const div = document.createElement('div');
      div.className = 'pos-toast-item';
      div.style.borderLeft = `4px solid ${type === 'success' ? '#10b981' : type === 'error' ? '#f43f5e' : '#38bdf8'}`;
      div.textContent = msg;
      box.appendChild(div);
      setTimeout(() => div.remove(), 4200);
    }

    function copyText(txt) {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(txt).then(() => posToast('Disalin: ' + txt, 'success')).catch(() => posToast(txt, 'info'));
      } else {
        posToast(txt, 'info');
      }
    }

    function txTypeBadge(t) {
      const map = {
        topup:            '<span class="badge badge-success">💳 Top-up Deposit</span>',
        voucher_purchase: '<span class="badge badge-info">🎫 Order Voucher</span>',
        bill_payment:     '<span class="badge badge-warning">🧾 Bayar Tagihan</span>',
        settlement:       '<span class="badge badge-success">💵 Setoran Kasbon</span>',
        adjustment:       '<span class="badge">⚖ Koreksi Saldo</span>',
      };
      return map[t] || `<span class="badge">${esc(t)}</span>`;
    }

    function vStatusBadge(s) {
      if (s === 'unused') return '<span class="badge badge-info">Siap Jual</span>';
      if (s === 'active') return '<span class="badge badge-success">Aktif / Terjual</span>';
      if (s === 'used') return '<span class="badge">Terpakai</span>';
      return `<span class="badge">${esc(s)}</span>`;
    }

    async function posApi(action, { method = 'GET', body = null, params = {} } = {}) {
      const url = new URL('reseller.php', window.location.href);
      url.searchParams.set('ajax', action);
      Object.entries(params).forEach(([k, v]) => { if (v !== undefined && v !== null) url.searchParams.set(k, v); });
      const opts = { method, headers: {} };
      if (body instanceof FormData) {
        opts.body = body;
      } else if (body !== null) {
        opts.headers['Content-Type'] = 'application/json';
        opts.body = JSON.stringify(body);
      }
      const res = await fetch(url.toString(), opts);
      const json = await res.json().catch(() => ({ success: false, message: 'Respons server tidak valid.' }));
      if (!res.ok || !json.success) {
        if (res.status === 401 && action !== 'login') {
          document.getElementById('posView').style.display = 'none';
          document.getElementById('loginView').style.display = 'flex';
        }
        throw new Error(json.message || 'Gagal memproses permintaan.');
      }
      return json;
    }

    function fillDemoLogin() {
      document.getElementById('posIdInput').value = 'AGN-JKT-001';
      document.getElementById('posPinInput').value = '123456';
    }

    function closePosModal() {
      document.getElementById('posModalRoot').innerHTML = '';
    }

    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') closePosModal();
    });

    function openThemeModal() {
      const cur = document.documentElement.getAttribute('data-theme') || 'dark';
      document.getElementById('posModalRoot').innerHTML = `
        <div class="pos-modal-bg" onclick="if(event.target===this)closePosModal()">
          <div class="pos-modal-card">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
              <div style="font-weight:800;font-size:15px;">🎨 Pilih Tema Portal Mitra</div>
              <button class="btn btn-ghost btn-sm" onclick="closePosModal()">✕</button>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
              ${POS_THEMES.map(([id, name, color]) => `
                <button type="button" class="theme-pill ${cur === id ? 'active' : ''}" onclick="setPosTheme('${id}')">
                  <span style="width:14px;height:14px;border-radius:50%;background:${color};flex-shrink:0;"></span>
                  <span>${esc(name)}</span>
                </button>
              `).join('')}
            </div>
          </div>
        </div>
      `;
    }

    function setPosTheme(id) {
      document.documentElement.setAttribute('data-theme', id);
      localStorage.setItem('vizbill_pos_theme', id);
      closePosModal();
      posToast('Tema tampilan diperbarui!', 'success');
    }

    function openChangePinModal() {
      document.getElementById('posModalRoot').innerHTML = `
        <div class="pos-modal-bg" onclick="if(event.target===this)closePosModal()">
          <div class="pos-modal-card">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
              <div style="font-weight:800;font-size:15px;">🔐 Ubah PIN Keamanan Mitra</div>
              <button class="btn btn-ghost btn-sm" onclick="closePosModal()">✕</button>
            </div>
            <form id="posPinForm">
              <div class="form-group">
                <label class="form-label">PIN Lama *</label>
                <input class="input mono" type="password" name="old_pin" placeholder="••••••" required>
              </div>
              <div class="form-group">
                <label class="form-label">PIN Baru (4–8 Digit Angka) *</label>
                <input class="input mono" type="password" name="new_pin" pattern="\\d{4,8}" maxlength="8" placeholder="Contoh: 246810" required>
              </div>
              <div class="form-group">
                <label class="form-label">Ulangi PIN Baru *</label>
                <input class="input mono" type="password" name="confirm_pin" pattern="\\d{4,8}" maxlength="8" placeholder="Ketik ulang PIN baru" required>
              </div>
              <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
                <button type="button" class="btn btn-ghost" onclick="closePosModal()">Batal</button>
                <button type="submit" class="btn btn-primary">Simpan PIN Baru</button>
              </div>
            </form>
          </div>
        </div>
      `;
      document.getElementById('posPinForm').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const fd = Object.fromEntries(new FormData(ev.target).entries());
        if (fd.new_pin !== fd.confirm_pin) {
          posToast('Konfirmasi PIN baru tidak cocok.', 'error');
          return;
        }
        try {
          const res = await posApi('change_pin', { method: 'POST', body: { old_pin: fd.old_pin, new_pin: fd.new_pin } });
          closePosModal();
          posToast(res.message, 'success');
        } catch (err) { posToast(err.message, 'error'); }
      });
    }

    document.getElementById('posLoginForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      const errEl = document.getElementById('posLoginErr');
      errEl.style.display = 'none';
      try {
        const body = Object.fromEntries(new FormData(e.target).entries());
        const res = await posApi('login', { method: 'POST', body });
        posToast(res.message, 'success');
        document.getElementById('loginView').style.display = 'none';
        document.getElementById('posView').style.display = 'block';
        await refreshPortal();
      } catch (err) {
        errEl.textContent = err.message;
        errEl.style.display = 'block';
      }
    });

    async function posLogout() {
      await posApi('logout', { method: 'POST' });
      POS.state = null;
      document.getElementById('posView').style.display = 'none';
      document.getElementById('loginView').style.display = 'flex';
      posToast('Anda telah keluar.', 'info');
    }

    async function refreshPortal() {
      try {
        const res = await posApi('state', {
          params: { vbatch: POS.vFilter.batch, vstatus: POS.vFilter.status, vq: POS.vFilter.q },
        });
        POS.state = res.data;
        const a = res.data.agent;
        const st = res.data.stats || {};
        const popLabel = a.pop_code ? (String(a.pop_code).startsWith('POP') ? a.pop_code : 'POP ' + a.pop_code) : '-';
        document.getElementById('agName').innerHTML = `${esc(a.name)} <span class="badge badge-info" style="font-size:10px;vertical-align:middle;">${esc(a.code)} • ${esc(String(a.tier || '').toUpperCase())}</span>`;
        document.getElementById('agMeta').textContent = `👤 ${a.owner_name} • 📞 ${a.phone} • 📍 ${popLabel}${a.area ? ' (' + a.area + ')' : ''}`;
        document.getElementById('kBalance').textContent = fmtRp(a.balance);
        document.getElementById('kBalance').style.color = a.balance < 0 ? 'var(--rose)' : 'var(--emerald)';
        document.getElementById('kCredit').textContent = `Limit Kasbon: ${fmtRp(a.credit_limit)}`;
        document.getElementById('kAvail').textContent = fmtRp(a.available_funds);
        document.getElementById('kToday').textContent = `Omzet Hari Ini: ${fmtRp(st.today_turnover || 0)} • Bln Ini: ${fmtRp(st.month_turnover || 0)}`;
        document.getElementById('kComm').textContent = fmtRp(a.commission_balance);
        document.getElementById('kRates').textContent = `Diskon Voucher ${a.voucher_discount_pct}% • Fee Biller ${a.biller_fee_type === 'percent' ? a.biller_fee_value + '%' : fmtRp(a.biller_fee_value)}`;
        const pend = (res.data.topups || []).filter(t => t.status === 'pending').length;
        document.getElementById('kPending').textContent = pend > 0 ? `🔔 ${pend} pengajuan menunggu ACC Admin` : 'Transfer & konfirmasi instan';

        const canBiller = a.agent_type === 'both' || a.agent_type === 'biller';
        const canVoucher = a.agent_type === 'both' || a.agent_type === 'voucher';
        if (POS.tab === 'biller' && !canBiller) POS.tab = 'voucher';
        if ((POS.tab === 'voucher' || POS.tab === 'stock') && !canVoucher) POS.tab = 'biller';

        if (canBiller && POS.tab === 'biller' && POS.billQuery.trim().length >= 2 && !POS.bills.length) {
          const bRes = await posApi('search_bills', { params: { q: POS.billQuery } });
          POS.bills = bRes.data || [];
        }
        renderPos();
      } catch (err) {
        posToast(err.message, 'error');
      }
    }

    function switchPosTab(tab) {
      POS.tab = tab;
      if (tab === 'biller' && POS.billQuery.trim().length >= 2 && !POS.bills.length) {
        posApi('search_bills', { params: { q: POS.billQuery } }).then(r => { POS.bills = r.data || []; renderPos(); }).catch(() => renderPos());
      } else {
        renderPos();
      }
    }

    function renderPos() {
      const st = POS.state;
      if (!st) return;
      const a = st.agent;
      const canBiller = a.agent_type === 'both' || a.agent_type === 'biller';
      const canVoucher = a.agent_type === 'both' || a.agent_type === 'voucher';
      const unusedCnt = st.my_vouchers?.summary?.unused || 0;

      const tabs = [];
      if (canBiller) tabs.push(['biller', '🧾 Loket Biller']);
      if (canVoucher) tabs.push(['voucher', '🎫 Beli & Cetak Voucher']);
      if (canVoucher) tabs.push(['stock', `📦 Stok Voucher Saya (${unusedCnt})`]);
      tabs.push(['topup', '💳 Ajukan Top-up']);
      tabs.push(['ledger', `📒 Riwayat Mutasi (${(st.ledger || []).length})`]);

      document.getElementById('posTabsBar').innerHTML = tabs.map(([id, lbl]) =>
        `<button class="btn ${POS.tab === id ? 'btn-primary' : 'btn-ghost'} btn-sm" onclick="switchPosTab('${id}')">${lbl}</button>`
      ).join('');

      const body = document.getElementById('posTabBody');
      if (POS.tab === 'biller') renderBillerPos(body, a);
      else if (POS.tab === 'voucher') renderVoucherPos(body, a, st.packages || []);
      else if (POS.tab === 'stock') renderStockPos(body, st.my_vouchers || {}, st.isp_name || 'VizBill');
      else if (POS.tab === 'topup') renderTopupPos(body, a, st.banks || [], st.topups || []);
      else renderLedgerPos(body, st.ledger || []);
    }

    function renderBillerPos(body, a) {
      const waReceiptUrl = POS.lastReceipt
        ? 'https://wa.me/?text=' + encodeURIComponent(
            `STRUK PEMBAYARAN RESMI ${(POS.state?.isp_name || 'VizBill').toUpperCase()}\n`
            + `Loket: ${a.name} (${a.code})\n`
            + `No Ref: ${POS.lastReceipt.receipt_no}\n`
            + `Pelanggan: ${POS.lastReceipt.customer_name}\n`
            + `Invoice: ${POS.lastReceipt.invoice_no}\n`
            + `Tagihan: ${fmtRp(POS.lastReceipt.bill_amount)}\n`
            + `Admin Loket: ${fmtRp(POS.lastReceipt.admin_charge)}\n`
            + `TOTAL BAYAR: ${fmtRp(POS.lastReceipt.customer_total_cash)}\n`
            + `Status: LUNAS${POS.lastReceipt.unisolated ? ' (Layanan Aktif Kembali)' : ''}\nTerima kasih!`
          )
        : '';

      body.innerHTML = `
        ${POS.lastReceipt ? `
          <div style="margin-bottom:14px;padding:12px 16px;border-radius:12px;background:rgba(16,185,129,0.1);border:1px solid rgba(16,185,129,0.4);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
            <div>
              <div style="font-weight:800;color:var(--emerald);">✓ Pembayaran Berhasil — ${esc(POS.lastReceipt.receipt_no)}</div>
              <div style="font-size:12px;">${esc(POS.lastReceipt.customer_name)} (${esc(POS.lastReceipt.invoice_no)}) • Total Pelanggan: <b>${fmtRp(POS.lastReceipt.customer_total_cash)}</b> • Profit Anda: <b style="color:var(--gold);">${fmtRp(POS.lastReceipt.fee_earned)}</b>${POS.lastReceipt.unisolated ? ' • ⚡ UN-ISOLIR OTOMATIS!' : ''}</div>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;">
              <a class="btn btn-gold btn-sm" href="${esc(POS.lastReceipt.print_biller_url)}" target="_blank">🖨 Struk 58mm</a>
              <a class="btn btn-success btn-sm" href="${esc(waReceiptUrl)}" target="_blank">💬 Kirim WA</a>
              <a class="btn btn-ghost btn-sm" href="${esc(POS.lastReceipt.print_a4_url)}" target="_blank">📄 A4</a>
              <button class="btn btn-ghost btn-sm" onclick="POS.lastReceipt=null;renderPos();">✕</button>
            </div>
          </div>
        ` : ''}
        <div class="grid-2" style="gap:16px;align-items:start;">
          <div>
            <div style="display:flex;gap:8px;margin-bottom:10px;">
              <input id="pBillQ" class="input" style="flex:1;padding:8px 12px;" value="${esc(POS.billQuery)}" placeholder="🔍 Ketik No Invoice, ID Pelanggan, Nama, WA, atau PPPoE..." onkeydown="if(event.key==='Enter'){event.preventDefault();searchPosBills();}">
              <button class="btn btn-primary btn-sm" onclick="searchPosBills()">Cari</button>
              ${POS.billQuery ? `<button class="btn btn-ghost btn-sm" onclick="POS.billQuery='';POS.bills=[];POS.selectedBill=null;renderPos();">Reset</button>` : ''}
            </div>
            <div style="max-height:430px;overflow-y:auto;display:flex;flex-direction:column;gap:8px;">
              ${POS.billQuery.trim().length < 2 ? `
                <div style="text-align:center;padding:38px 18px;border:1px dashed var(--border);border-radius:12px;background:rgba(148,163,184,0.04);">
                  <div style="font-size:28px;margin-bottom:8px;">🔍</div>
                  <div style="font-weight:800;font-size:13.5px;color:var(--text-primary);margin-bottom:4px;">Cari Tagihan Pelanggan</div>
                  <div class="text-muted" style="font-size:12px;max-width:340px;margin:0 auto;line-height:1.5;">
                    Demi privasi data pelanggan, daftar tagihan hanya muncul setelah Anda mencari <b>No. Invoice</b>, <b>Kode Pelanggan</b>, <b>Nama</b>, <b>No. WA</b>, atau <b>Username PPPoE</b>.
                  </div>
                </div>
              ` : (POS.bills.length ? POS.bills.map(b => {
                const active = POS.selectedBill && Number(POS.selectedBill.id) === Number(b.id);
                return `
                  <div class="bill-item ${active ? 'active' : ''}" onclick="pickPosBill(${b.id})">
                    <div style="display:flex;justify-content:space-between;align-items:center;">
                      <div>
                        <span class="mono" style="font-weight:800;color:var(--accent);font-size:12px;">${esc(b.invoice_no)}</span>
                        ${b.customer_status === 'isolated' ? '<span class="badge badge-danger" style="margin-left:4px;font-size:10px;padding:1px 6px;">TERISOLIR</span>' : ''}
                      </div>
                      <span class="badge ${b.status === 'overdue' ? 'badge-danger' : 'badge-warning'}">${esc(String(b.status).toUpperCase())}</span>
                    </div>
                    <div style="display:flex;justify-content:space-between;align-items:flex-end;margin-top:4px;">
                      <div>
                        <div style="font-weight:700;">${esc(b.full_name)} <span class="text-muted mono" style="font-size:11px;">(${esc(b.customer_code)})</span></div>
                        <div class="text-muted" style="font-size:11px;">${esc(b.package_name || '-')} • Periode ${esc(b.billing_period)} • JT ${esc(b.due_date)}</div>
                      </div>
                      <div class="mono" style="font-weight:800;color:var(--gold);font-size:14px;">${fmtRp(b.remaining_amount)}</div>
                    </div>
                  </div>
                `;
              }).join('') : '<div class="text-center text-muted" style="padding:30px;">Tidak ada tagihan belum lunas yang cocok dengan kata kunci tersebut.</div>')}
            </div>
          </div>

          <div style="padding:16px;border-radius:14px;background:rgba(255,255,255,0.025);border:1px solid var(--border);">
            ${POS.selectedBill ? `
              <form id="posBillPayForm">
                <div style="padding:10px 12px;border-radius:10px;background:rgba(56,189,248,0.08);border:1px solid rgba(56,189,248,0.25);margin-bottom:12px;">
                  <div style="font-weight:800;font-size:15px;">${esc(POS.selectedBill.full_name)}</div>
                  <div class="text-muted" style="font-size:11.5px;">${esc(POS.selectedBill.invoice_no)} • ${esc(POS.selectedBill.package_name || '-')} • Periode ${esc(POS.selectedBill.billing_period)}</div>
                  ${POS.selectedBill.customer_status === 'isolated' ? '<div style="font-size:11px;color:var(--emerald);font-weight:700;margin-top:4px;">⚡ Pelanggan terisolir — Lunas otomatis membuka internet!</div>' : ''}
                </div>
                <div class="form-group">
                  <label class="form-label">Nominal Bayar Tagihan (Rp)</label>
                  <input class="input mono" type="number" id="pbAmt" min="1000" max="${Math.ceil(POS.selectedBill.remaining_amount)}" value="${Math.round(POS.selectedBill.remaining_amount)}" required>
                </div>
                <div class="form-group">
                  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
                    <label class="form-label" style="margin:0;">Uang Tunai Pelanggan (Rp)</label>
                    <div style="display:flex;gap:4px;">
                      <button type="button" class="btn btn-ghost btn-sm" style="padding:1px 6px;font-size:10px;" data-pcash="exact">Uang Pas</button>
                      <button type="button" class="btn btn-ghost btn-sm" style="padding:1px 6px;font-size:10px;" data-pcash="50">50rb</button>
                      <button type="button" class="btn btn-ghost btn-sm" style="padding:1px 6px;font-size:10px;" data-pcash="100">100rb</button>
                    </div>
                  </div>
                  <input class="input mono" type="number" id="pbCash" min="0" step="1000" value="${Math.round(POS.selectedBill.remaining_amount + Number(a.biller_admin_charge || 0))}">
                </div>
                <div class="form-group">
                  <label class="form-label">Catatan (Opsional)</label>
                  <input class="input" id="pbNotes" placeholder="Tunai di loket">
                </div>
                <div id="pbSummary" style="padding:12px;border-radius:10px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.3);margin-bottom:12px;font-size:12.5px;line-height:1.7;"></div>
                <button type="submit" id="pbBtn" class="btn btn-primary" style="width:100%;height:44px;font-weight:800;font-size:14px;">⚡ Bayar Tagihan &amp; Cetak Struk</button>
              </form>
            ` : `
              <div class="text-center text-muted" style="padding:54px 16px;">
                <div style="font-size:34px;margin-bottom:8px;">🧾</div>
                <div style="font-weight:700;color:var(--text-primary);">Pilih Tagihan di Sebelah Kiri</div>
                <div style="font-size:12px;margin-top:4px;">Klik salah satu tagihan pelanggan untuk menghitung total bayar, kembalian kasir, fee biller, dan cetak struk 58mm.</div>
              </div>
            `}
          </div>
        </div>
      `;

      const form = document.getElementById('posBillPayForm');
      if (form && POS.selectedBill) {
        const elAmt = document.getElementById('pbAmt');
        const elCash = document.getElementById('pbCash');
        const elSum = document.getElementById('pbSummary');
        const elBtn = document.getElementById('pbBtn');
        const recalc = () => {
          const amt = Math.max(0, Number(elAmt.value || 0));
          const adm = Number(a.biller_admin_charge || 0);
          const tot = amt + adm;
          const cash = Math.max(0, Number(elCash.value || 0));
          const chg = cash - tot;
          const fee = a.biller_fee_type === 'percent' ? Math.round(amt * (Number(a.biller_fee_value || 0) / 100)) : Math.round(Number(a.biller_fee_value || 0));
          const net = Math.max(0, amt - fee);
          const ok = net <= Number(a.available_funds || 0) + 0.01;
          elSum.innerHTML = `
            <div style="display:flex;justify-content:space-between;"><span>Tagihan + Adm Loket (${fmtRp(adm)}):</span><b class="mono" style="color:var(--gold);">${fmtRp(tot)}</b></div>
            <div style="display:flex;justify-content:space-between;"><span>Kembalian Tunai:</span><b class="mono" style="color:${chg < 0 ? 'var(--rose)' : 'var(--emerald)'};">${chg < 0 ? 'Kurang ' + fmtRp(Math.abs(chg)) : fmtRp(chg)}</b></div>
            <div style="border-top:1px dashed var(--border);margin:5px 0;"></div>
            <div style="display:flex;justify-content:space-between;"><span>Profit Fee Anda:</span><b class="mono" style="color:var(--emerald);">+ ${fmtRp(fee)}</b></div>
            <div style="display:flex;justify-content:space-between;"><span>Potong Saldo Deposit:</span><b class="mono" style="color:${ok ? 'var(--accent)' : 'var(--rose)'};">- ${fmtRp(net)}</b></div>
            ${!ok ? '<div style="color:var(--rose);font-weight:700;margin-top:4px;">⚠ Saldo tidak mencukupi. Ajukan Top-up Deposit terlebih dahulu.</div>' : ''}
          `;
          elBtn.disabled = !ok || amt <= 0;
        };
        elAmt.addEventListener('input', () => { elCash.value = Math.round(Number(elAmt.value || 0) + Number(a.biller_admin_charge || 0)); recalc(); });
        elCash.addEventListener('input', recalc);
        form.querySelectorAll('[data-pcash]').forEach(btn => btn.addEventListener('click', () => {
          const tot = Math.max(0, Number(elAmt.value || 0)) + Number(a.biller_admin_charge || 0);
          if (btn.dataset.pcash === 'exact') elCash.value = Math.round(tot);
          else if (btn.dataset.pcash === '50') elCash.value = Math.ceil(tot / 50000) * 50000;
          else if (btn.dataset.pcash === '100') elCash.value = Math.ceil(tot / 100000) * 100000;
          recalc();
        }));
        recalc();
        form.addEventListener('submit', async (ev) => {
          ev.preventDefault();
          elBtn.disabled = true;
          elBtn.textContent = '⏳ Memproses Pembayaran...';
          try {
            const res = await posApi('pay_bill', { method: 'POST', body: { invoice_id: POS.selectedBill.id, pay_amount: Number(elAmt.value || 0), notes: document.getElementById('pbNotes').value } });
            POS.lastReceipt = res.data;
            POS.selectedBill = null;
            POS.bills = POS.billQuery.trim().length >= 2
              ? ((await posApi('search_bills', { params: { q: POS.billQuery } })).data || [])
              : [];
            posToast(res.message, 'success');
            await refreshPortal();
          } catch (err) {
            posToast(err.message, 'error');
            elBtn.disabled = false;
            elBtn.textContent = '⚡ Bayar Tagihan & Cetak Struk';
          }
        });
      }
    }

    async function searchPosBills() {
      try {
        const inp = document.getElementById('pBillQ');
        if (inp) POS.billQuery = inp.value.trim();
        POS.selectedBill = null;
        if (POS.billQuery.length < 2) {
          POS.bills = [];
          renderPos();
          if (POS.billQuery.length > 0) {
            posToast('Masukkan minimal 2 karakter untuk mencari tagihan pelanggan.', 'info');
          }
          return;
        }
        const res = await posApi('search_bills', { params: { q: POS.billQuery } });
        POS.bills = res.data || [];
        renderPos();
      } catch (err) { posToast(err.message, 'error'); }
    }

    function pickPosBill(id) {
      POS.selectedBill = POS.bills.find(b => Number(b.id) === Number(id)) || null;
      renderPos();
    }

    function renderVoucherPos(body, a, pkgs) {
      const isKonsinyasiOnly = String(a.voucher_payment_scheme || 'flexible') === 'konsinyasi';
      const firstPkg = pkgs[0] || { id: 0, name: 'Hotspot 24 Jam', price: 5000, validity_days: 1, validity_unit: 'days' };
      body.innerHTML = `
        ${isKonsinyasiOnly ? `
          <div style="margin-bottom:14px;padding:14px 16px;border-radius:12px;background:rgba(56,189,248,0.1);border:1.5px solid rgba(56,189,248,0.4);">
            <div style="font-weight:800;color:var(--accent);font-size:14px;">🤝 Skema Wajib Konsinyasi Aktif</div>
            <div style="font-size:12.5px;margin-top:4px;line-height:1.55;">Akun mitra Anda dikunci pada skema <b>Wajib Konsinyasi (Titip Jual)</b>. Pembelian via Potong Saldo dinonaktifkan — silakan terima kiriman batch stok voucher konsinyasi dari Admin/Kasir dan kelola di tab <b>📦 Stok Voucher Saya</b>.</div>
          </div>
        ` : ''}
        ${POS.lastVoucher ? `
          <div style="margin-bottom:14px;padding:12px 16px;border-radius:12px;background:rgba(16,185,129,0.1);border:1px solid rgba(16,185,129,0.4);">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
              <div>
                <div style="font-weight:800;color:var(--emerald);">✓ ${POS.lastVoucher.count} Voucher Siap Jual — ${esc(POS.lastVoucher.batch_code)}</div>
                <div style="font-size:12px;">Modal Terpotong: <b>${fmtRp(POS.lastVoucher.net_debit)}</b> • Profit Anda: <b style="color:var(--gold);">${fmtRp(POS.lastVoucher.commission_earned)}</b></div>
              </div>
              <div style="display:flex;gap:6px;flex-wrap:wrap;">
                <a class="btn btn-gold btn-sm" href="${esc(POS.lastVoucher.print_url_3)}" target="_blank">🖨 Cetak 3-Kolom</a>
                <a class="btn btn-primary btn-sm" href="${esc(POS.lastVoucher.print_url_4)}" target="_blank">🖨 Cetak 4-Kolom Hemat</a>
                <button class="btn btn-ghost btn-sm" onclick="switchPosTab('stock')">📦 Lihat Stok</button>
                <button class="btn btn-ghost btn-sm" onclick="POS.lastVoucher=null;renderPos();">✕</button>
              </div>
            </div>
            ${(POS.lastVoucher.sample_codes || []).length ? `
              <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:10px;padding-top:8px;border-top:1px dashed rgba(16,185,129,0.35);">
                ${POS.lastVoucher.sample_codes.slice(0, 8).map(c => {
                  const cp = c.password && c.password !== c.code ? `User: ${c.code} | Pass: ${c.password}` : c.code;
                  return `<button type="button" class="btn btn-ghost btn-sm mono" style="font-size:11px;padding:3px 8px;" onclick="copyText('${escJs(cp)}')" title="Klik untuk salin">📋 ${esc(c.code)}</button>`;
                }).join('')}
              </div>
            ` : ''}
          </div>
        ` : ''}
        <form id="posVcrForm">
          <div class="grid-2" style="gap:16px;align-items:start;">
            <div class="form-grid">
              <div class="form-group" style="grid-column:1/-1;">
                <label class="form-label">Pilih Paket Voucher Hotspot</label>
                <select class="input" name="package_id" id="pvPkg">
                  ${pkgs.map(p => `<option value="${p.id}" data-price="${p.price}" data-margin="${p.reseller_margin || 0}" data-name="${esc(p.name)}" data-dursec="${p.dur_seconds || (p.validity_unit === 'hours' ? ((p.validity_days || 1) * 3600) : ((p.validity_days || 1) * 86400))}">${esc(p.name)} — Jual ${fmtRp(p.price)}${Number(p.reseller_margin || 0) > 0 ? ` (Margin ${fmtRp(p.reseller_margin)})` : ''}</option>`).join('')}
                </select>
              </div>
              <div class="form-group" style="grid-column:1/-1;">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;flex-wrap:wrap;gap:4px;">
                  <label class="form-label" style="margin:0;">Jumlah Voucher (1–200 Lembar)</label>
                  <div style="display:flex;gap:4px;">
                    ${[12, 24, 50, 100, 200].map(q => `<button type="button" class="btn btn-ghost btn-sm" style="padding:1px 8px;font-size:10.5px;" data-pvq="${q}">${q}</button>`).join('')}
                  </div>
                </div>
                <input class="input mono" type="number" min="1" max="200" name="qty" id="pvQty" value="24" required>
              </div>
              <div class="form-group">
                <label class="form-label">Mode Login</label>
                <select class="input" name="user_mode" id="pvMode">
                  <option value="same">🎫 Kode Voucher (User = Pass)</option>
                  <option value="separate">🔐 User &amp; Pass Terpisah</option>
                </select>
              </div>
              <div class="form-group">
                <label class="form-label">Format Karakter</label>
                <select class="input" name="char_mode" id="pvChar">
                  <option value="alnum_upper">Huruf+Angka Anti-Rancu</option>
                  <option value="digits_only">Angka Saja (0-9)</option>
                  <option value="alpha_lower">Huruf Kecil</option>
                </select>
              </div>
              <div class="form-group">
                <label class="form-label">Prefix Kode</label>
                <input class="input mono" name="prefix" id="pvPrefix" value="VB" maxlength="6">
              </div>
              <div class="form-group">
                <label class="form-label">Panjang Kode (4–10)</label>
                <input class="input mono" type="number" min="4" max="10" name="code_length" id="pvLen" value="6">
              </div>
              <div class="form-group" style="grid-column:1/-1;margin-top:2px;">
                <div style="padding:8px 12px;border-radius:10px;background:rgba(56,189,248,0.06);border:1px solid rgba(56,189,248,0.2);font-size:11.5px;color:var(--text-secondary);">
                  🛡 <b style="color:var(--accent);">EXRadius Terpusat:</b> Voucher otomatis tersinkron ke server RADIUS &amp; langsung bisa digunakan di seluruh jaringan NAS Hotspot tanpa perlu pilih router.
                </div>
              </div>
            </div>

            <div style="display:flex;flex-direction:column;gap:12px;">
              <div style="padding:12px 14px;border-radius:12px;background:rgba(56,189,248,0.06);border:1px solid rgba(56,189,248,0.28);">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
                  <span style="font-size:10.5px;font-weight:800;color:var(--accent);">🎫 PREVIEW KARTU VOUCHER</span>
                  <button type="button" class="btn btn-ghost btn-sm" id="pvReroll" style="padding:1px 7px;font-size:10.5px;">🔄 Acak</button>
                </div>
                <div id="pvCardPrev" style="background:var(--bg-card);border:1.5px dashed rgba(56,189,248,0.45);border-radius:10px;padding:10px;"></div>
              </div>
              <div style="padding:14px;border-radius:12px;background:rgba(16,185,129,0.06);border:1px solid rgba(16,185,129,0.3);">
                <div style="font-size:11px;font-weight:800;color:var(--emerald);margin-bottom:8px;">💰 RINCIAN MODAL &amp; KEUNTUNGAN ANDA</div>
                <div id="pvSummary" style="font-size:13px;line-height:1.75;margin-bottom:12px;"></div>
                <button type="submit" id="pvBtn" class="btn btn-primary" style="width:100%;height:42px;font-weight:800;">⚡ Beli &amp; Generate Voucher Sekarang</button>
              </div>
            </div>
          </div>
        </form>
      `;

      const form = document.getElementById('posVcrForm');
      const elPkg = document.getElementById('pvPkg');
      const elQty = document.getElementById('pvQty');
      const elMode = document.getElementById('pvMode');
      const elChar = document.getElementById('pvChar');
      const elPrefix = document.getElementById('pvPrefix');
      const elLen = document.getElementById('pvLen');
      const elCard = document.getElementById('pvCardPrev');
      const elSum = document.getElementById('pvSummary');
      const elBtn = document.getElementById('pvBtn');

      const genSample = (mode, len) => {
        const sets = { digits_only: '0123456789', alpha_lower: 'abcdefghjkmnpqrstuvwxyz', alnum_upper: 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789' };
        const s = sets[mode] || sets.alnum_upper;
        let out = '', x = Math.floor(POS.sampleSeed * 999983) + 19;
        for (let i = 0; i < len; i++) { x = (x * 48271) % 2147483647; out += s[x % s.length]; }
        return out;
      };

      const recalc = () => {
        const opt = elPkg.options[elPkg.selectedIndex];
        const price = Number(opt ? opt.dataset.price : firstPkg.price || 5000);
        const flatMargin = Number(opt ? (opt.dataset.margin || 0) : (firstPkg.reseller_margin || 0));
        const pkgName = opt ? opt.dataset.name : (firstPkg.name || 'Hotspot');
        const durSec = Number(opt ? opt.dataset.dursec : (firstPkg.dur_seconds || 86400));
        const qty = Math.max(1, Math.min(200, Number(elQty.value || 1)));
        const gross = Math.round(qty * price);
        const profit = flatMargin > 0
          ? Math.round(qty * Math.min(price, flatMargin))
          : Math.round(gross * (Number(a.voucher_discount_pct || 0) / 100));
        const profitLbl = flatMargin > 0 ? `Margin Mitra (${fmtRp(flatMargin)}/lbr)` : `Diskon (${a.voucher_discount_pct}%)`;
        const net = Math.max(0, gross - profit);
        const ok = net <= Number(a.available_funds || 0) + 0.01;
        const rawPfx = String(elPrefix.value || '').replace(/[^A-Za-z0-9]/g, '').slice(0, 6);
        const pfx = elChar.value === 'alpha_lower' ? rawPfx.toLowerCase() : rawPfx.toUpperCase();
        const len = Math.max(4, Math.min(10, Number(elLen.value || 6)));
        const code = pfx + genSample(elChar.value, len);
        const pass = genSample('alnum_upper', Math.max(4, Math.min(8, len)));

        elCard.innerHTML = `
          <div style="display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid var(--border);padding-bottom:5px;margin-bottom:6px;">
            <span style="font-weight:800;font-size:11px;">${esc(POS.state?.isp_name || 'VizBill')} • ${esc(pkgName)}</span>
            <span style="background:var(--accent);color:#06121f;font-weight:800;font-size:10.5px;padding:1px 7px;border-radius:99px;">${fmtRp(price)}</span>
          </div>
          ${elMode.value === 'separate'
            ? `<div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;text-align:center;"><div style="background:rgba(56,189,248,0.1);padding:4px;border-radius:6px;"><div style="font-size:9px;color:var(--text-secondary);">USER</div><div class="mono" style="font-weight:800;color:var(--accent);">${esc(code)}</div></div><div style="background:rgba(245,158,11,0.12);padding:4px;border-radius:6px;"><div style="font-size:9px;color:var(--text-secondary);">PASS</div><div class="mono" style="font-weight:800;color:var(--gold);">${esc(pass)}</div></div></div>`
            : `<div style="text-align:center;background:rgba(56,189,248,0.1);padding:6px;border-radius:6px;"><div style="font-size:9px;color:var(--text-secondary);">KODE LOGIN VOUCHER</div><div class="mono" style="font-weight:900;font-size:16px;color:var(--accent);letter-spacing:0.1em;">${esc(code)}</div></div>`
          }
          <div style="display:flex;justify-content:space-between;font-size:10px;color:var(--text-secondary);margin-top:6px;"><span>⏱ ${fmtDurSec(durSec)}</span><span>Agen: ${esc(a.name)}</span></div>
        `;

        elSum.innerHTML = `
          <div style="display:flex;justify-content:space-between;"><span>Total Harga Jual (${qty} lbr):</span><b class="mono">${fmtRp(gross)}</b></div>
          <div style="display:flex;justify-content:space-between;"><span>Keuntungan / ${profitLbl}:</span><b class="mono" style="color:var(--gold);">+ ${fmtRp(profit)}</b></div>
          <div style="border-top:1px dashed var(--border);margin:6px 0;"></div>
          <div style="display:flex;justify-content:space-between;font-size:15px;"><span><b>${isKonsinyasiOnly ? 'Setoran Konsinyasi (Saat Terjual):' : 'Modal Potong Saldo:'}</b></span><b class="mono" style="color:${isKonsinyasiOnly ? 'var(--accent)' : (ok ? 'var(--emerald)' : 'var(--rose)')};">${fmtRp(net)}</b></div>
          ${isKonsinyasiOnly ? '<div style="color:var(--accent);font-weight:700;margin-top:6px;">🤝 Order mandiri via Potong Saldo dinonaktifkan karena akun berstatus Wajib Konsinyasi.</div>' : (!ok ? '<div style="color:var(--rose);font-weight:700;margin-top:6px;">⚠ Saldo tidak cukup! Ajukan Top-up Deposit terlebih dahulu.</div>' : '')}
        `;
        elBtn.disabled = !ok || isKonsinyasiOnly || !pkgs.length;
        elBtn.textContent = isKonsinyasiOnly ? '🤝 Akun Wajib Konsinyasi (Diterbitkan Admin)' : '⚡ Beli & Generate Voucher Sekarang';
      };
      form.querySelectorAll('input, select').forEach(el => { el.addEventListener('input', recalc); el.addEventListener('change', recalc); });
      form.querySelectorAll('[data-pvq]').forEach(b => b.addEventListener('click', () => { elQty.value = b.dataset.pvq; recalc(); }));
      document.getElementById('pvReroll').addEventListener('click', () => { POS.sampleSeed = Math.random(); recalc(); });
      recalc();

      form.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        elBtn.disabled = true;
        elBtn.textContent = '⏳ Membuat Voucher & Sync RADIUS...';
        try {
          const res = await posApi('buy_voucher', { method: 'POST', body: Object.fromEntries(new FormData(ev.target).entries()) });
          POS.lastVoucher = res.data;
          posToast(res.message, 'success');
          await refreshPortal();
        } catch (err) {
          posToast(err.message, 'error');
          elBtn.disabled = false;
          elBtn.textContent = isKonsinyasiOnly ? '🤝 Akun Wajib Konsinyasi (Diterbitkan Admin)' : '⚡ Beli & Generate Voucher Sekarang';
        }
      });
    }

    function renderStockPos(body, mv, ispName) {
      const items = mv.items || [];
      const batches = mv.batches || [];
      const sum = mv.summary || {};
      const selBatch = POS.vFilter.batch !== 'all' ? POS.vFilter.batch : (batches[0]?.batch_code || '');

      body.innerHTML = `
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px;padding:10px 12px;border-radius:12px;background:rgba(255,255,255,0.025);border:1px solid var(--border);">
          <div style="display:flex;gap:14px;flex-wrap:wrap;font-size:12.5px;">
            <span>Siap Jual: <b class="mono" style="color:var(--accent);">${sum.unused || 0}</b> (${fmtRp(sum.stock_value || 0)})</span>
            <span>Aktif: <b class="mono" style="color:var(--emerald);">${sum.active || 0}</b></span>
            <span>Terpakai: <b class="mono">${sum.used || 0}</b></span>
          </div>
          ${selBatch ? `
            <div style="display:flex;gap:6px;">
              <a class="btn btn-gold btn-sm" href="print.php?type=vouchers&batch=${encodeURIComponent(selBatch)}&cols=3" target="_blank">🖨 Cetak 3-Kol (${esc(selBatch)})</a>
              <a class="btn btn-ghost btn-sm" href="print.php?type=vouchers&batch=${encodeURIComponent(selBatch)}&cols=4" target="_blank">🖨 4-Kol Hemat</a>
            </div>
          ` : ''}
        </div>

        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;">
          <input id="svQ" class="input" style="flex:1;min-width:160px;padding:7px 11px;font-size:12.5px;" value="${esc(POS.vFilter.q)}" placeholder="🔍 Cari kode voucher atau batch..." onkeydown="if(event.key==='Enter')applyStockFilter()">
          <select id="svBatch" class="input" style="width:auto;padding:7px 11px;font-size:12.5px;" onchange="applyStockFilter()">
            <option value="all">Semua Batch (${batches.length})</option>
            ${batches.map(b => `<option value="${esc(b.batch_code)}" ${POS.vFilter.batch === b.batch_code ? 'selected' : ''}>${esc(b.batch_code)} (${b.unused_cnt}/${b.total_cnt})</option>`).join('')}
          </select>
          <select id="svStatus" class="input" style="width:auto;padding:7px 11px;font-size:12.5px;" onchange="applyStockFilter()">
            <option value="all" ${POS.vFilter.status === 'all' ? 'selected' : ''}>Semua Status</option>
            <option value="unused" ${POS.vFilter.status === 'unused' ? 'selected' : ''}>Siap Jual</option>
            <option value="active" ${POS.vFilter.status === 'active' ? 'selected' : ''}>Aktif / Terjual</option>
            <option value="used" ${POS.vFilter.status === 'used' ? 'selected' : ''}>Terpakai</option>
          </select>
          <button class="btn btn-primary btn-sm" onclick="applyStockFilter()">Filter</button>
        </div>

        <div class="table-wrap">
          <table class="data-table">
            <thead><tr><th>Kode Voucher</th><th>Batch</th><th>Paket &amp; Durasi</th><th>Harga Jual</th><th>Status</th><th class="text-right">Jual &amp; Bagikan</th></tr></thead>
            <tbody>
              ${items.length ? items.map(v => {
                const isSep = v.user_mode === 'separate' && v.password && v.password !== v.code;
                const cp = isSep ? `User: ${v.code} | Pass: ${v.password}` : String(v.code || '');
                const waMsg = `VOUCHER WIFI ${ispName.toUpperCase()}\n`
                  + (isSep ? `Username: ${v.code}\nPassword: ${v.password}\n` : `Kode Login: ${v.code}\n`)
                  + `Paket: ${v.package_name || v.profile_name} (${fmtDur(v.validity_hours)})\n`
                  + `Harga: ${fmtRp(v.price)}\nLogin: http://${v.dns_name || 'wifi.vizbill.net'}`;
                return `
                  <tr>
                    <td>
                      <div class="mono" style="font-weight:800;color:var(--accent);letter-spacing:0.06em;">${esc(v.code)}</div>
                      ${isSep ? `<div class="mono" style="font-size:11px;color:var(--gold);">Pass: ${esc(v.password)}</div>` : '<div class="text-muted" style="font-size:10.5px;">User = Pass</div>'}
                    </td>
                    <td class="mono text-muted" style="font-size:11.5px;">${esc(v.batch_code)}</td>
                    <td><div style="font-weight:600;">${esc(v.package_name || v.profile_name)}</div><div class="text-muted" style="font-size:11px;">⏱ ${fmtDur(v.validity_hours)}</div></td>
                    <td class="mono" style="font-weight:700;">${fmtRp(v.price)}</td>
                    <td>${vStatusBadge(v.status)}</td>
                    <td class="text-right" style="white-space:nowrap;">
                      <button class="btn btn-ghost btn-sm" onclick="copyText('${escJs(cp)}')" title="Salin kode">📋</button>
                      <a class="btn btn-ghost btn-sm" href="https://wa.me/?text=${encodeURIComponent(waMsg)}" target="_blank" title="Kirim kode voucher ke pembeli via WhatsApp">💬 WA</a>
                      ${v.status === 'unused' ? `<button class="btn btn-success btn-sm" onclick="markPosVoucherSold(${v.id}, '${escJs(v.code)}')">✓ Jual</button>` : ''}
                    </td>
                  </tr>
                `;
              }).join('') : '<tr><td colspan="6" class="text-center text-muted" style="padding:30px;">Belum ada stok voucher. Klik tab <b>Beli &amp; Cetak Voucher</b> untuk order batch pertama.</td></tr>'}
            </tbody>
          </table>
        </div>
      `;
    }

    async function applyStockFilter() {
      POS.vFilter = {
        q: (document.getElementById('svQ')?.value || '').trim(),
        batch: document.getElementById('svBatch')?.value || 'all',
        status: document.getElementById('svStatus')?.value || 'all',
      };
      try {
        const res = await posApi('my_vouchers', { params: POS.vFilter });
        POS.state.my_vouchers = res.data;
        renderPos();
      } catch (err) { posToast(err.message, 'error'); }
    }

    async function markPosVoucherSold(id, code) {
      if (!confirm(`Tandai voucher ${code} sebagai terjual & aktif sekarang?`)) return;
      try {
        const res = await posApi('mark_voucher_sold', { method: 'POST', body: { id } });
        posToast(res.message, 'success');
        await refreshPortal();
      } catch (err) { posToast(err.message, 'error'); }
    }

    function renderTopupPos(body, a, banks, topups) {
      const channels = POS.state?.pg_channels || [];
      const pgTopups = POS.state?.pg_topups || [];
      const pgProv = String(POS.state?.pg_provider || 'tripay').toUpperCase();
      const pgMode = String(POS.state?.pg_mode || 'sandbox').toLowerCase();
      const needFirstMin = Number(a.min_first_topup || 0) > 0 && Number(a.balance || 0) <= 0 && !POS.state?.has_completed_topup;
      const minTopupAmt = needFirstMin ? Math.max(10000, Math.round(Number(a.min_first_topup))) : 10000;
      const defaultTopupVal = Math.max(500000, minTopupAmt);
      if (channels.length && !channels.some(c => c.code === POS.pgChannel)) {
        POS.pgChannel = channels[0].code;
      }

      body.innerHTML = `
        ${needFirstMin ? `
          <div style="margin-bottom:14px;padding:12px 16px;border-radius:12px;background:rgba(245,158,11,0.12);border:1px solid rgba(245,158,11,0.4);font-size:12.5px;">
            <b style="color:var(--gold);">⚠ Ketentuan Top-Up Pertama:</b> Akun Anda memulai dengan saldo awal Rp 0 — pengisian saldo pertama wajib minimal <b class="mono">${fmtRp(minTopupAmt)}</b>.
          </div>
        ` : ''}
        ${POS.activePgTx ? `
          <div style="margin-bottom:16px;padding:16px;border-radius:14px;background:rgba(56,189,248,0.08);border:1.5px solid rgba(56,189,248,0.4);">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:10px;">
              <div>
                <span class="badge badge-warning">MENUNGGU PEMBAYARAN</span>
                <span class="mono text-muted" style="font-size:11.5px;margin-left:6px;">${esc(POS.activePgTx.reference)}</span>
                <div style="font-weight:800;font-size:16px;margin-top:4px;">${esc(POS.activePgTx.channel_name)} — Total Bayar <span class="mono" style="color:var(--emerald);">${fmtRp(POS.activePgTx.total_pay)}</span></div>
                <div class="text-muted" style="font-size:12px;">Saldo Masuk: <b class="mono">${fmtRp(POS.activePgTx.amount)}</b> • Biaya Admin: <b class="mono">${fmtRp(POS.activePgTx.fee_amount)}</b> • Batas: ${esc(POS.activePgTx.expired_at)}</div>
              </div>
              <button class="btn btn-ghost btn-sm" onclick="POS.activePgTx=null;renderPos();">✕ Tutup</button>
            </div>
            <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;padding:12px 14px;border-radius:10px;background:var(--bg-card);border:1px dashed var(--accent);">
              <div>
                <div style="font-size:10px;color:var(--text-secondary);text-transform:uppercase;font-weight:700;">${POS.activePgTx.channel_code === 'QRIS' ? 'Kode Referensi QRIS' : 'Nomor Virtual Account / Kode Bayar'}</div>
                <div class="mono" style="font-size:20px;font-weight:900;color:var(--accent);letter-spacing:0.06em;">${esc(POS.activePgTx.pay_code || POS.activePgTx.reference)}</div>
              </div>
              <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <button type="button" class="btn btn-ghost btn-sm" onclick="copyText('${escJs(POS.activePgTx.pay_code || POS.activePgTx.reference)}')">📋 Salin Kode</button>
                <a class="btn btn-primary btn-sm" href="${esc(POS.activePgTx.checkout_url)}" target="_blank">🌐 Buka Halaman Bayar (QRIS/VA)</a>
                ${pgMode !== 'production' ? `<button type="button" class="btn btn-success btn-sm" onclick="simPosPgTopup('${escJs(POS.activePgTx.reference)}')">⚡ Simulasi Bayar Lunas (Sandbox)</button>` : ''}
              </div>
            </div>
          </div>
        ` : ''}

        <div class="grid-2" style="gap:16px;align-items:start;">
          <div style="padding:16px;border-radius:14px;background:rgba(255,255,255,0.025);border:1px solid var(--border);">
            <div style="display:flex;gap:6px;margin-bottom:14px;">
              <button type="button" class="btn ${POS.topupMode === 'pg' ? 'btn-primary' : 'btn-ghost'} btn-sm" style="flex:1;" onclick="POS.topupMode='pg';renderPos();">⚡ Otomatis (QRIS / VA)</button>
              <button type="button" class="btn ${POS.topupMode === 'manual' ? 'btn-primary' : 'btn-ghost'} btn-sm" style="flex:1;" onclick="POS.topupMode='manual';renderPos();">🏦 Transfer Manual</button>
            </div>

            ${POS.topupMode === 'pg' ? `
              <form id="posPgTopupForm">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
                  <span style="font-size:11.5px;font-weight:800;color:var(--accent);">⚡ TOP-UP INSTAN PAYMENT GATEWAY</span>
                  <span class="badge badge-info mono" style="font-size:10px;">${esc(pgProv)} • ${esc(pgMode.toUpperCase())}</span>
                </div>
                <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px;">
                  ${[100000, 250000, 500000, 1000000, 2000000, 5000000].map(n => `<button type="button" class="btn btn-ghost btn-sm" style="font-size:11px;padding:3px 8px;" data-pgamt="${n}">${(n/1000).toLocaleString('id-ID')}rb</button>`).join('')}
                </div>
                <div class="form-group">
                  <label class="form-label">Nominal Saldo Deposit Masuk (Rp) *</label>
                  <input class="input mono" type="number" min="${minTopupAmt}" max="100000000" step="10000" name="amount" id="pgAmtInput" value="${defaultTopupVal}" required>
                </div>
                <div class="form-group">
                  <label class="form-label">Pilih Metode Pembayaran (QRIS / Virtual Account / E-Wallet)</label>
                  <div style="display:grid;grid-template-columns:1fr 1fr;gap:7px;">
                    ${channels.length ? channels.map(ch => {
                      const active = POS.pgChannel === ch.code;
                      const feeTxt = (Number(ch.fee_flat || 0) > 0 ? fmtRp(ch.fee_flat) : '') + (Number(ch.fee_percent || 0) > 0 ? (Number(ch.fee_flat || 0) > 0 ? ' + ' : '') + ch.fee_percent + '%' : '');
                      return `
                        <button type="button" data-pgch="${esc(ch.code)}" onclick="selectPosPgChannel('${escJs(ch.code)}')" style="text-align:left;cursor:pointer;padding:9px 10px;border-radius:10px;border:1.5px solid ${active ? 'var(--accent)' : 'var(--border)'};background:${active ? 'rgba(56,189,248,0.12)' : 'rgba(255,255,255,0.02)'};color:var(--text-primary);">
                          <div style="font-weight:700;font-size:12px;">${esc(ch.name)}</div>
                          <div class="text-muted" style="font-size:10px;">${esc(ch.channel_group)} • Fee ${feeTxt || 'Gratis'}</div>
                        </button>
                      `;
                    }).join('') : '<div class="text-muted" style="grid-column:1/-1;font-size:12px;">Belum ada channel Payment Gateway aktif.</div>'}
                  </div>
                </div>
                <div id="pgTopupCalc" style="padding:11px 13px;border-radius:10px;background:rgba(16,185,129,0.07);border:1px solid rgba(16,185,129,0.28);margin-bottom:12px;font-size:12.5px;line-height:1.7;"></div>
                <button type="submit" id="pgTopupBtn" class="btn btn-primary" style="width:100%;height:42px;font-weight:800;" ${channels.length ? '' : 'disabled'}>⚡ Buat Pembayaran QRIS / VA Sekarang</button>
              </form>
            ` : `
              <form id="posTopupForm">
                <div style="font-size:11.5px;font-weight:800;color:var(--gold);margin-bottom:10px;">🏦 PENGAJUAN TRANSFER MANUAL (APPROVAL ADMIN)</div>
                <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px;">
                  ${[100000, 250000, 500000, 1000000, 2000000].map(n => `<button type="button" class="btn btn-ghost btn-sm" onclick="document.getElementById('ptAmt').value=${n}">${fmtRp(n)}</button>`).join('')}
                </div>
                <div class="form-group">
                  <label class="form-label">Nominal Transfer (Rp) *</label>
                  <input class="input mono" type="number" min="${minTopupAmt}" step="10000" name="amount" id="ptAmt" value="${defaultTopupVal}" required>
                </div>
                <div class="form-group">
                  <label class="form-label">Rekening Tujuan ISP *</label>
                  <select class="input" name="bank_channel" id="ptBank">
                    ${banks.length ? banks.map(b => `<option value="${esc(b)}">${esc(b)}</option>`).join('') : '<option value="Transfer Bank Resmi ISP">Transfer Bank Resmi ISP</option>'}
                    <option value="Tunai ke Kantor POP">Tunai ke Kantor POP</option>
                  </select>
                  ${banks.length ? `<div style="margin-top:5px;"><button type="button" class="btn btn-ghost btn-sm" style="font-size:11px;padding:2px 8px;" onclick="copyText(document.getElementById('ptBank').value)">📋 Salin Rekening Terpilih</button></div>` : ''}
                </div>
                <div class="form-group">
                  <label class="form-label">Nama Pengirim / Rekening Asal *</label>
                  <input class="input" name="sender_name" value="${esc(a.owner_name)}" required>
                </div>
                <div class="form-group">
                  <label class="form-label">Foto / Screenshot Bukti Transfer (JPG/PNG/WEBP, Maks 5 MB) *</label>
                  <input id="ptProofFile" type="file" name="proof" class="input" accept="image/jpeg,image/png,image/webp" required>
                  <div id="ptProofPreview" style="margin-top:8px;display:none;text-align:center;background:rgba(15,23,42,0.45);padding:8px;border-radius:10px;border:1px dashed var(--border);">
                    <img id="ptProofImg" src="" alt="Preview Bukti Transfer" style="max-height:170px;max-width:100%;border-radius:6px;object-fit:contain;">
                    <div id="ptProofMeta" class="text-muted mono" style="font-size:10.5px;margin-top:4px;"></div>
                  </div>
                </div>
                <div class="form-group">
                  <label class="form-label">Catatan / Jam Transfer</label>
                  <input class="input" name="transfer_note" placeholder="Contoh: Transfer via m-BCA jam 10:15">
                </div>
                <button id="ptSubmitBtn" type="submit" class="btn btn-primary" style="width:100%;height:42px;font-weight:800;">📤 Kirim Pengajuan &amp; Bukti Transfer →</button>
              </form>
            `}
          </div>

          <div style="display:flex;flex-direction:column;gap:14px;">
            <div>
              <div style="font-size:12px;font-weight:800;color:var(--accent);margin-bottom:8px;">⚡ TRANSAKSI TOP-UP PAYMENT GATEWAY (${pgTopups.length})</div>
              <div class="table-wrap">
                <table class="data-table">
                  <thead><tr><th>Ref &amp; Metode</th><th>Saldo / Total</th><th>Status</th><th class="text-right">Aksi</th></tr></thead>
                  <tbody>
                    ${pgTopups.length ? pgTopups.map(p => `
                      <tr>
                        <td>
                          <div class="mono" style="font-weight:700;font-size:11.5px;color:var(--accent);">${esc(p.reference)}</div>
                          <div class="text-muted" style="font-size:11px;">${esc(p.channel_name)} • ${esc(String(p.created_at || '').slice(0, 16))}</div>
                        </td>
                        <td class="mono">
                          <div style="font-weight:800;color:var(--emerald);">${fmtRp(p.amount)}</div>
                          <div class="text-muted" style="font-size:10.5px;">Bayar: ${fmtRp(p.total_pay)}</div>
                        </td>
                        <td><span class="badge ${p.status === 'PAID' ? 'badge-success' : p.status === 'PENDING' ? 'badge-warning' : 'badge-danger'}">${esc(p.status)}</span></td>
                        <td class="text-right" style="white-space:nowrap;">
                          <a class="btn btn-ghost btn-sm" href="${esc(p.checkout_url)}" target="_blank">🔗 Bayar</a>
                          ${p.status === 'PENDING' && pgMode !== 'production' ? `<button type="button" class="btn btn-success btn-sm" onclick="simPosPgTopup('${escJs(p.reference)}')" title="Simulasi PAID (Sandbox)">⚡</button>` : ''}
                        </td>
                      </tr>
                    `).join('') : '<tr><td colspan="4" class="text-center text-muted" style="padding:18px;">Belum ada transaksi Payment Gateway. Buat QRIS/VA di sebelah kiri untuk top-up otomatis!</td></tr>'}
                  </tbody>
                </table>
              </div>
            </div>

            <div>
              <div style="font-size:12px;font-weight:800;color:var(--gold);margin-bottom:8px;">📋 RIWAYAT PENGAJUAN TOP-UP (${topups.length})</div>
              <div class="table-wrap">
                <table class="data-table">
                  <thead><tr><th>No / Tanggal</th><th>Nominal</th><th>Channel</th><th>Status</th></tr></thead>
                  <tbody>
                    ${topups.length ? topups.slice(0, 8).map(t => `
                      <tr>
                        <td><div class="mono" style="font-weight:700;">${esc(t.request_no)}</div><div class="text-muted" style="font-size:11px;">${esc(String(t.created_at || '').slice(0, 16))}</div></td>
                        <td class="mono" style="font-weight:800;color:var(--emerald);">${fmtRp(t.amount)}</td>
                        <td style="font-size:11px;">
                          <div>${esc(t.bank_channel || '-')}</div>
                          ${t.proof_url ? `<button type="button" class="btn btn-ghost btn-sm" style="margin-top:3px;padding:1px 7px;font-size:10px;" onclick="openPosProofModal('${escJs(t.proof_url)}', '${escJs(t.request_no)}')">📷 Bukti TF</button>` : ''}
                        </td>
                        <td>
                          <span class="badge ${t.status === 'approved' ? 'badge-success' : t.status === 'rejected' ? 'badge-danger' : 'badge-warning'}">${esc(String(t.status).toUpperCase())}</span>
                          ${t.status === 'rejected' && t.reject_reason ? `<div class="text-muted" style="font-size:10px;margin-top:2px;">${esc(t.reject_reason)}</div>` : ''}
                        </td>
                      </tr>
                    `).join('') : '<tr><td colspan="4" class="text-center text-muted" style="padding:18px;">Belum ada riwayat top-up.</td></tr>'}
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
      `;

      const pgForm = document.getElementById('posPgTopupForm');
      if (pgForm) {
        const elAmt = document.getElementById('pgAmtInput');
        const elCalc = document.getElementById('pgTopupCalc');
        const recalcPg = () => {
          const amt = Math.max(0, Number(elAmt.value || 0));
          const ch = channels.find(c => c.code === POS.pgChannel) || channels[0];
          if (!ch) { elCalc.innerHTML = 'Channel belum tersedia.'; return; }
          const fee = Math.round(Number(ch.fee_flat || 0) + (amt * (Number(ch.fee_percent || 0) / 100)));
          const tot = (ch.fee_bearer || 'customer') === 'customer' ? (amt + fee) : amt;
          elCalc.innerHTML = `
            <div style="display:flex;justify-content:space-between;"><span>Saldo Deposit Masuk:</span><b class="mono" style="color:var(--emerald);">${fmtRp(amt)}</b></div>
            <div style="display:flex;justify-content:space-between;"><span>Biaya Admin (${esc(ch.name)}):</span><span class="mono">${(ch.fee_bearer || 'customer') === 'customer' ? fmtRp(fee) : 'Rp 0 (Ditanggung ISP)'}</span></div>
            <div style="display:flex;justify-content:space-between;border-top:1px dashed var(--border);margin-top:4px;padding-top:4px;font-size:14px;">
              <b>Total Bayar di ${esc(ch.code)}:</b><b class="mono" style="color:var(--gold);">${fmtRp(tot)}</b>
            </div>
          `;
        };
        elAmt.addEventListener('input', recalcPg);
        pgForm.querySelectorAll('[data-pgamt]').forEach(b => b.addEventListener('click', () => { elAmt.value = b.dataset.pgamt; recalcPg(); }));
        recalcPg();

        pgForm.addEventListener('submit', async (ev) => {
          ev.preventDefault();
          const btn = document.getElementById('pgTopupBtn');
          if (btn) { btn.disabled = true; btn.textContent = '⏳ Membuat QRIS / Virtual Account...'; }
          try {
            const res = await posApi('create_pg_topup', { method: 'POST', body: { amount: Number(elAmt.value || 0), channel_code: POS.pgChannel } });
            POS.activePgTx = res.data;
            posToast(res.message, 'success');
            await refreshPortal();
          } catch (err) {
            posToast(err.message, 'error');
            if (btn) { btn.disabled = false; btn.textContent = '⚡ Buat Pembayaran QRIS / VA Sekarang'; }
          }
        });
      }

      const manForm = document.getElementById('posTopupForm');
      if (manForm) {
        const fileInp = document.getElementById('ptProofFile');
        const prevBox = document.getElementById('ptProofPreview');
        const prevImg = document.getElementById('ptProofImg');
        const prevMeta = document.getElementById('ptProofMeta');

        fileInp?.addEventListener('change', (ev) => {
          const f = ev.target.files?.[0];
          if (!f) {
            if (prevBox) prevBox.style.display = 'none';
            return;
          }
          if (!['image/jpeg', 'image/png', 'image/webp'].includes(f.type)) {
            posToast('Format file harus berupa JPG, PNG, atau WEBP.', 'error');
            ev.target.value = '';
            if (prevBox) prevBox.style.display = 'none';
            return;
          }
          if (f.size > 5 * 1024 * 1024) {
            posToast('Ukuran bukti transfer melebihi batas maksimal 5 MB.', 'error');
            ev.target.value = '';
            if (prevBox) prevBox.style.display = 'none';
            return;
          }
          if (prevImg && prevBox) {
            prevImg.src = URL.createObjectURL(f);
            prevBox.style.display = 'block';
          }
          if (prevMeta) {
            prevMeta.textContent = `${f.name} (${(f.size / 1024).toFixed(0)} KB)`;
          }
        });

        manForm.addEventListener('submit', async (ev) => {
          ev.preventDefault();
          const f = fileInp?.files?.[0];
          if (!f) {
            posToast('Wajib melampirkan foto / screenshot bukti transfer sebelum mengirim pengajuan!', 'error');
            fileInp?.focus();
            return;
          }
          const btn = document.getElementById('ptSubmitBtn');
          if (btn) { btn.disabled = true; btn.textContent = '⏳ Mengunggah Bukti Transfer...'; }
          try {
            const fd = new FormData(ev.target);
            const res = await posApi('request_topup', { method: 'POST', body: fd });
            posToast(res.message, 'success');
            await refreshPortal();
          } catch (err) {
            posToast(err.message, 'error');
            if (btn) { btn.disabled = false; btn.textContent = '📤 Kirim Pengajuan & Bukti Transfer →'; }
          }
        });
      }
    }

    function openPosProofModal(proofUrl, reqNo) {
      if (!proofUrl) return;
      document.getElementById('posModalRoot').innerHTML = `
        <div class="pos-modal-bg" onclick="if(event.target===this)closePosModal()">
          <div class="pos-modal-card" style="max-width:560px;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
              <div style="font-weight:800;font-size:15px;">📷 Bukti Transfer — ${esc(reqNo || '')}</div>
              <button class="btn btn-ghost btn-sm" onclick="closePosModal()">✕</button>
            </div>
            <div style="text-align:center;background:rgba(15,23,42,0.5);padding:10px;border-radius:10px;border:1px solid var(--border);">
              <img src="${esc(proofUrl)}" alt="Bukti Transfer" style="max-height:420px;max-width:100%;border-radius:6px;object-fit:contain;">
            </div>
            <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
              <a class="btn btn-ghost btn-sm" href="${esc(proofUrl)}" target="_blank">🔗 Buka Penuh</a>
              <button class="btn btn-primary btn-sm" onclick="closePosModal()">Tutup</button>
            </div>
          </div>
        </div>
      `;
    }

    function selectPosPgChannel(code) {
      POS.pgChannel = code;
      renderPos();
    }

    async function simPosPgTopup(ref) {
      if (!confirm(`Simulasikan pembayaran LUNAS untuk transaksi ${ref}?\nSaldo deposit Anda akan langsung bertambah otomatis.`)) return;
      try {
        const res = await posApi('sim_pg_topup', { method: 'POST', body: { reference: ref } });
        POS.activePgTx = null;
        posToast(res.message, 'success');
        await refreshPortal();
      } catch (err) { posToast(err.message, 'error'); }
    }

    function renderLedgerRowsHtml(ledger) {
      const q = (POS.lFilter.q || '').toLowerCase();
      const filtered = ledger.filter(t => {
        if (POS.lFilter.type !== 'all' && t.tx_type !== POS.lFilter.type) return false;
        if (q) {
          const hay = `${t.tx_no} ${t.reference_code || ''} ${t.customer_name || ''} ${t.notes || ''}`.toLowerCase();
          if (!hay.includes(q)) return false;
        }
        return true;
      });
      return filtered.length ? filtered.map(t => `
        <tr>
          <td><div class="mono" style="font-weight:700;color:var(--accent);">${esc(t.tx_no)}</div><div class="text-muted" style="font-size:11px;">${esc(String(t.created_at || '').slice(0, 16))}</div></td>
          <td>${txTypeBadge(t.tx_type)}</td>
          <td style="font-size:12px;">
            <div class="mono">${esc(t.reference_code || '-')}</div>
            ${t.customer_name ? `<div>Plg: <b>${esc(t.customer_name)}</b></div>` : ''}
            ${t.notes ? `<div class="text-muted" style="font-size:10.5px;">${esc(t.notes)}</div>` : ''}
          </td>
          <td class="mono" style="color:var(--gold);font-weight:700;">${Number(t.commission_amount || 0) > 0 ? '+' + fmtRp(t.commission_amount) : '-'}</td>
          <td class="mono" style="font-weight:800;color:${t.direction === 'credit' ? 'var(--emerald)' : 'var(--rose)'};">${t.direction === 'credit' ? '+' : '-'} ${fmtRp(t.net_amount)}</td>
          <td class="mono" style="font-weight:700;">${fmtRp(t.balance_after)}</td>
          <td class="text-right" style="white-space:nowrap;">
            ${t.tx_type === 'bill_payment' ? `<a class="btn btn-gold btn-sm" href="print.php?type=biller_receipt&tx_no=${encodeURIComponent(t.tx_no)}" target="_blank">🖨 Struk</a>` : ''}
            ${t.tx_type === 'voucher_purchase' && t.reference_code ? `<a class="btn btn-ghost btn-sm" href="print.php?type=vouchers&batch=${encodeURIComponent(t.reference_code)}&cols=4" target="_blank">🖨 Kartu</a>` : ''}
          </td>
        </tr>
      `).join('') : '<tr><td colspan="7" class="text-center text-muted" style="padding:28px;">Belum ada mutasi transaksi yang cocok.</td></tr>';
    }

    function updatePosLedgerTable() {
      const tb = document.getElementById('posLedgerTbody');
      if (tb) tb.innerHTML = renderLedgerRowsHtml(POS.state?.ledger || []);
    }

    function renderLedgerPos(body, ledger) {
      body.innerHTML = `
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:12px;">
          <input id="plQ" class="input" style="flex:1;min-width:170px;padding:7px 11px;font-size:12.5px;" value="${esc(POS.lFilter.q)}" placeholder="🔍 Cari No Ref, Invoice, Batch, Pelanggan..." oninput="POS.lFilter.q=this.value;updatePosLedgerTable();">
          <select class="input" style="width:auto;padding:7px 11px;font-size:12.5px;" onchange="POS.lFilter.type=this.value;updatePosLedgerTable();">
            <option value="all" ${POS.lFilter.type === 'all' ? 'selected' : ''}>Semua Transaksi (${ledger.length})</option>
            <option value="bill_payment" ${POS.lFilter.type === 'bill_payment' ? 'selected' : ''}>🧾 Bayar Tagihan</option>
            <option value="voucher_purchase" ${POS.lFilter.type === 'voucher_purchase' ? 'selected' : ''}>🎫 Order Voucher</option>
            <option value="topup" ${POS.lFilter.type === 'topup' ? 'selected' : ''}>💳 Top-up Deposit</option>
            <option value="settlement" ${POS.lFilter.type === 'settlement' ? 'selected' : ''}>💵 Setoran Kasbon</option>
          </select>
          <button class="btn btn-gold btn-sm" onclick="exportPosLedgerCsv()">⬇ Ekspor CSV</button>
        </div>

        <div class="table-wrap">
          <table class="data-table">
            <thead><tr><th>No Ref &amp; Waktu</th><th>Transaksi</th><th>Referensi / Pelanggan</th><th>Profit</th><th>Net Mutasi</th><th>Saldo Akhir</th><th class="text-right">Cetak</th></tr></thead>
            <tbody id="posLedgerTbody">${renderLedgerRowsHtml(ledger)}</tbody>
          </table>
        </div>
      `;
    }

    function exportPosLedgerCsv() {
      const rows = POS.state?.ledger || [];
      if (!rows.length) { posToast('Belum ada mutasi untuk diekspor.', 'info'); return; }
      const headers = ['No Ref', 'Tanggal', 'Jenis', 'Arah', 'Referensi', 'Pelanggan', 'Bruto', 'Profit', 'Net Mutasi', 'Saldo Awal', 'Saldo Akhir', 'Catatan'];
      const cell = v => '"' + String(v ?? '').replace(/"/g, '""') + '"';
      const lines = [headers.map(cell).join(',')];
      rows.forEach(r => lines.push([r.tx_no, r.created_at, r.tx_type, r.direction, r.reference_code, r.customer_name, r.gross_amount, r.commission_amount, r.net_amount, r.balance_before, r.balance_after, r.notes].map(cell).join(',')));
      const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = `mutasi_${POS.state?.agent?.code || 'mitra'}_${new Date().toISOString().slice(0, 10)}.csv`;
      a.click();
      posToast(`${rows.length} mutasi diekspor ke CSV.`, 'success');
    }

    <?php if ($isLoggedIn): ?>
      refreshPortal();
    <?php endif; ?>
  </script>
</body>
</html>
