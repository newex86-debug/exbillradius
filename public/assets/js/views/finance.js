import { api, fmtRp, esc, escJs, statusBadge, opticalBadge, toast, openModal, closeModal, openDrawer, closeDrawer, navigate, state } from './shared.js?v=11.85';

// =========================================================================
// 10. KEUANGAN, KAS & LAPORAN P&L
// =========================================================================
async function finance(el) {
  const res = await api('finance');
  const d = res.data;
  const s = d.summary;

  el.innerHTML = `
    <div class="grid-kpi">
      <div class="kpi-card"><div class="kpi-label">Pemasukan (${esc(d.period)})</div><div class="kpi-value" style="color:var(--emerald);margin-top:6px;">${fmtRp(s.revenue_month)}</div></div>
      <div class="kpi-card"><div class="kpi-label">Pengeluaran (${esc(d.period)})</div><div class="kpi-value" style="color:var(--rose);margin-top:6px;">${fmtRp(s.expense_month)}</div></div>
      <div class="kpi-card"><div class="kpi-label">Laba Bersih Bulan Ini</div><div class="kpi-value" style="color:var(--gold);margin-top:6px;">${fmtRp(s.net_profit_month)}</div><div class="kpi-meta">Profit Margin: <b>${s.profit_margin_pct}%</b></div></div>
      <div class="kpi-card"><div class="kpi-label">Akumulasi Profit Total</div><div class="kpi-value" style="color:var(--accent);margin-top:6px;">${fmtRp(s.net_profit_total)}</div><div class="kpi-meta">Omzet Total: ${fmtRp(s.revenue_total)}</div></div>
    </div>

    <div class="toolbar">
      <div class="toolbar-group">
        <a class="btn btn-ghost btn-sm" href="api.php?action=export_csv&type=payments">⬇ Export Pembayaran CSV</a>
        <a class="btn btn-ghost btn-sm" href="api.php?action=export_csv&type=invoices">⬇ Export Tagihan CSV</a>
        <a class="btn btn-ghost btn-sm" href="api.php?action=export_csv&type=customers">⬇ Export Pelanggan CSV</a>
      </div>
      <button class="btn btn-primary btn-sm" onclick="Views.openExpenseModal()">+ Catat Pengeluaran</button>
    </div>

    <div class="grid-2">
      <div class="card">
        <div class="card-header"><h3 class="card-title">Buku Kas Masuk (Pembayaran Terbaru)</h3></div>
        <div class="table-wrap">
          <table class="data-table">
            <thead><tr><th>Kuitansi / Pelanggan</th><th>Metode</th><th class="text-right">Nominal</th></tr></thead>
            <tbody>
              ${d.payments.slice(0, 12).map(p => `
                <tr>
                  <td>
                    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;font-weight:600;">
                      <span>${esc(p.full_name)}</span>
                      ${p.source_type === 'reseller' ? '<span class="badge badge-purple" style="font-size:9.5px;padding:1px 6px;">Setoran Reseller</span>' : ''}
                    </div>
                    <div class="mono text-muted" style="font-size:11px;">${esc(p.receipt_no)} • ${esc(p.paid_at)}</div>
                  </td>
                  <td><span class="badge badge-info">${esc(p.method)}</span></td>
                  <td class="text-right mono" style="font-weight:700;color:var(--emerald);">+${fmtRp(p.amount)}</td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        </div>
      </div>

      <div class="card">
        <div class="card-header"><h3 class="card-title">Pengeluaran Operasional ISP</h3></div>
        <div class="table-wrap">
          <table class="data-table">
            <thead><tr><th>Keterangan &amp; Vendor</th><th>Kategori</th><th class="text-right">Nominal</th></tr></thead>
            <tbody>
              ${d.expenses.slice(0, 12).map(ex => `
                <tr>
                  <td><div style="font-weight:600;">${esc(ex.title)}</div><div class="text-muted" style="font-size:11px;">${esc(ex.vendor)} • ${esc(ex.expense_date)}</div></td>
                  <td><span class="badge badge-muted">${esc(ex.category)}</span></td>
                  <td class="text-right mono" style="font-weight:700;color:var(--rose);">-${fmtRp(ex.amount)}</td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  `;
}

async function openExpenseModal() {
  let accs = [];
  try {
    const r = await api('global_cashbook', { params: { period: 'all' } });
    accs = r.data?.accounts || [];
  } catch (_) {}
  const defBank = accs.find(a => a.account_type === 'bank') || accs.find(a => Number(a.is_default) === 1) || accs[0];
  const defAccId = defBank ? String(defBank.id) : '';

  openModal('Catat Pengeluaran Operasional', `
    <form id="expForm">
      <div class="form-grid">
        <div class="form-group full"><label class="form-label">Nama Pengeluaran *</label><input class="input" name="title" required placeholder="Contoh: Pembelian Kabel FO 24 Core 2000m"></div>
        <div class="form-group"><label class="form-label">Kategori</label>
          <select class="input" name="category">
            <option>Bandwidth Upstream</option>
            <option>Sewa Colocation & POP</option>
            <option>Operasional & Teknisi</option>
            <option>Perangkat & Kabel FO</option>
            <option>Marketing & Sales</option>
          </select>
        </div>
        <div class="form-group"><label class="form-label">Nominal (Rp) *</label><input class="input mono" type="number" name="amount" required min="1000" placeholder="100000"></div>
        <div class="form-group"><label class="form-label">Sumber Akun Kas / Bank *</label>
          <select class="input" name="cash_account_id" ${accs.length ? 'required' : ''}>
            ${accs.length
              ? accs.map(a => {
                  const ico = a.account_type === 'bank' ? '🏦' : (a.account_type === 'gateway' ? '📱' : (a.account_type === 'ewallet' ? '💳' : '💵'));
                  return `<option value="${a.id}" ${String(a.id) === defAccId ? 'selected' : ''}>${ico} ${esc(a.name)} (${fmtRp(a.live_balance || 0)})</option>`;
                }).join('')
              : '<option value="">Bank / Kas Default</option>'}
          </select>
        </div>
        <div class="form-group"><label class="form-label">POP / Cabang</label>
          <select class="input" name="pop_id">
            ${(state.cache.pops || []).map(p => `<option value="${p.id}" ${Number(state.selectedPopId) === Number(p.id) ? 'selected' : ''}>${esc(p.code)} — ${esc(p.city)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group"><label class="form-label">Vendor / Penerima</label><input class="input" name="vendor" placeholder="PT FiberTech"></div>
        <div class="form-group"><label class="form-label">Tanggal</label><input class="input" type="date" name="expense_date" value="${new Date().toISOString().slice(0, 10)}"></div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button id="expSubmitBtn" type="submit" class="btn btn-primary">Simpan Pengeluaran</button>
      </div>
    </form>
  `, 540);
  document.getElementById('expForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = document.getElementById('expSubmitBtn');
    const orig = btn?.textContent || '';
    if (btn) { btn.disabled = true; btn.textContent = 'Menyimpan...'; }
    try {
      const body = Object.fromEntries(new FormData(e.target).entries());
      if (body.cash_account_id) body.cash_account_id = Number(body.cash_account_id);
      const res = await api('expense_add', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      navigate(state.route || 'finance');
    } catch (err) {
      toast(err.message, 'error');
      if (btn) { btn.disabled = false; btn.textContent = orig; }
    }
  });
}

// =========================================================================
// 11. WHATSAPP GATEWAY & BROADCAST
// =========================================================================
let _waConfigOpen = false;

function toggleWaConfigPanel() {
  _waConfigOpen = !_waConfigOpen;
  const panel = document.getElementById('waConfigPanel');
  if (panel) panel.style.display = _waConfigOpen ? 'block' : 'none';
}

async function whatsapp(el) {
  const res = await api('whatsapp');
  const d = res.data;
  const cfg = d.config || {};
  const canCfg = d.can_configure !== false;
  const isDemo = Boolean(cfg.is_demo);

  el.innerHTML = `
    <div class="ai-banner" style="gap:12px;flex-wrap:wrap;">
      <div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <span style="font-weight:700;font-size:15px;">WhatsApp Gateway: <span style="color:var(--emerald);">${esc(cfg.provider || 'Fonnte Cloud')}</span></span>
          <span class="badge ${isDemo ? 'badge-amber' : 'badge-success'}" style="font-size:10.5px;">${isDemo ? '● Mode Sandbox / Demo' : '✓ Koneksi Aktif'}</span>
        </div>
        <div class="text-secondary" style="font-size:12.5px;margin-top:3px;">Kirim pengingat tagihan massal, tunggakan bulan lalu, atau lewat jatuh tempo bulan ini dalam satu klik.</div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        ${canCfg ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.toggleWaConfigPanel()">⚙ Pengaturan Gateway</button>` : ''}
        <button type="button" class="btn btn-ghost btn-sm" onclick="Views.broadcastUnpaidWa('broadcast_overdue_prev')">📅 Tunggakan Bln Lalu</button>
        <button type="button" class="btn btn-ghost btn-sm" onclick="Views.broadcastUnpaidWa('broadcast_overdue_current')">⏰ Lewat JT Bln Ini</button>
        <button type="button" class="btn btn-emerald btn-sm" onclick="Views.broadcastUnpaidWa('broadcast_unpaid')">📢 Broadcast Belum Bayar</button>
      </div>
    </div>

    ${canCfg ? `
      <div id="waConfigPanel" class="card" style="margin-bottom:16px;display:${_waConfigOpen ? 'block' : 'none'};">
        <div class="card-header">
          <div>
            <h3 class="card-title">⚙ Konfigurasi Koneksi WhatsApp Gateway</h3>
            <div class="card-subtitle">Terhubung langsung ke pengirim otomatis notifikasi tagihan, isolir &amp; broadcast</div>
          </div>
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.toggleWaConfigPanel()">Tutup</button>
        </div>
        <form id="waConfigForm">
          <div class="form-grid">
            <div class="form-group">
              <label class="form-label">Provider WA Gateway</label>
              <select class="input" name="wa_gateway_provider">
                ${['Fonnte Cloud', 'Wablas', 'Ultramsg', 'WhatsApp Cloud API', 'Custom Webhook'].map(p => `<option value="${p}" ${(cfg.provider || 'Fonnte Cloud') === p ? 'selected' : ''}>${p}</option>`).join('')}
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">Pengingat Otomatis Tagihan</label>
              <select class="input" name="wa_auto_reminder">
                <option value="1" ${(cfg.auto_reminder ?? '1') === '1' ? 'selected' : ''}>✓ Aktif (Kirim Pengingat &amp; Isolir Otomatis)</option>
                <option value="0" ${(cfg.auto_reminder ?? '1') === '0' ? 'selected' : ''}>Nonaktif (Kirim Manual Saja)</option>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">Endpoint API URL</label>
              <input class="input mono" name="wa_gateway_url" value="${esc(cfg.url || '')}" placeholder="https://api.fonnte.com/send">
            </div>
            <div class="form-group">
              <label class="form-label">API Token / Secret Key</label>
              <input class="input mono" name="wa_gateway_token" value="${esc(cfg.token || '')}" placeholder="Masukkan token API gateway...">
            </div>
          </div>
          <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:6px;">
            <button type="submit" class="btn btn-primary btn-sm">💾 Simpan Konfigurasi WA</button>
          </div>
        </form>
      </div>
    ` : ''}

    <div class="grid-2">
      <div class="card">
        <div class="card-header"><h3 class="card-title">Kirim Pesan WhatsApp Cepat</h3></div>
        <form id="singleWaForm">
          <div class="form-grid">
            <div class="form-group"><label class="form-label">Nama Penerima</label><input class="input" name="recipient_name" placeholder="Nama Pelanggan"></div>
            <div class="form-group"><label class="form-label">Nomor WhatsApp *</label><input class="input mono" name="phone" required placeholder="62812..."></div>
          </div>
          <div class="form-group"><label class="form-label">Isi Pesan *</label><textarea class="input" name="message" required placeholder="Tulis pesan informasi tagihan / maintenance..."></textarea></div>
          <button class="btn btn-primary" type="submit">Kirim Pesan Sekarang</button>
        </form>

        <hr style="border:none;border-top:1px solid var(--border);margin:20px 0;">
        <h4 style="margin:0 0 10px;">Template Pesan Otomatis</h4>
        ${d.templates.map(t => `
          <div style="margin-bottom:12px;padding:12px;border:1px solid var(--border);border-radius:12px;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
              <b>${esc(t.name)}</b>
              <span class="mono badge badge-muted">${esc(t.code)}</span>
            </div>
            <textarea id="tpl_${t.id}" class="input" style="font-size:12px;min-height:70px;" ${canCfg ? '' : 'readonly'}>${esc(t.body)}</textarea>
            ${canCfg ? `<div style="text-align:right;margin-top:6px;">
              <button class="btn btn-ghost btn-sm" onclick="Views.saveWaTemplate(${t.id})">Simpan Template</button>
            </div>` : ''}
          </div>
        `).join('')}
      </div>

      <div class="card">
        <div class="card-header"><h3 class="card-title">Log Pengiriman WhatsApp (${d.logs.length})</h3></div>
        <div class="table-wrap">
          <table class="data-table">
            <thead><tr><th>Penerima</th><th>Template / Pesan</th><th>Status</th></tr></thead>
            <tbody>
              ${d.logs.length ? d.logs.map(l => `
                <tr>
                  <td><div style="font-weight:600;">${esc(l.recipient_name)}</div><div class="mono text-muted" style="font-size:11px;">${esc(l.phone)}<br>${esc(l.sent_at)}</div></td>
                  <td style="max-width:260px;font-size:12px;"><span class="badge badge-info" style="margin-bottom:4px;">${esc(l.template_code)}</span><div class="text-secondary">${esc(l.message).slice(0, 120)}...</div></td>
                  <td>${statusBadge(l.status)}</td>
                </tr>
              `).join('') : `<tr><td colspan="3" class="text-center text-muted" style="padding:24px;">Belum ada log pengiriman WhatsApp pada cakupan POP ini.</td></tr>`}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  `;

  document.getElementById('waConfigForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const settingsPayload = Object.fromEntries(new FormData(e.target).entries());
    try {
      const saveRes = await api('settings_save', { method: 'POST', body: { settings: settingsPayload } });
      toast(saveRes.message || 'Konfigurasi WhatsApp Gateway tersimpan.', 'success');
      _waConfigOpen = false;
      navigate('whatsapp');
    } catch (err) { toast(err.message, 'error'); }
  });

  document.getElementById('singleWaForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('whatsapp_send', { method: 'POST', body: Object.fromEntries(new FormData(e.target).entries()) });
      toast(res.message, 'success');
      navigate('whatsapp');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function quickSendWa(customerId, name, phone, defaultMsg) {
  try {
    const res = await api('whatsapp_send', {
      method: 'POST',
      body: { customer_id: customerId, recipient_name: name, phone, message: defaultMsg, template_code: 'AI_FOLLOWUP' },
    });
    toast(res.message, 'success');
  } catch (err) { toast(err.message, 'error'); }
}

async function broadcastUnpaidWa(mode = 'broadcast_unpaid') {
  const labelMap = {
    broadcast_overdue_prev: 'pelanggan dengan TUNGGAKAN BULAN LALU',
    broadcast_overdue_current: 'pelanggan yang LEWAT JATUH TEMPO BULAN INI',
    broadcast_unpaid: 'semua pelanggan yang memiliki tagihan belum dibayar / jatuh tempo',
  };
  if (!confirm(`Kirim broadcast pengingat WhatsApp ke ${labelMap[mode] || labelMap.broadcast_unpaid}?`)) return;
  try {
    const res = await api('whatsapp_send', { method: 'POST', body: { mode } });
    toast(res.message, 'success');
    navigate('whatsapp');
  } catch (err) { toast(err.message, 'error'); }
}

async function saveWaTemplate(id) {
  const body = document.getElementById('tpl_' + id).value;
  try {
    const res = await api('whatsapp_template_save', { method: 'POST', body: { id, body } });
    toast(res.message, 'success');
  } catch (err) { toast(err.message, 'error'); }
}


// =========================================================================
// 14. PAYMENT GATEWAY HUB (TRIPAY / MIDTRANS / XENDIT / DUITKU)
// =========================================================================
let _pgTab = 'transactions';

async function gateway(el, tab = null) {
  if (tab) _pgTab = tab;
  const res = await api('pg_overview');
  const d = res.data;
  const st = d.stats;
  const cfg = d.config;
  window._pgUnpaidCache = d.unpaid_invoices || [];
  window._pgChannelsCache = (d.channels || []).filter(c => Number(c.is_active));

  const tabBtn = (id, label) =>
    `<button class="btn ${_pgTab === id ? 'btn-primary' : 'btn-ghost'} btn-sm" onclick="Views.switchPgTab('${id}')">${label}</button>`;

  let tabBody = '';

  if (_pgTab === 'transactions') {
    tabBody = `
      <div class="toolbar">
        <div class="text-secondary">Transaksi Checkout QRIS, Virtual Account, E-Wallet &amp; Retail — settlement otomatis membuka isolir pelanggan.</div>
        <button class="btn btn-primary btn-sm" onclick="Views.openCreatePgTxModalCached()">+ Buat Link Bayar (QRIS / VA)</button>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Reference / Invoice</th><th>Pelanggan</th><th>Channel &amp; Kode Bayar</th><th class="text-right">Total Bayar</th><th>Status</th><th class="text-right">Aksi</th></tr></thead>
          <tbody>
            ${d.transactions.map(t => `
              <tr>
                <td>
                  <div class="mono" style="font-weight:700;color:var(--accent);">${esc(t.reference)}</div>
                  <div class="text-muted mono" style="font-size:11px;">${esc(t.merchant_ref)} • ${esc(t.provider.toUpperCase())}</div>
                </td>
                <td>
                  <div style="font-weight:600;">${esc(t.full_name)} ${t.tx_purpose === 'reseller_topup' ? '<span class="badge badge-info" style="font-size:9.5px;margin-left:4px;">🏪 TOP-UP MITRA</span>' : ''}</div>
                  <div class="text-muted mono" style="font-size:11px;">${esc(t.customer_code)} • ${esc(t.billing_period)}</div>
                </td>
                <td>
                  <div style="font-weight:600;font-size:12.5px;">${esc(t.channel_name)}</div>
                  <div class="mono text-muted" style="font-size:11.5px;">VA/Kode: <b>${esc(t.pay_code || '-')}</b></div>
                </td>
                <td class="text-right mono">
                  <div style="font-weight:700;">${fmtRp(t.total_pay)}</div>
                  <div class="text-muted" style="font-size:10.5px;">Fee ${fmtRp(t.fee_amount)}</div>
                </td>
                <td>
                  ${statusBadge(t.status)}
                  <div class="text-muted mono" style="font-size:10.5px;margin-top:2px;">${t.paid_at ? 'Paid ' + esc(t.paid_at) : 'Exp ' + esc(t.expired_at)}</div>
                </td>
                <td class="text-right" style="white-space:nowrap;">
                  ${t.status === 'PENDING' ? `<a class="btn btn-ghost btn-sm" href="${esc(t.checkout_url)}" target="_blank">🔗 Checkout</a>` : ''}
                  ${t.status === 'PENDING'
                    ? `<button class="btn btn-emerald btn-sm" onclick="Views.simulatePgPaid('${escJs(t.reference)}')">⚡ Simulasi PAID</button>`
                    : (t.status === 'PAID'
                        ? (t.tx_purpose === 'reseller_topup' || !Number(t.invoice_id || 0)
                            ? '<span class="badge badge-success" style="font-size:10.5px;">✓ Saldo Masuk</span>'
                            : `<a class="btn btn-ghost btn-sm" href="${esc(t.checkout_url)}" target="_blank">🔗 Checkout</a> <a class="btn btn-ghost btn-sm" href="print.php?type=invoice&invoice_id=${t.invoice_id}" target="_blank">A4</a>`)
                        : '<span class="badge badge-muted" style="font-size:10.5px;">Kedaluwarsa</span>')
                  }
                </td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div>
    `;
  } else if (_pgTab === 'channels') {
    tabBody = `
      <div class="text-secondary" style="margin-bottom:14px;">Aktifkan atau nonaktifkan channel pembayaran serta atur biaya admin per metode (ditanggung pelanggan atau ISP).</div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Channel</th><th>Grup</th><th>Biaya Flat (Rp)</th><th>Biaya (%)</th><th>Penanggung Biaya</th><th>Status</th><th class="text-right">Simpan</th></tr></thead>
          <tbody>
            ${d.channels.map(ch => `
              <tr>
                <td><div style="font-weight:700;">${esc(ch.name)}</div><div class="mono text-muted" style="font-size:11px;">${esc(ch.code)}</div></td>
                <td><span class="badge badge-info">${esc(ch.channel_group)}</span></td>
                <td><input id="ch_flat_${ch.id}" class="input mono" type="number" style="width:105px;padding:6px 8px;" value="${ch.fee_flat}"></td>
                <td><input id="ch_pct_${ch.id}" class="input mono" type="number" step="0.1" style="width:80px;padding:6px 8px;" value="${ch.fee_percent}"></td>
                <td>
                  <select id="ch_bearer_${ch.id}" class="input" style="width:130px;padding:6px 8px;">
                    <option value="customer" ${ch.fee_bearer === 'customer' ? 'selected' : ''}>Pelanggan</option>
                    <option value="merchant" ${ch.fee_bearer === 'merchant' ? 'selected' : ''}>ISP (Gratis)</option>
                  </select>
                </td>
                <td>
                  <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
                    <input id="ch_act_${ch.id}" type="checkbox" ${Number(ch.is_active) ? 'checked' : ''}>
                    <span>${Number(ch.is_active) ? 'Aktif' : 'Nonaktif'}</span>
                  </label>
                </td>
                <td class="text-right"><button class="btn btn-primary btn-sm" onclick="Views.savePgChannel(${ch.id})">Simpan</button></td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div>
    `;
  } else if (_pgTab === 'providers') {
    tabBody = `
      <form id="pgConfigForm">
        <div class="grid-2">
          <div>
            <h4 style="margin:0 0 12px;">Pengaturan Utama Gateway</h4>
            <div class="form-grid">
              <div class="form-group">
                <label class="form-label">Provider Aktif</label>
                <select class="input" name="pg_active_provider">
                  <option value="tripay" ${cfg.pg_active_provider === 'tripay' ? 'selected' : ''}>Tripay (QRIS, VA, Retail)</option>
                  <option value="midtrans" ${cfg.pg_active_provider === 'midtrans' ? 'selected' : ''}>Midtrans (Snap / Core API)</option>
                  <option value="xendit" ${cfg.pg_active_provider === 'xendit' ? 'selected' : ''}>Xendit (VA &amp; E-Wallet)</option>
                  <option value="duitku" ${cfg.pg_active_provider === 'duitku' ? 'selected' : ''}>Duitku Payment Gateway</option>
                </select>
              </div>
              <div class="form-group">
                <label class="form-label">Mode Operasi</label>
                <select class="input" name="pg_mode">
                  <option value="sandbox" ${cfg.pg_mode === 'sandbox' ? 'selected' : ''}>Sandbox / Simulator (Uji Coba)</option>
                  <option value="production" ${cfg.pg_mode === 'production' ? 'selected' : ''}>Production Live API</option>
                </select>
              </div>
              <div class="form-group"><label class="form-label">Masa Berlaku Link (Jam)</label><input class="input" type="number" name="pg_expiry_hours" value="${esc(cfg.pg_expiry_hours)}"></div>
              <div class="form-group"><label class="form-label">Default Penanggung Fee</label>
                <select class="input" name="pg_fee_bearer">
                  <option value="customer" ${cfg.pg_fee_bearer === 'customer' ? 'selected' : ''}>Pelanggan</option>
                  <option value="merchant" ${cfg.pg_fee_bearer === 'merchant' ? 'selected' : ''}>ISP</option>
                </select>
              </div>
            </div>

            <h4 style="margin:14px 0 10px;">Kredensial Tripay</h4>
            <div class="form-grid">
              <div class="form-group"><label class="form-label">Merchant Code</label><input class="input mono" name="pg_tripay_merchant_code" value="${esc(cfg.pg_tripay_merchant_code)}"></div>
              <div class="form-group"><label class="form-label">API Key</label><input class="input mono" name="pg_tripay_api_key" value="${esc(cfg.pg_tripay_api_key)}"></div>
              <div class="form-group full"><label class="form-label">Private Key (HMAC-SHA256)</label><input class="input mono" name="pg_tripay_private_key" value="${esc(cfg.pg_tripay_private_key)}"></div>
            </div>

            <h4 style="margin:14px 0 10px;">Kredensial Midtrans</h4>
            <div class="form-grid">
              <div class="form-group"><label class="form-label">Merchant ID</label><input class="input mono" name="pg_midtrans_merchant_id" value="${esc(cfg.pg_midtrans_merchant_id)}"></div>
              <div class="form-group"><label class="form-label">Client Key</label><input class="input mono" name="pg_midtrans_client_key" value="${esc(cfg.pg_midtrans_client_key)}"></div>
              <div class="form-group full"><label class="form-label">Server Key (SHA-512 Webhook)</label><input class="input mono" name="pg_midtrans_server_key" value="${esc(cfg.pg_midtrans_server_key)}"></div>
            </div>
          </div>

          <div>
            <h4 style="margin:0 0 10px;">Kredensial Xendit</h4>
            <div class="form-group"><label class="form-label">Secret API Key</label><input class="input mono" name="pg_xendit_secret_key" value="${esc(cfg.pg_xendit_secret_key)}"></div>
            <div class="form-group"><label class="form-label">Webhook Verification Token (X-CALLBACK-TOKEN)</label><input class="input mono" name="pg_xendit_callback_token" value="${esc(cfg.pg_xendit_callback_token)}"></div>

            <h4 style="margin:14px 0 10px;">Kredensial Duitku</h4>
            <div class="form-grid">
              <div class="form-group"><label class="form-label">Merchant Code</label><input class="input mono" name="pg_duitku_merchant_code" value="${esc(cfg.pg_duitku_merchant_code)}"></div>
              <div class="form-group"><label class="form-label">API Key</label><input class="input mono" name="pg_duitku_api_key" value="${esc(cfg.pg_duitku_api_key)}"></div>
            </div>

            <div class="card" style="margin-top:16px;padding:14px 16px;background:var(--bg-elevated);">
              <div style="font-weight:700;margin-bottom:8px;">URL Callback / Webhook (Tempel di Dashboard Provider)</div>
              ${Object.entries(d.webhook_urls).map(([prov, url]) => `
                <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px;">
                  <span class="badge badge-info" style="min-width:82px;justify-content:center;">${prov.toUpperCase()}</span>
                  <input id="wh_${prov}" class="input mono" style="padding:6px 9px;font-size:11.5px;" value="${esc(url)}" readonly>
                  <button type="button" class="btn btn-ghost btn-sm" onclick="Views.copyCode('wh_${prov}')">Salin</button>
                </div>
              `).join('')}
            </div>
          </div>
        </div>
        <div style="margin-top:14px;">
          <button type="submit" class="btn btn-primary">Simpan Konfigurasi Payment Gateway</button>
        </div>
      </form>
    `;
  } else {
    tabBody = `
      <div class="text-secondary" style="margin-bottom:12px;">Riwayat callback webhook masuk dari Tripay / Midtrans / Xendit / Duitku beserta status verifikasi tanda tangan kriptografi.</div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Waktu</th><th>Provider / Ref</th><th>Event</th><th>Signature</th><th>Payload</th></tr></thead>
          <tbody>
            ${d.webhooks.map(w => `
              <tr>
                <td class="mono text-muted" style="font-size:11.5px;white-space:nowrap;">${esc(w.received_at)}</td>
                <td><span class="badge badge-purple">${esc(w.provider.toUpperCase())}</span><div class="mono text-muted" style="font-size:11px;margin-top:3px;">${esc(w.reference || '-')}</div></td>
                <td class="mono" style="font-size:12px;font-weight:700;">${esc(w.event)}</td>
                <td>${Number(w.signature_valid) ? '<span class="badge badge-success">✓ VALID</span>' : '<span class="badge badge-danger">✕ INVALID</span>'}</td>
                <td class="mono text-muted" style="font-size:11px;max-width:340px;word-break:break-all;">${esc(w.payload)}</td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div>
    `;
  }

  el.innerHTML = `
    <div class="ai-banner">
      <div>
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px;">
          <span class="badge badge-success">● PAYMENT GATEWAY AKTIF: ${esc(st.active_provider)}</span>
          <span class="badge badge-info mono">MODE: ${esc(st.mode)} • ${st.active_channels} Channel Aktif</span>
        </div>
        <div style="font-size:14px;font-weight:700;">
          Mendukung QRIS Dinamis, Virtual Account (BCA/Mandiri/BRI/BNI/Permata), E-Wallet &amp; Retail dengan Auto-Settle + Auto Un-Isolir EXRadius.
        </div>
      </div>
      <button class="btn btn-primary btn-sm" onclick="Views.openCreatePgTxModalCached()">+ Buat Link Bayar Baru</button>
    </div>

    <div class="grid-kpi">
      <div class="kpi-card">
        <div class="kpi-label">Volume Lunas Otomatis</div>
        <div class="kpi-value" style="color:var(--emerald);margin-top:6px;">${fmtRp(st.paid_volume)}</div>
        <div class="kpi-meta">${st.paid_cnt} transaksi terverifikasi webhook</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Menunggu Pembayaran</div>
        <div class="kpi-value" style="color:var(--amber);margin-top:6px;">${fmtRp(st.pending_volume)}</div>
        <div class="kpi-meta">${st.pending_cnt} kode VA/QRIS sedang aktif</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Rasio Keberhasilan</div>
        <div class="kpi-value" style="color:var(--accent);margin-top:6px;">${st.success_rate}%</div>
        <div class="kpi-meta">Total ${st.total_tx} checkout diterbitkan</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Channel Aktif</div>
        <div class="kpi-value" style="color:var(--gold);margin-top:6px;">${st.active_channels} / ${d.channels.length}</div>
        <div class="kpi-meta">QRIS, VA Bank, E-Wallet, Retail</div>
      </div>
    </div>

    <div class="card">
      <div class="toolbar" style="border-bottom:1px solid var(--border);padding-bottom:14px;">
        <div class="toolbar-group">
          ${tabBtn('transactions', `Transaksi (${d.transactions.length})`)}
          ${tabBtn('channels', `Channel & Biaya (${d.channels.length})`)}
          ${tabBtn('providers', '⚙ Konfigurasi Provider & API Key')}
          ${tabBtn('webhooks', `Webhook Logs (${d.webhooks.length})`)}
        </div>
      </div>
      ${tabBody}
    </div>
  `;

  const cfgForm = document.getElementById('pgConfigForm');
  if (cfgForm) {
    cfgForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        const r = await api('pg_config_save', { method: 'POST', body: Object.fromEntries(new FormData(e.target).entries()) });
        toast(r.message, 'success');
        navigate('gateway');
      } catch (err) { toast(err.message, 'error'); }
    });
  }
}

function switchPgTab(tab) {
  _pgTab = tab;
  navigate('gateway');
}

function openCreatePgTxModal(unpaidInvoices = [], activeChannels = []) {
  if (!unpaidInvoices.length) {
    toast('Semua tagihan pelanggan saat ini sudah LUNAS!', 'info');
    return;
  }
  openModal('Buat Link Checkout Payment Gateway (QRIS / VA)', `
    <form id="pgTxForm">
      <div class="form-group">
        <label class="form-label">Pilih Tagihan Pelanggan *</label>
        <select class="input" name="invoice_id" required>
          ${unpaidInvoices.map(i => `<option value="${i.id}">${esc(i.invoice_no)} — ${esc(i.full_name)} (${fmtRp(i.total_amount)}) [${esc(i.status.toUpperCase())}]</option>`).join('')}
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Metode Pembayaran *</label>
        <select class="input" name="channel_code" required>
          ${activeChannels.map(c => `<option value="${esc(c.code)}">${esc(c.name)} (${esc(c.channel_group)})</option>`).join('')}
        </select>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:14px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Generate Kode Bayar &amp; Link</button>
      </div>
    </form>
  `, 520);

  document.getElementById('pgTxForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('pg_create_tx', { method: 'POST', body: Object.fromEntries(new FormData(e.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      navigate('gateway');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function simulatePgPaid(reference) {
  try {
    const res = await api('pg_simulate_paid', { method: 'POST', body: { reference } });
    toast(res.message, 'success');
    navigate('gateway');
  } catch (err) { toast(err.message, 'error'); }
}

async function savePgChannel(id) {
  try {
    const res = await api('pg_channel_save', {
      method: 'POST',
      body: {
        id,
        fee_flat: document.getElementById('ch_flat_' + id).value,
        fee_percent: document.getElementById('ch_pct_' + id).value,
        fee_bearer: document.getElementById('ch_bearer_' + id).value,
        is_active: document.getElementById('ch_act_' + id).checked ? 1 : 0,
      },
    });
    toast(res.message, 'success');
    navigate('gateway');
  } catch (err) { toast(err.message, 'error'); }
}

// =========================================================================
// 15. MANAJEMEN MULTI-POP & CABANG ENTERPRISE
// =========================================================================
let _popPeriod = '';

async function pops(el) {
  const res = await api('pops', { params: _popPeriod ? { period: _popPeriod } : {} });
  const d = res.data;
  const items = d.items || [];
  const t = d.totals || {};
  const canManage = d.can_manage !== false && !d.locked_pop_id;
  _popPeriod = d.period || _popPeriod || '';
  state.cache.pops = items;

  el.innerHTML = `
    <div class="ai-banner">
      <div>
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px;flex-wrap:wrap;">
          <span class="badge badge-info">🌐 ARSITEKTUR MULTI-POP ENTERPRISE</span>
          <span class="badge badge-success">${Number(t.online_pops_count ?? t.pops_count)} / ${t.pops_count} POP Online • Total Backbone ${t.total_backbone_gbps} Gbps</span>
        </div>
        <div style="font-size:14px;font-weight:700;">
          Klik <b>"Fokus ke POP"</b> atau gunakan switcher di pojok kanan atas untuk memfilter Dashboard, Pelanggan, Tagihan, NOC, ODP &amp; Keuangan per cabang.
        </div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <input id="popPeriodInput" type="month" class="input" value="${esc(d.period)}" style="width:auto;padding:5px 9px;font-size:12px;" title="Filter Periode Laporan POP" onchange="Views.changePopPeriod(this.value)">
        ${state.selectedPopId ? `<button class="btn btn-ghost btn-sm" onclick="App.setGlobalPop('')">🌐 Reset ke Semua POP</button>` : ''}
        ${canManage ? `<button class="btn btn-primary btn-sm" onclick="Views.openPopModal()">+ Tambah POP / Cabang</button>` : ''}
      </div>
    </div>

    <div class="grid-kpi">
      <div class="kpi-card">
        <div class="kpi-label">Total MRR Nasional</div>
        <div class="kpi-value" style="margin-top:6px;">${fmtRp(t.total_mrr)}</div>
        <div class="kpi-meta">${t.pops_count} titik POP / cabang (non-gratis)</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Terkumpul (${esc(d.period)})</div>
        <div class="kpi-value" style="color:var(--emerald);margin-top:6px;">${fmtRp(t.total_collected)}</div>
        <div class="kpi-meta">Biaya Ops: ${fmtRp(t.total_expense)}</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Total Laba Bersih</div>
        <div class="kpi-value" style="color:var(--gold);margin-top:6px;">${fmtRp(t.total_profit)}</div>
        <div class="kpi-meta">Konsolidasi seluruh cabang</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Pelanggan &amp; Online</div>
        <div class="kpi-value" style="color:var(--accent);margin-top:6px;">${t.total_online} <span style="font-size:14px;color:var(--text-muted);">/ ${t.total_customers}</span></div>
        <div class="kpi-meta">Kapasitas Backbone ${t.total_backbone_gbps} Gbps</div>
      </div>
    </div>

    <div class="grid-3">
      ${items.map(p => {
        const m = p.metrics;
        const isFocused = String(state.selectedPopId) === String(p.id);
        const rateW = Math.max(0, Math.min(100, Number(m.collection_rate || 0)));
        const suspPart = Number(m.customers_suspended || 0) > 0 ? ` • ${m.customers_suspended} cuti` : '';
        return `
          <div class="card" style="${isFocused ? 'border-color:var(--accent);box-shadow:var(--shadow-glow);' : ''}">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:10px;">
              <div>
                <div class="mono" style="color:var(--accent);font-weight:800;">${esc(p.code)}</div>
                <h3 style="margin:2px 0 0;font-size:16px;">${esc(p.name)}</h3>
                <div class="text-muted" style="font-size:12px;">📍 ${esc(p.city)} • PIC: ${esc(p.pic_name || '-')}</div>
              </div>
              ${statusBadge(p.status)}
            </div>

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;padding:11px 12px;border-radius:12px;background:var(--bg-elevated);margin-bottom:12px;font-size:12px;">
              <div><div class="text-muted" style="font-size:10.5px;">MRR POP</div><b class="mono" style="font-size:13.5px;">${fmtRp(m.mrr)}</b></div>
              <div><div class="text-muted" style="font-size:10.5px;">NET PROFIT</div><b class="mono" style="font-size:13.5px;color:${m.net_profit_month >= 0 ? 'var(--emerald)' : 'var(--rose)'};">${fmtRp(m.net_profit_month)}</b></div>
              <div><div class="text-muted" style="font-size:10.5px;">PELANGGAN</div><b>${m.customers_active} Aktif</b> <span class="text-muted">(${m.customers_isolated} isolir${suspPart})</span></div>
              <div><div class="text-muted" style="font-size:10.5px;">TRAFIK LIVE</div><b class="mono" style="color:var(--accent);">↓ ${m.rx_mbps}M</b></div>
            </div>

            <div style="margin-bottom:10px;">
              <div style="display:flex;justify-content:space-between;font-size:11.5px;margin-bottom:3px;">
                <span>Collection Rate (${esc(d.period)})</span><b>${m.billed_month > 0 ? `${m.collection_rate}%` : 'Belum ada tagihan'}</b>
              </div>
              <div class="progress-track"><div class="progress-fill" style="width:${rateW}%;background:var(--emerald);"></div></div>
            </div>

            <div class="text-secondary" style="font-size:11.5px;margin-bottom:12px;">
              <div>Uplink: <b>${esc(p.uplink_provider)}</b> (${p.backbone_gbps}G)</div>
              <div>Infra: <b>${m.routers_count} Router</b> • <b>${m.odps_count} ODP</b> • Avg ${m.avg_rx_dbm !== null ? opticalBadge(m.avg_rx_dbm) : '<span class="text-muted">-</span>'} • ${m.open_tickets} Tiket</div>
            </div>

            <div style="display:flex;gap:8px;">
              <button class="btn ${isFocused ? 'btn-emerald' : 'btn-primary'} btn-sm" style="flex:1;" onclick="App.setGlobalPop('${isFocused ? '' : p.id}')">
                ${isFocused ? '✓ Sedang Difokuskan (Klik Reset)' : '🎯 Fokus ke POP Ini'}
              </button>
              ${canManage ? `<button class="btn btn-ghost btn-sm" onclick="Views.openPopModalById(${p.id})">Edit</button>` : ''}
            </div>
          </div>
        `;
      }).join('')}
    </div>

    <div class="card">
      <div class="card-header"><h3 class="card-title">Laporan Perbandingan Kinerja &amp; Laba Rugi Antar-POP (${esc(d.period)})</h3></div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>POP / Kota</th><th>Pelanggan</th><th>Infra</th><th class="text-right">MRR</th><th class="text-right">Terkumpul</th><th class="text-right">Pengeluaran</th><th class="text-right">Net Profit</th></tr></thead>
          <tbody>
            ${items.map(p => {
              const m = p.metrics;
              return `
                <tr>
                  <td><div style="font-weight:700;">${esc(p.code)} — ${esc(p.name)}</div><div class="text-muted" style="font-size:11.5px;">${esc(p.city)} • ${esc(p.pic_name || '-')}</div></td>
                  <td><b>${m.customers_active}/${m.customers_total}</b> <span class="badge badge-success">${m.sessions_online} On</span></td>
                  <td class="mono" style="font-size:12px;">${m.routers_count} Rtr • ${m.odps_count} ODP</td>
                  <td class="text-right mono">${fmtRp(m.mrr)}</td>
                  <td class="text-right mono" style="color:var(--emerald);font-weight:700;">${fmtRp(m.collected_month)} (${m.collection_rate}%)</td>
                  <td class="text-right mono" style="color:var(--rose);">${fmtRp(m.expense_month)}</td>
                  <td class="text-right mono" style="font-weight:800;color:${m.net_profit_month >= 0 ? 'var(--gold)' : 'var(--rose)'};">${fmtRp(m.net_profit_month)}</td>
                </tr>
              `;
            }).join('')}
          </tbody>
        </table>
      </div>
    </div>
  `;
}

function changePopPeriod(val) {
  _popPeriod = /^\d{4}-\d{2}$/.test(String(val || '')) ? String(val) : '';
  navigate('pops');
}

function openPopModal(existing = null) {
  const p = existing || {};
  const st = (p.status || 'online').toLowerCase();
  openModal(p.id ? `Edit POP — ${p.code}` : 'Tambah POP / Cabang Baru', `
    <form id="popForm">
      <input type="hidden" name="id" value="${p.id || ''}">
      <div class="form-grid">
        <div class="form-group"><label class="form-label">Kode POP *</label><input class="input mono" name="code" required value="${esc(p.code || '')}" placeholder="POP-SBY01"></div>
        <div class="form-group"><label class="form-label">Kota / Wilayah *</label><input class="input" name="city" required value="${esc(p.city || '')}" placeholder="Surabaya"></div>
        <div class="form-group"><label class="form-label">Nama POP / Cabang *</label><input class="input" name="name" required value="${esc(p.name || '')}" placeholder="POP Gubeng Surabaya Timur"></div>
        <div class="form-group">
          <label class="form-label">Status Operasional POP</label>
          <select class="input" name="status">
            <option value="online" ${st === 'online' ? 'selected' : ''}>🟢 Online / Aktif</option>
            <option value="maintenance" ${st === 'maintenance' ? 'selected' : ''}>🟡 Maintenance</option>
            <option value="offline" ${st === 'offline' ? 'selected' : ''}>🔴 Offline / Nonaktif</option>
          </select>
        </div>
        <div class="form-group"><label class="form-label">PIC / Kepala Cabang</label><input class="input" name="pic_name" value="${esc(p.pic_name || '')}"></div>
        <div class="form-group"><label class="form-label">No HP PIC</label><input class="input mono" name="pic_phone" value="${esc(p.pic_phone || '')}"></div>
        <div class="form-group"><label class="form-label">Provider Uplink</label><input class="input" name="uplink_provider" value="${esc(p.uplink_provider || 'Metro-E + IIX')}"></div>
        <div class="form-group"><label class="form-label">Kapasitas Backbone (Gbps)</label><input class="input" type="number" min="1" max="10000" name="backbone_gbps" value="${p.backbone_gbps || 5}"></div>
        <div class="form-group full"><label class="form-label">Alamat POP / Data Center</label><input class="input" name="address" value="${esc(p.address || '')}"></div>
      </div>
      <div style="display:flex;justify-content:${p.id ? 'space-between' : 'flex-end'};gap:10px;align-items:center;">
        ${p.id ? `<button type="button" class="btn btn-danger btn-sm" onclick="Views.deletePop(${p.id}, '${escJs(p.code || '')}')">🗑 Hapus POP</button>` : ''}
        <div style="display:flex;gap:10px;">
          <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
          <button type="submit" class="btn btn-primary">Simpan POP</button>
        </div>
      </div>
    </form>
  `);
  document.getElementById('popForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('pop_save', { method: 'POST', body: Object.fromEntries(new FormData(e.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      await window.App.prefetchReferenceData();
      navigate('pops');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function deletePop(id, code = '') {
  if (!confirm(`Yakin ingin menghapus POP ${code || '#' + id}? POP yang masih memiliki pelanggan/router/ODP/transaksi akan otomatis ditolak.`)) return;
  try {
    const res = await api('pop_delete', { method: 'POST', params: { id }, body: { id } });
    closeModal();
    if (String(state.selectedPopId) === String(id)) {
      await window.App.setGlobalPop('');
    }
    toast(res.message || 'POP berhasil dihapus.', 'success');
    await window.App.prefetchReferenceData();
    navigate('pops');
  } catch (err) { toast(err.message, 'error'); }
}

function openCreatePgTxModalCached() {
  openCreatePgTxModal(window._pgUnpaidCache || [], window._pgChannelsCache || []);
}
function openPopModalById(id) {
  const p = (state.cache.pops || []).find(x => Number(x.id) === Number(id));
  if (p) openPopModal(p);
}

export const exportsMap = {
  finance,
  whatsapp,
  gateway,
  pops,
  changePopPeriod,
  openExpenseModal,
  quickSendWa,
  broadcastUnpaidWa,
  toggleWaConfigPanel,
  saveWaTemplate,
  switchPgTab,
  openCreatePgTxModal,
  openCreatePgTxModalCached,
  simulatePgPaid,
  savePgChannel,
  openPopModal,
  openPopModalById,
  deletePop,
};
