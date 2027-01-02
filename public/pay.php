<?php
/**
 * VizBill — Public Payment Gateway Checkout Page
 * Usage:
 *   pay.php?ref=NXPG-...        (Open existing QRIS / VA checkout)
 *   pay.php?invoice_id=ID       (Let customer choose channel & generate VA/QRIS)
 */
require_once file_exists(__DIR__ . '/app/Core/Bootstrap.php')
    ? __DIR__ . '/app/Core/Bootstrap.php'
    : __DIR__ . '/../app/Core/Bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Services\BillingService;
use App\Services\NotificationService;
use App\Services\PaymentGatewayService;
use App\Services\ResellerService;

$db = Database::getInstance();
$auth = new Auth($db);
$billing = new BillingService($db, new NotificationService($db), $auth);
$resellerSvc = new ResellerService($db, $auth, $billing);
$pg = new PaymentGatewayService($db, $billing, $auth, $resellerSvc);
$st = $pg->getSettings();
$brand = (new \App\Services\BrandingService($db))->getConfig();

$ref = trim((string) ($_GET['ref'] ?? ''));
$invoiceId = (int) ($_GET['invoice_id'] ?? 0);
$tx = $ref !== '' ? $pg->getTransactionByReference($ref) : null;
$inv = null;

if (!$tx && $invoiceId > 0) {
    $inv = $db->queryOne(
        'SELECT i.*, c.full_name, c.customer_code, c.phone, c.area, c.billing_cycle_type, c.payment_mode, c.default_payment_method, c.isolir_time, p.name AS package_name
         FROM invoices i JOIN customers c ON c.id = i.customer_id LEFT JOIN packages p ON p.id = i.package_id
         WHERE i.id = :id',
        [':id' => $invoiceId]
    );
}

$cycleSvc = new \App\Services\SmartBillingCycleService(
    $db,
    $billing,
    new \App\Services\NotificationService($db),
    $auth
);
$cycleRules = $cycleSvc->getRules();
$invPayMode = 'prepaid';
$invCycleType = 'fixed_date';
$invPayMethod = $cycleRules['cycle_default_payment_method'] ?? 'gateway_qris';
$invIsolirTime = $cycleRules['cycle_isolir_time'] ?? '23:59';
if ($inv) {
    if (!empty($inv['payment_mode']) && $inv['payment_mode'] !== 'inherit') {
        $invPayMode = (string) $inv['payment_mode'];
    } else {
        $invPayMode = (string) ($cycleRules['cycle_default_payment_mode'] ?? 'prepaid');
    }
    if (!empty($inv['billing_cycle_type']) && $inv['billing_cycle_type'] !== 'inherit') {
        $invCycleType = (string) $inv['billing_cycle_type'];
    } else {
        $invCycleType = (string) ($cycleRules['cycle_default_type'] ?? 'fixed_date');
    }
    if (!empty($inv['default_payment_method']) && $inv['default_payment_method'] !== 'inherit') {
        $invPayMethod = (string) $inv['default_payment_method'];
    }
    if (!empty($inv['isolir_time'])) {
        $invIsolirTime = (string) $inv['isolir_time'];
    }
}
$invPayMethodLabel = \App\Services\SmartBillingCycleService::paymentMethodLabel($invPayMethod);
$preferredChCode = \App\Services\SmartBillingCycleService::defaultGatewayChannelForMethod($invPayMethod);

$channels = $pg->listChannels(true);
$defaultIdx = 0;
if ($preferredChCode !== null) {
    foreach ($channels as $ci => $crow) {
        if (strcasecmp((string) ($crow['code'] ?? ''), $preferredChCode) === 0) {
            $defaultIdx = $ci;
            break;
        }
    }
}
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$rp = fn($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
?>
<!DOCTYPE html>
<html lang="id" data-theme="light">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Pembayaran Instan — <?= $h($st['isp_name'] ?? 'EXRadius') ?></title>
  <?php if (!empty($brand['effective_favicon'])): ?><link rel="icon" href="<?= $h($brand['effective_favicon']) ?>"><?php endif; ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/css/nexabill.css?v=12.55">
  <script>(function(){document.documentElement.setAttribute('data-theme','light');try{localStorage.setItem('nexabill_theme','light');}catch(_){}})();</script>
  <style>
    .pay-wrap { max-width: 620px; margin: 28px auto 60px; padding: 0 16px; position: relative; z-index: 1; }
    .pay-code-box {
      background: rgba(0,212,255,0.09); border: 1.5px dashed rgba(0,212,255,0.45);
      border-radius: 14px; padding: 16px; text-align: center; margin: 14px 0;
    }
    .pay-code-val { font-family: var(--font-mono); font-size: 24px; font-weight: 800; letter-spacing: 0.08em; color: var(--accent); }
    .channel-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px; margin: 14px 0; }
    .channel-btn {
      padding: 12px 14px; border-radius: 12px; border: 1px solid var(--border-strong);
      background: var(--bg-elevated); color: var(--text-primary); text-align: left; cursor: pointer;
      transition: all 0.16s ease;
    }
    .channel-btn:hover, .channel-btn.selected { border-color: var(--accent); background: var(--accent-soft); }
    .qris-card { background: #fff; color: #0f172a; border-radius: 16px; padding: 18px; text-align: center; max-width: 270px; margin: 14px auto; }
    @media (max-width: 560px) { .channel-grid { grid-template-columns: 1fr; } }
  </style>
</head>
<body>
  <div class="pay-wrap">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:18px;">
      <div class="brand-mark">
        <?= \App\Services\BrandingService::renderAppBrandHtml($brand, 'sidebar', 'Secure Payment Gateway Checkout') ?>
      </div>
      <span class="badge badge-info mono"><?= strtoupper($h($st['pg_active_provider'] ?? 'TRIPAY')) ?> • <?= strtoupper($h($st['pg_mode'] ?? 'SANDBOX')) ?></span>
    </div>

    <?php if (!$tx && !$inv): ?>
      <div class="card" style="text-align:center;padding:42px;">
        <h3 style="margin-top:0;">Link Pembayaran Tidak Ditemukan</h3>
        <p class="text-secondary">Pastikan URL pembayaran benar atau masuk melalui Portal Pelanggan.</p>
        <a class="btn btn-primary" href="portal.php">Buka Portal Pelanggan</a>
      </div>
    <?php elseif ($tx): $isResTopup = !empty($tx['is_reseller_topup']); ?>
      <div class="card" id="txCard">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:16px;gap:12px;">
          <div>
            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:4px;">
              <?php if ($isResTopup): ?>
                <span class="badge badge-info" style="font-size:10.5px;">🏪 TOP-UP DEPOSIT MITRA</span>
              <?php endif; ?>
              <span class="mono text-muted" style="font-size:11.5px;">REF: <?= $h($tx['reference']) ?></span>
            </div>
            <h2 style="margin:3px 0 0;font-size:19px;"><?= $h($tx['channel_name']) ?></h2>
            <div class="text-secondary" style="font-size:12.5px;"><?= $h($tx['full_name']) ?> • <?= $h($tx['invoice_no']) ?></div>
          </div>
          <span class="badge <?= $tx['status'] === 'PAID' ? 'badge-success' : ($tx['status'] === 'PENDING' ? 'badge-warning' : 'badge-danger') ?>" style="font-size:12.5px;padding:6px 12px;">
            <?= $tx['status'] === 'PAID' ? '✓ LUNAS' : $h($tx['status']) ?>
          </span>
        </div>

        <div style="padding:14px 16px;border-radius:12px;background:var(--bg-elevated);margin-bottom:14px;">
          <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:4px;">
            <span class="text-secondary"><?= $isResTopup ? 'Saldo Deposit Masuk (' . $h($tx['customer_code']) . ')' : 'Tagihan Internet (' . $h($tx['package_name']) . ')' ?></span>
            <span class="mono"><?= $rp($tx['amount']) ?></span>
          </div>
          <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:8px;">
            <span class="text-secondary">Biaya Admin Channel</span>
            <span class="mono"><?= $rp($tx['fee_amount']) ?></span>
          </div>
          <div style="display:flex;justify-content:space-between;align-items:center;padding-top:8px;border-top:1px solid var(--border);">
            <b>TOTAL BAYAR</b>
            <span class="mono" style="font-size:22px;font-weight:800;color:var(--emerald);"><?= $rp($tx['total_pay']) ?></span>
          </div>
        </div>

        <?php if ($tx['status'] === 'PAID'): ?>
          <div style="padding:18px;border-radius:14px;background:var(--emerald-soft);border:1px solid rgba(16,185,129,0.35);text-align:center;margin:16px 0;">
            <div style="font-size:18px;font-weight:800;color:var(--emerald);">✓ <?= $isResTopup ? 'Top-up Deposit Berhasil Masuk!' : 'Pembayaran Berhasil Diterima!' ?></div>
            <div class="text-secondary" style="font-size:13px;margin-top:4px;">
              Dibayar pada <?= $h($tx['paid_at']) ?>.
              <?= $isResTopup ? 'Saldo deposit mitra sebesar <b>' . $rp($tx['amount']) . '</b> sudah otomatis dikreditkan ke akun Anda.' : 'Layanan internet Anda sudah aktif otomatis.' ?>
            </div>
            <div style="margin-top:14px;display:flex;justify-content:center;gap:10px;flex-wrap:wrap;">
              <?php if ($isResTopup): ?>
                <a class="btn btn-primary btn-sm" href="reseller.php">← Kembali ke Portal Mitra POS</a>
              <?php else: ?>
                <a class="btn btn-primary btn-sm" href="print.php?type=invoice&invoice_id=<?= (int) $tx['invoice_id'] ?>" target="_blank">Unduh Kuitansi A4</a>
                <a class="btn btn-ghost btn-sm" href="portal.php">Kembali ke Portal</a>
              <?php endif; ?>
            </div>
          </div>
        <?php else: ?>
          <?php if ($tx['channel_code'] === 'QRIS'): ?>
            <div class="qris-card">
              <div style="font-weight:800;font-size:13px;letter-spacing:0.06em;margin-bottom:8px;">QRIS • <?= strtoupper($h($st['isp_name'] ?? 'VIZBILL')) ?></div>
              <svg viewBox="0 0 120 120" width="180" height="180" style="display:block;margin:0 auto;">
                <rect width="120" height="120" fill="#fff"/>
                <rect x="8" y="8" width="28" height="28" fill="none" stroke="#0f172a" stroke-width="5"/><rect x="16" y="16" width="12" height="12" fill="#0f172a"/>
                <rect x="84" y="8" width="28" height="28" fill="none" stroke="#0f172a" stroke-width="5"/><rect x="92" y="16" width="12" height="12" fill="#0f172a"/>
                <rect x="8" y="84" width="28" height="28" fill="none" stroke="#0f172a" stroke-width="5"/><rect x="16" y="92" width="12" height="12" fill="#0f172a"/>
                <rect x="44" y="12" width="8" height="14" fill="#0f172a"/><rect x="58" y="12" width="16" height="8" fill="#0f172a"/>
                <rect x="46" y="46" width="28" height="28" rx="5" fill="#0284c7"/>
                <text x="60" y="64" text-anchor="middle" fill="#fff" font-size="11" font-weight="800">QRIS</text>
                <rect x="12" y="48" width="14" height="8" fill="#0f172a"/><rect x="28" y="60" width="10" height="14" fill="#0f172a"/>
                <rect x="84" y="48" width="24" height="8" fill="#0f172a"/><rect x="84" y="64" width="12" height="12" fill="#0f172a"/>
                <rect x="48" y="86" width="12" height="22" fill="#0f172a"/><rect x="68" y="86" width="10" height="10" fill="#0f172a"/>
                <rect x="86" y="86" width="22" height="22" fill="#0f172a"/>
              </svg>
              <div style="font-size:11px;color:#475569;margin-top:8px;">Batas Waktu: <b><?= $h($tx['expired_at']) ?></b></div>
            </div>
          <?php else: ?>
            <div class="pay-code-box">
              <div class="text-muted" style="font-size:11.5px;margin-bottom:4px;">NOMOR VIRTUAL ACCOUNT / KODE BAYAR</div>
              <div class="pay-code-val" id="payCodeVal"><?= $h($tx['pay_code']) ?></div>
              <div style="margin-top:10px;display:flex;justify-content:center;gap:10px;align-items:center;">
                <button class="btn btn-ghost btn-sm" onclick="navigator.clipboard.writeText('<?= $h($tx['pay_code']) ?>'); alert('Kode bayar disalin!');">📋 Salin Nomor</button>
                <span class="text-muted" style="font-size:11.5px;">Batas: <?= $h($tx['expired_at']) ?></span>
              </div>
            </div>
          <?php endif; ?>

          <div style="margin:16px 0;">
            <div style="font-weight:700;font-size:13px;margin-bottom:6px;">Panduan Pembayaran:</div>
            <ol style="margin:0;padding-left:18px;font-size:12.5px;color:var(--text-secondary);">
              <?php foreach (($tx['instructions'] ?? []) as $step): ?>
                <li style="margin-bottom:4px;"><?= $h($step) ?></li>
              <?php endforeach; ?>
            </ol>
          </div>

          <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:18px;">
            <?php if (strtolower(trim((string) ($st['pg_mode'] ?? 'sandbox'))) === 'sandbox'): ?>
              <button class="btn btn-emerald" style="flex:1;padding:12px;" onclick="simPay('<?= $h($tx['reference']) ?>')">
                ⚡ Simulasikan Pembayaran Lunas (Sandbox)
              </button>
            <?php endif; ?>
            <button class="btn btn-ghost" style="<?= strtolower(trim((string) ($st['pg_mode'] ?? 'sandbox'))) === 'sandbox' ? '' : 'flex:1;padding:12px;' ?>" onclick="location.reload()">⟳ Cek Status Pembayaran</button>
          </div>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div class="card">
        <?php $remInv = max(0, (float) $inv['total_amount'] - (float) ($inv['paid_amount'] ?? 0)); ?>
        <div style="margin-bottom:14px;">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
            <span class="mono text-muted" style="font-size:12px;"><?= $h($inv['invoice_no']) ?> • Periode <?= $h($inv['billing_period']) ?></span>
            <div style="display:flex;gap:5px;flex-wrap:wrap;">
              <span class="badge badge-info" style="font-size:10px;"><?= $invPayMode === 'postpaid' ? 'Pasca Bayar' : 'Prabayar' ?> • <?= $invCycleType === 'anniversary' ? 'Anniversary' : 'Kalender Serentak' ?></span>
              <?php if (!empty($inv['is_prorata'])): ?><span class="badge badge-success" style="font-size:10px;">Pro-Rata</span><?php endif; ?>
              <?php if ((float) ($inv['installation_fee'] ?? 0) > 0): ?><span class="badge badge-warning" style="font-size:10px;">+ Biaya PSB</span><?php endif; ?>
            </div>
          </div>
          <h2 style="margin:3px 0;font-size:19px;"><?= $h($inv['full_name']) ?></h2>
          <div style="font-size:24px;font-weight:800;color:var(--accent);margin-top:4px;"><?= $rp($remInv) ?></div>
          <div class="text-muted" style="font-size:11.5px;margin-top:3px;">Jatuh Tempo: <b class="mono"><?= $h($inv['due_date'] ?? '-') ?></b> (<?= $h($invIsolirTime) ?> WIB) • Aturan: <b><?= $h($invPayMethodLabel) ?></b></div>
          <?php if ((float) ($inv['paid_amount'] ?? 0) > 0): ?>
            <div class="text-muted" style="font-size:12px;margin-top:2px;">Sisa tagihan dari total <?= $rp($inv['total_amount']) ?> (Sudah dibayar: <?= $rp($inv['paid_amount']) ?>)</div>
          <?php endif; ?>
        </div>
        <div style="padding:11px 13px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12.5px;margin-bottom:14px;">
          <div style="display:flex;justify-content:space-between;margin-bottom:3px;">
            <span class="text-secondary">Paket <?= $h($inv['package_name'] ?? 'Internet') ?><?= !empty($inv['is_prorata']) ? ' (Pro-Rata)' : '' ?></span>
            <span class="mono"><?= $rp($inv['subtotal'] ?? 0) ?></span>
          </div>
          <?php if ((float) ($inv['installation_fee'] ?? 0) > 0): ?>
            <div style="display:flex;justify-content:space-between;margin-bottom:3px;">
              <span class="text-secondary">Biaya Pasang Baru (PSB)</span>
              <span class="mono"><?= $rp($inv['installation_fee']) ?></span>
            </div>
          <?php endif; ?>
          <?php if ((float) ($inv['tax_amount'] ?? 0) > 0): ?>
            <div style="display:flex;justify-content:space-between;margin-bottom:3px;">
              <span class="text-secondary">PPN</span>
              <span class="mono"><?= $rp($inv['tax_amount']) ?></span>
            </div>
          <?php endif; ?>
          <?php if ((float) ($inv['unique_code'] ?? 0) > 0): ?>
            <div style="display:flex;justify-content:space-between;">
              <span class="text-secondary">Kode Unik Transfer</span>
              <span class="mono">+ <?= $rp($inv['unique_code']) ?></span>
            </div>
          <?php endif; ?>
        </div>
        <?php if ($invPayMethod === 'manual_transfer'): ?>
          <div style="padding:10px 12px;border-radius:10px;background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.32);font-size:12px;margin-bottom:12px;">
            🏦 <b>Aturan Pelanggan: Transfer Bank Manual (+Kode Unik)</b> — Anda dapat mentransfer tepat <b><?= $rp($remInv) ?></b> ke rekening resmi <?= $h($st['bank_primary'] ?? 'Perusahaan') ?> atau langsung bayar instan lewat QRIS/VA di bawah.
          </div>
        <?php endif; ?>
        <div style="font-weight:700;font-size:13px;">Pilih Metode Pembayaran Otomatis:</div>
        <div class="channel-grid">
          <?php foreach ($channels as $idx => $ch): $isPick = ($idx === $defaultIdx); ?>
            <button type="button" class="channel-btn <?= $isPick ? 'selected' : '' ?>" data-code="<?= $h($ch['code']) ?>" onclick="selectCh(this)">
              <div style="display:flex;justify-content:space-between;align-items:center;gap:4px;">
                <span style="font-weight:700;font-size:13px;"><?= $h($ch['name']) ?></span>
                <?php if ($preferredChCode !== null && strcasecmp((string) ($ch['code'] ?? ''), $preferredChCode) === 0): ?>
                  <span class="badge badge-success" style="font-size:9px;padding:1px 5px;">Aturan</span>
                <?php endif; ?>
              </div>
              <div class="text-muted" style="font-size:11px;"><?= $h($ch['channel_group']) ?> • Fee <?= $ch['fee_flat'] > 0 ? $rp($ch['fee_flat']) : '' ?><?= $ch['fee_percent'] > 0 ? ($ch['fee_flat'] > 0 ? ' + ' : '') . $ch['fee_percent'] . '%' : '' ?></div>
            </button>
          <?php endforeach; ?>
        </div>
        <button class="btn btn-primary" style="width:100%;padding:12px;font-size:14px;" onclick="createCheckout(<?= (int) $inv['id'] ?>)">
          Lanjutkan ke Pembayaran →
        </button>
      </div>
    <?php endif; ?>
  </div>

  <script>
    let chosenCode = '<?= $h($channels[$defaultIdx]['code'] ?? ($channels[0]['code'] ?? 'QRIS')) ?>';
    function selectCh(el) {
      document.querySelectorAll('.channel-btn').forEach(b => b.classList.remove('selected'));
      el.classList.add('selected');
      chosenCode = el.getAttribute('data-code');
    }
    async function createCheckout(invoiceId) {
      const res = await fetch('api.php?action=pg_public_create', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ invoice_id: invoiceId, channel_code: chosenCode })
      });
      const j = await res.json();
      if (!j.success) return alert(j.message);
      window.location.href = 'pay.php?ref=' + encodeURIComponent(j.data.reference);
    }
    async function simPay(ref) {
      const res = await fetch('api.php?action=pg_public_simulate', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ reference: ref })
      });
      const j = await res.json();
      alert(j.message || 'Selesai');
      location.reload();
    }
  </script>
</body>
</html>
