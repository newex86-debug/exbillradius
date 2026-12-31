<?php
/**
 * VizBill — Portal Beli Voucher Hotspot Mandiri (/hotspot/beli)
 */
require_once file_exists(__DIR__ . '/app/Core/Bootstrap.php')
    ? __DIR__ . '/app/Core/Bootstrap.php'
    : __DIR__ . '/../app/Core/Bootstrap.php';
$db = \App\Core\Database::getInstance();
$brand = (new \App\Services\BrandingService($db))->getConfig();
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$ispName = (string) ($brand['isp_name'] ?? 'VizBill');
?>
<!DOCTYPE html>
<html lang="id" data-theme="light">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Beli Voucher WiFi — <?= $h($ispName) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= $h(strpos($_SERVER['REQUEST_URI'] ?? '', '/hotspot/beli') !== false ? '../assets/css/nexabill.css?v=10.30' : 'assets/css/nexabill.css?v=10.30') ?>">
  <style>
    .beli-wrap { max-width: 820px; margin: 28px auto; padding: 0 16px 48px; }
    .beli-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(235px, 1fr)); gap: 12px; }
    .beli-pkg { padding: 14px; border-radius: 14px; background: var(--bg-card); border: 1.5px solid var(--border); cursor: pointer; transition: 0.16s ease; }
    .beli-pkg:hover, .beli-pkg.active { border-color: var(--accent); box-shadow: 0 6px 22px rgba(56,189,248,0.16); transform: translateY(-1px); }
  </style>
</head>
<body>
  <div class="beli-wrap">
    <div class="card" style="margin-bottom:16px;padding:18px 20px;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
      <div>
        <div style="font-size:11px;font-weight:800;letter-spacing:0.08em;color:var(--accent);text-transform:uppercase;">📶 BELI VOUCHER MANDIRI (/hotspot/beli)</div>
        <h2 style="margin:4px 0 2px;"><?= $h($ispName) ?> Hotspot</h2>
        <div class="text-muted" style="font-size:12.5px;">Pilih paket WiFi di bawah, kode voucher langsung aktif dan siap dipakai login.</div>
      </div>
      <a class="btn btn-ghost btn-sm" href="portal.php">Portal Pelanggan</a>
    </div>

    <div id="beliContent" class="card" style="padding:18px;">
      <div class="text-muted">Memuat paket voucher...</div>
    </div>
  </div>

  <script>
    const API_BASE = <?= json_encode(strpos($_SERVER['REQUEST_URI'] ?? '', '/hotspot/beli') !== false ? '../api.php' : 'api.php') ?>;
    const fmtRp = (n) => 'Rp ' + Math.round(Number(n || 0)).toLocaleString('id-ID');
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    let selectedPkgId = 0;
    let profiles = [];

    async function loadCatalog() {
      const box = document.getElementById('beliContent');
      try {
        const res = await fetch(`${API_BASE}?action=hotspot_portal_catalog`);
        const json = await res.json();
        profiles = (json.data && json.data.profiles) || [];
        if (!profiles.length) {
          box.innerHTML = '<div style="text-align:center;padding:30px;color:var(--text-muted);">Belum ada profil voucher yang ditampilkan di portal beli mandiri.</div>';
          return;
        }
        selectedPkgId = profiles[0].id;
        renderCatalog();
      } catch (e) {
        box.innerHTML = `<div style="color:var(--rose);">Gagal memuat katalog: ${esc(e.message)}</div>`;
      }
    }

    function pickPkg(id) {
      selectedPkgId = Number(id);
      renderCatalog();
    }

    function renderCatalog() {
      const box = document.getElementById('beliContent');
      const sel = profiles.find(p => Number(p.id) === Number(selectedPkgId)) || profiles[0];
      box.innerHTML = `
        <div class="beli-grid" style="margin-bottom:16px;">
          ${profiles.map(p => `
            <div class="beli-pkg ${Number(p.id) === Number(sel.id) ? 'active' : ''}" onclick="pickPkg(${p.id})">
              <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:6px;">
                <b style="font-size:14.5px;">${esc(p.name)}</b>
                <span class="badge badge-info mono">${esc(p.session_duration || (p.validity_days + (p.validity_unit === 'hours' ? 'h' : 'd')))}</span>
              </div>
              <div class="mono" style="font-size:20px;font-weight:900;color:var(--emerald);margin-bottom:4px;">${fmtRp(p.price)}</div>
              <div class="text-muted" style="font-size:11.5px;">⚡ Rate: <b class="mono">${esc(p.mikrotik_rate_limit)}</b> • 👤 ${Number(p.shared_users || 1)} Perangkat</div>
              ${p.description ? `<div class="text-secondary" style="font-size:11px;margin-top:6px;">${esc(p.description)}</div>` : ''}
            </div>
          `).join('')}
        </div>
        <form id="beliForm" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;padding-top:12px;border-top:1px solid var(--border);">
          <div style="flex:1;min-width:220px;">
            <label class="form-label">Nomor WhatsApp (Opsional — untuk kirim salinan kode)</label>
            <input id="beliPhone" class="input mono" placeholder="0812xxxxxxxx">
          </div>
          <button type="submit" id="beliBtn" class="btn btn-emerald">⚡ Beli &amp; Aktifkan (${fmtRp(sel.price)})</button>
        </form>
        <div id="beliResult" style="margin-top:14px;"></div>
      `;
      document.getElementById('beliForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = document.getElementById('beliBtn');
        const resEl = document.getElementById('beliResult');
        btn.disabled = true;
        btn.textContent = '⏳ Memproses Voucher...';
        try {
          const r = await fetch(`${API_BASE}?action=hotspot_portal_buy`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ package_id: sel.id, phone: document.getElementById('beliPhone').value.trim() }),
          });
          const j = await r.json();
          if (!j.ok) throw new Error(j.message || 'Gagal membeli voucher');
          const d = j.data;
          resEl.innerHTML = `
            <div style="padding:16px;border-radius:12px;background:rgba(16,185,129,0.1);border:1.5px solid rgba(16,185,129,0.4);text-align:center;">
              <div style="font-size:12px;color:var(--emerald);font-weight:800;">✅ VOUCHER BERHASIL DITERBITKAN &amp; AKTIF!</div>
              <div class="mono" style="font-size:28px;font-weight:900;letter-spacing:0.14em;color:var(--accent);margin:8px 0;">${esc(d.code)}</div>
              <div style="font-size:12.5px;">Paket: <b>${esc(d.package_name)}</b> (${esc(d.duration_label)}) • Login di <code class="mono">http://${esc(d.dns_name)}</code></div>
            </div>
          `;
        } catch (err) {
          resEl.innerHTML = `<div style="color:var(--rose);font-size:12.5px;">❌ ${esc(err.message)}</div>`;
        } finally {
          btn.disabled = false;
          btn.textContent = `⚡ Beli & Aktifkan (${fmtRp(sel.price)})`;
        }
      });
    }
    loadCatalog();
  </script>
</body>
</html>
