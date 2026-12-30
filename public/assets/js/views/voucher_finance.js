/**
 * VizBill — Keuangan & Profitabilitas Voucher Hotspot
 */
import { api, fmtRp, esc, escJs, toast, openModal, closeModal, isFinFilterOpen, renderFinFilterToggle, renderFinKpis } from './shared.js?v=11.54';

let _vfTab = 'wallets'; // 'wallets' | 'ledger' | 'profiles' | 'resellers' | 'expenses'
let _vfWalletFilter = 'all'; // 'all' | 'saldo' | 'piutang'
let _vfWalletsCache = [];
let _vfFilters = {
  period: new Date().toISOString().slice(0, 7),
  date_from: '',
  date_to: '',
  channel: 'all',
  reseller: 'all',
  package_id: 'all',
  q: '',
};
let _vfPage = 1;
let _vfExpenseCatsCache = [
  'Operasional Voucher & Hotspot',
  'Komisi Reseller Voucher',
  'Kertas & Cetak Voucher',
];

function buildVfUrl(base, extra = {}) {
  const sp = new URLSearchParams({
    period: _vfFilters.period || 'all',
    date_from: _vfFilters.date_from || '',
    date_to: _vfFilters.date_to || '',
    channel: _vfFilters.channel || 'all',
    reseller: _vfFilters.reseller || 'all',
    package_id: _vfFilters.package_id || 'all',
    q: _vfFilters.q || '',
    ...extra,
  });
  if (window.App?.state?.selectedPopId) {
    sp.set('pop_id', String(window.App.state.selectedPopId));
  }
  return base + sp.toString();
}

function renderDailySvgChart(series) {
  if (!series || !series.length) {
    return '<div class="text-muted text-center" style="padding:46px 12px;font-size:12.5px;">Belum ada aktivitas transaksi voucher pada rentang filter ini.</div>';
  }
  const maxVal = Math.max(10000, ...series.map(d => Math.max(Number(d.gross || 0), Number(d.cash_in || 0))));
  const bars = series.slice(-14);
  const w = Math.max(460, bars.length * 40);
  const h = 156;
  const padL = 8;
  const padB = 26;
  const chartH = h - padB - 14;
  const slotW = (w - padL * 2) / bars.length;

  const rects = bars.map((d, idx) => {
    const x = padL + idx * slotW + 4;
    const bw = Math.max(10, slotW - 10);
    const halfW = Math.max(4, Math.floor((bw - 2) / 2));
    const gH = Math.round((Number(d.gross || 0) / maxVal) * chartH);
    const cH = Math.round((Number(d.cash_in || 0) / maxVal) * chartH);
    return `
      <g>
        <title>${esc(d.date)} • Omzet Bruto: ${fmtRp(d.gross)} | Kas Masuk: ${fmtRp(d.cash_in)} | Komisi: ${fmtRp(d.commission)}</title>
        <rect x="${x}" y="${14 + chartH - gH}" width="${halfW}" height="${Math.max(2, gH)}" rx="3" fill="#4f46e5" opacity="0.82"></rect>
        <rect x="${x + halfW + 2}" y="${14 + chartH - cH}" width="${halfW}" height="${Math.max(2, cH)}" rx="3" fill="#059669"></rect>
        <text x="${x + bw / 2}" y="${h - 8}" text-anchor="middle" font-size="9.5" fill="#64748b" font-family="JetBrains Mono, monospace">${esc(d.label || d.date.slice(5))}</text>
      </g>`;
  }).join('');

  return `
    <div style="overflow-x:auto;">
      <svg viewBox="0 0 ${w} ${h}" style="width:100%;min-width:360px;height:175px;display:block;">
        <line x1="6" y1="${14 + chartH}" x2="${w - 6}" y2="${14 + chartH}" stroke="#e2e8f0" stroke-width="1"/>
        ${rects}
      </svg>
    </div>
    <div style="display:flex;gap:14px;font-size:11px;color:var(--text-muted);justify-content:center;margin-top:4px;">
      <span><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:#4f46e5;opacity:0.82;margin-right:4px;"></span>Nilai Omzet Bruto</span>
      <span><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:#059669;margin-right:4px;"></span>Kas Masuk Terkonfirmasi</span>
    </div>
  `;
}

export async function voucher_finance(el, forcedTab = null) {
  if (forcedTab) _vfTab = forcedTab;
  const res = await api('voucher_finance', {
    params: {
      period: _vfFilters.period,
      date_from: _vfFilters.date_from,
      date_to: _vfFilters.date_to,
      channel: _vfFilters.channel,
      reseller: _vfFilters.reseller,
      package_id: _vfFilters.package_id,
      q: _vfFilters.q,
    },
  });
  const d = res.data || {};
  const s = d.summary || {};
  const channels = d.channels || [];
  const profiles = d.by_profile || [];
  const resellers = d.by_reseller || [];
  const ledger = d.ledger || [];
  const expenses = d.expenses || [];
  const alerts = d.smart_alerts || [];
  const periods = d.periods || [];
  const resellerNames = d.resellers || [];
  const pkgOpts = d.packages || [];
  const rw = d.reseller_wallets || {};
  const rwSum = rw.summary || {};
  let rwRows = rw.rows || [];
  _vfWalletsCache = rwRows;
  if (_vfFilters.q) {
    const qLow = _vfFilters.q.toLowerCase();
    rwRows = rwRows.filter(x =>
      String(x.name || '').toLowerCase().includes(qLow)
      || String(x.code || '').toLowerCase().includes(qLow)
      || String(x.phone || '').toLowerCase().includes(qLow)
      || String(x.email || '').toLowerCase().includes(qLow)
    );
  }
  const withSaldoCnt = rwRows.filter(x => Number(x.saldo_tersisa || 0) > 0).length;
  const withDebtCnt = rwRows.filter(x => Number(x.sisa_piutang || 0) > 0.01).length;
  let rwFiltered = rwRows;
  if (_vfWalletFilter === 'saldo') rwFiltered = rwRows.filter(x => Number(x.saldo_tersisa || 0) > 0);
  else if (_vfWalletFilter === 'piutang') rwFiltered = rwRows.filter(x => Number(x.sisa_piutang || 0) > 0.01);
  if (Array.isArray(d.expense_cats) && d.expense_cats.length) {
    _vfExpenseCatsCache = d.expense_cats;
  }

  const pageSize = 15;
  const totalPages = Math.max(1, Math.ceil(ledger.length / pageSize));
  if (_vfPage > totalPages) _vfPage = totalPages;
  if (_vfPage < 1) _vfPage = 1;
  const ledgerSlice = ledger.slice((_vfPage - 1) * pageSize, _vfPage * pageSize);

  const hasFilter = Boolean(
    _vfFilters.date_from || _vfFilters.date_to || _vfFilters.channel !== 'all'
    || _vfFilters.reseller !== 'all' || _vfFilters.package_id !== 'all' || _vfFilters.q
  );

  const activeVfCnt = [
    Boolean(_vfFilters.date_from),
    Boolean(_vfFilters.date_to),
    _vfFilters.channel !== 'all',
    _vfFilters.reseller !== 'all',
    _vfFilters.package_id !== 'all',
  ].filter(Boolean).length;
  const vfFilterOpen = isFinFilterOpen('vf');

  el.innerHTML = `
    <div class="fin-page">
      <div class="ex-kpi-row ex-kpi-5">
        <div class="ex-kpi-card" style="--ex-accent:#4f46e5;" onclick="Views.switchVoucherFinanceTab('wallets');Views.setFinanceWalletFilter('saldo')">
          <div>
            <div class="ex-kpi-lbl">SALDO BEREDAR</div>
            <div class="ex-kpi-val" style="color:#4f46e5;">${fmtRp(rwSum.saldo_beredar || 0)}</div>
            <div class="ex-kpi-sub">Saldo aktif mitra</div>
          </div>
          <div class="ex-kpi-ico">💳</div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#d97706;" onclick="Views.switchVoucherFinanceTab('wallets');Views.setFinanceWalletFilter('piutang')">
          <div>
            <div class="ex-kpi-lbl">PIUTANG KASBON</div>
            <div class="ex-kpi-val" style="color:#d97706;">${fmtRp(rwSum.piutang_kasbon ?? s.unpaid_receivable ?? 0)}</div>
            <div class="ex-kpi-sub">Kasbon belum lunas</div>
          </div>
          <div class="ex-kpi-ico">⏳</div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#10b981;" onclick="Views.switchVoucherFinanceTab('ledger')">
          <div>
            <div class="ex-kpi-lbl">TOTAL PEMASUKAN</div>
            <div class="ex-kpi-val" style="color:var(--emerald);">${fmtRp(rwSum.total_pemasukan ?? s.confirmed_cash_in ?? 0)}</div>
            <div class="ex-kpi-sub">Setoran &amp; top up</div>
          </div>
          <div class="ex-kpi-ico">📈</div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#e11d48;" onclick="Views.switchVoucherFinanceTab('expenses')">
          <div>
            <div class="ex-kpi-lbl">BEBAN MITRA</div>
            <div class="ex-kpi-val" style="color:var(--rose);">${fmtRp(rwSum.beban_mitra ?? s.voucher_expense ?? 0)}</div>
            <div class="ex-kpi-sub">Operasional kemitraan</div>
          </div>
          <div class="ex-kpi-ico">📉</div>
        </div>
        <div class="ex-kpi-card ex-kpi-dark">
          <div>
            <div class="ex-kpi-lbl">KAS BERSIH RESELLER</div>
            <div class="ex-kpi-val">${fmtRp(rwSum.kas_bersih ?? s.net_profit ?? 0)}</div>
            <div class="ex-kpi-sub" style="color:#94a3b8;">Pemasukan - beban</div>
          </div>
          <div class="ex-kpi-ico">🏦</div>
        </div>
      </div>

      <div class="ex-filter-bar">
        <div class="ex-search-wrap">
          <span class="ex-search-ico">🔍</span>
          <input id="vfQueryInp" class="input" value="${esc(_vfFilters.q)}" placeholder="Cari nama reseller, kode, nomor WA, email..." onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyVoucherFinanceFilters();}">
        </div>
        ${renderFinFilterToggle('vf', 'vfFilterPanel', 'vfFilterToggleBtn', 'vfQuickResetBtn', activeVfCnt, 'Views.resetVoucherFinanceFilters()')}
        <button type="button" class="btn btn-emerald btn-sm" onclick="Views.exportFinanceWalletsCsv()">⬇ CSV</button>
        <button type="button" class="btn btn-sm" style="background:#0f172a;color:#fff;" onclick="window.open('${escJs(buildVfUrl('print.php?type=voucher_finance&'))}','_blank','noopener')">🖨 Cetak</button>
        <button type="button" class="btn btn-ghost btn-sm" onclick="Views.switchVoucherFinanceTab('${_vfTab === 'ledger' ? 'wallets' : 'ledger'}')">⇄ ${_vfTab === 'ledger' ? 'Rekap Mitra' : 'Mutasi'}</button>
        <button type="button" class="btn btn-danger btn-sm" onclick="Views.openVoucherExpenseModal()">+ Beban Mitra</button>
      </div>

      <div class="ex-summary-bar">
        <span class="badge" style="background:#0f172a;color:#fff;">● ${rwRows.length} / ${Number(rwSum.total_mitra || rwRows.length)} Mitra</span>
        <span>Saldo: <b class="mono" style="color:#4f46e5;">${fmtRp(rwSum.saldo_beredar || 0)}</b></span>
        <span class="text-muted">|</span>
        <span>Piutang: <b class="mono" style="color:#d97706;">${fmtRp(rwSum.piutang_kasbon ?? 0)}</b></span>
        <span class="text-muted">|</span>
        <span>Setoran/Modal: <b class="mono" style="color:var(--emerald);">${fmtRp(rwSum.setoran_modal_total ?? s.confirmed_cash_in ?? 0)}</b></span>
        <div style="margin-left:auto;display:flex;gap:4px;">
          <button type="button" class="btn ${_vfTab === 'wallets' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchVoucherFinanceTab('wallets')">Rincian Mitra</button>
          <button type="button" class="btn ${_vfTab === 'profiles' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchVoucherFinanceTab('profiles')">Profit Profil</button>
          <button type="button" class="btn ${_vfTab === 'ledger' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchVoucherFinanceTab('ledger')">Mutasi Kas</button>
          <button type="button" class="btn ${_vfTab === 'expenses' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchVoucherFinanceTab('expenses')">Beban (${expenses.length})</button>
        </div>
      </div>

      <div id="vfFilterPanel" class="fin-filter-panel ${vfFilterOpen ? '' : 'is-hidden'}" style="margin-bottom:12px;">
        <div class="fin-filter-grid">
          <div>
            <label class="fin-filter-lbl">Periode Bulan</label>
            <select id="vfPeriodSel" class="input" onchange="Views.applyVoucherFinanceFilters()">
              <option value="all" ${_vfFilters.period === 'all' ? 'selected' : ''}>Semua Periode</option>
              ${periods.map(p => `<option value="${esc(p)}" ${_vfFilters.period === p ? 'selected' : ''}>${esc(p)}</option>`).join('')}
            </select>
          </div>
          <div>
            <label class="fin-filter-lbl">Kanal Penjualan</label>
            <select id="vfChannelSel" class="input" onchange="Views.applyVoucherFinanceFilters()">
              <option value="all" ${_vfFilters.channel === 'all' ? 'selected' : ''}>Semua Kanal</option>
              <option value="retail" ${_vfFilters.channel === 'retail' ? 'selected' : ''}>🌐 Retail / Portal</option>
              <option value="tunai" ${_vfFilters.channel === 'tunai' ? 'selected' : ''}>💵 Reseller Tunai</option>
              <option value="saldo" ${_vfFilters.channel === 'saldo' ? 'selected' : ''}>💳 Potong Saldo</option>
              <option value="kasbon" ${_vfFilters.channel === 'kasbon' ? 'selected' : ''}>⏳ Kasbon</option>
              <option value="konsinyasi" ${_vfFilters.channel === 'konsinyasi' ? 'selected' : ''}>🤝 Konsinyasi</option>
            </select>
          </div>
          <div>
            <label class="fin-filter-lbl">Reseller / Mitra</label>
            <select id="vfResellerSel" class="input" onchange="Views.applyVoucherFinanceFilters()">
              <option value="all" ${_vfFilters.reseller === 'all' ? 'selected' : ''}>Semua Mitra &amp; Retail</option>
              ${resellerNames.map(r => `<option value="${esc(r)}" ${_vfFilters.reseller === r ? 'selected' : ''}>${esc(r)}</option>`).join('')}
            </select>
          </div>
          <div>
            <label class="fin-filter-lbl">Profil Paket</label>
            <select id="vfPkgSel" class="input" onchange="Views.applyVoucherFinanceFilters()">
              <option value="all" ${_vfFilters.package_id === 'all' ? 'selected' : ''}>Semua Paket</option>
              ${pkgOpts.map(p => `<option value="${p.id}" ${String(_vfFilters.package_id) === String(p.id) ? 'selected' : ''}>${esc(p.name)}</option>`).join('')}
            </select>
          </div>
          <div>
            <label class="fin-filter-lbl">Dari Tanggal</label>
            <input id="vfFromInp" type="date" class="input mono" value="${esc(_vfFilters.date_from)}" onchange="Views.applyVoucherFinanceFilters()">
          </div>
          <div>
            <label class="fin-filter-lbl">Sampai Dengan</label>
            <input id="vfToInp" type="date" class="input mono" value="${esc(_vfFilters.date_to)}" onchange="Views.applyVoucherFinanceFilters()">
          </div>
        </div>
        <div style="display:flex;justify-content:flex-end;gap:6px;">
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyVoucherFinanceFilters()">Terapkan</button>
          ${hasFilter ? '<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetVoucherFinanceFilters()">↺ Reset</button>' : ''}
        </div>
      </div>

      ${alerts.length ? `
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:8px;margin-bottom:12px;">
        ${alerts.map(a => `
          <div class="ex-alert-box">
            <div>
              <b style="font-size:12px;color:${a.level === 'danger' ? 'var(--rose)' : (a.level === 'warning' ? '#b45309' : 'var(--emerald)')};">${esc(a.title)}</b>
              <div class="text-muted" style="font-size:11px;">${esc(a.detail)}</div>
            </div>
            <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="App.navigate('${esc(a.route)}')">${esc(a.cta)}</button>
          </div>
        `).join('')}
      </div>` : ''}

      <div class="card" style="padding:14px 16px;">
        <div class="card-header" style="margin-bottom:10px;flex-wrap:wrap;gap:8px;">
          <div>
            <h3 class="card-title" style="margin:0;">${_vfTab === 'wallets' ? 'Rincian Per Reseller' : 'Buku Besar &amp; Analisis Profitabilitas Voucher'}</h3>
            <div class="card-subtitle">${_vfTab === 'wallets' ? 'Analisis saldo dompet, kasbon, dan total uang masuk dari masing-masing mitra' : 'Audit transaksi masuk, komisi mitra, profitabilitas paket, &amp; beban operasional'}</div>
          </div>
          ${_vfTab === 'wallets' ? `
          <div class="ex-card-tabs">
            <button type="button" class="ex-card-tab-btn ${_vfWalletFilter === 'all' ? 'is-active' : ''}" onclick="Views.setFinanceWalletFilter('all')">Semua (${rwRows.length})</button>
            <button type="button" class="ex-card-tab-btn ${_vfWalletFilter === 'saldo' ? 'is-active' : ''}" onclick="Views.setFinanceWalletFilter('saldo')">Ada Saldo (${withSaldoCnt})</button>
            <button type="button" class="ex-card-tab-btn ${_vfWalletFilter === 'piutang' ? 'is-active' : ''}" onclick="Views.setFinanceWalletFilter('piutang')">Ada Piutang (${withDebtCnt})</button>
          </div>` : ''}
        </div>

        ${_vfTab === 'wallets' ? `
          <div class="table-wrap">
            <table class="data-table gcb-table">
              <thead>
                <tr>
                  <th>NAMA RESELLER</th>
                  <th class="text-right">SALDO TERSISA</th>
                  <th class="text-right">TOTAL KASBON (HUTANG)</th>
                  <th class="text-right">SISA PIUTANG</th>
                  <th class="text-right">TOTAL SETORAN / MODAL</th>
                </tr>
              </thead>
              <tbody>
                ${rwFiltered.length ? rwFiltered.map(r => {
                  const waNum = String(r.phone || '').replace(/\D+/g, '').replace(/^0/, '62');
                  return `
                  <tr>
                    <td>
                      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                        <b style="font-size:13px;">${esc(r.name)}</b>
                        <span class="badge badge-info inv-tag-xs">${Number(r.is_master_biller || 0) === 1 ? 'Master Biller' : (r.agent_type === 'biller' ? 'Loket Biller' : 'Mitra')}</span>
                        ${r.area ? `<span class="badge badge-muted inv-tag-xs">${esc(r.area)}</span>` : ''}
                      </div>
                      <div class="mono text-muted" style="font-size:11px;display:flex;align-items:center;gap:6px;margin-top:2px;">
                        <span>${esc(r.code)}</span>
                        ${r.phone ? `<span>${esc(r.phone)}</span>` : ''}
                        ${waNum ? `<a href="https://wa.me/${waNum}" target="_blank" style="color:var(--emerald);font-weight:700;text-decoration:none;">🟢 WA</a>` : ''}
                      </div>
                    </td>
                    <td class="text-right">
                      <div class="mono" style="font-weight:800;font-size:13px;color:${Number(r.saldo_tersisa || 0) > 0 ? '#4f46e5' : 'var(--text-primary)'};">${fmtRp(r.saldo_tersisa || 0)}</div>
                      ${Number(r.saldo_terpakai || 0) > 0 ? `<div class="text-muted mono" style="font-size:10.5px;">Terpakai: ${fmtRp(r.saldo_terpakai)}</div>` : ''}
                    </td>
                    <td class="text-right mono" style="font-weight:700;">${fmtRp(r.total_kasbon || 0)}</td>
                    <td class="text-right mono" style="font-weight:700;color:${Number(r.sisa_piutang || 0) > 0 ? '#d97706' : 'var(--text-muted)'};">${fmtRp(r.sisa_piutang || 0)}</td>
                    <td class="text-right">
                      <div class="mono" style="font-weight:800;color:var(--emerald);">${fmtRp(r.total_setoran_modal || 0)}</div>
                      <div class="text-muted" style="font-size:10.5px;">Setoran &amp; Modal Masuk</div>
                    </td>
                  </tr>`;
                }).join('') : '<tr><td colspan="5" class="text-center text-muted" style="padding:32px;">Belum ada data mitra pada filter ini.</td></tr>'}
              </tbody>
            </table>
          </div>
        ` : ''}

        ${_vfTab === 'ledger' ? `
          <div class="table-wrap">
            <table class="data-table">
              <thead>
                <tr>
                  <th>Tanggal</th>
                  <th>Referensi &amp; Transaksi</th>
                  <th>Mitra / Kanal</th>
                  <th class="text-right">Bruto</th>
                  <th class="text-right">Komisi Mitra</th>
                  <th class="text-right">Net Kas ISP</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
                ${ledgerSlice.length ? ledgerSlice.map(r => {
                  const isExp = r.status === 'expense';
                  const isPend = r.status === 'pending';
                  const stBadge = isExp
                    ? '<span class="badge badge-danger">Biaya Keluar</span>'
                    : (isPend ? '<span class="badge badge-warning">⏳ Menunggu Validasi</span>' : '<span class="badge badge-success">✓ Terkonfirmasi</span>');
                  return `
                    <tr>
                      <td class="mono" style="font-size:11.5px;white-space:nowrap;">${esc(String(r.tx_date || '').slice(0, 16))}</td>
                      <td>
                        <div class="mono" style="font-weight:700;font-size:12px;">${esc(r.ref_no)}${Number(r.qty || 0) > 0 ? ` <span class="badge badge-muted" style="font-size:9.5px;">${r.qty} vcr</span>` : ''}</div>
                        <div style="font-size:12.5px;margin-top:2px;">${esc(r.title)}</div>
                      </td>
                      <td>
                        <div style="font-weight:600;">${esc(r.partner)}</div>
                        <div class="text-muted" style="font-size:11px;">${esc(r.channel_label)}</div>
                      </td>
                      <td class="text-right mono">${fmtRp(r.gross)}</td>
                      <td class="text-right mono" style="color:#7c3aed;">${Number(r.commission || 0) > 0 ? fmtRp(r.commission) : '-'}</td>
                      <td class="text-right mono" style="font-weight:800;color:${isExp ? 'var(--rose)' : (isPend ? '#b45309' : 'var(--emerald)')};">${isExp ? '-' : '+'}${fmtRp(Math.abs(Number(r.net_amount || 0)))}</td>
                      <td>${stBadge}</td>
                    </tr>`;
                }).join('') : '<tr><td colspan="7" class="text-center text-muted" style="padding:36px;">Belum ada mutasi kas voucher pada filter ini.</td></tr>'}
              </tbody>
            </table>
          </div>
          ${ledger.length > pageSize ? `
          <div style="display:flex;justify-content:space-between;align-items:center;padding-top:10px;border-top:1px solid var(--border);margin-top:8px;font-size:12px;">
            <div class="text-muted">Menampilkan ${(_vfPage - 1) * pageSize + 1}–${Math.min(_vfPage * pageSize, ledger.length)} dari ${ledger.length} entri</div>
            <div style="display:flex;gap:6px;align-items:center;">
              <button type="button" class="btn btn-ghost btn-sm" ${_vfPage <= 1 ? 'disabled' : ''} onclick="Views.goVoucherFinancePage(${_vfPage - 1})">← Sebelumnya</button>
              <span class="mono">Hal ${_vfPage} / ${totalPages}</span>
              <button type="button" class="btn btn-ghost btn-sm" ${_vfPage >= totalPages ? 'disabled' : ''} onclick="Views.goVoucherFinancePage(${_vfPage + 1})">Berikutnya →</button>
            </div>
          </div>` : ''}
        ` : ''}

        ${_vfTab === 'profiles' ? `
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>Profil Voucher</th><th class="text-right">Harga Unit</th><th class="text-right">Terjual / Total</th><th>Sell-Through</th><th class="text-right">Omzet Bruto</th><th class="text-right">Komisi Mitra</th><th class="text-right">Net ISP</th><th class="text-right">Porsi</th></tr></thead>
              <tbody>
                ${profiles.length ? profiles.map(p => `
                  <tr>
                    <td><b>${esc(p.package_name)}</b><div class="mono text-muted" style="font-size:11px;">${esc(p.profile_name)}</div></td>
                    <td class="text-right mono">${fmtRp(p.unit_price)}</td>
                    <td class="text-right mono">${p.qty_sold} / ${p.qty_total} <span class="text-muted" style="font-size:10.5px;">(Sisa ${p.qty_unused})</span></td>
                    <td style="min-width:120px;">
                      <div style="display:flex;align-items:center;gap:6px;">
                        <div style="flex:1;height:6px;background:var(--bg-elevated);border-radius:4px;overflow:hidden;"><div style="width:${Math.min(100, Number(p.sell_through_pct || 0))}%;height:100%;background:var(--emerald);"></div></div>
                        <span class="mono" style="font-size:11px;font-weight:700;">${p.sell_through_pct}%</span>
                      </div>
                    </td>
                    <td class="text-right mono">${fmtRp(p.gross_value)}</td>
                    <td class="text-right mono" style="color:#7c3aed;">${fmtRp(p.commission)}</td>
                    <td class="text-right mono" style="font-weight:800;color:var(--emerald);">${fmtRp(p.net_isp)}</td>
                    <td class="text-right mono"><span class="badge badge-info">${p.share_pct}%</span></td>
                  </tr>
                `).join('') : '<tr><td colspan="8" class="text-center text-muted" style="padding:36px;">Belum ada data profil voucher pada filter ini.</td></tr>'}
              </tbody>
            </table>
          </div>
        ` : ''}

        ${_vfTab === 'resellers' ? `
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>Reseller / Mitra</th><th class="text-right">Qty</th><th class="text-right">Bruto</th><th class="text-right">Komisi Mitra</th><th class="text-right">Tagihan Net</th><th class="text-right">Sudah Setor</th><th class="text-right">Sisa Piutang</th><th class="text-right">Aksi</th></tr></thead>
              <tbody>
                ${resellers.length ? resellers.map(r => {
                  const wa = (r.phone || '').replace(/\D+/g, '').replace(/^0/, '62');
                  const msg = `Halo ${r.reseller_name}, informasi rekap voucher: total tagihan net ${fmtRp(r.net_billable)}, sisa piutang belum lunas ${fmtRp(r.outstanding_debt)}. Terima kasih.`;
                  return `
                    <tr>
                      <td><b>${esc(r.reseller_name)}</b>${r.phone ? `<div class="mono text-muted" style="font-size:11px;">${esc(r.phone)}</div>` : ''}</td>
                      <td class="text-right mono">${r.qty_sold}/${r.qty_total}</td>
                      <td class="text-right mono">${fmtRp(r.gross_value)}</td>
                      <td class="text-right mono" style="color:#7c3aed;font-weight:700;">${fmtRp(r.commission_earned)}</td>
                      <td class="text-right mono">${fmtRp(r.net_billable)}</td>
                      <td class="text-right mono" style="color:var(--emerald);font-weight:700;">${fmtRp(r.paid_cash)}</td>
                      <td class="text-right mono" style="color:${Number(r.outstanding_debt) > 0 ? '#b45309;font-weight:800;' : 'var(--text-muted);'}">${fmtRp(r.outstanding_debt)}${Number(r.overdue_debt) > 0 ? `<div style="font-size:10px;color:var(--rose);">JT: ${fmtRp(r.overdue_debt)}</div>` : ''}</td>
                      <td class="text-right" style="white-space:nowrap;">
                        ${wa ? `<a class="btn btn-ghost btn-sm" style="color:var(--emerald);" href="https://wa.me/${wa}?text=${encodeURIComponent(msg)}" target="_blank">💬 WA</a>` : ''}
                        <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('reseller_billing')">Tagih →</button>
                      </td>
                    </tr>`;
                }).join('') : '<tr><td colspan="8" class="text-center text-muted" style="padding:36px;">Belum ada aktivitas keuangan reseller pada filter ini.</td></tr>'}
              </tbody>
            </table>
          </div>
        ` : ''}

        ${_vfTab === 'expenses' ? `
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>No. Biaya</th><th>Tanggal</th><th>Keterangan</th><th>Kategori &amp; Vendor</th><th>Metode</th><th class="text-right">Nominal</th></tr></thead>
              <tbody>
                ${expenses.length ? expenses.map(ex => `
                  <tr>
                    <td class="mono" style="font-weight:700;">${esc(ex.expense_no)}</td>
                    <td class="mono">${esc(ex.expense_date)}</td>
                    <td><b>${esc(ex.title)}</b>${ex.notes ? `<div class="text-muted" style="font-size:11px;">${esc(ex.notes)}</div>` : ''}</td>
                    <td><span class="badge badge-muted">${esc(ex.category)}</span><div class="text-muted" style="font-size:11px;">${esc(ex.vendor || '-')}</div></td>
                    <td>${esc(ex.payment_method || '-')}</td>
                    <td class="text-right mono" style="font-weight:800;color:var(--rose);">-${fmtRp(ex.amount)}</td>
                  </tr>
                `).join('') : '<tr><td colspan="6" class="text-center text-muted" style="padding:36px;">Belum ada pengeluaran operasional voucher tercatat pada periode ini.</td></tr>'}
              </tbody>
            </table>
          </div>
        ` : ''}
      </div>
    </div>
  `;
}

function switchVoucherFinanceTab(tab) {
  _vfTab = tab;
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) voucher_finance(el);
}

function applyVoucherFinanceFilters() {
  _vfFilters = {
    period: document.getElementById('vfPeriodSel')?.value || 'all',
    date_from: document.getElementById('vfFromInp')?.value || '',
    date_to: document.getElementById('vfToInp')?.value || '',
    channel: document.getElementById('vfChannelSel')?.value || 'all',
    reseller: document.getElementById('vfResellerSel')?.value || 'all',
    package_id: document.getElementById('vfPkgSel')?.value || 'all',
    q: (document.getElementById('vfQueryInp')?.value || '').trim(),
  };
  _vfPage = 1;
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) voucher_finance(el);
}

function resetVoucherFinanceFilters() {
  _vfFilters = { period: new Date().toISOString().slice(0, 7), date_from: '', date_to: '', channel: 'all', reseller: 'all', package_id: 'all', q: '' };
  _vfPage = 1;
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) voucher_finance(el);
}

function goVoucherFinancePage(page) {
  _vfPage = Math.max(1, Number(page || 1));
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) voucher_finance(el);
}

function openVoucherExpenseModal() {
  openModal('+ Catat Pengeluaran Operasional Voucher', `
    <form id="vfExpForm">
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Keterangan Pengeluaran *</label>
          <input class="input" name="title" required placeholder="Misal: Kertas thermal cetak voucher / insentif sales mitra">
        </div>
        <div class="form-group">
          <label class="form-label">Kategori *</label>
          <select class="input" name="category">
            ${_vfExpenseCatsCache.map(c => `<option value="${esc(c)}">${esc(c)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Nominal (Rp) *</label>
          <input type="number" class="input mono" name="amount" min="100" step="100" required placeholder="50000">
        </div>
        <div class="form-group">
          <label class="form-label">Tanggal</label>
          <input type="date" class="input" name="expense_date" value="${new Date().toISOString().slice(0, 10)}">
        </div>
        <div class="form-group">
          <label class="form-label">Metode Pembayaran</label>
          <select class="input" name="payment_method">
            <option value="Kas Tunai">Kas Tunai</option>
            <option value="Transfer Bank">Transfer Bank</option>
            <option value="QRIS / E-Wallet">QRIS / E-Wallet</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Vendor / Penerima</label>
          <input class="input" name="vendor" placeholder="Nama toko / mitra">
        </div>
        <div class="form-group">
          <label class="form-label">Catatan (Opsional)</label>
          <input class="input" name="notes" placeholder="Nomor nota / keterangan">
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-emerald">✓ Simpan Pengeluaran</button>
      </div>
    </form>
  `, 520);

  document.getElementById('vfExpForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.amount = Number(body.amount || 0);
    try {
      const res = await api('voucher_finance_expense', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
      if (vc) voucher_finance(vc);
    } catch (err) { toast(err.message, 'error'); }
  });
}

function setFinanceWalletFilter(f) {
  _vfWalletFilter = f || 'all';
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) voucher_finance(el);
}

function exportFinanceWalletsCsv() {
  const hdr = ['Kode,Nama Reseller,Area,No WA,Saldo Tersisa,Saldo Terpakai,Total Kasbon,Sisa Piutang,Total Setoran Modal'];
  const rows = (_vfWalletsCache || []).map(r => [
    r.code, `"${String(r.name || '').replace(/"/g, '""')}"`, `"${String(r.area || '').replace(/"/g, '""')}"`,
    r.phone || '', r.saldo_tersisa || 0, r.saldo_terpakai || 0, r.total_kasbon || 0, r.sisa_piutang || 0, r.total_setoran_modal || 0,
  ].join(','));
  const blob = new Blob(['\uFEFF' + hdr.concat(rows).join('\n')], { type: 'text/csv;charset=utf-8;' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = `laporan-keuangan-reseller-${new Date().toISOString().slice(0, 10)}.csv`;
  a.click();
}

export const exportsMap = {
  voucher_finance,
  switchVoucherFinanceTab,
  setFinanceWalletFilter,
  exportFinanceWalletsCsv,
  applyVoucherFinanceFilters,
  resetVoucherFinanceFilters,
  goVoucherFinancePage,
  openVoucherExpenseModal,
};
