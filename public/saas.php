<?php
/**
 * VizBill SaaS — Commercial ISP Billing Rental & Instant Tenant Provisioning Portal
 */
require_once file_exists(__DIR__ . '/app/Core/Bootstrap.php')
    ? __DIR__ . '/app/Core/Bootstrap.php'
    : __DIR__ . '/../app/Core/Bootstrap.php';
$saas = new \App\Services\SaasService();
$plans = $saas->listPlans(true);
$domCfg = $saas->getDomainConfig(false);
$rootDomain = (string) ($domCfg['root_domain'] ?? '');
$rawHost = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
$hostWithoutWww = preg_replace('/^www\./', '', $rawHost);
$isPublicHost = $hostWithoutWww !== '' && $hostWithoutWww !== 'localhost' && !filter_var($hostWithoutWww, FILTER_VALIDATE_IP);
$effectiveDomain = $rootDomain !== '' ? $rootDomain : ($isPublicHost ? $hostWithoutWww : '');
$proto = ($domCfg['protocol'] ?? '') !== '' ? (($domCfg['protocol'] === 'http') ? 'http' : 'https') : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http');
$tierSubtitles = [
    'STARTER' => 'Untuk RT-RW Net Pemula & Skala Awal',
    'PRO' => 'Pilihan Terbaik ISP Berkembang',
    'BUSINESS' => 'Untuk Jaringan Multi-POP Menengah',
    'SCALE' => 'Kapasitas Besar ISP Regional',
    'ISP_30' => 'Performa Maksimal Infrastruktur Besar',
    'ENTERPRISE' => 'Skala Tanpa Batas & Dedicated Support',
];
$h = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Sewa Aplikasi Billing ISP &amp; EXRadius — Daftar Instan</title>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
  <style>
    :root { --bg:#0b1120; --card:#ffffff; --text:#0f172a; --muted:#64748b; --border:#e2e8f0; --accent:#4f46e5; --emerald:#059669; }
    * { box-sizing:border-box; }
    body { margin:0; font-family:'Inter',system-ui,sans-serif; background:#f3f6fb; color:var(--text); line-height:1.5; }
    .mono { font-family:'JetBrains Mono',monospace; }
    .nav { background:#0b1120; border-bottom:1px solid rgba(56,189,248,0.2); padding:14px 28px; display:flex; align-items:center; justify-content:space-between; color:#fff; }
    .hero-wrap { background:linear-gradient(135deg, #0b1120 0%, #172554 55%, #1e1b4b 100%); color:#f8fafc; padding:44px 20px 64px; text-align:center; border-bottom:1px solid rgba(56,189,248,0.2); }
    .wrap { max-width:1160px; margin:-36px auto 0; padding:0 20px 64px; }
    .hero { max-width:780px; margin:0 auto; }
    .pill { display:inline-block; padding:5px 14px; border-radius:99px; background:rgba(16,185,129,0.16); color:#6ee7b7; border:1px solid rgba(16,185,129,0.35); font-size:12px; font-weight:700; margin-bottom:12px; }
    h1 { margin:0 0 10px; font-size:34px; font-weight:800; letter-spacing:-0.025em; }
    .plans { display:grid; grid-template-columns:repeat(auto-fit,minmax(310px,1fr)); gap:18px; margin-bottom:36px; }
    .plan-card { position:relative; overflow:hidden; background:var(--card); border:1.5px solid var(--border); border-radius:18px; padding:22px; display:flex; flex-direction:column; justify-content:space-between; transition:transform .16s, border-color .16s, box-shadow .16s; cursor:pointer; box-shadow:0 6px 22px rgba(15,23,42,0.05); }
    .plan-card::before { content:''; position:absolute; left:0; right:0; top:0; height:4px; background:linear-gradient(90deg, #38bdf8, #6366f1); }
    .plan-card:hover { transform:translateY(-3px); box-shadow:0 16px 34px rgba(15,23,42,0.10); }
    .plan-card.selected { border-color:var(--accent); box-shadow:0 16px 36px rgba(79,70,229,0.18); transform:translateY(-3px); }
    .price { font-size:26px; font-weight:800; color:var(--accent); margin:10px 0 4px; }
    .btn { border:none; border-radius:10px; padding:10px 16px; font-weight:700; font-size:13.5px; cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; justify-content:center; gap:6px; }
    .btn-primary { background:linear-gradient(135deg,#4f46e5,#2563eb); color:#fff; }
    .btn-ghost { background:rgba(255,255,255,0.08); border:1px solid rgba(255,255,255,0.22); color:#fff; }
    .btn-outline-dark { background:#fff; border:1px solid var(--border); color:#0f172a; }
    .btn-outline-dark:hover { background:#f8fafc; border-color:#cbd5e1; }
    .form-card { background:var(--card); border:1px solid var(--border); border-radius:18px; padding:26px; max-width:760px; margin:0 auto; box-shadow:0 14px 30px rgba(15,23,42,0.06); }
    .grid-2 { display:grid; grid-template-columns:repeat(auto-fit,minmax(240px,1fr)); gap:14px; }
    label { display:block; font-size:12px; font-weight:700; margin-bottom:5px; color:#334155; }
    input, select { width:100%; padding:10px 12px; border-radius:10px; border:1px solid var(--border); font-size:13.5px; font-family:inherit; }
    .ok-box { padding:18px; border-radius:14px; background:rgba(5,150,105,0.08); border:1.5px solid rgba(5,150,105,0.35); margin-top:16px; }
  </style>
</head>
<body>
  <header class="nav">
    <div style="font-weight:800;font-size:17px;">💼 EXRadius <span style="color:#38bdf8;">SaaS Cloud</span></div>
    <div style="display:flex;gap:10px;">
      <a class="btn btn-ghost" href="./?tenant=default">Panel Owner / Login</a>
    </div>
  </header>

  <div class="hero-wrap">
    <section class="hero">
      <span class="pill">✦ FULL FITUR LENGKAP SAMA DI SEMUA PAKET — PEMBEDA HANYA KAPASITAS SKALA</span>
      <h1>Sewa Aplikasi Billing ISP dengan Database &amp; EXRadius Terisolasi</h1>
      <p style="color:#cbd5e1;margin:0;font-size:15px;">Semua paket mendapatkan 100% fitur lengkap yang sama (FTTH, EXRadius VPN/IP Public, Remote OLT, POS Voucher, QRIS/VA &amp; Buku Kas Global). Yang membedakan hanya kapasitas <b>Router MikroTik</b>, <b>PPPoE/DHCP</b>, <b>Voucher</b>, dan <b>User Online</b>.</p>
    </section>
  </div>

  <main class="wrap">

    <section class="plans" id="plansGrid">
      <?php foreach ($plans as $idx => $p): ?>
        <div class="plan-card <?= $idx === 1 ? 'selected' : '' ?>" data-plan-id="<?= (int) $p['id'] ?>">
          <div>
            <div style="display:flex;justify-content:space-between;align-items:center;">
              <span class="mono" style="font-size:12px;font-weight:700;color:var(--accent);"><?= $h($p['code']) ?></span>
              <?php if (!empty($p['badge_label'])): ?>
                <span style="padding:2px 8px;border-radius:99px;background:rgba(79,70,229,0.12);color:var(--accent);font-size:11px;font-weight:700;"><?= $h($p['badge_label']) ?></span>
              <?php endif; ?>
            </div>
            <h3 style="margin:6px 0 4px;font-size:19px;"><?= $h($p['name']) ?></h3>
            <?php
              $rawTag = trim((string) ($p['tagline'] ?? ''));
              $tierCode = strtoupper((string) ($p['code'] ?? ''));
              $displaySub = ($rawTag === '' || str_contains($rawTag, '•'))
                  ? ($tierSubtitles[$tierCode] ?? 'Full Fitur Billing ISP & EXRadius Terisolasi')
                  : $rawTag;
            ?>
            <div style="font-size:12.5px;color:var(--muted);min-height:19px;"><?= $h($displaySub) ?></div>
            <div class="price mono">Rp <?= number_format((float) $p['price_monthly'], 0, ',', '.') ?> <span style="font-size:12px;color:var(--muted);font-weight:500;">/ bln</span></div>
            <div style="font-size:12px;color:var(--emerald);font-weight:700;margin-bottom:10px;">Gratis Uji Coba <?= (int) $p['trial_days'] ?> Hari • Full Fitur Lengkap</div>
            <div style="padding:12px 14px;border-radius:10px;background:#f8fafc;border:1px solid var(--border);margin-bottom:12px;">
              <div style="font-size:11px;font-weight:800;letter-spacing:0.04em;color:var(--accent);text-transform:uppercase;margin-bottom:8px;">FITUR UTAMA:</div>
              <div style="display:flex;flex-direction:column;gap:6px;font-size:13px;color:#334155;">
                <div><span style="color:#4f46e5;font-weight:900;margin-right:6px;">✓</span> <?= (int) ($p['max_routers'] ?? 0) === 0 ? '&gt; 30 Router MikroTik' : ((int) $p['max_routers'] . ' Router MikroTik') ?></div>
                <div><span style="color:#4f46e5;font-weight:900;margin-right:6px;">✓</span> <?= (int) ($p['max_pppoe'] ?? 0) === 0 ? '&gt; 5.000 PPPoE/DHCP' : (number_format((int) $p['max_pppoe'], 0, ',', '.') . ' PPPoE/DHCP') ?></div>
                <div><span style="color:#4f46e5;font-weight:900;margin-right:6px;">✓</span> <?= (int) ($p['max_vouchers'] ?? 0) === 0 ? '&gt; 100.000 Voucher' : (number_format((int) $p['max_vouchers'], 0, ',', '.') . ' Voucher') ?></div>
                <div style="font-weight:800;color:#0f172a;"><span style="color:#4f46e5;font-weight:900;margin-right:6px;">✓</span> <?= (int) ($p['max_online_users'] ?? 0) === 0 ? '&gt; 6.000 User Online' : (number_format((int) $p['max_online_users'], 0, ',', '.') . ' User Online') ?></div>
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
    </section>

    <section class="form-card">
      <h2 style="margin:0 0 4px;font-size:20px;">🚀 Daftar &amp; Aktifkan Workspace ISP Instan</h2>
      <p style="margin:0 0 16px;font-size:13px;color:var(--muted);">Sistem otomatis menyiapkan database terisolasi &amp; akun administrator untuk ISP Anda.</p>

      <form id="saasSignupForm">
        <div class="grid-2">
          <div>
            <label>Pilih Paket Sewa *</label>
            <select id="planSelect" name="plan_id" required>
              <?php foreach ($plans as $idx => $p): ?>
                <option value="<?= (int) $p['id'] ?>" <?= $idx === 1 ? 'selected' : '' ?>><?= $h($p['name']) ?> (Rp <?= number_format((float) $p['price_monthly'], 0, ',', '.') ?>/bln)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label>Nama ISP / RT-RW Net *</label>
            <input id="compInput" name="company_name" required placeholder="Contoh: PT Sirnajaya Net">
          </div>
          <div>
            <label>Subdomain / Slug Akses *</label>
            <input id="slugInput" class="mono" name="slug" required placeholder="sirnajaya" pattern="[a-zA-Z0-9_-]{3,32}">
            <div id="slugDomainPreview" class="mono" style="font-size:11.5px;color:var(--accent);margin-top:4px;">
              <?= $effectiveDomain !== '' ? "🌐 Alamat akses: {$proto}://[subdomain]." . $h($effectiveDomain) : '🔗 Mode uji lokal: ./?tenant=[subdomain] (Set Domain Utama di Panel Owner agar pakai *.domainanda.com)' ?>
            </div>
          </div>
          <div>
            <label>Nama Pemilik / PIC *</label>
            <input name="owner_name" required placeholder="Nama lengkap Anda">
          </div>
          <div>
            <label>Nomor WhatsApp *</label>
            <input class="mono" name="phone" required placeholder="081234567890">
          </div>
          <div>
            <label>Email</label>
            <input type="email" name="email" placeholder="admin@ispanda.id">
          </div>
          <div>
            <label>Username Admin Login *</label>
            <input class="mono" name="admin_username" required value="admin">
          </div>
          <div>
            <label>Password Admin (Min. 6 Karakter) *</label>
            <input class="mono" type="password" name="admin_password" required minlength="6" placeholder="******">
          </div>
        </div>
        <div style="margin-top:16px;">
          <button type="submit" id="btnSignup" class="btn btn-primary" style="width:100%;padding:12px;">⚡ Buat Database &amp; Mulai Trial Gratis</button>
        </div>
      </form>
      <div id="signupResult"></div>
    </section>
  </main>

  <script>
    const escHtml = (s) => String(s ?? '').replace(/[&<>"']/g, (m) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
    const planSel = document.getElementById('planSelect');
    const syncSelectedCard = (pid) => {
      document.querySelectorAll('.plan-card').forEach(c => c.classList.toggle('selected', String(c.getAttribute('data-plan-id')) === String(pid)));
    };
    document.querySelectorAll('.plan-card').forEach(card => {
      card.addEventListener('click', (ev) => {
        const pid = card.getAttribute('data-plan-id');
        if (planSel && pid) planSel.value = pid;
        syncSelectedCard(pid);
        if (ev.target && ev.target.closest('.select-plan-btn')) {
          document.getElementById('saasSignupForm')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
          setTimeout(() => document.getElementById('compInput')?.focus(), 250);
        }
      });
    });
    planSel?.addEventListener('change', () => syncSelectedCard(planSel.value));

    const rootDomain = <?= json_encode($effectiveDomain) ?>;
    const domProto = <?= json_encode($proto) ?>;
    const compInp = document.getElementById('compInput');
    const slugInp = document.getElementById('slugInput');
    const slugPrev = document.getElementById('slugDomainPreview');
    let slugTouched = false;
    const updateSlugPreview = () => {
      if (!slugPrev) return;
      const clean = (slugInp.value || '').toLowerCase().replace(/[^a-z0-9_-]/g, '') || 'sirnajaya';
      slugPrev.textContent = rootDomain
        ? `🌐 Alamat akses otomatis: ${domProto}://${clean}.${rootDomain} (atau ./?tenant=${clean})`
        : `🔗 Preview lokal: ./?tenant=${clean}`;
    };
    slugInp.addEventListener('input', () => { slugTouched = true; updateSlugPreview(); });
    compInp.addEventListener('input', () => {
      if (slugTouched) return;
      slugInp.value = compInp.value.toLowerCase().replace(/^pt\s+|^cv\s+/i, '').replace(/[^a-z0-9]+/g, '').slice(0, 20);
      updateSlugPreview();
    });
    updateSlugPreview();

    document.getElementById('saasSignupForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      const btn = document.getElementById('btnSignup');
      const box = document.getElementById('signupResult');
      btn.disabled = true;
      btn.textContent = 'Menyiapkan database & subdomain penyewa...';
      try {
        const res = await fetch('api.php?action=saas_public_register', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(Object.fromEntries(new FormData(e.target).entries())),
        });
        const json = await res.json();
        if (!res.ok || !json.success) throw new Error(json.message || 'Gagal mendaftar.');
        const d = json.data;
        const mainUrl = (d.fqdn && d.subdomain_url) ? d.subdomain_url : d.preview_url;
        const dnsNote = d.dns_status === 'provisioned'
          ? '✅ Record DNS subdomain otomatis dibuat via API penyedia domain.'
          : (d.dns_status === 'wildcard_ready'
            ? '⚡ Subdomain Wildcard (*.domain) langsung aktif otomatis.'
            : (d.dns_status === 'failed'
              ? `⚠ Auto-DNS gagal (${escHtml(d.dns_error || 'cek API')}), gunakan link preview di bawah.`
              : '🔗 Workspace siap digunakan — klik tombol di bawah untuk login.'));
        box.innerHTML = `
          <div class="ok-box">
            <div style="font-weight:800;font-size:16px;color:var(--emerald);margin-bottom:6px;">✅ Workspace ${escHtml(d.company_name)} Siap Digunakan!</div>
            <div style="font-size:13px;margin-bottom:6px;">
              Alamat Subdomain: <code class="mono">${escHtml(d.fqdn || (d.slug + ' (preview)'))}</code> • Database: <code class="mono">${escHtml(d.db_name)}</code> • Trial hingga: <b>${escHtml(d.expires_at)}</b>
            </div>
            <div style="font-size:12px;color:#334155;margin-bottom:12px;">${dnsNote}</div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;">
              <a class="btn btn-primary" href="${escHtml(mainUrl)}">🚀 Buka ${escHtml(d.fqdn ? d.fqdn : 'Workspace Penyewa')} →</a>
              ${d.fqdn && d.preview_url ? `<a class="btn btn-outline-dark" href="${escHtml(d.preview_url)}">Link Alternatif (?tenant=${escHtml(d.slug)})</a>` : ''}
            </div>
          </div>
        `;
        e.target.reset();
        slugTouched = false;
        syncSelectedCard(planSel?.value);
        updateSlugPreview();
      } catch (err) {
        box.innerHTML = `<div style="margin-top:14px;padding:12px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;font-size:13px;">✕ ${escHtml(err.message)}</div>`;
      } finally {
        btn.disabled = false;
        btn.textContent = '⚡ Buat Database & Mulai Trial Gratis';
      }
    });
  </script>
</body>
</html>
