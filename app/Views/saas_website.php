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
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
  <style>
    :root {
      --bg: #0b0d13;
      --surface: #f6f7fa;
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
    body { margin: 0; font-family: 'Inter', system-ui, -apple-system, sans-serif; background: var(--surface); color: var(--text); line-height: 1.55; -webkit-font-smoothing: antialiased; }
    h1, h2, h3 { font-family: 'Plus Jakarta Sans', 'Inter', system-ui, sans-serif; }
    .mono { font-family: 'JetBrains Mono', monospace; }
    .container { max-width: 1180px; margin: 0 auto; padding: 0 20px; }

    /* Sticky Navbar */
    .site-nav { position: sticky; top: 0; z-index: 40; background: rgba(11, 13, 19, 0.94); backdrop-filter: blur(14px); border-bottom: 1px solid rgba(249, 115, 22, 0.24); box-shadow: 0 4px 24px rgba(0, 0, 0, 0.28); color: #fff; }
    .site-nav-inner { max-width: 1180px; margin: 0 auto; padding: 11px 20px; display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: nowrap; }
    .nav-brand { display: flex; align-items: center; gap: 10px; text-decoration: none; color: #fff; font-weight: 800; font-size: 16.5px; letter-spacing: -0.02em; white-space: nowrap; }
    .nav-brand img { height: 26px; width: auto; object-fit: contain; background: transparent; padding: 0; border: none; border-radius: 0; box-shadow: none; }
    .nav-brand img[data-logo-tone="dark"],
    .nav-brand img[data-logo-tone="balanced"] { filter: invert(1) hue-rotate(180deg) saturate(1.28) brightness(1.14) contrast(1.06); mix-blend-mode: lighten; }
    .nav-links { display: flex; align-items: center; gap: 20px; font-size: 13px; font-weight: 600; white-space: nowrap; }
    .nav-links a { color: #cbd5e1; text-decoration: none; transition: color .15s; }
    .nav-links a:hover { color: #fb923c; }
    .nav-actions { display: flex; align-items: center; gap: 8px; flex-wrap: nowrap; flex-shrink: 0; }

    /* Buttons */
    .btn { border: none; border-radius: 10px; padding: 10px 16px; font-weight: 700; font-size: 13.5px; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; justify-content: center; gap: 6px; font-family: inherit; transition: transform .12s, box-shadow .16s, background .16s, border-color .16s, color .16s; }
    .btn:active { transform: translateY(1px); }
    .btn-primary { background: linear-gradient(135deg, #f97316, #ea580c); color: #fff; box-shadow: 0 6px 20px rgba(249, 115, 22, 0.30); }
    .btn-primary:hover { box-shadow: 0 10px 26px rgba(249, 115, 22, 0.42); transform: translateY(-1px); }
    .btn-carbon { background: #11141c; color: #fff; border: 1px solid #1f2433; }
    .btn-carbon:hover { background: linear-gradient(135deg, #f97316, #ea580c); border-color: #f97316; box-shadow: 0 8px 20px rgba(249, 115, 22, 0.28); }
    .btn-emerald { background: linear-gradient(135deg, #059669, #10b981); color: #fff; box-shadow: 0 6px 18px rgba(5, 150, 105, 0.24); }
    .btn-ghost { background: rgba(255, 255, 255, 0.06); border: 1px solid rgba(255, 255, 255, 0.20); color: #f8fafc; }
    .btn-ghost:hover { background: rgba(255, 255, 255, 0.12); border-color: rgba(249, 115, 22, 0.55); }
    .btn-outline-dark { background: #fff; border: 1px solid var(--border); color: var(--text); }
    .btn-outline-dark:hover { background: #fff7ed; border-color: rgba(249, 115, 22, 0.45); }
    .btn-sm { padding: 7px 13px; font-size: 12.5px; }

    /* Hero */
    .hero-wrap { position: relative; overflow: hidden; background: radial-gradient(circle at 76% 24%, rgba(249, 115, 22, 0.20), transparent 46%), radial-gradient(circle at 12% 18%, rgba(251, 146, 60, 0.09), transparent 40%), linear-gradient(135deg, #0b0d13 0%, #131722 58%, #181c28 100%); color: #f8fafc; padding: 48px 20px 56px; border-bottom: 1px solid rgba(249, 115, 22, 0.28); }
    .hero-wrap::before { content: ''; position: absolute; inset: 0; background-image: radial-gradient(rgba(255, 255, 255, 0.06) 1px, transparent 1px); background-size: 24px 24px; pointer-events: none; mask-image: linear-gradient(to bottom, rgba(0,0,0,0.8), transparent 92%); -webkit-mask-image: linear-gradient(to bottom, rgba(0,0,0,0.8), transparent 92%); }
    .hero { position: relative; z-index: 1; max-width: 1160px; margin: 0 auto; }
    .hero-grid { display: grid; grid-template-columns: minmax(0, 1.04fr) minmax(0, 0.96fr); gap: 32px; align-items: center; margin-bottom: 32px; }
    .hero-copy { text-align: left; }
    .pill { display: inline-flex; align-items: center; gap: 8px; padding: 5px 13px; border-radius: 99px; background: rgba(249, 115, 22, 0.12); color: #fdba74; border: 1px solid rgba(249, 115, 22, 0.34); font-size: 10.5px; font-weight: 700; letter-spacing: 0.04em; margin-bottom: 14px; }
    .live-dot { width: 7px; height: 7px; border-radius: 99px; background: #f97316; box-shadow: 0 0 0 3px rgba(249, 115, 22, 0.28); flex-shrink: 0; }
    .hero h1 { margin: 0 0 12px; font-size: clamp(23px, 2.6vw, 33px); font-weight: 800; letter-spacing: -0.03em; line-height: 1.20; }
    .hero p { color: #cbd5e1; margin: 0 0 22px; font-size: 13.5px; line-height: 1.65; max-width: 530px; }
    .hero-cta { display: flex; gap: 12px; justify-content: flex-start; flex-wrap: wrap; }
    .hero-visual { position: relative; background: transparent; border: none; padding: 0; border-radius: 0; box-shadow: none; }
    .hero-visual::before { content: ''; position: absolute; inset: -10% -6%; background: radial-gradient(ellipse at 52% 48%, rgba(249, 115, 22, 0.26) 0%, rgba(249, 115, 22, 0.07) 48%, transparent 72%); filter: blur(26px); z-index: 0; pointer-events: none; }
    .hero-visual-stage { position: relative; z-index: 1; -webkit-mask-image: radial-gradient(closest-side at 50% 48%, #000 58%, rgba(0, 0, 0, 0.78) 76%, rgba(0, 0, 0, 0.22) 91%, transparent 100%); mask-image: radial-gradient(closest-side at 50% 48%, #000 58%, rgba(0, 0, 0, 0.78) 76%, rgba(0, 0, 0, 0.22) 91%, transparent 100%); }
    .hero-visual-stage::after { content: ''; position: absolute; inset: 0; pointer-events: none; background: radial-gradient(closest-side at 50% 48%, transparent 64%, rgba(11, 13, 19, 0.42) 86%, rgba(11, 13, 19, 0.92) 100%); }
    .hero-visual img { display: block; width: 100%; height: auto; border-radius: 0; object-fit: cover; filter: contrast(1.03) saturate(1.04); }
    .hero-trust { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 12px; max-width: 1160px; margin: 0 auto; text-align: left; }
    @media (max-width: 920px) {
      .hero-grid { grid-template-columns: 1fr; gap: 24px; }
      .hero-copy { text-align: center; }
      .hero p { margin-left: auto; margin-right: auto; }
      .hero-cta { justify-content: center; }
      .site-nav-inner { flex-wrap: wrap; }
    }
    .trust-pill { display: flex; align-items: flex-start; gap: 11px; padding: 13px 15px; border-radius: 14px; background: rgba(255, 255, 255, 0.045); border: 1px solid rgba(255, 255, 255, 0.09); backdrop-filter: blur(8px); transition: border-color .16s, background .16s, transform .16s; }
    .trust-pill:hover { border-color: rgba(249, 115, 22, 0.45); background: rgba(249, 115, 22, 0.07); transform: translateY(-1px); }
    .trust-ico { width: 32px; height: 32px; border-radius: 9px; background: rgba(249, 115, 22, 0.14); border: 1px solid rgba(249, 115, 22, 0.28); color: #fb923c; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; margin-top: 1px; }
    .trust-pill b { display: block; font-size: 12.5px; font-weight: 700; color: #f8fafc; margin-bottom: 2px; }
    .trust-pill span { font-size: 11.5px; color: #94a3b8; line-height: 1.45; display: block; }

    /* Main Content Flow */
    .main-flow { padding: 52px 20px 72px; }
    .sec-head { text-align: center; max-width: 660px; margin: 0 auto 30px; }
    .sec-kicker { display: inline-block; padding: 3px 10px; border-radius: 99px; background: rgba(249, 115, 22, 0.09); border: 1px solid rgba(249, 115, 22, 0.20); font-size: 10.5px; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase; color: var(--accent-dark); margin-bottom: 10px; }
    .sec-head h2 { margin: 0 0 8px; font-size: clamp(20px, 2.4vw, 27px); font-weight: 800; letter-spacing: -0.025em; color: var(--text); }
    .sec-head p { margin: 0; color: var(--muted); font-size: 13.5px; line-height: 1.6; }

    /* Features Grid */
    .feat-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(290px, 1fr)); gap: 16px; margin-bottom: 64px; }
    .feat-card { position: relative; background: var(--card); border: 1px solid var(--border); border-radius: 16px; padding: 22px; box-shadow: 0 6px 20px rgba(17, 20, 28, 0.04); transition: transform .16s, border-color .16s, box-shadow .16s; }
    .feat-card:hover { transform: translateY(-2px); border-color: rgba(249, 115, 22, 0.45); box-shadow: 0 14px 30px rgba(17, 20, 28, 0.08); }
    .feat-top { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 14px; }
    .feat-icon { width: 42px; height: 42px; border-radius: 11px; background: linear-gradient(135deg, rgba(249, 115, 22, 0.14), rgba(249, 115, 22, 0.05)); border: 1px solid rgba(249, 115, 22, 0.24); color: var(--accent-dark); display: flex; align-items: center; justify-content: center; }
    .feat-idx { font-family: 'JetBrains Mono', monospace; font-size: 11px; font-weight: 700; color: #cbd5e1; transition: color .16s; }
    .feat-card:hover .feat-idx { color: var(--accent); }
    .feat-card h3 { margin: 0 0 6px; font-size: 15px; font-weight: 800; letter-spacing: -0.015em; }
    .feat-card p { margin: 0; font-size: 13px; color: var(--muted); line-height: 1.55; }

    /* Billing Toggle */
    .cycle-switch-wrap { display: flex; justify-content: center; margin-bottom: 26px; }
    .cycle-switch { display: inline-flex; padding: 4px; background: #e8eaef; border: 1px solid #dde1e8; border-radius: 12px; gap: 4px; }
    .cycle-btn { border: none; border-radius: 9px; padding: 8px 16px; font-size: 13px; font-weight: 700; cursor: pointer; background: transparent; color: #475569; font-family: inherit; transition: all .15s; }
    .cycle-btn.active { background: #11141c; color: #fff; box-shadow: 0 4px 12px rgba(17, 20, 28, 0.16); }
    .save-tag { display: inline-block; margin-left: 5px; padding: 2px 7px; border-radius: 99px; background: rgba(249, 115, 22, 0.18); color: #fb923c; font-size: 10.5px; font-weight: 800; }

    /* Plans Grid */
    .plans { display: grid; grid-template-columns: repeat(auto-fit, minmax(310px, 1fr)); gap: 18px; margin-bottom: 64px; }
    .plan-card { position: relative; overflow: hidden; background: var(--card); border: 1.5px solid var(--border); border-radius: 18px; padding: 22px; display: flex; flex-direction: column; justify-content: space-between; transition: transform .16s, border-color .16s, box-shadow .16s; cursor: pointer; box-shadow: 0 6px 22px rgba(17, 20, 28, 0.04); }
    .plan-card::before { content: ''; position: absolute; left: 0; right: 0; top: 0; height: 3px; background: linear-gradient(90deg, #11141c 0%, #f97316 100%); opacity: 0.72; }
    .plan-card:hover { transform: translateY(-3px); border-color: rgba(249, 115, 22, 0.55); box-shadow: 0 16px 34px rgba(17, 20, 28, 0.09); }
    .plan-card.selected { border-color: var(--accent); box-shadow: 0 16px 36px rgba(249, 115, 22, 0.18); transform: translateY(-3px); }
    .plan-card.selected::before { opacity: 1; height: 4px; }
    .plan-card.selected .select-plan-btn { background: linear-gradient(135deg, #f97316, #ea580c); border-color: #f97316; color: #fff; box-shadow: 0 8px 20px rgba(249, 115, 22, 0.28); }
    .plan-quota-box { padding: 12px 14px; border-radius: 12px; background: #f8fafc; border: 1px solid #e5e7eb; margin-bottom: 12px; }
    .price { font-size: 24px; font-weight: 800; color: var(--text); margin: 10px 0 4px; letter-spacing: -0.02em; }

    /* Spotlight Executive Tier (PRO) */
    .plan-card.is-popular { background: linear-gradient(168deg, #0e1118 0%, #171c29 100%); color: #f8fafc; border-color: rgba(249, 115, 22, 0.65); box-shadow: 0 20px 44px rgba(11, 13, 19, 0.22); }
    .plan-card.is-popular::before { height: 4px; opacity: 1; background: linear-gradient(90deg, #f97316, #fb923c); }
    .plan-card.is-popular .price { color: #fff; }
    .plan-card.is-popular .plan-sub,
    .plan-card.is-popular .js-plan-unit { color: #94a3b8 !important; }
    .plan-card.is-popular .plan-quota-box { background: rgba(255, 255, 255, 0.05); border-color: rgba(249, 115, 22, 0.28); }
    .plan-card.is-popular .plan-quota-box div,
    .plan-card.is-popular ul { color: #cbd5e1 !important; }
    .plan-card.is-popular .plan-quota-online { color: #ffffff !important; }

    /* Steps */
    .steps-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 16px; margin-bottom: 56px; }
    .step-card { position: relative; background: var(--card); border: 1px solid var(--border); border-radius: 16px; padding: 22px; transition: border-color .16s, box-shadow .16s; box-shadow: 0 4px 16px rgba(17, 20, 28, 0.03); }
    .step-card:hover { border-color: rgba(249, 115, 22, 0.45); box-shadow: 0 10px 26px rgba(17, 20, 28, 0.06); }
    .step-num { display: inline-flex; width: 34px; height: 34px; border-radius: 10px; background: #11141c; color: #fb923c; border: 1.5px solid rgba(249, 115, 22, 0.7); box-shadow: 0 4px 12px rgba(249, 115, 22, 0.16); font-family: 'JetBrains Mono', monospace; font-weight: 800; font-size: 12.5px; align-items: center; justify-content: center; margin-bottom: 12px; }

    /* Executive CTA Card & Register Modal */
    .cta-banner { background: linear-gradient(135deg, #0e1118 0%, #171c28 100%); color: #f8fafc; border: 1px solid rgba(249, 115, 22, 0.35); border-radius: 22px; padding: 34px 32px; max-width: 1040px; margin: 0 auto 60px; box-shadow: 0 20px 44px rgba(11, 13, 19, 0.16); }
    .cta-banner-row { display: flex; justify-content: space-between; align-items: center; gap: 22px; flex-wrap: wrap; }
    .cta-banner-actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; flex-shrink: 0; }
    .form-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 14px; flex-wrap: nowrap; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid #f1f5f9; }
    .form-badge { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 99px; background: rgba(249, 115, 22, 0.14); border: 1px solid rgba(249, 115, 22, 0.34); color: #fdba74; font-size: 10.5px; font-weight: 700; white-space: nowrap; letter-spacing: 0.04em; text-transform: uppercase; }
    .reg-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 11px 13px; }
    label { display: block; font-size: 11.5px; font-weight: 700; margin-bottom: 4px; color: #334155; }
    input, select, textarea { width: 100%; padding: 8.5px 11px; border-radius: 9px; border: 1px solid #dce1ea; font-size: 13px; font-family: inherit; background: #f9fafb; color: var(--text); transition: background .14s, border-color .14s, box-shadow .14s; }
    input:focus, select:focus, textarea:focus { outline: none; background: #ffffff; border-color: var(--accent); box-shadow: 0 0 0 3px rgba(249, 115, 22, 0.16); }
    .ok-box { padding: 18px; border-radius: 14px; background: rgba(5, 150, 105, 0.08); border: 1.5px solid rgba(5, 150, 105, 0.35); margin-top: 14px; }

    /* Registration Confirmation & Status Lookup */
    .pending-box { margin-top: 14px; padding: 16px; border-radius: 14px; background: #fffaf5; border: 1.5px solid #fdba74; color: #431407; text-align: left; }
    .lookup-bar { margin-top: 18px; padding: 18px; border-radius: 14px; background: #ffffff; border: 1px solid #e2e8f0; color: var(--text); }
    textarea { resize: vertical; }

    /* Executive Split-Pane Register Modal */
    .reg-modal { background: #fff; border-radius: 22px; max-width: 880px; width: 100%; max-height: 94vh; overflow: hidden; display: grid; grid-template-columns: 272px minmax(0, 1fr); box-shadow: 0 32px 72px rgba(2, 6, 23, 0.48), 0 0 0 1px rgba(249, 115, 22, 0.22); color: var(--text); }
    .reg-side { position: relative; background: radial-gradient(circle at 18% 12%, rgba(249, 115, 22, 0.22), transparent 55%), linear-gradient(165deg, #0b0d13 0%, #151926 100%); color: #f8fafc; padding: 24px 20px; display: flex; flex-direction: column; justify-content: space-between; gap: 18px; border-right: 1px solid rgba(249, 115, 22, 0.22); }
    .reg-side::before { content: ''; position: absolute; inset: 0; background-image: radial-gradient(rgba(255, 255, 255, 0.055) 1px, transparent 1px); background-size: 20px 20px; pointer-events: none; }
    .reg-side-inner { position: relative; z-index: 1; }
    .reg-sum-card { margin-top: 16px; padding: 14px; border-radius: 14px; background: rgba(255, 255, 255, 0.05); border: 1px solid rgba(249, 115, 22, 0.30); }
    .reg-main { padding: 22px 26px; overflow-y: auto; max-height: 94vh; }
    .modal-x-btn { width: 32px; height: 32px; border-radius: 9px; border: 1px solid #e2e8f0; background: #f8fafc; color: #475569; font-weight: 800; font-size: 14px; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; transition: all .14s; }
    .modal-x-btn:hover { background: #fff7ed; border-color: rgba(249, 115, 22, 0.5); color: var(--accent-dark); }

    /* FAQ */
    .faq-wrap { max-width: 840px; margin: 0 auto 24px; display: flex; flex-direction: column; gap: 10px; }
    .faq-item { background: var(--card); border: 1px solid var(--border); border-radius: 14px; padding: 15px 18px; transition: border-color .15s, box-shadow .15s; }
    .faq-item[open] { border-color: rgba(249, 115, 22, 0.45); box-shadow: 0 8px 22px rgba(17, 20, 28, 0.05); }
    .faq-item summary { cursor: pointer; font-weight: 700; font-size: 14px; color: var(--text); list-style: none; display: flex; justify-content: space-between; align-items: center; gap: 12px; }
    .faq-item summary::-webkit-details-marker { display: none; }
    .faq-item summary::after { content: '+'; width: 24px; height: 24px; border-radius: 99px; background: rgba(249, 115, 22, 0.10); color: var(--accent-dark); display: inline-flex; align-items: center; justify-content: center; font-size: 16px; font-weight: 800; flex-shrink: 0; }
    .faq-item[open] summary::after { content: '−'; background: var(--accent); color: #fff; }
    .faq-item p { margin: 10px 0 0; font-size: 13px; color: var(--muted); line-height: 1.6; }

    /* Footer */
    .site-footer { background: #0b0d13; color: #cbd5e1; border-top: 1px solid rgba(249, 115, 22, 0.25); padding: 30px 20px; }
    .footer-inner { max-width: 1180px; margin: 0 auto; display: flex; justify-content: space-between; align-items: center; gap: 18px; flex-wrap: wrap; font-size: 13px; }
    .footer-links { display: flex; gap: 18px; flex-wrap: wrap; align-items: center; }
    .footer-links a { color: #94a3b8; text-decoration: none; font-weight: 600; transition: color .15s; }
    .footer-links a:hover { color: #fb923c; }

    /* Workspace Lookup Modal */
    .ws-modal-backdrop { position: fixed; inset: 0; background: rgba(7, 9, 14, 0.78); backdrop-filter: blur(6px); display: none; align-items: center; justify-content: center; padding: 18px; z-index: 90; }
    .ws-modal { background: #fff; border-top: 3px solid var(--accent); border-radius: 20px; padding: 24px; max-width: 460px; width: 100%; box-shadow: 0 28px 60px rgba(2, 6, 23, 0.38); }

    @media (max-width: 780px) {
      .nav-links { display: none; }
      .hero-wrap { padding: 36px 16px 46px; }
      .main-flow { padding: 36px 16px 56px; }
      .cta-banner { padding: 20px; }
      .reg-modal { grid-template-columns: 1fr; overflow-y: auto; }
      .reg-side { padding: 18px; border-right: none; border-bottom: 1px solid rgba(249, 115, 22, 0.22); }
      .reg-main { padding: 18px; overflow-y: visible; max-height: none; }
      .reg-grid { grid-template-columns: 1fr; }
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
          <img src="<?= $h($logoUrl) ?>" alt="<?= $h($brandName) ?>" data-logo-tone="<?= $h($brand['app_logo_tone'] ?? 'balanced') ?>">
        <?php else: ?>
          <span>EX<span style="color:#f97316;">Radius</span></span>
        <?php endif; ?>
      </a>

      <nav class="nav-links" aria-label="Navigasi Website">
        <a href="#fitur">Fitur Lengkap</a>
        <a href="#harga">Paket &amp; Harga</a>
        <a href="#cara-mulai">Cara Mulai</a>
        <a href="#daftar" id="navRegisterLink">Daftar Gratis</a>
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
          <span class="pill"><span class="live-dot"></span> ENTERPRISE ISP CLOUD PLATFORM — ISOLASI DEDICATED PER TENANT</span>
          <h1>Platform Cloud Billing ISP &amp; <span style="color:#fb923c;">EXRadius</span> Terintegrasi</h1>
          <p>Otomatisasi penagihan PPPoE &amp; Voucher, Auto-Isolir MikroTik, Remote OLT multi-brand, topologi FTTH ODP, Payment Gateway QRIS/VA hingga pembukuan keuangan dalam satu infrastruktur terisolasi.</p>
          <div class="hero-cta">
            <button type="button" class="btn btn-primary js-open-register-modal" style="padding:10px 20px;font-size:13px;">Ajukan Akun Trial Gratis →</button>
            <a class="btn btn-ghost" href="#harga" style="padding:10px 18px;font-size:13px;">Lihat 6 Pilihan Paket</a>
          </div>
        </div>
        <div class="hero-visual">
          <div class="hero-visual-stage">
            <img src="assets/img/exradius-hero-team.jpg?v=12.44" alt="EXRadius — Intelligence Behind Your Network" loading="eager">
          </div>
        </div>
      </div>
      <div class="hero-trust">
        <div class="trust-pill">
          <span class="trust-ico" aria-hidden="true"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/><path d="M3 12c0 1.66 4 3 9 3s9-1.34 9-3"/></svg></span>
          <div><b>Isolasi DB-per-Tenant</b><span>Database terpisah &amp; aman tiap penyewa</span></div>
        </div>
        <div class="trust-pill">
          <span class="trust-ico" aria-hidden="true"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4.9 19.1C1 15.2 1 8.8 4.9 4.9"/><path d="M7.8 16.2c-2.3-2.3-2.3-6.1 0-8.5"/><circle cx="12" cy="12" r="2"/><path d="M16.2 7.8c2.3 2.3 2.3 6.1 0 8.5"/><path d="M19.1 4.9C23 8.8 23 15.1 19.1 19"/></svg></span>
          <div><b>Dedicated EXRadius</b><span>Support VPN Tunnel &amp; IP Public MikroTik</span></div>
        </div>
        <div class="trust-pill">
          <span class="trust-ico" aria-hidden="true"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg></span>
          <div><b>QRIS &amp; VA Otomatis</b><span>Pelanggan bayar langsung unisolir &lt;15 detik</span></div>
        </div>
        <div class="trust-pill">
          <span class="trust-ico" aria-hidden="true"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg></span>
          <div><b>Aktif Siap Pakai</b><span>Subdomain &amp; admin terverifikasi siap beroperasi</span></div>
        </div>
      </div>
    </div>
  </section>

  <main class="container main-flow">
    <!-- 6 FITUR UTAMA -->
    <section id="fitur">
      <div class="sec-head">
        <div class="sec-kicker">FITUR LENGKAP DI SEMUA PAKET</div>
        <h2>Satu Sistem Terintegrasi untuk Operasional ISP Modern</h2>
        <p>Tidak perlu rakit server RADIUS atau bikin skrip billing manual. Semua modul profesional langsung aktif sejak hari pertama.</p>
      </div>
      <div class="feat-grid">
        <article class="feat-card">
          <div class="feat-top">
            <div class="feat-icon" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="2" width="20" height="8" rx="2"/><rect x="2" y="14" width="20" height="8" rx="2"/><line x1="6" y1="6" x2="6.01" y2="6"/><line x1="6" y1="18" x2="6.01" y2="18"/></svg></div>
            <span class="feat-idx">01</span>
          </div>
          <h3>EXRadius &amp; Script MikroTik Pintar</h3>
          <p>Generator skrip otomatis untuk RouterOS v6/v7 (single ISP maupun multi-WAN 2+ ISP), CoA Disconnect, serta pantauan sesi online real-time.</p>
        </article>
        <article class="feat-card">
          <div class="feat-top">
            <div class="feat-icon" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg></div>
            <span class="feat-idx">02</span>
          </div>
          <h3>Billing PPPoE, Prorata &amp; Auto-Isolir</h3>
          <p>Siklus tagihan tanggal tetap/anniversary, diskon pelunasan, janji bayar, isolir otomatis saat telat bayar, dan unisolir instan setelah lunas.</p>
        </article>
        <article class="feat-card">
          <div class="feat-top">
            <div class="feat-icon" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><line x1="8.59" y1="13.51" x2="15.42" y2="17.49"/><line x1="15.41" y1="6.51" x2="8.59" y2="10.49"/></svg></div>
            <span class="feat-idx">03</span>
          </div>
          <h3>Remote OLT &amp; Peta Topologi FTTH</h3>
          <p>Kelola OLT EPON/GPON (Hioso, Hisfocus, VSOL, HSGQ, ZTE, C-Data) via VPN NAT, manajemen port ODP, serta Radar Tikor GPS interaktif.</p>
        </article>
        <article class="feat-card">
          <div class="feat-top">
            <div class="feat-icon" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z"/><path d="M13 5v2"/><path d="M13 17v2"/><path d="M13 11v2"/></svg></div>
            <span class="feat-idx">04</span>
          </div>
          <h3>Hotspot Voucher, POS &amp; Mitra Biller</h3>
          <p>Generate batch voucher massal, cetak thermal, portal pelanggan mandiri, aplikasi POS Mitra Reseller kasbon/konsinyasi &amp; loket biller.</p>
        </article>
        <article class="feat-card">
          <div class="feat-top">
            <div class="feat-icon" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/><line x1="6" y1="15" x2="10" y2="15"/></svg></div>
            <span class="feat-idx">05</span>
          </div>
          <h3>Payment Gateway &amp; Pembukuan Kas</h3>
          <p>Integrasi Tripay, Midtrans, Xendit &amp; Duitku (QRIS/VA/Alfamart), Buku Kas multi-rekening, laporan laba rugi serta pajak PPN, BHP &amp; USO.</p>
        </article>
        <article class="feat-card">
          <div class="feat-top">
            <div class="feat-icon" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg></div>
            <span class="feat-idx">06</span>
          </div>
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
          $isPopular = ($tierCode === 'PRO' || $idx === 1);
        ?>
          <div class="plan-card <?= $isPopular ? 'is-popular selected' : '' ?>"
               data-plan-id="<?= (int) $p['id'] ?>"
               data-price-monthly="<?= (int) round($pMo) ?>"
               data-price-yearly="<?= (int) round($pYr) ?>">
            <div>
              <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;">
                <span class="mono" style="font-size:11.5px;font-weight:700;color:<?= $isPopular ? '#fb923c' : 'var(--accent-dark)' ?>;letter-spacing:0.04em;"><?= $h($p['code']) ?></span>
                <?php if (!empty($p['badge_label'])): ?>
                  <span style="padding:2px 9px;border-radius:99px;background:<?= $isPopular ? 'rgba(249,115,22,0.22)' : 'rgba(249,115,22,0.10)' ?>;color:<?= $isPopular ? '#fdba74' : 'var(--accent-dark)' ?>;border:1px solid rgba(249,115,22,0.28);font-size:10.5px;font-weight:700;"><?= $isPopular ? '★ ' : '' ?><?= $h($p['badge_label']) ?></span>
                <?php endif; ?>
              </div>
              <h3 style="margin:8px 0 4px;font-size:19px;"><?= $h($p['name']) ?></h3>
              <div class="plan-sub" style="font-size:12.5px;color:var(--muted);min-height:19px;"><?= $h($displaySub) ?></div>
              <div class="price mono">
                <span class="js-plan-price">Rp <?= number_format($pMo, 0, ',', '.') ?></span>
                <span class="js-plan-unit" style="font-size:12px;color:var(--muted);font-weight:500;">/ bln</span>
              </div>
              <div class="js-plan-yr-save" style="display:none;font-size:11.5px;color:<?= $isPopular ? '#fdba74' : 'var(--accent-dark)' ?>;font-weight:700;margin-bottom:2px;">Hemat Rp <?= number_format($saveYr, 0, ',', '.') ?> per tahun dibanding bayar bulanan</div>
              <div style="font-size:12px;color:<?= $isPopular ? '#34d399' : 'var(--emerald)' ?>;font-weight:700;margin-bottom:12px;">Gratis Uji Coba <?= (int) $p['trial_days'] ?> Hari • Full Fitur Lengkap</div>
              <div class="plan-quota-box">
                <div style="font-size:10.5px;font-weight:800;letter-spacing:0.05em;color:<?= $isPopular ? '#fb923c' : 'var(--accent-dark)' ?>;text-transform:uppercase;margin-bottom:8px;">KAPASITAS UTAMA:</div>
                <div style="display:flex;flex-direction:column;gap:6px;font-size:13px;color:#334155;">
                  <div><span style="color:#f97316;font-weight:900;margin-right:6px;">✓</span> <?= (int) ($p['max_routers'] ?? 0) === 0 ? '&gt; 30 Router MikroTik' : ((int) $p['max_routers'] . ' Router MikroTik') ?></div>
                  <div><span style="color:#f97316;font-weight:900;margin-right:6px;">✓</span> <?= (int) ($p['max_pppoe'] ?? 0) === 0 ? '&gt; 5.000 PPPoE/DHCP' : (number_format((int) $p['max_pppoe'], 0, ',', '.') . ' PPPoE/DHCP') ?></div>
                  <div><span style="color:#f97316;font-weight:900;margin-right:6px;">✓</span> <?= (int) ($p['max_vouchers'] ?? 0) === 0 ? '&gt; 100.000 Voucher' : (number_format((int) $p['max_vouchers'], 0, ',', '.') . ' Voucher') ?></div>
                  <div class="plan-quota-online" style="font-weight:800;color:#11141c;"><span style="color:#f97316;font-weight:900;margin-right:6px;">✓</span> <?= (int) ($p['max_online_users'] ?? 0) === 0 ? '&gt; 6.000 User Online' : (number_format((int) $p['max_online_users'], 0, ',', '.') . ' User Online') ?></div>
                </div>
              </div>
              <ul style="padding-left:18px;margin:0 0 16px;font-size:12.5px;color:#475569;line-height:1.6;">
                <?php foreach (($p['features'] ?? []) as $feat): ?>
                  <li><?= $h($feat) ?></li>
                <?php endforeach; ?>
              </ul>
            </div>
            <button type="button" class="btn <?= $isPopular ? 'btn-primary' : 'btn-carbon' ?> select-plan-btn" data-plan-id="<?= (int) $p['id'] ?>">Pilih Paket <?= $h($p['name']) ?></button>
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
          <div class="step-num">01</div>
          <h3 style="margin:0 0 6px;font-size:15px;">Isi Formulir Pendaftaran</h3>
          <p style="margin:0;font-size:13px;color:var(--muted);">Pilih paket sesuai kapasitas jaringan ISP Anda dan kirimkan data kontak serta rencana subdomain.</p>
        </div>
        <div class="step-card">
          <div class="step-num">02</div>
          <h3 style="margin:0 0 6px;font-size:15px;">Verifikasi &amp; Aktivasi Cepat</h3>
          <p style="margin:0;font-size:13px;color:var(--muted);">Tim kami memverifikasi pendaftaran dan langsung mengaktifkan workspace terisolasi beserta akun login untuk Anda.</p>
        </div>
        <div class="step-card">
          <div class="step-num">03</div>
          <h3 style="margin:0 0 6px;font-size:15px;">Tempel Script ke MikroTik</h3>
          <p style="margin:0;font-size:13px;color:var(--muted);">Salin skrip EXRadius v6/v7 ke terminal MikroTik Anda, hubungkan OLT/pelanggan, dan tagihan berjalan otomatis.</p>
        </div>
      </div>
    </section>

    <!-- CTA PENDAFTARAN (KLIK TOMBOL -> MUNCUL MODAL FORM) -->
    <section class="cta-banner" id="daftar">
      <div class="cta-banner-row">
        <div style="max-width:580px;">
          <span class="pill" style="margin-bottom:10px;"><span class="live-dot"></span> ONBOARDING CEPAT • ISOLASI DEDICATED</span>
          <h2 style="margin:0 0 6px;font-size:clamp(20px,2.4vw,26px);color:#fff;">Siap Mengelola Operasional ISP Lebih Modern?</h2>
          <p style="margin:0;font-size:13.5px;color:#cbd5e1;line-height:1.6;">Klik tombol di samping untuk mengisi formulir pendaftaran akun EXRadius Cloud, atau pantau status pendaftaran yang sudah dikirim.</p>
        </div>
        <div class="cta-banner-actions">
          <button type="button" class="btn btn-primary js-open-register-modal" id="btnOpenRegisterModal" style="padding:12px 22px;font-size:14px;">🚀 Daftar Sekarang</button>
          <button type="button" class="btn btn-ghost" id="btnToggleLookupBox" style="padding:12px 18px;font-size:13.5px;">🔍 Cek Status</button>
        </div>
      </div>

      <div id="daftarPendingMount"></div>

      <!-- CEK STATUS PENDAFTARAN -->
      <div class="lookup-bar" id="regLookupBar" style="display:none;">
        <div style="font-weight:800;font-size:13px;color:var(--text);margin-bottom:4px;">🔍 Cek Status Pendaftaran Anda</div>
        <div style="font-size:12px;color:var(--muted);margin-bottom:10px;">Masukkan <b>Kode Pendaftaran</b> &amp; <b>Nomor WhatsApp</b> untuk memantau status aktivasi aplikasi ISP Anda.</div>
        <form id="regLookupForm" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;">
          <div style="flex:1;min-width:165px;">
            <label for="lookupRegCode">Kode Pendaftaran *</label>
            <input id="lookupRegCode" class="mono" name="reg_code" required placeholder="REG-270102-A1B2">
          </div>
          <div style="flex:1;min-width:165px;">
            <label for="lookupPhone">Nomor WhatsApp *</label>
            <input id="lookupPhone" class="mono" name="phone" required placeholder="081234567890">
          </div>
          <div>
            <button type="submit" id="btnLookupReg" class="btn btn-carbon" style="height:40px;white-space:nowrap;">Cek Status →</button>
          </div>
        </form>
        <div id="lookupResult" style="margin-top:10px;"></div>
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

  <!-- MODAL FORM PENDAFTARAN PUBLIK (EXECUTIVE SPLIT LAYOUT) -->
  <div class="ws-modal-backdrop" id="registerModal" role="dialog" aria-modal="true" aria-labelledby="regModalTitle">
    <div class="reg-modal">
      <aside class="reg-side">
        <div class="reg-side-inner">
          <span class="form-badge"><span class="live-dot"></span> Isolasi Dedicated</span>
          <div style="margin-top:14px;font-family:'Plus Jakarta Sans',sans-serif;font-size:19px;font-weight:800;line-height:1.25;letter-spacing:-0.02em;">
            Onboarding <span style="color:#fb923c;">EXRadius Cloud</span>
          </div>
          <p style="margin:6px 0 0;font-size:12px;color:#94a3b8;line-height:1.5;">
            Ringkasan paket dan alamat aplikasi ISP Anda diaktifkan segera setelah verifikasi tim.
          </p>

          <div class="reg-sum-card">
            <div style="font-size:10px;font-weight:800;letter-spacing:0.06em;text-transform:uppercase;color:#fdba74;">PAKET PILIHAN</div>
            <div id="modalSumName" style="font-size:17px;font-weight:800;color:#fff;margin-top:2px;">Pro</div>
            <div id="modalSumPrice" class="mono" style="font-size:15px;font-weight:800;color:#fb923c;margin-top:3px;">Rp 300.000 / bln</div>
            <div style="margin-top:10px;padding-top:9px;border-top:1px solid rgba(255,255,255,0.10);">
              <div style="font-size:10px;color:#94a3b8;margin-bottom:3px;">Alamat Akses:</div>
              <div id="modalSumSlug" class="mono" style="font-size:11px;color:#f8fafc;word-break:break-all;">https://sirnajaya.ex-radius.com</div>
            </div>
          </div>
        </div>

        <div class="reg-side-inner" style="display:flex;flex-direction:column;gap:8px;font-size:11.5px;color:#cbd5e1;">
          <div style="display:flex;align-items:center;gap:7px;"><span style="color:#fb923c;font-weight:900;">✓</span> Database &amp; RADIUS terisolasi penuh</div>
          <div style="display:flex;align-items:center;gap:7px;"><span style="color:#fb923c;font-weight:900;">✓</span> Full fitur lengkap di masa uji coba</div>
          <div style="display:flex;align-items:center;gap:7px;"><span style="color:#fb923c;font-weight:900;">✓</span> Akun login dikirim via WhatsApp</div>
        </div>
      </aside>

      <div class="reg-main">
        <div class="form-head">
          <div>
            <h2 id="regModalTitle" style="margin:0 0 3px;font-size:18px;font-weight:800;letter-spacing:-0.02em;">Daftar &amp; Ajukan Akun ISP</h2>
            <p style="margin:0;font-size:12px;color:var(--muted);">Lengkapi data perusahaan/jaringan Anda untuk proses verifikasi &amp; aktivasi.</p>
          </div>
          <button type="button" class="modal-x-btn" id="btnCloseRegModal" aria-label="Tutup">✕</button>
        </div>

        <form id="saasLeadForm">
          <div class="reg-grid">
            <div>
              <label for="leadPlanSelect">Pilih Paket Sewa *</label>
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
              <div id="leadSlugPreview" class="mono" style="font-size:10.5px;color:var(--accent-dark);margin-top:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                <?= $effectiveDomain !== '' ? "{$proto}://[subdomain]." . $h($effectiveDomain) : './?tenant=[subdomain]' ?>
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
              <label for="leadNotesInput">Catatan Tambahan (Opsional)</label>
              <input id="leadNotesInput" name="notes" placeholder="Contoh: ±250 pelanggan PPPoE, integrasi OLT ZTE &amp; 2 router MikroTik">
            </div>
          </div>
          <div style="margin-top:16px;display:flex;gap:10px;justify-content:flex-end;align-items:center;">
            <button type="button" class="btn btn-outline-dark" id="btnCancelRegModal">Batal</button>
            <button type="submit" id="btnLeadSubmit" class="btn btn-primary" style="flex:1;padding:10.5px 18px;font-size:13.5px;">Kirim Pendaftaran Sekarang →</button>
          </div>
        </form>
        <div id="leadResult"></div>
      </div>
    </div>
  </div>

  <!-- MODAL CARI WORKSPACE PENYEWA -->
  <div class="ws-modal-backdrop" id="wsFinderModal" role="dialog" aria-modal="true" aria-labelledby="wsModalTitle">
    <div class="ws-modal">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
        <h3 id="wsModalTitle" style="margin:0;font-size:17px;">🔑 Masuk ke Workspace ISP Anda</h3>
        <button type="button" class="modal-x-btn" id="btnCloseWsModal" aria-label="Tutup">✕</button>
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

    // Billing cycle toggle syncs pricing cards & public registration form
    const leadPlanSel = document.getElementById('leadPlanSelect');
    const leadCycleSel = document.getElementById('leadCycleSelect');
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
      updateSelectOptionsText(leadPlanSel);
      updateModalSummary();
    };
    document.querySelectorAll('.cycle-btn').forEach(btn => {
      btn.addEventListener('click', () => syncCycleUI(btn.getAttribute('data-cycle')));
    });
    leadCycleSel?.addEventListener('change', () => syncCycleUI(leadCycleSel.value));

    function updateModalSummary() {
      const opt = leadPlanSel?.selectedOptions?.[0];
      const mName = document.getElementById('modalSumName');
      const mPrice = document.getElementById('modalSumPrice');
      const mSlug = document.getElementById('modalSumSlug');
      if (opt && mName && mPrice) {
        mName.textContent = opt.textContent.split('(')[0].trim();
        const mo = Number(opt.getAttribute('data-mo') || 0);
        const yr = Number(opt.getAttribute('data-yr') || 0);
        mPrice.textContent = activeCycle === 'yearly' ? `${fmtIdr(yr)} / thn` : `${fmtIdr(mo)} / bln`;
      }
      if (mSlug) {
        const clean = (document.getElementById('leadSlugInput')?.value || '').toLowerCase().replace(/[^a-z0-9_-]/g, '') || 'sirnajaya';
        mSlug.textContent = rootDomain ? `${domProto}://${clean}.${rootDomain}` : `./?tenant=${clean}`;
      }
    }

    // Registration Modal & Lookup Toggle
    const regModal = document.getElementById('registerModal');
    const openRegisterModal = (planId = null) => {
      if (planId && leadPlanSel) {
        leadPlanSel.value = String(planId);
        syncSelectedCard(planId);
      }
      updateModalSummary();
      if (regModal) regModal.style.display = 'flex';
      setTimeout(() => document.getElementById('leadCompInput')?.focus(), 70);
    };
    const closeRegisterModal = () => {
      if (regModal) regModal.style.display = 'none';
    };
    document.querySelectorAll('.js-open-register-modal').forEach(b => {
      b.addEventListener('click', () => openRegisterModal());
    });
    document.getElementById('navRegisterLink')?.addEventListener('click', (e) => {
      e.preventDefault();
      openRegisterModal();
    });
    document.getElementById('btnCloseRegModal')?.addEventListener('click', closeRegisterModal);
    document.getElementById('btnCancelRegModal')?.addEventListener('click', closeRegisterModal);
    regModal?.addEventListener('click', (e) => { if (e.target === regModal) closeRegisterModal(); });
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') {
        if (regModal && regModal.style.display === 'flex') closeRegisterModal();
        if (wsModal && wsModal.style.display === 'flex') closeWsModal();
      }
    });
    document.getElementById('btnToggleLookupBox')?.addEventListener('click', () => {
      const bar = document.getElementById('regLookupBar');
      if (!bar) return;
      const show = bar.style.display === 'none' || !bar.style.display;
      bar.style.display = show ? 'block' : 'none';
      if (show) setTimeout(() => document.getElementById('lookupRegCode')?.focus(), 60);
    });

    const syncSelectedCard = (pid) => {
      document.querySelectorAll('.plan-card').forEach(c => c.classList.toggle('selected', String(c.getAttribute('data-plan-id')) === String(pid)));
    };
    document.querySelectorAll('.plan-card').forEach(card => {
      card.addEventListener('click', (ev) => {
        const pid = card.getAttribute('data-plan-id');
        if (leadPlanSel && pid) leadPlanSel.value = pid;
        syncSelectedCard(pid);
        if (ev.target && ev.target.closest('.select-plan-btn')) {
          openRegisterModal(pid);
        }
      });
    });
    leadPlanSel?.addEventListener('change', () => { syncSelectedCard(leadPlanSel.value); updateModalSummary(); });

    // Slug live preview
    const leadCompInp = document.getElementById('leadCompInput');
    const leadSlugInp = document.getElementById('leadSlugInput');
    const leadSlugPrev = document.getElementById('leadSlugPreview');
    let leadSlugTouched = false;
    const updateLeadSlugPreview = () => {
      const clean = (leadSlugInp?.value || '').toLowerCase().replace(/[^a-z0-9_-]/g, '') || 'sirnajaya';
      if (leadSlugPrev) {
        leadSlugPrev.textContent = rootDomain
          ? `${domProto}://${clean}.${rootDomain}`
          : `./?tenant=${clean}`;
      }
      updateModalSummary();
    };
    leadSlugInp?.addEventListener('input', () => { leadSlugTouched = true; updateLeadSlugPreview(); });
    leadCompInp?.addEventListener('input', () => {
      if (leadSlugTouched || !leadSlugInp) return;
      leadSlugInp.value = leadCompInp.value.toLowerCase().replace(/^pt\s+|^cv\s+/i, '').replace(/[^a-z0-9]+/g, '').slice(0, 20);
      updateLeadSlugPreview();
    });
    updateLeadSlugPreview();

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

    // Public Registration Status & Polling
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

    const apiStatusCheck = async (params) => {
      const qs = new URLSearchParams(params);
      const res = await fetch(`api.php?action=saas_registration_status&${qs.toString()}`, {
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
      });
      const json = await res.json().catch(() => ({ success: false, message: 'Respons server tidak valid.' }));
      if (!res.ok || !json.success) throw new Error(json.message || 'Gagal memeriksa status pendaftaran.');
      return json.data;
    };

    const renderPendingStatusCard = (targetEl, d, phoneSnapshot = '', withPoll = true) => {
      if (!targetEl) return;
      if (d.status === 'completed') {
        stopStatusPoll();
        clearPendingLocal();
        const wUrl = d.subdomain_url || d.preview_url || ('./?tenant=' + encodeURIComponent(d.slug || d.desired_slug || ''));
        targetEl.innerHTML = `
          <div class="ok-box">
            <div style="font-weight:800;font-size:15px;color:var(--emerald);margin-bottom:4px;">✅ Akun Billing ISP ${escHtml(d.company_name)} Sudah Aktif!</div>
            <div style="font-size:12.5px;color:#334155;margin-bottom:10px;">Pendaftaran <code class="mono">${escHtml(d.reg_code)}</code> telah diaktifkan. Klik tombol di bawah untuk membuka halaman login aplikasi ISP Anda.</div>
            <a class="btn btn-primary btn-sm" href="${escHtml(wUrl)}">🚀 Buka Aplikasi (${escHtml(d.slug || d.desired_slug)}) →</a>
          </div>`;
        return;
      }
      if (d.status === 'rejected') {
        stopStatusPoll();
        targetEl.innerHTML = `
          <div style="margin-top:14px;padding:14px;border-radius:12px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:13px;">
            <div style="font-weight:800;margin-bottom:4px;">✕ Pendaftaran ${escHtml(d.reg_code)} Belum Disetujui</div>
            <div>Keterangan: ${escHtml(d.reject_reason || 'Silakan hubungi tim kami via WhatsApp untuk konfirmasi data.')}</div>
          </div>`;
        return;
      }

      const waText = encodeURIComponent(`Halo Tim EXRadius, saya baru saja mendaftar layanan EXRadius Cloud:\nKode: ${d.reg_code}\nISP: ${d.company_name}\nSubdomain: ${d.desired_slug}\nMohon bantuannya untuk verifikasi & aktivasi akun. Terima kasih.`);
      const waBtn = adminWaBase
        ? `<a class="btn btn-emerald btn-sm" href="${adminWaBase}?text=${waText}" target="_blank" rel="noopener">💬 Konfirmasi ke WhatsApp Sales</a>`
        : '';
      const isAppr = d.status === 'approved';
      targetEl.innerHTML = `
        <div class="pending-box">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
            <span style="font-weight:800;font-size:14px;color:#9a3412;">${isAppr ? '⚡ Sedang Menyiapkan Akun Anda' : '✅ Pendaftaran Diterima • Dalam Antrean Verifikasi'}</span>
            <code class="mono" style="padding:3px 9px;border-radius:99px;background:#fff;border:1px solid #fdba74;font-weight:800;color:#c2410c;">${escHtml(d.reg_code)}</code>
          </div>
          <div style="font-size:12.5px;color:#431407;margin-bottom:8px;">
            ISP: <b>${escHtml(d.company_name)}</b> • Subdomain: <code class="mono">${escHtml(d.desired_slug)}</code> • Paket: <b>${escHtml(d.plan_name || '-')}</b> (${d.billing_cycle === 'yearly' ? 'Tahunan' : 'Bulanan'})
          </div>
          <div style="font-size:12px;color:#7c2d12;margin-bottom:12px;">
            Tim kami akan segera memproses dan mengirimkan link login serta akun admin ke nomor WhatsApp Anda.
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="button" class="btn btn-primary btn-sm js-refresh-reg">🔄 Cek Status Sekarang</button>
            <button type="button" class="btn btn-outline-dark btn-sm btnCopyRegCode">📋 Salin Kode</button>
            ${waBtn}
            <button type="button" class="btn btn-outline-dark btn-sm js-reset-reg">Daftar Baru</button>
          </div>
        </div>
      `;
      targetEl.querySelector('.btnCopyRegCode')?.addEventListener('click', async (ev) => {
        try { await navigator.clipboard.writeText(d.reg_code || ''); ev.target.textContent = '✓ Tersalin'; } catch (_) {}
      });
      targetEl.querySelector('.js-reset-reg')?.addEventListener('click', () => {
        stopStatusPoll();
        clearPendingLocal();
        const lr = document.getElementById('leadResult');
        const dm = document.getElementById('daftarPendingMount');
        if (lr) lr.innerHTML = '';
        if (dm) dm.innerHTML = '';
        targetEl.innerHTML = '';
      });
      const triggerCheck = async () => {
        if (!d.reg_code || !phoneSnapshot) return;
        try {
          const stRes = await apiStatusCheck({ reg_code: d.reg_code, phone: phoneSnapshot });
          if (stRes?.status && stRes.status !== d.status) {
            renderPendingStatusCard(targetEl, stRes, phoneSnapshot, withPoll);
            if (targetEl.id === 'leadResult') {
              renderPendingStatusCard(document.getElementById('daftarPendingMount'), stRes, phoneSnapshot, false);
            }
          }
        } catch (_) {}
      };
      targetEl.querySelector('.js-refresh-reg')?.addEventListener('click', triggerCheck);
      if (withPoll) {
        stopStatusPoll();
        _pollTimer = setInterval(triggerCheck, 10000);
      }
    };

    // Public Lead Form Submit
    document.getElementById('saasLeadForm')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const btn = document.getElementById('btnLeadSubmit');
      const box = document.getElementById('leadResult');
      const payload = Object.fromEntries(new FormData(e.target).entries());
      btn.disabled = true;
      btn.textContent = 'Mengirim pendaftaran...';
      try {
        const res = await fetch('api.php?action=saas_registration_submit', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
          body: JSON.stringify(payload),
        });
        const json = await res.json().catch(() => ({ success: false, message: 'Respons server tidak valid.' }));
        if (!res.ok || !json.success) throw new Error(json.message || 'Gagal mengirim pendaftaran.');
        const d = json.data;
        savePendingLocal({ reg_code: d.reg_code, phone: payload.phone });
        const lkCode = document.getElementById('lookupRegCode');
        const lkPhone = document.getElementById('lookupPhone');
        if (lkCode) lkCode.value = d.reg_code || '';
        if (lkPhone) lkPhone.value = payload.phone || '';
        renderPendingStatusCard(box, d, payload.phone || '', true);
        renderPendingStatusCard(document.getElementById('daftarPendingMount'), d, payload.phone || '', false);
        e.target.reset();
        leadSlugTouched = false;
        syncCycleUI(activeCycle);
        syncSelectedCard(leadPlanSel?.value);
        updateLeadSlugPreview();
      } catch (err) {
        box.innerHTML = `<div style="margin-top:14px;padding:12px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;font-size:13px;">✕ ${escHtml(err?.message || 'Gagal mengirim pendaftaran.')}</div>`;
      } finally {
        btn.disabled = false;
        btn.textContent = 'Kirim Pendaftaran Sekarang →';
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
        renderPendingStatusCard(box, d, fd.phone || '');
      } catch (err) {
        box.innerHTML = `<div style="padding:10px 12px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;font-size:12.5px;">✕ ${escHtml(err?.message || 'Pendaftaran tidak ditemukan.')}</div>`;
      } finally {
        btn.disabled = false;
        btn.textContent = 'Cek Status →';
      }
    });

    // Restore pending status automatically on reload if saved
    (async () => {
      const saved = loadPendingLocal();
      if (saved && saved.reg_code && saved.phone) {
        const lkCode = document.getElementById('lookupRegCode');
        const lkPhone = document.getElementById('lookupPhone');
        if (lkCode) lkCode.value = saved.reg_code;
        if (lkPhone) lkPhone.value = saved.phone;
        try {
          const d = await apiStatusCheck({ reg_code: saved.reg_code, phone: saved.phone });
          if (d.status === 'pending' || d.status === 'approved') {
            renderPendingStatusCard(document.getElementById('daftarPendingMount'), d, saved.phone);
          } else if (d.status === 'completed') {
            clearPendingLocal();
          }
        } catch (_) {}
      }
    })();
  </script>
</body>
</html>
