<?php
/**
 * EXRadius SaaS Cloud — Official Commercial Website & Instant Tenant Provisioning Portal
 */
$saas = new \App\Services\SaasService();
$ctx = \App\Core\TenantContext::current();
$isTenantHost = empty($ctx['is_landlord']) && (($ctx['slug'] ?? 'default') !== 'default');
$plans = $saas->listPlans(true);
$domCfg = $saas->getDomainConfig(false);
$rootDomain = (string) ($domCfg['root_domain'] ?? '');
$rawHost = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
$hostWithoutWww = preg_replace('/^www\./', '', $rawHost);
$isPublicHost = $hostWithoutWww !== '' && $hostWithoutWww !== 'localhost' && !filter_var($hostWithoutWww, FILTER_VALIDATE_IP);
$effectiveDomain = $rootDomain !== '' ? $rootDomain : ($isPublicHost ? $hostWithoutWww : '');
$proto = ($domCfg['protocol'] ?? '') !== '' ? (($domCfg['protocol'] === 'http') ? 'http' : 'https') : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http');

$dbMain = \App\Core\Database::getInstance();
$brand = (new \App\Services\BrandingService($dbMain))->getConfig();
$favUrl = trim((string) ($brand['effective_favicon'] ?? ''));
$logoUrl = trim((string) ($brand['effective_app_logo'] ?? ($brand['app_logo_url'] ?? '')));
$brandName = trim((string) ($brand['isp_name'] ?? 'EXRadius')) ?: 'EXRadius';
$waRaw = preg_replace('/[^0-9]/', '', (string) ($brand['isp_phone'] ?? ''));
if (str_starts_with($waRaw, '0')) {
    $waRaw = '62' . substr($waRaw, 1);
}
$waHref = (strlen($waRaw) >= 9) ? ('https://wa.me/' . $waRaw . '?text=' . rawurlencode('Halo Admin EXRadius, saya ingin konsultasi sewa aplikasi billing ISP & EXRadius Cloud.')) : '';

$mainPlatformUrl = $effectiveDomain !== '' ? "{$proto}://{$effectiveDomain}/" : './?tenant=default';

$tierSubtitles = [
    'STARTER'    => 'Untuk RT-RW Net Pemula & Skala Awal',
    'PRO'        => 'Pilihan Terbaik ISP Berkembang',
    'BUSINESS'   => 'Untuk Jaringan Multi-POP Menengah',
    'SCALE'      => 'Kapasitas Besar ISP Regional',
    'ISP_30'     => 'Performa Maksimal Infrastruktur Besar',
    'ENTERPRISE' => 'Skala Tanpa Batas & Dedicated Support',
];
$h = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>EXRadius SaaS Cloud — Aplikasi Billing ISP, EXRadius &amp; Remote OLT Terisolasi</title>
  <meta name="description" content="Sewa aplikasi billing ISP cloud terisolasi dengan database per tenant, EXRadius VPN/IP Public, Auto-Isolir MikroTik, Remote OLT EPON/GPON, Peta FTTH ODP, POS Voucher, QRIS/VA &amp; Buku Kas Global.">
  <meta property="og:title" content="EXRadius SaaS Cloud — Platform Billing ISP &amp; RADIUS Terisolasi">
  <meta property="og:description" content="Aktifkan workspace billing ISP Anda dalam hitungan detik. Full fitur lengkap, database &amp; EXRadius terisolasi per penyewa.">
  <meta property="og:type" content="website">
  <?php if ($favUrl !== ''): ?><link rel="icon" href="<?= $h($favUrl) ?>"><?php endif; ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
  <style>
    :root {
      --bg: #0b0d13;
      --surface: #f7f8fb;
      --card: #ffffff;
      --text: #11141c;
      --muted: #5b6475;
      --border: #e5e7eb;
      --accent: #f97316;
      --accent-dark: #ea580c;
      --accent-2: #fb923c;
      --emerald: #059669;
    }
    * { box-sizing: border-box; }
    html { scroll-behavior: smooth; }
    body { margin: 0; font-family: 'Inter', system-ui, -apple-system, sans-serif; background: var(--surface); color: var(--text); line-height: 1.55; }
    .mono { font-family: 'JetBrains Mono', monospace; }
    .container { max-width: 1180px; margin: 0 auto; padding: 0 20px; }

    /* Sticky Navbar */
    .site-nav { position: sticky; top: 0; z-index: 40; background: rgba(11, 13, 19, 0.96); backdrop-filter: blur(12px); border-bottom: 1px solid rgba(249, 115, 22, 0.28); box-shadow: 0 4px 20px rgba(0, 0, 0, 0.28); color: #fff; }
    .site-nav-inner { max-width: 1180px; margin: 0 auto; padding: 11px 20px; display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: nowrap; }
    .nav-brand { display: flex; align-items: center; gap: 10px; text-decoration: none; color: #fff; font-weight: 800; font-size: 16.5px; letter-spacing: -0.02em; white-space: nowrap; }
    .nav-brand img { height: 36px; width: auto; border-radius: 10px; object-fit: contain; background: #ffffff; padding: 4px 10px; border: 1px solid rgba(249, 115, 22, 0.28); box-shadow: 0 2px 12px rgba(249, 115, 22, 0.16); }
    .nav-links { display: flex; align-items: center; gap: 16px; font-size: 13px; font-weight: 600; white-space: nowrap; }
    .nav-links a { color: #cbd5e1; text-decoration: none; transition: color .15s; }
    .nav-links a:hover { color: #fb923c; }
    .nav-actions { display: flex; align-items: center; gap: 8px; flex-wrap: nowrap; flex-shrink: 0; }

    /* Buttons */
    .btn { border: none; border-radius: 10px; padding: 10px 16px; font-weight: 700; font-size: 13.5px; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; justify-content: center; gap: 6px; font-family: inherit; transition: transform .12s, box-shadow .15s, opacity .15s, border-color .15s; }
    .btn:active { transform: translateY(1px); }
    .btn-primary { background: linear-gradient(135deg, #f97316, #ea580c); color: #fff; box-shadow: 0 6px 18px rgba(249, 115, 22, 0.30); }
    .btn-primary:hover { opacity: 0.96; box-shadow: 0 8px 22px rgba(249, 115, 22, 0.42); }
    .btn-emerald { background: linear-gradient(135deg, #059669, #10b981); color: #fff; box-shadow: 0 6px 18px rgba(5, 150, 105, 0.24); }
    .btn-ghost { background: rgba(255, 255, 255, 0.07); border: 1px solid rgba(255, 255, 255, 0.22); color: #fff; }
    .btn-ghost:hover { background: rgba(255, 255, 255, 0.13); border-color: rgba(249, 115, 22, 0.55); }
    .btn-outline-dark { background: #fff; border: 1px solid var(--border); color: var(--text); }
    .btn-outline-dark:hover { background: #fff7ed; border-color: rgba(249, 115, 22, 0.45); }
    .btn-sm { padding: 7px 12px; font-size: 12.5px; }

    /* Hero */
    .hero-wrap { background: radial-gradient(circle at 78% 24%, rgba(249, 115, 22, 0.22), transparent 48%), radial-gradient(circle at 12% 15%, rgba(251, 146, 60, 0.10), transparent 42%), linear-gradient(135deg, #0b0d13 0%, #141824 56%, #1a1d29 100%); color: #f8fafc; padding: 44px 20px 76px; border-bottom: 2px solid rgba(249, 115, 22, 0.32); }
    .hero { max-width: 1160px; margin: 0 auto; }
    .hero-grid { display: grid; grid-template-columns: minmax(0, 1.04fr) minmax(0, 0.96fr); gap: 28px; align-items: center; margin-bottom: 28px; }
    .hero-copy { text-align: left; }
    .pill { display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: 99px; background: rgba(249, 115, 22, 0.14); color: #fdba74; border: 1px solid rgba(249, 115, 22, 0.38); font-size: 10.5px; font-weight: 700; letter-spacing: 0.03em; margin-bottom: 12px; }
    .hero h1 { margin: 0 0 10px; font-size: clamp(22px, 2.5vw, 31px); font-weight: 800; letter-spacing: -0.025em; line-height: 1.22; }
    .hero p { color: #cbd5e1; margin: 0 0 20px; font-size: 13.5px; line-height: 1.6; max-width: 540px; }
    .hero-cta { display: flex; gap: 12px; justify-content: flex-start; flex-wrap: wrap; }
    .hero-visual { position: relative; background: transparent; border: none; padding: 0; border-radius: 0; box-shadow: none; }
    .hero-visual::before { content: ''; position: absolute; inset: -10% -6%; background: radial-gradient(ellipse at 52% 48%, rgba(249, 115, 22, 0.26) 0%, rgba(249, 115, 22, 0.07) 48%, transparent 72%); filter: blur(26px); z-index: 0; pointer-events: none; }
    .hero-visual-stage { position: relative; z-index: 1; -webkit-mask-image: radial-gradient(closest-side at 50% 48%, #000 58%, rgba(0, 0, 0, 0.78) 76%, rgba(0, 0, 0, 0.22) 91%, transparent 100%); mask-image: radial-gradient(closest-side at 50% 48%, #000 58%, rgba(0, 0, 0, 0.78) 76%, rgba(0, 0, 0, 0.22) 91%, transparent 100%); }
    .hero-visual-stage::after { content: ''; position: absolute; inset: 0; pointer-events: none; background: radial-gradient(closest-side at 50% 48%, transparent 64%, rgba(11, 13, 19, 0.42) 86%, rgba(11, 13, 19, 0.92) 100%); }
    .hero-visual img { display: block; width: 100%; height: auto; border-radius: 0; object-fit: cover; filter: contrast(1.03) saturate(1.04); }
    .hero-trust { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; max-width: 1160px; margin: 0 auto; text-align: left; }
    @media (max-width: 920px) {
      .hero-grid { grid-template-columns: 1fr; gap: 22px; }
      .hero-copy { text-align: center; }
      .hero p { margin-left: auto; margin-right: auto; }
      .hero-cta { justify-content: center; }
      .site-nav-inner { flex-wrap: wrap; }
    }
    .trust-pill { padding: 12px 14px; border-radius: 14px; background: rgba(255, 255, 255, 0.05); border: 1px solid rgba(249, 115, 22, 0.22); transition: border-color .15s, background .15s; }
    .trust-pill:hover { border-color: rgba(249, 115, 22, 0.52); background: rgba(249, 115, 22, 0.07); }
    .trust-pill b { display: block; font-size: 13px; color: #fff; margin-bottom: 2px; }
    .trust-pill span { font-size: 11.5px; color: #94a3b8; }

    /* Main Content Overlap */
    .main-flow { margin-top: -38px; padding-bottom: 64px; }
    .sec-head { text-align: center; max-width: 700px; margin: 0 auto 28px; }
    .sec-kicker { font-size: 11px; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase; color: var(--accent-dark); margin-bottom: 5px; }
    .sec-head h2 { margin: 0 0 8px; font-size: clamp(20px, 2.4vw, 26px); font-weight: 800; letter-spacing: -0.02em; }
    .sec-head p { margin: 0; color: var(--muted); font-size: 13.5px; }

    /* Features Grid */
    .feat-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(290px, 1fr)); gap: 16px; margin-bottom: 56px; }
    .feat-card { background: var(--card); border: 1px solid var(--border); border-radius: 16px; padding: 20px; box-shadow: 0 8px 24px rgba(17, 20, 28, 0.05); transition: transform .15s, border-color .15s, box-shadow .15s; }
    .feat-card:hover { transform: translateY(-2px); border-color: rgba(249, 115, 22, 0.45); box-shadow: 0 14px 28px rgba(17, 20, 28, 0.08); }
    .feat-icon { width: 42px; height: 42px; border-radius: 11px; background: rgba(249, 115, 22, 0.10); border: 1px solid rgba(249, 115, 22, 0.22); color: var(--accent-dark); display: flex; align-items: center; justify-content: center; font-size: 20px; margin-bottom: 12px; }
    .feat-card h3 { margin: 0 0 6px; font-size: 15.5px; font-weight: 800; }
    .feat-card p { margin: 0; font-size: 13px; color: var(--muted); }

    /* Billing Toggle */
    .cycle-switch-wrap { display: flex; justify-content: center; margin-bottom: 24px; }
    .cycle-switch { display: inline-flex; padding: 4px; background: #e5e7eb; border-radius: 12px; gap: 4px; }
    .cycle-btn { border: none; border-radius: 9px; padding: 8px 16px; font-size: 13px; font-weight: 700; cursor: pointer; background: transparent; color: #475569; font-family: inherit; }
    .cycle-btn.active { background: #fff; color: var(--text); box-shadow: 0 2px 8px rgba(17, 20, 28, 0.10); }
    .save-tag { display: inline-block; margin-left: 4px; padding: 2px 7px; border-radius: 99px; background: rgba(249, 115, 22, 0.14); color: var(--accent-dark); font-size: 10.5px; font-weight: 800; }

    /* Plans Grid */
    .plans { display: grid; grid-template-columns: repeat(auto-fit, minmax(310px, 1fr)); gap: 18px; margin-bottom: 56px; }
    .plan-card { position: relative; overflow: hidden; background: var(--card); border: 1.5px solid var(--border); border-radius: 18px; padding: 22px; display: flex; flex-direction: column; justify-content: space-between; transition: transform .16s, border-color .16s, box-shadow .16s; cursor: pointer; box-shadow: 0 6px 22px rgba(17, 20, 28, 0.05); }
    .plan-card::before { content: ''; position: absolute; left: 0; right: 0; top: 0; height: 4px; background: linear-gradient(90deg, #11141c 0%, #f97316 55%, #fb923c 100%); }
    .plan-card:hover { transform: translateY(-3px); border-color: rgba(249, 115, 22, 0.55); box-shadow: 0 16px 34px rgba(17, 20, 28, 0.10); }
    .plan-card.selected { border-color: var(--accent); box-shadow: 0 16px 36px rgba(249, 115, 22, 0.20); transform: translateY(-3px); }
    .price { font-size: 23px; font-weight: 800; color: var(--text); margin: 10px 0 4px; }

    /* Steps */
    .steps-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 16px; margin-bottom: 52px; }
    .step-card { background: var(--card); border: 1px solid var(--border); border-radius: 16px; padding: 20px; transition: border-color .15s; }
    .step-card:hover { border-color: rgba(249, 115, 22, 0.45); }
    .step-num { display: inline-flex; width: 32px; height: 32px; border-radius: 99px; background: #11141c; color: #fb923c; border: 1.5px solid var(--accent); box-shadow: 0 4px 12px rgba(249, 115, 22, 0.18); font-weight: 800; font-size: 13px; align-items: center; justify-content: center; margin-bottom: 10px; }

    /* Form */
    .form-card { background: var(--card); border: 1.5px solid var(--border); border-top: 3px solid var(--accent); border-radius: 20px; padding: 28px; max-width: 820px; margin: 0 auto 56px; box-shadow: 0 16px 34px rgba(17, 20, 28, 0.08); }
    .grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 14px; }
    label { display: block; font-size: 12px; font-weight: 700; margin-bottom: 5px; color: #334155; }
    input, select { width: 100%; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--border); font-size: 13.5px; font-family: inherit; background: #fff; color: var(--text); }
    input:focus, select:focus { outline: 2px solid rgba(249, 115, 22, 0.24); border-color: var(--accent); }
    .ok-box { padding: 20px; border-radius: 14px; background: rgba(5, 150, 105, 0.08); border: 1.5px solid rgba(5, 150, 105, 0.35); margin-top: 18px; }

    /* Registration Flow Stepper & Lookup */
    .flow-steps { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 18px; padding-bottom: 14px; border-bottom: 1px dashed var(--border); }
    .flow-pill { flex: 1; min-width: 170px; display: flex; align-items: center; gap: 8px; padding: 8px 12px; border-radius: 10px; background: #f8fafc; border: 1px solid var(--border); font-size: 12px; font-weight: 700; color: var(--muted); transition: all .15s; }
    .flow-pill.active { background: #fff7ed; border-color: rgba(249, 115, 22, 0.55); color: #9a3412; }
    .flow-pill.done { background: rgba(5, 150, 105, 0.08); border-color: rgba(5, 150, 105, 0.35); color: #065f46; }
    .flow-num { width: 22px; height: 22px; border-radius: 99px; display: inline-flex; align-items: center; justify-content: center; font-size: 11px; font-weight: 800; background: #e2e8f0; color: #334155; flex-shrink: 0; }
    .flow-pill.active .flow-num { background: var(--accent); color: #fff; }
    .flow-pill.done .flow-num { background: var(--emerald); color: #fff; }
    .pending-box { margin-top: 16px; padding: 18px; border-radius: 14px; background: #fffaf5; border: 1.5px solid #fdba74; }
    .lookup-bar { margin-top: 20px; padding: 16px; border-radius: 14px; background: #f8fafc; border: 1px dashed #cbd5e1; }
    .approved-banner { padding: 13px 15px; border-radius: 12px; background: rgba(5, 150, 105, 0.09); border: 1.5px solid rgba(5, 150, 105, 0.35); margin-bottom: 16px; font-size: 12.5px; color: #065f46; }
    textarea { width: 100%; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--border); font-size: 13.5px; font-family: inherit; background: #fff; color: var(--text); resize: vertical; }
    textarea:focus { outline: 2px solid rgba(249, 115, 22, 0.24); border-color: var(--accent); }

    /* FAQ */
    .faq-wrap { max-width: 820px; margin: 0 auto 28px; display: flex; flex-direction: column; gap: 10px; }
    .faq-item { background: var(--card); border: 1px solid var(--border); border-radius: 14px; padding: 14px 18px; }
    .faq-item summary { cursor: pointer; font-weight: 700; font-size: 14px; color: var(--text); list-style: none; display: flex; justify-content: space-between; align-items: center; gap: 12px; }
    .faq-item summary::-webkit-details-marker { display: none; }
    .faq-item summary::after { content: '+'; font-size: 18px; color: var(--accent); font-weight: 800; }
    .faq-item[open] summary::after { content: '−'; }
    .faq-item p { margin: 10px 0 0; font-size: 13px; color: var(--muted); }

    /* Footer */
    .site-footer { background: #0b0d13; color: #cbd5e1; border-top: 2px solid rgba(249, 115, 22, 0.28); padding: 34px 20px; }
    .footer-inner { max-width: 1180px; margin: 0 auto; display: flex; justify-content: space-between; align-items: center; gap: 18px; flex-wrap: wrap; font-size: 13px; }
    .footer-links { display: flex; gap: 16px; flex-wrap: wrap; align-items: center; }
    .footer-links a { color: #94a3b8; text-decoration: none; font-weight: 600; transition: color .15s; }
    .footer-links a:hover { color: #fb923c; }

    /* Workspace Lookup Modal */
    .ws-modal-backdrop { position: fixed; inset: 0; background: rgba(2, 6, 23, 0.72); backdrop-filter: blur(4px); display: none; align-items: center; justify-content: center; padding: 18px; z-index: 90; }
    .ws-modal { background: #fff; border-radius: 18px; padding: 24px; max-width: 460px; width: 100%; box-shadow: 0 24px 48px rgba(2, 6, 23, 0.25); }

    @media (max-width: 760px) {
      .nav-links { display: none; }
      .hero-wrap { padding: 38px 16px 68px; }
      .form-card { padding: 20px; }
    }
  </style>
</head>
<body>
<?php if ($isTenantHost): ?>
  <div style="min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background:#0b0d13;">
    <div style="background:#fff;border-radius:20px;padding:28px;max-width:480px;width:100%;text-align:center;box-shadow:0 24px 48px rgba(0,0,0,0.3);">
      <div style="font-size:34px;margin-bottom:8px;">🏢</div>
      <h2 style="margin:0 0 8px;font-size:20px;">Anda Berada di Workspace Penyewa</h2>
      <p style="color:#64748b;font-size:13.5px;margin:0 0 18px;">
        Halaman ini adalah workspace billing milik <b class="mono"><?= $h($ctx['slug'] ?? '') ?></b>. Pendaftaran penyewa baru tersedia melalui portal utama platform.
      </p>
      <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;">
        <a class="btn btn-primary" href="./">← Kembali ke Aplikasi Saya</a>
        <a class="btn btn-outline-dark" href="<?= $h($mainPlatformUrl) ?>">🌐 Portal Utama EXRadius</a>
      </div>
    </div>
  </div>
</body>
</html>
<?php return; endif; ?>

  <header class="site-nav">
    <div class="site-nav-inner">
      <a class="nav-brand" href="#">
        <?php if ($logoUrl !== ''): ?>
          <img src="<?= $h($logoUrl) ?>" alt="<?= $h($brandName) ?>">
        <?php else: ?>
          <span>EX<span style="color:#f97316;">Radius</span></span>
        <?php endif; ?>
      </a>

      <nav class="nav-links" aria-label="Navigasi Website">
        <a href="#fitur">Fitur Lengkap</a>
        <a href="#harga">Paket &amp; Harga</a>
        <a href="#cara-mulai">Cara Mulai</a>
        <a href="#daftar">Daftar Gratis</a>
        <a href="#faq">FAQ</a>
      </nav>

      <div class="nav-actions">
        <button type="button" class="btn btn-ghost btn-sm" id="btnOpenWorkspaceFinder">🔑 Masuk Workspace ISP</button>
        <a class="btn btn-primary btn-sm" href="./?panel=1">Login</a>
      </div>
    </div>
  </header>

  <section class="hero-wrap">
    <div class="hero">
      <div class="hero-grid">
        <div class="hero-copy">
          <span class="pill">✦ ENTERPRISE ISP CLOUD PLATFORM — ISOLASI DEDICATED PER TENANT</span>
          <h1>Platform Cloud Billing ISP &amp; <span style="color:#fb923c;">EXRadius</span> Terintegrasi</h1>
          <p>Otomatisasi penagihan PPPoE &amp; Voucher, Auto-Isolir MikroTik, Remote OLT multi-brand, topologi FTTH ODP, Payment Gateway QRIS/VA hingga pembukuan keuangan dalam satu infrastruktur terisolasi.</p>
          <div class="hero-cta">
            <a class="btn btn-primary" href="#daftar" style="padding:10px 18px;font-size:13px;">🚀 Buat Workspace &amp; Trial Gratis</a>
            <a class="btn btn-ghost" href="#harga" style="padding:10px 16px;font-size:13px;">💎 Lihat 6 Pilihan Paket</a>
          </div>
        </div>
        <div class="hero-visual">
          <div class="hero-visual-stage">
            <img src="assets/img/exradius-hero-team.jpg?v=12.38" alt="EXRadius — Intelligence Behind Your Network" loading="eager">
          </div>
        </div>
      </div>
      <div class="hero-trust">
        <div class="trust-pill"><b>🗄️ Isolasi DB-per-Tenant</b><span>Database terpisah &amp; aman tiap penyewa</span></div>
        <div class="trust-pill"><b>📡 Dedicated EXRadius</b><span>Support VPN Tunnel &amp; IP Public MikroTik</span></div>
        <div class="trust-pill"><b>💳 QRIS &amp; VA Otomatis</b><span>Pelanggan bayar langsung unisolir &lt;15 detik</span></div>
        <div class="trust-pill"><b>⚡ Aktif Instan Otomatis</b><span>Subdomain &amp; admin siap pakai dalam detik</span></div>
      </div>
    </div>
  </section>

  <main class="container main-flow">
    <!-- 6 FITUR UTAMA -->
    <section id="fitur" style="padding-top:14px;">
      <div class="sec-head" style="margin-top:26px;">
        <div class="sec-kicker">FITUR LENGKAP DI SEMUA PAKET</div>
        <h2>Satu Sistem Terintegrasi untuk Operasional ISP Modern</h2>
        <p>Tidak perlu rakit server RADIUS atau bikin skrip billing manual. Semua modul profesional langsung aktif sejak hari pertama.</p>
      </div>
      <div class="feat-grid">
        <article class="feat-card">
          <div class="feat-icon">📡</div>
          <h3>EXRadius &amp; Script MikroTik Pintar</h3>
          <p>Generator skrip otomatis untuk RouterOS v6/v7 (single ISP maupun multi-WAN 2+ ISP), CoA Disconnect, serta pantauan sesi online real-time.</p>
        </article>
        <article class="feat-card">
          <div class="feat-icon">⚡</div>
          <h3>Billing PPPoE, Prorata &amp; Auto-Isolir</h3>
          <p>Siklus tagihan tanggal tetap/anniversary, diskon pelunasan, janji bayar, isolir otomatis saat telat bayar, dan unisolir instan setelah lunas.</p>
        </article>
        <article class="feat-card">
          <div class="feat-icon">🔌</div>
          <h3>Remote OLT &amp; Peta Topologi FTTH</h3>
          <p>Kelola OLT EPON/GPON (Hioso, Hisfocus, VSOL, HSGQ, ZTE, C-Data) via VPN NAT, manajemen port ODP, serta Radar Tikor GPS interaktif.</p>
        </article>
        <article class="feat-card">
          <div class="feat-icon">🎟️</div>
          <h3>Hotspot Voucher, POS &amp; Mitra Biller</h3>
          <p>Generate batch voucher massal, cetak thermal, portal pelanggan mandiri, aplikasi POS Mitra Reseller kasbon/konsinyasi &amp; loket biller.</p>
        </article>
        <article class="feat-card">
          <div class="feat-icon">💳</div>
          <h3>Payment Gateway &amp; Pembukuan Kas</h3>
          <p>Integrasi Tripay, Midtrans, Xendit &amp; Duitku (QRIS/VA/Alfamart), Buku Kas multi-rekening, laporan laba rugi serta pajak PPN, BHP &amp; USO.</p>
        </article>
        <article class="feat-card">
          <div class="feat-icon">🛡️</div>
          <h3>SDM, Payroll Teknisi &amp; RBAC 8 Role</h3>
          <p>Gaji, BPJS, insentif pasang baru (PSB) &amp; kolektor, hingga pembatasan akses 8 role default (NOC, Finance, Collector, Sales, Teknisi, CS).</p>
        </article>
      </div>
    </section>

    <!-- PAKET & HARGA -->
    <section id="harga">
      <div class="sec-head">
        <div class="sec-kicker">HARGA TRANSPARAN SESUAI SKALA</div>
        <h2>Pilih Kapasitas Paket Sewa ISP Anda</h2>
        <p>Mulai hemat dan upgrade kapan saja secara prorata tanpa kehilangan data pelanggan.</p>
      </div>

      <div class="cycle-switch-wrap">
        <div class="cycle-switch" role="tablist" aria-label="Pilih Siklus Tagihan">
          <button type="button" class="cycle-btn active" data-cycle="monthly">Tagihan Bulanan</button>
          <button type="button" class="cycle-btn" data-cycle="yearly">Tagihan Tahunan <span class="save-tag">Hemat 2 Bulan</span></button>
        </div>
      </div>

      <div class="plans" id="plansGrid">
        <?php foreach ($plans as $idx => $p):
          $pMo = (float) ($p['price_monthly'] ?? 0);
          $pYr = (float) ($p['price_yearly'] ?? ($pMo * 10));
          $saveYr = max(0, ($pMo * 12) - $pYr);
          $rawTag = trim((string) ($p['tagline'] ?? ''));
          $tierCode = strtoupper((string) ($p['code'] ?? ''));
          $displaySub = ($rawTag === '' || str_contains($rawTag, '•'))
              ? ($tierSubtitles[$tierCode] ?? 'Full Fitur Billing ISP & EXRadius Terisolasi')
              : $rawTag;
        ?>
          <div class="plan-card <?= $idx === 1 ? 'selected' : '' ?>"
               data-plan-id="<?= (int) $p['id'] ?>"
               data-price-monthly="<?= (int) round($pMo) ?>"
               data-price-yearly="<?= (int) round($pYr) ?>">
            <div>
              <div style="display:flex;justify-content:space-between;align-items:center;">
                <span class="mono" style="font-size:12px;font-weight:700;color:var(--accent-dark);"><?= $h($p['code']) ?></span>
                <?php if (!empty($p['badge_label'])): ?>
                  <span style="padding:2px 9px;border-radius:99px;background:rgba(249,115,22,0.12);color:var(--accent-dark);border:1px solid rgba(249,115,22,0.22);font-size:11px;font-weight:700;"><?= $h($p['badge_label']) ?></span>
                <?php endif; ?>
              </div>
              <h3 style="margin:6px 0 4px;font-size:19px;"><?= $h($p['name']) ?></h3>
              <div style="font-size:12.5px;color:var(--muted);min-height:19px;"><?= $h($displaySub) ?></div>
              <div class="price mono">
                <span class="js-plan-price">Rp <?= number_format($pMo, 0, ',', '.') ?></span>
                <span class="js-plan-unit" style="font-size:12px;color:var(--muted);font-weight:500;">/ bln</span>
              </div>
              <div class="js-plan-yr-save" style="display:none;font-size:11.5px;color:var(--accent-dark);font-weight:700;margin-bottom:2px;">Hemat Rp <?= number_format($saveYr, 0, ',', '.') ?> per tahun dibanding bayar bulanan</div>
              <div style="font-size:12px;color:var(--emerald);font-weight:700;margin-bottom:10px;">Gratis Uji Coba <?= (int) $p['trial_days'] ?> Hari • Full Fitur Lengkap</div>
              <div style="padding:12px 14px;border-radius:10px;background:#fffaf5;border:1px solid #fed7aa;margin-bottom:12px;">
                <div style="font-size:11px;font-weight:800;letter-spacing:0.04em;color:var(--accent-dark);text-transform:uppercase;margin-bottom:8px;">FITUR UTAMA:</div>
                <div style="display:flex;flex-direction:column;gap:6px;font-size:13px;color:#334155;">
                  <div><span style="color:#f97316;font-weight:900;margin-right:6px;">✓</span> <?= (int) ($p['max_routers'] ?? 0) === 0 ? '&gt; 30 Router MikroTik' : ((int) $p['max_routers'] . ' Router MikroTik') ?></div>
                  <div><span style="color:#f97316;font-weight:900;margin-right:6px;">✓</span> <?= (int) ($p['max_pppoe'] ?? 0) === 0 ? '&gt; 5.000 PPPoE/DHCP' : (number_format((int) $p['max_pppoe'], 0, ',', '.') . ' PPPoE/DHCP') ?></div>
                  <div><span style="color:#f97316;font-weight:900;margin-right:6px;">✓</span> <?= (int) ($p['max_vouchers'] ?? 0) === 0 ? '&gt; 100.000 Voucher' : (number_format((int) $p['max_vouchers'], 0, ',', '.') . ' Voucher') ?></div>
                  <div style="font-weight:800;color:#11141c;"><span style="color:#f97316;font-weight:900;margin-right:6px;">✓</span> <?= (int) ($p['max_online_users'] ?? 0) === 0 ? '&gt; 6.000 User Online' : (number_format((int) $p['max_online_users'], 0, ',', '.') . ' User Online') ?></div>
                </div>
              </div>
              <ul style="padding-left:18px;margin:0 0 16px;font-size:12.5px;color:#334155;">
                <?php foreach (($p['features'] ?? []) as $feat): ?>
                  <li><?= $h($feat) ?></li>
                <?php endforeach; ?>
              </ul>
            </div>
            <button type="button" class="btn btn-primary select-plan-btn" data-plan-id="<?= (int) $p['id'] ?>">Pilih Paket <?= $h($p['name']) ?></button>
          </div>
        <?php endforeach; ?>
      </div>
    </section>

    <!-- CARA MULAI -->
    <section id="cara-mulai">
      <div class="sec-head">
        <div class="sec-kicker">ONBOARDING INSTAN</div>
        <h2>Aktif Dalam 3 Langkah Mudah</h2>
      </div>
      <div class="steps-grid">
        <div class="step-card">
          <div class="step-num">1</div>
          <h3 style="margin:0 0 6px;font-size:15px;">Ajukan Pendaftaran &amp; Paket</h3>
          <p style="margin:0;font-size:13px;color:var(--muted);">Pilih paket sesuai kebutuhan Anda lalu kirim formulir pengajuan pendaftaran untuk diverifikasi Admin Owner.</p>
        </div>
        <div class="step-card">
          <div class="step-num">2</div>
          <h3 style="margin:0 0 6px;font-size:15px;">Approval &amp; Pengisian Otomatis</h3>
          <p style="margin:0;font-size:13px;color:var(--muted);">Setelah disetujui Admin Owner, form pembuatan database terisi otomatis sesuai data persetujuan dan siap diaktifkan dalam detik.</p>
        </div>
        <div class="step-card">
          <div class="step-num">3</div>
          <h3 style="margin:0 0 6px;font-size:15px;">Tempel Script ke MikroTik</h3>
          <p style="margin:0;font-size:13px;color:var(--muted);">Salin skrip EXRadius v6/v7 ke terminal MikroTik Anda, hubungkan OLT/pelanggan, dan tagihan berjalan otomatis.</p>
        </div>
      </div>
    </section>

    <!-- FORM PENDAFTARAN 2-TAHAP (APPROVAL OWNER -> FORM AKTIVASI OTOMATIS) -->
    <section class="form-card" id="daftar">
      <div class="flow-steps" aria-label="Tahapan Pendaftaran">
        <div class="flow-pill active" id="flowStep1"><span class="flow-num">1</span><span>Ajukan Pendaftaran</span></div>
        <div class="flow-pill" id="flowStep2"><span class="flow-num">2</span><span>Persetujuan Admin Owner</span></div>
        <div class="flow-pill" id="flowStep3"><span class="flow-num">3</span><span>Aktivasi Workspace</span></div>
      </div>

      <!-- TAHAP 1: PENGAJUAN PENDAFTARAN -->
      <div id="stage1LeadWrap">
        <h2 style="margin:0 0 4px;font-size:20px;">📝 Formulir Pendaftaran Calon Penyewa ISP</h2>
        <p style="margin:0 0 18px;font-size:13px;color:var(--muted);">Lengkapi pengajuan di bawah ini untuk ditinjau Admin Owner. Setelah disetujui, Anda langsung lanjut otomatis ke form pembuatan database.</p>

        <form id="saasLeadForm">
          <div class="grid-2">
            <div>
              <label for="leadPlanSelect">Paket yang Diminati *</label>
              <select id="leadPlanSelect" name="plan_id" required>
                <?php foreach ($plans as $idx => $p): ?>
                  <option value="<?= (int) $p['id'] ?>"
                          data-mo="<?= (int) round((float) ($p['price_monthly'] ?? 0)) ?>"
                          data-yr="<?= (int) round((float) ($p['price_yearly'] ?? ((float) $p['price_monthly'] * 10))) ?>"
                          <?= $idx === 1 ? 'selected' : '' ?>>
                    <?= $h($p['name']) ?> (Rp <?= number_format((float) $p['price_monthly'], 0, ',', '.') ?>/bln)
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <label for="leadCycleSelect">Siklus Langganan *</label>
              <select id="leadCycleSelect" name="billing_cycle" required>
                <option value="monthly" selected>Bulanan (Bayar Tiap Bulan)</option>
                <option value="yearly">Tahunan (Hemat 2 Bulan / ~17%)</option>
              </select>
            </div>
            <div>
              <label for="leadCompInput">Nama ISP / RT-RW Net *</label>
              <input id="leadCompInput" name="company_name" required placeholder="Contoh: PT Sirnajaya Net">
            </div>
            <div>
              <label for="leadSlugInput">Rencana Subdomain / Slug *</label>
              <input id="leadSlugInput" class="mono" name="desired_slug" required placeholder="sirnajaya" pattern="[a-zA-Z0-9_-]{3,32}" title="3-32 karakter huruf, angka, garis bawah, atau strip">
              <div id="leadSlugPreview" class="mono" style="font-size:11.5px;color:var(--accent-dark);margin-top:4px;">
                <?= $effectiveDomain !== '' ? "🌐 Alamat akses: {$proto}://[subdomain]." . $h($effectiveDomain) : '🔗 Mode uji lokal: ./?tenant=[subdomain]' ?>
              </div>
            </div>
            <div>
              <label for="leadOwnerInput">Nama Pemilik / PIC *</label>
              <input id="leadOwnerInput" name="owner_name" required placeholder="Nama lengkap Anda">
            </div>
            <div>
              <label for="leadPhoneInput">Nomor WhatsApp Aktif *</label>
              <input id="leadPhoneInput" class="mono" name="phone" required placeholder="081234567890">
            </div>
            <div>
              <label for="leadEmailInput">Email Aktif</label>
              <input id="leadEmailInput" type="email" name="email" placeholder="admin@ispanda.id">
            </div>
            <div>
              <label for="leadCityInput">Kota / Wilayah Operasional</label>
              <input id="leadCityInput" name="city" placeholder="Contoh: Bandung, Jawa Barat">
            </div>
            <div style="grid-column:1 / -1;">
              <label for="leadNotesInput">Catatan Tambahan / Perkiraan Jumlah Pelanggan (Opsional)</label>
              <textarea id="leadNotesInput" name="notes" rows="2" placeholder="Contoh: Saat ini ±250 pelanggan PPPoE, butuh integrasi OLT ZTE &amp; 2 router MikroTik."></textarea>
            </div>
          </div>
          <div style="margin-top:16px;">
            <button type="submit" id="btnLeadSubmit" class="btn btn-primary" style="width:100%;padding:12px;font-size:14px;">📨 Kirim Pengajuan untuk Persetujuan Admin Owner</button>
          </div>
        </form>
        <div id="leadResult"></div>

        <!-- CEK STATUS PENGAJUAN -->
        <div class="lookup-bar" id="regLookupBar">
          <div style="font-weight:800;font-size:13px;color:var(--text);margin-bottom:4px;">🔍 Sudah Pernah Mengirim Pengajuan?</div>
          <div style="font-size:12px;color:var(--muted);margin-bottom:10px;">Masukkan <b>Kode Pengajuan</b> &amp; <b>Nomor WhatsApp</b> Anda untuk memeriksa persetujuan Admin Owner dan melanjutkan pengisian form otomatis.</div>
          <form id="regLookupForm" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;">
            <div style="flex:1;min-width:165px;">
              <label for="lookupRegCode">Kode Pengajuan *</label>
              <input id="lookupRegCode" class="mono" name="reg_code" required placeholder="REG-270102-A1B2">
            </div>
            <div style="flex:1;min-width:165px;">
              <label for="lookupPhone">Nomor WhatsApp *</label>
              <input id="lookupPhone" class="mono" name="phone" required placeholder="081234567890">
            </div>
            <div>
              <button type="submit" id="btnLookupReg" class="btn btn-outline-dark" style="height:40px;white-space:nowrap;">Cek &amp; Lanjutkan →</button>
            </div>
          </form>
          <div id="lookupResult" style="margin-top:10px;"></div>
        </div>
      </div>

      <!-- TAHAP 2: FORM AKTIVASI WORKSPACE OTOMATIS (TERISI DARI DATA YANG DISETUJUI OWNER) -->
      <div id="stage2SignupWrap" style="display:none;">
        <div class="approved-banner" id="approvedBanner">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
            <div>
              <div style="font-weight:800;font-size:14px;">✅ Pengajuan <span class="mono" id="approvedRegBadge">-</span> Telah Disetujui Admin Owner</div>
              <div style="margin-top:2px;font-size:12.5px;">Data di bawah telah diisi otomatis sesuai persetujuan Admin Owner. Silakan atur <b>Username &amp; Password Admin Login</b> lalu klik tombol aktivasi.</div>
            </div>
            <button type="button" class="btn btn-outline-dark btn-sm" id="btnBackToLeadStage">← Pengajuan Lain</button>
          </div>
        </div>

        <h2 style="margin:0 0 4px;font-size:21px;">🚀 Daftar &amp; Aktifkan Workspace ISP Instan</h2>
        <p style="margin:0 0 18px;font-size:13px;color:var(--muted);">Sistem otomatis menyiapkan database terisolasi &amp; akun administrator untuk ISP Anda.</p>

        <form id="saasSignupForm">
          <input type="hidden" id="approvalTokenInp" name="approval_token" value="">
          <div class="grid-2">
            <div>
              <label for="planSelect">Pilih Paket Sewa * <span style="font-weight:600;color:var(--emerald);font-size:11px;">(Disetujui Owner)</span></label>
              <select id="planSelect" name="plan_id" required tabindex="-1" style="pointer-events:none;background:#fffaf5;border-color:#fed7aa;font-weight:700;">
                <?php foreach ($plans as $idx => $p): ?>
                  <option value="<?= (int) $p['id'] ?>"
                          data-mo="<?= (int) round((float) ($p['price_monthly'] ?? 0)) ?>"
                          data-yr="<?= (int) round((float) ($p['price_yearly'] ?? ((float) $p['price_monthly'] * 10))) ?>"
                          <?= $idx === 1 ? 'selected' : '' ?>>
                    <?= $h($p['name']) ?> (Rp <?= number_format((float) $p['price_monthly'], 0, ',', '.') ?>/bln)
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <label for="cycleSelect">Siklus Langganan * <span style="font-weight:600;color:var(--emerald);font-size:11px;">(Disetujui Owner)</span></label>
              <select id="cycleSelect" name="billing_cycle" required tabindex="-1" style="pointer-events:none;background:#fffaf5;border-color:#fed7aa;font-weight:700;">
                <option value="monthly" selected>Bulanan (Bayar Tiap Bulan)</option>
                <option value="yearly">Tahunan (Hemat 2 Bulan / ~17%)</option>
              </select>
            </div>
            <div>
              <label for="compInput">Nama ISP / RT-RW Net *</label>
              <input id="compInput" name="company_name" required placeholder="Contoh: PT Sirnajaya Net">
            </div>
            <div>
              <label for="slugInput">Subdomain / Slug Akses *</label>
              <input id="slugInput" class="mono" name="slug" required placeholder="sirnajaya" pattern="[a-zA-Z0-9_-]{3,32}" title="3-32 karakter huruf, angka, garis bawah, atau strip">
              <div id="slugDomainPreview" class="mono" style="font-size:11.5px;color:var(--accent-dark);margin-top:4px;">
                <?= $effectiveDomain !== '' ? "🌐 Alamat akses: {$proto}://[subdomain]." . $h($effectiveDomain) : '🔗 Mode uji lokal: ./?tenant=[subdomain]' ?>
              </div>
            </div>
            <div>
              <label for="ownerInp">Nama Pemilik / PIC *</label>
              <input id="ownerInp" name="owner_name" required placeholder="Nama lengkap Anda">
            </div>
            <div>
              <label for="phoneInp">Nomor WhatsApp *</label>
              <input id="phoneInp" class="mono" name="phone" required placeholder="081234567890">
            </div>
            <div>
              <label for="emailInp">Email</label>
              <input id="emailInp" type="email" name="email" placeholder="admin@ispanda.id">
            </div>
            <div>
              <label for="adminUserInp">Username Admin Login *</label>
              <input id="adminUserInp" class="mono" name="admin_username" required value="admin">
            </div>
            <div>
              <label for="adminPassInp">Password Admin (Min. 6 Karakter) *</label>
              <input id="adminPassInp" class="mono" type="password" name="admin_password" required minlength="6" placeholder="******">
            </div>
          </div>
          <div style="margin-top:18px;">
            <button type="submit" id="btnSignup" class="btn btn-primary" style="width:100%;padding:13px;font-size:14.5px;">⚡ Buat Database &amp; Mulai Trial Gratis</button>
          </div>
        </form>
        <div id="signupResult"></div>
      </div>
    </section>

    <!-- FAQ -->
    <section id="faq">
      <div class="sec-head">
        <div class="sec-kicker">TANYA JAWAB (FAQ)</div>
        <h2>Pertanyaan yang Sering Diajukan</h2>
      </div>
      <div class="faq-wrap">
        <details class="faq-item" open>
          <summary>Apakah data pelanggan antar penyewa benar-benar terpisah?</summary>
          <p>Ya. Setiap penyewa mendapatkan database dan konteks autentikasi EXRadius sendiri yang terisolasi penuh, lengkap dengan logo dan identitas ISP masing-masing.</p>
        </details>
        <details class="faq-item">
          <summary>Apakah MikroTik saya wajib memiliki IP Public?</summary>
          <p>Tidak wajib. Di dalam aplikasi tersedia integrasi EXRadius serta dukungan tunnel VPN/NAT untuk router di belakang CGNAT maupun router ber-IP Public, termasuk untuk remote OLT.</p>
        </details>
        <details class="faq-item">
          <summary>Bagaimana jika jumlah pelanggan bertambah dan kuota paket penuh?</summary>
          <p>Anda bisa melakukan upgrade paket kapan saja langsung dari menu <b>Paket, Kuota &amp; Tagihan</b> dengan perhitungan prorata sisa masa aktif, tanpa mematikan layanan pelanggan yang sudah berjalan.</p>
        </details>
        <details class="faq-item">
          <summary>Apakah masa trial sudah berisi semua fitur lengkap?</summary>
          <p>Ya, seluruh paket (Starter hingga Enterprise) sudah aktif 100% fitur lengkap termasuk FTTH ODP, Remote OLT, Voucher Hotspot POS, Payment Gateway, Pembukuan Kas, dan Payroll Teknisi.</p>
        </details>
      </div>
    </section>
  </main>

  <footer class="site-footer">
    <div class="footer-inner">
      <div style="font-size:12.5px;color:#94a3b8;">
        Copyright <?= date('Y') ?> © EXTech
      </div>
      <div class="footer-links">
        <a href="#fitur">Fitur</a>
        <a href="#harga">Harga</a>
        <a href="./?panel=1">Login</a>
        <a href="portal.php" target="_blank" rel="noopener">Portal Pelanggan</a>
        <a href="reseller.php" target="_blank" rel="noopener">Portal Mitra</a>
        <?php if ($waHref !== ''): ?>
          <a class="btn btn-emerald btn-sm" href="<?= $h($waHref) ?>" target="_blank" rel="noopener" style="color:#fff;">💬 WhatsApp Sales</a>
        <?php endif; ?>
      </div>
    </div>
  </footer>

  <!-- MODAL CARI WORKSPACE PENYEWA -->
  <div class="ws-modal-backdrop" id="wsFinderModal" role="dialog" aria-modal="true" aria-labelledby="wsModalTitle">
    <div class="ws-modal">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
        <h3 id="wsModalTitle" style="margin:0;font-size:17px;">🔑 Masuk ke Workspace ISP Anda</h3>
        <button type="button" class="btn btn-outline-dark btn-sm" id="btnCloseWsModal">✕</button>
      </div>
      <p style="margin:0 0 12px;font-size:13px;color:var(--muted);">Masukkan <b>Subdomain / Slug</b> yang Anda daftarkan untuk menuju halaman login workspace ISP Anda.</p>
      <form id="wsFinderForm">
        <label for="wsSlugInput">Subdomain / Slug ISP *</label>
        <input id="wsSlugInput" class="mono" required placeholder="Contoh: sirnajaya" pattern="[a-zA-Z0-9_-]{3,32}">
        <div id="wsTargetPreview" class="mono" style="font-size:11.5px;color:var(--accent-dark);margin:6px 0 14px;">-</div>
        <div style="display:flex;gap:8px;justify-content:flex-end;">
          <button type="button" class="btn btn-outline-dark" id="btnCancelWsModal">Batal</button>
          <button type="submit" class="btn btn-primary">Buka Workspace →</button>
        </div>
      </form>
    </div>
  </div>

  <script>
    const escHtml = (s) => String(s ?? '').replace(/[&<>"']/g, (m) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
    const fmtIdr = (n) => 'Rp ' + Math.round(Number(n || 0)).toLocaleString('id-ID');
    const rootDomain = <?= json_encode($effectiveDomain) ?>;
    const domProto = <?= json_encode($proto) ?>;

    const adminWaBase = <?= json_encode($waHref !== '' ? ('https://wa.me/' . $waRaw) : '') ?>;
    const PENDING_REG_KEY = 'exradius_pending_reg_v1';
    let _pollTimer = null;

    // Billing cycle toggle syncs pricing cards, Step 1 form, and Step 2 form
    const leadPlanSel = document.getElementById('leadPlanSelect');
    const leadCycleSel = document.getElementById('leadCycleSelect');
    const planSel = document.getElementById('planSelect');
    const cycleSel = document.getElementById('cycleSelect');
    let activeCycle = 'monthly';

    const updateSelectOptionsText = (sel) => {
      if (!sel) return;
      [...sel.options].forEach(opt => {
        const mo = Number(opt.getAttribute('data-mo') || 0);
        const yr = Number(opt.getAttribute('data-yr') || 0);
        const nm = opt.textContent.split('(')[0].trim();
        opt.textContent = activeCycle === 'yearly'
          ? `${nm} (${fmtIdr(yr)}/thn)`
          : `${nm} (${fmtIdr(mo)}/bln)`;
      });
    };

    const syncCycleUI = (cycle) => {
      activeCycle = cycle === 'yearly' ? 'yearly' : 'monthly';
      if (cycleSel) cycleSel.value = activeCycle;
      if (leadCycleSel) leadCycleSel.value = activeCycle;
      document.querySelectorAll('.cycle-btn').forEach(b => b.classList.toggle('active', b.getAttribute('data-cycle') === activeCycle));
      document.querySelectorAll('.plan-card').forEach(card => {
        const mo = Number(card.getAttribute('data-price-monthly') || 0);
        const yr = Number(card.getAttribute('data-price-yearly') || (mo * 10));
        const pEl = card.querySelector('.js-plan-price');
        const uEl = card.querySelector('.js-plan-unit');
        const sEl = card.querySelector('.js-plan-yr-save');
        if (pEl) pEl.textContent = fmtIdr(activeCycle === 'yearly' ? yr : mo);
        if (uEl) uEl.textContent = activeCycle === 'yearly' ? '/ thn' : '/ bln';
        if (sEl) sEl.style.display = activeCycle === 'yearly' && (mo * 12 > yr) ? 'block' : 'none';
      });
      updateSelectOptionsText(planSel);
      updateSelectOptionsText(leadPlanSel);
    };
    document.querySelectorAll('.cycle-btn').forEach(btn => {
      btn.addEventListener('click', () => syncCycleUI(btn.getAttribute('data-cycle')));
    });
    cycleSel?.addEventListener('change', () => syncCycleUI(cycleSel.value));
    leadCycleSel?.addEventListener('change', () => syncCycleUI(leadCycleSel.value));

    const syncSelectedCard = (pid) => {
      document.querySelectorAll('.plan-card').forEach(c => c.classList.toggle('selected', String(c.getAttribute('data-plan-id')) === String(pid)));
    };
    document.querySelectorAll('.plan-card').forEach(card => {
      card.addEventListener('click', (ev) => {
        const pid = card.getAttribute('data-plan-id');
        const st2Visible = document.getElementById('stage2SignupWrap')?.style.display !== 'none';
        if (!st2Visible && leadPlanSel && pid) leadPlanSel.value = pid;
        if (!st2Visible && planSel && pid) planSel.value = pid;
        syncSelectedCard(pid);
        if (ev.target && ev.target.closest('.select-plan-btn')) {
          const targetId = st2Visible ? 'saasSignupForm' : 'saasLeadForm';
          document.getElementById(targetId)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
          setTimeout(() => document.getElementById(st2Visible ? 'adminPassInp' : 'leadCompInput')?.focus(), 250);
        }
      });
    });
    leadPlanSel?.addEventListener('change', () => {
      if (planSel) planSel.value = leadPlanSel.value;
      syncSelectedCard(leadPlanSel.value);
    });
    planSel?.addEventListener('change', () => syncSelectedCard(planSel.value));

    // Slug live preview for both Stage 1 & Stage 2
    const leadCompInp = document.getElementById('leadCompInput');
    const leadSlugInp = document.getElementById('leadSlugInput');
    const leadSlugPrev = document.getElementById('leadSlugPreview');
    let leadSlugTouched = false;
    const updateLeadSlugPreview = () => {
      if (!leadSlugPrev) return;
      const clean = (leadSlugInp?.value || '').toLowerCase().replace(/[^a-z0-9_-]/g, '') || 'sirnajaya';
      leadSlugPrev.textContent = rootDomain
        ? `🌐 Alamat akses: ${domProto}://${clean}.${rootDomain} (atau ./?tenant=${clean})`
        : `🔗 Preview lokal: ./?tenant=${clean}`;
    };
    leadSlugInp?.addEventListener('input', () => { leadSlugTouched = true; updateLeadSlugPreview(); });
    leadCompInp?.addEventListener('input', () => {
      if (leadSlugTouched || !leadSlugInp) return;
      leadSlugInp.value = leadCompInp.value.toLowerCase().replace(/^pt\s+|^cv\s+/i, '').replace(/[^a-z0-9]+/g, '').slice(0, 20);
      updateLeadSlugPreview();
    });
    updateLeadSlugPreview();

    const compInp = document.getElementById('compInput');
    const slugInp = document.getElementById('slugInput');
    const slugPrev = document.getElementById('slugDomainPreview');
    let slugTouched = true;
    const updateSlugPreview = () => {
      if (!slugPrev) return;
      const clean = (slugInp.value || '').toLowerCase().replace(/[^a-z0-9_-]/g, '') || 'sirnajaya';
      slugPrev.textContent = rootDomain
        ? `🌐 Alamat akses otomatis: ${domProto}://${clean}.${rootDomain} (atau ./?tenant=${clean})`
        : `🔗 Preview lokal: ./?tenant=${clean}`;
    };
    slugInp?.addEventListener('input', () => { slugTouched = true; updateSlugPreview(); });
    compInp?.addEventListener('input', () => {
      if (slugTouched || !slugInp) return;
      slugInp.value = compInp.value.toLowerCase().replace(/^pt\s+|^cv\s+/i, '').replace(/[^a-z0-9]+/g, '').slice(0, 20);
      updateSlugPreview();
    });
    updateSlugPreview();

    // Workspace Finder Modal
    const wsModal = document.getElementById('wsFinderModal');
    const wsSlugInp = document.getElementById('wsSlugInput');
    const wsTargetPrev = document.getElementById('wsTargetPreview');
    const buildWorkspaceUrl = (raw) => {
      const s = String(raw || '').toLowerCase().replace(/[^a-z0-9_-]/g, '');
      if (!s) return '';
      return rootDomain ? `${domProto}://${s}.${rootDomain}/` : `./?tenant=${encodeURIComponent(s)}`;
    };
    const updateWsPreview = () => {
      if (!wsTargetPrev) return;
      const s = String(wsSlugInp?.value || '').toLowerCase().replace(/[^a-z0-9_-]/g, '');
      wsTargetPrev.textContent = s ? `Tujuan: ${buildWorkspaceUrl(s)}` : 'Masukkan minimal 3 karakter huruf/angka.';
    };
    document.getElementById('btnOpenWorkspaceFinder')?.addEventListener('click', () => {
      if (wsModal) wsModal.style.display = 'flex';
      updateWsPreview();
      setTimeout(() => wsSlugInp?.focus(), 60);
    });
    const closeWsModal = () => { if (wsModal) wsModal.style.display = 'none'; };
    document.getElementById('btnCloseWsModal')?.addEventListener('click', closeWsModal);
    document.getElementById('btnCancelWsModal')?.addEventListener('click', closeWsModal);
    wsModal?.addEventListener('click', (e) => { if (e.target === wsModal) closeWsModal(); });
    wsSlugInp?.addEventListener('input', updateWsPreview);
    document.getElementById('wsFinderForm')?.addEventListener('submit', (e) => {
      e.preventDefault();
      const target = buildWorkspaceUrl(wsSlugInp?.value || '');
      if (target) window.location.href = target;
    });

    // Stage controller (Step 1: Lead Submission -> Admin Approval -> Step 2 Auto-Filled Signup Form)
    const setStepperState = (step) => {
      const s1 = document.getElementById('flowStep1');
      const s2 = document.getElementById('flowStep2');
      const s3 = document.getElementById('flowStep3');
      [s1, s2, s3].forEach(el => el?.classList.remove('active', 'done'));
      if (step === 1) {
        s1?.classList.add('active');
      } else if (step === 2) {
        s1?.classList.add('done');
        s2?.classList.add('active');
      } else if (step === 3) {
        s1?.classList.add('done');
        s2?.classList.add('done');
        s3?.classList.add('active');
      } else if (step === 4) {
        s1?.classList.add('done');
        s2?.classList.add('done');
        s3?.classList.add('done');
      }
    };

    const stopStatusPoll = () => {
      if (_pollTimer) { clearInterval(_pollTimer); _pollTimer = null; }
    };

    const savePendingLocal = (obj) => {
      try { localStorage.setItem(PENDING_REG_KEY, JSON.stringify(obj)); } catch (_) {}
    };
    const loadPendingLocal = () => {
      try { return JSON.parse(localStorage.getItem(PENDING_REG_KEY) || 'null'); } catch (_) { return null; }
    };
    const clearPendingLocal = () => {
      try { localStorage.removeItem(PENDING_REG_KEY); } catch (_) {}
    };

    const openApprovedSignupStage = (d, shouldScroll = false) => {
      stopStatusPoll();
      const s1Wrap = document.getElementById('stage1LeadWrap');
      const s2Wrap = document.getElementById('stage2SignupWrap');
      if (s1Wrap) s1Wrap.style.display = 'none';
      if (s2Wrap) s2Wrap.style.display = 'block';
      setStepperState(3);

      const tokInp = document.getElementById('approvalTokenInp');
      const regBadge = document.getElementById('approvedRegBadge');
      if (tokInp) tokInp.value = d.approval_token || '';
      if (regBadge) regBadge.textContent = d.reg_code || '-';

      syncCycleUI(d.billing_cycle || 'monthly');
      if (planSel && d.plan_id) planSel.value = String(d.plan_id);
      syncSelectedCard(d.plan_id);
      if (compInp) compInp.value = d.company_name || '';
      if (slugInp) slugInp.value = d.desired_slug || '';
      slugTouched = true;
      updateSlugPreview();
      const owInp = document.getElementById('ownerInp');
      const phInp = document.getElementById('phoneInp');
      const emInp = document.getElementById('emailInp');
      if (owInp) owInp.value = d.owner_name || '';
      if (phInp) phInp.value = d.phone || '';
      if (emInp) emInp.value = d.email || '';
      const passInp = document.getElementById('adminPassInp');
      if (passInp) passInp.value = '';
      const subBtn = document.getElementById('btnSignup');
      if (subBtn) subBtn.style.display = '';
      document.getElementById('signupResult').innerHTML = '';

      if (shouldScroll) {
        document.getElementById('daftar')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        setTimeout(() => passInp?.focus(), 350);
      }
    };

    const renderPendingStatusCard = (targetEl, d, phoneSnapshot = '') => {
      if (!targetEl) return;
      if (d.status === 'approved') {
        openApprovedSignupStage(d, true);
        return;
      }
      if (d.status === 'completed') {
        stopStatusPoll();
        clearPendingLocal();
        setStepperState(4);
        const wUrl = d.subdomain_url || d.preview_url || ('./?tenant=' + encodeURIComponent(d.slug || d.desired_slug || ''));
        targetEl.innerHTML = `
          <div class="ok-box">
            <div style="font-weight:800;font-size:15px;color:var(--emerald);margin-bottom:4px;">✅ Workspace ${escHtml(d.company_name)} Sudah Aktif!</div>
            <div style="font-size:12.5px;color:#334155;margin-bottom:10px;">Pengajuan <code class="mono">${escHtml(d.reg_code)}</code> telah selesai diaktifkan menjadi workspace.</div>
            <a class="btn btn-primary btn-sm" href="${escHtml(wUrl)}">🚀 Masuk ke Workspace (${escHtml(d.slug || d.desired_slug)}) →</a>
          </div>`;
        return;
      }
      if (d.status === 'rejected') {
        stopStatusPoll();
        setStepperState(1);
        targetEl.innerHTML = `
          <div style="margin-top:14px;padding:14px;border-radius:12px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:13px;">
            <div style="font-weight:800;margin-bottom:4px;">✕ Pengajuan ${escHtml(d.reg_code)} Ditolak Admin Owner</div>
            <div>Alasan: ${escHtml(d.reject_reason || 'Hubungi Admin Owner untuk informasi lebih lanjut.')}</div>
          </div>`;
        return;
      }

      setStepperState(2);
      const waText = encodeURIComponent(`Halo Admin EXRadius, saya baru saja mengajukan pendaftaran ISP:\nKode: ${d.reg_code}\nISP: ${d.company_name}\nSubdomain: ${d.desired_slug}\nMohon bantuannya untuk persetujuan aktivasi. Terima kasih.`);
      const waBtn = adminWaBase
        ? `<a class="btn btn-emerald btn-sm" href="${adminWaBase}?text=${waText}" target="_blank" rel="noopener">💬 Konfirmasi Admin via WA</a>`
        : '';
      targetEl.innerHTML = `
        <div class="pending-box" id="leadPendingBox">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
            <span style="font-weight:800;font-size:14px;color:#9a3412;">⏳ Menunggu Persetujuan Admin Owner</span>
            <code class="mono" style="padding:3px 9px;border-radius:99px;background:#fff;border:1px solid #fdba74;font-weight:800;color:#c2410c;">${escHtml(d.reg_code)}</code>
          </div>
          <div style="font-size:12.5px;color:#431407;margin-bottom:8px;">
            ISP: <b>${escHtml(d.company_name)}</b> • Subdomain: <code class="mono">${escHtml(d.desired_slug)}</code> • Paket: <b>${escHtml(d.plan_name || '-')}</b> (${d.billing_cycle === 'yearly' ? 'Tahunan' : 'Bulanan'})
          </div>
          <div style="font-size:12px;color:#7c2d12;margin-bottom:12px;">
            🔄 Sistem memantau persetujuan otomatis setiap 8 detik. Begitu disetujui Admin Owner, form pembuatan database akan langsung terbuka dan terisi otomatis.
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="button" class="btn btn-primary btn-sm" id="btnRefreshPendingStatus">🔄 Cek Status Sekarang</button>
            <button type="button" class="btn btn-outline-dark btn-sm" id="btnCopyRegCode">📋 Salin Kode</button>
            ${waBtn}
            <button type="button" class="btn btn-outline-dark btn-sm" id="btnResetPendingLead">Ajukan Data Baru</button>
          </div>
        </div>
      `;
      document.getElementById('btnCopyRegCode')?.addEventListener('click', async (ev) => {
        try { await navigator.clipboard.writeText(d.reg_code || ''); ev.target.textContent = '✓ Tersalin'; } catch (_) {}
      });
      document.getElementById('btnResetPendingLead')?.addEventListener('click', () => {
        stopStatusPoll();
        clearPendingLocal();
        targetEl.innerHTML = '';
        setStepperState(1);
      });
      const triggerCheck = async () => {
        if (!d.reg_code || !phoneSnapshot) return;
        try {
          const stRes = await apiStatusCheck({ reg_code: d.reg_code, phone: phoneSnapshot });
          if (stRes?.status && stRes.status !== 'pending') {
            renderPendingStatusCard(targetEl, stRes, phoneSnapshot);
          }
        } catch (_) {}
      };
      document.getElementById('btnRefreshPendingStatus')?.addEventListener('click', triggerCheck);
      stopStatusPoll();
      _pollTimer = setInterval(triggerCheck, 8000);
    };

    const apiStatusCheck = async (params) => {
      const qs = new URLSearchParams(params);
      const res = await fetch(`api.php?action=saas_registration_status&${qs.toString()}`, {
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
      });
      const json = await res.json().catch(() => ({ success: false, message: 'Respons server tidak valid.' }));
      if (!res.ok || !json.success) throw new Error(json.message || 'Gagal memeriksa status pengajuan.');
      return json.data;
    };

    document.getElementById('btnBackToLeadStage')?.addEventListener('click', () => {
      document.getElementById('stage2SignupWrap').style.display = 'none';
      document.getElementById('stage1LeadWrap').style.display = 'block';
      setStepperState(1);
    });

    // Step 1 Submit (Pre-Registration Request)
    document.getElementById('saasLeadForm')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const btn = document.getElementById('btnLeadSubmit');
      const box = document.getElementById('leadResult');
      const payload = Object.fromEntries(new FormData(e.target).entries());
      btn.disabled = true;
      btn.textContent = 'Mengirim pengajuan ke Admin Owner...';
      try {
        const res = await fetch('api.php?action=saas_registration_submit', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
          body: JSON.stringify(payload),
        });
        const json = await res.json().catch(() => ({ success: false, message: 'Respons server tidak valid.' }));
        if (!res.ok || !json.success) throw new Error(json.message || 'Gagal mengirim pengajuan.');
        const d = json.data;
        savePendingLocal({ reg_code: d.reg_code, phone: payload.phone });
        const lkCode = document.getElementById('lookupRegCode');
        const lkPhone = document.getElementById('lookupPhone');
        if (lkCode) lkCode.value = d.reg_code || '';
        if (lkPhone) lkPhone.value = payload.phone || '';
        renderPendingStatusCard(box, d, payload.phone || '');
      } catch (err) {
        box.innerHTML = `<div style="margin-top:14px;padding:12px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;font-size:13px;">✕ ${escHtml(err?.message || 'Gagal mengirim pengajuan.')}</div>`;
      } finally {
        btn.disabled = false;
        btn.textContent = '📨 Kirim Pengajuan untuk Persetujuan Admin Owner';
      }
    });

    // Manual Lookup Submit
    document.getElementById('regLookupForm')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const box = document.getElementById('lookupResult');
      const btn = document.getElementById('btnLookupReg');
      const fd = Object.fromEntries(new FormData(e.target).entries());
      btn.disabled = true;
      btn.textContent = 'Memeriksa...';
      try {
        const d = await apiStatusCheck({ reg_code: fd.reg_code || '', phone: fd.phone || '' });
        savePendingLocal({ reg_code: d.reg_code, phone: fd.phone || '' });
        if (d.status === 'approved') {
          box.innerHTML = '';
          openApprovedSignupStage(d, true);
        } else {
          renderPendingStatusCard(box, d, fd.phone || '');
        }
      } catch (err) {
        box.innerHTML = `<div style="padding:10px 12px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;font-size:12.5px;">✕ ${escHtml(err?.message || 'Pengajuan tidak ditemukan.')}</div>`;
      } finally {
        btn.disabled = false;
        btn.textContent = 'Cek & Lanjutkan →';
      }
    });

    // Auto-resume from ?reg_token= URL or saved localStorage pending registration
    (async () => {
      const urlTok = new URLSearchParams(window.location.search).get('reg_token') || '';
      if (urlTok) {
        try {
          const d = await apiStatusCheck({ token: urlTok });
          if (d.status === 'approved') {
            openApprovedSignupStage(d, true);
          } else {
            renderPendingStatusCard(document.getElementById('leadResult'), d);
            document.getElementById('daftar')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
          return;
        } catch (err) {
          document.getElementById('leadResult').innerHTML = `<div style="margin-top:14px;padding:12px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;font-size:13px;">✕ ${escHtml(err?.message || 'Link persetujuan tidak valid.')}</div>`;
          return;
        }
      }
      const saved = loadPendingLocal();
      if (saved && saved.reg_code && saved.phone) {
        const lkCode = document.getElementById('lookupRegCode');
        const lkPhone = document.getElementById('lookupPhone');
        if (lkCode) lkCode.value = saved.reg_code;
        if (lkPhone) lkPhone.value = saved.phone;
        try {
          const d = await apiStatusCheck({ reg_code: saved.reg_code, phone: saved.phone });
          if (d.status === 'approved') {
            openApprovedSignupStage(d, false);
          } else if (d.status === 'pending') {
            renderPendingStatusCard(document.getElementById('leadResult'), d, saved.phone);
          } else if (d.status === 'completed') {
            clearPendingLocal();
          }
        } catch (_) {}
      }
    })();

    // Step 2: Public Approved Workspace Provisioning Submit
    document.getElementById('saasSignupForm')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const btn = document.getElementById('btnSignup');
      const box = document.getElementById('signupResult');
      const payload = Object.fromEntries(new FormData(e.target).entries());
      const credsSnapshot = {
        user: String(payload.admin_username || 'admin'),
        pass: String(payload.admin_password || ''),
      };
      btn.disabled = true;
      btn.textContent = 'Menyiapkan database & subdomain penyewa...';
      const ac = typeof AbortController !== 'undefined' ? new AbortController() : null;
      const timer = ac ? setTimeout(() => ac.abort(), 30000) : null;
      try {
        const res = await fetch('api.php?action=saas_public_register', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
          body: JSON.stringify(payload),
          ...(ac ? { signal: ac.signal } : {}),
        });
        const json = await res.json().catch(() => ({ success: false, message: 'Respons server tidak valid.' }));
        if (!res.ok || !json.success) throw new Error(json.message || 'Gagal mendaftar.');
        const d = json.data;
        clearPendingLocal();
        setStepperState(4);
        const mainUrl = (d.fqdn && d.subdomain_url) ? d.subdomain_url : d.preview_url;
        const dnsNote = d.dns_status === 'provisioned'
          ? '✅ Record DNS subdomain otomatis dibuat via API penyedia domain.'
          : (d.dns_status === 'wildcard_ready'
            ? '⚡ Subdomain Wildcard (*.domain) langsung aktif otomatis.'
            : (d.dns_status === 'failed'
              ? `⚠ Auto-DNS gagal (${escHtml(d.dns_error || 'cek API')}), gunakan link alternatif di bawah.`
              : '🔗 Workspace siap digunakan — klik tombol di bawah untuk login.'));
        box.innerHTML = `
          <div class="ok-box">
            <div style="font-weight:800;font-size:16px;color:var(--emerald);margin-bottom:6px;">✅ Workspace ${escHtml(d.company_name)} Siap Digunakan!</div>
            <div style="font-size:13px;margin-bottom:8px;">
              Alamat Subdomain: <code class="mono">${escHtml(d.fqdn || (d.slug + ' (preview)'))}</code> • Database: <code class="mono">${escHtml(d.db_name)}</code> • Trial hingga: <b>${escHtml(d.expires_at)}</b>
            </div>
            <div style="padding:10px 12px;border-radius:10px;background:#fff;border:1px solid var(--border);margin-bottom:10px;font-size:12.5px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
              <div class="mono">
                Username: <b>${escHtml(credsSnapshot.user)}</b> • Password: <b id="resCredPass" data-masked="1">••••••</b>
              </div>
              <div style="display:flex;gap:6px;">
                <button type="button" class="btn btn-outline-dark btn-sm" id="btnToggleCredPass">👁 Lihat</button>
                <button type="button" class="btn btn-outline-dark btn-sm" id="btnCopyCreds">📋 Salin Data Login</button>
              </div>
            </div>
            <div style="font-size:12px;color:#334155;margin-bottom:12px;">${dnsNote}</div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;">
              <a class="btn btn-primary" href="${escHtml(mainUrl)}">🚀 Buka ${escHtml(d.fqdn ? d.fqdn : 'Workspace Penyewa')} →</a>
              ${d.fqdn && d.preview_url ? `<a class="btn btn-outline-dark" href="${escHtml(d.preview_url)}">Link Alternatif (?tenant=${escHtml(d.slug)})</a>` : ''}
            </div>
          </div>
        `;
        const passEl = document.getElementById('resCredPass');
        document.getElementById('btnToggleCredPass')?.addEventListener('click', (ev) => {
          if (!passEl) return;
          const isMasked = passEl.getAttribute('data-masked') === '1';
          passEl.textContent = isMasked ? credsSnapshot.pass : '••••••';
          passEl.setAttribute('data-masked', isMasked ? '0' : '1');
          ev.target.textContent = isMasked ? '🙈 Sembunyi' : '👁 Lihat';
        });
        document.getElementById('btnCopyCreds')?.addEventListener('click', async (ev) => {
          const txt = `Workspace EXRadius: ${d.company_name}\nURL: ${mainUrl}\nUsername: ${credsSnapshot.user}\nPassword: ${credsSnapshot.pass}`;
          try {
            await navigator.clipboard.writeText(txt);
            ev.target.textContent = '✓ Tersalin';
          } catch (_) {
            ev.target.textContent = 'Salin Manual';
          }
        });
        e.target.reset();
        const tokReset = document.getElementById('approvalTokenInp');
        if (tokReset) tokReset.value = '';
        btn.style.display = 'none';
      } catch (err) {
        const msg = err?.name === 'AbortError' ? 'Waktu tunggu habis (30 detik). Silakan periksa daftar penyewa atau coba lagi.' : (err?.message || 'Gagal mendaftar.');
        box.innerHTML = `<div style="margin-top:14px;padding:12px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;font-size:13px;">✕ ${escHtml(msg)}</div>`;
      } finally {
        if (timer) clearTimeout(timer);
        btn.disabled = false;
        btn.textContent = '⚡ Buat Database & Mulai Trial Gratis';
      }
    });
  </script>
</body>
</html>
