import { api, fmtRp, esc, escJs, statusBadge, opticalBadge, toast, openModal, closeModal, openDrawer, closeDrawer, navigate, state, isFinFilterOpen, renderFinFilterToggle, renderFinKpis, PRORATA_MODE_LABELS, formatPayMethodLabel, renderServiceActionToggle, renderSettlementDiscountBox, bindSettlementDiscountBox } from './shared.js?v=12.71';

// =========================================================================
// 5. TAGIHAN, PEMBAYARAN, SURAT JANJI BAYAR & BAYAR SEBAGIAN
// =========================================================================
let _invTab = 'all';
let _invCashAccountsCache = [];
let _invCompanyBanksCache = [];
let _invFilters = {
  q: '',
  period: 'all',
  area: 'all',
  date_field: 'due_date',
  date_from: '',
  date_to: '',
  date_preset: '',
};

function _fmtIsoDate(d) {
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${y}-${m}-${day}`;
}

function _closeInvDropdown() {
  const dd = document.getElementById('invAreaDropdown');
  if (dd) dd.classList.remove('open');
}

function applyInvoiceDatePreset(preset) {
  _closeInvDropdown();
  const now = new Date();
  const today = _fmtIsoDate(now);
  let from = '';
  let to = '';
  let field = _invFilters.date_field || 'due_date';

  if (preset === 'today') {
    from = today;
    to = today;
  } else if (preset === 'last7') {
    const d = new Date(now);
    d.setDate(d.getDate() - 6);
    from = _fmtIsoDate(d);
    to = today;
  } else if (preset === 'this_month') {
    from = _fmtIsoDate(new Date(now.getFullYear(), now.getMonth(), 1));
    to = _fmtIsoDate(new Date(now.getFullYear(), now.getMonth() + 1, 0));
  } else if (preset === 'last_month') {
    from = _fmtIsoDate(new Date(now.getFullYear(), now.getMonth() - 1, 1));
    to = _fmtIsoDate(new Date(now.getFullYear(), now.getMonth(), 0));
  } else if (preset === 'overdue_before_today') {
    const yest = new Date(now);
    yest.setDate(yest.getDate() - 1);
    field = _invTab === 'promise' ? 'promised_date' : 'due_date';
    from = '';
    to = _fmtIsoDate(yest);
  } else if (preset === 'next7_due') {
    const nxt = new Date(now);
    nxt.setDate(nxt.getDate() + 7);
    field = _invTab === 'promise' ? 'promised_date' : 'due_date';
    from = today;
    to = _fmtIsoDate(nxt);
  } else {
    preset = '';
  }

  _invFilters = {
    ..._invFilters,
    date_field: field,
    date_from: from,
    date_to: to,
    date_preset: preset,
  };
  const vc = document.getElementById('viewContainer');
  if (vc) invoices(vc, _invFilters);
}

function applyInvoiceAreaChip(areaName) {
  const next = (!areaName || areaName === 'all') ? 'all' : areaName;
  _invFilters = { ..._invFilters, area: next };
  const dd = document.getElementById('invAreaDropdown');
  if (dd) dd.classList.remove('open');
  const vc = document.getElementById('viewContainer');
  if (vc) invoices(vc, _invFilters);
}

function toggleAreaDropdown(e) {
  if (e) e.stopPropagation();
  const dd = document.getElementById('invAreaDropdown');
  if (!dd) return;
  const willOpen = !dd.classList.contains('open');
  dd.classList.toggle('open', willOpen);
  if (willOpen) {
    const inp = document.getElementById('invAreaSearchInput');
    if (inp) {
      inp.value = '';
      filterAreaDropdownList('');
      setTimeout(() => inp.focus(), 20);
    }
  }
}

function filterAreaDropdownList(term) {
  const q = String(term || '').trim().toLowerCase();
  document.querySelectorAll('#invAreaDropdownList .smart-dd-item').forEach(btn => {
    const label = (btn.getAttribute('data-area-label') || '').toLowerCase();
    btn.style.display = (!q || label.includes(q)) ? 'flex' : 'none';
  });
}

function resetInvoiceFilters() {
  _closeInvDropdown();
  _invFilters = {
    q: '',
    period: 'all',
    area: 'all',
    date_field: _invTab === 'promise' ? 'promised_date' : 'due_date',
    date_from: '',
    date_to: '',
    date_preset: '',
  };
  const vc = document.getElementById('viewContainer');
  if (vc) invoices(vc, _invFilters);
}

async function invoices(el, filters = null) {
  if (filters && typeof filters === 'object') {
    if (filters.tab) _invTab = filters.tab;
    _invFilters = { ..._invFilters, ...filters };
  }
  const f = _invFilters;
  const reqParams = {
    tab: _invTab,
    q: f.q || '',
    period: f.period || 'all',
    area: f.area || 'all',
    date_field: f.date_field || 'due_date',
    date_from: f.date_from || '',
    date_to: f.date_to || '',
  };
  const res = await api('invoices', { params: reqParams });
  const items = res.data.items || [];
  const promises = res.data.promises || [];
  const periods = res.data.periods || [];
  const areas = res.data.areas || [];
  const sum = res.data.summary || {};
  _invCashAccountsCache = res.data.cash_accounts || [];
  _invCompanyBanksCache = res.data.company_banks || [];

  const tabBtn = (id, label, cnt) =>
    `<button type="button" class="fin-tab-pill ${_invTab === id ? 'active' : ''}" onclick="Views.switchInvoiceTab('${id}')"><span>${label}</span><span class="fin-tab-cnt">${cnt ?? 0}</span></button>`;

  const csvParams = new URLSearchParams({ action: 'export_csv', type: 'invoices', tab: _invTab });
  if (state.selectedPopId) csvParams.set('pop_id', state.selectedPopId);
  if (f.q) csvParams.set('q', f.q);
  if (f.period && f.period !== 'all') csvParams.set('period', f.period);
  if (f.area && f.area !== 'all') csvParams.set('area', f.area);
  if (f.date_from || f.date_to) {
    csvParams.set('date_field', f.date_field || 'due_date');
    if (f.date_from) csvParams.set('date_from', f.date_from);
    if (f.date_to) csvParams.set('date_to', f.date_to);
  }
  const csvHref = `api.php?${csvParams.toString()}`;

  const dateFieldLabels = {
    due_date: 'Jatuh Tempo',
    issue_date: 'Tgl Terbit',
    paid_at: 'Tgl Bayar',
    promised_date: 'Tgl Janji Bayar',
  };
  const hasActiveFilter = Boolean(
    (f.q && f.q.trim() !== '') ||
    (f.period && f.period !== 'all') ||
    (f.area && f.area !== 'all') ||
    f.date_from ||
    f.date_to
  );

  const activeFilterTags = [];
  if (f.area && f.area !== 'all') activeFilterTags.push(`📍 Area: <b>${esc(f.area)}</b>`);
  if (f.period && f.period !== 'all') activeFilterTags.push(`📆 Periode: <b>${esc(f.period)}</b>`);
  if (f.date_from || f.date_to) {
    const rangeLbl = f.date_from && f.date_to
      ? `${esc(f.date_from)} s/d ${esc(f.date_to)}`
      : (f.date_from ? `≥ ${esc(f.date_from)}` : `≤ ${esc(f.date_to)}`);
    activeFilterTags.push(`🗓 ${esc(dateFieldLabels[f.date_field] || 'Jatuh Tempo')}: <b>${rangeLbl}</b>`);
  }
  if (f.q && f.q.trim() !== '') activeFilterTags.push(`🔍 Cari: <b>"${esc(f.q.trim())}"</b>`);

  const presetBtn = (id, label) =>
    `<button type="button" class="btn ${f.date_preset === id ? 'btn-primary' : 'btn-ghost'} btn-sm" style="padding:4px 10px;font-size:11.5px;" onclick="Views.applyInvoiceDatePreset('${id}')">${label}</button>`;

  let mainTableHtml = '';

  if (_invTab === 'promise') {
    mainTableHtml = `
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
        <div class="text-secondary" style="font-size:12.5px;">
          Daftar resmi <b>Surat Janji Bayar (SPB)</b> — otomatis menunda isolir &amp; membuka koneksi sementara selama masa janji, otomatis lunas/ditepati saat dibayar, dan otomatis berstatus <b>Wanprestasi</b> jika lewat jatuh tempo janji.
        </div>
        <button class="btn btn-gold btn-sm" onclick="Views.openCreatePromisePicker()">+ Buat Surat Janji Baru</button>
      </div>
      <div class="table-wrap">
        <table class="data-table inv-table">
          <thead><tr><th>No Surat Janji</th><th>Surat &amp; Aksi</th><th>Pelanggan &amp; Area</th><th>Tgl Janji / Sisa Hari</th><th class="text-right">Nominal Janji</th><th>Status</th></tr></thead>
          <tbody>
            ${promises.length ? promises.map(pr => {
              const rem = Math.max(0, Number(pr.total_amount) - Number(pr.paid_amount || 0));
              const diffDays = Math.ceil((new Date(pr.promised_date + 'T23:59:59') - new Date()) / 86400000);
              const countdown = pr.status === 'active'
                ? (diffDays >= 0 ? `<span class="badge badge-info">H-${diffDays} lagi</span>` : '<span class="badge badge-danger">Lewat Batas</span>')
                : '';
              const prSvcOff = pr.service_action === 'off' || (!pr.service_action && !Number(pr.auto_unisolir));
              const custLocked = Number(pr.customer_pending_collector_cnt || 0) > 0 || Number(pr.pending_amount || 0) > 0;
              const claimRem = Number(pr.claimable_remaining ?? Math.max(0, rem - Number(pr.pending_amount || 0)));
              const prDiscAmt = Number(pr.discount_amount || 0);
              return `
                <tr>
                  <td>
                    <div class="mono" style="font-weight:800;color:var(--gold);font-size:12px;">${esc(pr.letter_no)}</div>
                    <div class="text-muted" style="font-size:10.5px;white-space:nowrap;">${prSvcOff ? '<span style="color:#e11d48;font-weight:700;">🔴 Internet Mati</span>' : '<span style="color:#059669;font-weight:700;">🟢 Internet Nyala</span>'} • ${esc(pr.created_by)}</div>
                  </td>
                  <td style="white-space:nowrap;">
                    <div class="inv-act-row" style="justify-content:flex-start;">
                      <a class="btn btn-gold btn-sm inv-btn-xs" href="print.php?type=promise&promise_id=${pr.id}" target="_blank">📄 Surat A4</a>
                      ${!['paid', 'written_off', 'cancelled', 'void'].includes(pr.invoice_status)
                        ? `${claimRem > 0.01
                            ? `<button class="btn ${custLocked ? 'btn-ghost' : 'btn-emerald'} btn-sm inv-btn-xs" onclick="Views.openPayModal(${pr.invoice_id}, '${escJs(pr.invoice_no)}', '${escJs(pr.full_name)}', ${pr.total_amount}, ${pr.paid_amount || 0}, ${Number(pr.pending_amount || 0)}, {subtotal:${Number(pr.subtotal || 0)},psbFee:${Number(pr.installation_fee || 0)},taxAmount:${Number(pr.tax_amount || 0)},uniqueCode:${Number(pr.unique_code || 0)},isProrata:${Number(pr.is_prorata || 0)},payMode:'${escJs(pr.effective_payment_mode || '')}',cycleType:'${escJs(pr.effective_cycle_type || '')}',payMethodCode:'${escJs(pr.effective_payment_method || '')}',payMethodLabel:'${escJs(pr.effective_payment_method_label || '')}',custPendCnt:${Number(pr.customer_pending_collector_cnt || 0)},custPendAmt:${Number(pr.customer_pending_collector_amount || 0)}})">${custLocked ? '⏳ Validasi' : '✓ Bayar'}</button>`
                            : `<button class="btn btn-ghost btn-sm inv-btn-xs" style="color:var(--amber);" onclick="App.navigate('customer_settlements')">⏳ Antrean</button>`}`
                        : ''}
                      ${pr.status === 'active' ? `<button class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.quickSendWa(${pr.customer_id}, '${escJs(pr.full_name)}', '${escJs(pr.phone)}', 'Halo ${escJs(pr.full_name)}, mengingatkan Surat Janji Bayar ${escJs(pr.letter_no)} jatuh tempo tanggal ${escJs(pr.promised_date)} sebesar ${fmtRp(rem)}.')">💬 WA</button>` : ''}
                      ${pr.status === 'active' ? `<button class="btn btn-danger btn-sm inv-btn-xs" onclick="Views.cancelPromiseLetter(${pr.id})">✕</button>` : ''}
                    </div>
                  </td>
                  <td>
                    <div class="inv-cust-name" onclick="Views.openCustomerDrawer(${pr.customer_id})">${esc(pr.full_name)}</div>
                    <div class="inv-cust-meta">
                      <span>${esc(pr.invoice_no)}</span>
                      <span>•</span>
                      <span>📍 ${esc(pr.area || '-')}</span>
                      ${pr.reason ? `<span class="text-secondary" title="${esc(pr.reason)}" style="overflow:hidden;text-overflow:ellipsis;max-width:140px;">• ${esc(pr.reason)}</span>` : ''}
                    </div>
                  </td>
                  <td class="inv-date-row">
                    <div><b>${esc(pr.promised_date)}</b></div>
                    <div style="margin-top:3px;">${countdown}</div>
                  </td>
                  <td class="text-right mono" style="font-weight:800;white-space:nowrap;">
                    <div style="font-size:12.5px;">${fmtRp(rem > 0 ? rem : pr.promised_amount)}</div>
                    <div class="text-muted" style="font-size:10px;">Total ${fmtRp(pr.total_amount)}${prDiscAmt > 0 ? ` • <span style="color:var(--emerald);">Diskon -${fmtRp(prDiscAmt)}</span>` : ''}</div>
                  </td>
                  <td>${statusBadge(pr.status)}</td>
                </tr>
              `;
            }).join('') : '<tr><td colspan="6" class="text-muted" style="text-align:center;padding:28px;">Tidak ada Surat Janji Bayar sesuai filter area/tanggal saat ini.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;
  } else {
    const isOverdueSlice = ['overdue', 'overdue_prev', 'overdue_current'].includes(_invTab);
    const sliceTitle = _invTab === 'overdue_prev'
      ? `Menunggak dari Bulan Lalu — ${items.length} Tagihan (${fmtRp(sum.total_overdue_prev || 0)})`
      : (_invTab === 'overdue_current'
          ? `Lewat Jatuh Tempo Bulan Ini — ${items.length} Tagihan (${fmtRp(sum.total_overdue_current || 0)})`
          : `Daftar Tagihan Menunggak (Semua Lewat Jatuh Tempo) — ${items.length} Tagihan (${fmtRp(sum.total_overdue || 0)})`);
    const waModeArg = _invTab === 'overdue_prev' ? "'broadcast_overdue_prev'" : (_invTab === 'overdue_current' ? "'broadcast_overdue_current'" : "'broadcast_overdue'");
    const waBtnLbl = _invTab === 'overdue_prev' ? '💬 Broadcast WA Bln Lalu' : (_invTab === 'overdue_current' ? '💬 Broadcast WA JT Bln Ini' : '💬 Broadcast WA Menunggak');
    const overdueBannerHtml = isOverdueSlice ? `
      <div class="inv-banner inv-banner--rose">
        <div>
          <div style="font-weight:800;color:var(--rose);font-size:12.5px;">! ${sliceTitle}</div>
          <div class="text-secondary" style="font-size:11.5px;margin-top:2px;">Diurutkan dari keterlambatan paling lama. Kirim peringatan WA massal, terbitkan Surat Janji, eksekusi isolir, atau proses <b>⛔ Stop Permanen</b>.</div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:7px;">
            <button type="button" class="btn ${_invTab === 'overdue_prev' ? 'btn-danger' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchInvoiceTab('overdue_prev')">📅 Tunggak Bln Lalu (${sum.cnt_overdue_prev || 0})</button>
            <button type="button" class="btn ${_invTab === 'overdue_current' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchInvoiceTab('overdue_current')">⏱ Lewat JT Bln Ini (${sum.cnt_overdue_current || 0})</button>
            <button type="button" class="btn ${_invTab === 'overdue' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchInvoiceTab('overdue')">Gabungan Telat (${sum.cnt_overdue || 0})</button>
          </div>
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          <button type="button" class="btn btn-gold btn-sm inv-btn-xs" onclick="Views.broadcastOverdueWa(${waModeArg})">${waBtnLbl}</button>
          <a class="btn btn-ghost btn-sm inv-btn-xs" href="${csvHref}">⬇ CSV Daftar Ini</a>
        </div>
      </div>` : (_invTab === 'terminated' ? `
      <div class="inv-banner inv-banner--slate">
        <div>
          <div style="font-weight:800;font-size:12.5px;">⛔ Arsip Tagihan Pelanggan Stop Permanen &amp; Hapus Buku (Write-Off)</div>
          <div class="text-secondary" style="font-size:11.5px;margin-top:2px;">Invoice pelanggan berhenti permanen tidak lagi ditagihkan bulanan. Total piutang dihapus buku: <b class="mono">${fmtRp(sum.total_written_off || 0)}</b>. Histori tetap tersimpan untuk rekonsiliasi audit &amp; pembukuan.</div>
        </div>
        <a class="btn btn-ghost btn-sm inv-btn-xs" href="${csvHref}">⬇ CSV Arsip Stop Permanen</a>
      </div>` : '');

    const canRollbackRole = ['superadmin', 'admin', 'finance'].includes(String(state?.user?.role || '').toLowerCase());
    mainTableHtml = `
      ${overdueBannerHtml}
      <div class="table-wrap">
        <table class="data-table inv-table">
          <thead>
            <tr>
              <th>No Invoice</th>
              <th>Aksi &amp; Cetak</th>
              <th>Pelanggan &amp; Area</th>
              <th>Periode / Tanggal</th>
              <th class="text-right">Total &amp; Progres Bayar</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            ${items.length ? items.map(i => {
              const paidAmt = Number(i.paid_amount || 0);
              const remAmt = Number(i.remaining_amount ?? Math.max(0, Number(i.total_amount) - paidAmt));
              const pct = Number(i.paid_pct || 0);
              const lateDays = Number(i.overdue_days || 0);
              const lateMonths = Number(i.customer_overdue_months || 0);
              const discAmt = Number(i.discount_amount || 0);
              const isOverdueRow = i.status === 'overdue' || (lateDays > 0 && !['paid', 'written_off', 'cancelled', 'void'].includes(i.status));
              const canSendWa = !['paid', 'written_off', 'cancelled', 'void'].includes(i.status) && (isOverdueSlice || isOverdueRow);
              const canIsolir = i.customer_status === 'active' && (isOverdueSlice || i.status === 'overdue') && !i.active_promise_id;
              const canRollback = canRollbackRole && i.customer_status !== 'terminated' && !['written_off', 'cancelled', 'void'].includes(i.status) && (Number(i.validated_rollbackable_cnt || 0) > 0 || Number(i.pending_amount || 0) > 0);
              return `
                <tr>
                  <td>
                    <div class="inv-no">${esc(i.invoice_no)}</div>
                    <div class="inv-pkg" title="${esc(i.package_name || '-')}">${esc(i.package_name || '-')}</div>
                    <div class="inv-meta-tags">
                      ${i.effective_payment_mode ? `<span class="badge badge-muted inv-tag-xs">${i.effective_payment_mode === 'postpaid' ? 'Pasca' : 'Prabayar'}</span>` : ''}
                      ${Number(i.is_prorata || 0) === 1 ? '<span class="badge badge-success inv-tag-xs">Pro-Rata</span>' : ''}
                      ${Number(i.installation_fee || 0) > 0 ? '<span class="badge badge-warning inv-tag-xs">+PSB</span>' : ''}
                    </div>
                  </td>
                  <td>
                    <div class="inv-act-stack--left">
                      ${!['paid', 'written_off', 'cancelled', 'void'].includes(i.status)
                        ? `<div class="inv-act-row">
                            ${Number(i.claimable_remaining ?? (remAmt - Number(i.pending_amount || 0))) > 0.01
                              ? (() => {
                                  const custLocked = Number(i.customer_pending_collector_cnt || 0) > 0 || Number(i.pending_amount || 0) > 0;
                                  const btnLbl = custLocked ? '⏳ Validasi' : (i.status === 'partial' ? '+ Cicil' : '💳 Bayar/Setor');
                                  const btnCls = custLocked ? 'btn-ghost' : 'btn-emerald';
                                  const btnTitle = custLocked ? 'Sedang diproses di Terima Setoran — pelunasan wajib melalui Validasi Setoran' : 'Terima / Catat Pembayaran';
                                  return `<button class="btn ${btnCls} btn-sm inv-btn-xs" title="${btnTitle}" onclick="Views.openPayModal(${i.id}, '${escJs(i.invoice_no)}', '${escJs(i.full_name)}', ${i.total_amount}, ${paidAmt}, ${Number(i.pending_amount || 0)}, {subtotal:${Number(i.subtotal || 0)},psbFee:${Number(i.installation_fee || 0)},taxAmount:${Number(i.tax_amount || 0)},uniqueCode:${Number(i.unique_code || 0)},isProrata:${Number(i.is_prorata || 0)},payMode:'${escJs(i.effective_payment_mode || '')}',cycleType:'${escJs(i.effective_cycle_type || '')}',payMethodCode:'${escJs(i.effective_payment_method || '')}',payMethodLabel:'${escJs(i.effective_payment_method_label || '')}',custPendCnt:${Number(i.customer_pending_collector_cnt || 0)},custPendAmt:${Number(i.customer_pending_collector_amount || 0)}})">${btnLbl}</button>`;
                                })()
                              : `<button class="btn btn-ghost btn-sm inv-btn-xs" style="color:var(--amber);" onclick="App.navigate('customer_settlements')">⏳ Antrean</button>`}
                            <button class="btn btn-gold btn-sm inv-btn-xs" onclick="Views.openPromiseLetterModal(${i.id}, '${escJs(i.invoice_no)}', '${escJs(i.full_name)}', ${remAmt})" title="Terbitkan Surat Janji Bayar">🤝 Janji</button>
                            ${i.customer_status !== 'terminated' ? `<button class="btn btn-danger btn-sm inv-btn-xs" onclick="Views.openBillingStopModal(${i.customer_id}, 'Billing, Tagihan &amp; Auto-Isolir')" title="Stop Permanen &amp; Sinkronisasi Semua Modul">⛔ Stop</button>` : ''}
                           </div>
                           <div class="inv-act-row">
                            ${canRollback ? `<button class="btn btn-ghost btn-sm inv-btn-xs inv-btn-rollback" onclick="Views.openInvoiceRollbackModal(${i.id})" title="Rollback / Koreksi pembayaran tervalidasi atau pending pada tagihan ini">↺ Rollback</button>` : ''}
                            ${canSendWa ? `<button class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.quickSendWa(${i.customer_id}, '${escJs(i.full_name)}', '${escJs(i.phone)}', 'Halo ${escJs(i.full_name)}, tagihan ${escJs(i.invoice_no)} (JT ${escJs(i.due_date)}) telah menunggak ${lateDays} hari sebesar ${fmtRp(remAmt)}. Mohon segera lunasi agar layanan tidak terisolir.')" title="Kirim Peringatan WA">💬 WA</button>` : ''}
                            ${canIsolir ? `<button class="btn btn-danger btn-sm inv-btn-xs" onclick="Views.toggleIsolir(${i.customer_id}, true)" title="Isolir Pelanggan Ini">⚡ Isolir</button>` : ''}
                            <a class="btn btn-primary btn-sm inv-btn-xs" href="pay.php?invoice_id=${i.id}" target="_blank" title="Checkout QRIS / VA">💳 Link</a>
                            <a class="btn btn-ghost btn-sm inv-btn-xs" href="print.php?type=invoice&invoice_id=${i.id}" target="_blank" title="Invoice A4">A4</a>
                            <a class="btn btn-ghost btn-sm inv-btn-xs" href="print.php?type=thermal&invoice_id=${i.id}" target="_blank" title="Struk Thermal 58mm">🖨 58mm</a>
                           </div>`
                        : `<div class="inv-act-row">
                            ${canRollback ? `<button class="btn btn-ghost btn-sm inv-btn-xs inv-btn-rollback" onclick="Views.openInvoiceRollbackModal(${i.id})" title="Rollback / Koreksi pembayaran atau pindah ke pelanggan yang benar">↺ Rollback</button>` : ''}
                            ${i.customer_status === 'terminated' ? `<button class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.openCustomerDrawer(${i.customer_id})" title="Detail / Re-Aktivasi">Arsip 360°</button>` : ''}
                            <a class="btn btn-ghost btn-sm inv-btn-xs" href="print.php?type=invoice&invoice_id=${i.id}" target="_blank" title="Invoice A4">A4</a>
                            <a class="btn btn-ghost btn-sm inv-btn-xs" href="print.php?type=thermal&invoice_id=${i.id}" target="_blank" title="Struk Thermal 58mm">🖨 58mm</a>
                           </div>`
                      }
                    </div>
                  </td>
                  <td>
                    <div class="inv-cust-name" onclick="Views.openCustomerDrawer(${i.customer_id})">
                      <span>${esc(i.full_name)}</span>
                      ${i.customer_status === 'terminated' ? '<span class="badge badge-danger inv-tag-xs">⛔ Stop</span>' : (i.customer_status === 'isolated' ? '<span class="badge badge-warning inv-tag-xs">⚡ Terisolir</span>' : '')}
                    </div>
                    <div class="inv-cust-meta">
                      <span>${esc(i.customer_code)}</span>
                      <span>•</span>
                      <button type="button" class="inv-area-chip" onclick="Views.applyInvoiceAreaChip('${escJs(i.area)}')" title="Klik untuk filter area ini"><span>📍</span><span style="text-decoration:underline;text-decoration-style:dotted;text-underline-offset:2px;">${esc(i.area || '-')}</span></button>
                    </div>
                  </td>
                  <td class="inv-date-row">
                    <div><b>${esc(i.billing_period)}</b> <span class="text-muted">• Terbit ${esc(i.issue_date || '-')}</span></div>
                    <div style="margin-top:2px;color:${i.status === 'overdue' ? 'var(--rose)' : 'var(--text-muted)'};">
                      <span>JT: <b>${esc(i.due_date)}</b></span>
                      ${i.paid_at ? `<span style="color:var(--emerald);"> • Bayar ${esc(String(i.paid_at).slice(0, 10))}</span>` : ''}
                    </div>
                  </td>
                  <td class="text-right mono" style="min-width:155px;white-space:nowrap;">
                    <div class="inv-amt-total">${fmtRp(i.total_amount)}</div>
                    ${i.status === 'partial'
                      ? `<div style="margin-top:3px;">
                           <div style="font-size:10px;color:var(--emerald);">Dibayar ${fmtRp(paidAmt)} (${pct}%)</div>
                           <div class="progress-track" style="height:4px;margin:2px 0;"><div class="progress-fill" style="width:${pct}%;background:var(--purple);"></div></div>
                           <div style="font-size:10px;color:var(--rose);font-weight:700;">Sisa: ${fmtRp(remAmt)}${discAmt > 0 ? ` <span style="color:var(--emerald);">(-Diskon ${fmtRp(discAmt)})</span>` : ''}</div>
                         </div>`
                      : `<div class="text-muted" style="font-size:10px;margin-top:1px;">PPN ${fmtRp(i.tax_amount)}${discAmt > 0 ? ` • <span style="color:var(--emerald);font-weight:700;">Diskon -${fmtRp(discAmt)}</span>` : ''}</div>`
                    }
                  </td>
                  <td>
                    <div class="inv-status-pills">
                      ${i.status === 'overdue'
                        ? `<span class="badge ${i.overdue_bucket === 'prev' ? 'badge-danger' : 'badge-warning'}" style="font-size:9.5px;padding:1.5px 6px;">${i.overdue_bucket === 'prev' ? `📅 Tunggak Bln Lalu (${esc(i.billing_period)})` : '⏱ Lewat JT Bulan Ini'}</span>`
                        : statusBadge(i.status)}
                      ${lateDays > 0 ? `<span class="badge badge-danger mono" style="font-size:9.5px;padding:1.5px 6px;">Telat ${lateDays}h</span>` : ''}
                      ${lateMonths > 1 ? `<span class="badge badge-warning mono" style="font-size:9.5px;padding:1.5px 6px;">${lateMonths} bln</span>` : ''}
                    </div>
                    ${i.status !== 'paid' && Number(i.pending_amount || 0) > 0 ? `<div style="margin-top:3px;"><span class="badge badge-warning" style="font-size:9.5px;padding:1.5px 6px;">⏳ Menunggu Validasi: ${fmtRp(i.pending_amount)}</span></div>` : (i.status !== 'paid' && Number(i.customer_pending_collector_cnt || 0) > 0 ? `<div style="margin-top:3px;"><span class="badge badge-warning" style="font-size:9.5px;padding:1.5px 6px;">⏳ Proses Terima Setoran</span></div>` : '')}
                    ${i.active_promise_id ? `<div style="margin-top:3px;"><a class="badge badge-warning mono" href="print.php?type=promise&promise_id=${i.active_promise_id}" target="_blank" style="text-decoration:none;font-size:9.5px;padding:1.5px 6px;">🤝 ${esc(i.active_promise_letter)} (${esc(i.active_promise_date)})</a></div>` : ''}
                    ${i.payment_method ? `<div class="inv-rule-hint" title="${esc(i.payment_method)}">${esc(i.payment_method)}</div>` : (i.effective_payment_method_label ? `<div class="inv-rule-hint" title="Aturan: ${esc(i.effective_payment_method_label)}">Aturan: ${esc(i.effective_payment_method_label)}</div>` : '')}
                    ${(i.status === 'paid' || i.status === 'partial') && i.last_receipt_no ? `
                      <div style="margin-top:3px;display:flex;align-items:center;gap:4px;flex-wrap:wrap;">
                        <span class="badge badge-success inv-tag-xs">✓ Validasi: ${esc(i.last_validated_by || 'Admin')}</span>
                        ${i.last_cash_account_name ? `<button type="button" class="badge badge-info inv-tag-xs" style="border:none;cursor:pointer;" title="Buka mutasi ini di Keuangan & Buku Kas Global" onclick="Views.openCashbookFiltered({ period: 'all', source: 'customer_invoice', q: '${escJs(i.last_receipt_no)}' })">🏦 ${esc(i.last_cash_account_name)} ↗</button>` : ''}
                      </div>
                    ` : ''}
                  </td>
                </tr>
              `;
            }).join('') : '<tr><td colspan="6" class="text-muted" style="text-align:center;padding:28px;">Tidak ada data tagihan yang cocok dengan filter Area / Tanggal saat ini.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;
  }

  const invFilterOpen = isFinFilterOpen('inv');
  const activeInvCnt = activeFilterTags.length;

  el.innerHTML = `
    <div class="fin-page">
      <!-- Unified Command & Collapsible Filter Bar -->
      <div class="fin-cmd-bar">
        <div class="fin-cmd-top">
          <div class="fin-tab-pills">
            ${tabBtn('all', 'Semua', sum.cnt_all || 0)}
            ${tabBtn('paid', 'Sudah Lunas', sum.cnt_paid || 0)}
            ${tabBtn('unpaid', 'Belum Lunas', sum.cnt_unpaid || 0)}
            <button type="button" class="fin-tab-pill ${_invTab === 'overdue_prev' ? 'active' : ''}" style="${_invTab !== 'overdue_prev' && Number(sum.cnt_overdue_prev || 0) > 0 ? 'color:var(--rose);' : ''}" onclick="Views.switchInvoiceTab('overdue_prev')" title="Tagihan menunggak dari bulan-bulan sebelumnya">
              <span>Tunggak Bln Lalu</span><span class="fin-tab-cnt">${sum.cnt_overdue_prev || 0}</span>
            </button>
            <button type="button" class="fin-tab-pill ${_invTab === 'overdue_current' ? 'active' : ''}" style="${_invTab !== 'overdue_current' && Number(sum.cnt_overdue_current || 0) > 0 ? 'color:#b45309;' : ''}" onclick="Views.switchInvoiceTab('overdue_current')" title="Tagihan bulan ini yang melewati tanggal jatuh tempo">
              <span>Lewat JT Bln Ini</span><span class="fin-tab-cnt">${sum.cnt_overdue_current || 0}</span>
            </button>
            ${tabBtn('promise', 'Janji Bayar', sum.cnt_promise || 0)}
            ${tabBtn('partial', 'Sebagian', sum.cnt_partial || 0)}
            ${tabBtn('terminated', 'Stop', sum.cnt_terminated || 0)}
          </div>
          <div class="fin-cmd-actions">
            ${renderFinFilterToggle('inv', 'invFilterPanel', 'invFilterToggleBtn', 'invQuickResetBtn', activeInvCnt, 'Views.resetInvoiceFilters()')}
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.switchCycleTab('rules')" title="Atur siklus invoice, prorata &amp; jatuh tempo">⚙ Siklus</button>
            <a class="btn btn-ghost btn-sm" href="${csvHref}" title="Ekspor CSV sesuai filter aktif">⬇ CSV</a>
            <button type="button" class="btn btn-danger btn-sm" onclick="Views.runAutoIsolir()">⚡ Auto-Isolir</button>
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.openGenerateInvoicesModal()">+ Generate Tagihan</button>
          </div>
        </div>

        <div id="invFilterPanel" class="fin-filter-panel ${invFilterOpen ? '' : 'is-hidden'}">
          <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
            <input id="invSearch" class="input" style="width:205px;padding:7px 10px;font-size:12px;" placeholder="🔍 Cari invoice / nama / area..." value="${esc(f.q || '')}">

            <!-- SMART SEARCHABLE AREA DROPDOWN -->
            ${(() => {
              const selAreaObj = areas.find(a => a.area === f.area);
              const btnLabel = selAreaObj
                ? `📍 ${esc(selAreaObj.area)}`
                : `📍 Semua Area (${areas.length})`;
              const btnPill = selAreaObj
                ? (selAreaObj.unpaid_cnt > 0
                    ? `<span class="badge badge-danger mono" style="padding:2px 6px;font-size:10px;">${selAreaObj.unpaid_cnt} belum</span>`
                    : `<span class="badge badge-success mono" style="padding:2px 6px;font-size:10px;">${selAreaObj.total_cnt} inv</span>`)
                : `<span class="mono text-muted" style="font-size:10.5px;">▾</span>`;
              return `
                <div id="invAreaDropdown" class="smart-dd">
                  <button type="button" class="smart-dd-btn" style="border-color:${selAreaObj ? '#0284c7' : 'var(--border-strong)'};" onclick="Views.toggleAreaDropdown(event)">
                    <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${btnLabel}</span>
                    <span style="display:inline-flex;align-items:center;gap:5px;flex-shrink:0;">${btnPill}${selAreaObj ? '<span style="font-size:10px;opacity:0.7;">▾</span>' : ''}</span>
                  </button>
                  <div class="smart-dd-menu" onclick="event.stopPropagation()">
                    <div class="smart-dd-search">
                      <input id="invAreaSearchInput" class="input" style="width:100%;padding:6px 10px;font-size:12px;" placeholder="🔍 Cari nama area wilayah..." oninput="Views.filterAreaDropdownList(this.value)">
                    </div>
                    <div id="invAreaDropdownList" class="smart-dd-list">
                      <button type="button" class="smart-dd-item ${!selAreaObj ? 'active' : ''}" data-area-label="semua area" onclick="Views.applyInvoiceAreaChip('all')">
                        <span>🌐 Semua Area Wilayah</span>
                        <span class="badge badge-info mono" style="padding:2px 7px;font-size:10.5px;">${areas.length} area</span>
                      </button>
                      ${areas.map(a => {
                        const isAct = f.area === a.area;
                        return `
                          <button type="button" class="smart-dd-item ${isAct ? 'active' : ''}" data-area-label="${esc(a.area)}" onclick="Views.applyInvoiceAreaChip('${escJs(a.area)}')">
                            <div style="min-width:0;">
                              <div style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">📍 ${esc(a.area)}</div>
                              ${a.unpaid_cnt > 0 ? `<div class="mono text-muted" style="font-size:10px;">Tunggakan ${fmtRp(a.unpaid_amount)}</div>` : `<div class="mono text-muted" style="font-size:10px;">Semua lunas</div>`}
                            </div>
                            <div style="display:flex;align-items:center;gap:4px;flex-shrink:0;">
                              ${a.unpaid_cnt > 0 ? `<span class="badge badge-danger mono" style="padding:2px 6px;font-size:10px;">${a.unpaid_cnt} belum</span>` : ''}
                              <span class="badge badge-muted mono" style="padding:2px 6px;font-size:10px;">${a.total_cnt}</span>
                            </div>
                          </button>
                        `;
                      }).join('')}
                    </div>
                  </div>
                </div>
              `;
            })()}

            <select id="invPeriod" class="input" style="width:155px;padding:7px 10px;font-size:12px;">
              <option value="all">📆 Semua Periode</option>
              ${periods.map(p => `<option value="${esc(p)}" ${f.period === p ? 'selected' : ''}>${esc(p)}</option>`).join('')}
            </select>

            <select id="invDateField" class="input" style="width:155px;padding:7px 10px;font-size:12px;">
              <option value="due_date" ${(f.date_field || 'due_date') === 'due_date' ? 'selected' : ''}>🗓 Tgl Jatuh Tempo</option>
              <option value="issue_date" ${f.date_field === 'issue_date' ? 'selected' : ''}>🗓 Tgl Terbit</option>
              <option value="paid_at" ${f.date_field === 'paid_at' ? 'selected' : ''}>🗓 Tgl Bayar / Lunas</option>
              <option value="promised_date" ${f.date_field === 'promised_date' ? 'selected' : ''}>🗓 Tgl Janji Bayar</option>
            </select>

            <div style="display:inline-flex;align-items:center;gap:6px;flex-wrap:wrap;">
              <input id="invDateFrom" type="date" class="input mono" style="width:138px;padding:7px 9px;font-size:12px;" value="${esc(f.date_from || '')}" title="Dari Tanggal">
              <span class="text-muted" style="font-size:11.5px;font-weight:700;">s/d</span>
              <input id="invDateTo" type="date" class="input mono" style="width:138px;padding:7px 9px;font-size:12px;" value="${esc(f.date_to || '')}" title="Sampai Tanggal">
            </div>

            <button class="btn btn-primary btn-sm" id="btnInvFilter">Terapkan</button>
            ${hasActiveFilter ? `<button class="btn btn-ghost btn-sm" onclick="Views.resetInvoiceFilters()">↺ Reset</button>` : ''}
          </div>

          <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;padding-top:8px;border-top:1px dashed var(--border);">
            <span class="text-muted" style="font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;margin-right:2px;">⚡ Cepat:</span>
            ${presetBtn('today', 'Hari Ini')}
            ${presetBtn('last7', '7 Hari')}
            ${presetBtn('this_month', 'Bulan Ini')}
            ${presetBtn('last_month', 'Bulan Lalu')}
            ${presetBtn('overdue_before_today', 'Lewat JT')}
            ${presetBtn('next7_due', 'JT +7 Hari')}
            ${(f.date_from || f.date_to) ? `<button type="button" class="btn btn-ghost btn-sm" style="padding:4px 9px;font-size:11px;color:var(--rose);" onclick="Views.applyInvoiceDatePreset('')">✕ Hapus Tanggal</button>` : ''}
          </div>

          ${hasActiveFilter ? `
            <div class="fin-active-bar">
              <div>✦ <b>Filter Aktif:</b> ${activeFilterTags.join(' &nbsp;•&nbsp; ')} &nbsp;—&nbsp; <b>${_invTab === 'promise' ? promises.length : items.length}</b> data</div>
              <div style="display:flex;gap:8px;align-items:center;">
                <a class="btn btn-ghost btn-sm" style="padding:3px 9px;font-size:11px;" href="${csvHref}">⬇ CSV Filter</a>
                <button type="button" class="btn btn-ghost btn-sm" style="padding:3px 9px;font-size:11px;" onclick="Views.resetInvoiceFilters()">✕ Reset</button>
              </div>
            </div>
          ` : ''}
        </div>
      </div>

      <!-- Compact 4 Executive KPIs -->
      ${(() => {
        const cntAll = Math.max(1, Number(sum.cnt_all || 0));
        const cntPaid = Number(sum.cnt_paid || 0);
        const cntUnpaid = Number(sum.cnt_unpaid || 0);
        const cntOverdue = Number(sum.cnt_overdue || 0);
        const cntMonitor = Number(sum.cnt_promise || 0) + Number(sum.cnt_partial || 0);
        const discCnt = Number(sum.cnt_discounted || 0);
        return renderFinKpis([
          {
            key: 'paid', tone: 'fin-tone-emerald',
            title: 'Sudah Lunas', value: fmtRp(sum.total_paid || 0),
            pill: `${cntPaid} inv`, valStyle: 'color:var(--emerald);',
            pct: Math.round((cntPaid / cntAll) * 100),
            meta: `${cntPaid} lunas${discCnt > 0 ? ` • ${discCnt} diskon` : ''}${f.area && f.area !== 'all' ? ' • 📍 ' + esc(f.area) : ''}`,
            onclick: "Views.switchInvoiceTab('paid')",
          },
          {
            key: 'unpaid', tone: 'fin-tone-amber',
            title: 'Belum Lunas (Aktif)', value: fmtRp(sum.total_unpaid || 0),
            pill: `${cntUnpaid} inv`,
            pct: Math.round((cntUnpaid / cntAll) * 100),
            meta: `${cntUnpaid} tagihan aktif menunggu`,
            onclick: "Views.switchInvoiceTab('unpaid')",
          },
          {
            key: 'overdue', tone: 'fin-tone-rose',
            title: 'Total Telat (Bln Lalu + Kini)', value: fmtRp(sum.total_overdue || 0),
            pill: `${cntOverdue} inv`, valStyle: cntOverdue > 0 ? 'color:var(--rose);' : '',
            pct: Math.round((cntOverdue / cntAll) * 100),
            meta: `Bln lalu: ${sum.cnt_overdue_prev || 0} • Lewat JT: ${sum.cnt_overdue_current || 0}`,
            onclick: "Views.switchInvoiceTab('overdue')",
          },
          {
            key: 'promise', tone: 'fin-tone-violet',
            title: 'Janji & Sebagian', value: `${sum.cnt_promise || 0} Janji / ${sum.cnt_partial || 0} Cicil`,
            pill: 'Monitoring',
            pct: Math.min(100, Math.round((cntMonitor / cntAll) * 100)),
            meta: `Sisa cicilan: ${fmtRp(sum.total_partial_remaining || 0)}`,
            onclick: "Views.switchInvoiceTab('promise')",
          },
        ], ['overdue_prev', 'overdue_current'].includes(_invTab) ? 'overdue' : _invTab, 4);
      })()}

      <div class="card inv-surface-card">
        ${mainTableHtml}
      </div>
    </div>
  `;

  const applyFilters = (clearPreset = false) => {
    const next = {
      tab: _invTab,
      q: document.getElementById('invSearch').value,
      area: _invFilters.area || 'all',
      period: document.getElementById('invPeriod').value,
      date_field: document.getElementById('invDateField').value,
      date_from: document.getElementById('invDateFrom').value,
      date_to: document.getElementById('invDateTo').value,
      date_preset: clearPreset ? '' : _invFilters.date_preset,
    };
    invoices(el, next);
  };

  if (!window._invAreaOutsideBound) {
    window._invAreaOutsideBound = true;
    document.addEventListener('click', () => {
      const dd = document.getElementById('invAreaDropdown');
      if (dd) dd.classList.remove('open');
    });
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') {
        const dd = document.getElementById('invAreaDropdown');
        if (dd) dd.classList.remove('open');
      }
    });
  }

  const btnF = document.getElementById('btnInvFilter');
  if (btnF) btnF.addEventListener('click', () => applyFilters(false));
  const elSearch = document.getElementById('invSearch');
  if (elSearch) elSearch.addEventListener('keydown', (e) => { if (e.key === 'Enter') applyFilters(false); });
  const elPer = document.getElementById('invPeriod');
  if (elPer) elPer.addEventListener('change', () => applyFilters(false));
  const elDf = document.getElementById('invDateField');
  if (elDf) elDf.addEventListener('change', () => {
    if (document.getElementById('invDateFrom').value || document.getElementById('invDateTo').value) applyFilters(false);
    else _invFilters.date_field = elDf.value;
  });
  const elFrom = document.getElementById('invDateFrom');
  if (elFrom) elFrom.addEventListener('change', () => applyFilters(true));
  const elTo = document.getElementById('invDateTo');
  if (elTo) elTo.addEventListener('change', () => applyFilters(true));
}

function switchInvoiceTab(tab) {
  _closeInvDropdown();
  _invTab = tab;
  if (tab === 'promise' && _invFilters.date_field === 'due_date' && !_invFilters.date_from && !_invFilters.date_to) {
    _invFilters.date_field = 'promised_date';
  }
  const vc = document.getElementById('viewContainer');
  if (vc) invoices(vc, _invFilters);
  else navigate('invoices');
}

async function broadcastOverdueWa(mode = 'broadcast_overdue') {
  const validMode = ['broadcast_overdue', 'broadcast_overdue_prev', 'broadcast_overdue_current'].includes(mode) ? mode : 'broadcast_overdue';
  const modeTxt = validMode === 'broadcast_overdue_prev'
    ? 'MENUNGGAK DARI BULAN LALU'
    : (validMode === 'broadcast_overdue_current' ? 'LEWAT JATUH TEMPO BULAN INI' : 'MENUNGGAK');
  const areaLbl = (_invFilters.area && _invFilters.area !== 'all') ? ` khusus area ${_invFilters.area}` : '';
  if (!confirm(`Kirim Broadcast Peringatan WhatsApp ke seluruh pelanggan yang ${modeTxt}${areaLbl}?`)) return;
  try {
    const res = await api('whatsapp_send', {
      method: 'POST',
      body: { mode: validMode, area: _invFilters.area || 'all' },
    });
    toast(res.message, 'success');
  } catch (err) { toast(err.message, 'error'); }
}

function openGenerateInvoicesModal() {
  _closeInvDropdown();
  const nextMonth = new Date();
  nextMonth.setMonth(nextMonth.getMonth() + 1);
  const defaultPeriod = nextMonth.toISOString().slice(0, 7);

  openModal('Generate Tagihan Bulanan Massal', `
    <form id="genInvForm">
      <div class="form-group">
        <label class="form-label">Periode Tagihan (YYYY-MM)</label>
        <input class="input mono" name="period" required value="${defaultPeriod}" pattern="\\d{4}-\\d{2}">
      </div>
      <div class="form-group">
        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
          <input type="checkbox" name="notify_wa" value="1" checked>
          <span>Kirim notifikasi invoice otomatis via WhatsApp Gateway</span>
        </label>
      </div>
      <div class="text-secondary" style="font-size:12.5px;margin-bottom:16px;">
        Sistem otomatis menghitung tarif paket, diskon pelanggan, PPN 11%, dan kode unik. Pelanggan yang sudah memiliki invoice pada periode tersebut akan dilewati (anti-duplikat).
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Terbitkan Invoice Sekarang</button>
      </div>
    </form>
  `, 480);

  document.getElementById('genInvForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    try {
      const res = await api('invoices_generate', {
        method: 'POST',
        body: { period: fd.get('period'), notify_wa: fd.get('notify_wa') === '1' },
      });
      closeModal();
      toast(res.message, 'success');
      navigate('invoices');
    } catch (err) { toast(err.message, 'error'); }
  });
}

function _formatCashAccLabel(a) {
  const ico = a.account_type === 'bank' ? '🏦' : (a.account_type === 'gateway' ? '📱' : (a.account_type === 'ewallet' ? '💳' : '💵'));
  const accSuffix = a.account_number ? ` • ${a.account_number}` : '';
  return `${ico} ${a.name}${accSuffix} (${(a.account_type || 'cash').toUpperCase()})`;
}

async function openPayModal(invoiceId, invoiceNo, customerName, amount, alreadyPaid = 0, pendingAmount = 0, ruleMeta = null) {
  _closeInvDropdown();
  const remaining = Math.max(0, Math.round(Number(amount) - Number(alreadyPaid || 0)));
  const pend = Math.max(0, Math.round(Number(pendingAmount || 0)));
  const claimable = Math.max(0, remaining - pend);
  if (claimable <= 0) {
    toast(`Tagihan ${invoiceNo} sudah memiliki setoran ${fmtRp(pend)} menunggu validasi di menu Validasi Setoran.`, 'warning');
    return;
  }

  if (!_invCashAccountsCache.length || !_invCompanyBanksCache.length) {
    try {
      const bootRes = await api('invoices', { params: { tab: 'unpaid', period: 'all' } });
      _invCashAccountsCache = bootRes.data?.cash_accounts || [];
      _invCompanyBanksCache = bootRes.data?.company_banks || [];
    } catch (_) {}
  }

  const rm = (ruleMeta && typeof ruleMeta === 'object') ? ruleMeta : {};
  const defMethodCode = String(rm.payMethodCode || '');
  const defMethodLbl = rm.payMethodLabel || (defMethodCode ? formatPayMethodLabel(defMethodCode) : '');
  const isBankOrGwRule = defMethodCode === 'manual_transfer' || defMethodCode.startsWith('gateway_');
  const prefFlowMode = isBankOrGwRule ? 'office_tf' : 'office_cash';
  const userRole = String(state?.user?.role || '').toLowerCase();
  const custPendCnt = Number(rm.custPendCnt || 0);
  const custPendAmt = Number(rm.custPendAmt || 0);
  const lockedByTerimaSetoran = pend > 0 || custPendCnt > 0;
  const canOfficeDirect = ['superadmin', 'admin', 'finance'].includes(userRole) && !lockedByTerimaSetoran;
  const accs = _invCashAccountsCache || [];
  const companyBanks = _invCompanyBanksCache || [];
  const pickAccForType = (type) => {
    const m = accs.find(a => a.account_type === type)
      || (type === 'gateway' ? accs.find(a => a.account_type === 'bank') : null)
      || accs.find(a => Number(a.is_default) === 1)
      || accs[0];
    return m ? String(m.id) : '';
  };
  const pickCompanyBankForType = (wantedType) => {
    if (!companyBanks.length) return '';
    const m = companyBanks.find(b => b.account_type === wantedType) || companyBanks[0];
    return m ? String(m.key) : '';
  };
  const hasBreakdown = Number(rm.subtotal || 0) > 0 || Number(rm.psbFee || 0) > 0;

  openModal(lockedByTerimaSetoran ? `⏳ Wajib Validasi Setoran — ${invoiceNo}` : (canOfficeDirect ? `Pembayaran Tagihan — ${invoiceNo}` : `Ajukan Setoran Pelunasan — ${invoiceNo}`), `
    <form id="payForm">
      <input type="hidden" name="invoice_id" value="${invoiceId}">
      <div style="padding:14px 16px;border-radius:12px;background:var(--bg-elevated);margin-bottom:14px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
        <div>
          <div class="text-muted" style="font-size:11px;">PELANGGAN</div>
          <div style="font-weight:700;font-size:15px;">${esc(customerName)}</div>
          ${(rm.payMode || defMethodLbl) ? `<div style="display:flex;gap:4px;flex-wrap:wrap;margin-top:4px;">${rm.payMode ? `<span class="badge badge-info" style="font-size:9.5px;">${rm.payMode === 'postpaid' ? 'Pasca Bayar' : 'Prabayar'} • ${rm.cycleType === 'anniversary' ? 'Anniversary' : 'Kalender'}</span>` : ''}${defMethodLbl ? `<span class="badge badge-muted" style="font-size:9.5px;">💳 ${esc(defMethodLbl)}</span>` : ''}</div>` : ''}
          ${Number(alreadyPaid) > 0 ? `<div class="mono text-secondary" style="font-size:11px;margin-top:3px;">Sudah dibayar: ${fmtRp(alreadyPaid)} dari ${fmtRp(amount)}</div>` : ''}
          ${pend > 0 ? `<div class="mono" style="font-size:11px;color:#b45309;">Menunggu validasi: ${fmtRp(pend)}</div>` : ''}
        </div>
        <div class="text-right">
          <div class="text-muted" style="font-size:11px;">DAPAT DIBAYAR / DISETOR</div>
          <div id="payHeaderNetAmt" class="mono" style="font-weight:800;font-size:19px;color:var(--emerald);">${fmtRp(claimable)}</div>
        </div>
      </div>

      ${hasBreakdown ? `
        <div style="padding:9px 12px;border-radius:10px;background:var(--bg-surface);border:1px solid var(--border);font-size:11.5px;margin-bottom:12px;">
          <div style="display:flex;justify-content:space-between;"><span>Paket Layanan${Number(rm.isProrata) === 1 ? ' (Pro-Rata)' : ''}</span><b class="mono">${fmtRp(rm.subtotal || 0)}</b></div>
          ${Number(rm.psbFee || 0) > 0 ? `<div style="display:flex;justify-content:space-between;margin-top:2px;"><span>Biaya Pasang Baru (PSB)</span><b class="mono">${fmtRp(rm.psbFee)}</b></div>` : ''}
          ${Number(rm.taxAmount || 0) > 0 ? `<div style="display:flex;justify-content:space-between;margin-top:2px;"><span>PPN</span><b class="mono">${fmtRp(rm.taxAmount)}</b></div>` : ''}
          ${Number(rm.uniqueCode || 0) > 0 ? `<div style="display:flex;justify-content:space-between;margin-top:2px;"><span>Kode Unik Transfer</span><b class="mono">+ ${fmtRp(rm.uniqueCode)}</b></div>` : ''}
        </div>
      ` : ''}

      ${lockedByTerimaSetoran ? `
        <div style="padding:10px 12px;border-radius:10px;background:rgba(245,158,11,0.09);border:1px solid rgba(245,158,11,0.38);font-size:12px;margin-bottom:12px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
          <div>
            <b style="color:var(--amber);">🔒 Dikunci ke Antrean Validasi Setoran:</b>
            Pelanggan ini sedang dalam proses <b>Terima Setoran</b> (${custPendCnt > 0 ? `${custPendCnt} setoran • ` : ''}${fmtRp(custPendAmt > 0 ? custPendAmt : pend)} menunggu validasi). Pelunasan tidak bisa langsung di <b>Tagihan &amp; Auto-Isolir</b> — wajib melalui menu <b>Validasi Setoran</b>.
          </div>
          <button type="button" class="btn btn-emerald btn-sm" onclick="App.closeModal();App.navigate('customer_settlements')">✓ Buka Validasi Setoran →</button>
        </div>
      ` : ''}

      ${canOfficeDirect ? `
        <div class="form-group">
          <label class="form-label">Jalur Penerimaan Pembayaran ${defMethodLbl ? `<span class="badge badge-info" style="font-size:9.5px;">Aturan: ${esc(defMethodLbl)}</span>` : ''}</label>
          <select id="payFlowModeSel" class="input">
            <option value="office_cash" ${prefFlowMode === 'office_cash' ? 'selected' : ''}>🏢 Bayar Langsung di Kantor — Cash / Tunai (Langsung Lunas)</option>
            <option value="office_tf" ${prefFlowMode === 'office_tf' ? 'selected' : ''}>🏦 Bayar Langsung di Kantor — Transfer / QRIS / VA (Langsung Lunas)</option>
            <option value="collector_queue">⏳ Setoran Penagih Lapangan (Wajib Validasi Antrean)</option>
          </select>
        </div>
      ` : ''}

      <div class="form-group">
        <label class="form-label">Tipe Pembayaran</label>
        <select id="payModeSel" class="input" name="pay_mode">
          <option id="payModeFullOpt" value="full">✓ Bayar Penuh (${fmtRp(claimable)})</option>
          <option value="partial">◐ Bayar Sebagian / Cicilan</option>
        </select>
      </div>

      ${renderSettlementDiscountBox({ uid: 'invPayDisc', claimable })}

      <div id="partialAmtWrap" style="display:none;">
        <div class="form-group">
          <label class="form-label">Nominal Bayar Sebagian (Rp)</label>
          <input id="payAmountInput" class="input mono" type="number" name="pay_amount" min="${Math.min(1000, claimable)}" max="${claimable}" value="${Math.min(claimable, Math.max(1000, Math.round(claimable / 2)))}" disabled>
          <div style="display:flex;gap:6px;margin-top:6px;">
            <button type="button" class="btn btn-ghost btn-sm" onclick="const el=document.getElementById('payAmountInput');const mx=Number(el.max||${claimable});el.value=Math.min(mx,Math.max(Math.min(1000,mx),Math.round(mx*0.25)))">25%</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="const el=document.getElementById('payAmountInput');const mx=Number(el.max||${claimable});el.value=Math.min(mx,Math.max(Math.min(1000,mx),Math.round(mx*0.5)))">50%</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="const el=document.getElementById('payAmountInput');const mx=Number(el.max||${claimable});el.value=Math.min(mx,Math.max(Math.min(1000,mx),Math.round(mx*0.75)))">75%</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="const el=document.getElementById('payAmountInput');el.value=Number(el.max||${claimable})">100%</button>
          </div>
        </div>
        ${renderServiceActionToggle({
          uid: 'payPartSvc',
          name: 'service_action',
          shieldName: 'service_shield_until',
          showShield: true,
          defaultAction: 'on',
          defaultShieldDate: _fmtIsoDate(new Date(Date.now() + 3 * 86400000)),
          minDate: _fmtIsoDate(new Date()),
          title: 'Status Internet Setelah Bayar Sebagian',
          onDesc: 'Internet tetap nyala / buka isolir & tunda isolir s/d tgl target',
          offDesc: 'Matikan / pertahankan isolir hingga tagihan dilunasi penuh',
          disabled: true,
        })}
      </div>

      <div id="payOfficeFieldsWrap" style="${canOfficeDirect ? '' : 'display:none;'}">
        <div class="form-group">
          <label class="form-label">Masuk ke Akun Kas / Bank (Buku Kas Global) *</label>
          <select id="payCashAccSel" class="input" name="cash_account_id">
            ${accs.length
              ? accs.map(a => `<option value="${a.id}" data-type="${esc(a.account_type || 'cash')}" ${String(a.id) === pickAccForType('cash') ? 'selected' : ''}>${esc(_formatCashAccLabel(a))}</option>`).join('')
              : '<option value="">Kas / Bank Default</option>'
            }
          </select>
        </div>
        <div id="payCompanyBankWrap" class="pay-bank-box" style="display:none;">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
            <label class="form-label" style="margin:0;">🏢 Pilih Bank / Rekening Perusahaan Tujuan *</label>
            <button type="button" id="payManualBankToggleBtn" class="btn btn-ghost btn-sm" style="padding:1px 7px;font-size:10px;">+ Bank Lain</button>
          </div>
          <input type="hidden" id="payCompanyBankKeyHid" name="company_bank" value="${esc(companyBanks[0]?.key || '__manual__')}">
          ${companyBanks.length ? `
            <div id="payBankChipsWrap" class="pay-bank-grid">
              ${companyBanks.map((b, idx) => `
                <button type="button" class="pay-bank-chip ${idx === 0 ? 'active' : ''}" data-bank-key="${esc(b.key)}" data-acc-id="${esc(String(b.cash_account_id || ''))}" data-bank-type="${esc(b.account_type || 'bank')}">
                  <div class="pay-bank-chip-top">
                    <span style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${b.account_type === 'gateway' ? '📱' : '🏦'} ${esc(b.short_name)}</span>
                    <span class="badge badge-muted" style="font-size:8.5px;padding:1px 5px;">${esc(b.badge || 'Bank')}</span>
                  </div>
                  <div class="pay-bank-chip-sub" title="${esc(b.label)}">${esc(b.account_number || (b.account_type === 'gateway' ? 'Otomatis Gateway' : b.label))}</div>
                </button>
              `).join('')}
            </div>
            <div id="payCompanyBankSummary" class="pay-bank-summary"></div>
          ` : `<div class="text-muted" style="font-size:11px;margin-top:4px;">Belum ada rekening perusahaan terdaftar di Pengaturan.</div>`}
          <div id="payManualBankInputWrap" style="display:${companyBanks.length ? 'none' : 'block'};margin-top:7px;">
            <input id="payManualBankInput" class="input" placeholder="Ketik bank perusahaan tujuan (mis: Bank BNI 0099112233)" style="font-size:12px;">
          </div>
        </div>
        <div id="payTfExtraWrap" style="display:none;">
          <div id="paySenderGrid" class="form-grid" style="gap:10px;">
            <div class="form-group">
              <label id="paySenderNameLbl" class="form-label">Nama Pengirim (Opsional)</label>
              <input id="paySenderNameInp" class="input" name="sender_name" placeholder="Nama pemilik rekening">
            </div>
            <div id="paySenderBankCol" class="form-group">
              <label class="form-label">Bank Pengirim (Opsional)</label>
              <input id="payTransferBankInp" class="input" name="transfer_bank" placeholder="Contoh: BRI / BNI / DANA">
            </div>
          </div>
        </div>
      </div>

      <div id="payCollectorMethodWrap" class="form-group" style="${canOfficeDirect ? 'display:none;' : ''}">
        <label class="form-label">Metode Pembayaran Penagih</label>
        <select id="payMethodSel" class="input" name="method">
          <option value="Tunai Kolektor">💵 Tunai Kolektor / Lapangan</option>
          <option value="Transfer Bank">🏦 Transfer Bank</option>
          <option value="QRIS">📱 QRIS</option>
          <option value="Virtual Account">💳 Virtual Account</option>
        </select>
      </div>

      <div class="form-group">
        <label class="form-label">Catatan (Opsional)</label>
        <input class="input" name="notes" placeholder="Contoh: Bayar langsung di loket kantor / Bukti transfer BCA">
      </div>

      <div id="payInfoOfficeBanner" style="${canOfficeDirect ? '' : 'display:none;'}padding:10px 12px;border-radius:10px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.35);font-size:12px;color:#059669;margin-bottom:14px;">
        ✅ <b>Pelunasan Loket Kantor:</b> Status invoice langsung <b>Lunas (+ Auto Un-Isolir)</b>, masuk ke akun Kas/Bank di <b>Buku Kas Global</b>, dan tercatat otomatis di tab <b>Sudah Tervalidasi</b>.
      </div>
      <div id="payInfoQueueBanner" style="${canOfficeDirect ? 'display:none;' : ''}padding:10px 12px;border-radius:10px;background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.35);font-size:12px;color:#b45309;margin-bottom:14px;">
        ⏳ <b>Wajib Antrean Validasi:</b> Setoran penagih masuk ke menu <b>Validasi Setoran</b> terlebih dahulu — status invoice otomatis <b>Lunas &amp; Auto Un-Isolir</b> segera setelah divalidasi.
      </div>

      <div style="display:flex;justify-content:flex-end;gap:10px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button id="paySubmitBtn" type="submit" class="btn ${canOfficeDirect ? 'btn-emerald' : 'btn-primary'}">${canOfficeDirect ? '✓ Lunasi &amp; Masuk Kas Sekarang' : '⏳ Kirim ke Validasi Setoran'}</button>
      </div>
    </form>
  `, 540);

  const flowSel = document.getElementById('payFlowModeSel');
  const accSel = document.getElementById('payCashAccSel');
  const compBankKeyHid = document.getElementById('payCompanyBankKeyHid');
  const manualBankBtn = document.getElementById('payManualBankToggleBtn');
  const manualBankWrap = document.getElementById('payManualBankInputWrap');
  const manualBankInp = document.getElementById('payManualBankInput');
  const bankSummaryEl = document.getElementById('payCompanyBankSummary');
  const senderBankCol = document.getElementById('paySenderBankCol');
  const senderNameLbl = document.getElementById('paySenderNameLbl');
  const senderNameInp = document.getElementById('paySenderNameInp');
  let _syncingPayBank = false;

  const getSelectedCompanyBank = () => {
    const key = compBankKeyHid ? compBankKeyHid.value : '';
    return companyBanks.find(b => String(b.key) === String(key)) || null;
  };

  const syncBankExtraUi = () => {
    const selAccType = accSel?.selectedOptions[0]?.getAttribute('data-type') || 'cash';
    const bObj = getSelectedCompanyBank();
    const isManual = !bObj || (compBankKeyHid && compBankKeyHid.value === '__manual__');
    const effType = !isManual ? (bObj?.account_type || selAccType) : selAccType;
    const isGw = effType === 'gateway';

    if (bankSummaryEl) {
      if (isManual) {
        bankSummaryEl.innerHTML = '<span>✍️ <b>Input Manual:</b> Ketik nama bank &amp; rekening tujuan perusahaan di bawah.</span>';
      } else if (bObj) {
        bankSummaryEl.innerHTML = `<span>✓ <b>Tujuan:</b> ${esc(bObj.label)}</span>`;
      }
    }
    if (manualBankWrap) manualBankWrap.style.display = isManual ? 'block' : 'none';
    if (manualBankBtn) manualBankBtn.textContent = isManual ? '← Pilih Daftar Bank' : '+ Bank Lain';
    if (senderBankCol) senderBankCol.style.display = isGw ? 'none' : '';
    if (senderNameLbl) senderNameLbl.textContent = isGw ? 'Nama Pembayar / Ref QRIS (Opsional)' : 'Nama Pengirim (Opsional)';
    if (senderNameInp) senderNameInp.placeholder = isGw ? 'Nama pembayar atau kode ref QRIS/VA' : 'Nama pemilik rekening pengirim';
  };

  const selectCompanyBankByKey = (bankKey, syncCashAcc = true) => {
    _syncingPayBank = true;
    try {
      const targetKey = bankKey || '__manual__';
      if (compBankKeyHid) compBankKeyHid.value = targetKey;
      document.querySelectorAll('#payBankChipsWrap .pay-bank-chip').forEach(ch => {
        ch.classList.toggle('active', ch.getAttribute('data-bank-key') === targetKey);
      });
      const bObj = companyBanks.find(b => String(b.key) === String(targetKey));
      const linkedAccId = bObj ? String(bObj.cash_account_id || '') : '';
      if (syncCashAcc && accSel && linkedAccId && accSel.querySelector(`option[value="${CSS.escape(linkedAccId)}"]`)) {
        accSel.value = linkedAccId;
      }
      syncBankExtraUi();
    } finally {
      _syncingPayBank = false;
    }
  };

  let _discLive = { disc: 0, net: claimable };

  const syncBankBoxVisibility = () => {
    const mode = canOfficeDirect ? (flowSel?.value || 'office_cash') : 'collector_queue';
    const isOffice = mode === 'office_cash' || mode === 'office_tf';
    const isPart = document.getElementById('payModeSel')?.value === 'partial';
    const zeroNetFull = !isPart && _discLive.net <= 0;
    const showBankDetails = isOffice && mode === 'office_tf' && !zeroNetFull;
    const cbWrap = document.getElementById('payCompanyBankWrap');
    const tfWrap = document.getElementById('payTfExtraWrap');
    if (cbWrap) cbWrap.style.display = showBankDetails ? '' : 'none';
    if (tfWrap) tfWrap.style.display = showBankDetails ? '' : 'none';
    if (showBankDetails) syncBankExtraUi();
    return showBankDetails;
  };

  const syncFlowUi = () => {
    const mode = canOfficeDirect ? (flowSel?.value || 'office_cash') : 'collector_queue';
    const isOffice = mode === 'office_cash' || mode === 'office_tf';
    const isPart = document.getElementById('payModeSel')?.value === 'partial';
    const officeWrap = document.getElementById('payOfficeFieldsWrap');
    const colWrap = document.getElementById('payCollectorMethodWrap');
    const offBanner = document.getElementById('payInfoOfficeBanner');
    const qBanner = document.getElementById('payInfoQueueBanner');
    const subBtn = document.getElementById('paySubmitBtn');
    const discAmt = Number(_discLive.disc || 0);
    const netAmt = Number(_discLive.net || 0);
    const cashPart = isPart ? Math.max(0, Number(document.getElementById('payAmountInput')?.value || 0)) : netAmt;
    const totalSettled = cashPart + discAmt;
    const remAfter = Math.max(0, claimable - totalSettled);
    const zeroNetFull = !isPart && netAmt <= 0;

    if (officeWrap) officeWrap.style.display = (isOffice && !zeroNetFull) ? '' : 'none';
    if (colWrap) colWrap.style.display = (isOffice || zeroNetFull) ? 'none' : '';
    if (offBanner) {
      offBanner.style.display = isOffice ? '' : 'none';
      if (zeroNetFull) {
        offBanner.innerHTML = `🏷️ <b>Diskon Pelunasan 100% (Pemutihan ${fmtRp(discAmt)}):</b> Status invoice langsung <b>LUNAS (+ Auto Un-Isolir)</b> dengan kas masuk <b>Rp 0</b> (tidak menambah saldo Buku Kas Global).`;
      } else if (isPart) {
        const discPartStr = discAmt > 0 ? ` + Diskon <b class="mono">${fmtRp(discAmt)}</b>` : '';
        const remStr = remAfter <= 1 ? ' → <b style="color:var(--emerald);">✓ LUNAS PENUH (+ Auto Un-Isolir)</b>' : ` → Sisa: <b class="mono">${fmtRp(remAfter)}</b>`;
        offBanner.innerHTML = `◐ <b>Bayar Sebagian Loket Kantor:</b> Kas <b class="mono">${fmtRp(cashPart)}</b>${discPartStr} = <b>${fmtRp(totalSettled)}</b>${remStr}. Status internet mengikuti pilihan <b>Internet Nyala / Mati</b> di atas.`;
      } else {
        const discSuffix = discAmt > 0 ? ` (Diskon <b class="mono">-${fmtRp(discAmt)}</b> → Kas masuk <b class="mono">${fmtRp(netAmt)}</b>)` : '';
        offBanner.innerHTML = `✅ <b>Pelunasan Loket Kantor:</b> Status invoice langsung <b>Lunas (+ Auto Un-Isolir)</b>${discSuffix}, masuk ke akun Kas/Bank di <b>Buku Kas Global</b>, dan tercatat otomatis di tab <b>Sudah Tervalidasi</b>.`;
      }
    }
    if (qBanner) qBanner.style.display = isOffice ? 'none' : '';
    if (subBtn) {
      subBtn.className = `btn ${isOffice ? 'btn-emerald' : 'btn-primary'}`;
      subBtn.textContent = isOffice
        ? (zeroNetFull ? '🏷️ Lunasi 100% dengan Diskon' : (isPart ? '◐ Catat Cicilan & Masuk Kas' : '✓ Lunasi & Masuk Kas Sekarang'))
        : '⏳ Kirim ke Validasi Setoran';
    }
    if (accSel && isOffice && !_syncingPayBank) {
      const wantedType = mode === 'office_tf' ? (defMethodCode.startsWith('gateway_') ? 'gateway' : 'bank') : 'cash';
      const wanted = pickAccForType(wantedType);
      if (wanted) accSel.value = wanted;
      if (mode === 'office_tf') {
        const defBankKey = pickCompanyBankForType(wantedType);
        if (defBankKey) selectCompanyBankByKey(defBankKey, true);
      }
    }
    syncBankBoxVisibility();
  };

  document.querySelectorAll('#payBankChipsWrap .pay-bank-chip').forEach(btn => {
    btn.addEventListener('click', () => {
      selectCompanyBankByKey(btn.getAttribute('data-bank-key') || '', true);
    });
  });

  if (manualBankBtn) {
    manualBankBtn.addEventListener('click', () => {
      const currentlyManual = compBankKeyHid && compBankKeyHid.value === '__manual__';
      if (currentlyManual && companyBanks.length) {
        const selAccType = accSel?.selectedOptions[0]?.getAttribute('data-type') || 'bank';
        selectCompanyBankByKey(pickCompanyBankForType(selAccType) || companyBanks[0].key, true);
      } else {
        selectCompanyBankByKey('__manual__', false);
        setTimeout(() => manualBankInp?.focus(), 20);
      }
    });
  }

  accSel?.addEventListener('change', () => {
    if (_syncingPayBank) return;
    const accId = accSel.value;
    const accType = accSel.selectedOptions[0]?.getAttribute('data-type') || 'cash';
    if (flowSel) {
      const nextMode = accType === 'cash' ? 'office_cash' : 'office_tf';
      if (flowSel.value !== nextMode) {
        _syncingPayBank = true;
        flowSel.value = nextMode;
        syncFlowUi();
        _syncingPayBank = false;
      }
    }
    const isVisible = syncBankBoxVisibility();
    if (isVisible) {
      const curObj = getSelectedCompanyBank();
      if (!curObj || String(curObj.cash_account_id) !== String(accId)) {
        const match = companyBanks.find(b => String(b.cash_account_id) === String(accId))
          || companyBanks.find(b => b.account_type === accType);
        if (match) selectCompanyBankByKey(match.key, false);
        else syncBankExtraUi();
      } else {
        syncBankExtraUi();
      }
    }
  });
  document.getElementById('payModeSel')?.addEventListener('change', (e) => {
    const isPart = e.target.value === 'partial';
    const wrap = document.getElementById('partialAmtWrap');
    const inp = document.getElementById('payAmountInput');
    if (wrap) {
      wrap.style.display = isPart ? 'block' : 'none';
      wrap.querySelectorAll('input, select').forEach(ctrl => { ctrl.disabled = !isPart; });
    }
    if (inp) inp.disabled = !isPart;
    syncFlowUi();
  });
  document.getElementById('payAmountInput')?.addEventListener('input', syncFlowUi);
  flowSel?.addEventListener('change', syncFlowUi);

  bindSettlementDiscountBox('invPayDisc', claimable, {
    payInputId: 'payAmountInput',
    onlySyncWhenAuto: () => false,
    onUpdate: ({ disc, net }) => {
      _discLive = { disc, net };
      const hdr = document.getElementById('payHeaderNetAmt');
      if (hdr) hdr.textContent = fmtRp(net);
      const opt = document.getElementById('payModeFullOpt');
      if (opt) opt.textContent = disc > 0 ? `✓ Bayar Penuh Setelah Diskon (${fmtRp(net)})` : `✓ Bayar Penuh (${fmtRp(net)})`;
      syncFlowUi();
    },
  });
  syncFlowUi();

  document.getElementById('payForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = document.getElementById('paySubmitBtn');
    const origTxt = btn?.textContent || '';
    if (btn) { btn.disabled = true; btn.textContent = 'Memproses...'; }
    try {
      const body = Object.fromEntries(new FormData(e.target).entries());
      const flowMode = canOfficeDirect ? (flowSel?.value || 'office_cash') : 'collector_queue';
      const selAccType = accSel?.selectedOptions[0]?.getAttribute('data-type') || 'cash';
      if (flowMode === 'office_cash' && selAccType === 'cash') {
        body.validation_mode = 'validated';
        body.source_type = 'admin';
        body.method = 'Cash Kantor';
        body.channel = 'Loket Kantor (Cash)';
        delete body.sender_name;
        delete body.transfer_bank;
      } else if (flowMode === 'office_tf' || (flowMode === 'office_cash' && ['bank', 'gateway', 'ewallet'].includes(selAccType))) {
        const bObj = getSelectedCompanyBank();
        const isManual = !bObj || (compBankKeyHid && compBankKeyHid.value === '__manual__');
        const manualTxt = String(manualBankInp?.value || '').trim();
        const compLabel = isManual ? manualTxt : String(bObj?.label || '').trim();
        const compShort = isManual ? (manualTxt.split(/[\s\-\/]+/)[0] || 'Transfer') : String(bObj?.short_name || '').trim();
        const compType = isManual ? selAccType : (bObj?.account_type || selAccType);
        const senderBankTxt = compType === 'gateway' ? '' : String(body.transfer_bank || '').trim();
        if (compLabel && senderBankTxt) {
          body.transfer_bank = `${senderBankTxt} → ${compLabel}`.slice(0, 120);
        } else if (compLabel) {
          body.transfer_bank = compLabel.slice(0, 120);
        } else if (senderBankTxt) {
          body.transfer_bank = senderBankTxt.slice(0, 120);
        } else {
          delete body.transfer_bank;
        }
        body.validation_mode = 'validated';
        body.source_type = 'admin';
        body.method = compType === 'gateway' ? 'QRIS / Gateway' : 'Transfer Bank';
        body.channel = compShort ? `Loket Kantor (${compShort})` : 'Loket Kantor (Transfer)';
      } else {
        body.validation_mode = 'pending';
        body.source_type = 'collector';
      }
      delete body.company_bank;
      if (body.cash_account_id) body.cash_account_id = Number(body.cash_account_id);
      const res = await api('invoice_pay', { method: 'POST', body });
      closeModal();
      closeDrawer();
      toast(res.message, 'success');
      navigate(state.route);
    } catch (err) {
      toast(err.message, 'error');
      if (btn) { btn.disabled = false; btn.textContent = origTxt; }
    }
  });
}

async function openInvoiceRollbackModal(invoiceId) {
  _closeInvDropdown();
  try {
    const res = await api('invoice_rollback_info', { params: { invoice_id: invoiceId } });
    const d = res.data || {};
    const inv = d.invoice || {};
    const valPays = d.payments || [];
    const pendPays = d.pending_payments || [];
    const openTargets = d.target_invoices || [];

    if (!valPays.length && !pendPays.length) {
      toast(`Tidak ada pembayaran yang dapat di-rollback pada ${inv.invoice_no || 'invoice ini'}.`, 'warning');
      return;
    }

    if (!valPays.length && pendPays.length) {
      const pp = pendPays[0];
      openModal(`↺ Rollback Antrean Pending — ${esc(inv.invoice_no)}`, `
        <form id="invPendRollbackForm">
          <input type="hidden" name="payment_id" value="${pp.id}">
          <div style="padding:11px 13px;border-radius:10px;background:rgba(245,158,11,0.09);border:1px solid rgba(245,158,11,0.35);font-size:12px;margin-bottom:12px;">
            <div><b>${esc(inv.full_name)}</b> <span class="mono text-muted">(${esc(inv.customer_code)})</span></div>
            <div style="margin-top:4px;">Setoran Pending: <b class="mono">${esc(pp.receipt_no)}</b> • Nominal <b class="mono">${fmtRp(pp.amount)}</b>${Number(pp.discount_amount || 0) > 0 ? ` + Diskon <b class="mono">${fmtRp(pp.discount_amount)}</b>` : ''} • Penagih: <b>${esc(pp.received_by || '-')}</b></div>
            <div class="text-muted" style="margin-top:4px;">Membatalkan setoran antrean ini akan membuka kembali sisa tagihan di Billing &amp; tidak masuk ke Buku Kas Global.</div>
          </div>
          ${pendPays.length > 1 ? `
            <div class="form-group">
              <label class="form-label">Pilih Setoran Antrean yang Di-Rollback *</label>
              <select class="input" name="payment_id">
                ${pendPays.map(x => `<option value="${x.id}">${esc(x.receipt_no)} — ${fmtRp(x.amount)} (${esc(x.method)} • ${esc(x.received_by || '-')})</option>`).join('')}
              </select>
            </div>
          ` : ''}
          <div class="form-group">
            <label class="form-label">Alasan Rollback Antrean *</label>
            <input name="reason" class="input" required value="Rollback setoran pending dari Tagihan & Auto-Isolir" placeholder="Alasan pembatalan...">
          </div>
          <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
            <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Tutup</button>
            <button id="invPendRbBtn" type="submit" class="btn btn-danger">↺ Rollback Setoran Antrean</button>
          </div>
        </form>
      `, 520);
      document.getElementById('invPendRollbackForm')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = document.getElementById('invPendRbBtn');
        const orig = btn?.textContent || '';
        if (btn) { btn.disabled = true; btn.textContent = 'Memproses...'; }
        try {
          const body = Object.fromEntries(new FormData(e.target).entries());
          body.payment_id = Number(body.payment_id);
          const r = await api('customer_settlement_cancel', { method: 'POST', body });
          closeModal();
          toast(r.message, 'success');
          navigate(state.route);
        } catch (err) {
          toast(err.message, 'error');
          if (btn) { btn.disabled = false; btn.textContent = orig; }
        }
      });
      return;
    }

    const renderTargetOpts = (payObj, q = '') => {
      const needTotal = Number(payObj?.amount || 0) + Number(payObj?.discount_amount || 0);
      const term = String(q || '').trim().toLowerCase();
      const filtered = openTargets.filter(t => {
        if (Number(t.claimable_remaining || 0) + 1 < needTotal) return false;
        if (!term) return true;
        return `${t.full_name} ${t.invoice_no} ${t.customer_code} ${t.area || ''}`.toLowerCase().includes(term);
      });
      if (!filtered.length) return '<option value="">-- Tidak ada tagihan terbuka lain dengan sisa ≥ nominal pembayaran ini --</option>';
      return filtered.map(t => `<option value="${t.id}">${esc(t.full_name)} • ${esc(t.invoice_no)} (Sisa: ${fmtRp(t.claimable_remaining)}${t.area ? ' • ' + esc(t.area) : ''})</option>`).join('');
    };

    const firstPay = valPays[0];
    const hasEligibleTargets = openTargets.some(t => Number(t.claimable_remaining || 0) + 1 >= (Number(firstPay.amount || 0) + Number(firstPay.discount_amount || 0)));

    openModal(`↺ Rollback Pembayaran — ${esc(inv.invoice_no)}`, `
      <form id="invRollbackForm">
        <div style="padding:11px 13px;border-radius:11px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12px;">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
            <div>
              <b>${esc(inv.full_name)}</b> <span class="mono text-muted">(${esc(inv.customer_code)} • ${esc(inv.invoice_no)})</span>
              <div id="invRbPayMeta" class="text-muted" style="margin-top:3px;"></div>
            </div>
            <div id="invRbPayAmt" class="mono" style="font-size:17px;font-weight:800;color:var(--rose);"></div>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Kwitansi / Pembayaran yang Di-Rollback *</label>
          <select id="invRbPaySel" name="payment_id" class="input mono" style="font-size:12px;">
            ${valPays.map(p => `<option value="${p.id}">${esc(p.receipt_no)} • ${fmtRp(p.amount)}${Number(p.discount_amount || 0) > 0 ? ` (+Diskon ${fmtRp(p.discount_amount)})` : ''} • ${esc(p.method)}</option>`).join('')}
          </select>
        </div>

        <div class="form-group">
          <label class="form-label">Mode Rollback *</label>
          <select id="invRbModeSel" name="revise_mode" class="input">
            <option value="void" selected>↩ Rollback Penuh (Kembalikan Status Tagihan, Tarik Buku Kas &amp; Auto-Isolir jika Telat)</option>
            <option value="transfer">🔄 Rollback &amp; Pindahkan ke Pelanggan / Tagihan yang Benar</option>
          </select>
        </div>

        <div id="invRbTransferWrap" style="display:none;">
          <div class="form-group">
            <label class="form-label">Cari Pelanggan / Tagihan Tujuan yang Benar *</label>
            <input id="invRbTargetSearch" type="text" class="input" placeholder="🔍 Ketik nama pelanggan / no invoice / area..." style="margin-bottom:6px;">
            <select id="invRbTargetSel" name="target_invoice_id" class="input">
              ${renderTargetOpts(firstPay, '')}
            </select>
          </div>
        </div>

        <div id="invRbImpactBox" style="padding:9px 11px;border-radius:10px;background:rgba(244,63,94,0.07);border:1px solid rgba(244,63,94,0.28);font-size:11.5px;margin-bottom:12px;line-height:1.5;"></div>

        <div class="form-group">
          <label class="form-label">Alasan Rollback (Wajib untuk Jejak Audit) *</label>
          <input name="reason" class="input" required value="Rollback pelunasan tagihan (${esc(inv.invoice_no)})" placeholder="Contoh: Salah input pembayaran / batal transfer">
        </div>

        <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
          <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Tutup</button>
          <button id="invRbSubmitBtn" type="submit" class="btn btn-danger">↺ Eksekusi Rollback Sekarang</button>
        </div>
      </form>
    `, 560);

    const paySel = document.getElementById('invRbPaySel');
    const modeSel = document.getElementById('invRbModeSel');
    const tfWrap = document.getElementById('invRbTransferWrap');
    const tgtSearch = document.getElementById('invRbTargetSearch');
    const tgtSel = document.getElementById('invRbTargetSel');
    const metaEl = document.getElementById('invRbPayMeta');
    const amtEl = document.getElementById('invRbPayAmt');
    const impEl = document.getElementById('invRbImpactBox');
    const subBtn = document.getElementById('invRbSubmitBtn');

    const syncRbUi = (refreshTargets = false) => {
      const pObj = valPays.find(x => String(x.id) === String(paySel?.value || '')) || valPays[0];
      if (metaEl && pObj) {
        metaEl.innerHTML = `Metode: <b>${esc(pObj.method)}</b>${pObj.cash_account_name ? ` • Kas: <b>${esc(pObj.cash_account_name)}</b>` : ''}${Number(pObj.discount_amount || 0) > 0 ? ` • Diskon: <b style="color:var(--emerald);">${fmtRp(pObj.discount_amount)}</b>` : ''} • Validasi: <b>${esc(pObj.validated_by || 'Admin')}</b>`;
      }
      if (amtEl && pObj) amtEl.textContent = fmtRp(pObj.amount);
      if (refreshTargets && tgtSel) tgtSel.innerHTML = renderTargetOpts(pObj, tgtSearch?.value || '');
      const isTf = (modeSel?.value || 'void') === 'transfer';
      if (tfWrap) tfWrap.style.display = isTf ? '' : 'none';
      if (subBtn) {
        subBtn.className = `btn ${isTf ? 'btn-primary' : 'btn-danger'}`;
        subBtn.textContent = isTf ? '🔄 Rollback & Pindahkan Pembayaran' : '↺ Eksekusi Rollback Sekarang';
      }
      if (impEl && pObj) {
        impEl.innerHTML = isTf
          ? `<b>Dampak Sinkronisasi:</b><br>1. Kwitansi <b>${esc(pObj.receipt_no)}</b> dibatalkan &amp; <b>${esc(inv.invoice_no)}</b> (${esc(inv.full_name)}) kembali belum lunas / telat (+ Auto-Isolir jika lewat JT).<br>2. Pembayaran ${fmtRp(pObj.amount)} langsung dipindahkan ke pelanggan tujuan terpilih (+ Auto Un-Isolir jika eligible).`
          : `<b>Dampak Sinkronisasi:</b><br>1. Kwitansi <b>${esc(pObj.receipt_no)}</b> di-void &amp; uang masuk <b>${fmtRp(pObj.amount)}</b> otomatis ditarik dari <b>Buku Kas Global</b>.<br>2. Tagihan <b>${esc(inv.invoice_no)}</b> dibuka kembali (status &amp; total sebelum diskon dipulihkan), Surat Janji terkait dipulihkan, dan EXRadius/MikroTik di-<b>Auto-Isolir</b> ulang jika melewati jatuh tempo.`;
      }
    };

    paySel?.addEventListener('change', () => syncRbUi(true));
    modeSel?.addEventListener('change', () => syncRbUi(false));
    tgtSearch?.addEventListener('input', () => {
      const pObj = valPays.find(x => String(x.id) === String(paySel?.value || '')) || valPays[0];
      if (tgtSel) tgtSel.innerHTML = renderTargetOpts(pObj, tgtSearch.value);
    });
    if (!hasEligibleTargets && modeSel) {
      const optTf = modeSel.querySelector('option[value="transfer"]');
      if (optTf) optTf.textContent = '🔄 Rollback & Pindahkan (Cek Tagihan Terbuka Lainnya)';
    }
    syncRbUi(false);

    document.getElementById('invRollbackForm')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (subBtn) { subBtn.disabled = true; subBtn.textContent = 'Memproses Rollback...'; }
      try {
        const body = Object.fromEntries(new FormData(e.target).entries());
        body.payment_id = Number(body.payment_id);
        if (body.revise_mode === 'transfer') {
          body.target_invoice_id = Number(body.target_invoice_id || 0);
          if (!body.target_invoice_id) {
            throw new Error('Pilih tagihan / pelanggan tujuan yang benar terlebih dahulu.');
          }
        } else {
          delete body.target_invoice_id;
        }
        const r = await api('customer_settlement_revise', { method: 'POST', body });
        closeModal();
        closeDrawer();
        toast(r.message, 'success');
        navigate(state.route);
      } catch (err) {
        toast(err.message, 'error');
        if (subBtn) {
          subBtn.disabled = false;
          syncRbUi(false);
        }
      }
    });
  } catch (err) {
    toast(err.message || 'Gagal memuat data rollback tagihan.', 'error');
  }
}

function openPromiseLetterModal(invoiceId, invoiceNo, customerName, remainingAmount) {
  const todayIso = _fmtIsoDate(new Date());
  const defDate = _fmtIsoDate(new Date(Date.now() + 5 * 86400000));
  openModal(`Terbitkan Surat Janji Bayar (SPB) — ${invoiceNo}`, `
    <form id="promiseLetterForm">
      <input type="hidden" name="invoice_id" value="${invoiceId}">
      <div style="padding:12px 14px;border-radius:12px;background:var(--bg-elevated);margin-bottom:14px;display:flex;justify-content:space-between;align-items:center;">
        <div>
          <div class="text-muted" style="font-size:11px;">PELANGGAN</div>
          <div style="font-weight:700;">${esc(customerName)}</div>
        </div>
        <div class="text-right">
          <div class="text-muted" style="font-size:11px;">NILAI KOMITMEN</div>
          <div class="mono" style="font-weight:800;font-size:17px;color:var(--gold);">${fmtRp(remainingAmount)}</div>
        </div>
      </div>
      <div class="form-group">
        <label class="form-label">Tanggal Janji Pelunasan *</label>
        <input class="input" type="date" name="promised_date" min="${todayIso}" required value="${defDate}">
      </div>
      <div class="form-group">
        <label class="form-label">Alasan / Catatan Perjanjian</label>
        <textarea class="input" name="reason" placeholder="Contoh: Menunggu gaji bulanan cair, berkomitmen melunasi penuh sesuai tanggal janji."></textarea>
      </div>
      ${renderServiceActionToggle({
        uid: 'spbSvc',
        name: 'service_action',
        defaultAction: 'on',
        title: 'Status Internet Selama Janji Bayar',
        onDesc: 'Buka isolir & nyalakan internet s/d tanggal janji bayar',
        offDesc: 'Matikan / tetap isolir EXRadius & MikroTik hingga lunas',
      })}
      <div style="display:flex;justify-content:flex-end;gap:10px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-gold">🤝 Terbitkan Surat Janji &amp; Kirim WA</button>
      </div>
    </form>
  `, 540);

  document.getElementById('promiseLetterForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    body.auto_unisolir = body.service_action === 'on' ? 1 : 0;
    try {
      const res = await api('promise_create', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      _invTab = 'promise';
      navigate('invoices');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function openCreatePromisePicker() {
  const res = await api('invoices', { params: { tab: 'unpaid_all' } });
  const list = res.data.items || [];
  if (!list.length) return toast('Tidak ada tagihan belum lunas saat ini.', 'info');
  const todayIso = _fmtIsoDate(new Date());
  const defDate = _fmtIsoDate(new Date(Date.now() + 5 * 86400000));
  openModal('Pilih Tagihan untuk Surat Janji Bayar (SPB)', `
    <form id="pickPromiseForm">
      <div class="form-group">
        <label class="form-label">Tagihan Belum Lunas *</label>
        <select class="input" name="invoice_id" required>
          ${list.map(i => `<option value="${i.id}">${esc(i.invoice_no)} — ${esc(i.full_name)} (Sisa ${fmtRp(i.remaining_amount)})</option>`).join('')}
        </select>
      </div>
      <div class="form-group"><label class="form-label">Tanggal Janji Bayar *</label><input class="input" type="date" name="promised_date" min="${todayIso}" required value="${defDate}"></div>
      <div class="form-group"><label class="form-label">Alasan / Komitmen</label><textarea class="input" name="reason">Berkomitmen melunasi penuh sesuai tanggal janji.</textarea></div>
      ${renderServiceActionToggle({
        uid: 'pickSpbSvc',
        name: 'service_action',
        defaultAction: 'on',
        title: 'Status Internet Selama Janji Bayar',
        onDesc: 'Buka isolir & nyalakan internet s/d tanggal janji bayar',
        offDesc: 'Matikan / tetap isolir EXRadius & MikroTik hingga lunas',
      })}
      <div style="display:flex;justify-content:flex-end;gap:10px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-gold">🤝 Terbitkan Surat Janji</button>
      </div>
    </form>
  `, 540);
  document.getElementById('pickPromiseForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    body.auto_unisolir = body.service_action === 'on' ? 1 : 0;
    try {
      const r = await api('promise_create', { method: 'POST', body });
      closeModal();
      toast(r.message, 'success');
      navigate('invoices');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function cancelPromiseLetter(id) {
  if (!confirm('Batalkan Surat Janji Bayar ini? Pelanggan tidak lagi dilindungi dari Auto-Isolir.')) return;
  try {
    const res = await api('promise_cancel', { method: 'POST', body: { id } });
    toast(res.message, 'info');
    navigate('invoices');
  } catch (err) { toast(err.message, 'error'); }
}

async function openBillingStopModal(customerId, sourceContext = 'Billing, Tagihan & Auto-Isolir') {
  openModal('⛔ Memuat Pra-Tinjau Stop Permanen...', '<div style="padding:28px;text-align:center;color:var(--text-secondary);">Mengumpulkan status tagihan, deposit, ODP, RADIUS &amp; tiket terkait...</div>', 640);
  try {
    const pre = await api('billing_stop_preview', { params: { customer_id: customerId } });
    const d = pre.data || {};
    const c = d.customer || {};
    const openInvs = d.open_invoices || [];
    const totalUnpaid = Number(d.total_unpaid || 0);
    const creditBal = Number(d.credit_balance || 0);
    const pendCnt = Number(d.pending_payments_count || 0);
    const pendAmt = Number(d.pending_amount || 0);
    const promCnt = Number(d.active_promises_count || 0);
    const tktCnt = Number(d.open_tickets_count || 0);
    const tunCnt = Number(d.active_tunnels_count || 0);
    const cashAccs = d.cash_accounts || [];

    if (c.status === 'terminated') {
      openModal('⛔ Sudah Stop Permanen', `<div style="padding:14px;">Pelanggan <b>${esc(c.full_name)}</b> sudah berstatus <b>Stop Permanen</b> sejak ${esc(String(c.terminated_at || '-').slice(0, 16))}.</div><div class="modal-footer-bar"><button class="btn btn-primary" onclick="App.closeModal()">Tutup</button></div>`, 460);
      return;
    }

    openModal(`⛔ Stop Permanen &amp; Sinkronisasi — ${esc(c.full_name)}`, `
      <form id="billingStopForm">
        <input type="hidden" name="customer_id" value="${c.id}">
        <input type="hidden" name="source_context" value="${esc(sourceContext)}">

        <div style="padding:12px 14px;border-radius:12px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;">
          <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;flex-wrap:wrap;">
            <div>
              <div style="font-weight:800;font-size:14px;">${esc(c.full_name)} <span class="mono text-muted" style="font-size:11.5px;">${esc(c.customer_code)}</span></div>
              <div class="text-muted" style="font-size:11.5px;margin-top:2px;">${esc(c.package_name || '-')} • POP ${esc(c.pop_code || '-')} • Area ${esc(c.area || '-')}</div>
            </div>
            <div>${statusBadge(c.status)}</div>
          </div>
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:8px;margin-top:10px;font-size:11.5px;">
            <div style="padding:7px 9px;border-radius:8px;background:var(--bg-card);border:1px solid var(--border);">
              <div class="text-muted" style="font-size:10px;">TAGIHAN TERBUKA</div>
              <b class="mono" style="color:${totalUnpaid > 0 ? 'var(--rose)' : 'var(--emerald)'};">${fmtRp(totalUnpaid)}</b>
              <div class="text-muted" style="font-size:10px;">${openInvs.length} invoice${d.max_overdue_days > 0 ? ` • telat ${d.max_overdue_days}h` : ''}</div>
            </div>
            <div style="padding:7px 9px;border-radius:8px;background:var(--bg-card);border:1px solid var(--border);">
              <div class="text-muted" style="font-size:10px;">SALDO DEPOSIT</div>
              <b class="mono" style="color:${creditBal > 0 ? '#0284c7' : 'inherit'};">${fmtRp(creditBal)}</b>
              <div class="text-muted" style="font-size:10px;">Dompet pelanggan</div>
            </div>
            <div style="padding:7px 9px;border-radius:8px;background:var(--bg-card);border:1px solid var(--border);">
              <div class="text-muted" style="font-size:10px;">ASET JARINGAN</div>
              <b>${c.odp_code ? `${esc(c.odp_code)} #${c.odp_port || 0}` : 'Non-ODP'}</b>
              <div class="text-muted mono" style="font-size:10px;">${c.static_ip ? `IP ${esc(c.static_ip)}` : esc(c.pppoe_username || '-')}</div>
            </div>
            <div style="padding:7px 9px;border-radius:8px;background:var(--bg-card);border:1px solid var(--border);">
              <div class="text-muted" style="font-size:10px;">RELASI TERKAIT</div>
              <b>${promCnt} Janji • ${tktCnt} Tiket</b>
              <div class="text-muted" style="font-size:10px;">${pendCnt} antrean • ${tunCnt} tunnel ONT</div>
            </div>
          </div>
        </div>

        ${pendCnt > 0 ? `
          <div style="padding:9px 12px;border-radius:10px;background:rgba(245,158,11,0.12);border:1px solid rgba(245,158,11,0.4);font-size:12px;margin-bottom:10px;">
            <b>⏳ Perhatian Antrean Validasi:</b> Ada <b>${pendCnt}</b> setoran senilai <b class="mono">${fmtRp(pendAmt)}</b> menunggu validasi di menu Validasi Setoran. Bila memilih <i>Hapus Buku Piutang</i>, setoran pending otomatis dibatalkan.
          </div>
        ` : ''}

        ${creditBal > 0 ? `
          <div style="padding:10px 12px;border-radius:10px;background:rgba(6,182,212,0.09);border:1px solid rgba(6,182,212,0.35);margin-bottom:11px;">
            <div style="font-weight:700;font-size:12px;color:#0e7490;margin-bottom:6px;">💳 Penanganan Saldo Deposit (${fmtRp(creditBal)})</div>
            <select class="input" name="deposit_action" id="bsDepositAction">
              ${totalUnpaid > 0 ? '<option value="offset_unpaid">⚡ Otomatis Potong / Lunasi Tunggakan Dulu (Sisa di-Refund ke Kas)</option>' : ''}
              <option value="refund_to_cashbook">💸 Refund / Kembalikan Penuh via Buku Kas Global (Kas Keluar)</option>
              <option value="forfeit">📁 Hanguskan / Arsipkan Saldo Deposit</option>
            </select>
            <div id="bsCashAccWrap" style="margin-top:8px;">
              <label class="form-label" style="font-size:11px;">Akun Kas / Bank Asal Dana Refund (Buku Kas Global)</label>
              <select class="input" name="cash_account_id">
                ${cashAccs.map(a => `<option value="${a.id}" ${Number(a.is_default) === 1 ? 'selected' : ''}>🏦 ${esc(a.name)} (${esc((a.account_type || 'cash').toUpperCase())})</option>`).join('')}
              </select>
            </div>
            <label id="bsRefundExcessWrap" style="display:${totalUnpaid > 0 ? 'flex' : 'none'};align-items:center;gap:8px;font-size:11.5px;margin-top:7px;cursor:pointer;">
              <input type="checkbox" name="refund_excess_deposit" value="1" checked>
              <span>Jika deposit lebih besar dari tunggakan, kembalikan selisihnya via Buku Kas Global</span>
            </label>
          </div>
        ` : ''}

        ${totalUnpaid > 0 ? `
          <div class="form-group">
            <label class="form-label">Keputusan Sisa Tagihan Belum Lunas (${openInvs.length} Inv • ${fmtRp(totalUnpaid)}) *</label>
            <select class="input" name="unpaid_action" id="bsUnpaidAction">
              <option value="keep_collectible">🧾 Tetap Tagih Piutang (Invoice tetap terbuka di Penagihan, ditandai Arsip Stop Permanen)</option>
              <option value="write_off">📄 Hapus Buku Piutang / Bad Debt (Ubah ke Dihapus Buku &amp; bersihkan dari daftar Menunggak)</option>
            </select>
          </div>
        ` : '<input type="hidden" name="unpaid_action" value="keep_collectible">'}

        <div class="form-group">
          <label class="form-label">Alasan Stop Permanen *</label>
          <input class="input" id="bsStopReason" name="reason" required placeholder="Contoh: Tunggakan menahun (Bad Debt) / Pindah alamat">
          <div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:6px;">
            ${['Tunggakan gagal bayar (Bad Debt)', 'Pindah alamat / rumah', 'Tidak lagi membutuhkan layanan', 'Pindah ke provider lain'].map(r => `<button type="button" class="btn btn-ghost btn-sm" style="font-size:10.5px;padding:2px 8px;" onclick="document.getElementById('bsStopReason').value='${escJs(r)}'">${esc(r)}</button>`).join('')}
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Status Perangkat Modem / ONT ${c.ont_serial ? `(SN: ${esc(c.ont_serial)})` : ''}</label>
          <select class="input" name="device_return_status" id="bsDevStatus">
            <option value="customer_owned">Milik Pelanggan (Tidak Perlu Ditarik)</option>
            <option value="pending_pickup">⏳ Belum Ditarik — Buat Tiket Penarikan Teknisi</option>
            <option value="returned">✓ Sudah Dikembalikan ke Kantor POP (ONT Masuk Stok Siap Pakai)</option>
          </select>
        </div>

        <div id="bsPickupWrap" style="display:none;margin-bottom:10px;padding:8px 10px;border-radius:9px;background:rgba(56,189,248,0.08);border:1px solid rgba(56,189,248,0.25);">
          <label style="display:flex;align-items:center;gap:8px;font-size:12px;cursor:pointer;">
            <input type="checkbox" name="create_pickup_ticket" value="1" checked>
            <span>🛠 Otomatis buat <b>Tiket Penarikan Perangkat</b> untuk Tim Teknisi</span>
          </label>
        </div>

        <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);display:grid;gap:6px;margin-bottom:14px;font-size:12px;">
          <div style="font-weight:700;font-size:11.5px;color:var(--text-secondary);">SINKRONISASI OTOMATIS LINTAS MODUL:</div>
          <div>⚡ <b>Jaringan &amp; RADIUS:</b> Sesi PPPoE/Hotspot (+Bonus) di-Kick PoD, radacct ditutup, kredensial EXRadius dihapus, MikroTik dinonaktifkan permanen &amp; Portal dialihkan ke arsip berhenti.</div>
          ${c.odp_id ? `<label style="display:flex;align-items:center;gap:8px;cursor:pointer;"><input type="checkbox" name="release_odp" value="1" checked><span>🔌 Lepas Port ODP (<b>${esc(c.odp_code || 'ODP')} #${c.odp_port || 0}</b>) &amp; hitung ulang kapasitas port</span></label>` : ''}
          ${c.static_ip ? `<label style="display:flex;align-items:center;gap:8px;cursor:pointer;"><input type="checkbox" name="release_static_ip" value="1" checked><span>🌐 Lepas IP Static (<code class="mono">${esc(c.static_ip)}</code>)</span></label>` : ''}
          <label style="display:flex;align-items:center;gap:8px;cursor:pointer;"><input type="checkbox" name="close_open_tickets" value="1" checked><span>🎫 Tutup tiket gangguan terbuka (${tktCnt}) &amp; batalkan Surat Janji Bayar aktif (${promCnt})</span></label>
          <label style="display:flex;align-items:center;gap:8px;cursor:pointer;"><input type="checkbox" name="notify_wa" value="1" checked><span>💬 Kirim pesan WhatsApp konfirmasi Stop Permanen</span></label>
        </div>

        <div class="modal-footer-bar">
          <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
          <button type="submit" id="btnExecStopPerm" class="btn btn-danger">⛔ Eksekusi Stop Permanen &amp; Sinkron Semua</button>
        </div>
      </form>
    `, 650);

    const elDepSel = document.getElementById('bsDepositAction');
    const elCashWrap = document.getElementById('bsCashAccWrap');
    const elRefExc = document.getElementById('bsRefundExcessWrap');
    const syncDepUi = () => {
      if (!elDepSel) return;
      const v = elDepSel.value;
      if (elCashWrap) elCashWrap.style.display = (v === 'forfeit') ? 'none' : 'block';
      if (elRefExc) elRefExc.style.display = (v === 'offset_unpaid') ? 'flex' : 'none';
    };
    elDepSel?.addEventListener('change', syncDepUi);
    syncDepUi();

    const elDev = document.getElementById('bsDevStatus');
    const elPick = document.getElementById('bsPickupWrap');
    elDev?.addEventListener('change', () => {
      if (elPick) elPick.style.display = elDev.value === 'pending_pickup' ? 'block' : 'none';
    });

    document.getElementById('billingStopForm')?.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      if (!confirm(`KONFIRMASI AKHIR: Hentikan permanen layanan ${c.full_name} (${c.customer_code}) & sinkronkan ke semua modul sekarang?`)) return;
      const fd = new FormData(ev.target);
      const body = Object.fromEntries(fd.entries());
      body.release_odp = fd.has('release_odp') ? 1 : 0;
      body.release_static_ip = fd.has('release_static_ip') ? 1 : 0;
      body.create_pickup_ticket = fd.has('create_pickup_ticket') ? 1 : 0;
      body.close_open_tickets = fd.has('close_open_tickets') ? 1 : 0;
      body.refund_excess_deposit = fd.has('refund_excess_deposit') ? 1 : 0;
      body.notify_wa = fd.has('notify_wa') ? 1 : 0;
      const btn = document.getElementById('btnExecStopPerm');
      if (btn) { btn.disabled = true; btn.textContent = 'Memproses sinkronisasi...'; }
      try {
        const res = await api('billing_stop_execute', { method: 'POST', body });
        closeModal();
        closeDrawer();
        toast(res.message || 'Stop Permanen selesai & tersinkronisasi.', 'warning');
        if (typeof App.prefetchReferenceData === 'function') {
          App.prefetchReferenceData().catch(() => {});
        }
        navigate(state.route);
      } catch (err) {
        if (btn) { btn.disabled = false; btn.textContent = '⛔ Eksekusi Stop Permanen & Sinkron Semua'; }
        toast(err.message, 'error');
      }
    });
  } catch (err) {
    closeModal();
    toast(err.message, 'error');
  }
}

async function runAutoIsolir() {
  if (!confirm('Jalankan Auto-Isolir untuk semua pelanggan dengan tagihan melewati grace period?')) return;
  try {
    const res = await api('auto_isolir_run', { method: 'POST' });
    toast(res.message, res.data.isolated_count > 0 ? 'warning' : 'success');
    navigate(state.route);
  } catch (err) { toast(err.message, 'error'); }
}


// 16. SIKLUS PENAGIHAN CERDAS (7-STAGE SMART BILLING & DUNNING ENGINE)
// =========================================================================
let _cycleTab = 'rules';

async function billing_cycle(el, tab = null) {
  if (tab) _cycleTab = tab;
  const res = await api('cycle_overview');
  const d = res.data;
  const r = d.rules;
  const sum = d.summary;
  const cat = d.catalog || { billing_modes: [], payment_schemes: [], payment_methods: [], prorata_modes: [] };

  const tabBtn = (id, label) =>
    `<button class="btn ${_cycleTab === id ? 'btn-primary' : 'btn-ghost'} btn-sm" onclick="Views.switchCycleTab('${id}')">${label}</button>`;

  const stageColors = ['#00d4ff', '#10b981', '#3b82f6', '#f59e0b', '#fb923c', '#f43f5e', '#a855f7'];
  const stagesHtml = `
    <div style="display:grid;grid-template-columns:repeat(7,minmax(125px,1fr));gap:10px;overflow-x:auto;margin-bottom:20px;padding-bottom:4px;">
      ${d.stages.map((st, idx) => `
        <div class="card" style="padding:13px 14px;border-top:3px solid ${stageColors[idx]};">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
            <span class="mono" style="font-size:10.5px;font-weight:800;color:${stageColors[idx]};">TAHAP ${st.step}</span>
            <span style="font-size:20px;font-weight:800;color:${st.count > 0 ? stageColors[idx] : 'var(--text-muted)'};">${st.count}</span>
          </div>
          <div style="font-weight:700;font-size:12.5px;margin-bottom:3px;">${esc(st.label)}</div>
          <div class="text-muted" style="font-size:11px;line-height:1.35;">${esc(st.desc)}</div>
        </div>
      `).join('')}
    </div>
  `;

  let tabBody = '';

  if (_cycleTab === 'pipeline') {
    const actionRows = [...(d.queues.grace_and_isolir || []), ...(d.queues.shielded || []), ...(d.queues.reminders || [])];
    tabBody = `
      <div class="grid-kpi" style="margin-bottom:16px;">
        <div class="kpi-card"><div class="kpi-label">Siap Auto-Isolir</div><div class="kpi-value" style="color:var(--rose);margin-top:4px;">${sum.ready_isolir_count}</div><div class="kpi-meta">Lewat grace ${r.cycle_grace_days} hari</div></div>
        <div class="kpi-card"><div class="kpi-label">Dilindungi (VIP / Janji Bayar)</div><div class="kpi-value" style="color:var(--gold);margin-top:4px;">${sum.vip_exempt_count + sum.active_promise_count}</div><div class="kpi-meta">${sum.vip_exempt_count} VIP • ${sum.active_promise_count} Janji Bayar</div></div>
        <div class="kpi-card"><div class="kpi-label">Total Saldo Deposit</div><div class="kpi-value" style="color:var(--emerald);margin-top:4px;">${fmtRp(sum.total_deposit_wallet)}</div><div class="kpi-meta">Auto-Pay saat terbit tagihan</div></div>
        <div class="kpi-card"><div class="kpi-label">Tagihan Aktif Berjalan</div><div class="kpi-value" style="color:var(--accent);margin-top:4px;">${sum.open_invoices}</div><div class="kpi-meta">Periode ${esc(d.period)}</div></div>
      </div>

      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Pelanggan &amp; Siklus</th><th>Invoice / JT</th><th class="text-right">Total</th><th>Status Pelindung</th><th class="text-right">Kontrol Cerdas</th></tr></thead>
          <tbody>
            ${actionRows.length ? actionRows.map(inv => `
              <tr>
                <td>
                  <div style="font-weight:700;cursor:pointer;color:var(--accent);" onclick="Views.openCustomerDrawer(${inv.customer_id})">${esc(inv.full_name)}</div>
                  <div class="mono text-muted" style="font-size:11px;">${esc(inv.customer_code)} • ${esc(inv.pop_code || 'POP')} • Mode ${esc((inv.billing_cycle_type || 'fixed').toUpperCase())}</div>
                </td>
                <td class="mono" style="font-size:12px;">
                  <div><b>${esc(inv.invoice_no)}</b></div>
                  <div style="color:${inv.days_past_due > 0 ? 'var(--rose)' : 'var(--amber)'};">JT ${esc(inv.due_date)} ${inv.days_past_due > 0 ? '(+' + inv.days_past_due + 'h)' : ''}</div>
                </td>
                <td class="text-right mono" style="font-weight:700;">${fmtRp(inv.total_amount)}</td>
                <td>
                  ${inv.shield_reason
                    ? `<span class="badge badge-warning">🛡 ${esc(inv.shield_reason)}</span>`
                    : (inv.days_past_due >= r.cycle_grace_days ? '<span class="badge badge-danger">⚡ Siap Isolir</span>' : '<span class="badge badge-info">◷ Antrean Dunning</span>')
                  }
                </td>
                <td class="text-right" style="white-space:nowrap;">
                  <button class="btn btn-gold btn-sm" onclick="Views.openPromiseModal(${inv.customer_id}, '${escJs(inv.full_name)}', '${escJs(inv.promise_to_pay_until || '')}')">🤝 Janji Bayar</button>
                  <button class="btn btn-ghost btn-sm" onclick="Views.toggleVipExempt(${inv.customer_id}, ${Number(inv.auto_isolir_exempt) ? 'false' : 'true'})">${Number(inv.auto_isolir_exempt) ? '★ VIP' : '☆ VIP'}</button>
                  <a class="btn btn-primary btn-sm" href="pay.php?invoice_id=${inv.id}" target="_blank">💳 Link</a>
                </td>
              </tr>
            `).join('') : '<tr><td colspan="5" class="text-muted" style="text-align:center;padding:24px;">Tidak ada antrean penagihan kritis hari ini. Semua pelanggan sehat!</td></tr>'}
          </tbody>
        </table>
      </div>
    `;
  } else if (_cycleTab === 'wallet') {
    const pkgs = (state.cache.packages || []).filter(p => p.category !== 'hotspot');
    tabBody = `
      <div class="card" style="background:var(--bg-elevated);margin-bottom:20px;">
        <h4 style="margin:0 0 12px;">🧮 Kalkulator &amp; Perbandingan 8 Mode Pro-Rata Sekaligus</h4>
        <div class="form-grid" style="grid-template-columns:1.4fr 1fr 1.2fr;">
          <div class="form-group">
            <label class="form-label">Pilih Paket Internet</label>
            <select id="prPkg" class="input" onchange="Views.calcProrataLive()">
              ${pkgs.map(p => `<option value="${p.price}">${esc(p.name)} — ${fmtRp(p.price)}</option>`).join('')}
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Tanggal Aktivasi Pelanggan</label>
            <input id="prDate" class="input" type="date" value="${esc(d.today)}" onchange="Views.calcProrataLive()">
          </div>
          <div class="form-group">
            <label class="form-label">Mode Pro-Rata Utama</label>
            <select id="prMode" class="input" onchange="Views.calcProrataLive()">
              ${cat.prorata_modes.map(pm => `<option value="${esc(pm.code)}" ${r.cycle_prorata_mode === pm.code ? 'selected' : ''}>${esc(pm.label)}</option>`).join('')}
            </select>
          </div>
        </div>
        <div id="prResultBox" style="padding:14px 16px;border-radius:12px;border:1px solid var(--border-strong);background:var(--bg-card-solid);font-size:13px;">
          Menghitung perbandingan 8 mode Pro-Rata...
        </div>
      </div>

      <div class="card" style="background:var(--bg-elevated);margin-bottom:20px;">
        <h4 style="margin:0 0 10px;">💰 Top-Up Saldo Deposit Pelanggan (Auto-Deduct)</h4>
        <form id="depositTopupForm">
          <div class="form-grid" style="grid-template-columns:1.4fr 0.9fr 1fr 1fr auto;align-items:end;">
            <div class="form-group" style="margin-bottom:0;">
              <label class="form-label">Pelanggan *</label>
              <select class="input" name="customer_id" required>
                ${d.customers_wallet.map(c => `<option value="${c.id}">${esc(c.customer_code)} — ${esc(c.full_name)} (Saldo: ${fmtRp(c.credit_balance)})</option>`).join('')}
              </select>
            </div>
            <div class="form-group" style="margin-bottom:0;"><label class="form-label">Nominal Top-Up (Rp) *</label><input class="input mono" type="number" name="amount" required min="10000" value="500000"></div>
            <div class="form-group" style="margin-bottom:0;">
              <label class="form-label">Metode Pembayaran</label>
              <select class="input" name="payment_method">
                <option value="Transfer Bank">🏦 Transfer Bank</option>
                <option value="Kas Tunai">💵 Kas Tunai</option>
                <option value="QRIS">📱 QRIS / Gateway</option>
              </select>
            </div>
            <div class="form-group" style="margin-bottom:0;"><label class="form-label">Keterangan</label><input class="input" name="notes" placeholder="Transfer deposit"></div>
            <button class="btn btn-emerald" type="submit">+ Top-Up</button>
          </div>
        </form>
      </div>

      <div class="grid-2">
        <div>
          <h4 style="margin:0 0 10px;">Daftar Dompet, VIP &amp; Janji Bayar Pelanggan</h4>
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>Pelanggan</th><th>Saldo Deposit</th><th>Perlindungan</th><th>Aksi</th></tr></thead>
              <tbody>
                ${d.customers_wallet.slice(0, 15).map(c => `
                  <tr>
                    <td><div style="font-weight:600;">${esc(c.full_name)}</div><div class="mono text-muted" style="font-size:11px;">${esc(c.customer_code)} • JT tgl ${c.billing_day} (${esc(c.billing_cycle_type || 'fixed_date')})</div></td>
                    <td class="mono" style="font-weight:700;color:${Number(c.credit_balance) > 0 ? 'var(--emerald)' : 'var(--text-muted)'};">${fmtRp(c.credit_balance)}</td>
                    <td>
                      ${Number(c.auto_isolir_exempt) ? '<span class="badge badge-warning">★ VIP</span> ' : ''}
                      ${c.promise_to_pay_until ? `<span class="badge badge-info">🤝 ${esc(c.promise_to_pay_until)}</span>` : (!Number(c.auto_isolir_exempt) ? '<span class="text-muted">Normal</span>' : '')}
                    </td>
                    <td style="white-space:nowrap;">
                      <button class="btn btn-ghost btn-sm" onclick="Views.openPromiseModal(${c.id}, '${escJs(c.full_name)}', '${escJs(c.promise_to_pay_until || '')}')">🤝</button>
                      <button class="btn btn-ghost btn-sm" onclick="Views.toggleVipExempt(${c.id}, ${Number(c.auto_isolir_exempt) ? 'false' : 'true'})">${Number(c.auto_isolir_exempt) ? '★' : '☆'}</button>
                    </td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>
        <div>
          <h4 style="margin:0 0 10px;">Mutasi Saldo Deposit Terbaru</h4>
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>Pelanggan / Waktu</th><th>Tipe</th><th class="text-right">Nominal</th></tr></thead>
              <tbody>
                ${d.deposit_logs.map(l => `
                  <tr>
                    <td><div style="font-weight:600;">${esc(l.full_name)}</div><div class="text-muted mono" style="font-size:11px;">${esc(l.notes)} • ${esc(l.created_at)}</div></td>
                    <td><span class="badge ${l.tx_type === 'topup' ? 'badge-success' : 'badge-info'}">${esc(l.tx_type.toUpperCase())}</span></td>
                    <td class="text-right mono" style="font-weight:700;color:${Number(l.amount) >= 0 ? 'var(--emerald)' : 'var(--accent)'};">${Number(l.amount) >= 0 ? '+' : ''}${fmtRp(l.amount)}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    `;
  } else if (_cycleTab === 'rules') {
    const cycleModeVal = r.cycle_default_type === 'anniversary' ? 'anniversary' : 'fixed_date';
    const payModeVal = r.cycle_default_payment_mode === 'postpaid' ? 'postpaid' : 'prepaid';
    const prorataEnabled = !!r.cycle_prorata_enabled;
    const validCycleProKeys = Object.keys(PRORATA_MODE_LABELS).filter(k => k !== 'full_no_prorata');
    const prorataVal = validCycleProKeys.includes(r.cycle_prorata_mode) ? r.cycle_prorata_mode : 'daily_exact';
    const dueModeVal = r.cycle_due_mode === 'relative_days' ? 'relative_days' : 'fixed_day';
    const issueDayVal = Math.max(1, Math.min(28, Number(r.cycle_issue_day || 1)));
    const dueDayVal = Math.max(1, Math.min(31, Number(r.cycle_due_day || 12)));
    const dueDaysAfterVal = Math.max(1, Math.min(60, Number(r.cycle_due_days_after || 7)));
    const isolirTimeVal = r.cycle_isolir_time || '23:59';

    tabBody = `
      <!-- SECTION 1: SIKLUS PENAGIHAN DEFAULT -->
      <form id="cycleSection1Form" class="inv-cfg-card">
        <input type="hidden" id="cfgCycleType" name="cycle_default_type" value="${esc(cycleModeVal)}">
        <input type="hidden" id="cfgPayMode" name="cycle_default_payment_mode" value="${esc(payModeVal)}">
        <input type="hidden" id="cfgProrataMode" name="cycle_prorata_mode" value="${esc(prorataVal)}">

        <div class="inv-cfg-head">
          <div class="inv-cfg-icon" style="background:rgba(99,102,241,0.14);color:#818cf8;">🧾</div>
          <div>
            <h3 style="margin:0;font-size:16px;font-weight:800;">Siklus Penagihan Default</h3>
            <div class="text-secondary" style="font-size:12.5px;margin-top:2px;">Tentukan standar jenis siklus dan metode penagihan sistem. Nilai ini menjadi acuan default saat aktivasi pelanggan baru dan dapat disesuaikan per pelanggan.</div>
          </div>
        </div>

        <!-- 1. Mode Penentuan Tanggal Tagihan -->
        <div class="inv-cfg-block">
          <div style="font-weight:700;font-size:13px;margin-bottom:2px;">1. Mode Penentuan Tanggal Tagihan (Billing Cycle Mode):</div>
          <div class="text-muted" style="font-size:12px;margin-bottom:10px;">Pilih bagaimana sistem menentukan tanggal terbit invoice rutin bulanan untuk pelanggan.</div>
          <div class="inv-radio-grid-2" id="cfgCycleCards">
            <button type="button" class="inv-radio-card ${cycleModeVal === 'anniversary' ? 'active' : ''}" data-val="anniversary">
              <div style="min-width:0;">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
                  <b style="font-size:13px;">Sesuai Tanggal Aktivasi</b>
                  <span class="badge badge-success" style="font-size:10px;padding:2px 7px;">Disarankan</span>
                </div>
                <div class="text-secondary" style="font-size:11.5px;line-height:1.45;">Anniversary Billing — Tagihan terbit mengikuti tanggal aktivasi tiap pelanggan (misal aktif tgl 12 → ditagih tiap tgl 12). Tagihan merata tiap hari tanpa prorata.</div>
              </div>
              <span class="inv-radio-dot">✓</span>
            </button>
            <button type="button" class="inv-radio-card ${cycleModeVal === 'fixed_date' ? 'active' : ''}" data-val="fixed_date">
              <div style="min-width:0;">
                <div style="font-weight:700;font-size:13px;margin-bottom:4px;">Tanggal Serentak (Kalender)</div>
                <div class="text-secondary" style="font-size:11.5px;line-height:1.45;">Fixed Calendar — Semua tagihan diterbitkan serentak pada satu tanggal tertentu (misal tgl 1). Pelanggan baru di tengah bulan dapat dikenakan prorata.</div>
              </div>
              <span class="inv-radio-dot">✓</span>
            </button>
          </div>
        </div>

        <!-- 2. Metode Pembayaran Tagihan Default -->
        <div class="inv-cfg-block">
          <div style="font-weight:700;font-size:13px;margin-bottom:10px;">2. Metode Pembayaran Tagihan Default:</div>
          <div class="inv-radio-grid-2" id="cfgPayModeCards">
            <button type="button" class="inv-radio-card ${payModeVal === 'prepaid' ? 'active' : ''}" data-val="prepaid">
              <div>
                <div style="font-weight:700;font-size:13px;margin-bottom:2px;">Prabayar</div>
                <div class="text-secondary" style="font-size:11.5px;">Bayar dulu baru pakai (Prepaid)</div>
              </div>
              <span class="inv-radio-dot">✓</span>
            </button>
            <button type="button" class="inv-radio-card ${payModeVal === 'postpaid' ? 'active' : ''}" data-val="postpaid">
              <div>
                <div style="font-weight:700;font-size:13px;margin-bottom:2px;">Pasca Bayar</div>
                <div class="text-secondary" style="font-size:11.5px;">Pakai dulu baru bayar (Postpaid)</div>
              </div>
              <span class="inv-radio-dot">✓</span>
            </button>
          </div>
        </div>

        <!-- 3. Prorata Tagihan Pertama (Kalender Serentak — Prabayar & Pasca Bayar) -->
        <div class="inv-prorata-box" id="cfgProrataBox">
          <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:14px;margin-bottom:10px;">
            <div>
              <div style="font-weight:700;font-size:13px;color:var(--accent);display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <span>ⓘ Prorata Tagihan Pertama (Tanggal Serentak)</span>
                <span id="cfgProrataCompatBadge" class="badge ${cycleModeVal === 'anniversary' ? 'badge-muted' : 'badge-success'}" style="font-size:10px;padding:2px 7px;">
                  ${cycleModeVal === 'anniversary' ? 'Mode Anniversary: Umumnya Tanpa Prorata' : `✓ Siap Dipakai untuk ${payModeVal === 'postpaid' ? 'Pasca Bayar' : 'Prabayar'} + Serentak`}
                </span>
              </div>
              <div class="text-secondary" style="font-size:12px;margin-top:3px;">
                Aktifkan prorata otomatis untuk tagihan pertama pelanggan baru (<b>berlaku untuk Prabayar maupun Pasca Bayar</b> saat memilih <b>Tanggal Serentak</b>). Hanya berlaku 1 kali di bulan aktivasi, bulan berikutnya otomatis normal.
              </div>
            </div>
            <label class="inv-switch" title="Aktifkan / Nonaktifkan Prorata Otomatis">
              <input type="checkbox" id="cfgProrataToggle" name="cycle_prorata_enabled" value="1" ${prorataEnabled ? 'checked' : ''}>
              <span class="inv-switch-slider"></span>
            </label>
          </div>

          <div id="cfgProrataOptionsWrap" style="display:${prorataEnabled ? 'block' : 'none'};">
            <div style="font-weight:700;font-size:12px;margin-bottom:8px;">Pilih Rumusan Prorata:</div>
            <div class="inv-radio-list" id="cfgProrataCards">
              <button type="button" class="inv-radio-card ${prorataVal === 'daily_exact' ? 'active' : ''}" data-val="daily_exact">
                <div>
                  <div style="display:flex;align-items:center;gap:8px;margin-bottom:2px;">
                    <b style="font-size:13px;">Sangat Akurat (Bulan Berjalan)</b>
                    <span class="badge badge-success" style="font-size:10px;padding:2px 7px;">Disarankan</span>
                  </div>
                  <div class="text-secondary" style="font-size:11.5px;">Harga / Total Hari di Bulan Ini x Hari Pemakaian (Adil untuk pelanggan)</div>
                </div>
                <span class="inv-radio-dot">✓</span>
              </button>
              <button type="button" class="inv-radio-card ${prorataVal === 'daily_30' ? 'active' : ''}" data-val="daily_30">
                <div>
                  <div style="font-weight:700;font-size:13px;margin-bottom:2px;">Konstan 30 Hari</div>
                  <div class="text-secondary" style="font-size:11.5px;">Harga / 30 x Hari Pemakaian (Bulan apapun dianggap rata 30 hari)</div>
                </div>
                <span class="inv-radio-dot">✓</span>
              </button>
              <button type="button" class="inv-radio-card ${prorataVal === 'half_month' ? 'active' : ''}" data-val="half_month">
                <div>
                  <div style="font-weight:700;font-size:13px;margin-bottom:2px;">Paruh Bulan (Cut-Off Tengah)</div>
                  <div class="text-secondary" style="font-size:11.5px;">Aktivasi sebelum pertengahan siklus : Bayar Penuh, Lewat pertengahan : Diskon 50%</div>
                </div>
                <span class="inv-radio-dot">✓</span>
              </button>
              <button type="button" class="inv-radio-card ${prorataVal === 'weekly_tier' ? 'active' : ''}" data-val="weekly_tier">
                <div>
                  <div style="font-weight:700;font-size:13px;margin-bottom:2px;">Mingguan / 4 Tier (100% / 75% / 50% / 25%)</div>
                  <div class="text-secondary" style="font-size:11.5px;">Tgl 1–7: 100% • Tgl 8–15: 75% • Tgl 16–23: 50% • Tgl 24–31: 25%</div>
                </div>
                <span class="inv-radio-dot">✓</span>
              </button>
              <button type="button" class="inv-radio-card ${prorataVal === 'round_up_5000' ? 'active' : ''}" data-val="round_up_5000">
                <div>
                  <div style="font-weight:700;font-size:13px;margin-bottom:2px;">Harian Presisi + Pembulatan Rp 5.000</div>
                  <div class="text-secondary" style="font-size:11.5px;">Hasil prorata harian dibulatkan ke atas kelipatan Rp 5.000</div>
                </div>
                <span class="inv-radio-dot">✓</span>
              </button>
            </div>
          </div>
          <div id="cfgProrataOffNote" class="text-muted" style="display:${prorataEnabled ? 'none' : 'block'};font-size:12px;padding:8px 10px;border-radius:8px;background:var(--bg-elevated);">
            Prorata otomatis dinonaktifkan — pelanggan baru langsung ditagih 100% tarif normal pada bulan aktivasi.
          </div>
        </div>

        <button type="submit" id="btnSaveCycleSec1" class="btn btn-primary">✓ Simpan Siklus Penagihan</button>
      </form>

      <!-- SECTION 2: TIMELINE & PENJADWALAN -->
      <form id="cycleSection2Form" class="inv-cfg-card">
        <input type="hidden" id="cfgDueMode" name="cycle_due_mode" value="${esc(dueModeVal)}">

        <div class="inv-cfg-head">
          <div class="inv-cfg-icon" style="background:rgba(16,185,129,0.14);color:var(--emerald);">🗓</div>
          <div>
            <h3 style="margin:0;font-size:16px;font-weight:800;">Timeline &amp; Penjadwalan</h3>
            <div class="text-secondary" style="font-size:12.5px;margin-top:2px;">Atur tanggal terbit tagihan bulanan serentak, batas jatuh tempo pembayaran, dan waktu eksekusi isolir otomatis (WIB).</div>
          </div>
        </div>

        <!-- Tanggal Terbit Invoice Serentak -->
        <div class="inv-timeline-issue-box">
          <div style="min-width:240px;flex:1;">
            <div style="font-weight:700;font-size:13px;">Tanggal Terbit Invoice Serentak</div>
            <div class="text-secondary" style="font-size:12px;margin-top:2px;">Tanggal rutin setiap bulan saat sistem menerbitkan tagihan baru secara serentak untuk seluruh pelanggan aktif.</div>
          </div>
          <div class="inv-addon-group">
            <span class="inv-addon-unit" style="border-left:none;border-right:1px solid var(--border);">📅</span>
            <input id="cfgIssueDay" name="cycle_issue_day" type="number" min="1" max="28" value="${issueDayVal}" style="width:68px;" required>
            <span class="inv-addon-unit">Tiap bln</span>
          </div>
        </div>

        <!-- Mode Jatuh Tempo & Jadwal Isolir -->
        <div class="inv-timeline-due-box">
          <div style="display:flex;align-items:flex-start;gap:10px;margin-bottom:12px;">
            <div class="inv-cfg-icon" style="width:28px;height:28px;border-radius:8px;background:var(--rose-soft);color:var(--rose);font-size:13px;">⊘</div>
            <div>
              <div style="font-weight:700;font-size:13px;">Mode Jatuh Tempo &amp; Jadwal Isolir</div>
              <div class="text-secondary" style="font-size:12px;">Pilih cara menghitung batas pembayaran &amp; isolir otomatis (WIB). Pengaturan yang tidak dipilih disembunyikan agar tetap ringkas.</div>
            </div>
          </div>

          <div class="inv-radio-grid-2" id="cfgDueModeCards" style="margin-bottom:12px;">
            <button type="button" class="inv-radio-card danger ${dueModeVal === 'relative_days' ? 'active' : ''}" data-val="relative_days">
              <div>
                <div style="font-weight:700;font-size:13px;margin-bottom:2px;">H+Hari dari Terbit / Aktivasi</div>
                <div class="text-secondary" style="font-size:11.5px;">Batas bayar dihitung X hari setelah tanggal terbit atau aktivasi.</div>
              </div>
              <span class="inv-radio-dot">✓</span>
            </button>
            <button type="button" class="inv-radio-card danger ${dueModeVal === 'fixed_day' ? 'active' : ''}" data-val="fixed_day">
              <div>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:2px;">
                  <b style="font-size:13px;">Tanggal Tetap Setiap Bulan</b>
                  <span class="badge badge-info" style="font-size:10px;padding:2px 7px;">Khusus Kalender</span>
                </div>
                <div class="text-secondary" style="font-size:11.5px;">Semua tagihan jatuh tempo di satu tanggal kalender tetap tiap bulan.</div>
              </div>
              <span class="inv-radio-dot">✓</span>
            </button>
          </div>

          <!-- Panel A: Relative Days (shown only when relative_days active) -->
          <div id="cfgDueRelativePanel" class="inv-cfg-block" style="margin-bottom:0;display:${dueModeVal === 'relative_days' ? 'block' : 'none'};">
            <div style="font-weight:700;font-size:12.5px;margin-bottom:10px;">Batas Hari Jatuh Tempo, Grace Period &amp; Jam Isolir WIB</div>
            <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:8px;">
              <div class="inv-addon-group">
                <span class="inv-addon-unit" style="border-left:none;border-right:1px solid var(--border);">H+</span>
                <input id="cfgDueDaysAfter" name="cycle_due_days_after" type="number" min="1" max="60" value="${dueDaysAfterVal}" style="width:68px;">
                <span class="inv-addon-unit">Hari</span>
              </div>
              <span class="text-muted" style="font-size:11.5px;font-weight:800;">GRACE</span>
              <div class="inv-addon-group">
                <input id="cfgGraceRel" name="cycle_grace_days" type="number" min="0" max="30" value="${r.cycle_grace_days}" style="width:64px;">
                <span class="inv-addon-unit">Hari</span>
              </div>
              <span class="text-muted" style="font-size:11.5px;font-weight:800;">PUKUL</span>
              <input id="cfgIsolirTimeRel" class="input mono" type="time" value="${esc(isolirTimeVal)}" style="width:128px;">
              <span class="text-muted" style="font-size:12px;font-weight:700;">WIB</span>
            </div>
            <div id="cfgRelativePreview" class="text-secondary" style="font-size:11.5px;"></div>
          </div>

          <!-- Panel B: Fixed Calendar Day (shown only when fixed_day active) -->
          <div id="cfgDueFixedPanel" class="inv-cfg-block" style="margin-bottom:0;display:${dueModeVal === 'fixed_day' ? 'block' : 'none'};">
            <div style="font-weight:700;font-size:12.5px;margin-bottom:10px;">Tanggal Tetap Bulanan &amp; Jam Isolir WIB</div>
            <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:10px;">
              <div class="inv-addon-group">
                <input id="cfgDueDayFixed" name="cycle_due_day" type="number" min="1" max="31" value="${dueDayVal}" style="width:74px;">
                <span class="inv-addon-unit">Tanggal</span>
              </div>
              <span class="text-muted" style="font-size:11.5px;font-weight:800;">PUKUL</span>
              <input id="cfgIsolirTimeFixed" class="input mono" type="time" value="${esc(isolirTimeVal)}" style="width:132px;">
              <span class="text-muted" style="font-size:12px;font-weight:700;">WIB</span>
            </div>
            <div class="text-secondary" style="font-size:11.5px;line-height:1.5;">
              Jika tanggal jatuh tempo lebih kecil dari tanggal terbit, tagihan jatuh tempo pada bulan berikutnya. Tanggal 29–31 menyesuaikan panjang bulan. Janji bayar aktif tetap berlaku.
            </div>
            <div id="cfgFixedPreview" style="margin-top:8px;padding:8px 11px;border-radius:8px;background:var(--bg-elevated);font-size:12px;"></div>
          </div>
        </div>

        <button type="submit" id="btnSaveCycleSec2" class="btn btn-emerald">✓ Simpan Timeline &amp; Penjadwalan</button>
      </form>

      <!-- SECTION 3: PENGATURAN LANJUTAN (COLLAPSIBLE) -->
      <details class="card" style="padding:16px 20px;">
        <summary style="cursor:pointer;font-weight:800;font-size:14px;display:flex;align-items:center;justify-content:space-between;list-style:none;">
          <span>⚙ Pengaturan Lanjutan (Denda, Pembayaran Default, Otomasi 7-Tahap &amp; Cron)</span>
          <span class="badge badge-muted">Klik untuk Buka / Tutup ▾</span>
        </summary>
        <form id="cycleAdvancedForm" style="margin-top:16px;padding-top:16px;border-top:1px solid var(--border);">
          <div class="grid-2">
            <div>
              <div class="form-grid">
                <div class="form-group full">
                  <label class="form-label">Metode Pembayaran Tagihan Default</label>
                  <select class="input" name="cycle_default_payment_method">
                    ${cat.payment_methods.map(pm => `<option value="${esc(pm.code)}" ${r.cycle_default_payment_method === pm.code ? 'selected' : ''}>${esc(pm.label)}</option>`).join('')}
                  </select>
                </div>
                <div class="form-group"><label class="form-label">Jam Eksekusi Cron Harian</label><input class="input mono" type="time" name="cycle_cron_time" value="${esc(r.cycle_cron_time)}"></div>
                <div class="form-group"><label class="form-label">Pengingat WA Sebelum JT (Hari)</label><input class="input" type="number" min="1" max="14" name="cycle_reminder_h3" value="${r.cycle_reminder_h3}"></div>
                <div class="form-group"><label class="form-label">Grace Period (Hari)</label><input class="input" type="number" min="0" max="30" name="cycle_grace_days" value="${r.cycle_grace_days}"></div>
                <div class="form-group"><label class="form-label">Auto-Suspend Setelah (Hari)</label><input class="input" type="number" min="7" max="180" name="cycle_suspend_after_days" value="${r.cycle_suspend_after_days}"></div>
                <div class="form-group"><label class="form-label">Tipe Denda Keterlambatan</label>
                  <select class="input" name="cycle_late_fee_type">
                    <option value="flat" ${r.cycle_late_fee_type === 'flat' ? 'selected' : ''}>Nominal Tetap (Rp)</option>
                    <option value="percent" ${r.cycle_late_fee_type === 'percent' ? 'selected' : ''}>Persentase (%) dari Tagihan</option>
                  </select>
                </div>
                <div class="form-group"><label class="form-label">Nilai Denda (Rp atau %)</label><input class="input mono" type="number" min="0" name="cycle_late_fee_value" value="${r.cycle_late_fee_value}"></div>
              </div>
            </div>
            <div>
              <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px;">
                ${[
                  ['cycle_auto_deposit_enabled', 'Aktifkan Auto-Deduct Saldo Deposit (Auto-Pay)', r.cycle_auto_deposit_enabled],
                  ['cycle_auto_reminder_enabled', 'Aktifkan Pengingat WhatsApp H-3 & H-0 + Link QRIS', r.cycle_auto_reminder_enabled],
                  ['cycle_auto_isolir_enabled', 'Aktifkan Auto-Isolir EXRadius + CoA PoD (VIP/Janji Bayar Shield)', r.cycle_auto_isolir_enabled],
                  ['cycle_auto_suspend_enabled', 'Aktifkan Auto-Suspend setelah terisolir lama', r.cycle_auto_suspend_enabled],
                ].map(([key, lbl, val]) => `
                  <label style="display:flex;align-items:center;gap:10px;padding:8px 11px;border:1px solid var(--border);border-radius:10px;cursor:pointer;background:var(--bg-elevated);">
                    <input type="checkbox" name="${key}" value="1" ${val ? 'checked' : ''}>
                    <span style="font-size:12.5px;">${lbl}</span>
                  </label>
                `).join('')}
              </div>
              <div class="card" style="padding:12px 14px;background:var(--bg-elevated);">
                <div style="font-weight:700;font-size:12.5px;margin-bottom:6px;">⏱ Perintah Cron Otomatis</div>
                <div style="display:flex;gap:6px;margin-bottom:6px;"><input id="cronWin" class="input mono" style="font-size:11px;padding:6px 8px;" value="${esc(d.cron_commands.windows_schtasks)}" readonly><button type="button" class="btn btn-ghost btn-sm" onclick="Views.copyCode('cronWin')">Win</button></div>
                <div style="display:flex;gap:6px;"><input id="cronLin" class="input mono" style="font-size:11px;padding:6px 8px;" value="${esc(d.cron_commands.linux_cron)}" readonly><button type="button" class="btn btn-ghost btn-sm" onclick="Views.copyCode('cronLin')">Linux</button></div>
              </div>
            </div>
          </div>
          <div style="margin-top:14px;display:flex;gap:10px;flex-wrap:wrap;">
            <button type="submit" class="btn btn-primary">✓ Simpan Pengaturan Lanjutan</button>
            <button type="button" class="btn btn-gold" onclick="Views.switchCycleTab('wallet')">🧮 Bandingkan 8 Mode Pro-Rata →</button>
          </div>
        </form>
      </details>
    `;
  } else {
    tabBody = `
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Run Code &amp; Waktu</th><th>Mode</th><th>Terbit</th><th>Auto-Dep</th><th>WA</th><th>Denda</th><th>Isolir</th><th>Dilindungi</th><th>Log Ringkas</th></tr></thead>
          <tbody>
            ${d.runs.map(run => `
              <tr>
                <td><div class="mono" style="font-weight:700;color:var(--accent);">${esc(run.run_code)}</div><div class="text-muted mono" style="font-size:11px;">${esc(run.executed_at)} • ${esc(run.actor_name)}</div></td>
                <td>${Number(run.is_dry_run) ? '<span class="badge badge-info">DRY-RUN</span>' : `<span class="badge badge-success">${esc(run.trigger_mode.toUpperCase())}</span>`}</td>
                <td class="mono"><b>${run.invoices_generated}</b></td>
                <td class="mono" style="color:var(--emerald);"><b>${run.auto_paid_deposit}</b></td>
                <td class="mono">${run.reminders_sent}</td>
                <td class="mono">${run.late_fees_applied}</td>
                <td class="mono" style="color:var(--rose);"><b>${run.customers_isolated}</b></td>
                <td class="mono" style="color:var(--gold);"><b>${run.skipped_promise_vip}</b></td>
                <td style="font-size:11.5px;max-width:260px;">${(run.details || []).slice(0, 2).map(x => `<div>• <b>${esc(x.stage)}</b>: ${esc(x.msg)}</div>`).join('') || '-'}</td>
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
          <span class="badge badge-success">● SMART BILLING CYCLE ENGINE AKTIF</span>
          <span class="badge badge-info mono">Periode ${esc(d.period)} • Cron Harian ${esc(r.cycle_cron_time)} WIB</span>
        </div>
        <div style="font-size:14px;font-weight:700;">
          7 Tahap Otomasi Penuh: Terbit Pro-Rata → Auto-Deposit → WA H-3/H-0 → Denda → Auto-Isolir (VIP/Janji Bayar Shield) → Suspend → Un-Isolir Instan.
        </div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <button class="btn btn-ghost btn-sm" onclick="Views.executeSmartCycle(true)">🧪 Simulasi Dry-Run</button>
        <button class="btn btn-primary btn-sm" onclick="Views.executeSmartCycle(false)">⚡ Jalankan Siklus Sekarang</button>
      </div>
    </div>

    ${stagesHtml}

    <div class="card">
      <div class="toolbar" style="border-bottom:1px solid var(--border);padding-bottom:14px;">
        <div class="toolbar-group">
          ${tabBtn('rules', '⚙ Mode Siklus, Pembayaran & Pro-Rata')}
          ${tabBtn('wallet', '🧮 Perbandingan 8 Mode Pro-Rata & Deposit')}
          ${tabBtn('pipeline', 'Antrean & Pelindung Siklus')}
          ${tabBtn('runs', `Riwayat Eksekusi (${d.runs.length})`)}
        </div>
      </div>
      ${tabBody}
    </div>
  `;

  if (_cycleTab === 'wallet') {
    calcProrataLive();
    const depForm = document.getElementById('depositTopupForm');
    if (depForm) {
      depForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        try {
          const rTop = await api('cycle_deposit_topup', { method: 'POST', body: Object.fromEntries(new FormData(e.target).entries()) });
          toast(rTop.message, 'success');
          navigate('billing_cycle');
        } catch (err) { toast(err.message, 'error'); }
      });
    }
  }

  const sec1Form = document.getElementById('cycleSection1Form');
  const prToggle = document.getElementById('cfgProrataToggle');
  const readCycleDefaults = () => ({
    cycle_default_type: document.getElementById('cfgCycleType').value,
    cycle_default_payment_mode: document.getElementById('cfgPayMode').value,
    cycle_prorata_enabled: prToggle?.checked ? '1' : '0',
    cycle_prorata_mode: document.getElementById('cfgProrataMode').value,
  });
  const initialDefaults = sec1Form ? readCycleDefaults() : {};
  const saveCycleRules = (body) => {
    // Each save refreshes the settings page. Include changes made to the billing defaults before that refresh.
    const changedDefaults = sec1Form
      ? Object.fromEntries(Object.entries(readCycleDefaults()).filter(([key, value]) => initialDefaults[key] !== value))
      : {};
    return api('cycle_rules_save', { method: 'POST', body: { ...changedDefaults, ...body } });
  };
  if (sec1Form) {
    const bindRadioGroup = (containerId, hiddenId, onChange = null) => {
      const box = document.getElementById(containerId);
      const hid = document.getElementById(hiddenId);
      if (!box || !hid) return;
      box.querySelectorAll('.inv-radio-card[data-val]').forEach(btn => {
        btn.addEventListener('click', () => {
          box.querySelectorAll('.inv-radio-card').forEach(b => b.classList.remove('active'));
          btn.classList.add('active');
          hid.value = btn.getAttribute('data-val') || '';
          if (onChange) onChange(hid.value);
        });
      });
    };
    const syncCycleRuleBadges = () => {
      const cyc = document.getElementById('cfgCycleType')?.value || 'fixed_date';
      const pay = document.getElementById('cfgPayMode')?.value || 'prepaid';
      const bdg = document.getElementById('cfgProrataCompatBadge');
      if (bdg) {
        if (cyc === 'anniversary') {
          bdg.className = 'badge badge-muted';
          bdg.textContent = 'Mode Anniversary: Umumnya Tanpa Prorata';
        } else {
          bdg.className = 'badge badge-success';
          bdg.textContent = `✓ Siap Dipakai untuk ${pay === 'postpaid' ? 'Pasca Bayar' : 'Prabayar'} + Serentak`;
        }
      }
    };
    bindRadioGroup('cfgCycleCards', 'cfgCycleType', syncCycleRuleBadges);
    bindRadioGroup('cfgPayModeCards', 'cfgPayMode', syncCycleRuleBadges);
    bindRadioGroup('cfgProrataCards', 'cfgProrataMode');
    syncCycleRuleBadges();

    const syncProrataVis = () => {
      const on = !!(prToggle && prToggle.checked);
      const opts = document.getElementById('cfgProrataOptionsWrap');
      const note = document.getElementById('cfgProrataOffNote');
      if (opts) opts.style.display = on ? 'block' : 'none';
      if (note) note.style.display = on ? 'none' : 'block';
    };
    if (prToggle) prToggle.addEventListener('change', syncProrataVis);

    sec1Form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const btn = document.getElementById('btnSaveCycleSec1');
      if (btn) { btn.disabled = true; btn.textContent = '⏳ Menyimpan...'; }
      try {
        const rSave = await saveCycleRules(readCycleDefaults());
        toast(rSave.message, 'success');
        navigate('billing_cycle');
      } catch (err) {
        toast(err.message, 'error');
        if (btn) { btn.disabled = false; btn.textContent = '✓ Simpan Siklus Penagihan'; }
      }
    });
  }

  const sec2Form = document.getElementById('cycleSection2Form');
  if (sec2Form) {
    const dueHid = document.getElementById('cfgDueMode');
    const dueCards = document.getElementById('cfgDueModeCards');
    const relPanel = document.getElementById('cfgDueRelativePanel');
    const fixPanel = document.getElementById('cfgDueFixedPanel');
    const issueEl = document.getElementById('cfgIssueDay');
    const dueFixEl = document.getElementById('cfgDueDayFixed');
    const dueAfterEl = document.getElementById('cfgDueDaysAfter');
    const graceRelEl = document.getElementById('cfgGraceRel');
    const timeRelEl = document.getElementById('cfgIsolirTimeRel');
    const timeFixEl = document.getElementById('cfgIsolirTimeFixed');

    const updateTimelinePreviews = () => {
      const mode = dueHid ? dueHid.value : 'fixed_day';
      if (relPanel) relPanel.style.display = mode === 'relative_days' ? 'block' : 'none';
      if (fixPanel) fixPanel.style.display = mode === 'fixed_day' ? 'block' : 'none';

      const issueDay = Math.max(1, Math.min(28, Number(issueEl ? issueEl.value : 1)));
      const [ymY, ymM] = new Intl.DateTimeFormat('sv-SE', {
        timeZone: 'Asia/Jakarta', year: 'numeric', month: '2-digit',
      }).format(new Date()).split('-').map(Number);
      const fmtD = dt => `${String(dt.getDate()).padStart(2, '0')}/${String(dt.getMonth() + 1).padStart(2, '0')}/${dt.getFullYear()}`;

      const fixPrev = document.getElementById('cfgFixedPreview');
      if (fixPrev && dueFixEl) {
        const dDay = Math.max(1, Math.min(31, Number(dueFixEl.value || 12)));
        const rollNext = dDay < issueDay;
        const tM = rollNext ? (ymM === 12 ? 1 : ymM + 1) : ymM;
        const tY = rollNext && ymM === 12 ? ymY + 1 : ymY;
        const maxD = new Date(tY, tM, 0).getDate();
        const finalD = Math.min(maxD, dDay);
        const graceDays = Math.max(0, Math.min(30, Number(r.cycle_grace_days ?? 3)));
        const dueDate = new Date(tY, tM - 1, finalD);
        const isolirDate = new Date(tY, tM - 1, finalD + graceDays);
        const tmTxt = timeFixEl ? timeFixEl.value || '23:59' : '23:59';
        fixPrev.innerHTML = `📅 Simulasi: Terbit tgl <b>${issueDay}</b> → Jatuh tempo <b>${fmtD(dueDate)}</b> → Isolir mulai <b>${fmtD(isolirDate)}</b> pukul <b>${esc(tmTxt)} WIB</b> (masa tenggang ${graceDays} hari).`;
      }

      const relPrev = document.getElementById('cfgRelativePreview');
      if (relPrev && dueAfterEl) {
        const hDays = Math.max(1, Math.min(60, Number(dueAfterEl.value || 7)));
        const gDays = Math.max(0, Math.min(30, Number(graceRelEl ? graceRelEl.value : 3)));
        const exDue = new Date(ymY, ymM - 1, issueDay + hDays);
        const exIso = new Date(ymY, ymM - 1, issueDay + hDays + gDays);
        const tmTxt = timeRelEl ? timeRelEl.value || '23:59' : '23:59';
        relPrev.innerHTML = `📅 Simulasi: Terbit tgl <b>${issueDay}</b> → Jatuh tempo <b>${fmtD(exDue)}</b> (H+${hDays}) → Isolir mulai <b>${fmtD(exIso)}</b> pukul <b>${esc(tmTxt)} WIB</b> (masa tenggang ${gDays} hari).`;
      }
    };

    if (dueCards && dueHid) {
      dueCards.querySelectorAll('.inv-radio-card[data-val]').forEach(btn => {
        btn.addEventListener('click', () => {
          dueCards.querySelectorAll('.inv-radio-card').forEach(b => b.classList.remove('active'));
          btn.classList.add('active');
          dueHid.value = btn.getAttribute('data-val') || 'fixed_day';
          updateTimelinePreviews();
        });
      });
    }
    [issueEl, dueFixEl, dueAfterEl, graceRelEl, timeRelEl, timeFixEl].forEach(el => {
      if (el) el.addEventListener('input', updateTimelinePreviews);
    });
    if (timeRelEl && timeFixEl) {
      timeRelEl.addEventListener('input', () => { timeFixEl.value = timeRelEl.value; });
      timeFixEl.addEventListener('input', () => { timeRelEl.value = timeFixEl.value; });
    }
    updateTimelinePreviews();

    sec2Form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const mode = dueHid ? dueHid.value : 'fixed_day';
      const issueVal = Number(issueEl ? issueEl.value : 1);
      if (issueVal < 1 || issueVal > 28) {
        toast('Tanggal terbit invoice serentak harus antara 1 sampai 28.', 'error');
        return;
      }
      const btn = document.getElementById('btnSaveCycleSec2');
      if (btn) { btn.disabled = true; btn.textContent = '⏳ Menyimpan...'; }
      const body = {
        cycle_issue_day: String(issueVal),
        cycle_due_mode: mode,
        cycle_isolir_time: (mode === 'relative_days' ? (timeRelEl && timeRelEl.value) : (timeFixEl && timeFixEl.value)) || '23:59',
      };
      if (mode === 'relative_days') {
        body.cycle_due_days_after = String(Math.max(1, Math.min(60, Number(dueAfterEl ? dueAfterEl.value : 7))));
        body.cycle_grace_days = String(Math.max(0, Math.min(30, Number(graceRelEl ? graceRelEl.value : 3))));
      } else {
        body.cycle_due_day = String(Math.max(1, Math.min(31, Number(dueFixEl ? dueFixEl.value : 12))));
      }
      try {
        const rSave = await saveCycleRules(body);
        toast(rSave.message, 'success');
        navigate('billing_cycle');
      } catch (err) {
        toast(err.message, 'error');
        if (btn) { btn.disabled = false; btn.textContent = '✓ Simpan Timeline & Penjadwalan'; }
      }
    });
  }

  const advForm = document.getElementById('cycleAdvancedForm');
  if (advForm) {
    advForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      const body = Object.fromEntries(fd.entries());
      ['cycle_auto_deposit_enabled', 'cycle_auto_reminder_enabled', 'cycle_auto_isolir_enabled', 'cycle_auto_suspend_enabled']
        .forEach(k => { body[k] = fd.has(k) ? '1' : '0'; });
      try {
        const rSave = await saveCycleRules(body);
        toast(rSave.message, 'success');
        navigate('billing_cycle');
      } catch (err) { toast(err.message, 'error'); }
    });
  }
}

function switchCycleTab(tab) {
  _cycleTab = tab;
  navigate('billing_cycle');
}

async function executeSmartCycle(dryRun) {
  if (!dryRun && !confirm('Jalankan seluruh 7 tahap Siklus Penagihan Cerdas secara LIVE sekarang? (Terbit tagihan, Auto-Deposit, Reminder WA, Denda, & Auto-Isolir)')) return;
  try {
    const res = await api('cycle_run', { method: 'POST', body: { dry_run: dryRun } });
    const d = res.data;
    toast(res.message, dryRun ? 'info' : 'success');
    openModal(dryRun ? `Hasil Simulasi Dry-Run (${d.run_code})` : `Laporan Eksekusi Siklus Live (${d.run_code})`, `
      <div class="grid-3" style="margin-bottom:14px;">
        <div style="padding:10px;border-radius:10px;background:var(--bg-elevated);text-align:center;"><div class="text-muted" style="font-size:11px;">TERBIT</div><b style="font-size:18px;color:var(--accent);">${d.invoices_generated}</b></div>
        <div style="padding:10px;border-radius:10px;background:var(--bg-elevated);text-align:center;"><div class="text-muted" style="font-size:11px;">AUTO-DEPOSIT</div><b style="font-size:18px;color:var(--emerald);">${d.auto_paid_deposit}</b></div>
        <div style="padding:10px;border-radius:10px;background:var(--bg-elevated);text-align:center;"><div class="text-muted" style="font-size:11px;">WA / DENDA</div><b style="font-size:18px;">${d.reminders_sent} / ${d.late_fees_applied}</b></div>
        <div style="padding:10px;border-radius:10px;background:var(--bg-elevated);text-align:center;"><div class="text-muted" style="font-size:11px;">ISOLIR</div><b style="font-size:18px;color:var(--rose);">${d.customers_isolated}</b></div>
        <div style="padding:10px;border-radius:10px;background:var(--bg-elevated);text-align:center;"><div class="text-muted" style="font-size:11px;">DILINDUNGI</div><b style="font-size:18px;color:var(--gold);">${d.skipped_promise_vip}</b></div>
        <div style="padding:10px;border-radius:10px;background:var(--bg-elevated);text-align:center;"><div class="text-muted" style="font-size:11px;">SUSPEND</div><b style="font-size:18px;color:var(--purple);">${d.customers_suspended}</b></div>
      </div>
      <div style="max-height:260px;overflow-y:auto;border:1px solid var(--border);border-radius:12px;padding:10px;font-size:12px;">
        ${(d.details || []).length ? d.details.map(item => `<div style="padding:5px 0;border-bottom:1px solid var(--border);"><span class="badge badge-info" style="margin-right:6px;">${esc(item.stage)}</span>${esc(item.msg)}</div>`).join('') : '<div class="text-muted">Tidak ada aksi tertunda saat ini — semua siklus sudah terproses.</div>'}
      </div>
      <div style="text-align:right;margin-top:14px;"><button class="btn btn-primary" onclick="App.closeModal(); App.navigate('billing_cycle');">Tutup</button></div>
    `, 620);
  } catch (err) { toast(err.message, 'error'); }
}

async function calcProrataLive() {
  const pEl = document.getElementById('prPkg');
  const dEl = document.getElementById('prDate');
  const mEl = document.getElementById('prMode');
  const cEl = document.getElementById('prCutoff');
  const out = document.getElementById('prResultBox');
  if (!pEl || !dEl || !out) return;
  try {
    const mode = mEl ? mEl.value : 'daily_exact';
    const cutoff = cEl ? cEl.value : 25;
    const res = await api('cycle_prorata_calc', { params: { monthly_price: pEl.value, start_date: dEl.value, ppn_rate: 11, mode, cutoff_day: cutoff } });
    const sel = res.data.selected;
    const comp = res.data.comparison || [];
    out.innerHTML = `
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;padding-bottom:12px;margin-bottom:12px;border-bottom:1px solid var(--border);">
        <div>
          <span class="badge badge-success">MODE DIPILIH: ${esc(sel.mode.toUpperCase())}</span>
          <div style="font-size:13px;margin-top:4px;"><b>${esc(sel.formula_note)}</b> (${sel.ratio_pct}% dari tarif bulanan)</div>
        </div>
        <div class="text-right">
          <div class="text-muted" style="font-size:11px;">TOTAL TAGIHAN (+PPN 11% ${fmtRp(sel.tax_amount)})</div>
          <div class="mono" style="font-size:22px;font-weight:800;color:var(--emerald);">${fmtRp(sel.total_amount)}</div>
        </div>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Mode Pro-Rata (8 Pilihan)</th><th>Rumus / Aturan</th><th class="text-right">Subtotal</th><th class="text-right">PPN 11%</th><th class="text-right">Total Tagihan</th></tr></thead>
          <tbody>
            ${comp.map(row => `
              <tr style="${row.mode === sel.mode ? 'background:var(--accent-soft);' : ''}">
                <td><div style="font-weight:700;">${row.mode === sel.mode ? '✦ ' : ''}${esc(row.label)}</div><div class="text-muted" style="font-size:11px;">${esc(row.desc)}</div></td>
                <td class="mono" style="font-size:11.5px;">${esc(row.formula_note)}</td>
                <td class="text-right mono">${fmtRp(row.prorata_subtotal)}</td>
                <td class="text-right mono text-muted">${fmtRp(row.tax_amount)}</td>
                <td class="text-right mono" style="font-weight:800;color:${row.mode === sel.mode ? 'var(--accent)' : 'var(--emerald)'};">${fmtRp(row.total_amount)}</td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div>
    `;
  } catch (_) {}
}

function syncSimDateFromSlider(dayVal) {
  const dtEl = document.getElementById('simJoinDate');
  if (!dtEl) return;
  const base = (dtEl.value || new Date().toISOString().slice(0, 10)).slice(0, 7);
  const [y, m] = base.split('-').map(Number);
  const maxD = new Date(y, m, 0).getDate();
  const d = Math.min(maxD, Math.max(1, Number(dayVal)));
  dtEl.value = `${y}-${String(m).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
  updateInlineCycleSim();
}

function syncSimSliderFromDate() {
  const dtEl = document.getElementById('simJoinDate');
  const slEl = document.getElementById('simDaySlider');
  if (dtEl && slEl && dtEl.value) {
    slEl.value = Number(dtEl.value.split('-')[2] || 15);
  }
  updateInlineCycleSim();
}

function updateInlineCycleSim() {
  const out = document.getElementById('inlineSimOutput');
  if (!out) return;

  const cycleSel = document.getElementById('ruleCycleMode');
  const paySchemeSel = document.getElementById('rulePayScheme');
  const payMethodSel = document.getElementById('rulePayMethod');
  const prorataSel = document.getElementById('ruleProrataMode');
  const cutoffEl = document.getElementById('ruleCutoffDay');
  const issueEl = document.getElementById('ruleIssueDay');
  const dueEl = document.getElementById('ruleDueDay');
  const h3El = document.getElementById('ruleH3Days');
  const graceEl = document.getElementById('ruleGraceDays');

  // Update live helper descriptions in the 3 cards
  if (cycleSel) {
    const o = cycleSel.options[cycleSel.selectedIndex];
    const dEl = document.getElementById('descCycleMode');
    if (o && dEl) dEl.textContent = o.getAttribute('data-desc') || '';
  }
  if (payMethodSel) {
    const o = payMethodSel.options[payMethodSel.selectedIndex];
    const dEl = document.getElementById('descPayMethod');
    if (o && dEl) dEl.textContent = o.getAttribute('data-desc') || '';
  }
  if (prorataSel) {
    const o = prorataSel.options[prorataSel.selectedIndex];
    const dEl = document.getElementById('descProrataMode');
    if (o && dEl) dEl.textContent = o.getAttribute('data-desc') || '';
  }

  const pkgSel = document.getElementById('simPkg');
  const dtEl = document.getElementById('simJoinDate');
  const psbSel = document.getElementById('simPsbMode');
  const ppnSel = document.getElementById('simPpn');

  const pkgOpt = pkgSel && pkgSel.options[pkgSel.selectedIndex];
  const monthlyPrice = Number(pkgSel ? pkgSel.value : 345000);
  const pkgName = pkgOpt ? (pkgOpt.getAttribute('data-name') || 'Paket Internet') : 'Paket Internet';
  const pkgPsb = pkgOpt ? Number(pkgOpt.getAttribute('data-psb') || 0) : 250000;
  const psbChoice = psbSel ? psbSel.value : 'pkg';
  const psbFee = psbChoice === 'free' ? 0 : (psbChoice === 'pkg' ? pkgPsb : Number(psbChoice));

  const ppnRate = Number(ppnSel ? ppnSel.value : 11);
  const cycleMode = cycleSel ? cycleSel.value : 'fixed_date';
  const paySchemeLabel = paySchemeSel ? paySchemeSel.options[paySchemeSel.selectedIndex].text.split(' ')[0] : 'Prabayar';
  const payMethodLabel = payMethodSel ? payMethodSel.options[payMethodSel.selectedIndex].text : 'QRIS Instan';
  const prorataMode = prorataSel ? prorataSel.value : 'daily_exact';
  const prorataLabel = prorataSel ? prorataSel.options[prorataSel.selectedIndex].text : 'Harian Presisi';
  const cutoffDay = Number(cutoffEl ? cutoffEl.value : 25);
  const issueDay = Math.min(28, Math.max(1, Number(issueEl ? issueEl.value : 1)));
  const dueDay = Math.min(28, Math.max(1, Number(dueEl ? dueEl.value : 10)));
  const h3Days = Number(h3El ? h3El.value : 3);
  const graceDays = Number(graceEl ? graceEl.value : 3);

  const joinStr = (dtEl && dtEl.value) ? dtEl.value : new Date().toISOString().slice(0, 10);
  const [jy, jm, jd] = joinStr.split('-').map(Number);
  const daysInMonth = new Date(jy, jm, 0).getDate();
  const activeDays = Math.max(1, (daysInMonth - jd) + 1);

  const lblDay = document.getElementById('simDayLabel');
  if (lblDay) lblDay.textContent = `Tgl ${jd} (${activeDays}/${daysInMonth} hari aktif)`;

  // Compute Pro-Rata exactly mirroring SmartBillingCycleService
  let ratio = activeDays / daysInMonth;
  let sub1 = Math.round(monthlyPrice * ratio);
  let formulaTxt = `${activeDays} hari ÷ ${daysInMonth} hari aktual`;
  if (prorataMode === 'daily_30') {
    ratio = Math.min(1, activeDays / 30);
    sub1 = Math.round(monthlyPrice * ratio);
    formulaTxt = `${activeDays} hari ÷ 30 hari flat`;
  } else if (prorataMode === 'half_month') {
    ratio = jd <= 15 ? 1 : 0.5;
    sub1 = Math.round(monthlyPrice * ratio);
    formulaTxt = jd <= 15 ? 'Tgl 1–15 (Tier 100%)' : 'Tgl 16–31 (Tier 50%)';
  } else if (prorataMode === 'weekly_tier') {
    ratio = jd <= 7 ? 1 : (jd <= 15 ? 0.75 : (jd <= 23 ? 0.5 : 0.25));
    sub1 = Math.round(monthlyPrice * ratio);
    formulaTxt = `Tier Mingguan ${Math.round(ratio * 100)}%`;
  } else if (prorataMode === 'cutoff_free_next') {
    if (jd > cutoffDay) {
      ratio = 0; sub1 = 0;
      formulaTxt = `Lewat cut-off tgl ${cutoffDay} → GRATIS bulan ini!`;
    } else {
      formulaTxt = `Sebelum cut-off tgl ${cutoffDay} (${activeDays}/${daysInMonth}h)`;
    }
  } else if (prorataMode === 'cutoff_merge_next') {
    ratio = (activeDays / daysInMonth) + 1;
    sub1 = Math.round(monthlyPrice * ratio);
    formulaTxt = `Pro-Rata ${activeDays}/${daysInMonth}h + 1 Bulan Penuh Depan`;
  } else if (prorataMode === 'round_up_5000') {
    sub1 = Math.ceil((monthlyPrice * ratio) / 5000) * 5000;
    formulaTxt = `${activeDays}/${daysInMonth}h dibulatkan ke Rp 5.000`;
  } else if (prorataMode === 'round_up_10000') {
    sub1 = Math.ceil((monthlyPrice * ratio) / 10000) * 10000;
    formulaTxt = `${activeDays}/${daysInMonth}h dibulatkan ke Rp 10.000`;
  } else if (prorataMode === 'full_no_prorata') {
    ratio = 1; sub1 = monthlyPrice;
    formulaTxt = 'Tarif penuh 100% (tanpa pro-rata)';
  }

  const tax1 = Math.round((sub1 + psbFee) * (ppnRate / 100));
  const total1 = sub1 + psbFee + tax1;

  // Multiplier & next cycle dates
  const mult = cycleMode === 'bi_monthly' ? 2 : (cycleMode === 'quarterly' ? 3 : (cycleMode === 'annual' ? 12 : 1));
  const nextSub = monthlyPrice * mult;
  const nextTax = Math.round(nextSub * (ppnRate / 100));
  const nextTotal = nextSub + nextTax;

  const fmtDate = (dObj) => dObj.toISOString().slice(0, 10);
  const makeCycleDue = (monthOffset) => {
    if (cycleMode === 'rolling_30') {
      const dt = new Date(jy, jm - 1, jd);
      dt.setDate(dt.getDate() + (30 * monthOffset));
      return dt;
    }
    const ty = jy + Math.floor((jm - 1 + monthOffset) / 12);
    const tm = ((jm - 1 + monthOffset) % 12);
    const dim = new Date(ty, tm + 1, 0).getDate();
    const targetDay = cycleMode === 'end_of_month' ? dim : (cycleMode === 'anniversary' ? Math.min(dim, jd) : Math.min(dim, dueDay));
    return new Date(ty, tm, targetDay);
  };

  const due2 = makeCycleDue(mult);
  const rem2 = new Date(due2); rem2.setDate(rem2.getDate() - h3Days);
  const iso2 = new Date(due2); iso2.setDate(iso2.getDate() + graceDays);
  const due3 = makeCycleDue(mult * 2);

  const badge = document.getElementById('simBadgeSummary');
  if (badge) badge.textContent = `${paySchemeLabel.toUpperCase()} • ${prorataMode.toUpperCase()}`;

  out.innerHTML = `
    <div style="padding:15px 16px;border-radius:14px;background:var(--bg-card-solid);border:1px solid var(--border-strong);">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
        <b>📄 Rincian Tagihan Pertama (Aktivasi ${esc(joinStr)})</b>
        <span class="badge badge-success">${Math.round(ratio * 100)}%</span>
      </div>
      <div style="font-size:12.5px;display:flex;flex-direction:column;gap:5px;">
        <div style="display:flex;justify-content:space-between;"><span class="text-secondary">Paket (${esc(pkgName)})</span><span class="mono">${fmtRp(monthlyPrice)}/bln</span></div>
        <div style="display:flex;justify-content:space-between;"><span class="text-secondary">Formula: <b>${esc(formulaTxt)}</b></span><b class="mono" style="color:var(--accent);">${fmtRp(sub1)}</b></div>
        <div style="display:flex;justify-content:space-between;"><span class="text-secondary">Biaya Pasang Baru (PSB)</span>${psbFee === 0 ? '<span class="badge badge-success">🎉 GRATIS (Rp 0)</span>' : `<b class="mono">${fmtRp(psbFee)}</b>`}</div>
        <div style="display:flex;justify-content:space-between;"><span class="text-secondary">PPN (${ppnRate}%)</span><span class="mono">${fmtRp(tax1)}</span></div>
        <div style="display:flex;justify-content:space-between;align-items:center;padding-top:8px;margin-top:4px;border-top:1px solid var(--border);">
          <b>TOTAL BAYAR AWAL</b>
          <span class="mono" style="font-size:21px;font-weight:800;color:var(--emerald);">${fmtRp(total1)}</span>
        </div>
        <div class="text-muted" style="font-size:11.5px;margin-top:4px;">Metode Default: <b>${esc(paySchemeLabel)} — ${esc(payMethodLabel)}</b></div>
      </div>
    </div>

    <div style="padding:15px 16px;border-radius:14px;background:var(--bg-card-solid);border:1px solid var(--border-strong);">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
        <b>📅 Simulasi Timeline Siklus Otomatis</b>
        <span class="badge badge-info">${mult > 1 ? `Per ${mult} Bulan` : 'Bulanan'}</span>
      </div>
      <div style="display:flex;flex-direction:column;gap:8px;font-size:12px;">
        <div style="padding:8px 10px;border-radius:10px;background:var(--bg-elevated);border-left:3px solid var(--accent);">
          <div style="display:flex;justify-content:space-between;"><b>Siklus 1 • Aktivasi &amp; Pro-Rata</b><b class="mono" style="color:var(--emerald);">${fmtRp(total1)}</b></div>
          <div class="text-muted mono" style="font-size:11px;">Pasang: ${esc(joinStr)} • ${esc(prorataLabel)}</div>
        </div>
        <div style="padding:8px 10px;border-radius:10px;background:var(--bg-elevated);border-left:3px solid var(--gold);">
          <div style="display:flex;justify-content:space-between;"><b>Siklus 2 • Tagihan Reguler (${mult}x)</b><b class="mono">${fmtRp(nextTotal)}</b></div>
          <div class="text-muted mono" style="font-size:11px;">JT: <b>${fmtDate(due2)}</b> • WA H-${h3Days}: ${fmtDate(rem2)} • Isolir (+${graceDays}h): <span style="color:var(--rose);">${fmtDate(iso2)}</span></div>
        </div>
        <div style="padding:8px 10px;border-radius:10px;background:var(--bg-elevated);border-left:3px solid var(--emerald);">
          <div style="display:flex;justify-content:space-between;"><b>Siklus 3 • Tagihan Reguler (${mult}x)</b><b class="mono">${fmtRp(nextTotal)}</b></div>
          <div class="text-muted mono" style="font-size:11px;">Jatuh Tempo: <b>${fmtDate(due3)}</b> • Terbit rutin tgl ${issueDay}</div>
        </div>
      </div>
    </div>
  `;
}

function openPromiseModal(customerId, name, currentDate) {
  const defDate = currentDate || new Date(Date.now() + 4 * 86400000).toISOString().slice(0, 10);
  openModal(`Set Janji Bayar (Tunda Auto-Isolir) — ${name}`, `
    <form id="p2pForm">
      <input type="hidden" name="customer_id" value="${customerId}">
      <div class="form-group">
        <label class="form-label">Lindungi dari Auto-Isolir Sampai Tanggal</label>
        <input class="input" type="date" name="promise_to_pay_until" value="${esc(defDate)}">
      </div>
      ${renderServiceActionToggle({
        uid: 'cycP2pSvc',
        name: 'service_action',
        defaultAction: 'on',
        title: 'Status Internet Selama Janji Bayar',
        onDesc: 'Aktifkan / buka isolir & lindungi s/d tanggal janji',
        offDesc: 'Matikan / tetap isolir EXRadius & MikroTik hingga lunas',
      })}
      <div class="text-secondary" style="font-size:12px;margin-bottom:14px;">
        Pelanggan dengan <b>Internet Nyala</b> dilewati mesin Auto-Isolir s/d tanggal janji; pilihan <b>Internet Mati</b> memutus/mempertahankan isolir hingga lunas.
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;">
        <button type="button" class="btn btn-danger btn-sm" onclick="Views.clearPromise(${customerId})">Cabut Janji Bayar</button>
        <button type="submit" class="btn btn-gold">🤝 Simpan Janji Bayar</button>
      </div>
    </form>
  `, 520);
  document.getElementById('p2pForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('cycle_promise_set', { method: 'POST', body: Object.fromEntries(new FormData(e.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      navigate('billing_cycle');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function clearPromise(customerId) {
  try {
    const res = await api('cycle_promise_set', { method: 'POST', body: { customer_id: customerId, promise_to_pay_until: '' } });
    closeModal();
    toast(res.message, 'info');
    navigate('billing_cycle');
  } catch (err) { toast(err.message, 'error'); }
}

async function toggleVipExempt(customerId, exempt) {
  try {
    const res = await api('cycle_vip_toggle', { method: 'POST', body: { customer_id: customerId, exempt } });
    toast(res.message, 'success');
    navigate('billing_cycle');
  } catch (err) { toast(err.message, 'error'); }
}


function openInvoicesFiltered(opts = {}) {
  _invTab = opts.tab || 'all';
  _invFilters = {
    q: opts.q || '',
    period: opts.period || 'all',
    area: opts.area || 'all',
    date_field: _invTab === 'promise' ? 'promised_date' : 'due_date',
    date_from: opts.date_from || '',
    date_to: opts.date_to || '',
    date_preset: '',
  };
  navigate('invoices');
}

export const exportsMap = {
  invoices,
  openInvoicesFiltered,
  billing_cycle,
  openGenerateInvoicesModal,
  openPayModal,
  openInvoiceRollbackModal,
  openBillingStopModal,
  runAutoIsolir,
  switchInvoiceTab,
  broadcastOverdueWa,
  applyInvoiceDatePreset,
  applyInvoiceAreaChip,
  toggleAreaDropdown,
  filterAreaDropdownList,
  resetInvoiceFilters,
  openPromiseLetterModal,
  openCreatePromisePicker,
  cancelPromiseLetter,
  switchCycleTab,
  executeSmartCycle,
  calcProrataLive,
  updateInlineCycleSim,
  syncSimDateFromSlider,
  syncSimSliderFromDate,
  openPromiseModal,
  clearPromise,
  toggleVipExempt,
};
