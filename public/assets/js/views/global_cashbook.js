/**
 * VizBill — Keuangan & Buku Kas Global (Terpadu: Multi-Akun Kas, Mutasi Saldo Berjalan & Laporan Laba Rugi)
 */
import { api, fmtRp, esc, escJs, toast, openModal, closeModal, navigate, isFinFilterOpen, renderFinFilterToggle, renderFinKpis } from './shared.js?v=12.06';

let _gcbTab = 'ledger'; // 'ledger' | 'report'
let _gcbFilters = {
  period: new Date().toISOString().slice(0, 7),
  date_from: '',
  date_to: '',
  account_id: 'all',
  direction: 'all',
  source: 'all',
  q: '',
};
let _gcbPage = 1;
let _gcbPageSize = 15;
let _gcbBreakTab = 'in';
let _gcbAccountsCache = [];
let _gcbManualInCats = ['Pemasukan Lain-lain', 'Suntikan Modal / Investasi', 'Penjualan Perangkat / ONT / Kabel'];
let _gcbManualOutCats = ['Pengeluaran Kas Kecil (Petty Cash)', 'Penarikan Prive / Dividen Owner', 'Operasional Kantor & Umum'];

function buildGcbUrl(base, extra = {}) {
  const sp = new URLSearchParams({
    period: _gcbFilters.period || 'all',
    date_from: _gcbFilters.date_from || '',
    date_to: _gcbFilters.date_to || '',
    account_id: _gcbFilters.account_id || 'all',
    direction: _gcbFilters.direction || 'all',
    source: _gcbFilters.source || 'all',
    q: _gcbFilters.q || '',
    ...extra,
  });
  if (window.App?.state?.selectedPopId) {
    sp.set('pop_id', String(window.App.state.selectedPopId));
  }
  return base + sp.toString();
}

function renderCashflowSvg(series) {
  if (!series || !series.length) {
    return '<div class="text-muted text-center" style="padding:46px 12px;font-size:12.5px;">Belum ada transaksi kas pada periode ini.</div>';
  }
  const bars = series.slice(-14);
  const maxVal = Math.max(10000, ...bars.map(d => Math.max(Number(d.in || 0), Number(d.out || 0))));
  const w = Math.max(440, bars.length * 40);
  const h = 156;
  const padL = 8;
  const padB = 26;
  const ch = h - padB - 14;
  const slotW = (w - padL * 2) / bars.length;

  const rects = bars.map((d, idx) => {
    const x = padL + idx * slotW + 4;
    const bw = Math.max(10, slotW - 10);
    const halfW = Math.max(4, Math.floor((bw - 2) / 2));
    const inH = Number(d.in || 0) > 0 ? Math.max(2, Math.round((Number(d.in || 0) / maxVal) * ch)) : 0;
    const outH = Number(d.out || 0) > 0 ? Math.max(2, Math.round((Number(d.out || 0) / maxVal) * ch)) : 0;
    return `
      <g>
        <title>${esc(d.date)} • Masuk: ${fmtRp(d.in)} | Keluar: ${fmtRp(d.out)}</title>
        ${inH > 0 ? `<rect x="${x}" y="${14 + ch - inH}" width="${halfW}" height="${inH}" rx="3" fill="#059669"></rect>` : ''}
        ${outH > 0 ? `<rect x="${x + halfW + 2}" y="${14 + ch - outH}" width="${halfW}" height="${outH}" rx="3" fill="#e11d48" opacity="0.82"></rect>` : ''}
        <text x="${x + bw / 2}" y="${h - 8}" text-anchor="middle" font-size="9.5" fill="#64748b" font-family="JetBrains Mono, monospace">${esc(d.label || d.date.slice(5))}</text>
      </g>`;
  }).join('');

  return `
    <div style="overflow-x:auto;">
      <svg viewBox="0 0 ${w} ${h}" style="width:100%;min-width:340px;height:175px;display:block;">
        <line x1="6" y1="${14 + ch}" x2="${w - 6}" y2="${14 + ch}" stroke="#e2e8f0" stroke-width="1"/>
        ${rects}
      </svg>
    </div>
    <div style="display:flex;gap:14px;font-size:11px;color:var(--text-muted);justify-content:center;margin-top:4px;">
      <span><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:#059669;margin-right:4px;"></span>Uang Masuk</span>
      <span><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:#e11d48;opacity:0.82;margin-right:4px;"></span>Uang Keluar</span>
    </div>
  `;
}

export async function global_cashbook(el, forcedTab = null) {
  if (forcedTab === 'ledger' || forcedTab === 'report') {
    _gcbTab = forcedTab;
  }

  const res = await api('global_cashbook', {
    params: {
      period: _gcbFilters.period,
      date_from: _gcbFilters.date_from,
      date_to: _gcbFilters.date_to,
      account_id: _gcbFilters.account_id,
      direction: _gcbFilters.direction,
      source: _gcbFilters.source,
      q: _gcbFilters.q,
    },
  });
  const d = res.data || {};
  const s = d.summary || {};
  const accounts = d.accounts || [];
  const allRows = d.ledger || [];
  const periods = d.periods || [];
  const inBr = d.in_breakdown || [];
  const outBr = d.out_breakdown || [];
  const pend = d.pending_detail || {};
  _gcbAccountsCache = accounts;
  if (Array.isArray(d.manual_in_cats) && d.manual_in_cats.length) _gcbManualInCats = d.manual_in_cats;
  if (Array.isArray(d.manual_out_cats) && d.manual_out_cats.length) _gcbManualOutCats = d.manual_out_cats;

  const totalRows = allRows.length;
  const totalPages = Math.max(1, Math.ceil(totalRows / _gcbPageSize));
  if (_gcbPage > totalPages) _gcbPage = totalPages;
  if (_gcbPage < 1) _gcbPage = 1;
  const startIdx = (_gcbPage - 1) * _gcbPageSize;
  const rows = allRows.slice(startIdx, startIdx + _gcbPageSize);

  const hasFilter = Boolean(
    _gcbFilters.date_from || _gcbFilters.date_to || _gcbFilters.account_id !== 'all'
    || _gcbFilters.direction !== 'all' || _gcbFilters.source !== 'all' || _gcbFilters.q
  );

  const totalAllAccountsLive = accounts.reduce((acc, a) => acc + Number(a.live_balance || 0), 0);
  const totalPosAccountsLive = accounts.reduce((acc, a) => acc + Math.max(0, Number(a.live_balance || 0)), 0);
  const selectedAccObj = _gcbFilters.account_id !== 'all' ? accounts.find(a => String(a.id) === String(_gcbFilters.account_id)) : null;
  const shownCashNow = selectedAccObj ? Number(s.global_cash_now ?? selectedAccObj.live_balance ?? 0) : totalAllAccountsLive;
  const surplusDonor = accounts.slice().sort((a, b) => Number(b.live_balance || 0) - Number(a.live_balance || 0))[0] || null;
  const netVal = Number(s.net_cashflow || 0);
  const marginPct = Number(s.margin_pct || 0);
  const totalInVal = Number(s.total_in || 0);
  const totalOutVal = Number(s.total_out || 0);
  const totalTurnover = Math.max(1, totalInVal + totalOutVal);
  const inGaugePct = Math.round((totalInVal / totalTurnover) * 100);
  const outGaugePct = Math.round((totalOutVal / totalTurnover) * 100);
  const balGaugePct = totalPosAccountsLive > 0 ? Math.max(0, Math.min(100, Math.round((Math.max(0, shownCashNow) / totalPosAccountsLive) * 100))) : 0;
  const activeKpiKey = _gcbTab === 'report' ? 'net' : (_gcbFilters.direction === 'in' ? 'in' : (_gcbFilters.direction === 'out' ? 'out' : ''));
  const allocPalette = { cash: '#16654e', bank: '#1e4b7a', gateway: '#4338ca', ewallet: '#0d9488' };
  const allocSegments = totalPosAccountsLive > 0
    ? accounts
        .filter(a => Number(a.live_balance || 0) > 0)
        .map(a => ({
          name: a.name,
          pct: Math.max(4, Math.round((Number(a.live_balance) / totalPosAccountsLive) * 100)),
          color: allocPalette[a.account_type] || '#1e4b7a',
        }))
    : [];

  const activeGcbCnt = [
    Boolean(_gcbFilters.date_from),
    Boolean(_gcbFilters.date_to),
    _gcbFilters.account_id !== 'all',
    _gcbFilters.direction !== 'all',
    _gcbFilters.source !== 'all',
    Boolean(_gcbFilters.q),
  ].filter(Boolean).length;
  const gcbFilterOpen = isFinFilterOpen('gcb');

  el.innerHTML = `
    <div class="fin-page">
      <!-- COMPACT PENDING VALIDATION STRIP -->
      ${Number(s.pending_in_cnt || 0) > 0 ? `
      <div class="gcb-pending-strip">
        <div class="gcb-pending-main">
          <span class="gcb-pending-title">⏳ ${s.pending_in_cnt} Dana Menunggu Validasi (${fmtRp(s.pending_in_cash || 0)})</span>
          <span class="gcb-pending-meta">Belum masuk kas:
            ${Number(pend.customer_cnt || 0) > 0 ? `Pelanggan ${pend.customer_cnt} (${fmtRp(pend.customer_amt)})` : ''}
            ${Number(pend.customer_cnt || 0) > 0 && Number(pend.reseller_cnt || 0) > 0 ? ' • ' : ''}
            ${Number(pend.reseller_cnt || 0) > 0 ? `Reseller ${pend.reseller_cnt} (${fmtRp(pend.reseller_amt)})` : ''}
            ${(Number(pend.customer_cnt || 0) > 0 || Number(pend.reseller_cnt || 0) > 0) && Number(pend.topup_cnt || 0) > 0 ? ' • ' : ''}
            ${Number(pend.topup_cnt || 0) > 0 ? `Top-Up Mitra ${pend.topup_cnt} (${fmtRp(pend.topup_amt)})` : ''}
          </span>
        </div>
        <div class="gcb-pending-actions">
          ${Number(pend.customer_cnt || 0) > 0 ? '<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="App.navigate(\'customer_settlements\')">Validasi Setoran →</button>' : ''}
          ${Number(pend.reseller_cnt || 0) > 0 ? '<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="App.navigate(\'reseller_settlements\')">Validasi Reseller →</button>' : ''}
          ${Number(pend.topup_cnt || 0) > 0 ? '<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="App.navigate(\'reseller_topups\')">Review Top-Up →</button>' : ''}
        </div>
      </div>` : ''}

      <!-- TOP BAR: MODE TABS + ACTIONS + COLLAPSIBLE FILTER -->
      <div class="fin-cmd-bar">
        <div class="fin-cmd-top">
          <div class="segmented-tabs">
            <button type="button" class="segmented-tab ${_gcbTab === 'ledger' ? 'active' : ''}" onclick="Views.switchUnifiedFinanceTab('ledger')">Buku Kas &amp; Mutasi</button>
            <button type="button" class="segmented-tab ${_gcbTab === 'report' ? 'active' : ''}" onclick="Views.switchUnifiedFinanceTab('report')">Laporan Laba Rugi &amp; Ekspor</button>
          </div>

          <div class="fin-cmd-actions">
            ${renderFinFilterToggle('gcb', 'gcbFilterPanel', 'gcbFilterToggleBtn', 'gcbQuickResetBtn', activeGcbCnt, 'Views.resetGlobalCashbookFilters()')}
            <button type="button" class="btn btn-emerald btn-sm" onclick="Views.openCashbookEntryModal('in')">+ Pemasukan</button>
            <button type="button" class="btn btn-ghost btn-sm" style="color:var(--rose);border-color:rgba(159,41,66,0.32);" onclick="Views.openExpenseModal()">- Pengeluaran</button>
            <button type="button" class="btn btn-ghost btn-sm" style="color:#1e4b7a;border-color:rgba(30,75,122,0.30);" onclick="Views.openCashbookEntryModal('transfer')">⇄ Transfer</button>
            <button type="button" class="btn btn-sm" style="background:#0f172a;color:#fff;" onclick="window.open('${escJs(buildGcbUrl('print.php?type=global_cashbook&'))}','_blank','noopener')">🖨 Print / PDF</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openVoucherFinanceGuide()" title="Buka Panduan Alur Keuangan di Keuangan Voucher">📘 Panduan</button>
          </div>
        </div>

        <div id="gcbFilterPanel" class="fin-filter-panel ${gcbFilterOpen ? '' : 'is-hidden'}">
          <div class="fin-filter-grid">
            <div>
              <label class="fin-filter-lbl">Bulan</label>
              <select id="gcbPeriodSel" class="input" onchange="Views.applyGlobalCashbookFilters('period')">
                <option value="all" ${_gcbFilters.period === 'all' ? 'selected' : ''}>Semua Bulan</option>
                ${periods.map(p => `<option value="${esc(p)}" ${_gcbFilters.period === p ? 'selected' : ''}>${esc(p)}</option>`).join('')}
              </select>
            </div>
            <div>
              <label class="fin-filter-lbl">Rekening / Akun</label>
              <select id="gcbAccSel" class="input" onchange="Views.applyGlobalCashbookFilters()">
                <option value="all" ${_gcbFilters.account_id === 'all' ? 'selected' : ''}>Semua Akun</option>
                ${accounts.map(a => `<option value="${a.id}" ${String(_gcbFilters.account_id) === String(a.id) ? 'selected' : ''}>${esc(a.name)}</option>`).join('')}
              </select>
            </div>
            <div>
              <label class="fin-filter-lbl">Jenis Mutasi</label>
              <select id="gcbDirSel" class="input" onchange="Views.applyGlobalCashbookFilters()">
                <option value="all" ${_gcbFilters.direction === 'all' ? 'selected' : ''}>Masuk &amp; Keluar</option>
                <option value="in" ${_gcbFilters.direction === 'in' ? 'selected' : ''}>📥 Uang Masuk</option>
                <option value="out" ${_gcbFilters.direction === 'out' ? 'selected' : ''}>📤 Uang Keluar</option>
                <option value="transfer" ${_gcbFilters.direction === 'transfer' ? 'selected' : ''}>⇄ Transfer Kas</option>
              </select>
            </div>
            <div>
              <label class="fin-filter-lbl">Sumber Dana</label>
              <select id="gcbSrcSel" class="input" onchange="Views.applyGlobalCashbookFilters()">
                <option value="all" ${_gcbFilters.source === 'all' ? 'selected' : ''}>Semua Sumber</option>
                <option value="customer_invoice" ${_gcbFilters.source === 'customer_invoice' ? 'selected' : ''}>Tagihan Pelanggan</option>
                <option value="customer_topup" ${_gcbFilters.source === 'customer_topup' ? 'selected' : ''}>Top-Up Saldo Pelanggan</option>
                <option value="reseller_settlement" ${_gcbFilters.source === 'reseller_settlement' ? 'selected' : ''}>Pelunasan Reseller</option>
                <option value="reseller_topup" ${_gcbFilters.source === 'reseller_topup' ? 'selected' : ''}>Top-Up Reseller</option>
                <option value="voucher_sale" ${_gcbFilters.source === 'voucher_sale' ? 'selected' : ''}>Penjualan Voucher</option>
                <option value="expense" ${_gcbFilters.source === 'expense' ? 'selected' : ''}>Pengeluaran Ops</option>
                <option value="payroll" ${_gcbFilters.source === 'payroll' ? 'selected' : ''}>Payroll Gaji</option>
                <option value="psb_fee" ${_gcbFilters.source === 'psb_fee' ? 'selected' : ''}>Fee PSB Karyawan</option>
                <option value="voucher_expense" ${_gcbFilters.source === 'voucher_expense' ? 'selected' : ''}>Biaya Voucher</option>
                <option value="manual_in" ${_gcbFilters.source === 'manual_in' ? 'selected' : ''}>Kas Masuk Manual</option>
                <option value="manual_out" ${_gcbFilters.source === 'manual_out' ? 'selected' : ''}>Kas Keluar Manual</option>
                <option value="transfer" ${_gcbFilters.source === 'transfer' ? 'selected' : ''}>Transfer Antar Kas</option>
              </select>
            </div>
            <div>
              <label class="fin-filter-lbl">Cari Transaksi</label>
              <input id="gcbQueryInp" class="input" value="${esc(_gcbFilters.q)}" placeholder="🔍 Pelanggan, keterangan, no ref..." onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyGlobalCashbookFilters();}">
            </div>
          </div>

          <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;justify-content:space-between;">
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;font-size:11.5px;">
              <span class="text-muted">Rentang Tanggal:</span>
              <input id="gcbFromInp" type="date" class="input mono" style="width:auto;padding:5px 8px;font-size:12px;" value="${esc(_gcbFilters.date_from)}" onchange="Views.applyGlobalCashbookFilters('date')">
              <span class="text-muted">s/d</span>
              <input id="gcbToInp" type="date" class="input mono" style="width:auto;padding:5px 8px;font-size:12px;" value="${esc(_gcbFilters.date_to)}" onchange="Views.applyGlobalCashbookFilters('date')">
            </div>
            <div class="fin-filter-actions">
              <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyGlobalCashbookFilters()">Terapkan</button>
              ${hasFilter ? '<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetGlobalCashbookFilters()" title="Reset Filter">↺ Reset</button>' : ''}
            </div>
          </div>
        </div>
      </div>

      <!-- COMPACT INTERACTIVE 4 EXECUTIVE KPIs -->
      ${renderFinKpis([
        {
          key: 'balance', tone: shownCashNow >= 0 ? 'fin-tone-slate' : 'fin-tone-rose',
          title: selectedAccObj ? selectedAccObj.name : 'Total Saldo Kas & Bank', value: fmtRp(shownCashNow),
          pill: selectedAccObj ? (selectedAccObj.account_type || 'AKUN').toUpperCase() : `${accounts.length} Akun`,
          pct: balGaugePct,
          valStyle: shownCashNow < 0 ? 'color:var(--rose);' : '',
          meta: `Awal Periode: ${fmtRp(s.opening_balance || 0)}`,
          onclick: "Views.selectCashbookAccount('all')",
        },
        {
          key: 'in', tone: 'fin-tone-emerald',
          title: 'Total Pemasukan', value: '+' + fmtRp(totalInVal),
          pill: `${inGaugePct}% Arus`, valStyle: 'color:var(--emerald);',
          pct: inGaugePct,
          meta: `Hari Ini: +${fmtRp(s.today_in || 0)} • Klik filter`,
          onclick: "Views.quickFilterGcbDirection('in')",
        },
        {
          key: 'out', tone: 'fin-tone-rose',
          title: 'Total Pengeluaran', value: '-' + fmtRp(totalOutVal),
          pill: `${outGaugePct}% Arus`, valStyle: 'color:var(--rose);',
          pct: outGaugePct,
          meta: `Hari Ini: -${fmtRp(s.today_out || 0)} • Klik filter`,
          onclick: "Views.quickFilterGcbDirection('out')",
        },
        {
          key: 'net', tone: netVal >= 0 ? 'fin-tone-teal' : 'fin-tone-amber',
          title: 'Surplus / Laba Periode', value: (netVal >= 0 ? '+' : '') + fmtRp(netVal),
          pill: `Margin ${marginPct}%`, valStyle: `color:${netVal >= 0 ? 'var(--emerald)' : 'var(--rose)'};`,
          pct: Math.max(0, Math.min(100, Math.round(Math.abs(marginPct)))),
          meta: `Saldo Akhir: ${fmtRp(s.closing_balance || 0)} (${s.tx_count || 0} mutasi)`,
          onclick: "Views.switchUnifiedFinanceTab('report')",
        },
      ], activeKpiKey, 4)}

      <!-- COMPACT EXECUTIVE MULTI-ACCOUNT VAULT STRIP -->
      <div class="gcb-vault-shell">
        <div class="gcb-vault-head">
          <div class="gcb-vault-title-wrap">
            <span class="gcb-vault-title">Dompet &amp; Rekening Kas</span>
            ${allocSegments.length ? `
              <div class="gcb-alloc-bar" title="Proporsi likuiditas antar akun positif">
                ${allocSegments.map(seg => `<span class="gcb-alloc-seg" style="width:${seg.pct}%;background:${seg.color};" title="${esc(seg.name)} (${seg.pct}%)"></span>`).join('')}
              </div>` : ''}
            ${selectedAccObj ? `<span class="badge badge-info" style="font-size:10px;padding:1px 7px;">Filter: ${esc(selectedAccObj.name)}</span>` : '<span class="text-muted" style="font-size:11px;">Klik dompet untuk filter mutasi</span>'}
          </div>
          <div style="display:flex;align-items:center;gap:6px;">
            ${selectedAccObj ? `<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.selectCashbookAccount('all')">Tampilkan Semua</button>` : ''}
            <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.openCashAccountModal()">+ Akun Kas</button>
          </div>
        </div>
        <div class="gcb-vault-grid">
          <div class="gcb-vault-chip tone-all ${_gcbFilters.account_id === 'all' ? 'active' : ''}" onclick="Views.selectCashbookAccount('all')">
            <div class="gcb-vault-top">
              <div class="gcb-vault-id">
                <span class="gcb-vault-ico">🌐</span>
                <span class="gcb-vault-name">Semua Rekening</span>
              </div>
              <span class="gcb-vault-pct">${accounts.length} Akun</span>
            </div>
            <div class="gcb-vault-mid">
              <div class="gcb-vault-bal" style="color:${totalAllAccountsLive >= 0 ? 'var(--text-primary)' : 'var(--rose)'};">${fmtRp(totalAllAccountsLive)}</div>
            </div>
            <div class="gcb-vault-foot">
              <span class="gcb-vault-sub">Konsolidasi Likuiditas</span>
              <span class="gcb-vault-track"><span class="gcb-vault-fill" style="width:100%;"></span></span>
            </div>
          </div>
          ${accounts.map(a => {
            const active = String(_gcbFilters.account_id) === String(a.id);
            const accType = a.account_type || 'bank';
            const icon = accType === 'bank' ? '🏦' : (accType === 'gateway' ? '📱' : (accType === 'ewallet' ? '💳' : '💵'));
            const liveBal = Number(a.live_balance || 0);
            const toneCls = liveBal < 0 ? 'tone-deficit' : `tone-${['cash', 'bank', 'gateway', 'ewallet'].includes(accType) ? accType : 'bank'}`;
            const sharePct = liveBal > 0 && totalPosAccountsLive > 0 ? Math.max(1, Math.min(100, Math.round((liveBal / totalPosAccountsLive) * 100))) : 0;
            const canPullSurplus = liveBal < 0 && surplusDonor && Number(surplusDonor.id) !== Number(a.id) && Number(surplusDonor.live_balance || 0) > 0;
            const pullAmt = canPullSurplus ? Math.min(Math.round(Number(surplusDonor.live_balance)), Math.round(Math.abs(liveBal))) : 0;
            return `
              <div class="gcb-vault-chip ${toneCls} ${active ? 'active' : ''}" onclick="Views.selectCashbookAccount('${a.id}')">
                <div class="gcb-vault-top">
                  <div class="gcb-vault-id">
                    <span class="gcb-vault-ico">${icon}</span>
                    <span class="gcb-vault-name">${esc(a.name)}</span>
                  </div>
                  <div class="gcb-vault-tools">
                    <span class="gcb-vault-pct">${liveBal < 0 ? 'Defisit' : `${sharePct}%`}</span>
                    <button type="button" class="gcb-vault-edit" onclick="event.stopPropagation();Views.openCashAccountModalById(${a.id})" title="Edit Akun Kas">✎</button>
                  </div>
                </div>
                <div class="gcb-vault-mid">
                  <div class="gcb-vault-bal" style="color:${liveBal >= 0 ? 'var(--text-primary)' : 'var(--rose)'};">${fmtRp(liveBal)}</div>
                </div>
                <div class="gcb-vault-foot">
                  <span class="gcb-vault-sub">${a.account_number ? esc(a.account_number) : `In ${fmtRp(a.total_in || 0)} • Out ${fmtRp(a.total_out || 0)}`}</span>
                  ${canPullSurplus
                    ? `<button type="button" class="gcb-pull-btn" title="Tarik dana surplus dari ${esc(surplusDonor.name)} agar rekening tidak minus" onclick="event.stopPropagation();Views.openCashbookEntryModal('transfer', ${surplusDonor.id}, ${a.id}, ${pullAmt})">⇄ Tarik</button>`
                    : `<span class="gcb-vault-track"><span class="gcb-vault-fill" style="width:${sharePct}%;"></span></span>`}
                </div>
              </div>`;
          }).join('')}
        </div>
      </div>

      ${_gcbTab === 'ledger' ? `
      <!-- TAB 1: BUKU KAS & MUTASI -->
      <div class="card gcb-ledger-card">
        <div class="gcb-ledger-head">
          <div>
            <h3 class="card-title" style="margin:0;font-size:13.5px;">Catatan Mutasi Keuangan &amp; Saldo Berjalan</h3>
            <div class="card-subtitle" style="font-size:11px;">Menampilkan <b>${totalRows}</b> mutasi tervalidasi berurutan kronologis</div>
          </div>
          <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
            <select id="gcbPageSizeSel" class="input" style="width:auto;padding:4px 8px;font-size:11.5px;" onchange="Views.changeGlobalCashbookPageSize(this.value)">
              <option value="15" ${_gcbPageSize === 15 ? 'selected' : ''}>15 / hal</option>
              <option value="25" ${_gcbPageSize === 25 ? 'selected' : ''}>25 / hal</option>
              <option value="50" ${_gcbPageSize === 50 ? 'selected' : ''}>50 / hal</option>
            </select>
            <a class="btn btn-ghost btn-sm inv-btn-xs" href="${esc(buildGcbUrl('api.php?action=global_cashbook_csv&'))}">⬇ CSV Kas</a>
            <div class="gcb-flow-pill">
              Awal ${fmtRp(s.opening_balance || 0)} → <span style="color:#1e4b7a;">Akhir ${fmtRp(s.closing_balance || 0)}</span>
            </div>
          </div>
        </div>

        <div class="table-wrap">
          <table class="data-table gcb-table">
            <thead>
              <tr>
                <th>TANGGAL &amp; NO. REF</th>
                <th>SUMBER &amp; REKENING</th>
                <th>KETERANGAN</th>
                <th class="text-right">MASUK (+)</th>
                <th class="text-right">KELUAR (-)</th>
                <th class="text-right">SALDO</th>
                <th class="text-right">AKSI</th>
              </tr>
            </thead>
            <tbody>
              ${rows.length ? rows.map(r => {
                const delta = Number(r.delta || 0);
                const isTrf = r.direction === 'transfer';
                const srcBadge = delta > 0 ? 'badge-success' : (delta < 0 ? 'badge-danger' : 'badge-info');
                return `
                  <tr>
                    <td style="white-space:nowrap;">
                      <div class="mono" style="font-weight:700;font-size:11.5px;">${esc(String(r.tx_date || '').slice(0, 16))}</div>
                      <div class="mono text-muted" style="font-size:10px;">${esc(r.ref_no)} • <span class="badge badge-muted inv-tag-xs">${esc(r.pop_code || 'PUSAT')}</span></div>
                    </td>
                    <td>
                      <span class="badge ${srcBadge} inv-tag-xs">${esc(r.source_label)}</span>
                      <div style="font-size:11.5px;font-weight:600;margin-top:2px;">
                        ${esc(r.account_name)}${r.to_account_name ? ` <span style="color:#1e4b7a;">→ ${esc(r.to_account_name)}</span>` : ''}
                      </div>
                      <div class="text-muted" style="font-size:10px;">${esc(r.method)} • ${esc(r.actor)}</div>
                    </td>
                    <td>
                      <div style="font-weight:700;font-size:12px;">${esc(r.title)}</div>
                      <div class="text-muted" style="font-size:10.5px;">${esc(r.category)}${r.notes ? ` • ${esc(r.notes)}` : ''}</div>
                    </td>
                    <td class="text-right mono" style="font-weight:700;font-size:12px;color:var(--emerald);white-space:nowrap;">${delta > 0 ? '+' + fmtRp(delta) : (isTrf && delta === 0 ? `<span class="badge badge-info inv-tag-xs">⇄ ${fmtRp(r.amount)}</span>` : '-')}</td>
                    <td class="text-right mono" style="font-weight:700;font-size:12px;color:var(--rose);white-space:nowrap;">${delta < 0 ? '-' + fmtRp(Math.abs(delta)) : '-'}</td>
                    <td class="text-right mono" style="font-weight:800;font-size:12px;white-space:nowrap;">${fmtRp(r.running_balance || 0)}</td>
                    <td class="text-right" style="white-space:nowrap;">
                      ${r.is_manual && r.manual_id
                        ? `<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" style="color:var(--rose);" onclick="Views.voidCashbookEntry(${r.manual_id}, '${escJs(r.ref_no)}')">Batal</button>`
                        : '<span class="badge badge-muted inv-tag-xs">Otomatis</span>'}
                    </td>
                  </tr>`;
              }).join('') : '<tr><td colspan="7" class="text-center text-muted" style="padding:30px;">Belum ada transaksi pada periode &amp; filter ini.</td></tr>'}
            </tbody>
          </table>
        </div>

        ${totalRows > 0 ? `
        <div style="display:flex;justify-content:space-between;align-items:center;padding-top:9px;border-top:1px solid var(--border);margin-top:6px;font-size:11.5px;">
          <div class="text-muted">Menampilkan <b>${startIdx + 1}–${Math.min(startIdx + _gcbPageSize, totalRows)}</b> dari <b>${totalRows}</b> mutasi</div>
          <div style="display:flex;gap:6px;align-items:center;">
            <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" ${_gcbPage <= 1 ? 'disabled' : ''} onclick="Views.goGlobalCashbookPage(${_gcbPage - 1})">← Sebelumnya</button>
            <span class="mono" style="font-size:11px;">Hal ${_gcbPage} / ${totalPages}</span>
            <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" ${_gcbPage >= totalPages ? 'disabled' : ''} onclick="Views.goGlobalCashbookPage(${_gcbPage + 1})">Berikutnya →</button>
          </div>
        </div>` : ''}
      </div>
      ` : `
      <!-- TAB 2: LAPORAN LABA RUGI & EKSPOR DATA -->
      <div class="card inv-surface-card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;margin-bottom:8px;">
          <div>
            <h3 class="card-title" style="margin:0;font-size:13.5px;">Grafik Arus Kas Harian (Uang Masuk vs Uang Keluar)</h3>
            <div class="card-subtitle" style="font-size:11px;">Visualisasi 14 hari terakhir berdasarkan filter aktif</div>
          </div>
        </div>
        ${renderCashflowSvg(d.daily_series || [])}
      </div>

      <div class="grid-2" style="gap:10px;">
        <div class="card inv-surface-card">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
            <h3 class="card-title" style="margin:0;font-size:13px;color:var(--emerald);">📥 Sumber Pemasukan</h3>
            <span class="badge badge-success mono" style="font-size:10.5px;">${fmtRp(s.total_in || 0)}</span>
          </div>
          <div style="display:flex;flex-direction:column;gap:8px;">
            ${inBr.length ? inBr.map(item => `
              <div>
                <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:3px;">
                  <span style="font-weight:600;">${esc(item.label)}</span>
                  <span class="mono" style="font-weight:700;color:var(--emerald);">${fmtRp(item.total)} <span class="text-muted">(${item.pct}%)</span></span>
                </div>
                <div style="height:5px;background:var(--bg-elevated);border-radius:99px;overflow:hidden;">
                  <div style="width:${Math.min(100, Number(item.pct || 0))}%;height:100%;background:var(--emerald);border-radius:99px;"></div>
                </div>
              </div>
            `).join('') : '<div class="text-muted text-center" style="padding:20px;">Belum ada pemasukan pada periode ini.</div>'}
          </div>
        </div>

        <div class="card inv-surface-card">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
            <h3 class="card-title" style="margin:0;font-size:13px;color:var(--rose);">📤 Kategori Pengeluaran</h3>
            <span class="badge badge-danger mono" style="font-size:10.5px;">${fmtRp(s.total_out || 0)}</span>
          </div>
          <div style="display:flex;flex-direction:column;gap:8px;">
            ${outBr.length ? outBr.map(item => `
              <div>
                <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:3px;">
                  <span style="font-weight:600;">${esc(item.label)}</span>
                  <span class="mono" style="font-weight:700;color:var(--rose);">${fmtRp(item.total)} <span class="text-muted">(${item.pct}%)</span></span>
                </div>
                <div style="height:5px;background:var(--bg-elevated);border-radius:99px;overflow:hidden;">
                  <div style="width:${Math.min(100, Number(item.pct || 0))}%;height:100%;background:var(--rose);border-radius:99px;"></div>
                </div>
              </div>
            `).join('') : '<div class="text-muted text-center" style="padding:20px;">Belum ada pengeluaran pada periode ini.</div>'}
          </div>
        </div>
      </div>

      <div class="card inv-surface-card">
        <div style="font-weight:700;font-size:12.5px;margin-bottom:7px;">📄 Pusat Cetak &amp; Ekspor Laporan</div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          <button type="button" class="btn btn-sm" style="background:#0f172a;color:#fff;" onclick="window.open('${escJs(buildGcbUrl('print.php?type=global_cashbook&'))}','_blank','noopener')">🖨 Cetak Laporan Buku Kas</button>
          <button type="button" class="btn btn-danger btn-sm" onclick="window.open('${escJs(buildGcbUrl('print.php?type=global_cashbook&autoprint=1&'))}','_blank','noopener')">📄 Unduh PDF Laporan</button>
          <a class="btn btn-ghost btn-sm" href="${esc(buildGcbUrl('api.php?action=global_cashbook_csv&'))}">⬇ Mutasi Buku Kas (CSV)</a>
          <a class="btn btn-ghost btn-sm" href="api.php?action=export_csv&type=payments">⬇ Riwayat Pembayaran Pelanggan (CSV)</a>
          <a class="btn btn-ghost btn-sm" href="api.php?action=export_csv&type=invoices">⬇ Data Tagihan Invoice (CSV)</a>
          <a class="btn btn-ghost btn-sm" href="api.php?action=export_csv&type=customers">⬇ Database Pelanggan (CSV)</a>
        </div>
      </div>
      `}
    </div>
  `;
}

export async function finance(el) {
  return global_cashbook(el);
}

function switchUnifiedFinanceTab(tab) {
  _gcbTab = tab === 'report' ? 'report' : 'ledger';
  const el = document.getElementById('viewContainer');
  if (el) global_cashbook(el);
}

function selectCashbookAccount(accId) {
  _gcbFilters.account_id = accId || 'all';
  _gcbPage = 1;
  const el = document.getElementById('viewContainer');
  if (el) global_cashbook(el);
}

function quickFilterGcbDirection(dir) {
  _gcbTab = 'ledger';
  _gcbFilters.direction = _gcbFilters.direction === dir ? 'all' : dir;
  _gcbPage = 1;
  const el = document.getElementById('viewContainer');
  if (el) global_cashbook(el);
}

function applyGlobalCashbookFilters(changedBy = '') {
  let period = document.getElementById('gcbPeriodSel')?.value || 'all';
  let dateFrom = document.getElementById('gcbFromInp')?.value || '';
  let dateTo = document.getElementById('gcbToInp')?.value || '';
  if (changedBy === 'date' && (dateFrom || dateTo)) {
    period = 'all';
  } else if (changedBy === 'period' && period !== 'all') {
    dateFrom = '';
    dateTo = '';
  } else if ((dateFrom || dateTo) && period !== 'all') {
    period = 'all';
  }
  _gcbFilters = {
    period,
    date_from: dateFrom,
    date_to: dateTo,
    account_id: document.getElementById('gcbAccSel')?.value || 'all',
    direction: document.getElementById('gcbDirSel')?.value || 'all',
    source: document.getElementById('gcbSrcSel')?.value || 'all',
    q: (document.getElementById('gcbQueryInp')?.value || '').trim(),
  };
  _gcbPage = 1;
  const el = document.getElementById('viewContainer');
  if (el) global_cashbook(el);
}

function resetGlobalCashbookFilters() {
  _gcbFilters = { period: new Date().toISOString().slice(0, 7), date_from: '', date_to: '', account_id: 'all', direction: 'all', source: 'all', q: '' };
  _gcbPage = 1;
  const el = document.getElementById('viewContainer');
  if (el) global_cashbook(el);
}

function changeGlobalCashbookPageSize(val) {
  _gcbPageSize = Math.max(5, Number(val || 15));
  _gcbPage = 1;
  const el = document.getElementById('viewContainer');
  if (el) global_cashbook(el);
}

function goGlobalCashbookPage(page) {
  _gcbPage = Math.max(1, Number(page || 1));
  const el = document.getElementById('viewContainer');
  if (el) global_cashbook(el);
}

function switchGcbBreakTab(tab) {
  _gcbBreakTab = tab === 'out' ? 'out' : 'in';
  const el = document.getElementById('viewContainer');
  if (el) global_cashbook(el);
}

function openCashbookEntryModal(defaultType = 'in', preFromAccId = null, preToAccId = null, preAmount = null) {
  const titleMap = {
    in: '📥 Catat Pemasukan Kas Manual',
    out: '📤 Catat Pengeluaran Kas Kecil / Manual',
    transfer: '⇄ Transfer / Mutasi Antar Akun Kas',
  };
  const cats = defaultType === 'in' ? _gcbManualInCats : (defaultType === 'out' ? _gcbManualOutCats : ['Mutasi Antar Akun Kas']);
  const firstAcc = preFromAccId || _gcbAccountsCache[0]?.id || 1;
  const secondAcc = preToAccId || (_gcbAccountsCache.find(x => Number(x.id) !== Number(firstAcc))?.id) || firstAcc;
  const initAmtAttr = preAmount && Number(preAmount) > 0 ? `value="${Math.round(Number(preAmount))}"` : '';
  const initTitleVal = (defaultType === 'transfer' && preFromAccId && preToAccId) ? 'Settlement / Pencairan Saldo ke Rekening Operasional' : '';

  openModal(titleMap[defaultType] || 'Catat Mutasi Buku Kas', `
    <form id="gcbEntryForm">
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Jenis Transaksi *</label>
          <select id="gcbEntryTypeSel" name="entry_type" class="input">
            <option value="in" ${defaultType === 'in' ? 'selected' : ''}>📥 Pemasukan Kas Manual</option>
            <option value="out" ${defaultType === 'out' ? 'selected' : ''}>📤 Pengeluaran Kas Manual</option>
            <option value="transfer" ${defaultType === 'transfer' ? 'selected' : ''}>⇄ Transfer Antar Akun Kas</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Tanggal Transaksi *</label>
          <input type="date" name="entry_date" class="input" value="${new Date().toISOString().slice(0, 10)}" required>
        </div>
        <div class="form-group">
          <label id="gcbFromAccLbl" class="form-label">${defaultType === 'transfer' ? 'Dari Akun Asal *' : 'Akun Kas / Bank *'}</label>
          <select name="account_id" class="input" required>
            ${_gcbAccountsCache.map(a => `<option value="${a.id}" ${Number(a.id) === Number(firstAcc) ? 'selected' : ''}>${esc(a.name)} (${fmtRp(a.live_balance || 0)})</option>`).join('')}
          </select>
        </div>
        <div id="gcbToAccWrap" class="form-group" style="${defaultType === 'transfer' ? '' : 'display:none;'}">
          <label class="form-label">Ke Akun Tujuan *</label>
          <select name="to_account_id" class="input">
            ${_gcbAccountsCache.map(a => `<option value="${a.id}" ${Number(a.id) === Number(secondAcc) ? 'selected' : ''}>${esc(a.name)} (${fmtRp(a.live_balance || 0)})</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Kategori *</label>
          <select id="gcbEntryCatSel" name="category" class="input">
            ${cats.map(c => `<option value="${esc(c)}">${esc(c)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Nominal (Rp) *</label>
          <input type="number" name="amount" class="input mono" min="100" step="1" required placeholder="100000" ${initAmtAttr}>
        </div>
        <div class="form-group full">
          <label class="form-label">Uraian / Keterangan Transaksi *</label>
          <input name="title" class="input" required value="${esc(initTitleVal)}" placeholder="Misal: Setor tunai kasir ke Bank BCA / Penjualan perangkat">
        </div>
        <div class="form-group">
          <label class="form-label">Metode / Kanal</label>
          <input name="payment_method" class="input" value="${defaultType === 'transfer' ? 'Transfer Internal' : 'Kas Tunai'}">
        </div>
        <div class="form-group">
          <label class="form-label">No. Referensi (Opsional)</label>
          <input name="reference_no" class="input" placeholder="REF-...">
        </div>
        <div class="form-group full">
          <label class="form-label">Catatan Tambahan</label>
          <input name="notes" class="input" placeholder="Keterangan tambahan...">
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button id="gcbEntrySubmitBtn" type="submit" class="btn btn-primary">✓ Simpan ke Buku Kas</button>
      </div>
    </form>
  `, 560);

  document.getElementById('gcbEntryTypeSel')?.addEventListener('change', (e) => {
    const t = e.target.value;
    const toWrap = document.getElementById('gcbToAccWrap');
    const fromLbl = document.getElementById('gcbFromAccLbl');
    const catSel = document.getElementById('gcbEntryCatSel');
    if (toWrap) toWrap.style.display = t === 'transfer' ? '' : 'none';
    if (fromLbl) fromLbl.textContent = t === 'transfer' ? 'Dari Akun Asal *' : 'Akun Kas / Bank *';
    if (catSel) {
      const list = t === 'in' ? _gcbManualInCats : (t === 'out' ? _gcbManualOutCats : ['Mutasi Antar Akun Kas']);
      catSel.innerHTML = list.map(c => `<option value="${esc(c)}">${esc(c)}</option>`).join('');
    }
  });

  document.getElementById('gcbEntryForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = document.getElementById('gcbEntrySubmitBtn');
    const orig = btn?.textContent || '';
    if (btn) { btn.disabled = true; btn.textContent = 'Menyimpan...'; }
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.amount = Number(body.amount || 0);
    body.account_id = Number(body.account_id);
    if (body.entry_type === 'transfer') body.to_account_id = Number(body.to_account_id);
    else delete body.to_account_id;
    try {
      const res = await api('cashbook_entry_create', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const vc = document.getElementById('viewContainer');
      if (vc) global_cashbook(vc);
    } catch (err) {
      toast(err.message, 'error');
      if (btn) { btn.disabled = false; btn.textContent = orig; }
    }
  });
}

function openCashAccountModalById(id) {
  const row = _gcbAccountsCache.find(x => Number(x.id) === Number(id));
  if (row) openCashAccountModal(row);
}

function openCashAccountModal(existing = null) {
  const a = existing || {};
  openModal(a.id ? `Edit Akun Kas — ${esc(a.name)}` : '+ Tambah Akun Kas / Rekening Bank', `
    <form id="gcbAccForm">
      <input type="hidden" name="id" value="${a.id || ''}">
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Kode Akun</label>
          <input name="code" class="input mono" value="${esc(a.code || '')}" placeholder="Otomatis (KAS-01 / BANK-01)">
        </div>
        <div class="form-group">
          <label class="form-label">Tipe Akun *</label>
          <select name="account_type" class="input">
            <option value="cash" ${a.account_type === 'cash' ? 'selected' : ''}>💵 Kas Tunai</option>
            <option value="bank" ${(!a.account_type || a.account_type === 'bank') ? 'selected' : ''}>🏦 Rekening Bank</option>
            <option value="gateway" ${a.account_type === 'gateway' ? 'selected' : ''}>📱 Payment Gateway / QRIS</option>
            <option value="ewallet" ${a.account_type === 'ewallet' ? 'selected' : ''}>💳 E-Wallet</option>
          </select>
        </div>
        <div class="form-group full">
          <label class="form-label">Nama Akun Kas / Rekening *</label>
          <input name="name" class="input" required value="${esc(a.name || '')}" placeholder="Contoh: Rekening BCA Perusahaan / Kasir Pusat">
        </div>
        <div class="form-group">
          <label class="form-label">Nama Bank / Penyedia</label>
          <input name="bank_name" class="input" value="${esc(a.bank_name || '')}" placeholder="BCA / BRI / Mandiri / Tunai">
        </div>
        <div class="form-group">
          <label class="form-label">Nomor Rekening</label>
          <input name="account_number" class="input mono" value="${esc(a.account_number || '')}" placeholder="8820941120">
        </div>
        <div class="form-group full">
          <label class="form-label">Saldo Awal Akun (Rp)</label>
          <input type="number" name="opening_balance" class="input mono" step="1" value="${Math.round(Number(a.opening_balance || 0))}">
        </div>
        <div class="form-group full">
          <label class="form-label">Catatan</label>
          <input name="notes" class="input" value="${esc(a.notes || '')}" placeholder="Keterangan fungsi rekening">
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button id="gcbAccSubmitBtn" type="submit" class="btn btn-primary">💾 Simpan Akun Kas</button>
      </div>
    </form>
  `, 520);

  document.getElementById('gcbAccForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = document.getElementById('gcbAccSubmitBtn');
    const orig = btn?.textContent || '';
    if (btn) { btn.disabled = true; btn.textContent = 'Menyimpan...'; }
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.opening_balance = Number(body.opening_balance || 0);
    try {
      const res = await api('cash_account_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const vc = document.getElementById('viewContainer');
      if (vc) global_cashbook(vc);
    } catch (err) {
      toast(err.message, 'error');
      if (btn) { btn.disabled = false; btn.textContent = orig; }
    }
  });
}

async function voidCashbookEntry(id, refNo) {
  if (!confirm(`Batalkan (Void) entri Buku Kas ${refNo}?\n\nNominal tidak akan dihitung lagi di saldo berjalan.`)) return;
  try {
    const res = await api('cashbook_entry_void', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
    const vc = document.getElementById('viewContainer');
    if (vc) global_cashbook(vc);
  } catch (err) { toast(err.message, 'error'); }
}

function openCashbookFiltered(filters = {}) {
  _gcbTab = 'ledger';
  _gcbPage = 1;
  _gcbFilters = {
    period: 'all',
    date_from: '',
    date_to: '',
    account_id: 'all',
    direction: 'all',
    source: 'all',
    q: '',
    ...filters,
  };
  navigate('finance');
}

export const exportsMap = {
  finance,
  global_cashbook,
  openCashbookFiltered,
  switchUnifiedFinanceTab,
  selectCashbookAccount,
  quickFilterGcbDirection,
  applyGlobalCashbookFilters,
  resetGlobalCashbookFilters,
  changeGlobalCashbookPageSize,
  goGlobalCashbookPage,
  switchGcbBreakTab,
  openCashbookEntryModal,
  openCashAccountModal,
  openCashAccountModalById,
  voidCashbookEntry,
};
