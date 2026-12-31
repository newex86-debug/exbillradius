/**
 * VizBill — Penagihan Pelanggan (Menu Penagih / Kolektor Tagihan Internet)
 */
import { api, fmtRp, esc, escJs, toast, openModal, closeModal, isFinFilterOpen, renderFinFilterToggle, renderFinKpis, renderServiceActionToggle, renderSettlementDiscountBox, bindSettlementDiscountBox } from './shared.js?v=11.79';

let _cbScope = 'global';
let _cbTab = 'unpaid';
let _cbFilters = { period: 'current', area: 'all', pop_filter: 'all', due_from: '', due_to: '', q: '' };
let _cbPrintScope = 'tab';
let _cbRowsCache = [];

const CB_TAB_LABELS = {
  unpaid: 'Belum Lunas',
  partial: 'Bayar Sebagian',
  promise: 'Janji Bayar',
  overdue: 'Jatuh Tempo (Semua)',
  overdue_prev: 'Menunggak dari Bulan Lalu',
  overdue_current: 'Lewat Jatuh Tempo Bulan Ini',
  paid: 'Sudah Lunas',
};

const _cbPrintUrlOld = true;
let _csTab = 'pending';
let _csFilters = { q: '', collector: 'all', method: 'all', has_proof: 'all', date_from: '', date_to: '' };
let _csPage = 1;
let _csPageSize = 10;
let _csPrintScope = 'tab';
let _csOpenInvoicesCache = [];
let _csRowsCache = [];
let _csCashAccountsCache = [];
let _csLastSyncBanner = null;

function suggestCashAccountIdForMethod(method) {
  const accs = _csCashAccountsCache || [];
  if (!accs.length) return '';
  const m = String(method || '').toLowerCase();
  let target = 'cash';
  if (m.includes('qris') || m.includes('gateway') || m.includes('tripay') || m.includes('midtrans') || m.includes('xendit') || m.includes('duitku') || m.includes('va')) {
    target = 'gateway';
  } else if (m.includes('transfer') || m.includes('bank') || m.includes('bca') || m.includes('mandiri') || m.includes('bri') || m.includes('bni')) {
    target = 'bank';
  }
  const match = accs.find(a => a.account_type === target)
    || (target === 'gateway' ? accs.find(a => a.account_type === 'bank') : null)
    || accs.find(a => Number(a.is_default) === 1)
    || accs[0];
  return match ? String(match.id) : '';
}

function fmtTimeWib(iso) {
  const s = String(iso || '');
  if (s.length >= 16 && s[10] === ' ') return s.slice(11, 13) + '.' + s.slice(14, 16) + ' WIB';
  if (s.length >= 16 && s[10] === 'T') return s.slice(11, 13) + '.' + s.slice(14, 16) + ' WIB';
  return '-';
}

function buildSettlementPrintUrl(autoPrint = false) {
  const sp = new URLSearchParams({
    type: 'customer_settlements',
    tab: _csTab,
    print_scope: _csPrintScope,
    q: _csFilters.q || '',
    collector: _csFilters.collector || 'all',
    method: _csFilters.method || 'all',
    has_proof: _csFilters.has_proof || 'all',
    date_from: _csFilters.date_from || '',
    date_to: _csFilters.date_to || '',
  });
  if (window.App?.state?.selectedPopId) sp.set('pop_id', String(window.App.state.selectedPopId));
  if (autoPrint) sp.set('autoprint', '1');
  return 'print.php?' + sp.toString();
}

function fmtIdDate(iso, short = false) {
  if (!iso) return '-';
  const p = String(iso).slice(0, 10).split('-');
  if (p.length !== 3) return iso;
  const months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  const m = months[Math.max(0, Number(p[1]) - 1)] || p[1];
  return short ? `${Number(p[2])} ${m}` : `${Number(p[2])} ${m} ${p[0]}`;
}

function fmtYmLabel(ym) {
  if (!ym || !String(ym).includes('-')) return ym || '-';
  const [y, m] = String(ym).split('-');
  const months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  return `${months[Math.max(0, Number(m) - 1)] || m} ${y}`;
}

function buildPrintUrl(autoPrint = false) {
  const sp = new URLSearchParams({
    type: 'customer_billing',
    scope: _cbScope,
    tab: _cbTab,
    print_scope: _cbPrintScope,
    period: _cbFilters.period || 'current',
    area: _cbFilters.area || 'all',
    pop_filter: _cbFilters.pop_filter || 'all',
    due_from: _cbFilters.due_from || '',
    due_to: _cbFilters.due_to || '',
    q: _cbFilters.q || '',
  });
  if (autoPrint) sp.set('autoprint', '1');
  if (window.App?.state?.selectedPopId) sp.set('pop_id', window.App.state.selectedPopId);
  return `print.php?${sp.toString()}`;
}

async function customer_billing(el, forcedTab = null) {
  if (forcedTab) _cbTab = forcedTab;
  const res = await api('customer_billing', {
    params: {
      scope: _cbScope,
      tab: _cbTab,
      period: _cbFilters.period,
      area: _cbFilters.area,
      pop_filter: _cbFilters.pop_filter,
      due_from: _cbFilters.due_from,
      due_to: _cbFilters.due_to,
      q: _cbFilters.q,
    },
  });
  const d = res.data || {};
  const rows = d.items || [];
  const s = d.summary || {};
  const tc = d.tab_counts || {};
  const areas = d.areas || [];
  const pops = d.pops || [];
  const periods = d.periods || [];
  const curPeriod = d.current_period || new Date().toISOString().slice(0, 7);
  const todayIso = d.today || new Date().toISOString().slice(0, 10);
  _cbRowsCache = rows;

  const badgeCb = document.getElementById('badgeCustomerBilling');
  if (badgeCb) {
    const cnt = Number(s.cnt_unpaid_open || 0);
    badgeCb.textContent = cnt;
    badgeCb.style.display = cnt > 0 ? 'inline-flex' : 'none';
  }
  const badgeOv = document.getElementById('badgeOverdue');
  if (badgeOv) {
    const ov = Number(s.cnt_overdue || 0);
    badgeOv.textContent = ov;
    badgeOv.style.display = ov > 0 ? 'inline-flex' : 'none';
  }
  const badgeCs = document.getElementById('badgeCustomerSettlements');
  if (badgeCs) {
    const pq = Number(s.pending_settlement_count || 0);
    badgeCs.textContent = pq;
    badgeCs.style.display = pq > 0 ? 'inline-flex' : 'none';
  }

  const paidBadgeLbl = _cbFilters.period === 'all'
    ? 'Semua'
    : fmtYmLabel(_cbFilters.period === 'current' ? curPeriod : _cbFilters.period);

  const activeCbCount = [
    _cbFilters.period !== 'current',
    _cbFilters.area !== 'all',
    _cbFilters.pop_filter !== 'all',
    Boolean(_cbFilters.due_from),
    Boolean(_cbFilters.due_to),
    Boolean(_cbFilters.q),
  ].filter(Boolean).length;
  const hasFilter = activeCbCount > 0;
  const cbFilterOpen = isFinFilterOpen('cb');

  el.innerHTML = `
    <div class="fin-page">
      <!-- Unified Command & Collapsible Filter Bar -->
      <div class="fin-cmd-bar">
        <div class="fin-cmd-top">
          <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
            <div class="segmented-tabs">
              <button type="button" class="segmented-tab ${_cbScope === 'global' ? 'active' : ''}" onclick="Views.switchCustomerBillingScope('global')">🏢 Global Perusahaan</button>
              <button type="button" class="segmented-tab ${_cbScope === 'mine' ? 'active' : ''}" onclick="Views.switchCustomerBillingScope('mine')">👤 Setoran Saya (${esc(d.actor_name || 'Penagih')})</button>
            </div>
          </div>
          <div class="fin-cmd-actions">
            ${renderFinFilterToggle('cb', 'cbFilterPanel', 'cbFilterToggleBtn', 'cbQuickResetBtn', activeCbCount, 'Views.resetCustomerBillingFilters()')}
            <select id="cbPrintScopeSel" class="input" style="width:auto;min-width:190px;padding:6px 10px;font-size:12px;" onchange="Views.applyCustomerBillingFilters()">
              <option value="tab" ${_cbPrintScope === 'tab' ? 'selected' : ''}>📄 Cetak: Tab Aktif</option>
              <option value="all_open" ${_cbPrintScope === 'all_open' ? 'selected' : ''}>⚠ Cetak: Semua Belum Lunas</option>
            </select>
            <a class="btn btn-primary btn-sm" href="${esc(buildPrintUrl(false))}" target="_blank">🖨 Print</a>
            <a class="btn btn-danger btn-sm" href="${esc(buildPrintUrl(true))}" target="_blank">📄 PDF</a>
          </div>
        </div>

        <div id="cbFilterPanel" class="fin-filter-panel ${cbFilterOpen ? '' : 'is-hidden'}">
          <div class="fin-filter-grid">
            <div>
              <label class="fin-filter-lbl">Bulan / Periode</label>
              <select id="cbPeriodSel" class="input" onchange="Views.applyCustomerBillingFilters()">
                <option value="current" ${_cbFilters.period === 'current' ? 'selected' : ''}>Bulan Ini (Lunas ${esc(fmtYmLabel(curPeriod))})</option>
                <option value="all" ${_cbFilters.period === 'all' ? 'selected' : ''}>Semua Periode</option>
                ${periods.map(p => `<option value="${esc(p)}" ${_cbFilters.period === p ? 'selected' : ''}>Periode ${esc(fmtYmLabel(p))}</option>`).join('')}
              </select>
            </div>
            <div>
              <label class="fin-filter-lbl">Wilayah / Area</label>
              <select id="cbAreaSel" class="input" onchange="Views.applyCustomerBillingFilters()">
                <option value="all" ${_cbFilters.area === 'all' ? 'selected' : ''}>Semua Wilayah / Area</option>
                ${areas.map(a => `<option value="${esc(a)}" ${_cbFilters.area === a ? 'selected' : ''}>${esc(a)}</option>`).join('')}
              </select>
            </div>
            <div>
              <label class="fin-filter-lbl">Cabang / POP</label>
              ${window.App?.state?.selectedPopId ? `
                <select id="cbPopSel" class="input" disabled title="Mengikuti POP aktif dari Topbar">
                  ${pops.filter(p => String(p.id) === String(window.App.state.selectedPopId)).map(p => `<option value="${p.id}" selected>${esc(p.code)} — ${esc(p.city || p.name)}</option>`).join('') || `<option value="${esc(window.App.state.selectedPopId)}" selected>Cabang Terpilih</option>`}
                </select>
              ` : `
                <select id="cbPopSel" class="input" onchange="Views.applyCustomerBillingFilters()">
                  <option value="all" ${_cbFilters.pop_filter === 'all' ? 'selected' : ''}>Semua Cabang / POP</option>
                  ${pops.map(p => `<option value="${p.id}" ${String(_cbFilters.pop_filter) === String(p.id) ? 'selected' : ''}>${esc(p.code)} — ${esc(p.city || p.name)}</option>`).join('')}
                </select>
              `}
            </div>
            <div>
              <label class="fin-filter-lbl">Jatuh Tempo Dari</label>
              <input id="cbFromInp" type="date" class="input mono" value="${esc(_cbFilters.due_from)}" onchange="Views.applyCustomerBillingFilters()">
            </div>
            <div>
              <label class="fin-filter-lbl">Sampai Dengan</label>
              <input id="cbToInp" type="date" class="input mono" value="${esc(_cbFilters.due_to)}" onchange="Views.applyCustomerBillingFilters()">
            </div>
            <div>
              <label class="fin-filter-lbl">Pencarian Cepat</label>
              <input id="cbQueryInp" type="text" class="input" value="${esc(_cbFilters.q)}" placeholder="🔍 Nama, telp, alamat, invoice..." onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyCustomerBillingFilters();}">
            </div>
          </div>
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
            <div class="text-muted" style="font-size:11.5px;">
              ${hasFilter ? `Menampilkan hasil sesuai <b>${activeCbCount}</b> filter aktif • Cetak &amp; PDF otomatis mengikuti filter ini.` : 'Gunakan filter di atas untuk menyaring tagihan per bulan, area, cabang, atau rentang jatuh tempo.'}
            </div>
            <div class="fin-filter-actions">
              <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyCustomerBillingFilters()">Terapkan</button>
              ${hasFilter ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetCustomerBillingFilters()">↺ Reset</button>` : ''}
            </div>
          </div>
        </div>
      </div>

      <!-- Compact 6 Executive KPIs -->
      ${renderFinKpis([
        {
          key: 'unpaid', tone: 'fin-tone-amber',
          title: 'Total Belum Lunas', value: fmtRp(s.total_unpaid || 0),
          pill: 'Aktif', meta: `${Number(s.cnt_unpaid_open || 0)} tagihan belum lunas`,
          onclick: "Views.switchCustomerBillingTab('unpaid')",
        },
        {
          key: 'partial', tone: 'fin-tone-sky',
          title: 'Bayar Sebagian', value: fmtRp(s.total_partial || 0),
          pill: `${Number(s.cnt_partial || 0)} inv`, meta: `${Number(s.cnt_partial || 0)} tagihan cicilan`,
          onclick: "Views.switchCustomerBillingTab('partial')",
        },
        {
          key: 'promise', tone: 'fin-tone-violet',
          title: 'Janji Bayar', value: fmtRp(s.total_promise || 0),
          pill: `${Number(s.cnt_promise || 0)} plg`, meta: `${Number(s.cnt_promise || 0)} pelanggan janji bayar`,
          onclick: "Views.switchCustomerBillingTab('promise')",
        },
        {
          key: 'overdue', tone: 'fin-tone-rose',
          title: 'Total Telat (Bln Lalu + JT)', value: fmtRp(s.total_overdue || 0),
          pill: `${Number(s.cnt_overdue || 0)} inv`, meta: `Tunggak bln lalu: ${Number(s.cnt_overdue_prev || 0)} • Lewat JT bln ini: ${Number(s.cnt_overdue_current || 0)}`,
          valStyle: Number(s.cnt_overdue || 0) > 0 ? 'color:var(--rose);' : '',
          onclick: "Views.switchCustomerBillingTab('overdue')",
        },
        {
          key: 'paid', tone: 'fin-tone-emerald',
          title: 'Sudah Lunas', value: fmtRp(s.total_paid || 0),
          pill: paidBadgeLbl, meta: `${Number(s.cnt_paid || 0)} tagihan tervalidasi`,
          valStyle: 'color:var(--emerald);',
          onclick: "Views.switchCustomerBillingTab('paid')",
        },
        {
          key: 'today', tone: 'fin-tone-teal',
          title: `Hari Ini (${_cbScope === 'mine' ? 'Saya' : 'Global'})`, value: fmtRp(s.today_collected_amount || 0),
          pill: fmtIdDate(todayIso, true), meta: `${Number(s.today_collected_count || 0)} lunas • Validasi: ${Number(s.pending_settlement_count || 0)}`,
        },
      ], ['overdue_prev', 'overdue_current'].includes(_cbTab) ? 'overdue' : _cbTab, 6)}

      <!-- Invoice List Card -->
      <div class="card" style="padding:16px 18px;">
        <div class="card-header" style="margin-bottom:12px;align-items:center;flex-wrap:wrap;gap:10px;">
          <div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <h3 class="card-title" style="margin:0;">Daftar Tagihan Pelanggan</h3>
              <span class="badge badge-info mono">${d.total_items || rows.length} Invoice</span>
            </div>
            <div class="card-subtitle">Kategori aktif: <b>${esc(CB_TAB_LABELS[_cbTab] || 'Belum Lunas')}</b></div>
          </div>

          <div class="fin-tab-pills">
            ${[
              ['unpaid', 'Belum Lunas', tc.unpaid || 0],
              ['partial', 'Sebagian', tc.partial || 0],
              ['promise', 'Janji Bayar', tc.promise || 0],
              ['overdue_prev', 'Tunggak Bln Lalu', tc.overdue_prev || 0],
              ['overdue_current', 'Lewat JT Bln Ini', tc.overdue_current || 0],
              ['paid', 'Sudah Lunas', tc.paid || 0],
            ].map(([k, lbl, cnt]) => `
              <button type="button" class="fin-tab-pill ${_cbTab === k ? 'active' : ''}" onclick="Views.switchCustomerBillingTab('${k}')">
                <span>${lbl}</span><span class="fin-tab-cnt">${cnt}</span>
              </button>
            `).join('')}
          </div>
        </div>

        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>NO. TAGIHAN</th>
                <th>PELANGGAN / WILAYAH</th>
                <th>TOTAL / SISA</th>
                <th>JATUH TEMPO</th>
                <th class="text-right">AKSI</th>
              </tr>
            </thead>
            <tbody>
              ${rows.length ? rows.map(r => {
                const isPaid = r.status === 'paid' || Number(r.remaining_amount || 0) <= 0.01;
                const isOverdue = !isPaid && r.status === 'overdue';
                const isPartial = !isPaid && r.status === 'partial';
                const days = Number(r.days_diff || 0);

                let stBadge = '<span class="badge badge-danger">Belum Lunas</span>';
                if (isPaid) stBadge = '<span class="badge badge-success">✓ Lunas</span>';
                else if (isPartial) stBadge = '<span class="badge badge-info">Bayar Sebagian</span>';
                else if (isOverdue) stBadge = '<span class="badge badge-danger">Menunggak</span>';

                let dueChip = '';
                if (!isPaid) {
                  if (days < 0) dueChip = `<span class="badge badge-danger" style="font-size:10px;">Lewat ${Math.abs(days)} hari</span>`;
                  else if (days === 0) dueChip = '<span class="badge badge-warning" style="font-size:10px;">⏰ Jatuh Tempo Hari Ini</span>';
                  else dueChip = `<span class="badge badge-success" style="font-size:10px;">Sisa ${days} hari</span>`;
                }

                const waPhone = (r.phone || '').replace(/\D+/g, '').replace(/^0/, '62');
                const waMsg = `Halo ${r.full_name}, mengingatkan tagihan internet ${r.invoice_no} (${r.package_name || 'Internet'}) sebesar ${fmtRp(r.remaining_amount)} jatuh tempo ${fmtIdDate(r.due_date)}. Terima kasih.`;
                const pendAmt = Number(r.pending_amount || 0);
                const claimAmt = r.claimable_remaining !== undefined ? Number(r.claimable_remaining) : Math.max(0, Number(r.remaining_amount || 0) - pendAmt);

                return `
                  <tr>
                    <td>
                      <div class="mono" style="font-weight:800;font-size:13px;">${esc(r.invoice_no)}</div>
                      <div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:4px;">
                        ${stBadge}
                        ${isOverdue ? `<span class="badge ${r.overdue_bucket === 'prev' ? 'badge-danger' : 'badge-warning'}" style="font-size:9.5px;">${r.overdue_bucket === 'prev' ? '📅 Bln Lalu' : '⏱ JT Bln Ini'}</span>` : ''}
                        <span class="badge badge-muted mono" style="font-size:9.5px;">${esc(r.billing_period)}</span>
                      </div>
                    </td>
                    <td>
                      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                        <b style="font-size:13.5px;color:var(--text-primary);">${esc(r.full_name)}</b>
                        ${r.customer_status === 'terminated' ? '<span class="badge badge-danger" style="font-size:9.5px;padding:1px 5px;">⛔ Arsip Stop Permanen</span>' : ''}
                        ${r.area ? `<span class="badge badge-purple" style="font-size:9.5px;padding:1px 6px;">📍 ${esc(r.area)}</span>` : ''}
                      </div>
                      <div style="display:flex;align-items:center;gap:7px;flex-wrap:wrap;margin-top:3px;font-size:11.5px;color:var(--text-muted);">
                        <span class="mono">${esc(r.phone || '-')}</span>
                        ${waPhone ? `<button type="button" class="btn btn-ghost btn-sm" style="padding:1px 6px;font-size:10px;color:var(--emerald);" onclick="Views.quickSendWa(${r.customer_id}, '${escJs(r.full_name)}', '${escJs(r.phone)}', '${escJs(waMsg)}')">🟢 WA</button>` : ''}
                        ${r.package_name ? `<span>• ${esc(r.package_name)}</span>` : ''}
                      </div>
                      ${r.address ? `<div class="text-muted" style="font-size:11px;margin-top:2px;max-width:300px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="${esc(r.address)}">${esc(r.address)}</div>` : ''}
                    </td>
                    <td>
                      <div class="text-muted mono" style="font-size:12px;">Total: ${fmtRp(r.total_amount)}</div>
                      ${isPaid
                        ? `<div class="mono" style="font-weight:800;color:var(--emerald);margin-top:2px;">Lunas: ${fmtRp(r.total_amount)}</div>${r.last_received_by ? `<div class="text-muted" style="font-size:10.5px;">Oleh ${esc(r.last_received_by)}</div>` : ''}`
                        : `<div class="mono" style="font-weight:800;font-size:13.5px;color:var(--text-primary);margin-top:2px;">Sisa: ${fmtRp(r.remaining_amount)}</div>`}
                      ${isPartial ? `<div class="text-muted mono" style="font-size:10.5px;">Terbayar: ${fmtRp(r.paid_amount)} (${r.paid_pct}%)</div>` : ''}
                      ${!isPaid && pendAmt > 0 ? `<div style="margin-top:3px;"><span class="badge badge-warning" style="font-size:10px;">⏳ Menunggu Validasi: ${fmtRp(pendAmt)}</span></div>` : ''}
                    </td>
                    <td>
                      <div style="font-weight:700;font-size:13px;">${esc(fmtIdDate(r.due_date))}</div>
                      <div style="display:flex;gap:4px;flex-wrap:wrap;margin-top:4px;">
                        ${dueChip}
                        ${!isPaid && r.active_promise_date ? `<span class="badge badge-purple" style="font-size:10px;">📅 Janji: ${esc(fmtIdDate(r.active_promise_date, true))}</span>` : ''}
                      </div>
                    </td>
                    <td class="text-right" style="white-space:nowrap;">
                      <div style="display:inline-flex;gap:5px;flex-wrap:wrap;justify-content:flex-end;">
                        ${!isPaid && claimAmt > 0.01 ? `<button type="button" class="btn btn-primary btn-sm" onclick="Views.openCustCollectPayModal(${r.id})">💰 Terima Uang</button>` : ''}
                        ${!isPaid && claimAmt <= 0.01 && pendAmt > 0 ? `<button type="button" class="btn btn-ghost btn-sm" style="color:var(--amber);" onclick="App.navigate('customer_settlements')">⏳ Antrean Validasi</button>` : ''}
                        ${!isPaid ? `<button type="button" class="btn btn-ghost btn-sm" style="color:var(--amber);" onclick="Views.openCustPromiseModal(${r.id})">📅 Janji Bayar</button>` : ''}
                        <a class="btn btn-ghost btn-sm" href="print.php?type=thermal&invoice_id=${r.id}" target="_blank">🧾 Nota</a>
                        <a class="btn btn-danger btn-sm" href="print.php?type=invoice&invoice_id=${r.id}&autoprint=1" target="_blank">📄 PDF</a>
                      </div>
                    </td>
                  </tr>`;
              }).join('') : `<tr><td colspan="5" class="text-center text-muted" style="padding:36px;">Tidak ada data tagihan pada tab &amp; filter ini.</td></tr>`}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  `;
}

function switchCustomerBillingScope(scope) {
  _cbScope = scope === 'mine' ? 'mine' : 'global';
  const el = document.getElementById('viewContainer');
  if (el) customer_billing(el);
}

function switchCustomerBillingTab(tab) {
  _cbTab = tab;
  const el = document.getElementById('viewContainer');
  if (el) customer_billing(el);
}

function applyCustomerBillingFilters() {
  _cbFilters = {
    period: document.getElementById('cbPeriodSel')?.value || 'current',
    area: document.getElementById('cbAreaSel')?.value || 'all',
    pop_filter: document.getElementById('cbPopSel')?.value || 'all',
    due_from: document.getElementById('cbFromInp')?.value || '',
    due_to: document.getElementById('cbToInp')?.value || '',
    q: (document.getElementById('cbQueryInp')?.value || '').trim(),
  };
  _cbPrintScope = document.getElementById('cbPrintScopeSel')?.value || 'tab';
  const el = document.getElementById('viewContainer');
  if (el) customer_billing(el);
}

function resetCustomerBillingFilters() {
  _cbFilters = { period: 'current', area: 'all', pop_filter: 'all', due_from: '', due_to: '', q: '' };
  _cbPrintScope = 'tab';
  const el = document.getElementById('viewContainer');
  if (el) customer_billing(el);
}

function openCustCollectPayModal(invoiceId) {
  const r = _cbRowsCache.find(x => Number(x.id) === Number(invoiceId));
  if (!r) return;
  const rem = Number(r.remaining_amount || 0);
  const pend = Number(r.pending_amount || 0);
  const claimable = r.claimable_remaining !== undefined ? Number(r.claimable_remaining) : Math.max(0, rem - pend);
  if (claimable <= 0.01) {
    toast(`Tagihan ${r.invoice_no} sudah memiliki setoran ${fmtRp(pend)} menunggu validasi di menu Validasi Setoran.`, 'warning');
    return;
  }
  const actorName = window.App?.state?.user?.full_name || 'Penagih';
  openModal(`💰 Terima Pembayaran — ${esc(r.invoice_no)}`, `
    <div style="padding:11px 13px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:14px;">
      <div style="font-weight:800;font-size:14px;">${esc(r.full_name)}</div>
      <div style="font-size:12px;color:var(--text-muted);margin-top:2px;">Total: ${fmtRp(r.total_amount)} • Terbayar: ${fmtRp(r.paid_amount || 0)}${pend > 0 ? ` • Menunggu Validasi: <b style="color:var(--amber);">${fmtRp(pend)}</b>` : ''} • <b style="color:var(--text-primary);">Dapat Disetor: ${fmtRp(claimable)}</b></div>
    </div>
    <form id="cbPayForm">
      <input type="hidden" name="invoice_id" value="${r.id}">
      <input type="hidden" name="source_type" value="collector">
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Nominal Diterima (Rp) *</label>
          <input id="cbPayAmtInp" type="number" name="pay_amount" class="input mono" min="${claimable < 1000 ? 0 : 1000}" max="${Math.max(0, Math.round(claimable))}" step="1" value="${Math.max(0, Math.round(claimable))}" required>
          <div style="display:flex;gap:5px;margin-top:6px;">
            <button type="button" class="btn btn-ghost btn-sm" style="font-size:10.5px;padding:2px 8px;" onclick="const i=document.getElementById('cbPayAmtInp');i.value=Number(i.max||${Math.round(claimable)});i.dispatchEvent(new Event('input'))">Penuh</button>
            ${claimable >= 4000 ? `<button type="button" class="btn btn-ghost btn-sm" style="font-size:10.5px;padding:2px 8px;" onclick="const i=document.getElementById('cbPayAmtInp');const mx=Number(i.max||${Math.round(claimable)});i.value=Math.round(mx / 2);i.dispatchEvent(new Event('input'))">50% Sebagian</button>` : ''}
          </div>
        </div>
        ${renderSettlementDiscountBox({ uid: 'cbPayDisc', claimable })}
        <div class="form-group">
          <label class="form-label">Metode Pembayaran *</label>
          <select name="method" class="input">
            <option value="Tunai Kolektor">💵 Cash / Tunai Kolektor</option>
            <option value="Transfer Bank">🏦 Transfer Bank</option>
            <option value="QRIS">📱 QRIS</option>
            <option value="Virtual Account">💳 Virtual Account</option>
            <option value="Saldo Deposit">🪙 Potong Saldo Deposit</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Nama Penagih / Penerima</label>
          <input name="collector_name" class="input" value="${esc(actorName)}">
        </div>
        <div class="form-group">
          <label class="form-label">Alur Validasi Kas (Wajib)</label>
          <input type="hidden" name="validation_mode" value="pending">
          <div class="input" style="background:rgba(245,158,11,0.08);border-color:rgba(245,158,11,0.4);color:#b45309;font-size:12px;font-weight:700;display:flex;align-items:center;">
            ⏳ Masuk Antrean Validasi Setoran
          </div>
          <div class="text-muted" style="font-size:10.5px;margin-top:4px;">Status invoice otomatis update menjadi Lunas setelah divalidasi di menu Validasi Setoran.</div>
        </div>
        <div class="form-group">
          <label class="form-label">Kanal Penagihan</label>
          <input name="channel" class="input" value="Penagihan Lapangan">
        </div>
        <div class="form-group">
          <label class="form-label">Catatan (Opsional)</label>
          <input name="notes" class="input" placeholder="Misal: Diterima di rumah pelanggan">
        </div>
        <div id="cbPartialSvcWrap" class="form-group full" style="display:none;">
          ${renderServiceActionToggle({
            uid: 'cbPartSvc',
            name: 'service_action',
            shieldName: 'service_shield_until',
            showShield: true,
            defaultAction: 'on',
            defaultShieldDate: new Date(Date.now() + 3 * 86400000).toISOString().slice(0, 10),
            minDate: new Date().toISOString().slice(0, 10),
            title: 'Status Internet Setelah Setoran Sebagian Divalidasi',
            onDesc: 'Nyalakan / buka isolir & lindungi s/d tgl janji sisa',
            offDesc: 'Matikan / tetap terisolir hingga tagihan dilunasi penuh',
            disabled: true,
          })}
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">⏳ Terima Uang &amp; Kirim ke Pelunasan</button>
      </div>
    </form>
  `, 580);

  const cbAmtInp = document.getElementById('cbPayAmtInp');
  const syncCbPartialWrap = () => {
    const val = Number(cbAmtInp?.value || 0);
    const disc = Number(document.getElementById('cbPayDisc_disc_amt')?.value || 0);
    const isPart = (val + disc) > 0 && (val + disc) < (rem - 1);
    const wrap = document.getElementById('cbPartialSvcWrap');
    if (wrap) {
      wrap.style.display = isPart ? 'block' : 'none';
      wrap.querySelectorAll('input').forEach(inp => { inp.disabled = !isPart; });
    }
  };
  cbAmtInp?.addEventListener('input', syncCbPartialWrap);
  bindSettlementDiscountBox('cbPayDisc', claimable, {
    payInputId: 'cbPayAmtInp',
    onUpdate: syncCbPartialWrap,
  });
  syncCbPartialWrap();

  document.getElementById('cbPayForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const subBtn = e.target.querySelector('button[type="submit"]');
    const origTxt = subBtn?.textContent || '';
    if (subBtn) { subBtn.disabled = true; subBtn.textContent = 'Mengirim...'; }
    const body = Object.fromEntries(new FormData(e.target).entries());
    const amt = Number(body.pay_amount || 0);
    const disc = Number(body.discount_amount || 0);
    body.invoice_id = Number(body.invoice_id);
    body.discount_amount = disc;
    body.pay_mode = (amt + disc) < (rem - 1) ? 'partial' : 'full';
    body.validation_mode = 'pending';
    try {
      const res = await api('invoice_pay', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const vc = document.getElementById('viewContainer');
      if (vc) customer_billing(vc);
    } catch (err) {
      toast(err.message, 'error');
      if (subBtn) { subBtn.disabled = false; subBtn.textContent = origTxt; }
    }
  });
}

function openCustPromiseModal(invoiceId) {
  const r = _cbRowsCache.find(x => Number(x.id) === Number(invoiceId));
  if (!r) return;
  const defDate = r.active_promise_date || new Date(Date.now() + 3 * 86400000).toISOString().slice(0, 10);
  openModal(`📅 Surat Janji Bayar — ${esc(r.invoice_no)}`, `
    <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12.5px;">
      <b>${esc(r.full_name)}</b> • Sisa Tagihan: <b class="mono" style="color:var(--text-primary);">${fmtRp(r.remaining_amount)}</b>
    </div>
    <form id="cbPromForm">
      <input type="hidden" name="invoice_id" value="${r.id}">
      <div class="form-group">
        <label class="form-label">Tanggal Janji Bayar *</label>
        <input type="date" name="promised_date" class="input" value="${esc(defDate)}" required>
      </div>
      <div class="form-group">
        <label class="form-label">Alasan / Keterangan *</label>
        <input name="reason" class="input" required value="${esc(r.active_promise_reason || '')}" placeholder="Misal: Gajian tanggal 1 / menunggu transfer keluarga">
      </div>
      ${renderServiceActionToggle({
        uid: 'cbPromSvc',
        name: 'service_action',
        defaultAction: 'on',
        title: 'Status Internet Selama Janji Bayar',
        onDesc: 'Aktifkan / buka isolir & lindungi s/d tanggal janji bayar',
        offDesc: 'Matikan / tetap isolir FreeRADIUS & MikroTik hingga lunas',
      })}
      <div style="display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">✓ Simpan Janji Bayar</button>
      </div>
    </form>
  `, 520);

  document.getElementById('cbPromForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    body.invoice_id = Number(body.invoice_id);
    body.auto_unisolir = body.service_action === 'on' ? 1 : 0;
    try {
      const res = await api('promise_create', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const vc = document.getElementById('viewContainer');
      if (vc) customer_billing(vc);
    } catch (err) { toast(err.message, 'error'); }
  });
}

export async function customer_settlements(el, forcedTab = null) {
  if (forcedTab) _csTab = forcedTab;
  const res = await api('customer_settlements', {
    params: {
      tab: _csTab,
      q: _csFilters.q,
      collector: _csFilters.collector,
      method: _csFilters.method,
      has_proof: _csFilters.has_proof,
      date_from: _csFilters.date_from,
      date_to: _csFilters.date_to,
    },
  });
  const d = res.data || {};
  const allRows = d.items || [];
  const s = d.summary || {};
  const tc = d.tab_counts || {};
  const collectors = d.collectors || [];
  const methods = d.methods || [];
  _csOpenInvoicesCache = d.open_invoices || [];
  _csRowsCache = allRows;
  _csCashAccountsCache = d.cash_accounts || [];

  const badgeCs = document.getElementById('badgeCustomerSettlements');
  if (badgeCs) {
    const pc = Number(s.pending_count || 0);
    badgeCs.textContent = pc;
    badgeCs.style.display = pc > 0 ? 'inline-flex' : 'none';
  }

  const totalRows = allRows.length;
  const totalPages = Math.max(1, Math.ceil(totalRows / _csPageSize));
  if (_csPage > totalPages) _csPage = totalPages;
  if (_csPage < 1) _csPage = 1;
  const startIdx = (_csPage - 1) * _csPageSize;
  const rows = allRows.slice(startIdx, startIdx + _csPageSize);

  const activeCsCount = [
    Boolean(_csFilters.q),
    _csFilters.collector !== 'all',
    _csFilters.method !== 'all',
    _csFilters.has_proof !== 'all',
    Boolean(_csFilters.date_from),
    Boolean(_csFilters.date_to),
  ].filter(Boolean).length;
  const hasFilter = activeCsCount > 0;
  const csFilterOpen = isFinFilterOpen('cs');

  el.innerHTML = `
    <div class="fin-page">
      ${_csLastSyncBanner ? `
        <div style="padding:12px 16px;border-radius:14px;background:rgba(16,185,129,0.09);border:1px solid rgba(16,185,129,0.38);display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
          <div>
            <div style="font-weight:800;font-size:13px;color:#059669;">✅ Sinkronisasi Berhasil: ${esc(_csLastSyncBanner.title)}</div>
            <div class="text-secondary" style="font-size:12px;margin-top:2px;">${esc(_csLastSyncBanner.detail)}</div>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.openInvoicesFiltered({ tab: '${_csLastSyncBanner.invoiceTab || 'paid'}', q: '${escJs(_csLastSyncBanner.invoiceNo || '')}' })">🧾 Cek di Billing &amp; Tagihan ↗</button>
            <button type="button" class="btn btn-emerald btn-sm" onclick="Views.openCashbookFiltered({ period: 'all', source: 'customer_invoice', q: '${escJs(_csLastSyncBanner.receiptNo || '')}' })">🏦 Cek di Buku Kas Global ↗</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.dismissCsSyncBanner()" title="Tutup">✕</button>
          </div>
        </div>
      ` : ''}

      <!-- Unified Command & Collapsible Filter Bar -->
      <div class="fin-cmd-bar">
        <div class="fin-cmd-top">
          <div class="fin-tab-pills">
            <button type="button" class="fin-tab-pill ${_csTab === 'pending' ? 'active' : ''}" onclick="Views.switchCustomerSettlementTab('pending')">
              <span>Menunggu Validasi</span><span class="fin-tab-cnt">${tc.pending ?? 0}</span>
            </button>
            <button type="button" class="fin-tab-pill ${_csTab === 'validated' ? 'active' : ''}" onclick="Views.switchCustomerSettlementTab('validated')">
              <span>Sudah Tervalidasi</span><span class="fin-tab-cnt">${tc.validated ?? 0}</span>
            </button>
            ${(tc.cancelled || 0) > 0 || _csTab === 'cancelled' ? `
              <button type="button" class="fin-tab-pill ${_csTab === 'cancelled' ? 'active' : ''}" onclick="Views.switchCustomerSettlementTab('cancelled')">
                <span>Dibatalkan</span><span class="fin-tab-cnt">${tc.cancelled ?? 0}</span>
              </button>
            ` : ''}
          </div>
          <div class="fin-cmd-actions">
            ${renderFinFilterToggle('cs', 'csFilterPanel', 'csFilterToggleBtn', 'csQuickResetBtn', activeCsCount, 'Views.resetCustomerSettlementFilters()')}
            <select id="csPrintScopeSel" class="input" style="width:auto;min-width:155px;padding:6px 10px;font-size:12px;" onchange="Views.changeCustomerSettlementPrintScope(this.value)">
              <option value="tab" ${_csPrintScope === 'tab' ? 'selected' : ''}>Cetak: Tab Aktif</option>
              <option value="all_pending" ${_csPrintScope === 'all_pending' ? 'selected' : ''}>Cetak: Semua Pending</option>
            </select>
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.openCustomerSettlementPrint(false)">🖨 Print</button>
            <button type="button" class="btn btn-danger btn-sm" onclick="Views.openCustomerSettlementPrint(true)">📄 PDF</button>
            <button type="button" class="btn btn-emerald btn-sm" onclick="Views.openSubmitCustSettlementModal()">+ Input Setoran</button>
          </div>
        </div>

        <div id="csFilterPanel" class="fin-filter-panel ${csFilterOpen ? '' : 'is-hidden'}">
          <div class="fin-filter-grid">
            <div>
              <label class="fin-filter-lbl">Pencarian Data</label>
              <input id="csQueryInp" type="text" class="input" value="${esc(_csFilters.q)}" placeholder="🔍 Nama, ID, HP, invoice, rekening..." onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyCustomerSettlementFilters();}">
            </div>
            <div>
              <label class="fin-filter-lbl">Petugas / Sumber</label>
              <select id="csCollectorSel" class="input" onchange="Views.applyCustomerSettlementFilters()">
                <option value="all" ${_csFilters.collector === 'all' ? 'selected' : ''}>Semua Petugas &amp; Sumber</option>
                <option value="__client_area__" ${_csFilters.collector === '__client_area__' ? 'selected' : ''}>📤 Client Area (Upload Bukti)</option>
                <option value="__gateway__" ${_csFilters.collector === '__gateway__' ? 'selected' : ''}>⚡ Payment Gateway</option>
                ${collectors.filter(c => c !== 'Client Area').map(c => `<option value="${esc(c)}" ${_csFilters.collector === c ? 'selected' : ''}>${esc(c)}</option>`).join('')}
              </select>
            </div>
            <div>
              <label class="fin-filter-lbl">Metode Bayar</label>
              <select id="csMethodSel" class="input" onchange="Views.applyCustomerSettlementFilters()">
                <option value="all" ${_csFilters.method === 'all' ? 'selected' : ''}>Semua Metode</option>
                ${methods.map(m => `<option value="${esc(m)}" ${_csFilters.method === m ? 'selected' : ''}>${esc(m)}</option>`).join('')}
              </select>
            </div>
            <div>
              <label class="fin-filter-lbl">Lampiran Bukti</label>
              <select id="csProofSel" class="input" onchange="Views.applyCustomerSettlementFilters()">
                <option value="all" ${_csFilters.has_proof === 'all' ? 'selected' : ''}>Semua Setoran</option>
                <option value="with_proof" ${_csFilters.has_proof === 'with_proof' ? 'selected' : ''}>📷 Ada Bukti Transfer</option>
                <option value="without_proof" ${_csFilters.has_proof === 'without_proof' ? 'selected' : ''}>Tanpa Bukti</option>
              </select>
            </div>
            <div>
              <label class="fin-filter-lbl">Tanggal Terima Dari</label>
              <input id="csFromInp" type="date" class="input mono" value="${esc(_csFilters.date_from)}" onchange="Views.applyCustomerSettlementFilters()">
            </div>
            <div>
              <label class="fin-filter-lbl">Sampai Dengan</label>
              <input id="csToInp" type="date" class="input mono" value="${esc(_csFilters.date_to)}" onchange="Views.applyCustomerSettlementFilters()">
            </div>
          </div>
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
            <div class="text-muted" style="font-size:11.5px;">
              ${hasFilter ? `Menampilkan hasil sesuai <b>${activeCsCount}</b> filter aktif.` : 'Filter setoran berdasarkan nama, kolektor, metode pembayaran, atau tanggal terima.'}
            </div>
            <div class="fin-filter-actions">
              <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyCustomerSettlementFilters()">Terapkan</button>
              ${hasFilter ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetCustomerSettlementFilters()">↺ Reset</button>` : ''}
            </div>
          </div>
        </div>
      </div>

      <!-- Compact 4 Executive KPIs -->
      ${renderFinKpis([
        {
          key: 'pending', tone: 'fin-tone-amber',
          title: 'Menunggu Validasi', value: fmtRp(s.pending_amount || 0),
          pill: `${Number(s.pending_count || 0)} antrean`,
          meta: `Kolektor: ${Number(s.pending_collector_count || 0)} • Client Area: ${Number(s.pending_client_count || 0)}`,
          onclick: "Views.switchCustomerSettlementTab('pending')",
        },
        {
          key: 'today', tone: 'fin-tone-sky',
          title: 'Tervalidasi Hari Ini', value: fmtRp(s.validated_today_amount || 0),
          pill: 'Hari Ini', meta: `${Number(s.validated_today_count || 0)} setoran masuk kas`,
        },
        {
          key: 'month', tone: 'fin-tone-violet',
          title: 'Tervalidasi Bulan Ini', value: fmtRp(s.validated_month_amount || 0),
          pill: 'Bulan Ini', meta: `${Number(s.validated_month_count || 0)} setoran masuk kas`,
        },
        {
          key: 'validated', tone: 'fin-tone-emerald',
          title: 'Total Tervalidasi', value: fmtRp(s.validated_total_amount || 0),
          pill: `${Number(s.validated_total_count || 0)} kas`,
          valStyle: 'color:var(--emerald);',
          meta: 'Seluruh setoran terkonfirmasi kas global',
          onclick: "Views.switchCustomerSettlementTab('validated')",
        },
      ], _csTab, 4)}

      <!-- MAIN TABLE CARD -->
      <div class="card" style="padding:16px 18px;">
        <div class="card-header" style="margin-bottom:12px;align-items:center;flex-wrap:wrap;gap:10px;">
          <div>
            <h3 class="card-title" style="margin:0;">Validasi Setoran &amp; Bukti Transfer Pelanggan</h3>
            <div class="card-subtitle">Setoran penagih lapangan &amp; unggahan bukti transfer mandiri pelanggan diverifikasi di sini.</div>
          </div>
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <button id="csBatchValidateBtn" type="button" class="btn btn-emerald btn-sm" style="display:none;" onclick="Views.validateBatchCustSettlements()">✓ Validasi Terpilih (<span id="csBatchCnt">0</span>)</button>
            <select id="csPageSizeSel" class="input" style="width:auto;min-width:95px;padding:6px 9px;font-size:12px;" onchange="Views.changeCustomerSettlementPageSize(this.value)">
              <option value="10" ${_csPageSize === 10 ? 'selected' : ''}>10 / hal</option>
              <option value="25" ${_csPageSize === 25 ? 'selected' : ''}>25 / hal</option>
              <option value="50" ${_csPageSize === 50 ? 'selected' : ''}>50 / hal</option>
            </select>
          </div>
        </div>

        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                ${_csTab === 'pending' && rows.length ? '<th style="width:32px;"><input type="checkbox" id="csChkAll" onchange="Views.toggleSelectAllCustSettlements(this.checked)"></th>' : ''}
                <th>TANGGAL TERIMA</th>
                <th>PELANGGAN / INVOICE</th>
                <th>PENAGIH &amp; METODE</th>
                <th>RINCIAN PEMBAYARAN</th>
                <th class="text-right">AKSI</th>
              </tr>
            </thead>
            <tbody>
              ${rows.length ? rows.map(r => {
                const isPend = r.validation_status === 'pending';
                const isCanc = r.validation_status === 'cancelled';
                const isClient = r.source_type === 'client_area';
                const isGateway = r.source_type === 'gateway';
                const srcName = isClient ? 'Client Area (Upload)' : (r.received_by || 'Admin');
                const initials = srcName.trim().charAt(0).toUpperCase();
                const waPhone = (r.phone || '').replace(/\D+/g, '').replace(/^0/, '62');
                const waMsg = `Halo ${r.full_name}, pembayaran ${r.receipt_no} untuk ${r.invoice_no} sebesar ${fmtRp(r.amount)} ${isPend ? 'sedang dalam proses verifikasi admin' : 'telah divalidasi masuk kas'}. Terima kasih.`;
                const safeProof = (r.proof_url && String(r.proof_url).startsWith('uploads/payment_proofs/')) ? String(r.proof_url) : '';
                const isPartialSetor = Number(r.invoice_remaining || 0) > 0.01 && r.invoice_status !== 'paid';

                return `
                  <tr>
                    ${_csTab === 'pending' ? `<td><input type="checkbox" class="cs-row-chk" value="${r.id}" onchange="Views.updateCustSettlementSelection()"></td>` : ''}
                    <td style="white-space:nowrap;">
                      <div style="font-weight:700;font-size:13px;">${esc(fmtIdDate(r.paid_at))}</div>
                      <div class="mono text-muted" style="font-size:11px;">${esc(fmtTimeWib(r.paid_at))}</div>
                    </td>
                    <td>
                      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                        <b style="font-size:13.5px;">${esc(r.full_name)}</b>
                        ${isClient ? '<span class="badge badge-purple" style="font-size:9.5px;padding:1px 6px;">📤 Client Area</span>' : (isGateway ? '<span class="badge badge-info" style="font-size:9.5px;padding:1px 6px;">⚡ Gateway</span>' : '')}
                      </div>
                      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:3px;font-size:11.5px;">
                        <span class="mono" style="color:var(--text-primary);font-weight:700;">${esc(r.customer_code)}</span>
                        <span class="text-muted">(${esc(r.phone || '-')})</span>
                        ${waPhone ? `<a href="https://wa.me/${waPhone}?text=${encodeURIComponent(waMsg)}" target="_blank" style="color:var(--emerald);font-weight:700;text-decoration:none;">💬 WA</a>` : ''}
                      </div>
                      <div class="text-muted" style="font-size:11px;margin-top:2px;">
                        REF: <span class="mono">${esc(r.invoice_no)}</span> (${esc(r.receipt_no)}) • ${esc(r.billing_period)}${r.area ? ` • 📍 ${esc(r.area)}` : ''}
                      </div>
                    </td>
                    <td>
                      <div style="display:flex;align-items:center;gap:8px;">
                        <span style="width:24px;height:24px;border-radius:50%;background:${isClient ? 'var(--purple-soft);color:var(--purple)' : 'var(--bg-elevated);border:1px solid var(--border);color:var(--text-primary)'};display:inline-flex;align-items:center;justify-content:center;font-weight:800;font-size:11px;">${esc(initials)}</span>
                        <span style="font-weight:700;font-size:13px;">${esc(srcName)}</span>
                      </div>
                      <div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:5px;">
                        <span class="badge badge-muted" style="font-size:10px;">${esc(r.method)}</span>
                        ${r.transfer_bank ? `<span class="badge badge-info" style="font-size:10px;">🏦 ${esc(r.transfer_bank)}</span>` : ''}
                        ${safeProof ? `<button type="button" class="btn btn-ghost btn-sm" style="padding:1px 8px;font-size:10px;" onclick="Views.openCustomerProofModal(${r.id})">📷 Lihat Bukti</button>` : ''}
                      </div>
                      ${r.sender_name ? `<div class="text-muted" style="font-size:10.5px;margin-top:2px;">Pengirim: ${esc(r.sender_name)}</div>` : ''}
                    </td>
                    <td>
                      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                        <span class="badge badge-success" style="font-size:10px;">SETOR</span>
                        <b class="mono" style="font-size:15px;color:var(--emerald);">${fmtRp(r.amount)}</b>
                      </div>
                      <div style="margin-top:4px;font-size:11.5px;">
                        ${isPend
                          ? (isPartialSetor
                              ? `<span style="color:#b45309;font-weight:700;">⏳ Sisa Tagihan: ${fmtRp(Math.max(0, Number(r.invoice_remaining || 0) - Number(r.discount_amount || 0)))}</span> ${r.service_action === 'on' ? '<span class="badge badge-success" style="font-size:9.5px;padding:1px 6px;">🟢 Internet Nyala</span>' : (r.service_action === 'off' ? '<span class="badge badge-danger" style="font-size:9.5px;padding:1px 6px;">🔴 Internet Mati</span>' : '')}`
                              : '<span style="color:#059669;font-weight:700;">✓ Setoran Pelunasan</span>')
                          : (isCanc
                              ? `<span style="color:var(--rose);">Dibatalkan ${esc(r.cancelled_by || '')}: ${esc(r.cancel_reason || '-')}</span>`
                              : `<span style="color:var(--emerald);font-weight:700;">✓ Validasi: ${esc(r.validated_by || 'Admin')}</span>`)
                        }
                        ${Number(r.discount_amount || 0) > 0 ? `<span class="badge badge-warning" style="font-size:9.5px;padding:1px 6px;margin-left:4px;">🏷️ Diskon ${fmtRp(r.discount_amount)}</span>` : ''}
                      </div>
                      ${!isPend && !isCanc && r.cash_account_name ? `
                        <div style="margin-top:4px;display:flex;gap:4px;flex-wrap:wrap;align-items:center;">
                          <span class="badge badge-info" style="font-size:9.5px;padding:1px 6px;">🏦 ${esc(r.cash_account_name)}</span>
                          <span class="badge badge-muted" style="font-size:9.5px;padding:1px 6px;">Invoice: ${esc((r.invoice_status || 'paid').toUpperCase())}</span>
                        </div>
                      ` : ''}
                      ${r.notes ? `<div class="text-muted" style="font-size:10.5px;margin-top:2px;">${esc(r.notes)}</div>` : ''}
                    </td>
                    <td class="text-right" style="white-space:nowrap;">
                      <div style="display:inline-flex;gap:6px;justify-content:flex-end;">
                        ${isPend ? `
                          <button type="button" class="btn btn-emerald btn-sm" onclick="Views.validateCustomerSettlement(${r.id}, '${escJs(r.receipt_no)}', '${escJs(r.full_name)}', ${r.amount})">✓ Validasi</button>
                          <button type="button" class="btn btn-ghost btn-sm" style="color:var(--rose);border-color:rgba(244,63,94,0.35);" onclick="Views.openCancelCustSettlementModal(${r.id}, '${escJs(r.receipt_no)}', '${escJs(r.full_name)}', ${r.amount})">✕ Cancel</button>
                        ` : (isCanc
                          ? '<span class="badge badge-danger">Dibatalkan</span>'
                          : `
                             <a class="btn btn-ghost btn-sm" href="print.php?type=thermal&invoice_id=${r.invoice_id}" target="_blank">🖨 Nota</a>
                             ${!['Auto-Deduct Saldo Deposit', 'Saldo Deposit'].includes(String(r.method || ''))
                               ? `<button type="button" class="btn btn-ghost btn-sm" style="color:var(--amber);" onclick="Views.openReviseCustSettlementModal(${r.id})" title="Koreksi / Pindahkan jika salah pilih pelanggan atau batalkan validasi">↺ Revisi</button>`
                               : ''}`
                        )}
                      </div>
                    </td>
                  </tr>`;
              }).join('') : `
                <tr>
                  <td colspan="${_csTab === 'pending' ? 6 : 5}" class="text-center" style="padding:44px 16px;">
                    <div style="font-size:28px;margin-bottom:6px;">${_csTab === 'pending' ? '✅' : '📋'}</div>
                    <div style="font-weight:700;font-size:14px;">${_csTab === 'pending' ? 'Semua setoran pelanggan & bukti transfer sudah tervalidasi' : 'Belum ada data setoran pada filter ini'}</div>
                    <div class="text-muted" style="font-size:12px;margin-top:4px;">Setoran kolektor dari Terima Setoran atau upload bukti transfer Client Area akan muncul otomatis di sini.</div>
                  </td>
                </tr>`}
            </tbody>
          </table>
        </div>

        ${totalRows > 0 ? `
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;padding-top:12px;border-top:1px solid var(--border);margin-top:8px;font-size:12px;">
          <div class="text-muted">Menampilkan <b>${startIdx + 1}–${Math.min(startIdx + _csPageSize, totalRows)}</b> dari <b>${totalRows}</b> setoran</div>
          <div style="display:flex;gap:5px;align-items:center;">
            <button type="button" class="btn btn-ghost btn-sm" ${_csPage <= 1 ? 'disabled' : ''} onclick="Views.goCustomerSettlementPage(${_csPage - 1})">← Sebelumnya</button>
            <span class="mono" style="padding:0 8px;">Hal ${_csPage} / ${totalPages}</span>
            <button type="button" class="btn btn-ghost btn-sm" ${_csPage >= totalPages ? 'disabled' : ''} onclick="Views.goCustomerSettlementPage(${_csPage + 1})">Berikutnya →</button>
          </div>
        </div>` : ''}
      </div>
    </div>
  `;
}

function switchCustomerSettlementTab(tab) {
  _csTab = tab;
  _csPage = 1;
  const el = document.getElementById('viewContainer');
  if (el) customer_settlements(el);
}

function applyCustomerSettlementFilters() {
  _csFilters = {
    q: (document.getElementById('csQueryInp')?.value || '').trim(),
    collector: document.getElementById('csCollectorSel')?.value || 'all',
    method: document.getElementById('csMethodSel')?.value || 'all',
    has_proof: document.getElementById('csProofSel')?.value || 'all',
    date_from: document.getElementById('csFromInp')?.value || '',
    date_to: document.getElementById('csToInp')?.value || '',
  };
  _csPage = 1;
  const el = document.getElementById('viewContainer');
  if (el) customer_settlements(el);
}

function resetCustomerSettlementFilters() {
  _csFilters = { q: '', collector: 'all', method: 'all', has_proof: 'all', date_from: '', date_to: '' };
  _csPage = 1;
  const el = document.getElementById('viewContainer');
  if (el) customer_settlements(el);
}

function changeCustomerSettlementPageSize(val) {
  _csPageSize = Math.max(5, Number(val || 10));
  _csPage = 1;
  const el = document.getElementById('viewContainer');
  if (el) customer_settlements(el);
}

function goCustomerSettlementPage(page) {
  _csPage = Math.max(1, Number(page || 1));
  const el = document.getElementById('viewContainer');
  if (el) customer_settlements(el);
}

function changeCustomerSettlementPrintScope(val) {
  _csPrintScope = val === 'all_pending' ? 'all_pending' : 'tab';
}

function openCustomerSettlementPrint(autoPrint = false) {
  window.open(buildSettlementPrintUrl(autoPrint), '_blank', 'noopener');
}

function openCustomerProofModal(paymentId) {
  const r = _csRowsCache.find(x => Number(x.id) === Number(paymentId));
  if (!r || !r.proof_url) {
    toast('Lampiran bukti transfer tidak tersedia.', 'warning');
    return;
  }
  const safeProof = String(r.proof_url).startsWith('uploads/payment_proofs/') ? String(r.proof_url) : '';
  if (!safeProof) {
    toast('Path bukti transfer tidak valid.', 'error');
    return;
  }
  const isPend = r.validation_status === 'pending';
  openModal(`📷 Bukti Transfer — ${esc(r.receipt_no)}`, `
    <div style="display:flex;flex-direction:column;gap:12px;">
      <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12.5px;">
        <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;">
          <div><b>${esc(r.full_name)}</b> <span class="mono text-muted">(${esc(r.invoice_no)})</span></div>
          <div class="mono" style="font-weight:800;color:var(--emerald);">${fmtRp(r.amount)}</div>
        </div>
        <div class="text-muted" style="font-size:11.5px;margin-top:4px;">
          Metode: <b>${esc(r.method)}</b>${r.transfer_bank ? ` • Bank: <b>${esc(r.transfer_bank)}</b>` : ''}${r.sender_name ? ` • Pengirim: <b>${esc(r.sender_name)}</b>` : ''}
        </div>
      </div>
      <div style="text-align:center;background:#0f172a;border-radius:12px;padding:10px;max-height:60vh;overflow:auto;">
        <img src="${esc(safeProof)}" alt="Bukti Transfer ${esc(r.receipt_no)}" style="max-width:100%;max-height:54vh;border-radius:8px;object-fit:contain;">
      </div>
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
        <a class="btn btn-ghost btn-sm" href="${esc(safeProof)}" target="_blank" rel="noopener">↗ Buka Ukuran Penuh</a>
        <div style="display:flex;gap:8px;">
          ${isPend ? `
            <button type="button" class="btn btn-ghost" style="color:var(--rose);" onclick="App.closeModal();Views.openCancelCustSettlementModal(${r.id}, '${escJs(r.receipt_no)}', '${escJs(r.full_name)}', ${r.amount})">✕ Tolak</button>
            <button type="button" class="btn btn-emerald" onclick="App.closeModal();Views.validateCustomerSettlement(${r.id}, '${escJs(r.receipt_no)}', '${escJs(r.full_name)}', ${r.amount})">✓ Validasi Masuk Kas</button>
          ` : '<button type="button" class="btn btn-ghost" onclick="App.closeModal()">Tutup</button>'}
        </div>
      </div>
    </div>
  `, 620);
}

function syncSettlementSidebarBadges(badges) {
  if (!badges || typeof badges !== 'object') return;
  const applyBadge = (id, val, fmt = (v) => String(v)) => {
    const el = document.getElementById(id);
    if (!el || val === undefined || val === null) return;
    const n = Number(val || 0);
    el.textContent = fmt(n);
    el.style.display = n > 0 ? 'inline-flex' : 'none';
  };
  applyBadge('badgeCustomerSettlements', badges.pending_settlements);
  applyBadge('badgeOverdue', badges.overdue_invoices);
  applyBadge('badgeCustomerBilling', badges.open_unpaid);
  applyBadge('badgeCustomerOnline', badges.online_customers, (n) => (n > 0 ? `${n} ON` : '0'));
}

function dismissCsSyncBanner() {
  _csLastSyncBanner = null;
  const el = document.getElementById('viewContainer');
  if (el) customer_settlements(el);
}

function _csFormatCashAccLabel(a) {
  const ico = a.account_type === 'bank' ? '🏦' : (a.account_type === 'gateway' ? '📱' : (a.account_type === 'ewallet' ? '💳' : '💵'));
  const accSuffix = a.account_number ? ` • ${a.account_number}` : '';
  return `${ico} ${a.name}${accSuffix} (${(a.account_type || 'cash').toUpperCase()})`;
}

async function validateCustomerSettlement(paymentId, receiptNo, customerName, amount) {
  const row = _csRowsCache.find(x => Number(x.id) === Number(paymentId)) || {};
  const accs = _csCashAccountsCache || [];
  const defAccId = suggestCashAccountIdForMethod(row.method || '');
  const cashPaid = Math.max(0, Number(amount || 0));
  const remTotal = Math.max(0, Number(row.invoice_remaining || 0));
  const curDisc = Math.max(0, Math.round(Number(row.discount_amount || 0)));
  const maxValDisc = Math.max(0, Math.round(remTotal - cashPaid));
  const allowValDisc = maxValDisc > 0 || curDisc > 0;
  const isIso = row.customer_status === 'isolated';

  const buildValEffectHtml = (discAmt) => {
    const d = Math.max(0, Math.round(Number(discAmt || 0)));
    const settled = cashPaid + d;
    const sisa = Math.max(0, remTotal - settled);
    const full = settled >= (remTotal - 1);
    const discInfo = d > 0
      ? `<div>🏷️ <b>Diskon Pelunasan:</b> <span class="mono" style="color:var(--amber);font-weight:800;">-${fmtRp(d)}</span> • Total Terlunasi: <b>${fmtRp(settled)}</b> (Kas masuk <b>${fmtRp(cashPaid)}</b>)</div>`
      : '';
    const svcInfo = full
      ? (isIso ? ' + <span style="color:var(--emerald);font-weight:800;">⚡ Auto Un-Isolir &amp; Sync FreeRADIUS/MikroTik!</span>' : '')
      : (row.service_action === 'on'
          ? ` • <span style="color:#059669;font-weight:800;">🟢 Internet Nyala${row.service_shield_until ? ` (bebas isolir s/d ${esc(row.service_shield_until)})` : ''}</span>`
          : (row.service_action === 'off'
              ? ' • <span style="color:#e11d48;font-weight:800;">🔴 Internet Mati (Diisolir s/d Lunas)</span>'
              : (isIso ? ' <span class="text-muted">(Un-Isolir otomatis setelah pelunasan penuh)</span>' : '')));
    return `${discInfo}<div>1️⃣ <b>Tagihan &amp; Auto-Isolir:</b> Status invoice menjadi <b>${full ? '✓ LUNAS PENUH' : `⚡ PARTIAL (Sisa ${fmtRp(sisa)})`}</b>${svcInfo}</div><div>2️⃣ <b>Keuangan &amp; Buku Kas Global:</b> Otomatis tercatat sebagai <b>Uang Masuk (Tagihan Pelanggan)</b> dan menambah saldo akun kas tujuan di bawah.</div>`;
  };

  openModal(`✓ Validasi Setoran & Sinkronisasi — ${esc(receiptNo || '')}`, `
    <form id="csValidateForm">
      <input type="hidden" name="payment_id" value="${paymentId}">
      <div style="padding:12px;border-radius:12px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12.5px;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
          <div>
            <div style="font-weight:800;font-size:14px;">${esc(customerName || row.full_name || '-')}</div>
            <div class="mono text-muted" style="font-size:11.5px;">${esc(row.invoice_no || '')} • ${esc(row.method || 'Tunai')} • Penagih: ${esc(row.received_by || '-')}</div>
          </div>
          <div class="mono" style="font-size:18px;font-weight:800;color:#059669;">${fmtRp(cashPaid)}</div>
        </div>
        <div id="csValEffectSummary" style="margin-top:10px;padding-top:8px;border-top:1px dashed var(--border);display:flex;flex-direction:column;gap:4px;font-size:11.5px;">
          ${buildValEffectHtml(curDisc)}
        </div>
      </div>

      ${allowValDisc ? `
        ${renderSettlementDiscountBox({ uid: 'csValDisc', claimable: Math.max(maxValDisc, curDisc) })}
      ` : ''}

      <div class="form-group">
        <label class="form-label">Pilih Akun Kas / Bank Tujuan di Buku Kas Global *</label>
        <select class="input" name="cash_account_id" required>
          ${accs.length
            ? accs.map(a => `<option value="${a.id}" ${String(a.id) === defAccId ? 'selected' : ''}>${esc(_csFormatCashAccLabel(a))}</option>`).join('')
            : '<option value="">Kas / Bank Default (Auto-Map dari Metode Bayar)</option>'
          }
        </select>
      </div>

      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-emerald">✓ Validasi &amp; Sinkronkan Sekarang</button>
      </div>
    </form>
  `, 560);

  if (allowValDisc) {
    const discMaxCap = Math.max(maxValDisc, curDisc);
    if (curDisc > 0) {
      const mEl = document.getElementById('csValDisc_mode');
      const vEl = document.getElementById('csValDisc_val');
      const rEl = document.getElementById('csValDisc_reason');
      if (mEl) mEl.value = 'flat';
      if (vEl) vEl.value = String(curDisc);
      if (rEl && row.discount_reason) rEl.value = row.discount_reason;
    }
    bindSettlementDiscountBox('csValDisc', discMaxCap, {
      onUpdate: ({ disc }) => {
        const effEl = document.getElementById('csValEffectSummary');
        if (effEl) effEl.innerHTML = buildValEffectHtml(disc);
        const bdgEl = document.getElementById('csValDisc_badge');
        if (bdgEl) {
          const sisa = Math.max(0, remTotal - cashPaid - disc);
          bdgEl.innerHTML = disc > 0
            ? `<span style="color:var(--amber);">-${fmtRp(disc)}</span> → <span style="color:var(--emerald);">${sisa <= 1 ? '✓ Lunas Penuh' : `Sisa: ${fmtRp(sisa)}`}</span>`
            : `Maks Diskon: ${fmtRp(discMaxCap)}`;
        }
      },
    });
  }

  document.getElementById('csValidateForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.payment_id = Number(body.payment_id);
    if (body.cash_account_id) body.cash_account_id = Number(body.cash_account_id);
    if (allowValDisc && body.discount_amount !== undefined) {
      body.discount_amount = Number(body.discount_amount || 0);
    }
    try {
      const res = await api('customer_settlement_validate', { method: 'POST', body });
      const d = res.data || {};
      syncSettlementSidebarBadges(d._badges);
      closeModal();
      toast(res.message, 'success');
      _csLastSyncBanner = {
        title: `${d.receipt_no || receiptNo} (${d.customer_name || customerName}) — ${fmtRp(d.amount || amount)}`,
        detail: `Invoice ${d.invoice_no || row.invoice_no || ''} berstatus ${String(d.status || 'paid').toUpperCase()}${d.auto_reactivated ? ' (+ Auto Un-Isolir)' : ''} & masuk ke ${d.cash_account_name || 'Buku Kas Global'}.`,
        invoiceNo: d.invoice_no || row.invoice_no || '',
        invoiceTab: d.status === 'partial' ? 'partial' : 'paid',
        receiptNo: d.receipt_no || receiptNo || '',
      };
      const vc = document.getElementById('viewContainer');
      if (vc) customer_settlements(vc);
    } catch (err) { toast(err.message, 'error'); }
  });
}

function toggleSelectAllCustSettlements(checked) {
  document.querySelectorAll('.cs-row-chk').forEach(cb => { cb.checked = checked; });
  updateCustSettlementSelection();
}

function updateCustSettlementSelection() {
  const checked = [...document.querySelectorAll('.cs-row-chk:checked')];
  const btn = document.getElementById('csBatchValidateBtn');
  const cnt = document.getElementById('csBatchCnt');
  if (cnt) cnt.textContent = String(checked.length);
  if (btn) btn.style.display = checked.length > 0 ? 'inline-flex' : 'none';
}

async function validateBatchCustSettlements() {
  const ids = [...document.querySelectorAll('.cs-row-chk:checked')].map(cb => Number(cb.value)).filter(Boolean);
  if (!ids.length) return;
  const selectedRows = _csRowsCache.filter(r => ids.includes(Number(r.id)));
  const totalAmt = selectedRows.reduce((s, r) => s + Number(r.amount || 0), 0);
  const accs = _csCashAccountsCache || [];

  openModal(`✓ Validasi Massal (${ids.length} Setoran Terpilih)`, `
    <form id="csBatchValForm">
      <div style="padding:12px;border-radius:12px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12.5px;">
        <div>Total <b>${ids.length} setoran pelanggan</b> senilai <b class="mono" style="color:#059669;">${fmtRp(totalAmt)}</b> akan divalidasi sekaligus.</div>
        <div class="text-muted" style="font-size:11.5px;margin-top:4px;">Semua invoice terkait otomatis diperbarui di <b>Billing, Tagihan &amp; Auto-Isolir</b> (+ Auto Un-Isolir jika berhak) dan tercatat masuk ke <b>Keuangan &amp; Buku Kas Global</b>.</div>
      </div>
      <div class="form-group">
        <label class="form-label">Akun Kas / Bank Tujuan (Opsional — Kosongkan untuk Auto-Map per Metode)</label>
        <select class="input" name="cash_account_id">
          <option value="">✨ Otomatis Sesuai Metode Pembayaran Masing-Masing (Tunai → Kas, Transfer → Bank)</option>
          ${accs.map(a => `<option value="${a.id}">Semua Masuk ke: ${esc(_csFormatCashAccLabel(a))}</option>`).join('')}
        </select>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-emerald">✓ Validasi ${ids.length} Setoran Sekarang</button>
      </div>
    </form>
  `, 520);

  document.getElementById('csBatchValForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = Object.fromEntries(new FormData(e.target).entries());
    const body = { ids };
    if (fd.cash_account_id) body.cash_account_id = Number(fd.cash_account_id);
    try {
      const res = await api('customer_settlement_validate_batch', { method: 'POST', body });
      const d = res.data || {};
      syncSettlementSidebarBadges(d._badges);
      closeModal();
      toast(res.message, 'success');
      _csLastSyncBanner = {
        title: `${d.validated_count || ids.length} Setoran Tervalidasi Massal (${fmtRp(d.total_amount || totalAmt)})`,
        detail: `Seluruh invoice diperbarui${Number(d.reactivated_count || 0) > 0 ? ` (${d.reactivated_count} pelanggan Auto Un-Isolir)` : ''} & otomatis masuk ke Keuangan & Buku Kas Global.`,
        invoiceNo: '',
        invoiceTab: 'paid',
        receiptNo: '',
      };
      const vc = document.getElementById('viewContainer');
      if (vc) customer_settlements(vc);
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openReviseCustSettlementModal(paymentId) {
  const r = _csRowsCache.find(x => Number(x.id) === Number(paymentId));
  if (!r) return;
  const origAmt = Number(r.amount || 0);
  const eligibleTargets = (_csOpenInvoicesCache || []).filter(inv =>
    Number(inv.id) !== Number(r.invoice_id) && (Number(inv.claimable_remaining || 0) + 1) >= origAmt
  );
  const hasTargets = eligibleTargets.length > 0;
  const renderOpts = (qTxt = '') => {
    const ql = String(qTxt || '').toLowerCase().trim();
    const list = ql
      ? eligibleTargets.filter(inv =>
          String(inv.full_name || '').toLowerCase().includes(ql)
          || String(inv.invoice_no || '').toLowerCase().includes(ql)
          || String(inv.customer_code || '').toLowerCase().includes(ql)
        )
      : eligibleTargets;
    return list.length
      ? list.map(inv => `<option value="${inv.id}">${esc(inv.full_name)} • ${esc(inv.invoice_no)} (Sisa: ${fmtRp(inv.claimable_remaining || 0)})</option>`).join('')
      : '<option value="">-- Tidak ada tagihan tujuan yang sesuai nominal ini --</option>';
  };

  openModal(`↺ Revisi Setoran Tervalidasi — ${esc(r.receipt_no)}`, `
    <div style="padding:11px 13px;border-radius:11px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12px;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
        <div>
          <b>${esc(r.full_name)}</b> <span class="mono text-muted">(${esc(r.invoice_no)})</span>
          <div class="text-muted" style="margin-top:2px;">Penagih: <b>${esc(r.received_by || '-')}</b> • Metode: <b>${esc(r.method || '-')}</b>${r.cash_account_name ? ` • Kas: <b>${esc(r.cash_account_name)}</b>` : ''}</div>
        </div>
        <div class="mono" style="font-size:17px;font-weight:800;color:var(--emerald);">${fmtRp(origAmt)}</div>
      </div>
    </div>

    <form id="csReviseForm">
      <input type="hidden" name="payment_id" value="${r.id}">
      <div class="form-group">
        <label class="form-label">Tindakan Revisi / Koreksi *</label>
        <select id="csRevModeSel" name="revise_mode" class="input">
          <option value="transfer" ${hasTargets ? 'selected' : ''}>🔄 Pindahkan ke Pelanggan / Tagihan yang Benar (Saldo Kas Tetap, Pelanggan Asal Dibatalkan)</option>
          <option value="void" ${hasTargets ? '' : 'selected'}>↩ Batalkan Validasi &amp; Kembalikan Tagihan (Void Koreksi + Hapus dari Buku Kas)</option>
        </select>
      </div>

      <div id="csRevTransferWrap" style="${hasTargets ? '' : 'display:none;'}">
        <div class="form-group">
          <label class="form-label">Cari Pelanggan / Tagihan Tujuan yang Benar</label>
          <input id="csRevSearchInp" type="text" class="input" placeholder="🔍 Ketik nama pelanggan atau nomor invoice..." style="margin-bottom:6px;">
          <select id="csRevTargetSel" name="target_invoice_id" class="input">
            ${renderOpts('')}
          </select>
          <div class="text-muted" style="font-size:11px;margin-top:4px;">Menampilkan tagihan terbuka dengan sisa dapat disetor &ge; <b>${fmtRp(origAmt)}</b>. Jika nominalnya berbeda, pilih mode <b>Batalkan Validasi</b> lalu input ulang di Terima Setoran.</div>
        </div>
      </div>

      <div id="csRevImpactBox" style="padding:9px 11px;border-radius:10px;background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.34);font-size:11.5px;margin-bottom:12px;">
        <span id="csRevImpactTxt">${hasTargets
          ? `<b>${esc(r.full_name)}</b> (${esc(r.invoice_no)}) dikembalikan ke Belum Lunas/Menunggak (+ Auto-Isolir ulang jika telat), dan pembayaran dipindah bersih ke pelanggan tujuan terpilih.`
          : `Validasi <b>${esc(r.receipt_no)}</b> dibatalkan, tagihan <b>${esc(r.invoice_no)}</b> dibuka kembali, dan catatan uang masuk di Buku Kas Global ditarik otomatis.`}</span>
      </div>

      <div class="form-group">
        <label class="form-label">Alasan Revisi (Wajib untuk Audit) *</label>
        <input name="reason" class="input" required placeholder="Misal: Salah pilih nama pelanggan saat input Terima Setoran" value="Salah klik nama pelanggan saat pencatatan Terima Setoran">
      </div>

      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Tutup</button>
        <button id="csRevSubmitBtn" type="submit" class="btn btn-primary">${hasTargets ? '🔄 Pindahkan &amp; Sinkronkan' : '↩ Batalkan Validasi Sekarang'}</button>
      </div>
    </form>
  `, 560);

  const modeSel = document.getElementById('csRevModeSel');
  const tfWrap = document.getElementById('csRevTransferWrap');
  const subBtn = document.getElementById('csRevSubmitBtn');
  const impTxt = document.getElementById('csRevImpactTxt');
  const syncModeUi = () => {
    const isTf = (modeSel?.value || 'transfer') === 'transfer';
    if (tfWrap) tfWrap.style.display = isTf ? '' : 'none';
    if (subBtn) {
      subBtn.className = `btn ${isTf ? 'btn-primary' : 'btn-danger'}`;
      subBtn.textContent = isTf ? '🔄 Pindahkan & Sinkronkan' : '↩ Batalkan Validasi Sekarang';
    }
    if (impTxt) {
      impTxt.innerHTML = isTf
        ? `<b>${esc(r.full_name)}</b> (${esc(r.invoice_no)}) dikembalikan ke Belum Lunas/Menunggak (+ Auto-Isolir ulang jika telat), dan pembayaran dipindah bersih ke pelanggan tujuan terpilih.`
        : `Validasi <b>${esc(r.receipt_no)}</b> dibatalkan, tagihan <b>${esc(r.invoice_no)}</b> dibuka kembali, dan catatan uang masuk di Buku Kas Global ditarik otomatis.`;
    }
  };
  modeSel?.addEventListener('change', syncModeUi);
  syncModeUi();

  document.getElementById('csRevSearchInp')?.addEventListener('input', (e) => {
    const sel = document.getElementById('csRevTargetSel');
    if (sel) sel.innerHTML = renderOpts(e.target.value);
  });

  document.getElementById('csReviseForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.payment_id = Number(body.payment_id);
    if (body.revise_mode === 'transfer') {
      body.target_invoice_id = Number(body.target_invoice_id || 0);
      if (!body.target_invoice_id) {
        toast('Pilih pelanggan / tagihan tujuan yang benar terlebih dahulu.', 'warning');
        return;
      }
    } else {
      delete body.target_invoice_id;
    }
    try {
      const res = await api('customer_settlement_revise', { method: 'POST', body });
      const d = res.data || {};
      syncSettlementSidebarBadges(d._badges);
      closeModal();
      toast(res.message, 'success');
      _csLastSyncBanner = d.mode === 'transfer' ? {
        title: `Revisi Pindah: ${d.old_receipt_no} → ${d.new_receipt_no} (${d.target_customer_name})`,
        detail: `${d.wrong_customer_name} (${d.wrong_invoice_no}) dikembalikan ke ${String(d.wrong_invoice_status || 'unpaid').toUpperCase()}${d.wrong_reisolated ? ' (+ Auto-Isolir ulang)' : ''}; ${d.target_customer_name} (${d.target_invoice_no}) ${String(d.target_invoice_status || 'paid').toUpperCase()}${d.target_reactivated ? ' (+ Auto Un-Isolir)' : ''}.`,
        invoiceNo: d.target_invoice_no || '',
        invoiceTab: d.target_invoice_status === 'partial' ? 'partial' : 'paid',
        receiptNo: d.new_receipt_no || '',
      } : {
        title: `Revisi Void: ${d.old_receipt_no} (${d.wrong_customer_name})`,
        detail: `Tagihan ${d.wrong_invoice_no} dikembalikan ke ${String(d.wrong_invoice_status || 'unpaid').toUpperCase()}${d.wrong_reisolated ? ' (+ Auto-Isolir ulang)' : ''} & Buku Kas diperbarui.`,
        invoiceNo: d.wrong_invoice_no || '',
        invoiceTab: d.wrong_invoice_status === 'overdue' ? 'overdue' : 'unpaid',
        receiptNo: '',
      };
      const vc = document.getElementById('viewContainer');
      if (vc) customer_settlements(vc);
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openCancelCustSettlementModal(paymentId, receiptNo, customerName, amount) {
  openModal(`✕ Batalkan Setoran — ${esc(receiptNo)}`, `
    <div style="padding:10px 12px;border-radius:10px;background:rgba(244,63,94,0.08);border:1px solid rgba(244,63,94,0.3);margin-bottom:12px;font-size:12.5px;">
      <b>${esc(customerName)}</b> • Nominal Setoran: <b class="mono">${fmtRp(amount)}</b><br>
      <span class="text-muted">Setoran / bukti transfer yang dibatalkan tidak masuk ke Buku Kas Umum dan tagihan pelanggan tetap terbuka.</span>
    </div>
    <form id="csCancelForm">
      <input type="hidden" name="payment_id" value="${paymentId}">
      <div class="form-group">
        <label class="form-label">Alasan Pembatalan / Penolakan *</label>
        <input class="input" name="reason" required placeholder="Misal: Dana belum masuk mutasi / foto bukti buram" value="Bukti / dana belum sesuai mutasi rekening kas">
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Tutup</button>
        <button type="submit" class="btn btn-danger">✕ Konfirmasi Batalkan</button>
      </div>
    </form>
  `, 460);
  document.getElementById('csCancelForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.payment_id = Number(body.payment_id);
    try {
      const res = await api('customer_settlement_cancel', { method: 'POST', body });
      syncSettlementSidebarBadges(res.data?._badges);
      closeModal();
      toast(res.message, 'warning');
      const el = document.getElementById('viewContainer');
      if (el) customer_settlements(el);
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openSubmitCustSettlementModal() {
  if (!_csOpenInvoicesCache.length) {
    toast('Tidak ada tagihan pelanggan terbuka yang belum diajukan setoran.', 'info');
    return;
  }
  const first = _csOpenInvoicesCache[0];
  const defClaim = Math.round(Number(first.claimable_remaining ?? first.remaining_amount ?? 0));
  const actorName = window.App?.state?.user?.full_name || 'Penagih';
  openModal('💳 Input Setoran Pelanggan ke Antrean Validasi', `
    <form id="csSubmitForm">
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Pilih Tagihan Pelanggan *</label>
          <select id="csSubmitInvSel" name="invoice_id" class="input" required>
            ${_csOpenInvoicesCache.map(inv => `<option value="${inv.id}" data-claim="${Math.round(Number(inv.claimable_remaining || 0))}" data-rem="${Math.round(Number(inv.remaining_amount || 0))}">${esc(inv.full_name)} • ${esc(inv.invoice_no)} (Bisa disetor: ${fmtRp(inv.claimable_remaining || 0)})</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Nominal Setoran (Rp) *</label>
          <input id="csSubmitAmtInp" type="number" name="pay_amount" class="input mono" min="${defClaim < 1000 ? 0 : 1000}" max="${Math.max(0, defClaim)}" step="1" value="${Math.max(0, defClaim)}" required>
        </div>
        ${renderSettlementDiscountBox({ uid: 'csSubDisc', claimable: defClaim })}
        <div class="form-group">
          <label class="form-label">Metode Pembayaran *</label>
          <select name="method" class="input">
            <option value="Tunai Kolektor">💵 Cash / Tunai Kolektor</option>
            <option value="Transfer Bank">🏦 Transfer Bank</option>
            <option value="QRIS">📱 QRIS</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Nama Penagih / Penerima</label>
          <input name="collector_name" class="input" value="${esc(actorName)}" required>
        </div>
        <div class="form-group">
          <label class="form-label">Nama Pengirim / Bank (Opsional)</label>
          <input name="transfer_bank" class="input" placeholder="Misal: BCA / Tunai Lapangan">
        </div>
        <div class="form-group full">
          <label class="form-label">Catatan (Opsional)</label>
          <input name="notes" class="input" placeholder="Catatan setoran kolektor...">
        </div>
        <div id="csPartialSvcWrap" class="form-group full" style="display:none;">
          ${renderServiceActionToggle({
            uid: 'csPartSvc',
            name: 'service_action',
            shieldName: 'service_shield_until',
            showShield: true,
            defaultAction: 'on',
            defaultShieldDate: new Date(Date.now() + 3 * 86400000).toISOString().slice(0, 10),
            minDate: new Date().toISOString().slice(0, 10),
            title: 'Status Internet Setelah Setoran Sebagian Divalidasi',
            onDesc: 'Nyalakan / buka isolir & lindungi s/d tgl janji sisa',
            offDesc: 'Matikan / tetap terisolir hingga tagihan dilunasi penuh',
            disabled: true,
          })}
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-emerald">⏳ Kirim ke Antrean Validasi</button>
      </div>
    </form>
  `, 560);

  const syncCsPartialWrap = () => {
    const sel = document.getElementById('csSubmitInvSel');
    const rem = Number(sel?.selectedOptions[0]?.dataset?.rem || 0);
    const val = Number(document.getElementById('csSubmitAmtInp')?.value || 0);
    const disc = Number(document.getElementById('csSubDisc_disc_amt')?.value || 0);
    const isPart = (val + disc) > 0 && (val + disc) < (rem - 1);
    const wrap = document.getElementById('csPartialSvcWrap');
    if (wrap) {
      wrap.style.display = isPart ? 'block' : 'none';
      wrap.querySelectorAll('input').forEach(inp => { inp.disabled = !isPart; });
    }
  };

  const csDiscCtrl = bindSettlementDiscountBox('csSubDisc', defClaim, {
    payInputId: 'csSubmitAmtInp',
    onUpdate: syncCsPartialWrap,
  });

  document.getElementById('csSubmitInvSel')?.addEventListener('change', (e) => {
    const opt = e.target.selectedOptions[0];
    const cl = Number(opt?.dataset?.claim || 0);
    csDiscCtrl.setClaimable(cl);
    syncCsPartialWrap();
  });
  document.getElementById('csSubmitAmtInp')?.addEventListener('input', syncCsPartialWrap);
  syncCsPartialWrap();

  document.getElementById('csSubmitForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const subBtn = e.target.querySelector('button[type="submit"]');
    const origTxt = subBtn?.textContent || '';
    if (subBtn) { subBtn.disabled = true; subBtn.textContent = 'Mengirim...'; }
    const sel = document.getElementById('csSubmitInvSel');
    const rem = Number(sel?.selectedOptions[0]?.dataset?.rem || 0);
    const body = Object.fromEntries(new FormData(e.target).entries());
    const amt = Number(body.pay_amount || 0);
    const disc = Number(body.discount_amount || 0);
    body.invoice_id = Number(body.invoice_id);
    body.discount_amount = disc;
    body.pay_mode = (amt + disc) < (rem - 1) ? 'partial' : 'full';
    body.validation_mode = 'pending';
    body.source_type = 'collector';
    body.channel = 'Penagihan Lapangan';
    try {
      const res = await api('invoice_pay', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const vc = document.getElementById('viewContainer');
      if (vc) customer_settlements(vc);
    } catch (err) {
      toast(err.message, 'error');
      if (subBtn) { subBtn.disabled = false; subBtn.textContent = origTxt; }
    }
  });
}

export const exportsMap = {
  customer_billing,
  switchCustomerBillingScope,
  switchCustomerBillingTab,
  applyCustomerBillingFilters,
  resetCustomerBillingFilters,
  openCustCollectPayModal,
  openCustPromiseModal,
  customer_settlements,
  switchCustomerSettlementTab,
  applyCustomerSettlementFilters,
  resetCustomerSettlementFilters,
  changeCustomerSettlementPageSize,
  goCustomerSettlementPage,
  changeCustomerSettlementPrintScope,
  openCustomerSettlementPrint,
  openCustomerProofModal,
  dismissCsSyncBanner,
  validateCustomerSettlement,
  toggleSelectAllCustSettlements,
  updateCustSettlementSelection,
  validateBatchCustSettlements,
  openReviseCustSettlementModal,
  openCancelCustSettlementModal,
  openSubmitCustSettlementModal,
};
