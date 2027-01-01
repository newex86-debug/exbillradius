/**
 * VizBill — Penjualan Voucher (Reseller & Kantor / System POS Center)
 */
import { api, fmtRp, esc, escJs, toast, openModal, closeModal, isFinFilterOpen, renderFinFilterToggle, renderFinKpis } from './shared.js?v=12.19';

let _vsTab = 'all';
let _vsFilters = {
  period: new Date().toISOString().slice(0, 7),
  date_from: '',
  date_to: '',
  channel: 'all',
  package_id: 'all',
  reseller_id: 'all',
  status: 'all',
  q: '',
};
let _vsCache = {};

const CH_BADGE = {
  kantor_cash:         { lbl: '🏢 Kasir Tunai',        cls: 'badge-success' },
  kantor_transfer:     { lbl: '🏦 Transfer Kantor',    cls: 'badge-info' },
  kantor_qris:         { lbl: '📱 QRIS Kantor',        cls: 'badge-info' },
  system_portal:       { lbl: '⚙️ System / Portal',    cls: 'badge-purple' },
  kasbon_kantor:       { lbl: '📝 Kasbon Kantor',      cls: 'badge-warning' },
  reseller_saldo:      { lbl: '💳 Reseller Saldo',     cls: 'badge-info' },
  reseller_tunai:      { lbl: '💵 Reseller Tunai',     cls: 'badge-success' },
  reseller_kasbon:     { lbl: '📋 Reseller Kasbon',    cls: 'badge-warning' },
  reseller_konsinyasi: { lbl: '🤝 Konsinyasi',         cls: 'badge-purple' },
};

function channelBadge(key, fallback) {
  const m = CH_BADGE[key];
  if (!m) return `<span class="badge badge-muted" style="font-size:10px;">${esc(fallback || key)}</span>`;
  return `<span class="badge ${m.cls}" style="font-size:10px;">${m.lbl}</span>`;
}

function renderOfficeRows(items) {
  if (!items.length) {
    return '<tr><td colspan="6" class="text-center text-muted" style="padding:32px;">Belum ada penjualan Kantor / System pada periode &amp; filter ini.</td></tr>';
  }
  return items.map(v => {
    const isSep = v.user_mode === 'separate' && v.password && v.password !== v.code;
    const credCopy = isSep ? `User: ${v.code} | Pass: ${v.password}` : String(v.code || '');
    const rawSt = String(v.status || 'unused').toLowerCase();
    const stBadge = v.is_live_session
      ? '<span class="badge badge-success">● ONLINE</span>'
      : (rawSt === 'active' || rawSt === 'used'
        ? '<span class="badge badge-info">TERJUAL / AKTIF</span>'
        : (rawSt === 'expired'
          ? '<span class="badge badge-muted">KADALUARSA</span>'
          : (rawSt === 'disabled' || rawSt === 'blocked'
            ? '<span class="badge badge-danger">DIBLOKIR</span>'
            : '<span class="badge badge-muted">SIAP JUAL</span>')));
    const canVoid = !v.is_live_session && !['used', 'expired'].includes(rawSt);
    return `
      <tr>
        <td>
          <div class="mono" style="font-size:11.5px;font-weight:600;">${esc(String(v.eff_date || '-').slice(0, 16))}</div>
          <div class="text-muted mono" style="font-size:10px;">${esc(v.batch_code)}</div>
        </td>
        <td>
          <div style="display:flex;align-items:center;gap:5px;">
            <b class="mono" style="font-size:13px;color:var(--accent);">${esc(v.code)}</b>
            <button type="button" class="btn btn-ghost btn-sm" style="padding:0 5px;font-size:10px;" onclick="Views.copyCode('${escJs(credCopy)}')" title="Salin Kredensial">📋</button>
          </div>
          <div style="margin-top:3px;">${stBadge}</div>
        </td>
        <td>
          <div>${channelBadge(v.channel_key, v.channel_label)}</div>
          <div class="text-muted" style="font-size:10.5px;margin-top:3px;">Petugas: <b>${esc(v.sold_by || 'System Portal')}</b></div>
        </td>
        <td>
          <div style="font-weight:600;font-size:12px;">${esc(v.buyer_name || 'Pembeli Umum / Retail')}</div>
          ${v.buyer_phone ? `<div class="mono text-muted" style="font-size:10.5px;">📱 ${esc(v.buyer_phone)}</div>` : '<div class="text-muted" style="font-size:10px;">Tanpa No. WA</div>'}
        </td>
        <td>
          <div style="font-weight:700;font-size:12px;">${esc(v.package_name || v.profile_name)}</div>
          <div style="display:flex;align-items:center;gap:6px;margin-top:3px;">
            <b class="mono">${fmtRp(v.price)}</b>
            <span class="badge ${v.is_paid ? 'badge-success' : 'badge-warning'}" style="font-size:9.5px;">${v.is_paid ? 'Lunas' : 'Kasbon'}</span>
          </div>
        </td>
        <td class="text-right" style="white-space:nowrap;">
          <div style="display:inline-flex;gap:4px;flex-wrap:wrap;justify-content:flex-end;">
            ${(!v.is_paid || v.status === 'unused') ? `<button type="button" class="btn btn-emerald btn-sm" onclick="Views.confirmOfficeVoucherSale(${v.id}, '${escJs(v.code)}')" title="Konfirmasi Terjual &amp; Lunas">✅ Lunas</button>` : ''}
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openSendVoucherSaleWaModal(${v.id}, '${escJs(v.code)}', '${escJs(v.buyer_phone || '')}')" title="Kirim via WhatsApp">💬 WA</button>
            <a class="btn btn-ghost btn-sm" href="print.php?type=vouchers&ids=${v.id}&cols=3" target="_blank" title="Cetak Struk / Kartu">🖨️</a>
            ${canVoid ? `<button type="button" class="btn btn-ghost btn-sm" style="color:var(--rose);" onclick="Views.voidOfficeVoucherSale(${v.id}, '${escJs(v.code)}')" title="Retur / Batalkan ke Stok">↩</button>` : ''}
          </div>
        </td>
      </tr>`;
  }).join('');
}

function renderResellerRows(batches) {
  if (!batches.length) {
    return '<tr><td colspan="6" class="text-center text-muted" style="padding:32px;">Belum ada penjualan batch Reseller pada periode &amp; filter ini.</td></tr>';
  }
  return batches.map(b => {
    const pct = Number(b.sell_through_pct || 0);
    return `
      <tr>
        <td>
          <div class="mono" style="font-size:11.5px;font-weight:700;color:var(--accent);cursor:pointer;" onclick="Views.openResellerSaleBatchDetail('${escJs(b.batch_code)}')">${esc(b.batch_code)}</div>
          <div class="text-muted mono" style="font-size:10.5px;margin-top:2px;">${esc(String(b.created_at || '-').slice(0, 16))}</div>
        </td>
        <td>
          <div style="font-weight:700;font-size:12.5px;">🏪 ${esc(b.reseller_name)}</div>
          <div style="margin-top:3px;">${channelBadge(b.channel_key, b.channel_label)}</div>
        </td>
        <td>
          <div style="font-weight:600;font-size:12px;">${esc(b.package_name)}</div>
          <div style="display:flex;justify-content:space-between;font-size:10.5px;margin-top:3px;max-width:170px;">
            <span>Terjual <b>${b.qty_sold}</b>/${b.qty_total} lbr</span>
            <span>${pct}%</span>
          </div>
          <div style="height:4px;max-width:170px;background:var(--bg-elevated);border-radius:3px;overflow:hidden;margin-top:2px;">
            <div style="width:${Math.min(100, pct)}%;height:100%;background:var(--emerald);"></div>
          </div>
        </td>
        <td>
          <div class="mono" style="font-size:11.5px;">Jual: <b>${fmtRp(b.gross_total)}</b></div>
          <div class="mono text-muted" style="font-size:10.5px;">Komisi (${b.commission_pct}%): -${fmtRp(b.commission_total)}</div>
          <div class="mono" style="font-size:12px;font-weight:700;color:var(--accent);">Net ISP: ${fmtRp(b.net_total)}</div>
        </td>
        <td>
          ${b.is_paid
            ? `<span class="badge badge-success">✓ Lunas (${fmtRp(b.paid_amount)})</span>`
            : `<span class="badge badge-warning">⏳ Sisa ${fmtRp(b.remaining_debt)}</span>${b.bill_no ? `<div class="mono text-muted" style="font-size:10px;margin-top:2px;">${esc(b.bill_no)} • JT ${esc(b.due_date || '-')}</div>` : ''}`}
        </td>
        <td class="text-right" style="white-space:nowrap;">
          <div style="display:inline-flex;gap:4px;flex-wrap:wrap;justify-content:flex-end;">
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openResellerSaleBatchDetail('${escJs(b.batch_code)}')" title="Detail Kode Voucher Batch">🔍 Detail</button>
            <a class="btn btn-ghost btn-sm" href="print.php?type=vouchers&batch=${encodeURIComponent(b.batch_code)}&cols=4" target="_blank" title="Cetak Kartu Voucher">🖨️ Cetak</a>
            ${!b.is_paid ? `<button type="button" class="btn btn-emerald btn-sm" onclick="App.navigate('reseller_billing')" title="Terima Pembayaran Kasbon/Konsinyasi">💵 Tagih</button>` : ''}
          </div>
        </td>
      </tr>`;
  }).join('');
}

export async function voucher_sales(el, forcedTab = null) {
  if (forcedTab) _vsTab = forcedTab;
  const res = await api('voucher_sales', {
    params: {
      tab: _vsTab,
      period: _vsFilters.period,
      date_from: _vsFilters.date_from,
      date_to: _vsFilters.date_to,
      channel: _vsFilters.channel,
      package_id: _vsFilters.package_id,
      reseller_id: _vsFilters.reseller_id,
      status: _vsFilters.status,
      q: _vsFilters.q,
    },
  });

  const d = res.data || {};
  _vsCache = d;
  const s = d.summary || {};
  const officeItems = d.office_items || [];
  const resellerBatches = d.reseller_batches || [];
  const periods = d.periods || [];
  const pkgDrop = d.packages_dropdown || [];
  const resellers = d.resellers || [];
  const scorecard = d.reseller_scorecard || [];
  const pkgScore = d.package_scorecard || [];
  const daily = d.daily_series || [];

  const sbBadge = document.getElementById('badgeVoucherSalesToday');
  if (sbBadge) {
    const tc = Number(s.today_count || 0);
    sbBadge.textContent = tc > 0 ? `${tc}` : 'POS';
    sbBadge.style.display = 'inline-flex';
  }

  const maxDaily = Math.max(1, ...daily.map(x => Number(x.office_gross || 0) + Number(x.reseller_gross || 0)));
  const csvParams = new URLSearchParams({
    action: 'voucher_sales_csv',
    tab: _vsTab,
    period: _vsFilters.period,
    date_from: _vsFilters.date_from,
    date_to: _vsFilters.date_to,
    channel: _vsFilters.channel,
    package_id: _vsFilters.package_id,
    reseller_id: _vsFilters.reseller_id,
    status: _vsFilters.status,
    q: _vsFilters.q,
  }).toString();

  const activeVsCnt = [
    _vsFilters.channel !== 'all',
    _vsFilters.reseller_id !== 'all',
    _vsFilters.status !== 'all',
  ].filter(Boolean).length;
  const vsFilterOpen = isFinFilterOpen('vs');

  const totalGenPkg = pkgScore.reduce((a, p) => a + Number(p.qty_generated || 0), 0);
  const totalSoldQty = Number(s.total_qty_sold || 0);
  const totalActivatedPkg = pkgScore.reduce((a, p) => a + Number(p.qty_activated ?? 0), 0);
  const totalStockPkg = pkgScore.reduce((a, p) => a + Number(p.qty_stock || 0), 0);
  const sellPct = totalGenPkg > 0 ? ((totalSoldQty / totalGenPkg) * 100).toFixed(1) : '0.0';
  const actPct = totalGenPkg > 0 ? ((totalActivatedPkg / totalGenPkg) * 100).toFixed(1) : '0.0';
  const konsUnpaidAmt = Number(s.konsinyasi_unpaid_amt || 0);
  const konsUnpaidQty = Number(s.konsinyasi_unpaid_qty || 0);

  el.innerHTML = `
    <div class="fin-page">
      <div class="ex-kpi-row ex-kpi-5">
        <div class="ex-kpi-card is-active" style="--ex-accent:#4f46e5;" onclick="Views.switchVoucherSalesTab('all')">
          <div>
            <div class="ex-kpi-lbl">VOUCHER TERJUAL</div>
            <div class="ex-kpi-val">${totalSoldQty} <span style="font-size:11px;font-weight:700;" class="text-muted">pcs</span></div>
            <div class="ex-kpi-sub">Gen: ${totalGenPkg} • Pakai: ${totalActivatedPkg} (${actPct}%)</div>
          </div>
          <span class="badge badge-info inv-tag-xs">${sellPct}%</span>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#10b981;" onclick="Views.switchVoucherSalesTab('office')">
          <div>
            <div class="ex-kpi-lbl">OMZET TERJUAL</div>
            <div class="ex-kpi-val" style="color:var(--emerald);">${fmtRp(s.total_gross || 0)}</div>
            <div class="ex-kpi-sub">Potensi: ${fmtRp(Number(s.total_gross || 0) + Number(s.office_stock_value || 0))}</div>
          </div>
          <div class="ex-kpi-ico">📈</div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#0284c7;" onclick="Views.switchVoucherSalesTab('reseller')">
          <div>
            <div class="ex-kpi-lbl">MODAL ISP</div>
            <div class="ex-kpi-val" style="color:#0284c7;">${fmtRp(s.total_net_isp || 0)}</div>
            <div class="ex-kpi-sub">Setor: ${fmtRp(s.total_cash_in || 0)}</div>
          </div>
          <div class="ex-kpi-ico">🏛️</div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#d97706;">
          <div>
            <div class="ex-kpi-lbl">LABA RESELLER</div>
            <div class="ex-kpi-val" style="color:#d97706;">${fmtRp(s.total_commission || 0)}</div>
            <div class="ex-kpi-sub">Aktif: ${resellers.length} mitra</div>
          </div>
          <div class="ex-kpi-ico">💰</div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#7c3aed;">
          <div>
            <div class="ex-kpi-lbl">SISA STOK</div>
            <div class="ex-kpi-val" style="color:#7c3aed;">${Number(s.office_stock_ready || 0)} <span style="font-size:11px;font-weight:700;" class="text-muted">ktr</span></div>
            <div class="ex-kpi-sub">Unused total: ${totalStockPkg} • Kasbon: ${fmtRp(s.total_unpaid || 0)}</div>
          </div>
          <div class="ex-kpi-ico">📦</div>
        </div>
      </div>

      ${konsUnpaidAmt > 0 ? `
      <div class="ex-alert-box" style="margin-bottom:12px;border-color:rgba(217,119,6,0.35);background:rgba(245,158,11,0.06);">
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <span>🤝</span>
          <b>Konsinyasi Belum Disetor ke ISP:</b>
          <span class="badge" style="background:#0f172a;color:#fff;">${fmtRp(konsUnpaidAmt)}</span>
          <span class="mono" style="color:#b45309;font-weight:700;">(${konsUnpaidQty} voucher terjual)</span>
        </div>
        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="App.navigate('reseller_billing')">Klik <b>Penagihan / Terima Setoran</b> →</button>
      </div>` : ''}

      <div class="ex-filter-bar">
        <div class="ex-search-wrap">
          <span class="ex-search-ico">🔍</span>
          <input id="vsQueryInp" class="input" value="${esc(_vsFilters.q)}" placeholder="Cari nama reseller / batch / pembeli / no WA..." onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyVoucherSalesFilters();}">
        </div>
        ${renderFinFilterToggle('vs', 'vsFilterPanel', 'vsFilterToggleBtn', 'vsQuickResetBtn', activeVsCnt, 'Views.resetVoucherSalesFilters()')}
        <button type="button" class="btn btn-sm" style="background:#0f172a;color:#fff;" onclick="Views.applyVoucherSalesFilters()">Terapkan</button>
        <button type="button" class="btn btn-primary btn-sm" onclick="Views.openOfficeVoucherPosModal()">🏢 + Jual Kantor</button>
        <button type="button" class="btn btn-emerald btn-sm" onclick="Views.openResellerOrderPosModal()">🏪 + Order Reseller</button>
        <a class="btn btn-ghost btn-sm" href="api.php?${csvParams}" target="_blank">⬇ CSV</a>
      </div>

      <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px;">
        <button type="button" class="btn ${_vsTab === 'all' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchVoucherSalesTab('all')">Ringkasan &amp; Profil (${pkgScore.length})</button>
        <button type="button" class="btn ${_vsTab === 'office' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchVoucherSalesTab('office')">Kantor / System (${officeItems.length})</button>
        <button type="button" class="btn ${_vsTab === 'reseller' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchVoucherSalesTab('reseller')">Penjualan Reseller (${resellerBatches.length})</button>
      </div>

      <div id="vsFilterPanel" class="fin-filter-panel ${vsFilterOpen ? '' : 'is-hidden'}" style="margin-bottom:12px;">
        <div class="fin-filter-grid">
          <div>
            <label class="fin-filter-lbl">Periode Bulan</label>
            <select id="vsPeriodSel" class="input" onchange="Views.applyVoucherSalesFilters()">
              <option value="all" ${_vsFilters.period === 'all' ? 'selected' : ''}>Semua Periode</option>
              ${periods.map(p => `<option value="${esc(p)}" ${_vsFilters.period === p ? 'selected' : ''}>${esc(p)}</option>`).join('')}
            </select>
          </div>
          <div>
            <label class="fin-filter-lbl">Channel Penjualan</label>
            <select id="vsChannelSel" class="input" onchange="Views.applyVoucherSalesFilters()">
              <option value="all">Semua Channel</option>
              <optgroup label="Kantor &amp; System">
                <option value="kantor_cash" ${_vsFilters.channel === 'kantor_cash' ? 'selected' : ''}>Kantor • Kasir Tunai</option>
                <option value="kantor_transfer" ${_vsFilters.channel === 'kantor_transfer' ? 'selected' : ''}>Kantor • Transfer Bank</option>
                <option value="kantor_qris" ${_vsFilters.channel === 'kantor_qris' ? 'selected' : ''}>Kantor • QRIS</option>
                <option value="system_portal" ${_vsFilters.channel === 'system_portal' ? 'selected' : ''}>System / Portal Hotspot</option>
                <option value="kasbon_kantor" ${_vsFilters.channel === 'kasbon_kantor' ? 'selected' : ''}>Kantor • Kasbon Internal</option>
              </optgroup>
              <optgroup label="Reseller / Mitra">
                <option value="reseller_saldo" ${_vsFilters.channel === 'reseller_saldo' ? 'selected' : ''}>Reseller • Saldo Deposit</option>
                <option value="reseller_tunai" ${_vsFilters.channel === 'reseller_tunai' ? 'selected' : ''}>Reseller • Tunai Kasir</option>
                <option value="reseller_kasbon" ${_vsFilters.channel === 'reseller_kasbon' ? 'selected' : ''}>Reseller • Kasbon</option>
                <option value="reseller_konsinyasi" ${_vsFilters.channel === 'reseller_konsinyasi' ? 'selected' : ''}>Reseller • Konsinyasi</option>
              </optgroup>
            </select>
          </div>
          <div>
            <label class="fin-filter-lbl">Mitra Reseller</label>
            <select id="vsResSel" class="input" onchange="Views.applyVoucherSalesFilters()">
              <option value="all">Semua Mitra</option>
              ${resellers.map(r => `<option value="${r.id}" ${String(_vsFilters.reseller_id) === String(r.id) ? 'selected' : ''}>${esc(r.name)}</option>`).join('')}
            </select>
          </div>
          <div>
            <label class="fin-filter-lbl">Status Penjualan</label>
            <select id="vsStatusSel" class="input" onchange="Views.applyVoucherSalesFilters()">
              <option value="all" ${_vsFilters.status === 'all' ? 'selected' : ''}>Semua Status</option>
              <option value="sold" ${_vsFilters.status === 'sold' ? 'selected' : ''}>Sudah Terjual / Aktif</option>
              <option value="unpaid" ${_vsFilters.status === 'unpaid' ? 'selected' : ''}>Belum Lunas / Kasbon</option>
              <option value="unused" ${_vsFilters.status === 'unused' ? 'selected' : ''}>Ada Sisa Stok (Unused)</option>
            </select>
          </div>
        </div>
        <div style="display:flex;justify-content:flex-end;gap:6px;">
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyVoucherSalesFilters()">Terapkan</button>
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetVoucherSalesFilters()">↺ Reset</button>
        </div>
      </div>

      ${_vsTab === 'all' ? `
      <div class="card" style="padding:14px 16px;margin-bottom:12px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;flex-wrap:wrap;gap:6px;">
          <span class="ex-kpi-lbl" style="font-size:11px;">RINGKASAN PENJUALAN PER PROFIL PAKET</span>
          <span class="text-muted" style="font-size:11px;">${pkgScore.length} profil aktif</span>
        </div>
        <div class="ex-pkg-grid">
          ${pkgScore.length ? pkgScore.map(pk => `
            <div class="ex-pkg-card">
              <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;">
                <b style="font-size:12.5px;">${esc(pk.package_name)}</b>
                ${pk.duration_label ? `<span class="badge badge-muted mono inv-tag-xs">${esc(pk.duration_label)}</span>` : ''}
              </div>
              <div class="ex-pkg-metrics">
                <div class="ex-pkg-metric-cell" style="background:var(--bg-elevated);color:var(--text-primary);">
                  <div class="text-muted" style="font-size:9px;">GEN</div>
                  <div class="mono" style="font-size:12px;">${Number(pk.qty_generated || 0)}</div>
                </div>
                <div class="ex-pkg-metric-cell" style="background:rgba(16,185,129,0.1);color:#047857;">
                  <div style="font-size:9px;">TERJUAL</div>
                  <div class="mono" style="font-size:12px;">${Number(pk.qty_sold || 0)}</div>
                </div>
                <div class="ex-pkg-metric-cell" style="background:rgba(139,92,246,0.1);color:#6d28d9;">
                  <div style="font-size:9px;">STOK</div>
                  <div class="mono" style="font-size:12px;">${Number(pk.qty_stock || 0)}</div>
                </div>
              </div>
              <div style="display:flex;justify-content:space-between;font-size:11px;margin-top:4px;">
                <span>Omzet: <b class="mono" style="color:var(--emerald);">${fmtRp(pk.gross_total)}</b></span>
                <span class="text-muted">Dipakai: <b class="mono">${Number(pk.qty_activated || 0)}</b> lbr</span>
              </div>
              <div style="display:flex;justify-content:space-between;font-size:11px;margin-top:2px;">
                <span style="color:#4f46e5;">Setor ke ISP: <b class="mono">${fmtRp(pk.net_total)}</b></span>
                <span style="color:#d97706;">Laba: <b class="mono">${fmtRp(pk.commission_total)}</b></span>
              </div>
            </div>
          `).join('') : '<div class="text-muted" style="grid-column:1/-1;text-align:center;padding:24px;">Belum ada penjualan voucher pada filter ini.</div>'}
        </div>
      </div>` : ''}

      <!-- MAIN WORKSPACE -->
      <div class="card" style="padding:14px 16px;">

        ${_vsTab === 'all' ? `
          <div style="padding:14px 16px;display:flex;flex-direction:column;gap:16px;">
            ${daily.length ? `
            <div style="padding:12px 14px;border-radius:12px;border:1px solid var(--border);background:var(--bg-elevated);">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
                <b style="font-size:12.5px;">Tren Penjualan Harian (Kantor/System vs Reseller)</b>
                <div style="font-size:11px;display:flex;gap:12px;">
                  <span><span style="display:inline-block;width:9px;height:9px;border-radius:2px;background:var(--emerald);margin-right:4px;"></span>Kantor/System</span>
                  <span><span style="display:inline-block;width:9px;height:9px;border-radius:2px;background:#6d28d9;margin-right:4px;"></span>Reseller</span>
                </div>
              </div>
              <div style="display:flex;align-items:flex-end;gap:14px;overflow-x:auto;height:96px;padding:4px 2px 2px;">
                ${daily.map(x => {
                  const oH = Number(x.office_gross || 0) > 0 ? Math.max(4, Math.round((Number(x.office_gross || 0) / maxDaily) * 70)) : 2;
                  const rH = Number(x.reseller_gross || 0) > 0 ? Math.max(4, Math.round((Number(x.reseller_gross || 0) / maxDaily) * 70)) : 2;
                  const dtLbl = String(x.date || '').length >= 10 ? `${String(x.date).slice(8, 10)}/${String(x.date).slice(5, 7)}` : String(x.date || '');
                  return `
                    <div style="display:flex;flex-direction:column;align-items:center;gap:4px;min-width:34px;" title="${esc(x.date)}: Kantor ${fmtRp(x.office_gross)} • Reseller ${fmtRp(x.reseller_gross)}">
                      <div style="display:flex;align-items:flex-end;gap:3px;height:72px;">
                        <div style="width:11px;height:${oH}px;background:var(--emerald);border-radius:3px 3px 0 0;"></div>
                        <div style="width:11px;height:${rH}px;background:#6d28d9;border-radius:3px 3px 0 0;"></div>
                      </div>
                      <span class="mono text-muted" style="font-size:9.5px;">${esc(dtLbl)}</span>
                    </div>`;
                }).join('')}
              </div>
            </div>` : ''}

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:14px;">
              <div class="table-wrap" style="border:1px solid var(--border);border-radius:10px;padding:10px;">
                <h4 style="margin:0 0 8px 0;font-size:13px;">🏆 Leaderboard Penjualan Reseller (${scorecard.length})</h4>
                <table class="data-table" style="font-size:11.5px;">
                  <thead><tr><th>Reseller</th><th>Batch / Qty</th><th class="text-right">Gross</th><th class="text-right">Net / Piutang</th></tr></thead>
                  <tbody>
                    ${scorecard.length ? scorecard.slice(0, 8).map(sc => `
                      <tr style="cursor:pointer;" onclick="Views.filterSalesByReseller(${sc.reseller_id || 0})">
                        <td><b>${esc(sc.reseller_name)}</b><div class="text-muted mono" style="font-size:10px;">${esc(sc.reseller_code || '-')}</div></td>
                        <td class="mono">${sc.batches}x • ${sc.qty_total} lbr<div class="text-muted" style="font-size:10px;">Laku ${sc.qty_sold}</div></td>
                        <td class="text-right mono">${fmtRp(sc.gross_total)}<div class="text-muted" style="font-size:10px;">Kom: ${fmtRp(sc.commission_total)}</div></td>
                        <td class="text-right mono"><b>${fmtRp(sc.net_total)}</b>${sc.debt_total > 0 ? `<div style="color:var(--rose);font-size:10px;">Utang ${fmtRp(sc.debt_total)}</div>` : '<div style="color:var(--emerald);font-size:10px;">Lunas</div>'}</td>
                      </tr>
                    `).join('') : '<tr><td colspan="4" class="text-center text-muted">Belum ada data reseller.</td></tr>'}
                  </tbody>
                </table>
              </div>

              <div class="table-wrap" style="border:1px solid var(--border);border-radius:10px;padding:10px;">
                <h4 style="margin:0 0 8px 0;font-size:13px;">⚡ Penjualan per Profil Paket (${pkgScore.length})</h4>
                <table class="data-table" style="font-size:11.5px;">
                  <thead><tr><th>Paket</th><th class="text-right">Kantor/Sys</th><th class="text-right">Reseller</th><th class="text-right">Net ISP</th></tr></thead>
                  <tbody>
                    ${pkgScore.length ? pkgScore.slice(0, 8).map(pk => `
                      <tr>
                        <td><b>${esc(pk.package_name)}</b></td>
                        <td class="text-right mono">${pk.office_qty} lbr</td>
                        <td class="text-right mono">${pk.reseller_qty} lbr</td>
                        <td class="text-right mono"><b>${fmtRp(pk.net_total)}</b></td>
                      </tr>
                    `).join('') : '<tr><td colspan="4" class="text-center text-muted">Belum ada penjualan paket.</td></tr>'}
                  </tbody>
                </table>
              </div>
            </div>

            <div>
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                <h4 style="margin:0;">🏢 Transaksi Kantor / System Terbaru (${officeItems.length})</h4>
                <button type="button" class="btn btn-ghost btn-sm" onclick="Views.switchVoucherSalesTab('office')">Lihat Semua Kantor/System →</button>
              </div>
              <div class="table-wrap">
                <table class="data-table">
                  <thead><tr><th>TANGGAL</th><th>KODE VOUCHER</th><th>CHANNEL &amp; KASIR</th><th>PEMBELI</th><th>PAKET &amp; STATUS</th><th class="text-right">AKSI</th></tr></thead>
                  <tbody>${renderOfficeRows(officeItems.slice(0, 12))}</tbody>
                </table>
              </div>
            </div>

            <div>
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                <h4 style="margin:0;">🏪 Order &amp; Penjualan Reseller Terbaru (${resellerBatches.length})</h4>
                <button type="button" class="btn btn-ghost btn-sm" onclick="Views.switchVoucherSalesTab('reseller')">Lihat Semua Reseller →</button>
              </div>
              <div class="table-wrap">
                <table class="data-table">
                  <thead><tr><th>BATCH &amp; TANGGAL</th><th>RESELLER &amp; METODE</th><th>PAKET &amp; TERJUAL</th><th>GROSS / KOMISI / NET</th><th>PELUNASAN</th><th class="text-right">AKSI</th></tr></thead>
                  <tbody>${renderResellerRows(resellerBatches.slice(0, 12))}</tbody>
                </table>
              </div>
            </div>
          </div>
        ` : (_vsTab === 'office' ? `
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>TANGGAL</th><th>KODE VOUCHER</th><th>CHANNEL &amp; KASIR</th><th>PEMBELI</th><th>PAKET &amp; STATUS</th><th class="text-right">AKSI</th></tr></thead>
              <tbody>${renderOfficeRows(officeItems)}</tbody>
            </table>
          </div>
        ` : `
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>BATCH &amp; TANGGAL</th><th>RESELLER &amp; METODE</th><th>PAKET &amp; TERJUAL</th><th>GROSS / KOMISI / NET</th><th>PELUNASAN</th><th class="text-right">AKSI</th></tr></thead>
              <tbody>${renderResellerRows(resellerBatches)}</tbody>
            </table>
          </div>
        `)}
      </div>
    </div>
  `;
}

function switchVoucherSalesTab(tab) {
  _vsTab = tab;
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) voucher_sales(vc);
}

function applyVoucherSalesFilters() {
  _vsFilters = {
    ..._vsFilters,
    q: (document.getElementById('vsQueryInp')?.value || '').trim(),
    period: document.getElementById('vsPeriodSel')?.value || 'all',
    channel: document.getElementById('vsChannelSel')?.value || 'all',
    reseller_id: document.getElementById('vsResSel')?.value || 'all',
    status: document.getElementById('vsStatusSel')?.value || 'all',
  };
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) voucher_sales(vc);
}

function filterSalesByReseller(resellerId) {
  if (!resellerId) return;
  _vsFilters.reseller_id = String(resellerId);
  _vsTab = 'reseller';
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) voucher_sales(vc);
}

function resetVoucherSalesFilters() {
  _vsFilters = {
    period: new Date().toISOString().slice(0, 7),
    date_from: '',
    date_to: '',
    channel: 'all',
    package_id: 'all',
    reseller_id: 'all',
    status: 'all',
    q: '',
  };
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) voucher_sales(vc);
}

function openOfficeVoucherPosModal() {
  const pkgs = _vsCache.hotspot_packages || [];
  const routers = _vsCache.routers || [];
  const stockBatches = _vsCache.office_stock_batches || [];

  openModal('🏢 POS Penjualan Voucher Kantor / System', `
    <form id="vsOfficePosForm">
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Sumber Voucher</label>
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
            <label style="padding:9px 11px;border-radius:10px;border:1px solid var(--border);background:var(--bg-elevated);cursor:pointer;display:flex;align-items:center;gap:7px;">
              <input type="radio" name="stock_mode" value="generate" checked onchange="Views.toggleOfficePosMode('generate')">
              <span><b>Generate &amp; Jual Baru</b><div class="text-muted" style="font-size:10.5px;">Buat kode baru + aktifkan RADIUS</div></span>
            </label>
            <label style="padding:9px 11px;border-radius:10px;border:1px solid var(--border);background:var(--bg-elevated);cursor:pointer;display:flex;align-items:center;gap:7px;">
              <input type="radio" name="stock_mode" value="from_stock" onchange="Views.toggleOfficePosMode('from_stock')">
              <span><b>Ambil Stok Kantor (${Number(_vsCache.summary?.office_stock_ready || 0)})</b><div class="text-muted" style="font-size:10.5px;">Jual dari kartu tercetak (unused)</div></span>
            </label>
          </div>
        </div>

        <div id="vsGenPkgWrap" class="form-group">
          <label class="form-label">Paket Hotspot *</label>
          <select id="vsOffPkgSel" class="input" name="package_id" onchange="Views.syncOfficePosPrice()">
            ${pkgs.map(p => `<option value="${p.id}" data-price="${p.price}">${esc(p.name)} — ${fmtRp(p.price)}</option>`).join('')}
          </select>
        </div>

        <div id="vsStockBatchWrap" class="form-group" style="display:none;">
          <label class="form-label">Pilih Batch Stok Siap Jual</label>
          <select id="vsOffBatchSel" class="input" name="source_batch_code" onchange="Views.syncOfficePosPrice()">
            ${stockBatches.length ? stockBatches.map(b => `<option value="${esc(b.batch_code)}" data-price="${b.price}" data-qty="${b.unused_qty}">${esc(b.batch_code)} • ${esc(b.package_name)} (${b.unused_qty} lbr @ ${fmtRp(b.price)})</option>`).join('') : '<option value="" data-price="0" data-qty="0">Tidak ada stok siap jual</option>'}
          </select>
        </div>

        <div class="form-group">
          <label class="form-label">Jumlah (Qty)</label>
          <input id="vsOffQtyInp" type="number" class="input mono" name="qty" min="1" max="100" value="1" oninput="Views.syncOfficePosPrice()">
        </div>

        <div class="form-group">
          <label class="form-label">Channel &amp; Metode Bayar</label>
          <select class="input" name="sale_channel">
            <option value="kantor_cash">🏢 Kantor — Kasir Tunai (Masuk Kas)</option>
            <option value="kantor_transfer">🏦 Kantor — Transfer Bank (Masuk Bank)</option>
            <option value="kantor_qris">📱 Kantor — QRIS Kantor (Masuk Gateway)</option>
            <option value="system_portal">⚙️ System — Pembelian Portal Otomatis</option>
            <option value="kasbon_kantor">📝 Kantor — Kasbon / Bayar Nanti</option>
          </select>
        </div>

        <div id="vsGenRouterWrap" class="form-group">
          <label class="form-label">Router / NAS</label>
          <select class="input" name="router_id">
            <option value="">Semua Router / NAS</option>
            ${routers.map(r => `<option value="${r.id}">${esc(r.name)}</option>`).join('')}
          </select>
        </div>

        <div class="form-group">
          <label class="form-label">Nama Pembeli (Opsional)</label>
          <input class="input" name="buyer_name" placeholder="Nama pembeli / tamu">
        </div>
        <div class="form-group">
          <label class="form-label">No. WhatsApp Pembeli (Opsional)</label>
          <input class="input mono" name="buyer_phone" placeholder="0812... / 62812...">
        </div>

        <div id="vsOffTotalPreview" class="full" style="padding:10px 12px;border-radius:10px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.3);display:flex;flex-direction:row;justify-content:space-between;align-items:center;margin-bottom:8px;">
          <span style="font-size:12px;font-weight:600;">Total Tagihan Kasir / System:</span>
          <b id="vsOffTotalVal" class="mono" style="font-size:16px;color:var(--emerald);">${fmtRp(pkgs[0]?.price || 0)}</b>
        </div>
        <div id="vsOffStockWarn" class="full" style="display:none;padding:7px 10px;border-radius:8px;background:rgba(159,41,66,0.08);border:1px solid rgba(159,41,66,0.28);color:var(--rose);font-size:11.5px;margin-bottom:8px;"></div>

        <label class="full" style="display:flex;flex-direction:row;align-items:center;justify-content:flex-start;gap:8px;cursor:pointer;font-size:12px;margin:2px 0 6px;">
          <input type="checkbox" name="send_wa" value="1" checked style="width:auto;margin:0;">
          <span>💬 Kirim otomatis kode voucher ke WhatsApp pembeli (jika nomor diisi)</span>
        </label>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">✓ Proses Penjualan Kantor/System</button>
      </div>
    </form>
  `, 580);

  syncOfficePosPrice();
  document.getElementById('vsOfficePosForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    body.qty = Number(body.qty || 1);
    body.package_id = Number(body.package_id || 0);
    body.send_wa = fd.has('send_wa') ? 1 : 0;
    try {
      const res = await api('voucher_sales_office', { method: 'POST', body });
      closeModal();
      const d = res.data || {};
      const listHtml = (d.vouchers || []).slice(0, 10).map(v => `<div class="mono" style="font-size:12px;padding:3px 0;border-bottom:1px dashed var(--border);">Kode: <b>${esc(v.code)}</b> ${v.password !== v.code ? `| Pass: <b>${esc(v.password)}</b>` : ''} — ${fmtRp(v.price)}</div>`).join('');
      openModal('✅ Penjualan Kantor / System Berhasil', `
        <div style="margin-bottom:10px;font-size:12.5px;">Batch <b class="mono">${esc(d.batch_code)}</b> • Total <b>${fmtRp(d.total_amount)}</b> (${d.count} voucher).</div>
        <div style="max-height:200px;overflow:auto;padding:8px 10px;border-radius:8px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;">${listHtml}</div>
        <div style="display:flex;justify-content:flex-end;gap:8px;">
          <a class="btn btn-ghost" href="${esc(d.print_url)}" target="_blank">🖨️ Cetak Struk / Kartu</a>
          <button type="button" class="btn btn-primary" onclick="App.closeModal()">Selesai</button>
        </div>
      `, 480);
      const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
      if (vc) voucher_sales(vc, 'office');
    } catch (err) { toast(err.message, 'error'); }
  });
}

function toggleOfficePosMode(mode) {
  const isStock = mode === 'from_stock';
  const genPkg = document.getElementById('vsGenPkgWrap');
  const stkWrap = document.getElementById('vsStockBatchWrap');
  const genRtr = document.getElementById('vsGenRouterWrap');
  if (genPkg) genPkg.style.display = isStock ? 'none' : 'block';
  if (stkWrap) stkWrap.style.display = isStock ? 'block' : 'none';
  if (genRtr) genRtr.style.display = isStock ? 'none' : 'block';
  syncOfficePosPrice();
}

function syncOfficePosPrice() {
  const isStock = document.querySelector('#vsOfficePosForm input[name="stock_mode"]:checked')?.value === 'from_stock';
  const sel = document.getElementById(isStock ? 'vsOffBatchSel' : 'vsOffPkgSel');
  const opt = sel?.selectedOptions?.[0];
  const unit = Number(opt?.dataset?.price || 0);
  const avail = Number(opt?.dataset?.qty || 0);
  const qty = Math.max(1, Number(document.getElementById('vsOffQtyInp')?.value || 1));
  const out = document.getElementById('vsOffTotalVal');
  const warn = document.getElementById('vsOffStockWarn');
  if (out) out.textContent = fmtRp(unit * qty);
  if (warn) {
    if (isStock && (!opt?.value || avail <= 0)) {
      warn.style.display = 'block';
      warn.textContent = 'Stok voucher siap jual tidak tersedia. Gunakan mode Generate & Jual Baru.';
    } else if (isStock && qty > avail) {
      warn.style.display = 'block';
      warn.textContent = `Qty diminta (${qty}) melebihi stok tersedia (${avail} lbr) pada batch ini.`;
    } else {
      warn.style.display = 'none';
      warn.textContent = '';
    }
  }
}

function openResellerOrderPosModal() {
  const resellers = _vsCache.resellers || [];
  const pkgs = _vsCache.hotspot_packages || [];
  const routers = _vsCache.routers || [];

  openModal('🏪 Order & Penjualan Voucher ke Reseller', `
    <form id="vsResPosForm">
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Pilih Mitra Reseller *</label>
          <select id="vsResAgentSel" class="input" name="reseller_id" required onchange="Views.syncResellerPosCalc()">
            ${resellers.length ? resellers.map(r => {
              let rPkgs = [];
              if (Array.isArray(r.allowed_package_ids)) rPkgs = r.allowed_package_ids;
              else if (typeof r.allowed_package_ids === 'string' && r.allowed_package_ids.trim()) { try { rPkgs = JSON.parse(r.allowed_package_ids) || []; } catch (_) { rPkgs = []; } }
              return `<option value="${r.id}" data-bal="${r.balance}" data-cred="${r.credit_limit}" data-disc="${r.voucher_discount_pct}" data-scheme="${esc(r.voucher_payment_scheme || 'flexible')}" data-pkgs="${esc(JSON.stringify(rPkgs))}">${esc(r.name)} (${esc(r.code)}) — Saldo: ${fmtRp(r.balance)}</option>`;
            }).join('') : '<option value="">Belum ada Reseller aktif</option>'}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Paket Hotspot *</label>
          <select id="vsResPkgSel" class="input" name="package_id" onchange="Views.syncResellerPosCalc()">
            ${pkgs.map(p => `<option value="${p.id}" data-price="${p.price}" data-margin="${p.reseller_margin || 0}">${esc(p.name)} — ${fmtRp(p.price)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Jumlah Voucher (Qty)</label>
          <input id="vsResQtyInp" type="number" class="input mono" name="qty" min="1" max="500" value="20" oninput="Views.syncResellerPosCalc()">
        </div>
        <div class="form-group">
          <label class="form-label">Metode Bayar Reseller</label>
          <select id="vsResMethodSel" class="input" name="pay_method" onchange="document.getElementById('vsResDueWrap').style.display=(this.value==='kasbon'||this.value==='konsinyasi')?'block':'none';Views.syncResellerPosCalc();">
            <option value="saldo">💳 Potong Saldo Deposit Mitra</option>
            <option value="tunai">💵 Tunai Kasir Langsung</option>
            <option value="kasbon">📋 Kasbon Reseller (Tagih Nanti)</option>
            <option value="konsinyasi">🤝 Konsinyasi Titip Jual</option>
          </select>
        </div>
        <div id="vsResDueWrap" class="form-group" style="display:none;">
          <label class="form-label">Jatuh Tempo Tagihan</label>
          <input type="date" class="input" name="due_date" value="${new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10)}">
        </div>
        <div class="form-group">
          <label class="form-label">Router / NAS (Opsional)</label>
          <select class="input" name="router_id">
            <option value="">Semua Router / NAS</option>
            ${routers.map(r => `<option value="${r.id}">${esc(r.name)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Catatan Order</label>
          <input class="input" name="notes" placeholder="Catatan opsional">
        </div>
        <div class="full" style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12px;margin-bottom:8px;">
          <div style="display:flex;justify-content:space-between;"><span>Total Harga Jual (Gross):</span><b id="vsResGrossVal" class="mono">Rp 0</b></div>
          <div style="display:flex;justify-content:space-between;margin-top:3px;"><span>Komisi / Diskon Mitra (<span id="vsResDiscPct">0</span>%):</span><b id="vsResCommVal" class="mono" style="color:var(--emerald);">Rp 0</b></div>
          <div style="display:flex;justify-content:space-between;margin-top:5px;padding-top:5px;border-top:1px dashed var(--border);"><span><b>Net Tagihan / Potong Saldo ISP:</b></span><b id="vsResNetVal" class="mono" style="color:var(--accent);font-size:15px;">Rp 0</b></div>
          <div id="vsResBalInfo" style="margin-top:6px;font-size:11px;display:none;"></div>
        </div>
        <label class="full" style="display:flex;flex-direction:row;align-items:center;justify-content:flex-start;gap:8px;cursor:pointer;font-size:12px;margin:2px 0 6px;">
          <input type="checkbox" name="send_wa" value="1" checked style="width:auto;margin:0;">
          <span>💬 Kirim notifikasi batch &amp; tagihan ke WhatsApp Reseller</span>
        </label>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button id="vsResSubmitBtn" type="submit" class="btn btn-emerald">✓ Terbitkan Batch Reseller</button>
      </div>
    </form>
  `, 580);

  syncResellerPosCalc();
  document.getElementById('vsResPosForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    body.reseller_id = Number(body.reseller_id || 0);
    body.package_id = Number(body.package_id || 0);
    body.qty = Number(body.qty || 12);
    body.send_wa = fd.has('send_wa') ? 1 : 0;
    try {
      const res = await api('voucher_sales_reseller', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
      if (vc) voucher_sales(vc, 'reseller');
    } catch (err) { toast(err.message, 'error'); }
  });
}

function syncResellerPosCalc() {
  const agOpt = document.getElementById('vsResAgentSel')?.selectedOptions?.[0];
  const pkOpt = document.getElementById('vsResPkgSel')?.selectedOptions?.[0];
  const qty = Math.max(1, Number(document.getElementById('vsResQtyInp')?.value || 1));
  const unitPrice = Number(pkOpt?.dataset?.price || 0);
  const pkgMargin = Number(pkOpt?.dataset?.margin || 0);
  const agDisc = Number(agOpt?.dataset?.disc || 0);

  const gross = unitPrice * qty;
  const pct = (pkgMargin > 0 && unitPrice > 0) ? Math.min(60, Math.round((Math.min(unitPrice, pkgMargin) / unitPrice) * 10000) / 100) : agDisc;
  const comm = Math.round(gross * (pct / 100));
  const net = Math.max(0, gross - comm);

  const elG = document.getElementById('vsResGrossVal');
  const elP = document.getElementById('vsResDiscPct');
  const elC = document.getElementById('vsResCommVal');
  const elN = document.getElementById('vsResNetVal');
  if (elG) elG.textContent = fmtRp(gross);
  if (elP) elP.textContent = String(pct);
  if (elC) elC.textContent = fmtRp(comm);
  if (elN) elN.textContent = fmtRp(net);

  const balInfo = document.getElementById('vsResBalInfo');
  const methodSel = document.getElementById('vsResMethodSel');
  const dueWrap = document.getElementById('vsResDueWrap');
  const submitBtn = document.getElementById('vsResSubmitBtn');
  const scheme = String(agOpt?.dataset?.scheme || 'flexible');
  let allowedPkgs = [];
  try { allowedPkgs = JSON.parse(agOpt?.dataset?.pkgs || '[]') || []; } catch (_) { allowedPkgs = []; }
  const pkgDenied = Boolean(agOpt?.value) && allowedPkgs.length > 0 && !allowedPkgs.includes(Number(pkOpt?.value || 0));

  if (methodSel) {
    Array.from(methodSel.options).forEach(opt => {
      opt.disabled = Boolean(agOpt?.value) && scheme === 'konsinyasi' && opt.value !== 'konsinyasi';
    });
    if (agOpt?.value && scheme === 'konsinyasi' && methodSel.value !== 'konsinyasi') {
      methodSel.value = 'konsinyasi';
    }
  }
  const method = methodSel?.value || 'saldo';
  if (dueWrap) dueWrap.style.display = (method === 'kasbon' || method === 'konsinyasi') ? 'block' : 'none';

  const avail = Number(agOpt?.dataset?.bal || 0) + Number(agOpt?.dataset?.cred || 0);
  const saldoBlocked = Boolean(method === 'saldo' && agOpt?.value && net > avail + 0.01);
  if (submitBtn) submitBtn.disabled = Boolean(pkgDenied || saldoBlocked);

  if (balInfo) {
    if (pkgDenied) {
      balInfo.style.display = 'block';
      balInfo.style.color = 'var(--rose)';
      balInfo.textContent = '🔒 Mitra ini dibatasi paketnya dan tidak diizinkan mengambil paket hotspot yang dipilih.';
    } else if (saldoBlocked) {
      balInfo.style.display = 'block';
      balInfo.style.color = 'var(--rose)';
      balInfo.textContent = `⚠ Saldo + limit mitra (${fmtRp(avail)}) kurang ${fmtRp(net - avail)}. Ubah metode ke Tunai, Kasbon, atau Konsinyasi.`;
    } else if (method === 'konsinyasi') {
      balInfo.style.display = 'block';
      balInfo.style.color = 'var(--text-secondary)';
      balInfo.textContent = scheme === 'konsinyasi'
        ? '🤝 Mitra Wajib Konsinyasi: Metode pembayaran dikunci ke Konsinyasi Titip Jual.'
        : '🤝 Titip Jual: Stok yang tidak laku dapat diretur kapan saja melalui Hotspot & Voucher Generator → Retur Sisa.';
    } else {
      balInfo.style.display = 'none';
      balInfo.textContent = '';
    }
  }
}

async function confirmOfficeVoucherSale(id, code) {
  if (!confirm(`Konfirmasi voucher ${code} Terjual & Lunas sekarang?\n\nDana otomatis masuk ke Buku Kas Global & Keuangan Voucher.`)) return;
  try {
    const res = await api('voucher_sales_confirm', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) voucher_sales(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function voidOfficeVoucherSale(id, code) {
  const reason = prompt(`Alasan retur/batal penjualan voucher ${code} ke stok Siap Jual:`, 'Salah input kasir');
  if (!reason) return;
  try {
    const res = await api('voucher_sales_void', { method: 'POST', body: { id, reason } });
    toast(res.message, 'warning');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) voucher_sales(vc);
  } catch (err) { toast(err.message, 'error'); }
}

function openSendVoucherSaleWaModal(id, code, curPhone) {
  openModal(`💬 Kirim Kredensial Voucher — ${esc(code)}`, `
    <form id="vsWaForm">
      <input type="hidden" name="id" value="${id}">
      <div class="form-group">
        <label class="form-label">Nomor WhatsApp Pembeli *</label>
        <input class="input mono" name="phone" required value="${esc(curPhone)}" placeholder="0812... / 62812...">
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-emerald">💬 Kirim Sekarang</button>
      </div>
    </form>
  `, 420);
  document.getElementById('vsWaForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.id = Number(body.id);
    try {
      const res = await api('voucher_sales_wa', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function openResellerSaleBatchDetail(batchCode) {
  try {
    const res = await api('voucher_sales_batch_detail', { params: { batch_code: batchCode } });
    const d = res.data || {};
    const vouchers = d.vouchers || [];
    const bill = d.bill || null;
    openModal(`🔍 Rincian Batch Reseller — ${esc(d.batch_code)}`, `
      ${bill ? `
      <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12px;display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px;">
        <div>Tagihan: <b class="mono">${esc(bill.bill_no)}</b> • Jatuh Tempo: <span class="mono">${esc(bill.due_date || '-')}</span></div>
        <div>Total: <b class="mono">${fmtRp(bill.total_amount)}</b> • Terbayar: <b class="mono" style="color:var(--emerald);">${fmtRp(bill.paid_amount)}</b></div>
      </div>` : ''}
      <div class="table-wrap" style="max-height:320px;overflow:auto;">
        <table class="data-table" style="font-size:11.5px;">
          <thead><tr><th>No</th><th>Kode / Username</th><th>Password</th><th>Paket</th><th>Harga</th><th>Status</th></tr></thead>
          <tbody>
            ${vouchers.map((v, i) => `
              <tr>
                <td>${i + 1}</td>
                <td class="mono"><b>${esc(v.code)}</b></td>
                <td class="mono">${esc(v.password)}</td>
                <td>${esc(v.package_name || v.profile_name)}</td>
                <td class="mono">${fmtRp(v.price)}</td>
                <td><span class="badge ${v.status === 'unused' ? 'badge-info' : (v.status === 'disabled' ? 'badge-danger' : 'badge-success')}">${esc(String(v.status).toUpperCase())}</span></td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <a class="btn btn-primary" href="print.php?type=vouchers&batch=${encodeURIComponent(d.batch_code)}&cols=4" target="_blank">🖨️ Cetak Kartu Voucher</a>
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Tutup</button>
      </div>
    `, 680);
  } catch (err) { toast(err.message, 'error'); }
}

export const exportsMap = {
  voucher_sales,
  switchVoucherSalesTab,
  applyVoucherSalesFilters,
  filterSalesByReseller,
  resetVoucherSalesFilters,
  openOfficeVoucherPosModal,
  toggleOfficePosMode,
  syncOfficePosPrice,
  openResellerOrderPosModal,
  syncResellerPosCalc,
  confirmOfficeVoucherSale,
  voidOfficeVoucherSale,
  openSendVoucherSaleWaModal,
  openResellerSaleBatchDetail,
};
