<?php
/**
 * VizBill — Executive Print Engine
 * Supports:
 *  - ?type=invoice&invoice_id=ID  (A4 Corporate Invoice / Receipt)
 *  - ?type=thermal&invoice_id=ID  (58mm/80mm POS Thermal Receipt)
 *  - ?type=vouchers&batch=CODE    (Cut-ready Hotspot Voucher Cards)
 */
require_once file_exists(__DIR__ . '/app/Core/Bootstrap.php')
    ? __DIR__ . '/app/Core/Bootstrap.php'
    : __DIR__ . '/../app/Core/Bootstrap.php';

use App\Core\Database;
use App\Services\BrandingService;

$db = Database::getInstance();
$brandSvc = new BrandingService($db);
$brand = $brandSvc->getConfig();
$st = $brand;

$type = $_GET['type'] ?? 'invoice';
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$rp = fn($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');

$invLogoUrl = trim((string) ($brand['effective_invoice_logo'] ?? ''));
$invLogoSrc = $invLogoUrl !== '' ? $invLogoUrl . (($brand['invoice_logo_version'] ?? '') !== '' ? '?t=' . $brand['invoice_logo_version'] : '') : '';
$invLogoTone = $brand['invoice_logo_tone'] ?? 'balanced';
$invLogoHeight = max(16, min(180, (int) ($brand['invoice_logo_height'] ?? 56)));
$invLogoPos = in_array($brand['invoice_logo_position'] ?? 'left', ['left', 'top', 'center'], true) ? $brand['invoice_logo_position'] : 'left';
$invShowName = ($brand['invoice_show_name_with_logo'] ?? '1') === '1';
$invAccent = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($brand['invoice_accent_color'] ?? '')) ? $brand['invoice_accent_color'] : '#0284c7';
$defaultTpl = in_array($brand['invoice_template'] ?? 'modern', BrandingService::INVOICE_TEMPLATES, true) ? $brand['invoice_template'] : 'modern';
$reqTpl = trim((string) ($_GET['tpl'] ?? ''));
$invTemplate = in_array($reqTpl, BrandingService::INVOICE_TEMPLATES, true) ? $reqTpl : $defaultTpl;
$wmEnabled = ($brand['invoice_watermark_enabled'] ?? '1') === '1' && $invLogoSrc !== '';
$wmOpacity = max(2, min(25, (int) ($brand['invoice_watermark_opacity'] ?? 6))) / 100;
$stampLunas = ($brand['invoice_stamp_lunas'] ?? '1') === '1';
$thermalLogo = ($brand['thermal_show_logo'] ?? '1') === '1' && $invLogoSrc !== '';
$voucherLogo = ($brand['voucher_show_logo'] ?? '1') === '1' && $invLogoSrc !== '';

$renderPrintBrandBlock = function (bool $includeNpwp = true, bool $darkBanner = false) use ($st, $h, $invLogoSrc, $invLogoTone, $invLogoHeight, $invLogoPos, $invShowName): string {
    $name = $st['isp_name'] ?? 'VizBill';
    $legal = $st['isp_legal_name'] ?? '';
    $npwp = $st['isp_npwp'] ?? '';
    $addr = $st['isp_address'] ?? '';
    $phone = $st['isp_phone'] ?? '';

    $metaLine = $legal;
    if ($includeNpwp && $npwp !== '') {
        $metaLine .= ($metaLine !== '' ? ' • ' : '') . 'NPWP: ' . $npwp;
    }
    $addrLine = $addr . ($phone !== '' && !$includeNpwp ? ' • Telp: ' . $phone : '');

    $cTitle = $darkBanner ? '#ffffff' : '#0f172a';
    $cMeta  = $darkBanner ? 'rgba(255,255,255,0.86)' : '#475569';
    $cAddr  = $darkBanner ? 'rgba(255,255,255,0.72)' : '#64748b';

    $textHtml = '<div style="min-width:0;">'
        . ($invShowName || $invLogoSrc === '' ? '<div style="font-size:22px;font-weight:800;color:' . $cTitle . ';letter-spacing:-0.02em;line-height:1.15;">' . $h($name) . '</div>' : '')
        . ($metaLine !== '' ? '<div style="font-size:12px;color:' . $cMeta . ';margin-top:3px;">' . $h($metaLine) . '</div>' : '')
        . ($addrLine !== '' ? '<div style="font-size:11.5px;color:' . $cAddr . ';max-width:420px;margin-top:2px;">' . $h($addrLine) . '</div>' : '')
        . '</div>';

    if ($invLogoSrc === '') {
        return $textHtml;
    }

    // Because darkBanner also uses a white logo pill or white paper, adapt light-toned logos so they never turn invisible
    $logoFilter = $invLogoTone === 'light' ? 'filter:invert(1) hue-rotate(180deg) brightness(0.88) contrast(1.12);' : '';
    $logoWrapStyle = $darkBanner
        ? 'background:rgba(255,255,255,0.95);padding:5px 10px;border-radius:10px;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;'
        : 'display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;';
    $invMaxW = $invLogoPos === 'left'
        ? max(300, min(480, (int) round($invLogoHeight * 5.2)))
        : max(420, min(680, (int) round($invLogoHeight * 5.5)));
    $imgHtml = '<div style="' . $logoWrapStyle . '"><img src="' . $h($invLogoSrc) . '" alt="' . $h($name) . '" style="height:' . $invLogoHeight . 'px;max-width:' . $invMaxW . 'px;width:auto;object-fit:contain;display:block;' . $logoFilter . '"></div>';

    if ($invLogoPos === 'top') {
        return '<div style="display:flex;flex-direction:column;gap:8px;align-items:flex-start;">' . $imgHtml . $textHtml . '</div>';
    }
    if ($invLogoPos === 'center') {
        return '<div style="display:flex;flex-direction:column;gap:6px;align-items:center;text-align:center;width:100%;">' . $imgHtml . $textHtml . '</div>';
    }
    return '<div style="display:flex;align-items:center;gap:14px;">' . $imgHtml . $textHtml . '</div>';
};

$renderWatermarkHtml = function () use ($wmEnabled, $invLogoSrc, $wmOpacity, $h): string {
    if (!$wmEnabled) {
        return '';
    }
    return '<div style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;pointer-events:none;z-index:0;overflow:hidden;">'
        . '<img src="' . $h($invLogoSrc) . '" alt="" style="width:360px;max-width:65%;max-height:360px;object-fit:contain;opacity:' . number_format($wmOpacity, 3, '.', '') . ';transform:rotate(-20deg);filter:grayscale(40%);">'
        . '</div>';
};

if ($type === 'reseller_bill') {
    $rbId = (int) ($_GET['id'] ?? 0);
    $svc = new \App\Services\ResellerBillingService($db, new \App\Core\Auth($db));
    $rb = $svc->getBillDetail($rbId);
    if (!$rb) {
        http_response_code(404);
        echo 'Tagihan kasbon reseller tidak ditemukan.';
        exit;
    }
    $tot = (float) $rb['total_amount'];
    $paid = (float) $rb['paid_amount'];
    $rem = max(0.0, $tot - $paid);
    $isPaid = $rb['status'] === 'paid' || $rem <= 0.01;
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <title>Tagihan <?= $h($rb['bill_no']) ?> — <?= $h($rb['reseller_name']) ?></title>
  <style>
    body { font-family: 'Plus Jakarta Sans', 'Inter', system-ui, sans-serif; background:#f1f5f9; color:#0f172a; margin:0; padding:24px; }
    .sheet { max-width:680px; margin:0 auto; background:#fff; border-radius:14px; padding:28px; box-shadow:0 12px 32px rgba(15,23,42,0.1); position:relative; overflow:hidden; }
    .top { display:flex; justify-content:space-between; align-items:flex-start; gap:16px; border-bottom:2px solid #e2e8f0; padding-bottom:16px; margin-bottom:18px; }
    .badge { display:inline-block; padding:4px 12px; border-radius:99px; font-weight:800; font-size:12px; }
    .badge-paid { background:#dcfce7; color:#15803d; }
    .badge-unpaid { background:#fee2e2; color:#b91c1c; }
    .grid { display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:18px; font-size:13px; }
    .box { background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:12px 14px; }
    table { width:100%; border-collapse:collapse; font-size:13px; margin-bottom:16px; }
    th, td { padding:10px 12px; border-bottom:1px solid #e2e8f0; text-align:left; }
    th { background:#f8fafc; font-size:11px; text-transform:uppercase; color:#475569; }
    .right { text-align:right; }
    .noprint { margin-bottom:16px; display:flex; gap:10px; justify-content:flex-end; max-width:680px; margin-inline:auto; }
    .btn { padding:8px 16px; border:0; border-radius:8px; cursor:pointer; font-weight:700; background:#2563eb; color:#fff; }
    @media print { body { background:#fff; padding:0; } .noprint { display:none; } .sheet { box-shadow:none; } }
  </style>
</head>
<body>
  <div class="noprint"><button class="btn" onclick="window.print()">🖨 Cetak / Simpan PDF</button></div>
  <div class="sheet">
    <?= $renderWatermarkHtml() ?>
    <div class="top">
      <div><?= $renderPrintBrandBlock(false, false) ?></div>
      <div style="text-align:right;">
        <div style="font-size:18px;font-weight:800;"><?= ($rb['bill_type'] ?? '') === 'topup_credit' ? 'TAGIHAN ISI SALDO KASBON' : (($rb['bill_type'] ?? '') === 'konsinyasi' ? 'TAGIHAN KONSINYASI RESELLER' : 'TAGIHAN KASBON RESELLER') ?></div>
        <div style="font-family:'JetBrains Mono',Consolas,monospace;font-weight:700;color:<?= $h($invAccent) ?>;"><?= $h($rb['bill_no']) ?></div>
        <div style="margin-top:6px;"><span class="badge <?= $isPaid ? 'badge-paid' : 'badge-unpaid' ?>"><?= $isPaid ? '✓ LUNAS' : ($rb['status'] === 'partial' ? 'BAYAR SEBAGIAN' : 'BELUM LUNAS') ?></span></div>
      </div>
    </div>
    <div class="grid">
      <div class="box">
        <div style="font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;">Reseller / Mitra</div>
        <div style="font-size:15px;font-weight:800;margin-top:3px;"><?= $h($rb['reseller_name']) ?></div>
        <div style="color:#475569;font-size:12px;">Telp: <?= $h($rb['reseller_phone'] ?: '-') ?> • Wilayah: <?= $h($rb['area'] ?: ($rb['pop_name'] ?? '-')) ?></div>
      </div>
      <div class="box">
        <div style="font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;">Info Tagihan</div>
        <div>Penagih / PIC: <b><?= $h($rb['collector_name'] ?: 'Admin') ?></b></div>
        <div>Tgl Order: <b><?= $h($rb['order_date']) ?></b> • Jatuh Tempo: <b><?= $h($rb['due_date']) ?></b></div>
        <?php if (!empty($rb['batch_code'])): ?><div>Batch: <span style="font-family:'JetBrains Mono',Consolas,monospace;"><?= $h($rb['batch_code']) ?></span> (<?= (int) $rb['voucher_count'] ?> vcr)</div><?php endif; ?>
      </div>
    </div>
    <table>
      <thead><tr><th>Rincian Tagihan</th><th>Tipe</th><th class="right">Nominal</th></tr></thead>
      <tbody>
        <tr>
          <td><b><?= $h($rb['package_name'] ?: 'Deposit Voucher Reseller') ?></b><div style="font-size:11.5px;color:#64748b;"><?= $h($rb['notes'] ?: '-') ?></div></td>
          <td><?= $h(strtoupper((string) $rb['bill_type'])) ?></td>
          <td class="right" style="font-family:'JetBrains Mono',Consolas,monospace;font-weight:700;"><?= $rp($tot) ?></td>
        </tr>
        <tr><td colspan="2" class="right">Sudah Dibayar</td><td class="right" style="color:#15803d;font-family:'JetBrains Mono',Consolas,monospace;font-weight:700;">-<?= $rp($paid) ?></td></tr>
        <tr><td colspan="2" class="right" style="font-weight:800;font-size:14px;">SISA KASBON</td><td class="right" style="color:#1d4ed8;font-family:'JetBrains Mono',Consolas,monospace;font-weight:900;font-size:15px;"><?= $rp($rem) ?></td></tr>
      </tbody>
    </table>
    <?php if (!empty($rb['payments'])): ?>
      <div style="font-size:12px;font-weight:800;margin-bottom:6px;text-transform:uppercase;color:#475569;">Riwayat Setoran</div>
      <table>
        <thead><tr><th>No. Kwitansi</th><th>Tanggal</th><th>Metode</th><th>Penagih</th><th class="right">Jumlah</th></tr></thead>
        <tbody>
          <?php foreach ($rb['payments'] as $pm): ?>
          <tr>
            <td style="font-family:'JetBrains Mono',Consolas,monospace;"><?= $h($pm['payment_no']) ?></td>
            <td><?= $h(substr((string) $pm['paid_at'], 0, 16)) ?></td>
            <td><?= $h($pm['payment_method']) ?></td>
            <td><?= $h($pm['collector_name']) ?></td>
            <td class="right" style="font-family:'JetBrains Mono',Consolas,monospace;font-weight:700;"><?= $rp($pm['amount']) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
    <div style="display:flex;justify-content:space-between;margin-top:28px;font-size:12.5px;text-align:center;">
      <div style="width:200px;"><div>Reseller,</div><div style="height:50px;"></div><b><?= $h($rb['reseller_name']) ?></b></div>
      <div style="width:200px;"><div>Penagih / Finance,</div><div style="height:50px;"></div><b><?= $h($rb['collector_name'] ?: 'Admin') ?></b></div>
    </div>
  </div>
</body>
</html>
<?php
    exit;
}

if ($type === 'saas_finance') {
    $ctx = \App\Core\TenantContext::current();
    if (empty($ctx['is_landlord'])) {
        http_response_code(403);
        echo 'Akses ditolak: Laporan keuangan bisnis SaaS khusus Owner Platform.';
        exit;
    }
    $saasSvc = new \App\Services\SaasService();
    $data = $saasSvc->getFinanceOverview([
        'period'    => $_GET['period'] ?? date('Y-m'),
        'year'      => $_GET['year'] ?? date('Y'),
        'direction' => $_GET['direction'] ?? 'all',
        'category'  => $_GET['category'] ?? 'all',
        'q'         => $_GET['q'] ?? '',
    ]);
    $s = $data['summary'] ?? [];
    $f = $data['filters'] ?? [];
    $rows = $data['ledger'] ?? [];
    $series = $data['monthly_series'] ?? [];
    $autoPrint = ($_GET['autoprint'] ?? '') === '1';
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <title>Laporan Keuangan &amp; Laba Rugi Sewa SaaS — <?= $h($st['isp_name'] ?? 'VizBill') ?></title>
  <style>
    body { font-family:'Plus Jakarta Sans','Inter',system-ui,sans-serif; background:#f1f5f9; color:#0f172a; margin:0; padding:20px; }
    .sheet { max-width:1100px; margin:0 auto; background:#fff; border-radius:12px; padding:26px; box-shadow:0 8px 26px rgba(15,23,42,0.08); }
    .kpis { display:grid; grid-template-columns:repeat(4,1fr); gap:10px; margin:14px 0; }
    .kpi { border:1px solid #cbd5e1; border-radius:8px; padding:10px 12px; background:#f8fafc; }
    .kpi-lbl { font-size:10px; font-weight:700; color:#475569; text-transform:uppercase; }
    .kpi-val { font-size:15px; font-weight:800; font-family:'JetBrains Mono',Consolas,monospace; margin-top:4px; }
    table { width:100%; border-collapse:collapse; font-size:11px; margin-top:10px; }
    th, td { padding:6px 8px; border:1px solid #cbd5e1; text-align:left; vertical-align:top; }
    th { background:#f8fafc; font-weight:700; text-transform:uppercase; font-size:9.5px; }
    .right { text-align:right; }
    .mono { font-family:'JetBrains Mono',Consolas,monospace; }
    .noprint { max-width:1100px; margin:0 auto 12px; display:flex; justify-content:flex-end; gap:8px; }
    .btn { padding:8px 14px; border:0; border-radius:8px; cursor:pointer; font-weight:700; background:#2563eb; color:#fff; }
    @media print { body { background:#fff; padding:0; } .noprint { display:none; } .sheet { box-shadow:none; } }
  </style>
</head>
<body<?= $autoPrint ? ' onload="window.print()"' : '' ?>>
  <div class="noprint"><button class="btn" onclick="window.print()">🖨 Cetak / Save PDF</button></div>
  <div class="sheet">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #cbd5e1;padding-bottom:12px;">
      <div><?= $renderPrintBrandBlock(true, false) ?></div>
      <div style="text-align:right;">
        <div style="font-size:17px;font-weight:800;">LAPORAN KEUANGAN &amp; LABA RUGI PENYEWAAN SAAS</div>
        <div style="font-size:12px;color:#475569;">Periode: <b><?= $h(($f['period'] ?? 'all') === 'all' ? 'Semua Periode' : $f['period']) ?></b> • Dicetak: <?= date('d M Y H:i') ?></div>
      </div>
    </div>
    <div class="kpis">
      <div class="kpi"><div class="kpi-lbl">Saldo Kas Bersih SaaS</div><div class="kpi-val" style="color:#4f46e5;"><?= $rp($s['all_time_balance'] ?? 0) ?></div></div>
      <div class="kpi"><div class="kpi-lbl">Pemasukan Sewa Periode</div><div class="kpi-val" style="color:#059669;">+<?= $rp($s['period_in'] ?? 0) ?></div></div>
      <div class="kpi"><div class="kpi-lbl">Biaya Server &amp; Ops SaaS</div><div class="kpi-val" style="color:#b91c1c;">-<?= $rp($s['period_out'] ?? 0) ?></div></div>
      <div class="kpi"><div class="kpi-lbl">Laba Bersih Aktual</div><div class="kpi-val" style="color:<?= ($s['net_profit'] ?? 0) >= 0 ? '#059669' : '#b91c1c' ?>;"><?= $rp($s['net_profit'] ?? 0) ?> (<?= $h($s['margin_pct'] ?? 0) ?>%)</div></div>
    </div>
    <h3 style="font-size:13px;margin:14px 0 4px;">1. Rekap Laba Rugi Bulanan Tahun <?= $h($f['year'] ?? date('Y')) ?></h3>
    <table>
      <thead><tr><th>Bulan</th><th class="right">Inv Lunas</th><th class="right">Pemasukan (+)</th><th class="right">Pengeluaran (-)</th><th class="right">Laba Bersih</th></tr></thead>
      <tbody>
        <?php foreach ($series as $m): ?>
        <tr>
          <td class="mono"><?= $h($m['ym']) ?> (<?= $h($m['label']) ?>)</td>
          <td class="right mono"><?= (int) $m['paid_count'] ?></td>
          <td class="right mono" style="color:#059669;"><?= $rp($m['in']) ?></td>
          <td class="right mono" style="color:#b91c1c;"><?= $rp($m['out']) ?></td>
          <td class="right mono" style="font-weight:800;color:<?= $m['profit'] >= 0 ? '#059669' : '#b91c1c' ?>;"><?= $rp($m['profit']) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <h3 style="font-size:13px;margin:16px 0 4px;">2. Buku Kas &amp; Mutasi Keuangan Sewa SaaS</h3>
    <table>
      <thead><tr><th>Tanggal</th><th>No. Entri</th><th>Kategori</th><th>Uraian</th><th>Metode</th><th class="right">Masuk (+)</th><th class="right">Keluar (-)</th><th class="right">Saldo Berjalan</th></tr></thead>
      <tbody>
        <?php foreach ($rows as $r): $isIn = ($r['direction'] ?? 'in') === 'in'; ?>
        <tr>
          <td class="mono"><?= $h($r['tx_date']) ?></td>
          <td class="mono"><?= $h($r['entry_no']) ?></td>
          <td><?= $h($r['category']) ?></td>
          <td><?= $h($r['title']) ?></td>
          <td><?= $h($r['method']) ?></td>
          <td class="right mono" style="color:#059669;"><?= $isIn ? $rp($r['amount']) : '-' ?></td>
          <td class="right mono" style="color:#b91c1c;"><?= !$isIn ? $rp($r['amount']) : '-' ?></td>
          <td class="right mono" style="font-weight:800;"><?= $rp($r['running_balance'] ?? 0) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</body>
</html>
<?php
    exit;
}

if ($type === 'tax_report') {
    $c = \App\Core\Container::bootDefault();
    /** @var \App\Controllers\BillingController $billCtrl */
    $billCtrl = $c->get('billCtrl');
    $popScope = !empty($_GET['pop_id']) ? (int) $_GET['pop_id'] : null;
    $data = $billCtrl->getTaxReportData($popScope, [
        'scope'      => $_GET['scope'] ?? 'month',
        'period'     => $_GET['period'] ?? date('Y-m'),
        'year'       => $_GET['year'] ?? date('Y'),
        'quarter'    => $_GET['quarter'] ?? '',
        'date_from'  => $_GET['date_from'] ?? '',
        'date_to'    => $_GET['date_to'] ?? '',
        'basis'      => $_GET['basis'] ?? '',
        'pop_filter' => $_GET['pop_filter'] ?? 'all',
        'q'          => $_GET['q'] ?? '',
    ]);
    $cfg = $data['config'] ?? [];
    $win = $data['window'] ?? [];
    $s = $data['summary'] ?? [];
    $series = $data['monthly_series'] ?? [];
    $entries = $data['entries'] ?? [];
    $autoPrint = ($_GET['autoprint'] ?? '') === '1';
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <title>Laporan PPN, BHP &amp; USO — <?= $h($cfg['isp_legal_name'] ?? ($st['isp_name'] ?? 'VizBill')) ?></title>
  <style>
    body { font-family:'Plus Jakarta Sans','Inter',system-ui,sans-serif; background:#f1f5f9; color:#0f172a; margin:0; padding:20px; }
    .sheet { max-width:1100px; margin:0 auto; background:#fff; border-radius:12px; padding:26px; box-shadow:0 8px 26px rgba(15,23,42,0.08); }
    .kpis { display:grid; grid-template-columns:repeat(4,1fr); gap:10px; margin:14px 0; }
    .kpi { border:1px solid #cbd5e1; border-radius:8px; padding:10px 12px; background:#f8fafc; }
    .kpi-lbl { font-size:10px; font-weight:700; color:#475569; text-transform:uppercase; }
    .kpi-val { font-size:15px; font-weight:800; font-family:'JetBrains Mono',Consolas,monospace; margin-top:4px; }
    table { width:100%; border-collapse:collapse; font-size:11px; margin-top:10px; }
    th, td { padding:6px 8px; border:1px solid #cbd5e1; text-align:left; vertical-align:top; }
    th { background:#f8fafc; font-weight:700; text-transform:uppercase; font-size:9.5px; }
    .right { text-align:right; }
    .mono { font-family:'JetBrains Mono',Consolas,monospace; }
    .sec-title { font-size:13px; font-weight:800; margin:16px 0 6px; color:#0f172a; border-left:3px solid #4f46e5; padding-left:8px; }
    .noprint { max-width:1100px; margin:0 auto 12px; display:flex; justify-content:flex-end; gap:8px; }
    .btn { padding:8px 14px; border:0; border-radius:8px; cursor:pointer; font-weight:700; background:#2563eb; color:#fff; }
    @media print { body { background:#fff; padding:0; } .noprint { display:none; } .sheet { box-shadow:none; } }
  </style>
</head>
<body<?= $autoPrint ? ' onload="window.print()"' : '' ?>>
  <div class="noprint"><button class="btn" onclick="window.print()">🖨 Cetak / Save PDF</button></div>
  <div class="sheet">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #cbd5e1;padding-bottom:12px;">
      <div><?= $renderPrintBrandBlock(true, false) ?></div>
      <div style="text-align:right;">
        <div style="font-size:17px;font-weight:800;">LAPORAN KEWAJIBAN PPN, BHP TELEKOMUNIKASI &amp; USO</div>
        <div style="font-size:12px;color:#475569;">Periode: <b><?= $h($win['label'] ?? '') ?></b> (<?= $h($win['date_from'] ?? '') ?> s/d <?= $h($win['date_to'] ?? '') ?>)</div>
        <div style="font-size:11px;color:#64748b;">Basis Pengakuan: <b><?= ($data['basis'] ?? 'cash') === 'accrual' ? 'Accrual (Invoice Terbit)' : 'Cash (Dana Diterima Lunas)' ?></b> • Dicetak: <?= date('d M Y H:i') ?></div>
      </div>
    </div>

    <div class="kpis">
      <div class="kpi"><div class="kpi-lbl">PPN Kurang / (Lebih) Bayar</div><div class="kpi-val" style="color:#4f46e5;"><?= $rp($s['ppn_net_due'] ?? 0) ?></div><div style="font-size:10px;color:#64748b;">Keluaran <?= $rp($s['ppn_keluaran'] ?? 0) ?> − Masukan <?= $rp($s['ppn_masukan'] ?? 0) ?></div></div>
      <div class="kpi"><div class="kpi-lbl">BHP Telekomunikasi (<?= $h($cfg['bhp_rate'] ?? 0.5) ?>%)</div><div class="kpi-val" style="color:#0284c7;"><?= $rp($s['bhp_due'] ?? 0) ?></div><div style="font-size:10px;color:#64748b;">Sisa blm setor: <?= $rp($s['bhp_unpaid'] ?? 0) ?></div></div>
      <div class="kpi"><div class="kpi-lbl">Kontribusi USO / KPU (<?= $h($cfg['uso_rate'] ?? 1.25) ?>%)</div><div class="kpi-val" style="color:#059669;"><?= $rp($s['uso_due'] ?? 0) ?></div><div style="font-size:10px;color:#64748b;">Sisa blm setor: <?= $rp($s['uso_unpaid'] ?? 0) ?></div></div>
      <div class="kpi"><div class="kpi-lbl">Total Sisa Kewajiban</div><div class="kpi-val" style="color:#b91c1c;"><?= $rp($s['total_remaining_all'] ?? 0) ?></div><div style="font-size:10px;color:#64748b;">Sudah disetor: <?= $rp($s['total_paid_all'] ?? 0) ?></div></div>
    </div>

    <div class="sec-title">1. Kertas Kerja Perhitungan PPN, BHP &amp; USO</div>
    <table>
      <tbody>
        <tr><td>DPP Pendapatan Pelanggan Internet &amp; Dedicated (<?= (int) ($s['cust_count'] ?? 0) ?> transaksi)</td><td class="right mono"><?= $rp($s['cust_dpp'] ?? 0) ?></td><td>PPN Keluaran Pelanggan</td><td class="right mono"><?= $rp($s['cust_ppn'] ?? 0) ?></td></tr>
        <tr><td>DPP Penjualan Voucher Hotspot &amp; Reseller</td><td class="right mono"><?= $rp($s['voucher_dpp'] ?? 0) ?></td><td>PPN Keluaran Voucher</td><td class="right mono"><?= $rp($s['voucher_ppn'] ?? 0) ?></td></tr>
        <tr style="background:#f8fafc;font-weight:700;"><td>Pendapatan Telekomunikasi Kotor (DPP)</td><td class="right mono"><?= $rp($s['telekom_gross_dpp'] ?? 0) ?></td><td>Total PPN Keluaran</td><td class="right mono"><?= $rp($s['ppn_keluaran'] ?? 0) ?></td></tr>
        <tr><td>(-) Faktor Pengurang Resmi BHP/USO (Interkoneksi / NAP)</td><td class="right mono" style="color:#059669;">-<?= $rp($s['bhp_deductions'] ?? 0) ?></td><td>(-) Kredit Pajak / PPN Masukan (Faktur Vendor PKP)</td><td class="right mono" style="color:#059669;">-<?= $rp($s['ppn_masukan'] ?? 0) ?></td></tr>
        <tr style="background:#eef2ff;font-weight:800;"><td>(=) Dasar Pengenaan BHP &amp; USO</td><td class="right mono"><?= $rp($s['bhp_uso_base'] ?? 0) ?></td><td>(=) PPN Kurang / (Lebih) Bayar</td><td class="right mono"><?= $rp($s['ppn_net_due'] ?? 0) ?></td></tr>
        <tr><td>BHP Telekomunikasi (<?= $h($cfg['bhp_rate'] ?? 0.5) ?>% × Dasar) • Setor: <?= $rp($s['bhp_paid'] ?? 0) ?></td><td class="right mono"><?= $rp($s['bhp_due'] ?? 0) ?></td><td>Kontribusi USO / BAKTI (<?= $h($cfg['uso_rate'] ?? 1.25) ?>% × Dasar) • Setor: <?= $rp($s['uso_paid'] ?? 0) ?></td><td class="right mono"><?= $rp($s['uso_due'] ?? 0) ?></td></tr>
      </tbody>
    </table>

    <div class="sec-title">2. Rekapitulasi Tahunan <?= $h($win['year'] ?? date('Y')) ?> (Pelaporan DJP &amp; e-BHP/Simfoni Komdigi)</div>
    <table>
      <thead>
        <tr>
          <th>Bulan</th>
          <th class="right">Dasar BHP/USO (DPP)</th>
          <th class="right">PPN Keluaran</th>
          <th class="right">PPN Masukan</th>
          <th class="right">PPN Kurang Bayar</th>
          <th class="right">BHP (<?= $h($cfg['bhp_rate'] ?? 0.5) ?>%)</th>
          <th class="right">USO (<?= $h($cfg['uso_rate'] ?? 1.25) ?>%)</th>
          <th class="right">Sudah Disetor</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($series as $m): ?>
        <tr>
          <td class="mono"><?= $h($m['ym']) ?> (<?= $h($m['label']) ?>)</td>
          <td class="right mono"><?= $rp($m['bhp_base']) ?></td>
          <td class="right mono"><?= $rp($m['ppn_keluaran']) ?></td>
          <td class="right mono"><?= $rp($m['ppn_masukan']) ?></td>
          <td class="right mono"><?= $rp($m['ppn_net_due']) ?></td>
          <td class="right mono"><?= $rp($m['bhp_due']) ?></td>
          <td class="right mono"><?= $rp($m['uso_due']) ?></td>
          <td class="right mono" style="color:#059669;"><?= $rp($m['total_paid']) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>

    <?php if (!empty($entries)): ?>
    <div class="sec-title">3. Rincian PPN Masukan, Pengurang BHP &amp; Bukti Setor Periode Ini</div>
    <table>
      <thead><tr><th>Tanggal</th><th>Jenis</th><th>No. Dokumen / NTPN</th><th>Vendor / Penerima</th><th class="right">DPP / Pengurang</th><th class="right">Nominal Pajak / Setoran</th></tr></thead>
      <tbody>
        <?php foreach ($entries as $e): ?>
        <tr>
          <td class="mono"><?= $h($e['tx_date']) ?></td>
          <td><?= $h($e['entry_type']) ?></td>
          <td class="mono"><?= $h($e['doc_no'] ?: '-') ?></td>
          <td><?= $h($e['vendor_name']) ?><?= !empty($e['vendor_npwp']) ? ' (NPWP: ' . $h($e['vendor_npwp']) . ')' : '' ?></td>
          <td class="right mono"><?= $rp($e['dpp_amount']) ?></td>
          <td class="right mono"><?= $rp($e['tax_amount']) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>

    <div style="display:flex;justify-content:space-between;margin-top:34px;font-size:12px;">
      <div><div>Disusun Oleh,</div><div style="height:50px;"></div><b>Bagian Keuangan &amp; Pajak</b></div>
      <div style="text-align:right;"><div>Disetujui Oleh, <b><?= $h($cfg['isp_legal_name'] ?? '') ?></b></div><div style="height:50px;"></div><b>Direktur / Penanggung Jawab</b></div>
    </div>
  </div>
</body>
</html>
<?php
    exit;
}

if ($type === 'global_cashbook') {
    $c = \App\Core\Container::bootDefault();
    /** @var \App\Controllers\BillingController $billCtrl */
    $billCtrl = $c->get('billCtrl');
    $popScope = !empty($_GET['pop_id']) ? (int) $_GET['pop_id'] : null;
    $data = $billCtrl->getGlobalCashbookData($popScope, [
        'period'     => $_GET['period'] ?? date('Y-m'),
        'date_from'  => $_GET['date_from'] ?? '',
        'date_to'    => $_GET['date_to'] ?? '',
        'pop_filter' => $_GET['pop_filter'] ?? 'all',
        'account_id' => $_GET['account_id'] ?? 'all',
        'direction'  => $_GET['direction'] ?? 'all',
        'source'     => $_GET['source'] ?? 'all',
        'q'          => $_GET['q'] ?? '',
        'unlimited'  => true,
    ]);
    $s = $data['summary'] ?? [];
    $rows = $data['ledger'] ?? [];
    $autoPrint = ($_GET['autoprint'] ?? '') === '1';
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <title>Laporan Buku Kas Global — <?= $h($st['isp_name'] ?? 'VizBill') ?></title>
  <style>
    body { font-family:'Plus Jakarta Sans','Inter',system-ui,sans-serif; background:#f1f5f9; color:#0f172a; margin:0; padding:20px; }
    .sheet { max-width:1120px; margin:0 auto; background:#fff; border-radius:12px; padding:24px; box-shadow:0 8px 26px rgba(15,23,42,0.08); }
    .kpis { display:grid; grid-template-columns:repeat(4,1fr); gap:10px; margin:14px 0; }
    .kpi { border:1px solid #cbd5e1; border-radius:8px; padding:10px 12px; background:#f8fafc; }
    .kpi-lbl { font-size:10px; font-weight:700; color:#475569; text-transform:uppercase; }
    .kpi-val { font-size:15px; font-weight:800; font-family:'JetBrains Mono',Consolas,monospace; margin-top:4px; }
    table { width:100%; border-collapse:collapse; font-size:11px; margin-top:12px; }
    th, td { padding:6px 8px; border:1px solid #cbd5e1; text-align:left; vertical-align:top; }
    th { background:#f8fafc; font-weight:700; text-transform:uppercase; font-size:9.5px; }
    .right { text-align:right; }
    .noprint { max-width:1120px; margin:0 auto 12px; display:flex; justify-content:flex-end; gap:8px; }
    .btn { padding:8px 14px; border:0; border-radius:8px; cursor:pointer; font-weight:700; background:#2563eb; color:#fff; }
    @media print { body { background:#fff; padding:0; } .noprint { display:none; } .sheet { box-shadow:none; } }
  </style>
</head>
<body<?= $autoPrint ? ' onload="window.print()"' : '' ?>>
  <div class="noprint"><button class="btn" onclick="window.print()">🖨 Cetak / Save PDF</button></div>
  <div class="sheet">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #cbd5e1;padding-bottom:12px;">
      <div><?= $renderPrintBrandBlock(false, false) ?></div>
      <div style="text-align:right;">
        <div style="font-size:17px;font-weight:800;">BUKU KAS GLOBAL (DEBET / KREDIT / SALDO BERJALAN)</div>
        <div style="font-size:12px;color:#475569;">Periode: <?= $h($data['period'] === 'all' ? 'Semua Periode' : $data['period']) ?> • Dicetak: <?= date('d M Y H:i') ?></div>
      </div>
    </div>
    <div class="kpis">
      <div class="kpi"><div class="kpi-lbl">Saldo Awal Periode</div><div class="kpi-val"><?= $rp($s['opening_balance'] ?? 0) ?></div></div>
      <div class="kpi"><div class="kpi-lbl">Total Kas Masuk (Debet)</div><div class="kpi-val" style="color:#059669;">+<?= $rp($s['total_in'] ?? 0) ?></div></div>
      <div class="kpi"><div class="kpi-lbl">Total Kas Keluar (Kredit)</div><div class="kpi-val" style="color:#b91c1c;">-<?= $rp($s['total_out'] ?? 0) ?></div></div>
      <div class="kpi"><div class="kpi-lbl">Saldo Akhir Buku Kas</div><div class="kpi-val" style="color:#4f46e5;"><?= $rp($s['closing_balance'] ?? 0) ?></div></div>
    </div>
    <table>
      <thead>
        <tr>
          <th>Waktu</th>
          <th>No. Ref &amp; Sumber</th>
          <th>Uraian Transaksi</th>
          <th>Akun Kas</th>
          <th class="right">Debet (+)</th>
          <th class="right">Kredit (-)</th>
          <th class="right">Saldo Berjalan</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $row): ?>
        <?php $d = (float) ($row['delta'] ?? 0); ?>
        <tr>
          <td style="font-family:'JetBrains Mono',Consolas,monospace;white-space:nowrap;"><?= $h(substr((string) ($row['tx_date'] ?? ''), 0, 16)) ?></td>
          <td><b><?= $h($row['ref_no']) ?></b><div style="color:#475569;font-size:9.5px;"><?= $h($row['source_label']) ?></div></td>
          <td><?= $h($row['title']) ?><div style="color:#64748b;font-size:9.5px;"><?= $h($row['category']) ?> • <?= $h($row['method']) ?></div></td>
          <td><?= $h($row['account_name']) ?><?= !empty($row['to_account_name']) ? ' → ' . $h($row['to_account_name']) : '' ?></td>
          <td class="right" style="font-family:'JetBrains Mono',Consolas,monospace;color:#059669;font-weight:700;"><?= $d > 0 ? $rp($d) : '-' ?></td>
          <td class="right" style="font-family:'JetBrains Mono',Consolas,monospace;color:#b91c1c;font-weight:700;"><?= $d < 0 ? $rp(abs($d)) : '-' ?></td>
          <td class="right" style="font-family:'JetBrains Mono',Consolas,monospace;font-weight:800;"><?= $rp($row['running_balance'] ?? 0) ?></td>
        </tr>
        <?php endforeach; ?>
        <tr style="background:#f8fafc;font-weight:800;">
          <td colspan="4" class="right">TOTAL MUTASI &amp; SALDO AKHIR</td>
          <td class="right" style="color:#059669;"><?= $rp($s['total_in'] ?? 0) ?></td>
          <td class="right" style="color:#b91c1c;"><?= $rp($s['total_out'] ?? 0) ?></td>
          <td class="right" style="color:#4f46e5;"><?= $rp($s['closing_balance'] ?? 0) ?></td>
        </tr>
      </tbody>
    </table>
  </div>
</body>
</html>
<?php
    exit;
}

if ($type === 'voucher_finance') {
    $c = \App\Core\Container::bootDefault();
    /** @var \App\Controllers\OperationsController $opsCtrl */
    $opsCtrl = $c->get('opsCtrl');
    $popScope = !empty($_GET['pop_id']) ? (int) $_GET['pop_id'] : null;
    $data = $opsCtrl->getVoucherFinanceData($popScope, [
        'period'     => $_GET['period'] ?? date('Y-m'),
        'date_from'  => $_GET['date_from'] ?? '',
        'date_to'    => $_GET['date_to'] ?? '',
        'pop_filter' => $_GET['pop_filter'] ?? 'all',
        'channel'    => $_GET['channel'] ?? 'all',
        'reseller'   => $_GET['reseller'] ?? 'all',
        'package_id' => $_GET['package_id'] ?? 'all',
        'q'          => $_GET['q'] ?? '',
    ]);
    $s = $data['summary'] ?? [];
    $profiles = $data['by_profile'] ?? [];
    $ledger = $data['ledger'] ?? [];
    $autoPrint = ($_GET['autoprint'] ?? '') === '1';
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <title>Laporan Keuangan Voucher — <?= $h($st['isp_name'] ?? 'VizBill') ?></title>
  <style>
    body { font-family:'Plus Jakarta Sans','Inter',system-ui,sans-serif; background:#f1f5f9; color:#0f172a; margin:0; padding:20px; }
    .sheet { max-width:1080px; margin:0 auto; background:#fff; border-radius:12px; padding:24px; box-shadow:0 8px 26px rgba(15,23,42,0.08); }
    .kpis { display:grid; grid-template-columns:repeat(4,1fr); gap:10px; margin:14px 0; }
    .kpi { border:1px solid #cbd5e1; border-radius:8px; padding:10px 12px; background:#f8fafc; }
    .kpi-lbl { font-size:10.5px; font-weight:700; color:#475569; text-transform:uppercase; }
    .kpi-val { font-size:16px; font-weight:800; font-family:'JetBrains Mono',Consolas,monospace; margin-top:4px; }
    table { width:100%; border-collapse:collapse; font-size:11.5px; margin-top:12px; }
    th, td { padding:7px 9px; border:1px solid #cbd5e1; text-align:left; vertical-align:top; }
    th { background:#f8fafc; font-weight:700; text-transform:uppercase; font-size:10px; }
    .right { text-align:right; }
    .noprint { max-width:1080px; margin:0 auto 12px; display:flex; justify-content:flex-end; gap:8px; }
    .btn { padding:8px 14px; border:0; border-radius:8px; cursor:pointer; font-weight:700; background:#2563eb; color:#fff; }
    @media print { body { background:#fff; padding:0; } .noprint { display:none; } .sheet { box-shadow:none; } }
  </style>
</head>
<body<?= $autoPrint ? ' onload="window.print()"' : '' ?>>
  <div class="noprint"><button class="btn" onclick="window.print()">🖨 Cetak / Save PDF</button></div>
  <div class="sheet">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #cbd5e1;padding-bottom:12px;">
      <div><?= $renderPrintBrandBlock(false, false) ?></div>
      <div style="text-align:right;">
        <div style="font-size:17px;font-weight:800;">LAPORAN KEUANGAN &amp; PROFITABILITAS VOUCHER</div>
        <div style="font-size:12px;color:#475569;">Periode: <?= $h($data['period'] === 'all' ? 'Semua Periode' : $data['period']) ?> • Dicetak: <?= date('d M Y H:i') ?></div>
      </div>
    </div>
    <div class="kpis">
      <div class="kpi"><div class="kpi-lbl">Kas Masuk Terkonfirmasi</div><div class="kpi-val" style="color:#059669;"><?= $rp($s['confirmed_cash_in'] ?? 0) ?></div></div>
      <div class="kpi"><div class="kpi-lbl">Omzet Bruto &amp; Komisi</div><div class="kpi-val"><?= $rp($s['gross_omzet'] ?? 0) ?></div><div style="font-size:10px;color:#64748b;">Komisi Mitra: <?= $rp($s['commission_total'] ?? 0) ?></div></div>
      <div class="kpi"><div class="kpi-lbl">Piutang Kasbon / Konsinyasi</div><div class="kpi-val" style="color:#d97706;"><?= $rp($s['unpaid_receivable'] ?? 0) ?></div><div style="font-size:10px;color:#64748b;">Jatuh tempo: <?= $rp($s['overdue_receivable'] ?? 0) ?></div></div>
      <div class="kpi"><div class="kpi-lbl">Laba Bersih Voucher</div><div class="kpi-val" style="color:#4f46e5;"><?= $rp($s['net_profit'] ?? 0) ?></div><div style="font-size:10px;color:#64748b;">Biaya: <?= $rp($s['voucher_expense'] ?? 0) ?> (Margin <?= $h((string) ($s['profit_margin_pct'] ?? 0)) ?>%)</div></div>
    </div>
    <h4 style="margin:14px 0 4px;">Profitabilitas per Profil Voucher</h4>
    <table>
      <thead><tr><th>Profil Paket</th><th class="right">Terjual / Total</th><th class="right">Bruto</th><th class="right">Komisi Mitra</th><th class="right">Net ISP</th><th class="right">Porsi</th></tr></thead>
      <tbody>
        <?php foreach ($profiles as $pf): ?>
        <tr>
          <td><b><?= $h($pf['package_name']) ?></b> (<?= $h($pf['profile_name']) ?>)</td>
          <td class="right"><?= (int) $pf['qty_sold'] ?> / <?= (int) $pf['qty_total'] ?> (<?= $h((string) $pf['sell_through_pct']) ?>%)</td>
          <td class="right"><?= $rp($pf['gross_value']) ?></td>
          <td class="right"><?= $rp($pf['commission']) ?></td>
          <td class="right" style="font-weight:700;"><?= $rp($pf['net_isp']) ?></td>
          <td class="right"><?= $h((string) $pf['share_pct']) ?>%</td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <h4 style="margin:16px 0 4px;">Mutasi Kas &amp; Transaksi Voucher (<?= count($ledger) ?> Entri)</h4>
    <table>
      <thead><tr><th>Tanggal</th><th>Referensi &amp; Keterangan</th><th>Mitra / Kanal</th><th class="right">Bruto</th><th class="right">Komisi</th><th class="right">Net Kas ISP</th><th>Status</th></tr></thead>
      <tbody>
        <?php foreach (array_slice($ledger, 0, 120) as $row): ?>
        <tr>
          <td style="font-family:'JetBrains Mono',Consolas,monospace;"><?= $h(substr((string) $row['tx_date'], 0, 16)) ?></td>
          <td><b><?= $h($row['ref_no']) ?></b><div style="color:#475569;"><?= $h($row['title']) ?></div></td>
          <td><?= $h($row['partner']) ?><div style="color:#64748b;font-size:10px;"><?= $h($row['channel_label']) ?></div></td>
          <td class="right"><?= $rp($row['gross']) ?></td>
          <td class="right"><?= $rp($row['commission']) ?></td>
          <td class="right" style="font-weight:700;color:<?= ((float) $row['net_amount']) < 0 ? '#b91c1c' : '#059669' ?>;"><?= $rp($row['net_amount']) ?></td>
          <td><?= $h($row['status_label']) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</body>
</html>
<?php
    exit;
}

if ($type === 'customer_settlements') {
    $c = \App\Core\Container::bootDefault();
    /** @var \App\Controllers\BillingController $billCtrl */
    $billCtrl = $c->get('billCtrl');
    $auth = $c->get('auth');
    $actor = $auth->user() ?: [];
    $popScope = !empty($actor)
        ? $auth->resolvePopScope($actor, $_GET['pop_id'] ?? null)
        : (!empty($_GET['pop_id']) ? (int) $_GET['pop_id'] : null);
    $printScope = trim((string) ($_GET['print_scope'] ?? 'tab'));
    $data = $billCtrl->getCustomerSettlementsData($popScope, [
        'tab'        => $printScope === 'all_pending' ? 'pending' : ($_GET['tab'] ?? 'pending'),
        'q'          => $_GET['q'] ?? '',
        'collector'  => $_GET['collector'] ?? 'all',
        'method'     => $_GET['method'] ?? 'all',
        'has_proof'  => $_GET['has_proof'] ?? 'all',
        'date_from'  => $_GET['date_from'] ?? '',
        'date_to'    => $_GET['date_to'] ?? '',
        'pop_filter' => $_GET['pop_filter'] ?? 'all',
    ]);
    $rows = $data['items'] ?? [];
    $totAmt = array_sum(array_map(fn($r) => (float) ($r['amount'] ?? 0), $rows));
    $autoPrint = ($_GET['autoprint'] ?? '') === '1';
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <title>Rekap Validasi Setoran — <?= $h($st['isp_name'] ?? 'VizBill') ?></title>
  <style>
    body { font-family:'Plus Jakarta Sans','Inter',system-ui,sans-serif; background:#f1f5f9; color:#0f172a; margin:0; padding:20px; }
    .sheet { max-width:1080px; margin:0 auto; background:#fff; border-radius:12px; padding:24px; box-shadow:0 8px 26px rgba(15,23,42,0.08); }
    table { width:100%; border-collapse:collapse; font-size:12px; margin-top:14px; }
    th, td { padding:8px 10px; border:1px solid #cbd5e1; text-align:left; vertical-align:top; }
    th { background:#f8fafc; font-weight:700; text-transform:uppercase; font-size:10.5px; }
    .right { text-align:right; }
    .noprint { max-width:1080px; margin:0 auto 12px; display:flex; justify-content:flex-end; gap:8px; }
    .btn { padding:8px 14px; border:0; border-radius:8px; cursor:pointer; font-weight:700; background:#0f172a; color:#fff; }
    @media print { body { background:#fff; padding:0; } .noprint { display:none; } .sheet { box-shadow:none; } }
  </style>
</head>
<body<?= $autoPrint ? ' onload="window.print()"' : '' ?>>
  <div class="noprint"><button class="btn" onclick="window.print()">🖨 Cetak / Save PDF</button></div>
  <div class="sheet">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #cbd5e1;padding-bottom:12px;">
      <div><?= $renderPrintBrandBlock(false, false) ?></div>
      <div style="text-align:right;">
        <div style="font-size:17px;font-weight:800;">REKAP VALIDASI SETORAN PELANGGAN</div>
        <div style="font-size:12px;color:#475569;">Dicetak: <?= date('d M Y H:i') ?> • Total <?= count($rows) ?> Setoran</div>
      </div>
    </div>
    <table>
      <thead>
        <tr>
          <th>Tanggal Terima</th>
          <th>No. Kuitansi &amp; Invoice</th>
          <th>Pelanggan &amp; Wilayah</th>
          <th>Penagih / Sumber</th>
          <th>Metode &amp; Bukti</th>
          <th class="right">Nominal Setor</th>
          <th>Status</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
        <?php $vSt = (string) ($r['validation_status'] ?? 'validated'); ?>
        <tr>
          <td style="font-family:'JetBrains Mono',Consolas,monospace;font-size:11px;"><?= $h($r['paid_at']) ?></td>
          <td style="font-family:'JetBrains Mono',Consolas,monospace;"><b><?= $h($r['receipt_no']) ?></b><div style="font-size:10.5px;color:#475569;"><?= $h($r['invoice_no']) ?></div></td>
          <td><b><?= $h($r['full_name']) ?></b><div style="font-size:11px;color:#475569;"><?= $h($r['customer_code']) ?> • <?= $h($r['area'] ?: '-') ?></div></td>
          <td><?= $h(($r['source_type'] ?? '') === 'client_area' ? 'Client Area (Upload)' : ($r['received_by'] ?: '-')) ?></td>
          <td><?= $h($r['method']) ?><?= !empty($r['proof_url']) ? ' • Ada Bukti Transfer' : '' ?></td>
          <td class="right" style="font-family:'JetBrains Mono',Consolas,monospace;font-weight:700;"><?= $rp($r['amount']) ?></td>
          <td><?= $h($vSt === 'pending' ? 'MENUNGGU' : ($vSt === 'cancelled' ? 'DIBATALKAN' : 'TERVALIDASI')) ?></td>
        </tr>
        <?php endforeach; ?>
        <tr style="background:#f8fafc;font-weight:800;">
          <td colspan="5" class="right">TOTAL NOMINAL SETORAN</td>
          <td class="right" style="font-family:'JetBrains Mono',Consolas,monospace;color:#0f172a;"><?= $rp($totAmt) ?></td>
          <td></td>
        </tr>
      </tbody>
    </table>
  </div>
</body>
</html>
<?php
    exit;
}

if ($type === 'customer_billing') {
    $c = \App\Core\Container::bootDefault();
    /** @var \App\Controllers\BillingController $billCtrl */
    $billCtrl = $c->get('billCtrl');
    $auth = $c->get('auth');
    $actor = $auth->user() ?: [];
    $popScope = !empty($actor)
        ? $auth->resolvePopScope($actor, $_GET['pop_id'] ?? null)
        : (!empty($_GET['pop_id']) ? (int) $_GET['pop_id'] : null);
    $printScope = trim((string) ($_GET['print_scope'] ?? 'tab'));
    $data = $billCtrl->getCustomerBillingData($popScope, $actor, [
        'scope'      => $_GET['scope'] ?? 'global',
        'tab'        => $printScope === 'all_open' ? 'unpaid' : ($_GET['tab'] ?? 'unpaid'),
        'period'     => $_GET['period'] ?? 'current',
        'area'       => $_GET['area'] ?? 'all',
        'pop_filter' => $_GET['pop_filter'] ?? 'all',
        'due_from'   => $_GET['due_from'] ?? '',
        'due_to'     => $_GET['due_to'] ?? '',
        'q'          => $_GET['q'] ?? '',
    ]);
    $rows = $data['items'] ?? [];
    $totInv = array_sum(array_map(fn($r) => (float) $r['total_amount'], $rows));
    $totRem = array_sum(array_map(fn($r) => (float) $r['remaining_amount'], $rows));
    $cbTabLbl = match ($printScope === 'all_open' ? 'unpaid' : ($_GET['tab'] ?? 'unpaid')) {
        'overdue_prev'    => 'Menunggak dari Bulan Lalu',
        'overdue_current' => 'Lewat Jatuh Tempo Bulan Ini',
        'overdue'         => 'Jatuh Tempo (Semua)',
        'partial'         => 'Bayar Sebagian',
        'promise'         => 'Janji Bayar',
        'paid'            => 'Sudah Lunas',
        default           => 'Belum Lunas',
    };
    $autoPrint = ($_GET['autoprint'] ?? '') === '1';
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <title>Rekap Terima Setoran — <?= $h($st['isp_name'] ?? 'VizBill') ?></title>
  <style>
    body { font-family:'Plus Jakarta Sans','Inter',system-ui,sans-serif; background:#f1f5f9; color:#0f172a; margin:0; padding:20px; }
    .sheet { max-width:1080px; margin:0 auto; background:#fff; border-radius:12px; padding:24px; box-shadow:0 8px 26px rgba(15,23,42,0.08); }
    table { width:100%; border-collapse:collapse; font-size:12px; margin-top:14px; }
    th, td { padding:8px 10px; border:1px solid #cbd5e1; text-align:left; vertical-align:top; }
    th { background:#f8fafc; font-weight:700; text-transform:uppercase; font-size:10.5px; }
    .right { text-align:right; }
    .noprint { max-width:1080px; margin:0 auto 12px; display:flex; justify-content:flex-end; gap:8px; }
    .btn { padding:8px 14px; border:0; border-radius:8px; cursor:pointer; font-weight:700; background:#0f172a; color:#fff; }
    @media print { body { background:#fff; padding:0; } .noprint { display:none; } .sheet { box-shadow:none; } }
  </style>
</head>
<body<?= $autoPrint ? ' onload="window.print()"' : '' ?>>
  <div class="noprint"><button class="btn" onclick="window.print()">🖨 Cetak / Save PDF</button></div>
  <div class="sheet">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #cbd5e1;padding-bottom:12px;">
      <div><?= $renderPrintBrandBlock(false, false) ?></div>
      <div style="text-align:right;">
        <div style="font-size:17px;font-weight:800;">REKAP TERIMA SETORAN PELANGGAN</div>
        <div style="font-size:12px;color:#475569;">Kategori: <b><?= $h($cbTabLbl) ?></b> • Dicetak: <?= date('d M Y H:i') ?> • Total <?= count($rows) ?> Tagihan</div>
      </div>
    </div>
    <table>
      <thead>
        <tr>
          <th>No. Invoice</th>
          <th>Pelanggan &amp; Telp</th>
          <th>Alamat &amp; Wilayah</th>
          <th>Jatuh Tempo</th>
          <th class="right">Total</th>
          <th class="right">Sisa Tagihan</th>
          <th>Status</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
        <tr>
          <td style="font-family:'JetBrains Mono',Consolas,monospace;font-weight:700;"><?= $h($r['invoice_no']) ?><div style="font-size:10.5px;color:#64748b;"><?= $h($r['billing_period']) ?></div></td>
          <td><b><?= $h($r['full_name']) ?></b><div style="color:#475569;font-size:11px;"><?= $h($r['phone'] ?: '-') ?></div></td>
          <td><?= $h($r['area'] ?: '-') ?><div style="color:#475569;font-size:11px;"><?= $h($r['address'] ?: '-') ?></div></td>
          <td><b><?= $h($r['due_date']) ?></b><?= (int) ($r['overdue_days'] ?? 0) > 0 ? '<div style="font-size:10.5px;color:#b91c1c;">Lewat ' . (int) $r['overdue_days'] . ' hari</div>' : '' ?></td>
          <td class="right" style="font-family:'JetBrains Mono',Consolas,monospace;"><?= $rp($r['total_amount']) ?></td>
          <td class="right" style="font-family:'JetBrains Mono',Consolas,monospace;font-weight:700;color:#1d4ed8;"><?= $rp($r['remaining_amount']) ?></td>
          <td><?= $h(strtoupper((string) $r['status'])) ?><?= !empty($r['overdue_bucket']) ? '<div style="font-size:9.5px;color:#b91c1c;font-weight:700;">' . ($r['overdue_bucket'] === 'prev' ? 'Menunggak Bln Lalu' : 'Lewat JT Bln Ini') . '</div>' : '' ?></td>
        </tr>
        <?php endforeach; ?>
        <tr style="background:#f8fafc;font-weight:800;">
          <td colspan="4" class="right">TOTAL REKAPITULASI</td>
          <td class="right" style="font-family:'JetBrains Mono',Consolas,monospace;"><?= $rp($totInv) ?></td>
          <td class="right" style="font-family:'JetBrains Mono',Consolas,monospace;color:#b91c1c;"><?= $rp($totRem) ?></td>
          <td></td>
        </tr>
      </tbody>
    </table>
  </div>
</body>
</html>
<?php
    exit;
}

if ($type === 'reseller_billing') {
    $svc = new \App\Services\ResellerBillingService($db, new \App\Core\Auth($db));
    $popScope = !empty($_GET['pop_id']) ? (int) $_GET['pop_id'] : null;
    $data = $svc->listDashboard($popScope, [
        'area'     => $_GET['area'] ?? 'all',
        'due_from' => $_GET['due_from'] ?? '',
        'due_to'   => $_GET['due_to'] ?? '',
        'q'        => $_GET['q'] ?? '',
        'tab'      => $_GET['tab'] ?? 'unpaid',
    ]);
    $rows = $data['rows'] ?? [];
    $totBill = array_sum(array_map(fn($r) => (float) $r['total_amount'], $rows));
    $totRem = array_sum(array_map(fn($r) => (float) $r['remaining_amount'], $rows));
    $autoPrint = ($_GET['autoprint'] ?? '') === '1';
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <title>Rekap Penagihan Reseller — <?= $h($st['isp_name'] ?? 'VizBill') ?></title>
  <style>
    body { font-family:'Plus Jakarta Sans','Inter',system-ui,sans-serif; background:#f1f5f9; color:#0f172a; margin:0; padding:20px; }
    .sheet { max-width:1040px; margin:0 auto; background:#fff; border-radius:12px; padding:24px; box-shadow:0 8px 26px rgba(15,23,42,0.08); }
    table { width:100%; border-collapse:collapse; font-size:12px; margin-top:14px; }
    th, td { padding:8px 10px; border:1px solid #cbd5e1; text-align:left; }
    th { background:#f8fafc; font-weight:700; text-transform:uppercase; font-size:10.5px; }
    .right { text-align:right; }
    .noprint { max-width:1040px; margin:0 auto 12px; display:flex; justify-content:flex-end; gap:8px; }
    .btn { padding:8px 14px; border:0; border-radius:8px; cursor:pointer; font-weight:700; background:#2563eb; color:#fff; }
    @media print { body { background:#fff; padding:0; } .noprint { display:none; } .sheet { box-shadow:none; } }
  </style>
</head>
<body<?= $autoPrint ? ' onload="window.print()"' : '' ?>>
  <div class="noprint"><button class="btn" onclick="window.print()">🖨 Cetak / Save PDF</button></div>
  <div class="sheet">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #cbd5e1;padding-bottom:12px;">
      <div><?= $renderPrintBrandBlock(false, false) ?></div>
      <div style="text-align:right;">
        <div style="font-size:17px;font-weight:800;">REKAP PENAGIHAN RESELLER VOUCHER</div>
        <div style="font-size:12px;color:#475569;">Dicetak: <?= date('d M Y H:i') ?> • Total <?= count($rows) ?> Tagihan</div>
      </div>
    </div>
    <table>
      <thead>
        <tr>
          <th>No. Tagihan</th>
          <th>Reseller &amp; Telp</th>
          <th>Wilayah / PIC</th>
          <th>Tipe / Batch</th>
          <th>Order / Jatuh Tempo</th>
          <th class="right">Total</th>
          <th class="right">Sisa Kasbon</th>
          <th>Status</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
        <tr>
          <td style="font-family:'JetBrains Mono',Consolas,monospace;font-weight:700;"><?= $h($r['bill_no']) ?></td>
          <td><b><?= $h($r['reseller_name']) ?></b><div style="color:#475569;font-size:11px;"><?= $h($r['effective_phone'] ?: '-') ?></div></td>
          <td><?= $h($r['effective_area'] ?: '-') ?><div style="color:#475569;font-size:11px;">PIC: <?= $h($r['collector_name'] ?: '-') ?></div></td>
          <?php $btLbl = match ((string) ($r['bill_type'] ?? 'kasbon')) { 'topup_credit' => 'ISI SALDO KASBON', 'konsinyasi' => 'KONSINYASI', default => 'KASBON VOUCHER' }; ?>
          <td><?= $h($btLbl) ?><?= !empty($r['batch_code']) ? '<div style="font-size:10.5px;font-family:\'JetBrains Mono\',Consolas,monospace;">' . $h($r['batch_code']) . '</div>' : '' ?></td>
          <td><?= $h($r['order_date']) ?> → <b><?= $h($r['due_date']) ?></b></td>
          <td class="right" style="font-family:'JetBrains Mono',Consolas,monospace;"><?= $rp($r['total_amount']) ?></td>
          <td class="right" style="font-family:'JetBrains Mono',Consolas,monospace;font-weight:700;color:#1d4ed8;"><?= $rp($r['remaining_amount']) ?></td>
          <td><?= $h($r['status']) ?></td>
        </tr>
        <?php endforeach; ?>
        <tr style="background:#f8fafc;font-weight:800;">
          <td colspan="5" class="right">TOTAL REKAPITULASI</td>
          <td class="right" style="font-family:'JetBrains Mono',Consolas,monospace;"><?= $rp($totBill) ?></td>
          <td class="right" style="font-family:'JetBrains Mono',Consolas,monospace;color:#b91c1c;"><?= $rp($totRem) ?></td>
          <td></td>
        </tr>
      </tbody>
    </table>
  </div>
</body>
</html>
<?php
    exit;
}

if ($type === 'spk' || $type === 'bast') {
    $bkId = (int) ($_GET['booking_id'] ?? 0);
    $bk = $db->queryOne(
        "SELECT b.*, p.name AS package_name, p.speed_down_mbps, p.speed_up_mbps, p.price AS package_price,
                pop.code AS pop_code, pop.name AS pop_name, pop.city AS pop_city,
                r.name AS router_name, r.host AS router_host,
                o.code AS odp_code, o.name AS odp_name, o.olt_name,
                c.customer_code, c.portal_pin, c.status AS customer_status,
                inv.invoice_no AS first_invoice_no, inv.total_amount AS first_invoice_total, inv.status AS first_invoice_status
         FROM installation_bookings b
         LEFT JOIN packages p ON p.id = b.package_id
         LEFT JOIN pops pop ON pop.id = b.pop_id
         LEFT JOIN routers r ON r.id = b.router_id
         LEFT JOIN odp_nodes o ON o.id = b.odp_id
         LEFT JOIN customers c ON c.id = b.customer_id
         LEFT JOIN invoices inv ON inv.id = b.first_invoice_id
         WHERE b.id = :id",
        [':id' => $bkId]
    );
    if (!$bk) {
        http_response_code(404);
        echo 'Dokumen Booking / Instalasi PSB tidak ditemukan.';
        exit;
    }
    $isBast = $type === 'bast';
    $chk = json_decode((string) ($bk['checklist_json'] ?? '{}'), true) ?: [];
    $slotMap = [
        'pagi' => 'Pagi (08:00 - 11:00)',
        'siang' => 'Siang (11:00 - 14:00)',
        'sore' => 'Sore (14:00 - 17:00)',
        'fleksibel' => 'Fleksibel',
    ];
    $slotTxt = $slotMap[$bk['scheduled_slot'] ?? ($bk['preferred_slot'] ?? 'pagi')] ?? 'Pagi';
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
      <meta charset="UTF-8">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
      <title><?= $isBast ? 'Berita Acara Aktivasi (BAST)' : 'Surat Perintah Kerja (SPK)' ?> — <?= $h($bk['booking_code']) ?></title>
      <style>
        body { font-family: 'Plus Jakarta Sans', 'Inter', system-ui, sans-serif; background: #0f172a; padding: 24px 16px; color: #0f172a; margin: 0; }
        .actions { max-width: 820px; margin: 0 auto 14px; display: flex; justify-content: flex-end; gap: 10px; }
        .btn { padding: 9px 18px; border-radius: 9px; border: none; font-weight: 700; cursor: pointer; background: #00d4ff; color: #03111f; text-decoration: none; font-size: 13px; }
        .btn-sec { background: #1e293b; color: #e2e8f0; border: 1px solid rgba(148,163,184,0.3); }
        .sheet { max-width: 820px; margin: 0 auto; background: #fff; border-radius: 16px; padding: 38px 44px; position: relative; overflow: hidden; box-shadow: 0 24px 60px rgba(0,0,0,0.45); line-height: 1.55; font-size: 13px; }
        .top-bar { position: absolute; top: 0; left: 0; right: 0; height: 6px; background: linear-gradient(90deg, <?= $h($invAccent) ?>, #00d4ff, #10b981); }
        .kop { border-bottom: 2.5px solid #0f172a; padding-bottom: 14px; margin-bottom: 20px; display: flex; <?= $invLogoPos === 'center' ? 'flex-direction: column; align-items: center; gap: 10px;' : 'justify-content: space-between; align-items: center; gap: 16px;' ?> position: relative; z-index: 1; }
        .sheet > *:not(.top-bar) { position: relative; z-index: 1; }
        .doc-title { text-align: center; margin-bottom: 18px; }
        .doc-title h2 { margin: 0; font-size: 17px; letter-spacing: 0.04em; text-transform: uppercase; color: #0f172a; }
        .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 16px; }
        .box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 12px 14px; }
        .box h4 { margin: 0 0 8px; font-size: 11px; text-transform: uppercase; letter-spacing: 0.06em; color: #0284c7; border-bottom: 1px solid #e2e8f0; padding-bottom: 4px; }
        .kv { display: grid; grid-template-columns: 132px 10px 1fr; gap: 3px; font-size: 12.5px; }
        .mono { font-family: 'JetBrains Mono', 'Cascadia Code', Consolas, monospace; }
        table.qa { width: 100%; border-collapse: collapse; margin: 14px 0 18px; font-size: 12.5px; }
        table.qa th, table.qa td { border: 1px solid #cbd5e1; padding: 7px 10px; text-align: left; }
        table.qa th { background: #f1f5f9; font-size: 11.5px; text-transform: uppercase; color: #334155; }
        .sig-grid { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px; margin-top: 28px; text-align: center; font-size: 12.5px; }
        .sig-space { height: 64px; border-bottom: 1px dashed #94a3b8; margin: 6px 14px; }
        @media print { body { background: #fff; padding: 0; } .actions { display: none; } .sheet { box-shadow: none; border-radius: 0; padding: 20px 26px; } }
      </style>
    </head>
    <body>
      <div class="actions">
        <a class="btn btn-sec" href="print.php?type=<?= $isBast ? 'spk' : 'bast' ?>&booking_id=<?= (int) $bk['id'] ?>">Beralih ke <?= $isBast ? 'SPK Teknisi' : 'BAST Aktivasi' ?></a>
        <button class="btn" onclick="window.print()">🖨 Cetak <?= $isBast ? 'BAST' : 'SPK' ?> (A4)</button>
      </div>
      <div class="sheet">
        <div class="top-bar"></div>
        <?= $renderWatermarkHtml() ?>
        <div class="kop">
          <?= $renderPrintBrandBlock(false, false) ?>
          <div style="text-align:<?= $invLogoPos === 'center' ? 'center' : 'right' ?>;font-size:12px;flex-shrink:0;">
            <div style="font-weight:800;font-size:14px;color:<?= $h($invAccent) ?>;"><?= $isBast ? 'BERITA ACARA AKTIVASI' : 'SPK PEMASANGAN BARU' ?></div>
            <div class="mono" style="font-weight:700;"><?= $h($bk['booking_code']) ?></div>
            <div style="color:#64748b;">Token: <span class="mono"><?= $h($bk['tracking_token']) ?></span></div>
          </div>
        </div>

        <div class="doc-title">
          <h2><?= $isBast ? 'Berita Acara Serah Terima & Aktivasi Layanan (BAST)' : 'Surat Perintah Kerja (SPK) Survey & Instalasi FTTH' ?></h2>
          <div style="font-size:12px;color:#475569;margin-top:3px;">
            POP Wilayah: <b><?= $h($bk['pop_name'] ?: '-') ?></b> • Tanggal Cetak: <?= date('d/m/Y H:i') ?> WIB
          </div>
        </div>

        <div class="grid-2">
          <div class="box">
            <h4>Identitas Calon Pelanggan</h4>
            <div class="kv">
              <span>Nama Lengkap</span><span>:</span><b><?= $h($bk['full_name']) ?></b>
              <span>No. WhatsApp</span><span>:</span><span class="mono"><?= $h($bk['phone']) ?></span>
              <span>NIK / Identitas</span><span>:</span><span class="mono"><?= $h($bk['identity_no'] ?: '-') ?></span>
              <span>Area / Cluster</span><span>:</span><span><?= $h($bk['area'] ?: '-') ?></span>
              <span>Alamat Pasang</span><span>:</span><span><?= $h($bk['address'] ?: '-') ?></span>
              <?php if (!empty($bk['customer_code'])): ?>
                <span>ID Pelanggan</span><span>:</span><b class="mono" style="color:#059669;"><?= $h($bk['customer_code']) ?></b>
              <?php endif; ?>
            </div>
          </div>
          <div class="box">
            <h4>Penugasan &amp; Spesifikasi Layanan</h4>
            <div class="kv">
              <span>Paket Layanan</span><span>:</span><b><?= $h($bk['package_name']) ?> (<?= (int) $bk['speed_down_mbps'] ?>/<?= (int) $bk['speed_up_mbps'] ?> Mbps)</b>
              <span>Mode Layanan</span><span>:</span><b style="text-transform:uppercase;"><?= $h($bk['service_type']) ?></b>
              <span>Jadwal Kunjungan</span><span>:</span><b><?= $h($bk['scheduled_date'] ?: $bk['preferred_date'] ?: '-') ?> • <?= $h($slotTxt) ?></b>
              <span>Teknisi Lapangan</span><span>:</span><b><?= $h($bk['technician_name'] ?: 'Belum Ditugaskan') ?></b>
              <span>Router / NAS</span><span>:</span><span><?= $h($bk['router_name'] ?: 'Auto FreeRADIUS') ?></span>
              <span>Node ODP / Port</span><span>:</span><b class="mono"><?= $bk['odp_code'] ? $h($bk['odp_code'] . ' (Port #' . ($bk['odp_port'] ?: '-') . ')') : 'Belum Ditetapkan' ?></b>
            </div>
          </div>
        </div>

        <div class="box" style="margin-bottom:16px;border-left:4px solid <?= $h($invAccent) ?>;">
          <h4>Data Teknis Perangkat, Optik &amp; Kredensial Akses</h4>
          <div class="grid-2" style="margin-bottom:0;">
            <div class="kv">
              <span>Nama / Tipe ONT</span><span>:</span><span><?= $h($bk['ont_name'] ?: '_______________________') ?></span>
              <span>Serial Number ONT</span><span>:</span><span class="mono"><?= $h($bk['ont_serial'] ?: '_______________________') ?></span>
              <span>MAC Address</span><span>:</span><span class="mono"><?= $h($bk['mac_address'] ?: '_______________________') ?></span>
              <span>Redaman Optik (RX)</span><span>:</span><b class="mono"><?= (!empty($bk['installed_at']) && ((float) ($bk['rx_power_dbm'] ?? 0) < 0 || !empty($bk['odp_code']))) ? number_format((float) $bk['rx_power_dbm'], 1) . ' dBm' : ($bk['service_type'] === 'hotspot' ? 'N/A (Hotspot LAN)' : '________ dBm') ?></b>
              <span>Panjang Dropcore</span><span>:</span><span class="mono"><?= !empty($bk['cable_used_meter']) ? (int) $bk['cable_used_meter'] . ' Meter' : (!empty($bk['distance_meter']) ? 'Est. ' . (int) $bk['distance_meter'] . ' Meter' : '______ Meter') ?></span>
            </div>
            <div class="kv">
              <span>Username Akses</span><span>:</span><b class="mono"><?= $h($bk['pppoe_username'] ?: ($bk['status'] === 'activated' ? '-' : '(Dibuat saat Aktivasi)')) ?></b>
              <span>Password Akses</span><span>:</span><b class="mono"><?= $h($bk['pppoe_password'] ?: ($bk['status'] === 'activated' ? '-' : '(Dibuat saat Aktivasi)')) ?></b>
              <span>IP Static</span><span>:</span><span class="mono"><?= $h($bk['static_ip'] ?: 'Dynamic Pool') ?></span>
              <span>Biaya PSB (Pasang Baru)</span><span>:</span><b><?= (float) $bk['installation_fee'] > 0 ? $rp($bk['installation_fee']) : 'GRATIS / PROMO' ?></b>
            </div>
          </div>
        </div>

        <table class="qa">
          <thead>
            <tr>
              <th style="width:36px;">No</th>
              <th>Item Verifikasi Standar Mutu Instalasi (QA)</th>
              <th style="width:120px;text-align:center;">Status</th>
              <th>Keterangan / Hasil Pengukuran</th>
            </tr>
          </thead>
          <tbody>
            <?php
            $qaRows = [
                ['Survey Lokasi & Jalur Tiang/Dinding Aman', !empty($chk['survey_ok']), $bk['survey_notes'] ?: 'Jalur aman & disetujui pelanggan'],
                ['Terminasi Patchcord / Pigtail Port ODP Rapi', !empty($chk['odp_port_ok']), $bk['odp_code'] ? "ODP {$bk['odp_code']} Port #{$bk['odp_port']}" : 'Sesuai alokasi ODP'],
                ['Penarikan Dropcore, Splicing & Roset Terpasang', !empty($chk['dropcore_ok']), !empty($bk['cable_used_meter']) ? "Kabel terpakai {$bk['cable_used_meter']} meter" : 'Dilengkapi clamp & label ID'],
                ['Registrasi ONT / Router & Konfigurasi WiFi', !empty($chk['ont_registered']), ($bk['ont_name'] || $bk['ont_serial']) ? trim(($bk['ont_name'] ? $bk['ont_name'] . ' • ' : '') . ($bk['ont_serial'] ? "SN: {$bk['ont_serial']}" : '')) : 'SSID & Password diuji bersama pelanggan'],
                ['Pengukuran Redaman Optik (Standar >= -25.0 dBm)', !empty($chk['optical_power_ok']), (!empty($bk['installed_at']) && ((float) ($bk['rx_power_dbm'] ?? 0) < 0 || !empty($bk['odp_code']))) ? number_format((float) $bk['rx_power_dbm'], 1) . ' dBm' : ($bk['service_type'] === 'hotspot' ? 'N/A (Hotspot LAN)' : 'Standar OPM -15 s/d -25 dBm')],
                ['Speedtest & Koneksi Browsing Berjalan Normal', !empty($chk['speedtest_ok']), (!empty($chk['speedtest_down_mbps']) || !empty($chk['speedtest_up_mbps'])) ? "DL {$chk['speedtest_down_mbps']} Mbps / UL {$chk['speedtest_up_mbps']} Mbps" : "Target paket {$bk['speed_down_mbps']}/{$bk['speed_up_mbps']} Mbps"],
            ];
            foreach ($qaRows as $idx => [$label, $ok, $note]): ?>
              <tr>
                <td style="text-align:center;"><?= $idx + 1 ?></td>
                <td><?= $h($label) ?></td>
                <td style="text-align:center;font-weight:700;color:<?= $ok ? '#059669' : '#64748b' ?>;"><?= $ok ? '☑ OK' : '☐ Cek' ?></td>
                <td><?= $h($note) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>

        <?php if (!empty($chk['technician_notes']) || !empty($bk['notes'])): ?>
          <div class="box" style="margin-bottom:14px;">
            <h4>Catatan Lapangan &amp; Aktivasi</h4>
            <div><?= $h($chk['technician_notes'] ?: $bk['notes']) ?></div>
          </div>
        <?php endif; ?>

        <?php if ($isBast): ?>
          <p style="font-size:12px;color:#334155;margin:8px 0;">
            Dengan ditandatanganinya Berita Acara ini, pelanggan menyatakan bahwa perangkat &amp; layanan internet <b><?= $h($st['isp_name'] ?? 'VizBill') ?></b> telah terpasang rapi, teruji berfungsi dengan baik, dan pelanggan telah menerima informasi kredensial akses serta ketentuan tagihan bulanan<?= !empty($bk['first_invoice_no']) ? ' (Invoice Awal: <b>' . $h($bk['first_invoice_no']) . '</b> — ' . $rp($bk['first_invoice_total']) . ')' : '' ?>.
          </p>
        <?php endif; ?>

        <div class="sig-grid">
          <div>
            <div>Admin / NOC Dispatcher</div>
            <div class="sig-space"></div>
            <b><?= $h($bk['created_by'] ?: 'Admin Ops') ?></b>
          </div>
          <div>
            <div>Teknisi Pelaksana</div>
            <div class="sig-space"></div>
            <b><?= $h($bk['technician_name'] ?: '( .................... )') ?></b>
          </div>
          <div>
            <div>Pelanggan / Penerima</div>
            <div class="sig-space"></div>
            <b><?= $h($bk['full_name']) ?></b>
          </div>
        </div>
      </div>
    </body>
    </html>
    <?php
    exit;
}

if ($type === 'promise') {
    $prId = (int) ($_GET['promise_id'] ?? 0);
    $pr = $db->queryOne(
        'SELECT pp.*, i.invoice_no, i.billing_period, i.due_date, i.total_amount, i.paid_amount,
                c.full_name, c.customer_code, c.identity_no, c.address, c.phone, c.pppoe_username, p.name AS package_name
         FROM payment_promises pp
         JOIN invoices i ON i.id = pp.invoice_id
         JOIN customers c ON c.id = pp.customer_id
         LEFT JOIN packages p ON p.id = i.package_id
         WHERE pp.id = :id',
        [':id' => $prId]
    );
    if (!$pr) {
        http_response_code(404);
        echo 'Surat Janji Bayar tidak ditemukan.';
        exit;
    }
    $rem = max(0, (float) $pr['total_amount'] - (float) ($pr['paid_amount'] ?? 0));
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
      <meta charset="UTF-8">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
      <title>Surat Janji Bayar — <?= $h($pr['letter_no']) ?></title>
      <style>
        body { font-family: 'Plus Jakarta Sans', 'Inter', system-ui, sans-serif; background: #0f172a; padding: 24px 16px; color: #0f172a; margin: 0; }
        .actions { max-width: 800px; margin: 0 auto 14px; text-align: right; }
        .btn { padding: 9px 18px; border-radius: 9px; border: none; font-weight: 700; cursor: pointer; background: #00d4ff; color: #03111f; }
        .sheet { max-width: 800px; margin: 0 auto; background: #fff; border-radius: 16px; padding: 42px 48px; position: relative; overflow: hidden; box-shadow: 0 24px 60px rgba(0,0,0,0.45); line-height: 1.65; font-size: 13.5px; }
        .top-bar { position: absolute; top: 0; left: 0; right: 0; height: 6px; background: linear-gradient(90deg, <?= $h($invAccent) ?>, #00d4ff, #10b981); }
        .kop { border-bottom: 2.5px solid #0f172a; padding-bottom: 14px; margin-bottom: 22px; display: flex; <?= $invLogoPos === 'center' ? 'flex-direction: column; align-items: center; gap: 10px;' : 'justify-content: space-between; align-items: center; gap: 16px;' ?> position: relative; z-index: 1; }
        .sheet > *:not(.top-bar) { position: relative; z-index: 1; }
        .title { text-align: center; margin-bottom: 20px; }
        .title h2 { margin: 0; font-size: 18px; letter-spacing: 0.04em; text-decoration: underline; }
        .box { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 10px; padding: 14px 18px; margin: 14px 0; }
        .row { display: grid; grid-template-columns: 180px 14px 1fr; margin-bottom: 4px; }
        .sig-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-top: 34px; text-align: center; }
        .meterai { width: 105px; height: 48px; border: 1px dashed #94a3b8; margin: 8px auto; display: flex; align-items: center; justify-content: center; font-size: 10px; color: #64748b; }
        @media print { .actions { display: none; } body { background: #fff; padding: 0; } .sheet { box-shadow: none; padding: 24px; } }
      </style>
    </head>
    <body>
      <div class="actions"><button class="btn" onclick="window.print()">🖨 Cetak / Simpan PDF Surat Janji</button></div>
      <div class="sheet">
        <div class="top-bar"></div>
        <?= $renderWatermarkHtml() ?>
        <div class="kop">
          <?= $renderPrintBrandBlock(false) ?>
          <div style="text-align:<?= $invLogoPos === 'center' ? 'center' : 'right' ?>;flex-shrink:0;">
            <span style="padding:5px 12px;border-radius:99px;font-weight:800;font-size:11.5px;background:<?= $pr['status'] === 'fulfilled' ? '#dcfce7;color:#15803d' : ($pr['status'] === 'breached' ? '#fee2e2;color:#b91c1c' : '#fef3c7;color:#b45309') ?>;">
              STATUS: <?= strtoupper($h($pr['status'])) ?>
            </span>
          </div>
        </div>

        <div class="title">
          <h2>SURAT PERJANJIAN PEMBAYARAN TAGIHAN (JANJI BAYAR)</h2>
          <div style="font-family:'JetBrains Mono',Consolas,monospace;font-size:13px;color:#475569;margin-top:4px;">Nomor: <?= $h($pr['letter_no']) ?></div>
        </div>

        <p>Yang bertanda tangan di bawah ini, pelanggan layanan internet <b><?= $h($st['isp_name'] ?? 'VizBill') ?></b>:</p>
        <div class="box">
          <div class="row"><span>Nama Pelanggan</span><span>:</span><b><?= $h($pr['full_name']) ?></b></div>
          <div class="row"><span>ID Pelanggan / PPPoE</span><span>:</span><span style="font-family:'JetBrains Mono',Consolas,monospace;"><?= $h($pr['customer_code']) ?> / <?= $h($pr['pppoe_username']) ?></span></div>
          <div class="row"><span>NIK / Identitas</span><span>:</span><span><?= $h($pr['identity_no'] ?: '-') ?></span></div>
          <div class="row"><span>Nomor WhatsApp</span><span>:</span><span><?= $h($pr['phone']) ?></span></div>
          <div class="row"><span>Alamat Pemasangan</span><span>:</span><span><?= $h($pr['address']) ?></span></div>
        </div>

        <p>Dengan ini menyatakan secara sadar dan bertanggung jawab bahwa saya memiliki kewajiban tagihan layanan internet sebagai berikut:</p>
        <div class="box" style="border-left:4px solid #0284c7;">
          <div class="row"><span>Nomor Invoice</span><span>:</span><b style="font-family:'JetBrains Mono',Consolas,monospace;"><?= $h($pr['invoice_no']) ?> (Periode <?= $h($pr['billing_period']) ?>)</b></div>
          <div class="row"><span>Paket Layanan</span><span>:</span><span><?= $h($pr['package_name']) ?></span></div>
          <div class="row"><span>Total Tagihan</span><span>:</span><span style="font-family:'JetBrains Mono',Consolas,monospace;"><?= $rp($pr['total_amount']) ?> (Sudah dibayar: <?= $rp($pr['paid_amount']) ?>)</span></div>
          <div class="row"><span>Sisa Wajib Lunasi</span><span>:</span><b style="font-family:'JetBrains Mono',Consolas,monospace;font-size:15px;color:#b91c1c;"><?= $rp($rem) ?></b></div>
          <div class="row"><span>Tanggal Janji Bayar</span><span>:</span><b style="color:#0284c7;font-size:15px;"><?= $h($pr['promised_date']) ?></b></div>
          <div class="row"><span>Alasan / Komitmen</span><span>:</span><span><?= $h($pr['reason']) ?></span></div>
        </div>

        <p><b>Ketentuan Perjanjian:</b></p>
        <ol style="margin-top:0;">
          <li>Pelanggan berkomitmen penuh melunasi sisa tagihan sebesar <b><?= $rp($rem) ?></b> selambat-lambatnya pada tanggal <b><?= $h($pr['promised_date']) ?></b> melalui QRIS, Virtual Account, Transfer Bank, atau Loket resmi.</li>
          <li>Selama masa janji bayar aktif, sistem <b><?= $h($st['isp_name'] ?? 'VizBill') ?></b> menunda isolir otomatis<?= !empty($pr['auto_unisolir']) ? ' dan membuka kembali akses internet sementara' : '' ?>.</li>
          <li>Apabila melewati tanggal <b><?= $h($pr['promised_date']) ?></b> pembayaran belum diterima, maka surat janji ini berstatus <b>WANPRESTASI</b> dan sistem berhak mengeksekusi <b>Auto-Isolir Otomatis</b> tanpa pemberitahuan ulang.</li>
        </ol>

        <div style="text-align:right;margin-top:16px;">Diterbitkan pada: <?= date('d/m/Y H:i', strtotime($pr['created_at'])) ?> WIB</div>
        <div class="sig-grid">
          <div>
            <div>Petugas Billing / Penanggung Jawab</div>
            <div style="height:64px;"></div>
            <b><?= $h($pr['created_by'] ?: 'Finance Billing') ?></b>
          </div>
          <div>
            <div>Pelanggan Yang Berjanji</div>
            <div class="meterai">Meterai Rp 10.000</div>
            <b><?= $h($pr['full_name']) ?></b>
          </div>
        </div>
      </div>
    </body>
    </html>
    <?php
    exit;
}

if ($type === 'payslip') {
    $pid = (int) ($_GET['payroll_id'] ?? 0);
    $pay = $db->queryOne(
        'SELECT p.*, e.employee_code, e.full_name, e.nik_ktp, e.npwp, e.department, e.position, e.employment_type,
                e.bank_name, e.bank_account, e.bank_holder, e.ptkp_status, pop.code AS pop_code, pop.name AS pop_name
         FROM payrolls p
         JOIN employees e ON e.id = p.employee_id
         LEFT JOIN pops pop ON pop.id = p.pop_id
         WHERE p.id = :id',
        [':id' => $pid]
    );
    if (!$pay) {
        http_response_code(404);
        echo 'Slip gaji tidak ditemukan.';
        exit;
    }
    $bd = json_decode((string) ($pay['breakdown_json'] ?? '{}'), true) ?: [];
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
      <meta charset="UTF-8">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
      <title>Slip Gaji — <?= $h($pay['slip_no']) ?></title>
      <style>
        body { font-family: 'Plus Jakarta Sans', 'Inter', system-ui, sans-serif; background: #0f172a; padding: 24px 16px; color: #0f172a; margin: 0; }
        .actions { max-width: 820px; margin: 0 auto 14px; text-align: right; }
        .btn { padding: 9px 18px; border-radius: 9px; border: none; font-weight: 700; cursor: pointer; background: #00d4ff; color: #03111f; }
        .sheet { max-width: 820px; margin: 0 auto; background: #fff; border-radius: 16px; padding: 36px 42px; position: relative; overflow: hidden; box-shadow: 0 24px 60px rgba(0,0,0,0.45); }
        .top-bar { position: absolute; top: 0; left: 0; right: 0; height: 6px; background: linear-gradient(90deg, <?= $h($invAccent) ?>, #10b981, #eab308); }
        .head { display: flex; <?= $invLogoPos === 'center' ? 'flex-direction: column; align-items: center; gap: 12px;' : 'justify-content: space-between; align-items: flex-start; gap: 16px;' ?> border-bottom: 2px solid #e2e8f0; padding-bottom: 18px; margin-bottom: 20px; position: relative; z-index: 1; }
        .sheet > *:not(.top-bar) { position: relative; z-index: 1; }
        .grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 22px; margin-bottom: 20px; font-size: 13px; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th { background: #f1f5f9; text-align: left; padding: 9px 12px; font-size: 11px; text-transform: uppercase; letter-spacing: 0.05em; color: #475569; }
        td { padding: 8px 12px; border-bottom: 1px solid #e2e8f0; }
        .right { text-align: right; font-family: 'JetBrains Mono', 'Cascadia Code', Consolas, monospace; }
        .thp-box { background: linear-gradient(135deg, #0f172a, #1e293b); color: #fff; border-radius: 14px; padding: 18px 22px; display: flex; justify-content: space-between; align-items: center; margin-top: 18px; }
        .sig-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-top: 34px; text-align: center; font-size: 12.5px; }
        @media print { .actions { display: none; } body { background: #fff; padding: 0; } .sheet { box-shadow: none; padding: 20px; } }
      </style>
    </head>
    <body>
      <div class="actions"><button class="btn" onclick="window.print()">🖨 Cetak / Simpan PDF Slip Gaji</button></div>
      <div class="sheet">
        <div class="top-bar"></div>
        <?= $renderWatermarkHtml() ?>
        <div class="head">
          <?= $renderPrintBrandBlock(false) ?>
          <div style="text-align:<?= $invLogoPos === 'center' ? 'center' : 'right' ?>;flex-shrink:0;">
            <div style="font-size:20px;font-weight:800;color:<?= $h($invAccent) ?>;">SLIP GAJI KARYAWAN</div>
            <div style="font-family:'JetBrains Mono',Consolas,monospace;font-weight:700;font-size:13px;"><?= $h($pay['slip_no']) ?> • Periode <?= $h($pay['period']) ?></div>
            <div style="margin-top:6px;"><span style="padding:4px 12px;border-radius:99px;font-size:11.5px;font-weight:800;background:<?= $pay['status'] === 'paid' ? '#dcfce7;color:#15803d' : '#fef3c7;color:#b45309' ?>;"><?= strtoupper($h($pay['status'])) ?></span></div>
          </div>
        </div>

        <div class="grid2" style="background:#f8fafc;padding:14px 16px;border-radius:12px;border:1px solid #e2e8f0;">
          <div>
            <div><b>Nama:</b> <?= $h($pay['full_name']) ?> (<?= $h($pay['employee_code']) ?>)</div>
            <div><b>Jabatan:</b> <?= $h($pay['position']) ?> — <?= $h($pay['department']) ?></div>
            <div><b>Status / PTKP:</b> <?= $h($pay['employment_type']) ?> / <?= $h($pay['ptkp_status']) ?></div>
          </div>
          <div>
            <div><b>POP / Cabang:</b> <?= $h($pay['pop_code'] ?: 'PUSAT') ?> (<?= $h($pay['pop_name'] ?: '-') ?>)</div>
            <div><b>Rekening Transfer:</b> <?= $h($pay['bank_name']) ?> <?= $h($pay['bank_account']) ?> a.n <?= $h($pay['bank_holder']) ?></div>
            <div><b>NPWP:</b> <?= $h($pay['npwp'] ?: '-') ?></div>
          </div>
        </div>

        <div class="grid2">
          <div>
            <h4 style="margin:0 0 8px;color:#15803d;">A. PENDAPATAN &amp; INSENTIF</h4>
            <table>
              <thead><tr><th>Komponen</th><th class="right">Nominal</th></tr></thead>
              <tbody>
                <tr><td>Gaji Pokok</td><td class="right"><?= $rp($pay['base_salary']) ?></td></tr>
                <tr><td>Tunjangan Jabatan</td><td class="right"><?= $rp($bd['position_allowance'] ?? 0) ?></td></tr>
                <tr><td>Tunjangan Transportasi</td><td class="right"><?= $rp($bd['transport_allowance'] ?? 0) ?></td></tr>
                <tr><td>Tunjangan Makan</td><td class="right"><?= $rp($bd['meal_allowance'] ?? 0) ?></td></tr>
                <?php if ((float) $pay['smart_isp_incentive'] > 0): ?>
                  <tr><td><b>Insentif Cerdas ISP</b><div style="font-size:11px;color:#64748b;"><?= $h($bd['smart_isp_reason'] ?? '') ?></div></td><td class="right" style="color:#15803d;font-weight:700;"><?= $rp($pay['smart_isp_incentive']) ?></td></tr>
                <?php endif; ?>
                <?php foreach (($bd['incentives'] ?? []) as $inc): ?>
                  <tr><td><?= $h($inc['title']) ?><div style="font-size:11px;color:#64748b;"><?= $h($inc['category']) ?></div></td><td class="right" style="color:#15803d;"><?= $rp($inc['amount']) ?></td></tr>
                <?php endforeach; ?>
                <tr style="background:#f0fdf4;font-weight:800;"><td>TOTAL BRUTO</td><td class="right"><?= $rp($pay['gross_salary']) ?></td></tr>
              </tbody>
            </table>
          </div>

          <div>
            <h4 style="margin:0 0 8px;color:#b91c1c;">B. POTONGAN &amp; PAJAK</h4>
            <table>
              <thead><tr><th>Komponen</th><th class="right">Nominal</th></tr></thead>
              <tbody>
                <tr><td>BPJS Kesehatan (1%)</td><td class="right"><?= $rp($bd['bpjs_kesehatan'] ?? 0) ?></td></tr>
                <tr><td>BPJS Ketenagakerjaan (2%)</td><td class="right"><?= $rp($bd['bpjs_tk'] ?? 0) ?></td></tr>
                <tr><td>PPh 21 (TER <?= $h($pay['ptkp_status']) ?>)</td><td class="right"><?= $rp($pay['pph21_deduction']) ?></td></tr>
                <?php foreach (($bd['deductions'] ?? []) as $ded): ?>
                  <tr><td><?= $h($ded['title']) ?><div style="font-size:11px;color:#64748b;"><?= $h($ded['category']) ?></div></td><td class="right" style="color:#b91c1c;"><?= $rp($ded['amount']) ?></td></tr>
                <?php endforeach; ?>
                <tr style="background:#fef2f2;font-weight:800;"><td>TOTAL POTONGAN</td><td class="right"><?= $rp($pay['total_deductions']) ?></td></tr>
              </tbody>
            </table>
          </div>
        </div>

        <div class="thp-box">
          <div>
            <div style="font-size:11px;letter-spacing:0.1em;color:#94a3b8;font-weight:700;">TAKE HOME PAY (GAJI BERSIH DITERIMA)</div>
            <div style="font-size:12px;color:#cbd5e1;margin-top:2px;">Ditransfer ke <?= $h($pay['bank_name']) ?> <?= $h($pay['bank_account']) ?><?= $pay['paid_at'] ? ' pada ' . $h($pay['paid_at']) : '' ?></div>
          </div>
          <div style="font-family:'JetBrains Mono',Consolas,monospace;font-size:26px;font-weight:800;color:#00d4ff;"><?= $rp($pay['net_salary']) ?></div>
        </div>

        <div class="sig-grid">
          <div><div>Disetujui Oleh (HR / Finance)</div><div style="height:56px;"></div><b><?= $h($pay['created_by'] ?: 'Finance Manager') ?></b></div>
          <div><div>Diterima Oleh (Karyawan)</div><div style="height:56px;"></div><b><?= $h($pay['full_name']) ?></b></div>
        </div>
      </div>
    </body>
    </html>
    <?php
    exit;
}

if ($type === 'biller_receipt') {
    $txNo = trim((string) ($_GET['tx_no'] ?? ''));
    $tx = $db->queryOne(
        'SELECT t.*, r.code AS reseller_code, r.name AS reseller_name, r.owner_name, r.phone AS reseller_phone,
                r.address AS reseller_address, r.biller_admin_charge,
                i.invoice_no, i.billing_period, i.total_amount AS inv_total, i.paid_amount AS inv_paid, i.status AS inv_status,
                c.customer_code, c.full_name AS cust_name, c.pppoe_username, c.area AS cust_area, p.name AS pkg_name
         FROM reseller_transactions t
         JOIN resellers r ON r.id = t.reseller_id
         LEFT JOIN invoices i ON i.id = t.reference_id AND t.reference_type = \'invoice\'
         LEFT JOIN customers c ON c.id = i.customer_id
         LEFT JOIN packages p ON p.id = i.package_id
         WHERE t.tx_no = :n',
        [':n' => $txNo]
    );
    if (!$tx) {
        http_response_code(404);
        echo 'Struk transaksi Loket Biller tidak ditemukan.';
        exit;
    }
    $billAmt = (float) ($tx['gross_amount'] ?? 0);
    $adminFee = (float) ($tx['biller_admin_charge'] ?? 0);
    $totalCash = $billAmt + $adminFee;
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
      <meta charset="UTF-8">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
      <title>Struk Loket Biller — <?= $h($tx['tx_no']) ?></title>
      <style>
        body { font-family: 'JetBrains Mono', Consolas, monospace; background: #0f172a; margin: 0; padding: 20px; display: flex; flex-direction: column; align-items: center; }
        .bar { margin-bottom: 14px; display: flex; gap: 8px; }
        .btn { padding: 8px 16px; border: none; border-radius: 8px; background: #00d4ff; color: #03111f; font-weight: 800; cursor: pointer; font-family: 'Plus Jakarta Sans', 'Inter', sans-serif; }
        .paper { width: 58mm; background: #fff; color: #000; padding: 12px 10px; border-radius: 6px; font-size: 11px; line-height: 1.45; box-shadow: 0 18px 40px rgba(0,0,0,0.45); }
        .c { text-align: center; }
        .b { font-weight: 700; }
        .sep { border-top: 1px dashed #334155; margin: 7px 0; }
        .row { display: flex; justify-content: space-between; gap: 6px; }
        .stamp { border: 1.5px solid #0f172a; padding: 3px 8px; display: inline-block; font-weight: 800; letter-spacing: 1px; margin: 6px 0; }
        @media print { body { background: #fff; padding: 0; } .bar { display: none; } .paper { box-shadow: none; width: 58mm; padding: 4px; } }
      </style>
    </head>
    <body>
      <div class="bar"><button class="btn" onclick="window.print()">🖨 Cetak Struk 58mm</button></div>
      <div class="paper">
        <div class="c">
          <?php if ($thermalLogo && $invLogoSrc !== ''): $thInvH = max(12, min(96, (int) round($invLogoHeight * 0.65))); ?>
            <img src="<?= $h($invLogoSrc) ?>" alt="" style="max-height:<?= $thInvH ?>px;max-width:175px;width:auto;object-fit:contain;margin-bottom:4px;<?= $invLogoTone === 'light' ? 'filter:grayscale(100%) invert(1) contrast(165%);' : '' ?>"><br>
          <?php endif; ?>
          <div class="b" style="font-size:13px;"><?= $h($st['isp_name'] ?? 'VizBill') ?></div>
          <div style="font-size:10px;">LOKET PEMBAYARAN RESMI</div>
          <div class="b" style="margin-top:3px;"><?= $h($tx['reseller_name']) ?></div>
          <div style="font-size:9.5px;">Agen: <?= $h($tx['reseller_code']) ?> • <?= $h($tx['reseller_phone']) ?></div>
        </div>
        <div class="sep"></div>
        <div class="row"><span>No Ref</span><span class="b"><?= $h($tx['tx_no']) ?></span></div>
        <div class="row"><span>Tanggal</span><span><?= $h(substr((string) $tx['created_at'], 0, 16)) ?></span></div>
        <div class="row"><span>Kasir</span><span><?= $h($tx['created_by']) ?></span></div>
        <div class="sep"></div>
        <div class="row"><span>Pelanggan</span><span class="b"><?= $h($tx['cust_name'] ?: ($tx['customer_name'] ?: '-')) ?></span></div>
        <?php if (!empty($tx['customer_code'])): ?><div class="row"><span>ID Plg</span><span><?= $h($tx['customer_code']) ?></span></div><?php endif; ?>
        <?php $dispInv = $tx['invoice_no'] ?: ($tx['reference_code'] ?? ''); if ($dispInv !== ''): ?><div class="row"><span>Invoice</span><span><?= $h($dispInv) ?></span></div><?php endif; ?>
        <?php if (!empty($tx['billing_period'])): ?><div class="row"><span>Periode</span><span><?= $h($tx['billing_period']) ?></span></div><?php endif; ?>
        <?php if (!empty($tx['pkg_name'])): ?><div class="row"><span>Paket</span><span><?= $h($tx['pkg_name']) ?></span></div><?php endif; ?>
        <div class="sep"></div>
        <div class="row"><span>Tagihan</span><span><?= $rp($billAmt) ?></span></div>
        <div class="row"><span>Adm Loket</span><span><?= $rp($adminFee) ?></span></div>
        <div class="row b" style="font-size:12.5px;margin-top:3px;"><span>TOTAL BAYAR</span><span><?= $rp($totalCash) ?></span></div>
        <div class="sep"></div>
        <div class="c">
          <div class="stamp"><?= ($tx['inv_status'] ?? 'paid') === 'paid' ? 'LUNAS / AKTIF' : 'BAYAR SEBAGIAN' ?></div>
          <div style="font-size:9.5px;margin-top:4px;">Simpan struk ini sebagai bukti pembayaran sah.<br>Terima kasih telah membayar tepat waktu.</div>
        </div>
      </div>
    </body>
    </html>
    <?php
    exit;
}

if ($type === 'vouchers') {
    $batch = trim((string) ($_GET['batch'] ?? ''));
    $idsRaw = trim((string) ($_GET['ids'] ?? ''));
    $idList = [];
    if ($idsRaw !== '') {
        foreach (explode(',', $idsRaw) as $p) {
            $iv = (int) trim($p);
            if ($iv > 0) $idList[] = $iv;
        }
        $idList = array_slice(array_values(array_unique($idList)), 0, 500);
    }
    $rawCols = (int) ($_GET['cols'] ?? 3);
    $cols = in_array($rawCols, [3, 4, 5], true) ? $rawCols : 3;
    $defVtpl = in_array($brand['voucher_template'] ?? 'modern', BrandingService::VOUCHER_TEMPLATES, true) ? $brand['voucher_template'] : 'modern';
    $reqVtpl = trim((string) ($_GET['vtpl'] ?? ''));
    $vtpl = in_array($reqVtpl, BrandingService::VOUCHER_TEMPLATES, true) ? $reqVtpl : $defVtpl;
    if ($vtpl === 'thermal_mini' && !isset($_GET['cols'])) {
        $cols = 4;
    }

    if (!empty($idList)) {
        $ph = implode(',', array_fill(0, count($idList), '?'));
        $vouchers = $db->query("SELECT v.*, p.name AS pkg_name, p.speed_down_mbps, p.speed_up_mbps FROM vouchers v LEFT JOIN packages p ON p.id = v.package_id WHERE v.id IN ({$ph}) ORDER BY v.id DESC", $idList);
        if ($batch === '' && !empty($vouchers)) {
            $batch = count($vouchers) . ' Voucher Terpilih';
        }
        $vcrScopeQs = 'ids=' . urlencode(implode(',', $idList));
    } elseif ($batch !== '') {
        $vouchers = $db->query('SELECT v.*, p.name AS pkg_name, p.speed_down_mbps, p.speed_up_mbps FROM vouchers v LEFT JOIN packages p ON p.id = v.package_id WHERE v.batch_code = :b ORDER BY v.id ASC', [':b' => $batch]);
        $vcrScopeQs = 'batch=' . urlencode($batch);
    } else {
        $vouchers = $db->query('SELECT v.*, p.name AS pkg_name, p.speed_down_mbps, p.speed_up_mbps FROM vouchers v LEFT JOIN packages p ON p.id = v.package_id ORDER BY v.id DESC LIMIT 24');
        $vcrScopeQs = 'batch=';
    }
    $totalGross = array_sum(array_map(fn($x) => (float) ($x['price'] ?? 0), $vouchers));
    $resellerLbl = !empty($vouchers[0]['reseller_name']) ? ' • Reseller: ' . $vouchers[0]['reseller_name'] : '';

    $vtplList = [
        'modern'       => '✨ Modern Card',
        'mikhmon'      => '🎨 Mikhmon Warna',
        'ticket'       => '🎟 Tiket Kupon',
        'neon'         => '⚡ Cyber Dark',
        'thermal_mini' => '🖨 Hemat Tinta',
    ];

    $priceColor = static function (float $price): string {
        if ($price <= 3000) return '#059669';      // Emerald (3rb)
        if ($price <= 6000) return '#0284c7';      // Sky Blue (5rb)
        if ($price <= 15000) return '#d97706';     // Amber (10rb-15rb)
        if ($price <= 35000) return '#7c3aed';     // Violet (20rb-35rb)
        return '#dc2626';                          // Crimson (>35rb / Bulanan)
    };
    $codeFont = $cols === 5 ? '13px' : ($cols === 4 ? '15.5px' : '19px');
    $sepFont  = $cols === 5 ? '11.5px' : ($cols === 4 ? '13.5px' : '15.5px');
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
      <meta charset="UTF-8">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
      <title>Cetak Voucher Hotspot — <?= $h($batch ?: 'Terbaru') ?> (<?= $h($vtplList[$vtpl] ?? 'Modern') ?>)</title>
      <style>
        * { box-sizing: border-box; }
        @page { size: A4 portrait; margin: 6mm; }
        body { font-family: 'Plus Jakarta Sans', 'Inter', system-ui, sans-serif; margin: 0; padding: 18px 14px 36px; background: #0f172a; color: #0f172a; }
        .no-print { width: 210mm; max-width: 100%; margin: 0 auto 14px; padding: 11px 15px; background: rgba(15,23,42,0.92); color: #f8fafc; border: 1px solid rgba(148,163,184,0.24); border-radius: 14px; display: flex; flex-direction: column; gap: 9px; }
        .bar-row { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; }
        .pill-group { display: flex; gap: 5px; flex-wrap: wrap; align-items: center; }
        .pill { padding: 5px 10px; border-radius: 8px; text-decoration: none; font-size: 11.5px; font-weight: 700; color: #cbd5e1; background: rgba(255,255,255,0.07); border: 1px solid rgba(148,163,184,0.2); transition: all 0.15s; }
        .pill:hover { background: rgba(255,255,255,0.16); color: #fff; }
        .pill.active { background: <?= $h($invAccent) ?>; color: #fff; border-color: <?= $h($invAccent) ?>; }
        .btn-print { padding: 7px 14px; border-radius: 9px; border: none; background: #00d4ff; color: #03111f; font-weight: 800; cursor: pointer; font-size: 12px; }

        .sheet-wrap { width: 210mm; max-width: 100%; min-height: 120mm; margin: 0 auto; background: #fff; border-radius: 12px; padding: 7mm; box-shadow: 0 20px 50px rgba(0,0,0,0.45); }
        .grid { display: grid; grid-template-columns: repeat(<?= $cols ?>, minmax(0, 1fr)); gap: <?= $cols === 5 ? '5px' : ($cols === 4 ? '7px' : '10px') ?>; }
        .vcard { background: #fff; border: 1.5px dashed #475569; border-radius: 8px; padding: <?= $cols === 5 ? '6px 7px' : ($cols === 4 ? '8px 9px' : '10px 12px') ?>; page-break-inside: avoid; position: relative; overflow: hidden; }
        .v-bar { position: absolute; top: 0; left: 0; right: 0; height: 3.5px; background: <?= $h($invAccent) ?>; }
        .v-top { display: flex; justify-content: space-between; align-items: center; gap: 4px; font-size: <?= $cols === 5 ? '8.5px' : ($cols === 4 ? '9.5px' : '10.5px') ?>; font-weight: 800; color: <?= $h($invAccent) ?>; border-bottom: 1px solid #e2e8f0; padding-bottom: 4px; margin-top: 2px; }
        .v-price { background: <?= $h($invAccent) ?>; color: #fff; padding: 1.5px 6px; border-radius: 99px; font-family: 'JetBrains Mono', 'Cascadia Code', Consolas, monospace; font-size: <?= $cols === 5 ? '8.5px' : ($cols === 4 ? '9.5px' : '10.5px') ?>; white-space: nowrap; flex-shrink: 0; }
        .v-cred { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 7px; padding: <?= $cols === 5 ? '4px 3px' : ($cols === 4 ? '5px 4px' : '7px 8px') ?>; margin: 6px 0; text-align: center; }
        .v-lbl { font-size: <?= $cols === 5 ? '7px' : '8px' ?>; color: #64748b; text-transform: uppercase; letter-spacing: 0.05em; }
        .v-code { font-family: 'JetBrains Mono', 'Cascadia Code', Consolas, monospace; font-size: <?= $cols === 5 ? '12px' : ($cols === 4 ? '14px' : '17px') ?>; font-weight: 800; letter-spacing: 1px; color: #0f172a; line-height: 1.2; word-break: break-all; }
        .v-pass { font-family: 'JetBrains Mono', 'Cascadia Code', Consolas, monospace; font-size: <?= $cols === 5 ? '9.5px' : '11px' ?>; color: #334155; margin-top: 2px; }
        .v-foot { display: flex; justify-content: space-between; gap: 4px; font-size: <?= $cols === 5 ? '7.5px' : ($cols === 4 ? '8.5px' : '9.5px') ?>; color: #475569; }
        .v-foot span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .v-dns { text-align: center; font-size: <?= $cols === 5 ? '7px' : '8px' ?>; color: #64748b; margin-top: 4px; border-top: 1px dotted #e2e8f0; padding-top: 3px; font-family: 'JetBrains Mono', 'Cascadia Code', Consolas, monospace; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

        /* ===== TEMPLATE 2: MIKHMON CLASSIC WARNA OTOMATIS ===== */
        .vtpl-mikhmon .vcard { padding: 0; border: 1.5px solid #334155; border-radius: 6px; }
        .vtpl-mikhmon .v-bar { display: none; }
        .vtpl-mikhmon .v-top { background: var(--mk-color); color: #fff; margin: 0; padding: 6px 9px; border-bottom: 1.5px solid #0f172a; }
        .vtpl-mikhmon .v-price { background: #fff; color: #0f172a; font-weight: 900; border-radius: 4px; padding: 1px 6px; }
        .vtpl-mikhmon .v-body { padding: <?= $cols >= 4 ? '6px 8px' : '8px 10px' ?>; }
        .vtpl-mikhmon .v-cred { background: #fff; border: 1.5px dashed var(--mk-color); border-radius: 5px; margin: 4px 0 6px; }
        .vtpl-mikhmon .v-code { color: #0f172a; }
        .vtpl-mikhmon .v-dns { background: #f1f5f9; border-top: 1px solid #cbd5e1; margin: 6px -10px -8px; padding: 4px 8px; color: #334155; font-weight: 600; }

        /* ===== TEMPLATE 3: TIKET SOBEK / KUPON ===== */
        .vtpl-ticket .vcard { padding: 0; border: 1.5px solid #475569; border-radius: 10px; display: grid; grid-template-columns: <?= $cols >= 4 ? '54px' : '66px' ?> 1fr; }
        .vtpl-ticket .v-bar { display: none; }
        .vtpl-ticket .t-stub { background: linear-gradient(180deg, <?= $h($invAccent) ?>, #0f172a); color: #fff; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 8px 4px; border-right: 2px dashed #ffffff; text-align: center; gap: 4px; }
        .vtpl-ticket .t-stub-price { font-family: 'JetBrains Mono', 'Cascadia Code', Consolas, monospace; font-weight: 900; font-size: <?= $cols >= 4 ? '10.5px' : '12px' ?>; background: rgba(255,255,255,0.18); padding: 3px 5px; border-radius: 6px; }
        .vtpl-ticket .t-stub-dur { font-size: 9px; font-weight: 700; opacity: 0.9; }
        .vtpl-ticket .t-main { padding: <?= $cols >= 4 ? '7px 8px' : '9px 11px' ?>; min-width: 0; }
        .vtpl-ticket .v-top { border-bottom: 1px dotted #cbd5e1; margin-top: 0; padding-bottom: 4px; }
        .vtpl-ticket .v-cred { margin: 5px 0; padding: 5px; background: #f8fafc; border: 1px solid #cbd5e1; }

        /* ===== TEMPLATE 4: CYBER DARK / NEON WIFI ===== */
        .vtpl-neon .vcard { background: linear-gradient(145deg, #0b1120 0%, #172554 100%); color: #f8fafc; border: 1.5px solid #38bdf8; border-radius: 12px; }
        .vtpl-neon .v-bar { background: linear-gradient(90deg, #00d4ff, #a855f7, #f59e0b); height: 4px; }
        .vtpl-neon .v-top { color: #38bdf8; border-bottom: 1px solid rgba(148,163,184,0.22); }
        .vtpl-neon .v-price { background: #fbbf24; color: #03111f; font-weight: 900; }
        .vtpl-neon .v-cred { background: rgba(15,23,42,0.85); border: 1px solid rgba(56,189,248,0.45); }
        .vtpl-neon .v-lbl { color: #94a3b8; }
        .vtpl-neon .v-code { color: #38bdf8; }
        .vtpl-neon .v-pass { color: #fbbf24; }
        .vtpl-neon .v-foot { color: #cbd5e1; }
        .vtpl-neon .v-dns { color: #94a3b8; border-top: 1px dotted rgba(148,163,184,0.25); }

        /* ===== TEMPLATE 5: HEMAT TINTA / MONOKROM MINI ===== */
        .vtpl-thermal_mini .vcard { background: #fff; color: #000; border: 1px dashed #000; border-radius: 3px; padding: 6px 7px; }
        .vtpl-thermal_mini .v-bar { display: none; }
        .vtpl-thermal_mini .v-top { color: #000; border-bottom: 1px solid #000; margin-top: 0; padding-bottom: 3px; font-size: 9.5px; }
        .vtpl-thermal_mini .v-price { background: transparent; color: #000; border: 1px solid #000; border-radius: 3px; padding: 0 5px; font-weight: 900; }
        .vtpl-thermal_mini .v-cred { background: #fff; border: 1px solid #000; border-radius: 3px; margin: 5px 0; padding: 4px; }
        .vtpl-thermal_mini .v-lbl { color: #000; }
        .vtpl-thermal_mini .v-code { color: #000; }
        .vtpl-thermal_mini .v-foot { color: #000; font-size: 9px; }
        .vtpl-thermal_mini .v-dns { color: #000; border-top: 1px dotted #000; margin-top: 4px; padding-top: 3px; }

        @media print {
          .no-print { display: none !important; }
          body { background: #fff; margin: 0; padding: 0; }
          .sheet-wrap { width: 100%; min-height: auto; box-shadow: none; padding: 0; border-radius: 0; }
          .vtpl-mikhmon, .vtpl-ticket, .vtpl-neon { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
      </style>
    </head>
    <body>
      <div class="no-print">
        <div class="bar-row">
          <div style="font-size:13px;">
            <b><?= $h($st['isp_name'] ?? 'VizBill') ?></b> — Batch <code style="color:#38bdf8;"><?= $h($batch ?: 'Terbaru') ?></code>
            <span style="color:#94a3b8;">(<?= count($vouchers) ?> Voucher • Total <?= $rp($totalGross) ?><?= $h($resellerLbl) ?>)</span>
          </div>
          <div class="pill-group">
            <span style="font-size:11px;color:#94a3b8;font-weight:700;">Kolom:</span>
            <?php foreach ([3 => '3 Kolom', 4 => '4 Kolom', 5 => '5 Kolom'] as $cNum => $cLbl): ?>
              <a class="pill <?= $cols === $cNum ? 'active' : '' ?>" href="print.php?type=vouchers&<?= $vcrScopeQs ?>&cols=<?= $cNum ?>&vtpl=<?= $h($vtpl) ?>"><?= $cLbl ?></a>
            <?php endforeach; ?>
            <button class="btn-print" onclick="window.print()">🖨 Cetak Lembar Voucher</button>
          </div>
        </div>
        <div class="pill-group">
          <span style="font-size:11px;color:#94a3b8;font-weight:800;text-transform:uppercase;">Template Kartu:</span>
          <?php foreach ($vtplList as $tk => $tl): ?>
            <a class="pill <?= $vtpl === $tk ? 'active' : '' ?>" href="print.php?type=vouchers&<?= $vcrScopeQs ?>&cols=<?= $cols ?>&vtpl=<?= $h($tk) ?>"><?= $h($tl) ?></a>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="sheet-wrap">
      <?php if (empty($vouchers)): ?>
        <div style="padding:36px;text-align:center;color:#475569;">
          <div style="font-size:28px;margin-bottom:8px;">🎫</div>
          <div style="font-weight:700;font-size:15px;color:#0f172a;">Data voucher untuk batch <code><?= $h($batch ?: '-') ?></code> tidak ditemukan.</div>
          <div style="font-size:12.5px;margin-top:4px;">Kemungkinan voucher belum terpakai pada batch ini sudah dihapus atau kode batch tidak tersedia.</div>
        </div>
      <?php else: ?>
      <div class="grid vtpl-<?= $h($vtpl) ?>">
        <?php foreach ($vouchers as $idx => $v):
          $isSep = ($v['user_mode'] ?? 'same') === 'separate' && $v['password'] !== $v['code'];
          $isUnlV = !empty($v['is_unlimited']) || strtolower((string) ($v['session_duration'] ?? '')) === 'unlimited';
          $durLbl = $isUnlV
              ? '∞ Unlimited'
              : (((int) $v['validity_hours'] >= 24 && (int) $v['validity_hours'] % 24 === 0)
                  ? (((int) $v['validity_hours'] / 24) . ' Hari')
                  : ((int) $v['validity_hours'] . ' Jam'));
          $quotaLbl = ((int) ($v['quota_mb'] ?? 0)) > 0
              ? (((int) $v['quota_mb'] >= 1024 ? round(((int) $v['quota_mb']) / 1024, 1) . ' GB' : ((int) $v['quota_mb'] . ' MB')))
              : 'Unlimited';
          $ispSlugDns = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string) ($st['isp_name'] ?? 'vizbill'))) ?: 'vizbill';
          $dns = trim((string) ($v['dns_name'] ?? '')) ?: "wifi.{$ispSlugDns}.net";
          $mkCol = $priceColor((float) ($v['price'] ?? 0));
          $invLightFilter = $invLogoTone === 'light' ? 'filter:invert(1) hue-rotate(180deg) brightness(0.88) contrast(1.12);' : '';
          $vLogoH = max(10, min(44, (int) round($invLogoHeight * 0.30)));
          $vLogoMaxW = (int) round($vLogoH * 3.8);
          $logoStyle = $vtpl === 'thermal_mini'
              ? ('height:' . max(11, $vLogoH - 2) . 'px;max-width:' . $vLogoMaxW . 'px;width:auto;object-fit:contain;filter:grayscale(100%) ' . ($invLogoTone === 'light' ? 'invert(1) contrast(170%);' : 'contrast(160%);'))
              : ($vtpl === 'mikhmon' || $vtpl === 'neon'
                  ? 'height:' . $vLogoH . 'px;max-width:' . ($vLogoMaxW + 8) . 'px;width:auto;object-fit:contain;background:rgba(255,255,255,0.92);padding:1px 3px;border-radius:3px;' . $invLightFilter
                  : 'height:' . $vLogoH . 'px;max-width:' . ($vLogoMaxW + 12) . 'px;width:auto;object-fit:contain;' . $invLightFilter);
        ?>
          <?php if ($vtpl === 'ticket'): ?>
            <div class="vcard">
              <div class="t-stub">
                <div style="font-size:9px;font-weight:800;letter-spacing:0.06em;">✂ WIFI</div>
                <div class="t-stub-price"><?= $rp($v['price']) ?></div>
                <div class="t-stub-dur"><?= $h($durLbl) ?></div>
                <div style="font-size:8px;opacity:0.75;">#<?= $idx + 1 ?></div>
              </div>
              <div class="t-main">
                <div class="v-top">
                  <span style="display:inline-flex;align-items:center;gap:4px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
                    <?php if ($voucherLogo): ?><img src="<?= $h($invLogoSrc) ?>" alt="" style="<?= $logoStyle ?>"><?php endif; ?>
                    <?php if (!$voucherLogo || $invShowName): ?><?= $h($st['isp_name'] ?? 'VizBill WiFi') ?><?php endif; ?>
                  </span>
                  <span style="font-size:8.5px;color:#64748b;font-weight:700;"><?= $h($quotaLbl) ?></span>
                </div>
                <div class="v-cred">
                  <?php if ($isSep): ?>
                    <div class="v-lbl">User / Pass</div>
                    <div class="v-code" style="font-size:<?= $sepFont ?>;"><?= $h($v['code']) ?></div>
                    <div class="v-pass">Pass: <b><?= $h($v['password']) ?></b></div>
                  <?php else: ?>
                    <div class="v-lbl">Kode Voucher</div>
                    <div class="v-code"><?= $h($v['code']) ?></div>
                  <?php endif; ?>
                </div>
                <div class="v-foot">
                  <span><b><?= $h($v['pkg_name'] ?: $v['profile_name']) ?></b></span>
                </div>
                <div class="v-dns">http://<?= $h($dns) ?><?= !empty($v['reseller_name']) ? ' • ' . $h($v['reseller_name']) : '' ?></div>
              </div>
            </div>
          <?php else: ?>
            <div class="vcard" style="--mk-color:<?= $h($mkCol) ?>;">
              <div class="v-bar"></div>
              <div class="v-top">
                <span style="display:inline-flex;align-items:center;gap:5px;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
                  <?php if ($voucherLogo): ?><img src="<?= $h($invLogoSrc) ?>" alt="" style="<?= $logoStyle ?>"><?php endif; ?>
                  <?php if (!$voucherLogo || $invShowName): ?><?= $h($st['isp_name'] ?? 'VizBill WiFi') ?><?php endif; ?>
                </span>
                <span class="v-price"><?= $rp($v['price']) ?></span>
              </div>
              <div class="v-body">
                <div class="v-cred">
                  <?php if ($isSep): ?>
                    <div class="v-lbl">Username / Password</div>
                    <div class="v-code" style="font-size:<?= $sepFont ?>;"><?= $h($v['code']) ?></div>
                    <div class="v-pass">Pass: <b><?= $h($v['password']) ?></b></div>
                  <?php else: ?>
                    <div class="v-lbl">Kode Voucher</div>
                    <div class="v-code"><?= $h($v['code']) ?></div>
                  <?php endif; ?>
                </div>
                <div class="v-foot">
                  <span><b><?= $h($v['pkg_name'] ?: $v['profile_name']) ?></b></span>
                  <span><?= $h($durLbl) ?> • <?= $h($quotaLbl) ?></span>
                </div>
                <div class="v-dns">Login: http://<?= $h($dns) ?><?= !empty($v['reseller_name']) ? ' • ' . $h($v['reseller_name']) : '' ?> • #<?= $idx + 1 ?></div>
              </div>
            </div>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      </div>
    </body>
    </html>
    <?php
    exit;
}

$invoiceId = (int) ($_GET['invoice_id'] ?? 0);
$inv = $db->queryOne(
    'SELECT i.*, c.full_name, c.customer_code, c.address, c.phone, c.area, c.pppoe_username, p.name AS package_name, p.speed_down_mbps, p.speed_up_mbps
     FROM invoices i
     JOIN customers c ON c.id = i.customer_id
     LEFT JOIN packages p ON p.id = i.package_id
     WHERE i.id = :id',
    [':id' => $invoiceId]
);
if (!$inv) {
    http_response_code(404);
    echo 'Invoice tidak ditemukan.';
    exit;
}

$settlementDisc = (float) ($db->queryOne(
    "SELECT COALESCE(SUM(discount_amount), 0) AS s FROM payments WHERE invoice_id = :iid AND COALESCE(validation_status, 'validated') = 'validated'",
    [':iid' => (int) $inv['id']]
)['s'] ?? 0);
$settlementDiscReason = (string) ($db->queryOne(
    "SELECT discount_reason FROM payments WHERE invoice_id = :iid AND COALESCE(validation_status, 'validated') = 'validated' AND COALESCE(discount_amount, 0) > 0 AND COALESCE(discount_reason, '') != '' ORDER BY id DESC LIMIT 1",
    [':iid' => (int) $inv['id']]
)['discount_reason'] ?? '');
$monthlyCustDisc = max(0.0, round((float) ($inv['discount_amount'] ?? 0) - $settlementDisc, 2));

if ($type === 'thermal'):
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <title>Struk Thermal — <?= $h($inv['invoice_no']) ?></title>
  <style>
    body { font-family: 'JetBrains Mono', Consolas, monospace; background: #e2e8f0; padding: 20px; display: flex; flex-direction: column; align-items: center; }
    .ticket { width: 58mm; background: #fff; padding: 12px 10px; color: #000; font-size: 11px; line-height: 1.45; box-shadow: 0 8px 24px rgba(0,0,0,0.15); }
    .center { text-align: center; }
    .line { border-top: 1px dashed #000; margin: 7px 0; }
    .row { display: flex; justify-content: space-between; }
    .bold { font-weight: 700; }
    .btn { margin-bottom: 14px; padding: 8px 16px; border: none; border-radius: 8px; background: #0f172a; color: #fff; font-weight: 700; cursor: pointer; }
    @media print { .btn { display: none; } body { background: #fff; padding: 0; } .ticket { box-shadow: none; width: 100%; } }
  </style>
</head>
<body>
  <button class="btn" onclick="window.print()">🖨 Cetak Struk 58mm</button>
  <div class="ticket">
    <?php if ($thermalLogo): $thRecH = max(14, min(96, (int) round($invLogoHeight * 0.72))); ?>
      <div class="center" style="margin-bottom:6px;">
        <img src="<?= $h($invLogoSrc) ?>" alt="<?= $h($st['isp_name'] ?? 'VizBill') ?>" style="max-height:<?= $thRecH ?>px;max-width:48mm;width:auto;object-fit:contain;filter:grayscale(100%) <?= $invLogoTone === 'light' ? 'invert(1) contrast(170%);' : 'contrast(155%);' ?>">
      </div>
    <?php endif; ?>
    <div class="center bold" style="font-size:13px;"><?= $h($st['isp_name'] ?? 'VizBill') ?></div>
    <div class="center"><?= $h($st['isp_phone'] ?? '') ?></div>
    <div class="line"></div>
    <div class="row"><span>No Inv:</span><span class="bold"><?= $h($inv['invoice_no']) ?></span></div>
    <div class="row"><span>ID Pel:</span><span><?= $h($inv['customer_code']) ?></span></div>
    <div class="row"><span>Nama:</span><span><?= $h($inv['full_name']) ?></span></div>
    <div class="row"><span>Periode:</span><span><?= $h($inv['billing_period']) ?></span></div>
    <div class="line"></div>
    <div class="bold"><?= $h($inv['package_name']) ?></div>
    <div class="row"><span>Tagihan</span><span><?= $rp($inv['subtotal']) ?></span></div>
    <?php if ((float) ($inv['installation_fee'] ?? 0) > 0): ?>
      <div class="row"><span>Biaya PSB</span><span><?= $rp($inv['installation_fee']) ?></span></div>
    <?php endif; ?>
    <div class="row"><span>PPN 11%</span><span><?= $rp($inv['tax_amount']) ?></span></div>
    <?php if ((float) $inv['late_fee'] > 0): ?>
      <div class="row"><span>Denda</span><span><?= $rp($inv['late_fee']) ?></span></div>
    <?php endif; ?>
    <div class="row"><span>Kode Unik</span><span><?= $rp($inv['unique_code']) ?></span></div>
    <?php if ($settlementDisc > 0): ?>
      <div class="row"><span>Diskon Pelunasan</span><span>-<?= $rp($settlementDisc) ?></span></div>
    <?php endif; ?>
    <div class="line"></div>
    <div class="row bold" style="font-size:13px;"><span>TOTAL</span><span><?= $rp($inv['total_amount']) ?></span></div>
    <div class="row"><span>STATUS</span><span class="bold"><?= strtoupper($h($inv['status'])) ?></span></div>
    <?php if ($inv['payment_method']): ?>
      <div class="row"><span>METODE</span><span><?= $h($inv['payment_method']) ?></span></div>
    <?php endif; ?>
    <div class="line"></div>
    <div class="center">Terima kasih atas kepercayaan Anda!</div>
    <div class="center"><?= date('d/m/Y H:i') ?></div>
  </div>
</body>
</html>
<?php exit; endif; ?>
<?php
$tplList = [
    'modern'    => '✨ Modern',
    'corporate' => '🏢 Corporate B2B',
    'minimal'   => '📄 Minimalist',
    'executive' => '👑 Executive',
    'compact'   => '📐 Compact A5',
];
$isDarkHeader = in_array($invTemplate, ['corporate', 'executive'], true);
$paidAmt = (float) ($inv['paid_amount'] ?? 0);
$remainingAmt = max(0.0, round(((float) $inv['total_amount']) - $paidAmt, 2));
$statusLabel = $inv['status'] === 'paid' ? '✓ LUNAS / PAID' : ($inv['status'] === 'partial' ? '◐ BAYAR SEBAGIAN' : ($inv['status'] === 'overdue' ? '! JATUH TEMPO' : 'BELUM BAYAR'));
$statusClass = $inv['status'] === 'paid' ? 'stamp-paid' : ($inv['status'] === 'partial' ? 'stamp-partial' : 'stamp-unpaid');
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <title>Invoice <?= $h($inv['invoice_no']) ?> — <?= $h($tplList[$invTemplate] ?? 'Modern') ?></title>
  <style>
    * { box-sizing: border-box; }
    body { font-family: 'Plus Jakarta Sans', 'Inter', system-ui, sans-serif; background: #0f172a; padding: 24px 16px 40px; color: #0f172a; margin: 0; }
    .actions { max-width: 840px; margin: 0 auto 14px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; background: rgba(15,23,42,0.85); border: 1px solid rgba(148,163,184,0.22); padding: 10px 14px; border-radius: 14px; }
    .tpl-pills { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
    .tpl-pill { padding: 6px 12px; border-radius: 9px; font-size: 12px; font-weight: 700; text-decoration: none; color: #cbd5e1; background: rgba(255,255,255,0.06); border: 1px solid rgba(148,163,184,0.2); transition: all 0.15s; }
    .tpl-pill:hover { background: rgba(255,255,255,0.14); color: #fff; }
    .tpl-pill.active { background: <?= $h($invAccent) ?>; color: #fff; border-color: <?= $h($invAccent) ?>; box-shadow: 0 4px 14px rgba(2,132,199,0.35); }
    .btn { padding: 8px 16px; border-radius: 9px; border: none; font-weight: 700; cursor: pointer; background: #00d4ff; color: #03111f; font-size: 12.5px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
    .btn-ghost { background: rgba(255,255,255,0.1); color: #f8fafc; border: 1px solid rgba(148,163,184,0.25); }

    .sheet { max-width: 840px; margin: 0 auto; background: #fff; border-radius: 16px; padding: 40px 44px; box-shadow: 0 24px 60px rgba(0,0,0,0.45); position: relative; overflow: hidden; }
    .sheet > *:not(.top-bar):not(.lunas-stamp) { position: relative; z-index: 1; }
    .top-bar { position: absolute; top: 0; left: 0; right: 0; height: 6px; background: linear-gradient(90deg, <?= $h($invAccent) ?>, #6366f1, #eab308); }
    .header { display: flex; <?= $invLogoPos === 'center' ? 'flex-direction: column; align-items: center; gap: 14px;' : 'justify-content: space-between; align-items: flex-start; gap: 18px;' ?> border-bottom: 2px solid #e2e8f0; padding-bottom: 22px; margin-bottom: 24px; }
    .inv-title { font-size: 26px; font-weight: 800; color: <?= $h($invAccent) ?>; letter-spacing: 0.04em; line-height: 1.1; }
    .inv-no { font-family: 'JetBrains Mono', 'Cascadia Code', Consolas, monospace; font-weight: 700; margin: 5px 0 10px; font-size: 13.5px; color: #334155; }
    .stamp { display: inline-block; padding: 5px 14px; border-radius: 99px; font-weight: 800; font-size: 12px; letter-spacing: 0.08em; }
    .stamp-paid { background: #dcfce7; color: #15803d; border: 1.5px solid #16a34a; }
    .stamp-partial { background: #f3e8ff; color: #7e22ce; border: 1.5px solid #9333ea; }
    .stamp-unpaid { background: #fee2e2; color: #b91c1c; border: 1.5px solid #dc2626; }
    .lunas-stamp { position: absolute; right: 54px; bottom: 130px; border: 4px solid rgba(22,163,74,0.28); color: rgba(22,163,74,0.28); font-size: 36px; font-weight: 900; letter-spacing: 0.14em; padding: 8px 22px; border-radius: 12px; transform: rotate(-16deg); pointer-events: none; z-index: 2; }
    .meta-grid { display: grid; grid-template-columns: 1.25fr 1fr; gap: 22px; margin-bottom: 24px; font-size: 13.5px; }
    .meta-card { padding: 0; }
    .meta-label { font-size: 10.5px; font-weight: 800; color: #64748b; text-transform: uppercase; letter-spacing: 0.07em; margin-bottom: 5px; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 22px; font-size: 13.5px; }
    th { background: #f1f5f9; text-align: left; padding: 11px 14px; font-size: 11px; text-transform: uppercase; letter-spacing: 0.06em; color: #475569; }
    td { padding: 12px 14px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
    .right { text-align: right; }
    .totals-wrap { display: flex; justify-content: flex-end; }
    .totals { width: 340px; font-size: 13.5px; }
    .totals .row { display: flex; justify-content: space-between; padding: 5px 0; }
    .totals .grand { font-size: 18px; font-weight: 800; color: <?= $h($invAccent) ?>; border-top: 2px solid #0f172a; padding-top: 10px; margin-top: 6px; }
    .bank-box { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 12px; padding: 15px 18px; font-size: 13px; margin-top: 22px; }
    .sig-row { display: none; }

    /* ===== TEMPLATE 2: CORPORATE B2B / INSTANSI ===== */
    .tpl-corporate { padding: 0; border-radius: 12px; border: 1px solid #cbd5e1; }
    .tpl-corporate .top-bar { display: none; }
    .tpl-corporate .header { background: <?= $h($invAccent) ?>; color: #fff; padding: 28px 38px; margin-bottom: 0; border-bottom: 4px solid #0f172a; }
    .tpl-corporate .inv-title { color: #ffffff; font-size: 28px; letter-spacing: 0.08em; }
    .tpl-corporate .inv-no { color: rgba(255,255,255,0.9); }
    .tpl-corporate .body-pad { padding: 28px 38px 34px; }
    .tpl-corporate .meta-grid { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 8px; padding: 16px 20px; }
    .tpl-corporate table { border: 1px solid #cbd5e1; }
    .tpl-corporate th { background: #0f172a; color: #fff; border: 1px solid #0f172a; }
    .tpl-corporate td { border: 1px solid #cbd5e1; }
    .tpl-corporate .totals { background: #f8fafc; border: 1px solid #cbd5e1; padding: 12px 16px; border-radius: 8px; }
    .tpl-corporate .sig-row { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-top: 28px; padding-top: 16px; border-top: 1px dashed #cbd5e1; text-align: center; font-size: 12.5px; color: #334155; }

    /* ===== TEMPLATE 3: MINIMALIST SWISS (HEMAT TINTA) ===== */
    .tpl-minimal { border-radius: 6px; padding: 44px 48px; }
    .tpl-minimal .top-bar { height: 2px; background: #0f172a; }
    .tpl-minimal .header { border-bottom: 1px solid #0f172a; padding-bottom: 18px; }
    .tpl-minimal .inv-title { color: #0f172a; font-weight: 300; font-size: 32px; letter-spacing: 0.16em; }
    .tpl-minimal th { background: transparent; border-top: 1.5px solid #0f172a; border-bottom: 1.5px solid #0f172a; color: #0f172a; padding: 10px 6px; }
    .tpl-minimal td { padding: 12px 6px; border-bottom: 1px solid #e2e8f0; }
    .tpl-minimal .totals .grand { color: #0f172a; border-top: 1.5px solid #0f172a; border-bottom: 3px double #0f172a; padding: 10px 0; }
    .tpl-minimal .bank-box { background: #fff; border: none; border-top: 1px solid #cbd5e1; border-radius: 0; padding: 14px 0 0; }

    /* ===== TEMPLATE 4: EXECUTIVE DARK & GOLD ===== */
    .tpl-executive { padding: 0; border-radius: 16px; }
    .tpl-executive .top-bar { height: 5px; background: linear-gradient(90deg, #f59e0b, <?= $h($invAccent) ?>, #10b981); }
    .tpl-executive .header { background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%); color: #fff; padding: 32px 42px; margin-bottom: 0; border-bottom: 3px solid #f59e0b; }
    .tpl-executive .inv-title { color: #fbbf24; font-size: 28px; letter-spacing: 0.08em; }
    .tpl-executive .inv-no { color: #e2e8f0; }
    .tpl-executive .body-pad { padding: 28px 42px 36px; }
    .tpl-executive .meta-card { background: #f8fafc; border-left: 4px solid <?= $h($invAccent) ?>; padding: 14px 16px; border-radius: 0 10px 10px 0; }
    .tpl-executive .meta-card-right { background: #fffbeb; border-left: 4px solid #f59e0b; padding: 14px 16px; border-radius: 0 10px 10px 0; text-align: left !important; }
    .tpl-executive th { background: #1e293b; color: #f8fafc; }
    .tpl-executive .totals .grand { background: linear-gradient(135deg, #0f172a, #1e293b); color: #fbbf24; border: none; border-radius: 10px; padding: 12px 16px; margin-top: 10px; }
    .tpl-executive .bank-box { background: #f8fafc; border: 1px solid #e2e8f0; border-left: 4px solid #0f172a; }

    /* ===== TEMPLATE 5: COMPACT HEMAT KERTAS (A5 / SETENGAH A4) ===== */
    .tpl-compact { max-width: 720px; padding: 20px 26px; border-radius: 10px; font-size: 12px; }
    .tpl-compact .top-bar { height: 4px; }
    .tpl-compact .header { padding-bottom: 12px; margin-bottom: 12px; border-bottom: 1.5px solid #cbd5e1; }
    .tpl-compact .inv-title { font-size: 20px; }
    .tpl-compact .inv-no { font-size: 12px; margin: 2px 0 6px; }
    .tpl-compact .stamp { font-size: 10.5px; padding: 3px 10px; }
    .tpl-compact .meta-grid { margin-bottom: 12px; font-size: 11.5px; gap: 12px; background: #f8fafc; padding: 10px 12px; border-radius: 8px; }
    .tpl-compact table { margin-bottom: 12px; font-size: 11.5px; }
    .tpl-compact th { padding: 7px 10px; font-size: 10px; }
    .tpl-compact td { padding: 7px 10px; }
    .tpl-compact .compact-bottom { display: grid; grid-template-columns: 1.25fr 1fr; gap: 14px; align-items: start; }
    .tpl-compact .totals { width: 100%; font-size: 11.5px; }
    .tpl-compact .totals .row { padding: 3px 0; }
    .tpl-compact .totals .grand { font-size: 14.5px; padding-top: 6px; }
    .tpl-compact .bank-box { margin-top: 0; padding: 10px 12px; font-size: 11px; border-radius: 8px; }
    .tpl-compact .lunas-stamp { font-size: 24px; bottom: 50px; right: 30px; padding: 4px 14px; }

    @media print {
      .actions { display: none !important; }
      body { background: #fff; padding: 0; }
      .sheet { box-shadow: none; border-radius: 0; max-width: 100%; }
      .tpl-corporate, .tpl-executive { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    }
  </style>
</head>
<body>
  <div class="actions">
    <div class="tpl-pills">
      <span style="font-size:11px;font-weight:800;color:#94a3b8;text-transform:uppercase;margin-right:4px;">Template:</span>
      <?php foreach ($tplList as $k => $lbl): ?>
        <a class="tpl-pill <?= $invTemplate === $k ? 'active' : '' ?>" href="print.php?type=a4&invoice_id=<?= (int) $inv['id'] ?>&tpl=<?= $h($k) ?>"><?= $h($lbl) ?></a>
      <?php endforeach; ?>
    </div>
    <div style="display:flex;gap:8px;">
      <a class="btn btn-ghost" href="print.php?type=thermal&invoice_id=<?= (int) $inv['id'] ?>">🧾 Struk 58mm</a>
      <button class="btn" onclick="window.print()">🖨 Cetak / Simpan PDF</button>
    </div>
  </div>

  <div class="sheet tpl-<?= $h($invTemplate) ?>">
    <div class="top-bar"></div>
    <?= $renderWatermarkHtml() ?>
    <?php if ($inv['status'] === 'paid' && $stampLunas): ?>
      <div class="lunas-stamp">LUNAS</div>
    <?php endif; ?>

    <div class="header">
      <?= $renderPrintBrandBlock(true, $isDarkHeader) ?>
      <div style="text-align:<?= $invLogoPos === 'center' ? 'center' : 'right' ?>;flex-shrink:0;">
        <div class="inv-title">INVOICE</div>
        <div class="inv-no"><?= $h($inv['invoice_no']) ?></div>
        <span class="stamp <?= $statusClass ?>"><?= $statusLabel ?></span>
      </div>
    </div>

    <div class="body-pad">
      <div class="meta-grid">
        <div class="meta-card">
          <div class="meta-label">Ditagihkan Kepada</div>
          <div style="font-size:<?= $invTemplate === 'compact' ? '13.5px' : '16px' ?>;font-weight:800;"><?= $h($inv['full_name']) ?></div>
          <div style="color:#475569;font-family:'JetBrains Mono',Consolas,monospace;font-size:<?= $invTemplate === 'compact' ? '11px' : '12.5px' ?>;">ID: <?= $h($inv['customer_code']) ?> • PPPoE: <?= $h($inv['pppoe_username']) ?></div>
          <div style="color:#475569;margin-top:3px;"><?= $h($inv['address']) ?></div>
          <div style="color:#475569;">Telp/WA: <?= $h($inv['phone']) ?></div>
        </div>
        <div class="meta-card-right" style="text-align:right;">
          <div class="meta-label">Detail Tagihan</div>
          <div><b>Periode Layanan:</b> <?= $h($inv['billing_period']) ?></div>
          <div><b>Tanggal Terbit:</b> <?= $h($inv['issue_date']) ?></div>
          <div><b>Jatuh Tempo:</b> <span style="color:#dc2626;font-weight:700;"><?= $h($inv['due_date']) ?></span></div>
          <?php if ($inv['paid_at']): ?>
            <div style="margin-top:5px;color:#15803d;"><b>Dibayar:</b> <?= $h($inv['paid_at']) ?> (<?= $h($inv['payment_method']) ?>)</div>
          <?php endif; ?>
        </div>
      </div>

      <table>
        <thead>
          <tr>
            <th>Deskripsi Layanan</th>
            <th>Kecepatan</th>
            <th>Periode</th>
            <th class="right">Jumlah</th>
          </tr>
        </thead>
        <tbody>
          <tr>
            <td><b><?= $h($inv['package_name']) ?></b><div style="font-size:11.5px;color:#64748b;margin-top:2px;"><?= $h($inv['notes']) ?></div></td>
            <td><?= (int) $inv['speed_down_mbps'] ?> Mbps ↓ / <?= (int) $inv['speed_up_mbps'] ?> Mbps ↑</td>
            <td><?= $h($inv['billing_period']) ?></td>
            <td class="right" style="font-weight:700;font-family:'JetBrains Mono',Consolas,monospace;"><?= $rp($inv['subtotal'] + $monthlyCustDisc) ?></td>
          </tr>
          <?php if ((float) ($inv['installation_fee'] ?? 0) > 0): ?>
          <tr>
            <td><b>Biaya PSB (Pasang Baru FTTH)</b><div style="font-size:11.5px;color:#64748b;">Biaya pasang baru perangkat ONT &amp; aktivasi jaringan pelanggan</div></td>
            <td>One-Time</td>
            <td><?= $h($inv['billing_period']) ?></td>
            <td class="right" style="font-weight:700;font-family:'JetBrains Mono',Consolas,monospace;"><?= $rp($inv['installation_fee']) ?></td>
          </tr>
          <?php endif; ?>
        </tbody>
      </table>

      <?php
      ob_start();
      ?>
      <div class="totals">
        <?php if ($monthlyCustDisc > 0): ?>
          <div class="row"><span>Diskon Pelanggan</span><span style="color:#16a34a;font-family:'JetBrains Mono',Consolas,monospace;">-<?= $rp($monthlyCustDisc) ?></span></div>
        <?php endif; ?>
        <div class="row"><span>Subtotal Layanan</span><span style="font-family:'JetBrains Mono',Consolas,monospace;"><?= $rp($inv['subtotal']) ?></span></div>
        <?php if ((float) ($inv['installation_fee'] ?? 0) > 0): ?>
          <div class="row"><span>Biaya PSB (Pasang Baru)</span><span style="font-family:'JetBrains Mono',Consolas,monospace;"><?= $rp($inv['installation_fee']) ?></span></div>
        <?php endif; ?>
        <div class="row"><span>PPN (11%)</span><span style="font-family:'JetBrains Mono',Consolas,monospace;"><?= $rp($inv['tax_amount']) ?></span></div>
        <?php if ((float) $inv['late_fee'] > 0): ?>
          <div class="row"><span>Denda Keterlambatan</span><span style="color:#dc2626;font-family:'JetBrains Mono',Consolas,monospace;"><?= $rp($inv['late_fee']) ?></span></div>
        <?php endif; ?>
        <div class="row"><span>Kode Unik Verifikasi</span><span style="font-family:'JetBrains Mono',Consolas,monospace;"><?= $rp($inv['unique_code']) ?></span></div>
        <?php if ($settlementDisc > 0): ?>
          <div class="row" style="color:#16a34a;font-weight:700;"><span>Diskon Pelunasan<?= $settlementDiscReason !== '' ? ' (' . $h($settlementDiscReason) . ')' : '' ?></span><span style="font-family:'JetBrains Mono',Consolas,monospace;">-<?= $rp($settlementDisc) ?></span></div>
        <?php endif; ?>
        <div class="row grand"><span>TOTAL TAGIHAN</span><span style="font-family:'JetBrains Mono',Consolas,monospace;"><?= $rp($inv['total_amount']) ?></span></div>
        <?php if ($inv['status'] === 'partial' && $paidAmt > 0): ?>
          <div class="row" style="color:#15803d;font-weight:700;margin-top:4px;"><span>Sudah Dibayar</span><span style="font-family:'JetBrains Mono',Consolas,monospace;">-<?= $rp($paidAmt) ?></span></div>
          <div class="row" style="color:#b91c1c;font-weight:800;font-size:15px;"><span>SISA TAGIHAN</span><span style="font-family:'JetBrains Mono',Consolas,monospace;"><?= $rp($remainingAmt) ?></span></div>
        <?php endif; ?>
      </div>
      <?php
      $totalsHtml = ob_get_clean();

      ob_start();
      ?>
      <div class="bank-box">
        <div style="font-weight:700;margin-bottom:5px;">Informasi Pembayaran Transfer / Virtual Account</div>
        <?php if (!empty($st['bank_primary'])): ?><div>• <?= $h($st['bank_primary']) ?></div><?php endif; ?>
        <?php if (!empty($st['bank_secondary'])): ?><div>• <?= $h($st['bank_secondary']) ?></div><?php endif; ?>
        <div style="margin-top:7px;color:#475569;font-size:11.5px;"><?= $h($st['invoice_footer'] ?? '') ?></div>
      </div>
      <?php
      $bankHtml = ob_get_clean();
      ?>

      <?php if ($invTemplate === 'compact'): ?>
        <div class="compact-bottom">
          <?= $bankHtml ?>
          <?= $totalsHtml ?>
        </div>
      <?php else: ?>
        <div class="totals-wrap"><?= $totalsHtml ?></div>
        <?= $bankHtml ?>
      <?php endif; ?>

      <div class="sig-row">
        <div>
          <div>Diterima Oleh,</div>
          <div style="height:54px;"></div>
          <b><?= $h($inv['full_name']) ?></b>
        </div>
        <div>
          <div>Hormat Kami, <b><?= $h($st['isp_name'] ?? 'VizBill') ?></b></div>
          <div style="height:54px;"></div>
          <b>Finance &amp; Billing Dept.</b>
        </div>
      </div>
    </div>
  </div>
</body>
</html>
