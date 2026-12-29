<?php
/**
 * VizBill — Exclusive Customer Self-Service Portal
 */
require_once file_exists(__DIR__ . '/app/Core/Bootstrap.php')
    ? __DIR__ . '/app/Core/Bootstrap.php'
    : __DIR__ . '/../app/Core/Bootstrap.php';
$db = \App\Core\Database::getInstance();
new \App\Core\Auth($db);
$isPortalLoggedIn = !empty($_SESSION['portal_customer_id']);
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
$brand = (new \App\Services\BrandingService($db))->getConfig();
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$favUrl = trim((string) ($brand['effective_favicon'] ?? ''));
?>
<!DOCTYPE html>
<html lang="id" data-theme="light">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="theme-color" content="#0b0f17">
  <meta name="mobile-web-app-capable" content="yes">
  <link rel="manifest" href="manifest.json">
  <title>Portal Pelanggan — <?= $h($brand['isp_name'] ?? 'VizBill') ?></title>
  <?php if ($favUrl !== ''): ?><link rel="icon" href="<?= $h($favUrl) ?>"><?php endif; ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/css/nexabill.css?v=11.31">
  <script>(function(){document.documentElement.setAttribute('data-theme','light');try{localStorage.setItem('nexabill_theme','light');}catch(_){}})();</script>
  <style>
    .portal-wrap { max-width: 1020px; margin: 0 auto; padding: 28px 20px 60px; position: relative; z-index: 1; }
    .qris-box { background: #fff; color: #0f172a; border-radius: 16px; padding: 18px; text-align: center; margin: 14px auto; max-width: 260px; }
  </style>
</head>
<body>

  <!-- PORTAL LOGIN / BOOKING / TRACKER -->
  <div id="portalLoginView" class="auth-overlay" style="display:<?= $isPortalLoggedIn ? 'none' : 'flex' ?>;">
    <div class="auth-card" id="portalAuthCard" style="max-width:540px;width:100%;">
      <div class="brand-mark" style="margin-bottom:16px;">
        <?= \App\Services\BrandingService::renderAppBrandHtml($brand, 'auth', 'Layanan Mandiri Pelanggan Fiber') ?>
      </div>

      <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:6px;margin-bottom:18px;background:var(--bg-elevated);padding:5px;border-radius:12px;border:1px solid var(--border);">
        <button type="button" class="btn btn-primary btn-sm" id="ptabLogin" onclick="Portal.switchPublicTab('login')">🔐 Masuk</button>
        <button type="button" class="btn btn-ghost btn-sm" id="ptabBooking" onclick="Portal.switchPublicTab('booking')">📝 Pasang Baru</button>
        <button type="button" class="btn btn-ghost btn-sm" id="ptabTrack" onclick="Portal.switchPublicTab('track')">🔍 Lacak PSB</button>
      </div>

      <!-- TAB 1: LOGIN PELANGGAN -->
      <div id="pviewLogin">
        <h2 style="margin:0 0 6px;font-size:19px;">Cek Tagihan &amp; Status Koneksi</h2>
        <p class="text-secondary" style="margin:0 0 18px;font-size:13px;">Bayar tagihan via QRIS / Virtual Account dengan aktivasi otomatis &lt; 15 detik.</p>

        <form id="portalLoginForm">
          <div class="form-group">
            <label class="form-label">ID Pelanggan / Nomor WhatsApp</label>
            <input class="input mono" name="identifier" value="NXB-2026-0007" required placeholder="NXB-2026-0007">
          </div>
          <div class="form-group">
            <label class="form-label">PIN Portal (6 Digit)</label>
            <input class="input mono" type="password" name="pin" value="123456" required>
          </div>
          <div id="portalErr" style="color:var(--rose);font-size:12.5px;margin-bottom:10px;display:none;"></div>
          <button class="btn btn-primary" type="submit" style="width:100%;padding:12px;">Masuk Portal Pelanggan</button>
        </form>

        <div class="demo-creds">
          <div style="font-weight:700;color:var(--gold);margin-bottom:4px;">Akun Demo Pelanggan:</div>
          <div>• Terisolir (Uji Auto Un-Isolir!): <code class="mono">NXB-2026-0007</code> / PIN <code class="mono">123456</code></div>
          <div>• Pelanggan VIP Aktif: <code class="mono">NXB-2026-0001</code> / PIN <code class="mono">123456</code></div>
          <div style="margin-top:8px;padding-top:8px;border-top:1px solid rgba(148,163,184,0.18);">
            <a href="index.php" style="color:var(--accent);text-decoration:none;font-weight:600;">← Kembali ke Admin Command Center</a>
          </div>
        </div>
      </div>

      <!-- TAB 2: DAFTAR PASANG BARU (SELF-SERVICE BOOKING) -->
      <div id="pviewBooking" style="display:none;">
        <h2 style="margin:0 0 6px;font-size:19px;">Booking Pasang Baru Fiber (PSB)</h2>
        <p class="text-secondary" style="margin:0 0 14px;font-size:12.5px;">Pilih paket &amp; jadwal kunjungan teknisi. Anda akan langsung mendapatkan Kode Tracking real-time.</p>
        <div id="pBookingContainer"><div class="text-muted" style="padding:20px;text-align:center;">Memuat katalog paket...</div></div>
      </div>

      <!-- TAB 3: LACAK STATUS INSTALASI -->
      <div id="pviewTrack" style="display:none;">
        <h2 style="margin:0 0 6px;font-size:19px;">Lacak Progres Pemasangan</h2>
        <p class="text-secondary" style="margin:0 0 14px;font-size:12.5px;">Masukkan Kode Booking (<code class="mono">PSB/...</code>), Token Lacak (<code class="mono">TRK-...</code>), atau Nomor WhatsApp Anda.</p>
        <form id="portalTrackForm" style="display:flex;gap:8px;margin-bottom:14px;">
          <input id="portalTrackInput" class="input mono" name="q" required placeholder="Contoh: PSB/202612/0002 atau 0812...">
          <button class="btn btn-primary" type="submit">Lacak</button>
        </form>
        <div id="portalTrackResult"></div>
      </div>
    </div>
  </div>

  <!-- PORTAL DASHBOARD -->
  <div id="portalApp" class="portal-wrap" style="display:<?= $isPortalLoggedIn ? 'block' : 'none' ?>;">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-bottom:24px;">
      <div class="brand-mark">
        <?= \App\Services\BrandingService::renderAppBrandHtml($brand, 'sidebar', 'Portal Pelanggan Eksklusif') ?>
      </div>
      <div style="display:flex;gap:10px;align-items:center;">
        <a class="btn btn-ghost btn-sm" href="index.php">Admin Panel</a>
        <button class="btn btn-danger btn-sm" onclick="Portal.logout()">Keluar</button>
      </div>
    </div>

    <div id="portalContent"></div>
  </div>

  <div id="portalModalRoot"></div>
  <div id="toastStack" class="toast-stack"></div>

  <script>
    const Portal = (() => {
      const esc = (s) => String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
      const fmtRp = (v) => 'Rp ' + Math.round(Number(v || 0)).toLocaleString('id-ID');

      function toast(msg, type = 'success') {
        const el = document.createElement('div');
        el.className = 'toast ' + type;
        el.innerHTML = `<b>${type === 'error' ? '✕' : '✓'}</b><span>${esc(msg)}</span>`;
        document.getElementById('toastStack').appendChild(el);
        setTimeout(() => el.remove(), 4000);
      }

      let _portalIsp = {};
      let _portalBillingRule = {};
      async function api(action, body = null) {
        let opts = {};
        if (body instanceof FormData) {
          opts = { method: 'POST', body };
        } else if (body) {
          opts = { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) };
        }
        const res = await fetch('api.php?action=' + action, opts);
        const json = await res.json();
        if (!res.ok || !json.success) throw new Error(json.message || 'Gagal memuat data.');
        return json;
      }

      async function loadDashboard() {
        try {
          const res = await api('portal_dashboard');
          const { customer: c, invoices, payment_submissions: submissions = [], tickets, isp, billing_rule: br = {} } = res.data;
          _portalIsp = isp || {};
          _portalBillingRule = br || {};
          document.getElementById('portalLoginView').style.display = 'none';
          document.getElementById('portalApp').style.display = 'block';
          const pNameEl = document.getElementById('pIspName');
          if (pNameEl) pNameEl.textContent = isp.name;

          const unpaid = invoices.filter(i => i.status !== 'paid');
          const statusCls = c.status === 'active' ? 'badge-success' : 'badge-danger';
          const statusLbl = c.status === 'active' ? '● LAYANAN AKTIF' : '✕ TERISOLIR SEMENTARA';

          document.getElementById('portalContent').innerHTML = `
            ${c.status === 'isolated' ? `
              <div class="ai-banner" style="border-color:rgba(244,63,94,0.45);background:rgba(244,63,94,0.1);">
                <div>
                  <div style="font-weight:800;color:var(--rose);font-size:15px;">Layanan Internet Anda Sedang Terisolir</div>
                  <div class="text-secondary" style="font-size:13px;">Lunasi tagihan jatuh tempo di bawah menggunakan QRIS / Virtual Account untuk mengaktifkan koneksi otomatis dalam 15 detik.</div>
                </div>
                ${unpaid[0] ? (() => { const rem0 = Math.max(0, Number(unpaid[0].total_amount) - Number(unpaid[0].paid_amount || 0)); return `<button class="btn btn-emerald" onclick="Portal.openCheckout(${unpaid[0].id}, '${esc(unpaid[0].invoice_no)}', ${rem0})">Bayar Sekarang (${fmtRp(rem0)})</button>`; })() : ''}
              </div>
            ` : ''}

            <div class="grid-3">
              <div class="kpi-card">
                <div class="kpi-label">Pelanggan</div>
                <div style="font-size:18px;font-weight:800;margin-top:6px;">${esc(c.full_name)}</div>
                <div class="mono text-muted" style="font-size:12px;margin-top:4px;">${esc(c.customer_code)} • ${esc(c.area)}</div>
                <div style="margin-top:10px;"><span class="badge ${statusCls}">${statusLbl}</span></div>
              </div>
              <div class="kpi-card">
                <div class="kpi-label">Paket Berlangganan</div>
                <div style="font-size:18px;font-weight:800;color:var(--accent);margin-top:6px;">${esc(c.package_name)}</div>
                <div class="text-secondary" style="font-size:12.5px;margin-top:4px;">Kecepatan: <b>${c.speed_down_mbps} Mbps ↓ / ${c.speed_up_mbps} Mbps ↑</b></div>
                <div class="mono text-muted" style="font-size:11.5px;margin-top:4px;">${c.odp_code ? `Sinyal Optik: ${Number(c.rx_power_dbm).toFixed(1)} dBm • ODP ${esc(c.odp_code)}` : (c.service_type === 'hotspot' ? 'Mode Hotspot Member' : `Sinyal Optik: ${Number(c.rx_power_dbm).toFixed(1)} dBm • ODP -`)}</div>
              </div>
              <div class="kpi-card">
                <div class="kpi-label">Tagihan Belum Dibayar</div>
                <div class="kpi-value" style="color:${unpaid.length ? 'var(--rose)' : 'var(--emerald)'};margin-top:6px;">
                  ${fmtRp(unpaid.reduce((a, b) => a + Math.max(0, Number(b.total_amount) - Number(b.paid_amount || 0)), 0))}
                </div>
                <div class="text-secondary" style="font-size:12px;margin-top:6px;">${unpaid.length ? unpaid.length + ' tagihan menunggu pelunasan' : 'Semua tagihan sudah lunas ✓'}</div>
                ${br.payment_method_label ? `<div style="margin-top:6px;display:flex;gap:5px;flex-wrap:wrap;"><span class="badge badge-info" style="font-size:10px;">${esc(br.payment_mode === 'postpaid' ? 'Pasca Bayar' : 'Prabayar')} • ${esc(br.cycle_type === 'anniversary' ? 'Anniversary' : 'Kalender')}</span><span class="badge badge-muted" style="font-size:10px;">💳 ${esc(br.payment_method_label)}</span></div>` : ''}
              </div>
            </div>

            <div class="card" style="margin-bottom:20px;">
              <div class="card-header">
                <div><h3 class="card-title">Daftar Tagihan &amp; Kuitansi Digital</h3><div class="card-subtitle">Pembayaran menyesuaikan aturan tagihan (${esc(br.payment_method_label || 'QRIS / VA')} • Jatuh tempo s/d ${esc(br.isolir_time || '23:59')} WIB)</div></div>
              </div>
              <div class="table-wrap">
                <table class="data-table">
                  <thead><tr><th>No Invoice</th><th>Periode</th><th>Jatuh Tempo</th><th class="text-right">Total / Sisa</th><th>Status</th><th class="text-right">Aksi</th></tr></thead>
                  <tbody>
                    ${invoices.map(i => {
                      const rem = i.remaining_amount !== undefined ? Number(i.remaining_amount) : Math.max(0, Number(i.total_amount) - Number(i.paid_amount || 0));
                      const pend = Number(i.pending_amount || 0);
                      const claimable = i.claimable_remaining !== undefined ? Number(i.claimable_remaining) : Math.max(0, rem - pend);
                      const stCls = i.status === 'paid' ? 'badge-success' : (i.status === 'overdue' ? 'badge-danger' : (i.status === 'partial' ? 'badge-purple' : 'badge-warning'));
                      return `
                      <tr>
                        <td>
                          <div class="mono" style="font-weight:700;">${esc(i.invoice_no)}</div>
                          <div style="display:flex;gap:4px;flex-wrap:wrap;margin-top:2px;">
                            ${Number(i.is_prorata || 0) === 1 ? '<span class="badge badge-success" style="font-size:9px;padding:1px 5px;">Pro-Rata</span>' : ''}
                            ${Number(i.installation_fee || 0) > 0 ? `<span class="badge badge-warning" style="font-size:9px;padding:1px 5px;">+PSB ${fmtRp(i.installation_fee)}</span>` : ''}
                          </div>
                        </td>
                        <td class="mono">${esc(i.billing_period)}</td>
                        <td class="mono">${esc(i.due_date)}</td>
                        <td class="text-right mono" style="font-weight:700;">
                          ${fmtRp(i.status === 'partial' ? rem : i.total_amount)}
                          ${i.status === 'partial' ? `<div class="text-muted" style="font-size:10.5px;font-weight:400;">Sudah bayar ${fmtRp(i.paid_amount)}</div>` : ''}
                          ${i.status !== 'paid' && pend > 0 ? `<div style="font-size:10.5px;color:var(--gold,#d97706);margin-top:2px;">⏳ Verifikasi Admin: ${fmtRp(pend)}</div>` : ''}
                        </td>
                        <td><span class="badge ${stCls}">${esc(i.status === 'partial' ? 'BAYAR SEBAGIAN' : i.status.toUpperCase())}</span></td>
                        <td class="text-right" style="white-space:nowrap;">
                          ${i.status !== 'paid'
                            ? `<div style="display:inline-flex;gap:6px;flex-wrap:wrap;justify-content:flex-end;">
                                ${claimable > 0.01 ? `<button class="btn btn-primary btn-sm" onclick="Portal.openCheckout(${i.id}, '${esc(i.invoice_no)}', ${claimable})">Bayar QRIS / VA</button>
                                <button class="btn btn-ghost btn-sm" style="border-color:rgba(16,185,129,0.45);color:var(--emerald);" onclick="Portal.openUploadProof(${i.id}, '${esc(i.invoice_no)}', ${claimable})">📤 Upload Bukti</button>` : '<span class="badge badge-warning">Menunggu Validasi</span>'}
                               </div>`
                            : `<a class="btn btn-ghost btn-sm" href="print.php?type=invoice&invoice_id=${i.id}" target="_blank">Unduh Kuitansi A4</a>`
                          }
                        </td>
                      </tr>`;
                    }).join('')}
                  </tbody>
                </table>
              </div>
            </div>

            ${submissions.length ? `
            <div class="card" style="margin-bottom:20px;">
              <div class="card-header">
                <div><h3 class="card-title">Riwayat Pembayaran &amp; Bukti Transfer (${submissions.length})</h3><div class="card-subtitle">Status verifikasi bukti transfer Client Area maupun pembayaran kolektor / gateway</div></div>
              </div>
              <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(270px,1fr));gap:10px;">
                ${submissions.map(pm => {
                  const vst = pm.validation_status || 'validated';
                  const stBadge = vst === 'pending'
                    ? '<span class="badge badge-warning">⏳ Menunggu Validasi Admin</span>'
                    : (vst === 'cancelled' ? '<span class="badge badge-danger">✕ Ditolak</span>' : '<span class="badge badge-success">✓ Tervalidasi</span>');
                  return `
                    <div style="padding:11px 13px;border:1px solid var(--border);border-radius:12px;background:var(--bg-elevated);">
                      <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;">
                        <b class="mono" style="font-size:12px;color:var(--accent);">${esc(pm.receipt_no)}</b>
                        ${stBadge}
                      </div>
                      <div style="display:flex;justify-content:space-between;align-items:center;margin-top:6px;">
                        <span class="mono" style="font-weight:800;font-size:15px;">${fmtRp(pm.amount)}</span>
                        <span class="text-muted" style="font-size:11px;">${esc(pm.method)}</span>
                      </div>
                      <div class="text-muted" style="font-size:11px;margin-top:4px;">Invoice ${esc(pm.invoice_no)} • ${esc(pm.paid_at)}</div>
                      ${vst === 'cancelled' && pm.cancel_reason ? `<div style="font-size:11px;color:var(--rose);margin-top:4px;">Alasan: ${esc(pm.cancel_reason)}</div>` : ''}
                      ${pm.proof_url ? `<div style="margin-top:6px;"><a class="btn btn-ghost btn-sm" style="padding:2px 8px;font-size:11px;" href="${esc(pm.proof_url)}" target="_blank">📷 Lihat Bukti Transfer</a></div>` : ''}
                    </div>`;
                }).join('')}
              </div>
            </div>` : ''}

            <div class="grid-2">
              <div class="card">
                <div class="card-header"><h3 class="card-title">Lapor Gangguan / Bantuan NOC</h3></div>
                <form id="portalTicketForm">
                  <div class="form-group">
                    <label class="form-label">Kategori Kendala</label>
                    <select class="input" name="category">
                      <option>LOS Merah / Tidak Ada Internet</option>
                      <option>Koneksi Lambat / Ping Tinggi</option>
                      <option>Ganti Password WiFi ONT</option>
                      <option>Upgrade Kecepatan Paket</option>
                    </select>
                  </div>
                  <div class="form-group"><label class="form-label">Judul Keluhan *</label><input class="input" name="subject" required placeholder="Contoh: Lampu LOS berkedip merah"></div>
                  <div class="form-group"><label class="form-label">Keterangan Tambahan</label><textarea class="input" name="description" placeholder="Ceritakan detail kendala Anda..."></textarea></div>
                  <button class="btn btn-primary" type="submit">Kirim Laporan ke Tim NOC</button>
                </form>
              </div>

              <div class="card">
                <div class="card-header"><h3 class="card-title">Riwayat Tiket Bantuan (${tickets.length})</h3></div>
                ${tickets.length ? tickets.map(t => `
                  <div style="padding:11px 13px;border:1px solid var(--border);border-radius:12px;margin-bottom:9px;">
                    <div style="display:flex;justify-content:space-between;align-items:center;">
                      <b class="mono" style="color:var(--accent);font-size:12px;">${esc(t.ticket_no)}</b>
                      <span class="badge ${t.status === 'resolved' ? 'badge-success' : 'badge-warning'}">${esc(t.status.toUpperCase())}</span>
                    </div>
                    <div style="font-weight:600;margin-top:3px;">${esc(t.subject)}</div>
                    <div class="text-muted" style="font-size:11.5px;margin-top:3px;">Teknisi: ${esc(t.assigned_to)} • ${esc(t.created_at)}</div>
                  </div>
                `).join('') : '<div class="text-muted">Belum ada laporan gangguan.</div>'}
              </div>
            </div>
          `;

          document.getElementById('portalTicketForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            try {
              const r = await api('portal_ticket', Object.fromEntries(new FormData(e.target).entries()));
              toast(r.message, 'success');
              loadDashboard();
            } catch (err) { toast(err.message, 'error'); }
          });
        } catch (_) {
          document.getElementById('portalLoginView').style.display = 'flex';
          document.getElementById('portalApp').style.display = 'none';
        }
      }

      async function openCheckout(invoiceId, invoiceNo, amount) {
        let channels = [];
        try {
          const chRes = await api('pg_public_channels');
          channels = chRes.data || [];
        } catch (_) {}

        document.getElementById('portalModalRoot').innerHTML = `
          <div class="modal-backdrop" id="pModalBg">
            <div class="modal-box" style="max-width:490px;">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
                <h3 style="margin:0;">Payment Gateway — ${esc(invoiceNo)}</h3>
                <button class="btn btn-ghost btn-icon" onclick="Portal.closeModal()">✕</button>
              </div>
              <div style="text-align:center;margin-bottom:14px;">
                <div class="text-muted" style="font-size:12px;">TAGIHAN POKOK</div>
                <div class="mono" style="font-size:24px;font-weight:800;color:var(--accent);">${fmtRp(amount)}</div>
              </div>
              <div class="form-group">
                <label class="form-label">Pilih Metode Pembayaran Otomatis (${esc(_portalBillingRule.payment_method_label || 'QRIS / VA / E-Wallet')})</label>
                <select id="pChannelCode" class="input">
                  ${(() => {
                    const pref = (_portalBillingRule.preferred_gateway_channel || '').toUpperCase();
                    return channels.map(c => `<option value="${esc(c.code)}" ${pref && String(c.code || '').toUpperCase() === pref ? 'selected' : ''}>${esc(c.name)} (${esc(c.channel_group)})${pref && String(c.code || '').toUpperCase() === pref ? ' ★ Sesuai Aturan' : ''}</option>`).join('');
                  })()}
                </select>
              </div>
              <div id="pTxResult"></div>
              <div style="display:flex;gap:10px;margin-top:12px;">
                <button id="btnGenPg" class="btn btn-primary" style="flex:1;padding:12px;" onclick="Portal.createGatewayTx(${invoiceId})">
                  Buat Kode Pembayaran / QRIS →
                </button>
                <a class="btn btn-ghost" href="pay.php?invoice_id=${invoiceId}" target="_blank">Halaman Penuh ↗</a>
              </div>
            </div>
          </div>`;
      }

      async function createGatewayTx(invoiceId) {
        const channel_code = document.getElementById('pChannelCode').value;
        try {
          const res = await api('pg_public_create', { invoice_id: invoiceId, channel_code });
          const tx = res.data;
          document.getElementById('btnGenPg').style.display = 'none';
          document.getElementById('pTxResult').innerHTML = `
            <div style="padding:14px;border-radius:12px;background:var(--bg-elevated);border:1px solid var(--border-strong);margin-top:10px;">
              <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:6px;">
                <span class="mono text-muted">Ref: ${esc(tx.reference)}</span>
                <span class="badge badge-warning">PENDING</span>
              </div>
              <div style="font-size:13px;margin-bottom:4px;">Total Bayar (+Fee ${fmtRp(tx.fee_amount)}): <b class="mono" style="color:var(--emerald);font-size:16px;">${fmtRp(tx.total_pay)}</b></div>
              <div style="padding:10px;border-radius:10px;background:rgba(0,212,255,0.1);text-align:center;margin:10px 0;">
                <div class="text-muted" style="font-size:11px;">KODE BAYAR / VIRTUAL ACCOUNT</div>
                <div class="mono" style="font-size:19px;font-weight:800;color:var(--accent);letter-spacing:0.06em;">${esc(tx.pay_code)}</div>
              </div>
              <div style="display:flex;gap:8px;">
                <button class="btn btn-emerald" style="flex:1;padding:11px;" onclick="Portal.confirmGatewayWebhook('${esc(tx.reference)}')">
                  ⚡ Simulasikan Bayar Lunas (Webhook)
                </button>
                <a class="btn btn-ghost btn-sm" href="pay.php?ref=${encodeURIComponent(tx.reference)}" target="_blank">Detail QRIS</a>
              </div>
            </div>
          `;
        } catch (err) { toast(err.message, 'error'); }
      }

      async function confirmGatewayWebhook(reference) {
        try {
          const res = await api('pg_public_simulate', { reference });
          closeModal();
          toast(res.message, 'success');
          loadDashboard();
        } catch (err) { toast(err.message, 'error'); }
      }

      function openUploadProof(invoiceId, invoiceNo, amount) {
        const banks = [_portalIsp.bank_primary, _portalIsp.bank_secondary].filter(Boolean);
        document.getElementById('portalModalRoot').innerHTML = `
          <div class="modal-backdrop" id="pModalBg">
            <div class="modal-box" style="max-width:500px;">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
                <h3 style="margin:0;">📤 Upload Bukti Transfer — ${esc(invoiceNo)}</h3>
                <button class="btn btn-ghost btn-icon" onclick="Portal.closeModal()">✕</button>
              </div>
              ${banks.length ? `
              <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12px;">
                <div class="text-muted" style="font-size:10.5px;font-weight:700;margin-bottom:4px;">REKENING TUJUAN PEMBAYARAN</div>
                ${banks.map(b => `<div class="mono" style="font-weight:700;">🏦 ${esc(b)}</div>`).join('')}
              </div>` : ''}
              <form id="portalProofForm">
                <input type="hidden" name="invoice_id" value="${invoiceId}">
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                  <div class="form-group">
                    <label class="form-label">Nominal Transfer (Rp) *</label>
                    <input type="number" name="amount" class="input mono" min="1000" max="${Math.ceil(amount)}" step="1" value="${Math.round(amount)}" required>
                  </div>
                  <div class="form-group">
                    <label class="form-label">Metode Transfer *</label>
                    <select name="method" class="input">
                      <option value="Transfer Bank">🏦 Transfer Bank</option>
                      <option value="QRIS Manual">📱 QRIS</option>
                      <option value="E-Wallet">💳 E-Wallet (DANA/OVO/GoPay)</option>
                    </select>
                  </div>
                  <div class="form-group">
                    <label class="form-label">Bank / E-Wallet Pengirim *</label>
                    <input class="input" name="transfer_bank" required placeholder="Misal: BCA / BRI / DANA">
                  </div>
                  <div class="form-group">
                    <label class="form-label">Nama Pengirim / Pemilik Rek *</label>
                    <input class="input" name="sender_name" required placeholder="Atas nama pengirim">
                  </div>
                </div>
                <div class="form-group">
                  <label class="form-label">Foto / Screenshot Bukti Transfer (JPG/PNG/WEBP, Maks 5MB) *</label>
                  <input id="portalProofFile" type="file" name="proof" class="input" accept="image/jpeg,image/png,image/webp" required>
                  <div id="portalProofPreview" style="margin-top:8px;display:none;text-align:center;background:#0f172a;padding:8px;border-radius:10px;">
                    <img id="portalProofImg" src="" alt="Preview" style="max-height:180px;max-width:100%;border-radius:6px;">
                  </div>
                </div>
                <div class="form-group">
                  <label class="form-label">Catatan (Opsional)</label>
                  <input class="input" name="notes" placeholder="Keterangan tambahan jika ada...">
                </div>
                <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
                  <button type="button" class="btn btn-ghost" onclick="Portal.closeModal()">Batal</button>
                  <button id="btnSubmitProof" type="submit" class="btn btn-emerald">📤 Kirim Bukti ke Admin</button>
                </div>
              </form>
            </div>
          </div>`;

        document.getElementById('portalProofFile')?.addEventListener('change', (ev) => {
          const f = ev.target.files?.[0];
          const prev = document.getElementById('portalProofPreview');
          const img = document.getElementById('portalProofImg');
          if (f && prev && img) {
            img.src = URL.createObjectURL(f);
            prev.style.display = 'block';
          }
        });

        document.getElementById('portalProofForm')?.addEventListener('submit', async (ev) => {
          ev.preventDefault();
          const btn = document.getElementById('btnSubmitProof');
          if (btn) btn.disabled = true;
          try {
            const fd = new FormData(ev.target);
            const res = await api('portal_upload_proof', fd);
            closeModal();
            toast(res.message, 'success');
            loadDashboard();
          } catch (err) {
            if (btn) btn.disabled = false;
            toast(err.message, 'error');
          }
        });
      }

      function closeModal() { document.getElementById('portalModalRoot').innerHTML = ''; }

      async function logout() {
        await api('portal_logout', {});
        document.getElementById('portalLoginView').style.display = 'flex';
        document.getElementById('portalApp').style.display = 'none';
      }

      document.getElementById('portalLoginForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        const errEl = document.getElementById('portalErr');
        errEl.style.display = 'none';
        try {
          await api('portal_login', Object.fromEntries(new FormData(e.target).entries()));
          loadDashboard();
        } catch (err) {
          errEl.textContent = err.message;
          errEl.style.display = 'block';
        }
      });

      loadDashboard();

      let _catalogLoaded = false;
      function switchPublicTab(tab) {
        const tabs = ['login', 'booking', 'track'];
        tabs.forEach(t => {
          const btn = document.getElementById('ptab' + t.charAt(0).toUpperCase() + t.slice(1));
          const view = document.getElementById('pview' + t.charAt(0).toUpperCase() + t.slice(1));
          if (btn) btn.className = 'btn btn-sm ' + (t === tab ? 'btn-primary' : 'btn-ghost');
          if (view) view.style.display = t === tab ? 'block' : 'none';
        });
        if (tab === 'booking' && !_catalogLoaded) loadPublicBookingCatalog();
      }

      async function loadPublicBookingCatalog() {
        const box = document.getElementById('pBookingContainer');
        try {
          const res = await fetch('api.php?action=booking_public_catalog');
          const json = await res.json();
          if (!res.ok || !json.success) throw new Error(json.message || 'Gagal memuat katalog.');
          const { pops, packages, slots } = json.data;
          _catalogLoaded = true;
          const tomorrow = new Date(Date.now() + 86400000).toISOString().slice(0, 10);
          const fmtPkgPeriod = (p) => {
            const u = String(p.validity_unit || 'months').toLowerCase();
            const val = Math.max(1, Number(p.validity_value || 1));
            const ul = { months: 'bln', days: 'hr', hours: 'jam', weeks: 'mgg', years: 'thn' }[u] || 'bln';
            return (val === 1 && u === 'months') ? 'bln' : `${val} ${ul}`;
          };
          box.innerHTML = `
            <form id="portalBookingForm">
              <div class="form-grid" style="gap:10px;">
                <div class="form-group" style="margin:0;">
                  <label class="form-label">Nama Lengkap *</label>
                  <input class="input" name="full_name" required placeholder="Nama sesuai KTP">
                </div>
                <div class="form-group" style="margin:0;">
                  <label class="form-label">Nomor WhatsApp *</label>
                  <input class="input mono" name="phone" required placeholder="0812...">
                </div>
                <div class="form-group" style="margin:0;">
                  <label class="form-label">Wilayah / Cabang POP *</label>
                  <select class="input" name="pop_id">
                    ${pops.map(p => `<option value="${p.id}">${esc(p.city)} (${esc(p.name)})</option>`).join('')}
                  </select>
                </div>
                <div class="form-group" style="margin:0;">
                  <label class="form-label">Area / Cluster</label>
                  <input class="input" name="area" placeholder="Contoh: Kemang / Dago / BSD">
                </div>
                <div class="form-group full" style="margin:0;">
                  <label class="form-label">Paket Internet *</label>
                  <select class="input" name="package_id" id="pbPkgSel">
                    ${packages.map(p => `<option value="${p.id}" data-psb="${p.installation_fee || 0}" data-free="${p.free_installation || 0}">${esc(p.name)} — ${fmtRp(p.price)}/${esc(fmtPkgPeriod(p))} (${p.speed_down_mbps}M)${Number(p.free_installation) === 1 ? ' ★ GRATIS PASANG' : ''}</option>`).join('')}
                  </select>
                </div>
                <div class="form-group full" style="margin:0;">
                  <label class="form-label">Alamat Pemasangan Lengkap *</label>
                  <textarea class="input" name="address" rows="2" required placeholder="Jl. Nama Jalan, No. Rumah, RT/RW, Kelurahan"></textarea>
                </div>
                <div class="form-group" style="margin:0;">
                  <label class="form-label">Preferensi Tanggal</label>
                  <input class="input mono" type="date" name="preferred_date" value="${tomorrow}">
                </div>
                <div class="form-group" style="margin:0;">
                  <label class="form-label">Slot Waktu Teknisi</label>
                  <select class="input" name="preferred_slot">
                    ${slots.map(s => `<option value="${esc(s.code)}">${esc(s.label)}</option>`).join('')}
                  </select>
                </div>
                <div class="form-group full" style="margin:0;">
                  <div id="pbPsbInfo" style="padding:9px 12px;border-radius:10px;background:var(--bg-elevated);font-size:12px;border:1px solid var(--border);"></div>
                </div>
              </div>
              <div id="pbErr" style="color:var(--rose);font-size:12px;margin-top:8px;display:none;"></div>
              <button class="btn btn-primary" type="submit" style="width:100%;padding:12px;margin-top:12px;">Kirim Booking Pemasangan →</button>
            </form>
          `;

          const updatePsbBox = () => {
            const sel = document.getElementById('pbPkgSel');
            const opt = sel.options[sel.selectedIndex];
            const isFree = opt && Number(opt.getAttribute('data-free')) === 1;
            const psb = opt ? Number(opt.getAttribute('data-psb') || 0) : 0;
            document.getElementById('pbPsbInfo').innerHTML = isFree || psb <= 0
              ? `<span style="color:var(--emerald);font-weight:700;">🎁 Promo Spesial: Biaya Pasang Baru (PSB) GRATIS Rp 0!</span>`
              : `Biaya Pasang Baru (PSB): <b class="mono" style="color:var(--gold);">${fmtRp(psb)}</b> (dibayar saat/setelah instalasi selesai).`;
          };
          document.getElementById('pbPkgSel').addEventListener('change', updatePsbBox);
          updatePsbBox();

          document.getElementById('portalBookingForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const errBox = document.getElementById('pbErr');
            const subBtn = e.target.querySelector('button[type="submit"]');
            errBox.style.display = 'none';
            if (subBtn) { subBtn.disabled = true; subBtn.textContent = 'Mengirim Booking...'; }
            try {
              const res = await api('booking_public_create', Object.fromEntries(new FormData(e.target).entries()));
              const d = res.data;
              toast(res.message, 'success');
              box.innerHTML = `
                <div style="text-align:center;padding:12px;border-radius:14px;background:rgba(16,185,129,0.1);border:1px solid rgba(16,185,129,0.35);">
                  <div style="font-size:32px;margin-bottom:6px;">🎉</div>
                  <div style="font-weight:800;font-size:16px;color:var(--emerald);">Booking Berhasil Diterima!</div>
                  <div class="text-secondary" style="font-size:12.5px;margin-top:4px;">Simpan kode di bawah ini untuk memantau kedatangan teknisi:</div>
                  <div class="mono" style="font-size:18px;font-weight:800;color:var(--accent);margin:10px 0 4px;">${esc(d.booking_code)}</div>
                  <div class="mono" style="font-size:13px;">Token Lacak: <b>${esc(d.tracking_token)}</b></div>
                  <div style="display:flex;gap:8px;justify-content:center;margin-top:14px;">
                    <button type="button" class="btn btn-primary btn-sm" onclick="Portal.trackNow('${esc(d.booking_code)}')">🔍 Lacak Status Sekarang</button>
                    <button type="button" class="btn btn-ghost btn-sm" onclick="Portal.reloadCatalog()">+ Booking Lagi</button>
                  </div>
                </div>
              `;
            } catch (err) {
              errBox.textContent = err.message;
              errBox.style.display = 'block';
              if (subBtn) { subBtn.disabled = false; subBtn.textContent = 'Kirim Booking Pemasangan →'; }
            }
          });
        } catch (err) {
          box.innerHTML = `<div style="color:var(--rose);font-size:12.5px;">${esc(err.message)}</div>`;
        }
      }

      async function trackNow(queryStr) {
        switchPublicTab('track');
        const inp = document.getElementById('portalTrackInput');
        if (inp) inp.value = queryStr;
        await runTrack(queryStr);
      }

      async function runTrack(queryStr) {
        const out = document.getElementById('portalTrackResult');
        out.innerHTML = '<div class="text-muted" style="font-size:12.5px;">Mencari data pemasangan...</div>';
        try {
          const res = await fetch('api.php?action=booking_public_track&q=' + encodeURIComponent(queryStr));
          const json = await res.json();
          if (!res.ok || !json.success) throw new Error(json.message || 'Data tidak ditemukan.');
          const { booking: b, timeline } = json.data;
          const steps = [
            ['booked', '1. Booking Diterima'],
            ['survey_scheduled', '2. Terjadwal Teknisi'],
            ['installing', '3. Teknisi Memasang'],
            ['installed_pending_activation', '4. Siap Aktivasi'],
            ['activated', '5. Layanan Aktif'],
          ];
          const curIdx = steps.findIndex(s => s[0] === b.status);
          out.innerHTML = `
            <div style="padding:14px;border-radius:12px;background:var(--bg-elevated);border:1px solid var(--border-strong);">
              <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
                <b class="mono" style="color:var(--accent);font-size:14px;">${esc(b.booking_code)}</b>
                <span class="badge ${b.status === 'activated' ? 'badge-success' : (b.status === 'cancelled' ? 'badge-danger' : 'badge-info')}">${esc(b.status.toUpperCase().replace(/_/g, ' '))}</span>
              </div>
              <div style="font-weight:700;font-size:14px;">${esc(b.full_name)} <span class="text-muted mono" style="font-size:11.5px;">(${esc(b.phone_masked || '')})</span></div>
              <div class="text-secondary" style="font-size:12px;margin-top:3px;">Paket: <b>${esc(b.package_name)}</b> • ${esc(b.pop_city || b.area || '-')}</div>
              ${b.technician_name ? `<div class="text-secondary" style="font-size:12px;margin-top:3px;">👷 Teknisi: <b>${esc(b.technician_name)}</b> • Jadwal: <b class="mono">${esc(b.scheduled_date || b.preferred_date || '-')}</b> (${esc(b.scheduled_slot || b.preferred_slot || 'pagi')})</div>` : ''}
              ${b.customer_code ? `<div style="font-size:12px;color:var(--emerald);font-weight:700;margin-top:5px;">✓ ID Pelanggan Anda: ${esc(b.customer_code)}</div>` : ''}

              ${b.status !== 'cancelled' ? `
                <div style="display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:4px;margin:12px 0;">
                  ${steps.map(([k, lbl], idx) => `
                    <div style="padding:6px 4px;border-radius:8px;text-align:center;font-size:10px;border:1px solid ${b.status === 'activated' || idx < curIdx ? 'rgba(16,185,129,0.5)' : (idx === curIdx ? 'var(--accent)' : 'var(--border)')};background:${b.status === 'activated' || idx < curIdx ? 'rgba(16,185,129,0.12)' : (idx === curIdx ? 'var(--accent-soft)' : 'transparent')};color:${b.status === 'activated' || idx < curIdx ? 'var(--emerald)' : (idx === curIdx ? 'var(--accent)' : 'var(--text-muted)')};font-weight:${idx <= curIdx ? '700' : '400'};">
                      ${esc(lbl)}
                    </div>
                  `).join('')}
                </div>
              ` : `<div style="color:var(--rose);font-size:12px;margin:8px 0;">Alasan pembatalan: ${esc(b.cancel_reason || '-')}</div>`}

              ${b.first_invoice_id && b.first_invoice_status !== 'paid' ? `
                <div style="margin:10px 0;padding:10px;border-radius:10px;background:rgba(234,179,8,0.12);border:1px solid rgba(234,179,8,0.35);display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
                  <div style="font-size:12px;">Tagihan Awal <b>${esc(b.first_invoice_no)}</b>: <b class="mono">${fmtRp(b.first_invoice_total)}</b></div>
                  <a class="btn btn-primary btn-sm" href="pay.php?invoice_id=${b.first_invoice_id}" target="_blank">Bayar QRIS / VA →</a>
                </div>
              ` : ''}

              <div style="font-size:11px;font-weight:700;color:var(--text-secondary);margin:10px 0 6px;">Timeline Progres:</div>
              <div style="display:flex;flex-direction:column;gap:5px;">
                ${(timeline || []).map(t => `
                  <div style="font-size:11.5px;display:flex;justify-content:space-between;gap:8px;border-left:2px solid var(--accent);padding-left:8px;">
                    <span>${esc(t.action_title)}</span>
                    <span class="mono text-muted" style="font-size:10.5px;">${esc(t.created_at)}</span>
                  </div>
                `).join('')}
              </div>
            </div>
          `;
        } catch (err) {
          out.innerHTML = `<div style="color:var(--rose);font-size:12.5px;">${esc(err.message)}</div>`;
        }
      }

      document.getElementById('portalTrackForm').addEventListener('submit', (e) => {
        e.preventDefault();
        runTrack(document.getElementById('portalTrackInput').value);
      });

      const urlParams = new URLSearchParams(window.location.search);
      if (urlParams.get('track')) {
        trackNow(urlParams.get('track'));
      } else if (urlParams.get('mode') === 'booking') {
        switchPublicTab('booking');
      }

      return { openCheckout, openUploadProof, createGatewayTx, confirmGatewayWebhook, closeModal, logout, switchPublicTab, trackNow, reloadCatalog: () => { _catalogLoaded = false; loadPublicBookingCatalog(); } };
    })();
  </script>
</body>
</html>
