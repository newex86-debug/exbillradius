/**
 * VizBill — Keuangan & Profitabilitas Voucher Hotspot
 */
import { api, fmtRp, esc, escJs, toast, openModal, closeModal, isFinFilterOpen, renderFinFilterToggle, renderFinKpis } from './shared.js?v=12.14';
import { system_guide } from './system_guide.js?v=12.14';

let _vfTab = 'wallets'; // 'wallets' | 'monitoring' | 'ledger' | 'profiles' | 'expenses'
let _vfWalletFilter = 'all'; // 'all' | 'saldo' | 'piutang'
let _vfWalletsCache = [];
let _vfMonRowsCache = [];
let _vfMonPage = 1;
let _vfMonPageSize = 10;
let _vfExpandedResKey = null;
let _vfVcrModalState = null;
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

  const fSaldo = rwFiltered.reduce((acc, x) => acc + Math.max(0, Number(x.saldo_tersisa || 0)), 0);
  const fPiutang = rwFiltered.reduce((acc, x) => acc + Math.max(0, Number(x.sisa_piutang || 0)), 0);
  const fSetoran = rwFiltered.reduce((acc, x) => acc + Math.max(0, Number(x.total_setoran_modal || 0)), 0);

  const rm = d.reseller_monitoring || {};
  const rmKpi = rm.kpis || {};
  const rmPkgCards = rm.by_profile_cards || [];
  const rmRowsAll = rm.rows || [];
  _vfMonRowsCache = rmRowsAll;
  const rmTotalPages = Math.max(1, Math.ceil(rmRowsAll.length / _vfMonPageSize));
  if (_vfMonPage > rmTotalPages) _vfMonPage = rmTotalPages;
  if (_vfMonPage < 1) _vfMonPage = 1;
  const rmStart = (_vfMonPage - 1) * _vfMonPageSize;
  const rmRowsSlice = rmRowsAll.slice(rmStart, rmStart + _vfMonPageSize);

  const fmtShortMonTs = (dt) => {
    if (!dt) return '-';
    const p = String(dt).slice(0, 10).split('-');
    if (p.length !== 3) return String(dt);
    const m = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    return `${Number(p[2])} ${m[Math.max(0, Number(p[1]) - 1)] || p[1]}, ${String(dt).slice(11, 16).replace(':', '.')}`;
  };
  const monInitials = (name) => {
    const parts = String(name || 'RS').trim().split(/\s+/).filter(Boolean);
    return parts.length >= 2 ? (parts[0][0] + parts[1][0]).toUpperCase() : String(name || 'RS').slice(0, 2).toUpperCase();
  };
  const monColors = ['#059669', '#0d9488', '#2563eb', '#4f46e5', '#d97706', '#7c3aed'];
  const monPeriodLbl = (_vfFilters.date_from || _vfFilters.date_to)
    ? `${_vfFilters.date_from || '...'} s.d. ${_vfFilters.date_to || '...'}`
    : (_vfFilters.period === 'all' ? 'Semua Periode' : _vfFilters.period);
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
      ${_vfTab === 'guide' ? '' : (_vfTab === 'monitoring' ? `
      <div class="ex-kpi-row ex-kpi-5">
        <div class="ex-kpi-card" style="--ex-accent:#4f46e5;">
          <div>
            <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;">
              <div class="ex-kpi-lbl">VOUCHER TERJUAL</div>
              <span class="badge badge-info inv-tag-xs">${Number(rmKpi.sell_through_pct || 0)}%</span>
            </div>
            <div class="ex-kpi-val">${Number(rmKpi.qty_sold || 0)} <span style="font-size:12px;font-weight:700;">pcs</span></div>
            <div class="ex-kpi-sub" style="display:flex;justify-content:space-between;gap:6px;"><span>Gen: ${Number(rmKpi.qty_generated || 0)}</span><span style="color:var(--emerald);font-weight:700;">• ${Number(rmKpi.qty_online || 0)}</span></div>
          </div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#10b981;">
          <div>
            <div class="ex-kpi-lbl">OMZET TERJUAL</div>
            <div class="ex-kpi-val" style="color:var(--emerald);">${fmtRp(rmKpi.omzet_terjual || 0)}</div>
            <div class="ex-kpi-sub">Potensi: ${fmtRp(rmKpi.potensi_omzet || 0)}</div>
          </div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#2563eb;">
          <div>
            <div class="ex-kpi-lbl">MODAL ISP</div>
            <div class="ex-kpi-val" style="color:#2563eb;">${fmtRp(rmKpi.modal_isp || 0)}</div>
            <div class="ex-kpi-sub">Setor: ${fmtRp(rmKpi.setor_isp || 0)}</div>
          </div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#d97706;">
          <div>
            <div class="ex-kpi-lbl">LABA RESELLER</div>
            <div class="ex-kpi-val" style="color:#d97706;">${fmtRp(rmKpi.laba_reseller || 0)}</div>
            <div class="ex-kpi-sub">Aktif: ${Number(rmKpi.active_resellers_sold || 0)}/${Number(rmKpi.total_resellers_count || 0)}</div>
          </div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#7c3aed;">
          <div>
            <div class="ex-kpi-lbl">SISA STOK</div>
            <div class="ex-kpi-val" style="color:#7c3aed;">${Number(rmKpi.qty_stock || 0)} <span style="font-size:12px;font-weight:700;">pcs</span></div>
            <div class="ex-kpi-sub" style="display:flex;justify-content:space-between;gap:6px;"><span>${fmtRp(rmKpi.sisa_stok_value || 0)}</span><span style="color:var(--rose);font-weight:700;">Exp: ${Number(rmKpi.qty_expired || 0)}</span></div>
          </div>
        </div>
      </div>

      ${Number(rmKpi.unpaid_konsinyasi_amt || 0) > 0 ? `
      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;padding:9px 14px;border-radius:11px;background:#fefce8;border:1px solid #fde68a;margin-bottom:12px;font-size:12px;">
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <span>🤝</span>
          <span style="font-weight:700;color:#92400e;">Konsinyasi Belum Disetor ke ISP:</span>
          <span class="mono" style="background:#0f172a;color:#fff;padding:2px 9px;border-radius:7px;font-weight:800;">${fmtRp(rmKpi.unpaid_konsinyasi_amt)}</span>
          <b style="color:#b45309;">(${Number(rmKpi.unpaid_konsinyasi_qty || 0)} voucher terjual)</b>
        </div>
        <span class="text-muted" style="font-size:11px;">Klik <b>Terima Setoran</b> pada baris reseller</span>
      </div>` : ''}
      ` : `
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
      </div>`)}

      ${_vfTab === 'guide' ? '' : `<div class="ex-filter-bar">
        <div class="ex-search-wrap">
          <span class="ex-search-ico">🔍</span>
          <input id="vfQueryInp" class="input" value="${esc(_vfFilters.q)}" placeholder="${_vfTab === 'monitoring' ? 'Cari nama reseller / no WA...' : 'Cari nama reseller, kode, nomor WA, email...'}" onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyVoucherFinanceFilters();}">
        </div>
        ${renderFinFilterToggle('vf', 'vfFilterPanel', 'vfFilterToggleBtn', 'vfQuickResetBtn', activeVfCnt, 'Views.resetVoucherFinanceFilters()')}
        ${_vfTab === 'monitoring' ? `<button type="button" class="btn btn-sm" style="background:#0f172a;color:#fff;font-weight:700;" onclick="Views.applyVoucherFinanceFilters()">Terapkan</button>` : ''}
        <button type="button" class="btn btn-emerald btn-sm" onclick="Views.exportFinanceWalletsCsv()">⬇ CSV</button>
        <button type="button" class="btn btn-sm" style="background:#0f172a;color:#fff;" onclick="window.open('${escJs(buildVfUrl('print.php?type=voucher_finance&'))}','_blank','noopener')">🖨 Cetak</button>
        <button type="button" class="btn btn-ghost btn-sm" onclick="Views.switchVoucherFinanceTab('${_vfTab === 'ledger' ? 'wallets' : 'ledger'}')">⇄ ${_vfTab === 'ledger' ? 'Rekap Mitra' : 'Mutasi'}</button>
        <button type="button" class="btn btn-danger btn-sm" onclick="Views.openVoucherExpenseModal()">+ Beban Mitra</button>
      </div>`}

      <div class="ex-summary-bar">
        ${_vfTab === 'guide' ? `<span class="text-muted" style="font-size:11.5px;font-weight:600;">📘 Panduan Lengkap Alur Keuangan, Voucher &amp; Update Otomatis</span>` : (_vfTab === 'wallets' ? `
          <span class="badge" style="background:#0f172a;color:#fff;">● ${rwFiltered.length} / ${Number(rwSum.total_mitra || rwRows.length)} Mitra</span>
          <span>Saldo: <b class="mono" style="color:#4f46e5;">${fmtRp(fSaldo)}</b></span>
          <span class="text-muted">|</span>
          <span>Piutang: <b class="mono" style="color:#d97706;">${fmtRp(fPiutang)}</b></span>
          <span class="text-muted">|</span>
          <span>Setoran/Modal: <b class="mono" style="color:var(--emerald);">${fmtRp(fSetoran)}</b></span>
        ` : `<span class="text-muted" style="font-size:11.5px;font-weight:600;">📊 Laporan Keuangan &amp; Monitoring Penjualan Voucher Reseller</span>`)}
        <div style="margin-left:auto;display:flex;gap:4px;flex-wrap:wrap;">
          <button type="button" class="btn ${_vfTab === 'wallets' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchVoucherFinanceTab('wallets')">Laporan Keuangan</button>
          <button type="button" class="btn ${_vfTab === 'monitoring' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchVoucherFinanceTab('monitoring')">Monitoring Penjualan</button>
          <button type="button" class="btn ${_vfTab === 'profiles' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchVoucherFinanceTab('profiles')">Profit Profil</button>
          <button type="button" class="btn ${_vfTab === 'ledger' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchVoucherFinanceTab('ledger')">Mutasi Kas</button>
          <button type="button" class="btn ${_vfTab === 'expenses' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchVoucherFinanceTab('expenses')">Beban (${expenses.length})</button>
          <button type="button" class="btn ${_vfTab === 'guide' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchVoucherFinanceTab('guide')">📘 Panduan</button>
        </div>
      </div>

      ${_vfTab === 'guide' ? '<div id="vfGuideHost" style="margin-top:10px;"><div class="card text-center text-muted" style="padding:36px;">⏳ Memuat Panduan Alur &amp; Auto-Docs...</div></div>' : ''}

      <div id="vfFilterPanel" class="fin-filter-panel ${(vfFilterOpen && _vfTab !== 'guide') ? '' : 'is-hidden'}" style="margin-bottom:12px;">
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

      ${_vfTab === 'monitoring' ? `
        <div class="card" style="padding:14px 16px;margin-bottom:12px;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
            <span style="font-size:11px;font-weight:800;letter-spacing:0.04em;color:#64748b;text-transform:uppercase;">RINGKASAN PENJUALAN PER PROFIL PAKET</span>
            <span class="text-muted" style="font-size:11px;">${rmPkgCards.length} profil aktif</span>
          </div>
          ${rmPkgCards.length ? `
          <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(235px,1fr));gap:10px;">
            ${rmPkgCards.map(p => `
              <div style="border:1px solid var(--border);border-radius:12px;padding:11px 12px;background:var(--bg-card);">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;margin-bottom:8px;">
                  <b style="font-size:12.5px;color:var(--text-primary);">${esc(p.name)}</b>
                  <span class="badge badge-muted mono inv-tag-xs">${esc(p.dur_tag)}</span>
                </div>
                <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:6px;text-align:center;margin-bottom:8px;">
                  <div style="background:var(--bg-elevated);border-radius:8px;padding:5px 4px;">
                    <div style="font-size:9px;color:var(--text-muted);font-weight:700;">GEN</div>
                    <div class="mono" style="font-size:13px;font-weight:800;">${Number(p.qty_gen || 0)}</div>
                  </div>
                  <div style="background:rgba(16,185,129,0.08);border-radius:8px;padding:5px 4px;">
                    <div style="font-size:9px;color:#059669;font-weight:700;">TERJUAL</div>
                    <div class="mono" style="font-size:13px;font-weight:800;color:#059669;">${Number(p.qty_sold || 0)}</div>
                  </div>
                  <div style="background:rgba(124,58,237,0.08);border-radius:8px;padding:5px 4px;">
                    <div style="font-size:9px;color:#7c3aed;font-weight:700;">STOK</div>
                    <div class="mono" style="font-size:13px;font-weight:800;color:#7c3aed;">${Number(p.qty_stock || 0)}</div>
                  </div>
                </div>
                <div style="display:flex;justify-content:space-between;font-size:11px;margin-bottom:2px;">
                  <span>Omzet: <b class="mono" style="color:var(--emerald);">${fmtRp(p.omzet_terjual || 0)}</b></span>
                  <span class="text-muted">Modal: <b class="mono">${fmtRp(p.modal_isp || 0)}</b></span>
                </div>
                <div style="display:flex;justify-content:space-between;font-size:11px;">
                  <span style="color:#2563eb;">Setor ke ISP: <b class="mono">${fmtRp(p.setor_isp || 0)}</b></span>
                  <span style="color:#d97706;">Laba: <b class="mono">${fmtRp(p.laba_reseller || 0)}</b></span>
                </div>
              </div>
            `).join('')}
          </div>` : '<div class="text-center text-muted" style="padding:28px;">Belum ada penjualan voucher reseller pada periode/filter ini.</div>'}
        </div>

        <div class="card" style="padding:14px 16px;">
          <div class="card-header" style="margin-bottom:10px;flex-wrap:wrap;gap:8px;">
            <div>
              <h3 class="card-title" style="margin:0;">Rekap Penjualan Voucher per Reseller</h3>
              <div class="card-subtitle">Menampilkan ${rmRowsAll.length ? rmStart + 1 : 0}–${Math.min(rmStart + _vfMonPageSize, rmRowsAll.length)} dari ${rmRowsAll.length} reseller • Periode ${esc(monPeriodLbl)}</div>
            </div>
            <div style="display:flex;align-items:center;gap:6px;font-size:12px;">
              <span class="text-muted">Tampilkan:</span>
              <select class="input" style="padding:4px 8px;font-size:11.5px;width:auto;" onchange="Views.setVfMonPageSize(this.value)">
                <option value="10" ${_vfMonPageSize === 10 ? 'selected' : ''}>10 / hal</option>
                <option value="25" ${_vfMonPageSize === 25 ? 'selected' : ''}>25 / hal</option>
                <option value="50" ${_vfMonPageSize === 50 ? 'selected' : ''}>50 / hal</option>
              </select>
            </div>
          </div>
          <div class="table-wrap">
            <table class="data-table gcb-table">
              <thead>
                <tr>
                  <th>RESELLER &amp; WILAYAH</th>
                  <th class="text-right">GENERATE</th>
                  <th>TERJUAL / ONLINE</th>
                  <th class="text-right">SISA STOK</th>
                  <th>RINCIAN PAKET</th>
                  <th class="text-right">MODAL &amp; SETOR ISP</th>
                  <th class="text-right">OMZET &amp; LABA</th>
                  <th class="text-right">AKSI</th>
                </tr>
              </thead>
              <tbody>
                ${rmRowsSlice.length ? rmRowsSlice.map((r, i) => {
                  const bgCol = monColors[i % monColors.length];
                  const topPkgs = (r.pkg_breakdown || []).slice(0, 3);
                  const extraPkgCnt = Math.max(0, (r.pkg_breakdown || []).length - 3);
                  const rKey = r.reseller_id ? `id_${r.reseller_id}` : `name_${String(r.reseller_name || '').toLowerCase()}`;
                  const isExpanded = _vfExpandedResKey === rKey;
                  const totPkgGen = (r.pkg_breakdown || []).reduce((a, p) => a + Number(p.gen || 0), 0);
                  const totPkgSold = (r.pkg_breakdown || []).reduce((a, p) => a + Number(p.sold || 0), 0);
                  const totPkgStock = (r.pkg_breakdown || []).reduce((a, p) => a + Number(p.stock ?? Math.max(0, Number(p.gen || 0) - Number(p.sold || 0))), 0);
                  const totPkgModal = (r.pkg_breakdown || []).reduce((a, p) => a + Number(p.modal || 0), 0);
                  const totPkgOmzet = (r.pkg_breakdown || []).reduce((a, p) => a + Number(p.omzet || 0), 0);
                  const totPkgSetor = (r.pkg_breakdown || []).reduce((a, p) => a + Number(p.setor_isp || 0), 0);
                  const totPkgLaba = (r.pkg_breakdown || []).reduce((a, p) => a + Number(p.laba || 0), 0);
                  return `
                  <tr>
                    <td>
                      <div style="display:flex;align-items:center;gap:9px;">
                        <span style="width:32px;height:32px;border-radius:50%;background:${bgCol};color:#fff;font-weight:800;font-size:12px;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;">${esc(monInitials(r.reseller_name))}</span>
                        <div>
                          <div style="display:flex;align-items:center;gap:5px;flex-wrap:wrap;">
                            <b style="font-size:12.5px;">${esc(r.reseller_name)}</b>
                            <span class="badge badge-muted inv-tag-xs">${esc(r.tier || 'REGULAR')}</span>
                          </div>
                          <div class="text-muted mono" style="font-size:10.5px;">${esc(r.area || 'Pusat')} • ${esc(r.phone || '-')}</div>
                          <div class="text-muted" style="font-size:10.5px;">Saldo Dompet: <b class="mono">${fmtRp(r.wallet_balance || 0)}</b></div>
                        </div>
                      </div>
                    </td>
                    <td class="text-right" style="white-space:nowrap;">
                      <div class="mono" style="font-weight:800;">${Number(r.qty_gen || 0)} pcs</div>
                      <div class="text-muted mono" style="font-size:10px;">${esc(fmtShortMonTs(r.last_gen_at))}</div>
                    </td>
                    <td style="min-width:115px;">
                      <div style="display:flex;justify-content:space-between;font-size:11.5px;font-weight:800;color:var(--emerald);">
                        <span class="mono">${Number(r.qty_sold || 0)} pcs</span>
                        <span class="mono" style="font-size:10.5px;">${Number(r.sell_pct || 0)}%</span>
                      </div>
                      <div style="height:5px;background:var(--bg-elevated);border-radius:4px;overflow:hidden;margin:3px 0;">
                        <div style="width:${Math.min(100, Number(r.sell_pct || 0))}%;height:100%;background:var(--emerald);"></div>
                      </div>
                      <div style="display:flex;gap:8px;font-size:10px;">
                        <span style="color:var(--emerald);font-weight:700;">• ${Number(r.qty_online || 0)} Online</span>
                        ${Number(r.qty_expired || 0) > 0 ? `<span style="color:var(--rose);">🕒 ${Number(r.qty_expired)} Expired</span>` : ''}
                      </div>
                    </td>
                    <td class="text-right" style="white-space:nowrap;">
                      <div class="mono" style="font-weight:800;color:#7c3aed;">${Number(r.qty_stock || 0)} pcs</div>
                      <div class="text-muted mono" style="font-size:10.5px;">${fmtRp(r.stock_value || 0)}</div>
                    </td>
                    <td>
                      <div style="display:flex;gap:4px;flex-wrap:wrap;max-width:210px;">
                        ${topPkgs.map(pk => `<span class="badge badge-info mono inv-tag-xs">${esc(pk.name)}: ${pk.sold}/${pk.gen}</span>`).join('')}
                        ${extraPkgCnt > 0 ? `<span class="text-muted" style="font-size:10.5px;">+${extraPkgCnt} paket</span>` : ''}
                      </div>
                    </td>
                    <td class="text-right" style="white-space:nowrap;">
                      <div class="mono" style="font-weight:800;color:#2563eb;">${fmtRp(r.modal_isp || 0)}</div>
                      <div class="text-muted mono" style="font-size:10.5px;">Setor ke ISP: ${fmtRp(r.setor_isp || 0)}</div>
                      ${Number(r.sisa_setor || 0) > 0 ? `<div><span class="badge badge-warning mono inv-tag-xs">🪙 Sisa Setor: ${fmtRp(r.sisa_setor)}</span></div>` : ''}
                      ${Number(r.paid_partial || 0) > 0 ? `<div style="margin-top:2px;"><span class="badge badge-info mono inv-tag-xs">Sebagian (${fmtRp(r.paid_partial)} masuk)</span></div>` : ''}
                      ${(Number(r.konsinyasi_lunas_amt || 0) > 0 && Number(r.sisa_setor || 0) <= 0) ? `<div style="margin-top:2px;"><span class="badge badge-success mono inv-tag-xs">✓ Konsinyasi Lunas: ${fmtRp(r.konsinyasi_lunas_amt)}</span></div>` : ''}
                    </td>
                    <td class="text-right" style="white-space:nowrap;">
                      <div class="mono" style="font-weight:800;color:var(--emerald);">${fmtRp(r.omzet_terjual || 0)}</div>
                      <div class="mono" style="font-size:10.5px;color:#d97706;">Laba: ${fmtRp(r.laba_reseller || 0)}</div>
                    </td>
                    <td class="text-right" style="white-space:nowrap;">
                      <div style="display:inline-flex;gap:4px;">
                        ${Number(r.sisa_setor || 0) > 0 ? `<button type="button" class="btn btn-emerald btn-sm inv-btn-xs" onclick="App.navigate('reseller_billing')">💰 Terima Setoran</button>` : ''}
                        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" style="${isExpanded ? 'border:1.5px solid #0f172a;font-weight:800;color:#0f172a;' : ''}" onclick="Views.toggleResellerPkgExpand('${escJs(rKey)}')">${isExpanded ? 'Tutup' : 'Paket'}</button>
                        <button type="button" class="btn btn-primary btn-sm inv-btn-xs" onclick="Views.openResellerVouchersModal(${r.reseller_id || 0}, '${escJs(r.reseller_name)}')">Voucher</button>
                      </div>
                    </td>
                  </tr>
                  ${isExpanded ? `
                  <tr style="background:#f8fafc;">
                    <td colspan="8" style="padding:12px 14px;">
                      <div style="font-size:11.5px;font-weight:800;color:#4f46e5;margin-bottom:8px;">Rincian Profil Voucher — ${esc(r.reseller_name)}</div>
                      <div style="border:1px solid var(--border);border-radius:10px;overflow:hidden;background:var(--bg-card);">
                        <table class="data-table gcb-table" style="margin:0;">
                          <thead>
                            <tr>
                              <th>PROFIL PAKET</th>
                              <th>DURASI</th>
                              <th class="text-right">GENERATE</th>
                              <th class="text-right">TERJUAL</th>
                              <th class="text-right">SISA STOK</th>
                              <th class="text-right">MODAL ISP (GEN)</th>
                              <th class="text-right">OMZET TERJUAL</th>
                              <th class="text-right">SETOR KE ISP</th>
                              <th class="text-right">LABA RESELLER</th>
                            </tr>
                          </thead>
                          <tbody>
                            ${(r.pkg_breakdown || []).map(pk => {
                              const pkStock = Number(pk.stock ?? Math.max(0, Number(pk.gen || 0) - Number(pk.sold || 0)));
                              const pkBelum = Number(pk.belum_setor || 0);
                              const pkSetor = Number(pk.setor_isp || 0);
                              return `
                              <tr>
                                <td><b>${esc(pk.name)}</b></td>
                                <td class="mono text-muted">${esc(pk.dur_tag || '-')}</td>
                                <td class="text-right mono">${Number(pk.gen || 0)}</td>
                                <td class="text-right mono" style="font-weight:700;">${Number(pk.sold || 0)}</td>
                                <td class="text-right mono">${pkStock}</td>
                                <td class="text-right mono">${fmtRp(pk.modal || 0)}</td>
                                <td class="text-right mono" style="font-weight:700;">${fmtRp(pk.omzet || 0)}</td>
                                <td class="text-right" style="white-space:nowrap;">
                                  <div class="mono" style="font-weight:700;">${fmtRp(pkSetor)}</div>
                                  ${pkBelum > 0 ? `<div style="font-size:10px;color:#b45309;font-weight:700;">Belum setor: ${fmtRp(pkBelum)}</div>` : (pkSetor > 0 ? `<div style="font-size:10px;color:#059669;font-weight:700;">✓ Disetor: ${fmtRp(pkSetor)}</div>` : '')}
                                </td>
                                <td class="text-right mono" style="font-weight:700;">${fmtRp(pk.laba || 0)}</td>
                              </tr>`;
                            }).join('')}
                            <tr style="background:#f8fafc;font-weight:800;border-top:1.5px solid var(--border);">
                              <td colspan="2" style="font-size:11px;letter-spacing:0.03em;">TOTAL ${esc(String(r.reseller_name || '').toUpperCase())}</td>
                              <td class="text-right mono">${totPkgGen}</td>
                              <td class="text-right mono">${totPkgSold}</td>
                              <td class="text-right mono">${totPkgStock}</td>
                              <td class="text-right mono">${fmtRp(totPkgModal)}</td>
                              <td class="text-right mono">${fmtRp(totPkgOmzet)}</td>
                              <td class="text-right mono">${fmtRp(totPkgSetor)}</td>
                              <td class="text-right mono">${fmtRp(totPkgLaba)}</td>
                            </tr>
                          </tbody>
                        </table>
                      </div>
                    </td>
                  </tr>` : ''}`;
                }).join('') : '<tr><td colspan="8" class="text-center text-muted" style="padding:36px;">Belum ada aktivitas penjualan reseller pada filter ini.</td></tr>'}
              </tbody>
            </table>
          </div>
          ${rmRowsAll.length > _vfMonPageSize ? `
          <div style="display:flex;justify-content:space-between;align-items:center;padding-top:10px;border-top:1px solid var(--border);margin-top:8px;font-size:12px;">
            <div class="text-muted">Hal ${_vfMonPage} / ${rmTotalPages}</div>
            <div style="display:flex;gap:6px;">
              <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" ${_vfMonPage <= 1 ? 'disabled' : ''} onclick="Views.goVfMonPage(${_vfMonPage - 1})">← Sebelumnya</button>
              <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" ${_vfMonPage >= rmTotalPages ? 'disabled' : ''} onclick="Views.goVfMonPage(${_vfMonPage + 1})">Berikutnya →</button>
            </div>
          </div>` : ''}
        </div>
      ` : ''}

      <div class="card" style="padding:14px 16px;${(_vfTab === 'monitoring' || _vfTab === 'guide') ? 'display:none;' : ''}">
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
                    <td class="text-right">
                      <div class="mono" style="font-weight:700;color:${Number(r.sisa_piutang || 0) > 0 ? '#e11d48' : 'var(--text-muted)'};">${fmtRp(r.sisa_piutang || 0)}</div>
                      ${Number(r.sisa_piutang || 0) > 0 ? '<div style="font-size:10px;color:#d97706;font-weight:700;">⚠ Perlu ditagih</div>' : ''}
                    </td>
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
  if (_vfTab === 'guide') {
    const gHost = document.getElementById('vfGuideHost');
    if (gHost) {
      await system_guide(gHost);
    }
  }
}

function openVoucherFinanceGuide() {
  _vfTab = 'guide';
  if (window.App?.navigate) {
    window.App.navigate('voucher_finance');
  } else {
    const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (el) voucher_finance(el, 'guide');
  }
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
  if (_vfTab === 'monitoring') {
    const hdr = ['Kode,Nama Reseller,Tier,Area,No WA,Saldo Dompet,Generate (pcs),Terjual (pcs),Online (pcs),Expired (pcs),Sisa Stok (pcs),Nilai Stok,Modal ISP,Setor ISP,Sisa Setor,Omzet Terjual,Laba Reseller'];
    const rows = (_vfMonRowsCache || []).map(r => [
      r.code || '',
      `"${String(r.reseller_name || '').replace(/"/g, '""')}"`,
      r.tier || 'REGULAR',
      `"${String(r.area || '').replace(/"/g, '""')}"`,
      r.phone || '',
      r.wallet_balance || 0,
      r.qty_gen || 0,
      r.qty_sold || 0,
      r.qty_online || 0,
      r.qty_expired || 0,
      r.qty_stock || 0,
      r.stock_value || 0,
      r.modal_isp || 0,
      r.setor_isp || 0,
      r.sisa_setor || 0,
      r.omzet_terjual || 0,
      r.laba_reseller || 0,
    ].join(','));
    const blob = new Blob(['\uFEFF' + hdr.concat(rows).join('\n')], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `monitoring-penjualan-reseller-${new Date().toISOString().slice(0, 10)}.csv`;
    a.click();
    return;
  }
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

function setVfMonPageSize(sz) {
  _vfMonPageSize = Math.max(10, Number(sz || 10));
  _vfMonPage = 1;
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) voucher_finance(el);
}

function goVfMonPage(page) {
  _vfMonPage = Math.max(1, Number(page || 1));
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) voucher_finance(el);
}

function toggleResellerPkgExpand(rKey) {
  _vfExpandedResKey = (_vfExpandedResKey === rKey) ? null : rKey;
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) voucher_finance(el);
}

function renderResellerVouchersModalBody(keepSearchFocus = false) {
  const st = _vfVcrModalState;
  const host = document.getElementById('vfVcrModalBodyWrap');
  if (!st || !host) return;
  const prevInp = keepSearchFocus ? document.getElementById('vfVcrSearchInp') : null;
  const prevSelStart = (prevInp && typeof prevInp.selectionStart === 'number') ? prevInp.selectionStart : null;
  const res = st.reseller || {};
  const allItems = st.items || [];

  const dateFiltered = allItems.filter(it => {
    const rawDt = st.dateField === 'used' ? (it.used_at || '') : (it.created_at || '');
    const day = String(rawDt).slice(0, 10);
    if (st.dateFrom && (!day || day < st.dateFrom)) return false;
    if (st.dateTo && (!day || day > st.dateTo)) return false;
    return true;
  });

  const qLow = String(st.q || '').trim().toLowerCase();
  const searched = qLow ? dateFiltered.filter(it =>
    String(it.code || '').toLowerCase().includes(qLow)
    || String(it.package_name || '').toLowerCase().includes(qLow)
    || String(it.buyer_name || '').toLowerCase().includes(qLow)
  ) : dateFiltered;

  const cntAll = searched.length;
  const cntSold = searched.filter(it => it.is_sold).length;
  const cntStock = searched.filter(it => !it.is_sold && !it.is_expired).length;
  const cntExp = searched.filter(it => it.is_expired).length;

  const filtered = searched.filter(it => {
    if (st.statusTab === 'sold') return Boolean(it.is_sold);
    if (st.statusTab === 'stock') return !it.is_sold && !it.is_expired;
    if (st.statusTab === 'expired') return Boolean(it.is_expired);
    return true;
  });
  st._lastFiltered = filtered;

  const totPages = Math.max(1, Math.ceil(filtered.length / st.pageSize));
  if (st.page > totPages) st.page = totPages;
  if (st.page < 1) st.page = 1;
  const start = (st.page - 1) * st.pageSize;
  const slice = filtered.slice(start, start + st.pageSize);

  const sumModal = filtered.reduce((a, it) => a + Number(it.modal_isp || 0), 0);
  const sumSetor = filtered.reduce((a, it) => a + Number(it.setor_amt || 0), 0);
  const sumGross = filtered.reduce((a, it) => a + Number(it.price || 0), 0);
  const sumOmzetSold = filtered.filter(it => it.is_sold).reduce((a, it) => a + Number(it.price || 0), 0);
  const sumLaba = filtered.reduce((a, it) => a + Number(it.laba || 0), 0);
  const sumLabaSold = filtered.filter(it => it.is_sold).reduce((a, it) => a + Number(it.laba || 0), 0);

  const fmtIndoDate = (dt) => {
    if (!dt) return '-';
    const p = String(dt).slice(0, 10).split('-');
    if (p.length !== 3) return dt;
    const m = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    return `${Number(p[2])} ${m[Math.max(0, Number(p[1]) - 1)] || p[1]} ${p[0]}`;
  };
  const fmtHm = (dt) => String(dt || '').slice(11, 16).replace(':', '.') || '-';
  const tabNameMap = { all: 'Semua', sold: 'Terjual / Terpakai', stock: 'Stok Tersedia', expired: 'Expired' };
  const periodTxt = (st.dateFrom || st.dateTo) ? `Periode ${st.dateFrom || '...'} s.d. ${st.dateTo || '...'}` : 'Semua Waktu';
  const initials = String(res.name || 'RS').trim().split(/\s+/).filter(Boolean).map(w => w[0]).slice(0, 2).join('').toUpperCase() || 'RS';

  host.innerHTML = `
    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;padding-bottom:12px;border-bottom:1px solid var(--border);margin-bottom:12px;">
      <div style="display:flex;align-items:center;gap:10px;">
        <span style="width:36px;height:36px;border-radius:10px;background:#4f46e5;color:#fff;font-weight:800;font-size:13px;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;">${esc(initials)}</span>
        <div>
          <div style="display:flex;align-items:center;gap:7px;flex-wrap:wrap;">
            <b style="font-size:15px;">Detail Voucher — ${esc(res.name)}</b>
            ${res.area ? `<span class="badge badge-success inv-tag-xs">📍 ${esc(res.area)}</span>` : ''}
          </div>
          <div class="text-muted" style="font-size:11.5px;margin-top:2px;">${esc(periodTxt)} • <span style="color:#4f46e5;font-weight:700;">${st.dateField === 'used' ? 'Tgl Terpakai' : 'Tgl Generate'}</span> • Total <b>${filtered.length}</b> voucher</div>
        </div>
      </div>
      <button type="button" class="btn btn-sm" style="background:#0f172a;color:#fff;font-weight:700;" onclick="Views.printResellerVouchersModal()">🖨 Print</button>
    </div>

    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:10px;">
      <div class="ex-card-tabs">
        <button type="button" class="ex-card-tab-btn ${st.statusTab === 'all' ? 'is-active' : ''}" onclick="Views.setVfVcrTab('all')">Semua <span class="ex-ch-cnt">${cntAll}</span></button>
        <button type="button" class="ex-card-tab-btn ${st.statusTab === 'sold' ? 'is-active' : ''}" onclick="Views.setVfVcrTab('sold')">Terjual / Terpakai <span class="ex-ch-cnt">${cntSold}</span></button>
        <button type="button" class="ex-card-tab-btn ${st.statusTab === 'stock' ? 'is-active' : ''}" onclick="Views.setVfVcrTab('stock')">Stok Tersedia <span class="ex-ch-cnt">${cntStock}</span></button>
        <button type="button" class="ex-card-tab-btn ${st.statusTab === 'expired' ? 'is-active' : ''}" onclick="Views.setVfVcrTab('expired')">Expired <span class="ex-ch-cnt">${cntExp}</span></button>
      </div>
      <input id="vfVcrSearchInp" class="input" style="max-width:250px;padding:6px 10px;font-size:12px;" value="${esc(st.q)}" placeholder="Cari kode / profil / pembeli..." oninput="Views.setVfVcrQuery(this.value)">
    </div>

    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:12px;">
      <div style="display:flex;gap:5px;flex-wrap:wrap;">
        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" style="${st.preset === 'today' ? 'background:#0f172a;color:#fff;' : ''}" onclick="Views.setVfVcrPreset('today')">Hari Ini</button>
        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" style="${st.preset === '7d' ? 'background:#0f172a;color:#fff;' : ''}" onclick="Views.setVfVcrPreset('7d')">7 Hari</button>
        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" style="${st.preset === 'month' ? 'background:#0f172a;color:#fff;' : ''}" onclick="Views.setVfVcrPreset('month')">Bulan Ini</button>
        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" style="${st.preset === 'prev_month' ? 'background:#0f172a;color:#fff;' : ''}" onclick="Views.setVfVcrPreset('prev_month')">Bulan Lalu</button>
        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" style="${st.preset === 'all' ? 'background:#0f172a;color:#fff;' : ''}" onclick="Views.setVfVcrPreset('all')">Semua Waktu</button>
      </div>
      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;font-size:11px;">
        <span class="text-muted">DARI</span>
        <input type="date" class="input mono" style="width:auto;padding:4px 7px;font-size:11px;" value="${esc(st.dateFrom)}" onchange="Views.setVfVcrDate('from', this.value)">
        <span>–</span>
        <span class="text-muted">SAMPAI</span>
        <input type="date" class="input mono" style="width:auto;padding:4px 7px;font-size:11px;" value="${esc(st.dateTo)}" onchange="Views.setVfVcrDate('to', this.value)">
        <div style="display:inline-flex;border:1px solid var(--border);border-radius:8px;overflow:hidden;">
          <button type="button" class="btn btn-sm inv-btn-xs" style="border-radius:0;${st.dateField === 'created' ? 'background:#eef2ff;color:#4f46e5;font-weight:800;' : 'background:transparent;'}" onclick="Views.setVfVcrDateField('created')">Tgl Generate</button>
          <button type="button" class="btn btn-sm inv-btn-xs" style="border-radius:0;${st.dateField === 'used' ? 'background:#eef2ff;color:#4f46e5;font-weight:800;' : 'background:transparent;'}" onclick="Views.setVfVcrDateField('used')">Tgl Terpakai</button>
        </div>
        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.setVfVcrPreset('all')">↺ Reset</button>
      </div>
    </div>

    <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-bottom:12px;">
      <div style="padding:9px 11px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);">
        <div style="font-size:9.5px;font-weight:800;color:#64748b;text-transform:uppercase;">FILTER AKTIF</div>
        <div style="font-size:13.5px;font-weight:800;margin-top:2px;">${filtered.length} Voucher <span class="text-muted" style="font-weight:600;font-size:11px;">(${esc(tabNameMap[st.statusTab] || 'Semua')})</span></div>
      </div>
      <div style="padding:9px 11px;border-radius:10px;background:rgba(37,99,235,0.06);border:1px solid rgba(37,99,235,0.2);">
        <div style="font-size:9.5px;font-weight:800;color:#2563eb;text-transform:uppercase;">MODAL ISP (DAFTAR INI)</div>
        <div class="mono" style="font-size:13.5px;font-weight:800;color:#1d4ed8;margin-top:2px;">${fmtRp(sumModal)} <span style="font-size:10.5px;font-weight:600;">• Setor: ${fmtRp(sumSetor)}</span></div>
      </div>
      <div style="padding:9px 11px;border-radius:10px;background:rgba(16,185,129,0.07);border:1px solid rgba(16,185,129,0.25);">
        <div style="font-size:9.5px;font-weight:800;color:#059669;text-transform:uppercase;">HARGA JUAL / OMZET</div>
        <div class="mono" style="font-size:13.5px;font-weight:800;color:#047857;margin-top:2px;">${fmtRp(sumGross)} <span style="font-size:10.5px;font-weight:600;">• Terjual: ${fmtRp(sumOmzetSold)}</span></div>
      </div>
      <div style="padding:9px 11px;border-radius:10px;background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.25);">
        <div style="font-size:9.5px;font-weight:800;color:#b45309;text-transform:uppercase;">LABA RESELLER</div>
        <div class="mono" style="font-size:13.5px;font-weight:800;color:#b45309;margin-top:2px;">${fmtRp(sumLaba)} <span style="font-size:10.5px;font-weight:600;">• Terjual: ${fmtRp(sumLabaSold)}</span></div>
      </div>
    </div>

    <div class="table-wrap" style="max-height:360px;overflow:auto;border:1px solid var(--border);border-radius:10px;">
      <table class="data-table gcb-table" style="margin:0;">
        <thead>
          <tr>
            <th>NO</th>
            <th>KODE / USER</th>
            <th>PROFIL PAKET</th>
            <th>STATUS</th>
            <th class="text-right">MODAL ISP</th>
            <th class="text-right">HARGA JUAL</th>
            <th class="text-right">LABA</th>
            <th>TGL GENERATE</th>
            <th>TGL TERPAKAI</th>
          </tr>
        </thead>
        <tbody>
          ${slice.length ? slice.map((it, idx) => `
            <tr>
              <td class="mono text-muted">${start + idx + 1}</td>
              <td>
                <div class="mono" style="font-weight:800;font-size:12.5px;color:#0f172a;">${esc(it.code)}</div>
                <div style="font-size:10px;color:#7c3aed;font-weight:600;">🤝 ${esc(it.buyer_name || res.name)}</div>
              </td>
              <td>
                <div style="font-weight:700;font-size:12px;">${esc(it.package_name)}</div>
                <div class="text-muted mono" style="font-size:10px;">⏱ ${esc(it.dur_tag)}</div>
              </td>
              <td style="white-space:nowrap;">
                <div style="display:flex;gap:4px;flex-wrap:wrap;">
                  ${it.is_sold ? '<span class="badge badge-success inv-tag-xs">TERJUAL</span>' : '<span class="badge badge-muted inv-tag-xs">TERSEDIA</span>'}
                  ${it.is_expired ? '<span class="badge badge-danger inv-tag-xs">EXPIRED</span>' : ''}
                </div>
                ${it.is_disetor ? '<div style="margin-top:2px;"><span class="badge badge-success inv-tag-xs">✓ Disetor</span></div>' : ''}
              </td>
              <td class="text-right mono" style="font-weight:700;color:#2563eb;">${fmtRp(it.modal_isp)}</td>
              <td class="text-right mono" style="font-weight:700;">${fmtRp(it.price)}</td>
              <td class="text-right mono" style="font-weight:700;color:#d97706;">${fmtRp(it.laba)}</td>
              <td style="white-space:nowrap;">
                <div style="font-weight:700;font-size:11.5px;">${esc(fmtIndoDate(it.created_at))}</div>
                <div class="text-muted mono" style="font-size:10px;">${esc(fmtHm(it.created_at))} WIB</div>
              </td>
              <td style="white-space:nowrap;">
                ${it.used_at ? `
                  <div style="font-weight:700;font-size:11.5px;">${esc(fmtIndoDate(it.used_at))} <span class="text-muted">• ${esc(fmtHm(it.used_at))}</span></div>
                  ${it.expires_at ? `<div class="mono" style="font-size:10px;color:${it.is_expired ? '#e11d48' : 'var(--text-muted)'};">${it.is_expired ? 'Habis: ' : 's.d. '}${esc(fmtIndoDate(it.expires_at).slice(0, 6))}, ${esc(fmtHm(it.expires_at))}</div>` : ''}
                ` : '<span class="text-muted">-</span>'}
              </td>
            </tr>
          `).join('') : '<tr><td colspan="9" class="text-center text-muted" style="padding:28px;">Tidak ada voucher yang cocok dengan filter ini.</td></tr>'}
        </tbody>
        ${filtered.length ? `
        <tfoot>
          <tr style="background:#f8fafc;font-weight:800;border-top:1.5px solid var(--border);">
            <td colspan="4" style="font-size:11px;">TOTAL ${filtered.length} VOUCHER (FILTER AKTIF)</td>
            <td class="text-right mono" style="color:#2563eb;">${fmtRp(sumModal)}</td>
            <td class="text-right mono">${fmtRp(sumGross)}</td>
            <td class="text-right mono" style="color:#d97706;">${fmtRp(sumLaba)}</td>
            <td colspan="2"></td>
          </tr>
        </tfoot>` : ''}
      </table>
    </div>

    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-top:10px;font-size:11.5px;">
      <div style="display:flex;align-items:center;gap:8px;">
        <span class="text-muted">Hal. <b>${st.page} / ${totPages}</b> (${filtered.length} voucher dimuat)</span>
        <select class="input" style="padding:3px 8px;font-size:11px;width:auto;" onchange="Views.setVfVcrPageSize(this.value)">
          ${[15, 25, 50, 100].map(sz => `<option value="${sz}" ${st.pageSize === sz ? 'selected' : ''}>${sz} / hal</option>`).join('')}
        </select>
      </div>
      <div style="display:flex;gap:6px;">
        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" ${st.page <= 1 ? 'disabled' : ''} onclick="Views.goVfVcrPage(${st.page - 1})">← Sebelumnya</button>
        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" ${st.page >= totPages ? 'disabled' : ''} onclick="Views.goVfVcrPage(${st.page + 1})">Berikutnya →</button>
      </div>
    </div>
  `;
  if (keepSearchFocus) {
    const newInp = document.getElementById('vfVcrSearchInp');
    if (newInp && typeof newInp.focus === 'function') {
      newInp.focus();
      const pos = prevSelStart !== null ? prevSelStart : String(newInp.value || '').length;
      if (typeof newInp.setSelectionRange === 'function') {
        newInp.setSelectionRange(pos, pos);
      }
    }
  }
}

function fmtLocalYmd(d) {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

async function openResellerVouchersModal(resellerId, resellerName) {
  openModal(`🎫 Detail Voucher — ${esc(resellerName || 'Reseller')}`, '<div id="vfVcrModalBodyWrap" style="padding:32px;text-align:center;" class="text-muted">⏳ Memuat detail voucher...</div>', 960);
  try {
    const res = await api('voucher_finance_reseller_vouchers', { params: { reseller_id: resellerId || 0, reseller_name: resellerName || '' } });
    const d = res.data || {};
    const now = new Date();
    const curMonth = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
    const initFrom = _vfFilters.date_from || (curMonth + '-01');
    const initTo = _vfFilters.date_to || fmtLocalYmd(now);
    _vfVcrModalState = {
      reseller: d.reseller || { id: resellerId, name: resellerName },
      items: d.items || [],
      statusTab: 'all',
      q: '',
      preset: _vfFilters.period === 'all' ? 'all' : 'month',
      dateFrom: _vfFilters.period === 'all' ? '' : initFrom,
      dateTo: _vfFilters.period === 'all' ? '' : initTo,
      dateField: 'created',
      page: 1,
      pageSize: 15,
      _lastFiltered: [],
    };
    renderResellerVouchersModalBody(false);
  } catch (err) {
    const host = document.getElementById('vfVcrModalBodyWrap');
    if (host) host.innerHTML = `<div style="color:var(--rose);font-weight:700;">⚠ ${esc(err.message)}</div>`;
  }
}

function setVfVcrTab(tab) { if (_vfVcrModalState) { _vfVcrModalState.statusTab = tab; _vfVcrModalState.page = 1; renderResellerVouchersModalBody(false); } }
function setVfVcrQuery(q) { if (_vfVcrModalState) { _vfVcrModalState.q = q; _vfVcrModalState.page = 1; renderResellerVouchersModalBody(true); } }
function setVfVcrDateField(f) { if (_vfVcrModalState) { _vfVcrModalState.dateField = f; _vfVcrModalState.page = 1; renderResellerVouchersModalBody(false); } }
function setVfVcrPageSize(sz) { if (_vfVcrModalState) { _vfVcrModalState.pageSize = Math.max(15, Number(sz || 15)); _vfVcrModalState.page = 1; renderResellerVouchersModalBody(false); } }
function goVfVcrPage(p) { if (_vfVcrModalState) { _vfVcrModalState.page = Math.max(1, Number(p || 1)); renderResellerVouchersModalBody(false); } }
function setVfVcrDate(bound, val) {
  if (!_vfVcrModalState) return;
  _vfVcrModalState.preset = '';
  if (bound === 'from') _vfVcrModalState.dateFrom = val || '';
  else _vfVcrModalState.dateTo = val || '';
  _vfVcrModalState.page = 1;
  renderResellerVouchersModalBody(false);
}
function setVfVcrPreset(preset) {
  if (!_vfVcrModalState) return;
  _vfVcrModalState.preset = preset;
  const now = new Date();
  if (preset === 'today') {
    _vfVcrModalState.dateFrom = fmtLocalYmd(now);
    _vfVcrModalState.dateTo = fmtLocalYmd(now);
  } else if (preset === '7d') {
    const d0 = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 6);
    _vfVcrModalState.dateFrom = fmtLocalYmd(d0);
    _vfVcrModalState.dateTo = fmtLocalYmd(now);
  } else if (preset === 'month') {
    _vfVcrModalState.dateFrom = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-01`;
    _vfVcrModalState.dateTo = fmtLocalYmd(now);
  } else if (preset === 'prev_month') {
    const pmFirst = new Date(now.getFullYear(), now.getMonth() - 1, 1);
    const pmLast = new Date(now.getFullYear(), now.getMonth(), 0);
    _vfVcrModalState.dateFrom = fmtLocalYmd(pmFirst);
    _vfVcrModalState.dateTo = fmtLocalYmd(pmLast);
  } else {
    _vfVcrModalState.dateFrom = '';
    _vfVcrModalState.dateTo = '';
  }
  _vfVcrModalState.page = 1;
  renderResellerVouchersModalBody(false);
}
function printResellerVouchersModal() {
  const st = _vfVcrModalState;
  if (!st) return;
  const rows = st._lastFiltered || [];
  const w = window.open('', '_blank', 'width=960,height=720');
  if (!w) return;
  const sumModal = rows.reduce((a, it) => a + Number(it.modal_isp || 0), 0);
  const sumGross = rows.reduce((a, it) => a + Number(it.price || 0), 0);
  const sumLaba = rows.reduce((a, it) => a + Number(it.laba || 0), 0);
  w.document.open();
  w.document.write(`<!DOCTYPE html><html><head><title>Detail Voucher — ${esc(st.reseller?.name || 'Reseller')}</title><style>body{font-family:Arial,sans-serif;padding:20px;font-size:12px}table{width:100%;border-collapse:collapse;margin-top:12px}th,td{border:1px solid #cbd5e1;padding:6px 8px;text-align:left}th{background:#f1f5f9}.r{text-align:right}</style></head><body><h2>Detail Voucher — ${esc(st.reseller?.name || 'Reseller')}</h2><div>Area: ${esc(st.reseller?.area || '-')} | Total: ${rows.length} voucher | Modal ISP: ${fmtRp(sumModal)} | Omzet: ${fmtRp(sumGross)} | Laba: ${fmtRp(sumLaba)}</div><table><thead><tr><th>No</th><th>Kode</th><th>Paket</th><th>Status</th><th class="r">Modal ISP</th><th class="r">Harga Jual</th><th class="r">Laba</th><th>Tgl Generate</th><th>Tgl Terpakai</th></tr></thead><tbody>${rows.map((it, i) => `<tr><td>${i + 1}</td><td><b>${esc(it.code)}</b></td><td>${esc(it.package_name)} (${esc(it.dur_tag)})</td><td>${it.is_sold ? 'TERJUAL' : 'TERSEDIA'}${it.is_expired ? ' / EXPIRED' : ''}</td><td class="r">${fmtRp(it.modal_isp)}</td><td class="r">${fmtRp(it.price)}</td><td class="r">${fmtRp(it.laba)}</td><td>${esc(it.created_at || '-')}</td><td>${esc(it.used_at || '-')}</td></tr>`).join('')}</tbody></table><script>window.print();</script></body></html>`);
  w.document.close();
}

function openResellerPkgModal(resellerId, resellerName) {
  const row = (_vfMonRowsCache || []).find(x => (resellerId && Number(x.reseller_id) === Number(resellerId)) || String(x.reseller_name) === String(resellerName));
  if (!row) return;
  const pkgs = row.pkg_breakdown || [];
  openModal(`📦 Rincian Paket — ${esc(row.reseller_name)}`, `
    <div class="table-wrap">
      <table class="data-table gcb-table">
        <thead>
          <tr><th>Profil Paket</th><th class="text-right">Terjual / Gen</th><th class="text-right">Omzet</th><th class="text-right">Modal ISP</th><th class="text-right">Laba Mitra</th></tr>
        </thead>
        <tbody>
          ${pkgs.length ? pkgs.map(p => `
            <tr>
              <td><b>${esc(p.name)}</b></td>
              <td class="text-right mono">${p.sold} / ${p.gen}</td>
              <td class="text-right mono" style="color:var(--emerald);">${fmtRp(p.omzet)}</td>
              <td class="text-right mono">${fmtRp(p.modal)}</td>
              <td class="text-right mono" style="color:#d97706;">${fmtRp(p.laba)}</td>
            </tr>
          `).join('') : '<tr><td colspan="5" class="text-center text-muted" style="padding:24px;">Tidak ada data paket.</td></tr>'}
        </tbody>
      </table>
    </div>
    <div style="display:flex;justify-content:flex-end;margin-top:12px;">
      <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Tutup</button>
    </div>
  `, 560);
}

export const exportsMap = {
  voucher_finance,
  switchVoucherFinanceTab,
  setFinanceWalletFilter,
  setVfMonPageSize,
  goVfMonPage,
  toggleResellerPkgExpand,
  openResellerVouchersModal,
  setVfVcrTab,
  setVfVcrQuery,
  setVfVcrDateField,
  setVfVcrPageSize,
  goVfVcrPage,
  setVfVcrDate,
  setVfVcrPreset,
  printResellerVouchersModal,
  openResellerPkgModal,
  exportFinanceWalletsCsv,
  applyVoucherFinanceFilters,
  resetVoucherFinanceFilters,
  goVoucherFinancePage,
  openVoucherExpenseModal,
  openVoucherFinanceGuide,
};
