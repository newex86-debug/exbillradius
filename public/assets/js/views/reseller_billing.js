/**
 * VizBill — Penagihan Reseller Voucher (Kasbon, Konsinyasi, Janji Bayar & Penerimaan Setoran)
 */
import { api, fmtRp, esc, escJs, toast, openModal, closeModal, navigate, isFinFilterOpen, renderFinFilterToggle, renderFinKpis } from './shared.js?v=11.49';

let _rbTab = 'unpaid';
let _rbFilters = { area: 'all', due_from: '', due_to: '', q: '' };
let _rbRowsCache = [];
let _rbResellersCache = [];

const TAB_LABELS = {
  unpaid: 'Semua Belum Lunas',
  today: 'Isi Saldo / Order Hari Ini',
  upcoming: 'Berjalan / H-1',
  due_today: 'Jatuh Tempo Hari Ini',
  overdue: 'Menunggak',
  partial: 'Bayar Sebagian',
  promised: 'Janji Bayar Aktif',
  paid: 'Sudah Lunas',
  konsinyasi: 'Titip Jual Konsinyasi',
  transactions: 'Riwayat Transaksi Reseller',
};

function fmtIdDate(iso, short = false) {
  if (!iso) return '-';
  const p = String(iso).slice(0, 10).split('-');
  if (p.length !== 3) return iso;
  const months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  const m = months[Math.max(0, Number(p[1]) - 1)] || p[1];
  return short ? `${Number(p[2])} ${m}` : `${Number(p[2])} ${m} ${p[0]}`;
}

function buildPrintQuery(autoPrint = false) {
  const sp = new URLSearchParams({
    type: 'reseller_billing',
    tab: _rbTab === 'transactions' ? 'unpaid' : _rbTab,
    area: _rbFilters.area || 'all',
    due_from: _rbFilters.due_from || '',
    due_to: _rbFilters.due_to || '',
    q: _rbFilters.q || '',
  });
  if (autoPrint) sp.set('autoprint', '1');
  if (window.App?.state?.selectedPopId) sp.set('pop_id', window.App.state.selectedPopId);
  return `print.php?${sp.toString()}`;
}

async function reseller_billing(el, forcedTab = null) {
  if (forcedTab) _rbTab = forcedTab;
  const res = await api('reseller_bills', {
    params: {
      tab: _rbTab,
      area: _rbFilters.area,
      due_from: _rbFilters.due_from,
      due_to: _rbFilters.due_to,
      q: _rbFilters.q,
    },
  });
  const d = res.data || {};
  const rows = d.rows || [];
  const txs = d.transactions || [];
  const counts = d.counts || {};
  const areas = d.areas || [];
  const summary = d.summary || {};
  _rbRowsCache = rows;
  _rbResellersCache = d.resellers || [];

  const sbBadge = document.getElementById('badgeResellerBilling');
  if (sbBadge) {
    const cnt = Number(counts.unpaid || 0);
    sbBadge.textContent = cnt;
    sbBadge.style.display = cnt > 0 ? 'inline-flex' : 'none';
  }
  const setBadge = document.getElementById('badgeResellerSettlements');
  if (setBadge) {
    const pCnt = Number(counts.pending_settlements || 0);
    setBadge.textContent = pCnt;
    setBadge.style.display = pCnt > 0 ? 'inline-flex' : 'none';
  }

  const todayIso = new Date().toISOString().slice(0, 10);

  const primaryTabs = [
    ['unpaid', 'Belum Lunas', counts.unpaid || 0, 'primary'],
    ['today', '• Isi Saldo Hari Ini', counts.today || 0, 'info'],
    ['upcoming', '• Berjalan / H-1', counts.upcoming || 0, 'sky'],
    ['due_today', '• Jatuh Tempo', counts.due_today || 0, 'amber'],
    ['overdue', '• Menunggak', counts.overdue || 0, 'rose'],
    ['partial', 'Bayar Sebagian', counts.partial || 0, 'muted'],
    ['promised', 'Janji Bayar', counts.promised || 0, 'muted'],
    ['paid', 'Sudah Lunas', counts.paid || 0, 'muted'],
  ];

  const activeRbCnt = [
    _rbFilters.area !== 'all',
    Boolean(_rbFilters.due_from),
    Boolean(_rbFilters.due_to),
    Boolean(_rbFilters.q),
  ].filter(Boolean).length;
  const rbFilterOpen = isFinFilterOpen('rb');

  el.innerHTML = `
    <div class="fin-page">
      <div class="ex-kpi-row ex-kpi-7">
        <div class="ex-kpi-card ${_rbTab === 'unpaid' ? 'is-active' : ''}" style="--ex-accent:#4f46e5;" onclick="Views.switchResellerBillingTab('unpaid')">
          <div>
            <div class="ex-kpi-lbl">BELUM LUNAS</div>
            <div class="ex-kpi-val">${fmtRp(summary.unpaid_total || 0)}</div>
            <div class="ex-kpi-sub">${counts.unpaid || 0} Tagihan</div>
          </div>
          <span class="badge badge-info inv-tag-xs">${_rbTab === 'unpaid' ? 'Aktif' : '→'}</span>
        </div>
        <div class="ex-kpi-card ${_rbTab === 'today' ? 'is-active' : ''}" style="--ex-accent:#0284c7;" onclick="Views.switchResellerBillingTab('today')">
          <div>
            <div class="ex-kpi-lbl">ISI HARI INI</div>
            <div class="ex-kpi-val" style="color:#0284c7;">${fmtRp(summary.today_total || 0)}</div>
            <div class="ex-kpi-sub">${counts.today || 0} Order Hari Ini</div>
          </div>
          <span class="text-muted">→</span>
        </div>
        <div class="ex-kpi-card ${_rbTab === 'upcoming' ? 'is-active' : ''}" style="--ex-accent:#0ea5e9;" onclick="Views.switchResellerBillingTab('upcoming')">
          <div>
            <div class="ex-kpi-lbl">BERJALAN / H-1</div>
            <div class="ex-kpi-val" style="color:#0284c7;">${fmtRp(summary.upcoming_total || 0)}</div>
            <div class="ex-kpi-sub">${counts.upcoming || 0} Berjalan</div>
          </div>
          ${Number(summary.tomorrow_due_count || 0) > 0 ? `<span class="badge badge-info inv-tag-xs">${summary.tomorrow_due_count} Besok</span>` : '<span class="text-muted">→</span>'}
        </div>
        <div class="ex-kpi-card ${_rbTab === 'due_today' ? 'is-active' : ''}" style="--ex-accent:#d97706;" onclick="Views.switchResellerBillingTab('due_today')">
          <div>
            <div class="ex-kpi-lbl">JATUH TEMPO</div>
            <div class="ex-kpi-val" style="color:#d97706;">${fmtRp(summary.due_today_total || 0)}</div>
            <div class="ex-kpi-sub">${counts.due_today || 0} Tagih Hari Ini</div>
          </div>
          <span class="text-muted">→</span>
        </div>
        <div class="ex-kpi-card ${_rbTab === 'overdue' ? 'is-active' : ''}" style="--ex-accent:#e11d48;" onclick="Views.switchResellerBillingTab('overdue')">
          <div>
            <div class="ex-kpi-lbl">MENUNGGAK</div>
            <div class="ex-kpi-val" style="color:#e11d48;">${fmtRp(summary.overdue_total || 0)}</div>
            <div class="ex-kpi-sub">${counts.overdue || 0} Lewat Tempo</div>
          </div>
          <span class="text-muted">→</span>
        </div>
        <div class="ex-kpi-card ${_rbTab === 'paid' ? 'is-active' : ''}" style="--ex-accent:#10b981;" onclick="Views.switchResellerBillingTab('paid')">
          <div>
            <div class="ex-kpi-lbl">SUDAH LUNAS</div>
            <div class="ex-kpi-val" style="color:var(--emerald);">${fmtRp(summary.paid_total || 0)}</div>
            <div class="ex-kpi-sub">${counts.paid || 0} Lunas</div>
          </div>
          <span class="text-muted">→</span>
        </div>
        <div class="ex-kpi-card ex-kpi-dark" onclick="App.navigate('reseller_settlements')">
          <div>
            <div class="ex-kpi-lbl">KAS HARI INI</div>
            <div class="ex-kpi-val">${fmtRp(summary.collected_today || 0)}</div>
            <div class="ex-kpi-sub">${Number(summary.validated_today_count || 0)} Setoran</div>
          </div>
          ${Number(summary.pending_settlements_total || 0) > 0 ? `<span class="badge badge-warning inv-tag-xs">+${fmtRp(summary.pending_settlements_total)}</span>` : '<span class="badge badge-muted inv-tag-xs">Kas</span>'}
        </div>
      </div>

      <div class="ex-flow-box">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px;">
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <span class="badge" style="background:#0f172a;color:#fff;font-size:10px;">⚡ ALUR OTOMATIS PENAGIHAN (WIB)</span>
            <span class="text-muted" style="font-size:11.5px;">Perpindahan status otomatis pukul 00:00 WIB sesuai tanggal jatuh tempo</span>
          </div>
          <span class="badge badge-info inv-tag-xs">📅 ${esc(fmtIdDate(todayIso))}</span>
        </div>
        <div class="ex-flow-steps">
          <button type="button" class="ex-flow-step ${_rbTab === 'today' ? 'is-active' : ''}" style="--step-c:#0284c7;" onclick="Views.switchResellerBillingTab('today')">
            <div style="font-size:11px;font-weight:700;color:#0284c7;">1 • Isi Saldo Hari Ini</div>
            <div style="font-weight:800;font-size:13px;margin:2px 0;">${counts.today || 0} Tagihan <span class="text-muted">•</span> <span style="color:#0284c7;">${fmtRp(summary.today_total || 0)}</span></div>
            <div class="text-muted" style="font-size:10.5px;">Baru isi hari ini — mulai ditagih besok</div>
          </button>
          <button type="button" class="ex-flow-step ${_rbTab === 'upcoming' ? 'is-active' : ''}" style="--step-c:#2563eb;" onclick="Views.switchResellerBillingTab('upcoming')">
            <div style="font-size:11px;font-weight:700;color:#2563eb;">2 • Berjalan / H-1</div>
            <div style="font-weight:800;font-size:13px;margin:2px 0;">${counts.upcoming || 0} Tagihan <span class="text-muted">•</span> <span style="color:#2563eb;">${fmtRp(summary.upcoming_total || 0)}</span></div>
            <div style="font-size:10.5px;color:${Number(summary.tomorrow_due_count || 0) > 0 ? '#7c3aed' : 'var(--text-muted)'};">${Number(summary.tomorrow_due_count || 0) > 0 ? `⏰ ${summary.tomorrow_due_count} Besok JT (${fmtRp(summary.tomorrow_due_total || 0)})` : 'Belum jatuh tempo'}</div>
          </button>
          <button type="button" class="ex-flow-step ${_rbTab === 'due_today' ? 'is-active' : ''}" style="--step-c:#d97706;" onclick="Views.switchResellerBillingTab('due_today')">
            <div style="font-size:11px;font-weight:700;color:#d97706;">3 • Jatuh Tempo Hari Ini</div>
            <div style="font-weight:800;font-size:13px;margin:2px 0;">${counts.due_today || 0} Tagihan <span class="text-muted">•</span> <span style="color:#d97706;">${fmtRp(summary.due_today_total || 0)}</span></div>
            <div style="font-size:10.5px;color:#b45309;">⚡ Wajib ditagih sebelum lewat JT</div>
          </button>
          <button type="button" class="ex-flow-step ${_rbTab === 'overdue' ? 'is-active' : ''}" style="--step-c:#e11d48;" onclick="Views.switchResellerBillingTab('overdue')">
            <div style="font-size:11px;font-weight:700;color:#e11d48;">4 • Menunggak (Lewat Tempo)</div>
            <div style="font-weight:800;font-size:13px;margin:2px 0;">${counts.overdue || 0} Tagihan <span class="text-muted">•</span> <span style="color:#e11d48;">${fmtRp(summary.overdue_total || 0)}</span></div>
            <div style="font-size:10.5px;color:${Number(counts.overdue || 0) > 0 ? '#e11d48' : 'var(--emerald)'};">${Number(counts.overdue || 0) > 0 ? '⚠ Prioritas penagihan lapangan' : '✓ Tidak ada tagihan menunggak'}</div>
          </button>
        </div>
      </div>

      <div class="ex-filter-bar">
        <div class="ex-search-wrap">
          <span class="ex-search-ico">🔍</span>
          <input type="text" id="rbQueryInp" class="input" value="${esc(_rbFilters.q)}" placeholder="Cari reseller, telepon, invoice..." onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyResellerBillingFilters();}">
        </div>
        ${renderFinFilterToggle('rb', 'rbFilterPanel', 'rbFilterToggleBtn', 'rbQuickResetBtn', activeRbCnt, 'Views.resetResellerBillingFilters()')}
        <button type="button" class="btn btn-emerald btn-sm" onclick="Views.openCreateResellerBillModal()">+ Tagihan</button>
        <a class="btn btn-sm" style="background:#0f172a;color:#fff;" href="${esc(buildPrintQuery(false))}" target="_blank">🖨 Print Penagihan</a>
        <a class="btn btn-danger btn-sm" href="${esc(buildPrintQuery(true))}" target="_blank">📄 PDF</a>
      </div>

      <div id="rbFilterPanel" class="fin-filter-panel ${rbFilterOpen ? '' : 'is-hidden'}" style="margin-bottom:12px;">
        <div class="fin-filter-grid">
          <div>
            <label class="fin-filter-lbl">Wilayah / Area Reseller</label>
            <select id="rbAreaSel" class="input" onchange="Views.applyResellerBillingFilters()">
              <option value="all" ${_rbFilters.area === 'all' ? 'selected' : ''}>Semua Wilayah / Area</option>
              ${areas.map(a => `<option value="${esc(a)}" ${_rbFilters.area === a ? 'selected' : ''}>${esc(a)}</option>`).join('')}
            </select>
          </div>
          <div>
            <label class="fin-filter-lbl">Jatuh Tempo Dari</label>
            <input type="date" id="rbFromInp" class="input mono" value="${esc(_rbFilters.due_from)}" onchange="Views.applyResellerBillingFilters()">
          </div>
          <div>
            <label class="fin-filter-lbl">Sampai Dengan</label>
            <input type="date" id="rbToInp" class="input mono" value="${esc(_rbFilters.due_to)}" onchange="Views.applyResellerBillingFilters()">
          </div>
        </div>
        <div style="display:flex;justify-content:flex-end;gap:6px;">
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyResellerBillingFilters()">Terapkan</button>
          ${activeRbCnt > 0 ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetResellerBillingFilters()">↺ Reset</button>` : ''}
        </div>
      </div>

      <!-- Main Table Card -->
      <div class="card" style="padding:14px 16px;">
        <div style="margin-bottom:10px;">
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <b style="font-size:13.5px;">Daftar Tagihan Kasbon Reseller</b>
            <span class="badge badge-info inv-tag-xs">${esc(TAB_LABELS[_rbTab] || 'Semua')}</span>
          </div>
          <div class="text-muted" style="font-size:11.5px;">Menampilkan kasbon deposit voucher reseller sesuai tab dan filter yang dipilih</div>
        </div>
        <div class="fin-tab-pills" style="margin-bottom:8px;">
          ${primaryTabs.map(([k, lbl, cnt]) => `
            <button type="button" class="fin-tab-pill ${_rbTab === k ? 'active' : ''}" onclick="Views.switchResellerBillingTab('${k}')">
              <span>${lbl}</span><span class="fin-tab-cnt">${cnt}</span>
            </button>
          `).join('')}
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px;">
          <button type="button" class="btn ${_rbTab === 'konsinyasi' ? 'btn-primary' : 'btn-ghost'} btn-sm" style="border-radius:99px;" onclick="Views.switchResellerBillingTab('konsinyasi')">🤝 Konsinyasi <span class="badge badge-warning inv-tag-xs">${counts.konsinyasi || 0}</span></button>
          <button type="button" class="btn ${_rbTab === 'transactions' ? 'btn-primary' : 'btn-ghost'} btn-sm" style="border-radius:99px;" onclick="Views.switchResellerBillingTab('transactions')">Reseller Transaksi <span class="badge badge-info inv-tag-xs">${counts.transactions || 0}</span></button>
        </div>

        ${_rbTab === 'transactions' ? `
          <div class="table-wrap">
            <table class="data-table">
              <thead>
                <tr>
                  <th>No. Transaksi &amp; Tanggal</th>
                  <th>Reseller &amp; Wilayah</th>
                  <th>Tipe &amp; Metode</th>
                  <th>Nominal</th>
                  <th>Saldo Sebelum → Sesudah</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
                ${txs.length ? txs.map(t => `
                  <tr>
                    <td>
                      <div class="mono" style="font-weight:800;color:var(--accent);">${esc(t.tx_no)}</div>
                      <div class="text-muted" style="font-size:11px;">${esc(String(t.created_at || '').slice(0, 16))}</div>
                    </td>
                    <td>
                      <div style="font-weight:700;">${esc(t.reseller_name)}</div>
                      <div class="text-muted" style="font-size:11px;">${esc(t.reseller_area || '-')} ${t.reference_code ? `• <span class="mono">${esc(t.reference_code)}</span>` : ''}</div>
                    </td>
                    <td>
                      <span class="badge badge-info" style="font-size:10.5px;">${esc(t.tx_type)}</span>
                      <div class="text-muted" style="font-size:11px;margin-top:2px;">${esc(t.payment_method || '-')}</div>
                    </td>
                    <td class="mono" style="font-weight:800;color:${t.direction === 'credit' ? 'var(--emerald)' : 'var(--accent)'};">${fmtRp(t.net_amount || 0)}</td>
                    <td class="mono" style="font-size:11.5px;">${fmtRp(t.balance_before || 0)} → <b>${fmtRp(t.balance_after || 0)}</b></td>
                    <td>
                      ${t.status === 'completed'
                        ? '<span class="badge badge-success">✓ Completed</span>'
                        : '<span class="badge badge-danger">⏳ Unpaid</span>'}
                    </td>
                  </tr>
                `).join('') : `<tr><td colspan="6" class="text-center text-muted" style="padding:36px;">Belum ada transaksi reseller.</td></tr>`}
              </tbody>
            </table>
          </div>
        ` : `
          <div class="table-wrap">
            <table class="data-table">
              <thead>
                <tr>
                  <th>NO. TAGIHAN</th>
                  <th>RESELLER / WILAYAH</th>
                  <th>TOTAL / SISA KASBON</th>
                  <th>JATUH TEMPO</th>
                  <th class="text-right">AKSI</th>
                </tr>
              </thead>
              <tbody>
                ${rows.length ? rows.map(r => {
                  const isPaid = r.status === 'paid' || Number(r.remaining_amount || 0) <= 0.01;
                  const days = Number(r.days_diff || 0);
                  let statusPill = '<span class="badge badge-danger">Belum Lunas</span>';
                  if (isPaid) statusPill = '<span class="badge badge-success">✓ Sudah Lunas</span>';
                  else if (r.is_overdue) statusPill = '<span class="badge badge-danger">Menunggak</span>';
                  else if (r.status === 'partial') statusPill = '<span class="badge badge-warning">Bayar Sebagian</span>';
                  else if (r.promised_date) statusPill = '<span class="badge badge-purple">Janji Bayar</span>';

                  let countdownChip = '';
                  if (!isPaid) {
                    if (days < 0) countdownChip = `<span class="badge badge-danger" style="font-size:10.5px;">⚠ Terlambat ${Math.abs(days)} hari</span>`;
                    else if (days === 0) countdownChip = '<span class="badge badge-warning" style="font-size:10.5px;">⏰ Jatuh Tempo Hari Ini</span>';
                    else countdownChip = `<span class="badge badge-success" style="font-size:10.5px;">📅 Sisa ${days} hari</span>`;
                  }

                  const waPhone = (r.effective_phone || '').replace(/\D+/g, '').replace(/^0/, '62');
                  const waMsg = `Halo ${r.reseller_name}, mengingatkan tagihan ${r.bill_no} (${r.package_name || 'Voucher Reseller'}) sisa ${fmtRp(r.remaining_amount)} jatuh tempo ${fmtIdDate(r.due_date)}. Terima kasih.`;

                  return `
                    <tr>
                      <td>
                        <div class="mono" style="font-weight:800;font-size:13px;cursor:pointer;color:var(--text-main);" onclick="Views.openResellerBillDetailModal(${r.id})">${esc(r.bill_no)}</div>
                        <div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:4px;">
                          ${statusPill}
                          ${r.bill_type === 'konsinyasi' ? '<span class="badge badge-info" style="font-size:10px;">🤝 Konsinyasi</span>' : ''}
                          ${r.bill_type === 'topup_credit' ? '<span class="badge badge-purple" style="font-size:10px;">💳 Isi Saldo Kasbon</span>' : ''}
                        </div>
                      </td>
                      <td>
                        <div style="font-weight:700;font-size:13.5px;">${esc(r.reseller_name)}</div>
                        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:3px;">
                          ${r.collector_name ? `<span class="badge badge-warning" style="font-size:10.5px;padding:1px 7px;">✍ ${esc(r.collector_name)}</span>` : ''}
                          ${r.effective_area ? `<span class="text-muted" style="font-size:11px;">📍 ${esc(r.effective_area)}</span>` : ''}
                        </div>
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-top:4px;font-size:11.5px;color:var(--text-muted);">
                          <span>${esc(r.effective_phone || '-')}</span>
                          ${waPhone ? `<button type="button" class="btn btn-ghost btn-sm" style="padding:1px 6px;font-size:10.5px;color:var(--emerald);" onclick="Views.quickSendWa(null, '${escJs(r.reseller_name)}', '${escJs(r.effective_phone)}', '${escJs(waMsg)}')">🟢 WA</button>` : ''}
                          ${r.batch_code ? `<span class="badge badge-muted mono" style="font-size:10px;padding:1px 6px;">📍 ${esc(r.batch_code)} (${r.voucher_count} vcr • terjual ${r.sold_vouchers || 0})</span>` : (r.voucher_count > 0 ? `<span class="badge badge-muted" style="font-size:10px;padding:1px 6px;">🎫 ${r.voucher_count} vcr</span>` : '')}
                        </div>
                      </td>
                      <td>
                        <div class="text-muted mono" style="font-size:12px;">Total: ${fmtRp(r.total_amount)}</div>
                        ${isPaid
                          ? `<div class="mono" style="font-weight:800;color:var(--emerald);margin-top:2px;">Lunas: ${fmtRp(r.paid_amount)}</div>`
                          : `<div class="mono" style="font-weight:800;font-size:13.5px;color:var(--primary,#4f46e5);margin-top:2px;">Sisa: ${fmtRp(r.remaining_amount)}</div>`}
                        ${!isPaid && Number(r.paid_amount || 0) > 0 ? `<div class="text-muted mono" style="font-size:10.5px;">Terbayar: ${fmtRp(r.paid_amount)}</div>` : ''}
                        ${!isPaid && Number(r.pending_amount || 0) > 0 ? `<div class="badge badge-warning mono" style="font-size:10px;margin-top:3px;cursor:pointer;" onclick="Views.reseller_settlements((document.getElementById('hubSubContent') || document.getElementById('viewContainer')), 'pending')">⏳ Menunggu Validasi: ${fmtRp(r.pending_amount)}</div>` : ''}
                      </td>
                      <td>
                        <div style="font-weight:700;font-size:13px;">${esc(fmtIdDate(r.due_date))}</div>
                        <div style="font-size:11px;color:var(--text-muted);margin-top:2px;">
                          Order: ${esc(fmtIdDate(r.order_date, true))}
                          ${r.order_date === todayIso ? ' <span class="badge badge-info" style="font-size:9.5px;padding:1px 5px;">Hari Ini</span>' : ''}
                        </div>
                        <div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:4px;">
                          ${countdownChip}
                          ${r.promised_date && !isPaid ? `<span class="badge badge-purple" style="font-size:10px;">🗓 Janji: ${esc(fmtIdDate(r.promised_date, true))}</span>` : ''}
                        </div>
                      </td>
                      <td class="text-right" style="white-space:nowrap;">
                        <div style="display:inline-flex;gap:5px;flex-wrap:wrap;justify-content:flex-end;">
                          ${!isPaid ? `<button type="button" class="btn btn-primary btn-sm" onclick="Views.openReceiveResellerPayModal(${r.id})">💰 Terima Uang</button>` : ''}
                          ${!isPaid ? `<button type="button" class="btn btn-ghost btn-sm" style="color:#d97706;border-color:rgba(245,158,11,0.38);" onclick="Views.openResellerPromiseModal(${r.id})">📅 Janji Bayar</button>` : `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.openResellerBillDetailModal(${r.id})">👁 Detail</button>`}
                          <a class="btn btn-ghost btn-sm" style="color:var(--emerald);border-color:rgba(16,185,129,0.35);" href="print.php?type=reseller_bill&id=${r.id}" target="_blank">🖨 Print</a>
                          ${(!isPaid && Number(r.paid_amount || 0) <= 0.01 && Number(r.pending_amount || 0) <= 0.01) ? `<button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteResellerBill(${r.id}, '${escJs(r.bill_no)}')">🗑 Hapus</button>` : ''}
                        </div>
                      </td>
                    </tr>
                  `;
                }).join('') : `<tr><td colspan="5" class="text-center text-muted" style="padding:36px;">Tidak ada tagihan kasbon reseller pada tab/filter ini.</td></tr>`}
              </tbody>
            </table>
          </div>
        `}
      </div>
    </div>
  `;
}

function switchResellerBillingTab(tab) {
  _rbTab = tab;
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) reseller_billing(el);
}

function applyResellerBillingFilters() {
  _rbFilters = {
    area: document.getElementById('rbAreaSel')?.value || 'all',
    due_from: document.getElementById('rbFromInp')?.value || '',
    due_to: document.getElementById('rbToInp')?.value || '',
    q: (document.getElementById('rbQueryInp')?.value || '').trim(),
  };
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) reseller_billing(el);
}

function resetResellerBillingFilters() {
  _rbFilters = { area: 'all', due_from: '', due_to: '', q: '' };
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) reseller_billing(el);
}

function openCreateResellerBillModal() {
  const defaultDue = new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10);
  openModal('➕ Buat Tagihan Kasbon / Konsinyasi Reseller', `
    <form id="rbCreateForm">
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Pilih Reseller / Agen *</label>
          <select id="rbCRSel" name="reseller_id" class="input" required>
            <option value="">-- Pilih Reseller --</option>
            ${_rbResellersCache.map(a => `<option value="${a.id}" data-name="${esc(a.name)}" data-phone="${esc(a.phone || '')}" data-area="${esc(a.area || '')}">${esc(a.name)} (${esc(a.code)} • Saldo ${fmtRp(a.balance || 0)})</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Jenis Tagihan *</label>
          <select name="bill_type" class="input">
            <option value="kasbon">⏳ Kasbon Voucher</option>
            <option value="konsinyasi">🤝 Konsinyasi Titip Jual</option>
            <option value="topup_credit">💳 Isi Saldo Kasbon (Top-up Tempo)</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Nominal Tagihan (Rp) *</label>
          <input type="number" name="total_amount" class="input mono" min="1000" step="500" required placeholder="25000">
        </div>
        <div class="form-group">
          <label class="form-label">Tanggal Jatuh Tempo *</label>
          <input type="date" name="due_date" class="input" value="${defaultDue}" required>
        </div>
        <div class="form-group">
          <label class="form-label">Nama Penagih / PIC</label>
          <input name="collector_name" class="input" value="${esc(window.App?.state?.user?.full_name || 'Admin')}">
        </div>
        <div class="form-group">
          <label class="form-label">Keterangan Paket / Deposit</label>
          <input name="package_name" class="input" value="Deposit / Voucher Reseller">
        </div>
        <div class="form-group">
          <label class="form-label">Wilayah / Area</label>
          <input id="rbCAreaInp" name="area" class="input" placeholder="Otomatis dari profil reseller">
        </div>
        <div class="form-group full">
          <label class="form-label">Catatan (Opsional)</label>
          <input name="notes" class="input" placeholder="Misal: Order voucher kasbon blok timur">
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Tagihan</button>
      </div>
    </form>
  `, 560);
  const sel = document.getElementById('rbCRSel');
  const areaInp = document.getElementById('rbCAreaInp');
  sel?.addEventListener('change', () => {
    const opt = sel.options[sel.selectedIndex];
    if (areaInp && opt?.dataset?.area) areaInp.value = opt.dataset.area;
  });
  document.getElementById('rbCreateForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    const opt = sel?.options[sel.selectedIndex];
    body.reseller_name = opt?.dataset?.name || '';
    body.reseller_phone = opt?.dataset?.phone || '';
    try {
      const res = await api('reseller_bill_create', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      window.App?.refreshNavBadges?.();
      navigate('reseller_billing');
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openReceiveResellerPayModal(billId) {
  const b = _rbRowsCache.find(x => Number(x.id) === Number(billId));
  if (!b) return;
  const rem = Number(b.remaining_amount || 0);
  const pend = Number(b.pending_amount || 0);
  const claimable = b.claimable_remaining !== undefined ? Number(b.claimable_remaining) : Math.max(0, rem - pend);
  if (claimable <= 0.01) {
    toast(`Tagihan ${b.bill_no} sudah memiliki setoran ${fmtRp(pend)} menunggu validasi di menu Pelunasan Reseller.`, 'warning');
    return;
  }
  const defAmt = Math.round(claimable * 100) / 100;
  const halfAmt = Math.round(claimable * 0.5);
  const quarterAmt = Math.round(claimable * 0.25);
  const loggedPic = window.App?.state?.user?.full_name || 'Admin';

  openModal(`💰 Terima Uang — ${esc(b.bill_no)}`, `
    <div style="padding:11px 13px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:14px;">
      <div style="font-weight:800;font-size:14px;">${esc(b.reseller_name)}</div>
      <div style="font-size:12px;color:var(--text-muted);margin-top:2px;">Total: ${fmtRp(b.total_amount)} • Terbayar: ${fmtRp(b.paid_amount)}${pend > 0 ? ` • Menunggu Validasi: <b style="color:var(--gold);">${fmtRp(pend)}</b>` : ''} • <b style="color:var(--accent);">Dapat Disetor: ${fmtRp(claimable)}</b></div>
    </div>
    <form id="rbPayForm">
      <input type="hidden" name="bill_id" value="${b.id}">
      <div class="form-grid">
        <div class="form-group full">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;flex-wrap:wrap;gap:6px;">
            <label class="form-label" style="margin:0;">Nominal Diterima (Rp) *</label>
            <div style="display:flex;gap:5px;flex-wrap:wrap;">
              <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" data-rbamt="${defAmt}">✓ Penuh (${fmtRp(claimable)})</button>
              ${claimable >= 2000 ? `<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" data-rbamt="${halfAmt}">50% Sebagian</button>` : ''}
              ${claimable >= 4000 ? `<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" data-rbamt="${quarterAmt}">25% Cicilan</button>` : ''}
              <button type="button" id="rbCustomPartialBtn" class="btn btn-ghost btn-sm inv-btn-xs" style="color:#b45309;border-color:rgba(217,119,6,0.35);">✏️ Isi Sebagian</button>
            </div>
          </div>
          <input id="rbPayAmt" type="number" name="amount" class="input mono" min="1" max="${claimable}" step="any" value="${defAmt}" placeholder="Masukkan nominal penuh atau bayar sebagian..." required>
        </div>
        <div class="form-group">
          <label class="form-label">Metode Pembayaran *</label>
          <select name="payment_method" class="input">
            <option value="Cash">💵 Cash / Tunai</option>
            <option value="Transfer Bank">🏦 Transfer Bank</option>
            <option value="QRIS">📱 QRIS</option>
            ${b.reseller_id ? '<option value="Saldo Deposit">💳 Potong Saldo Deposit Mitra</option>' : ''}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Nama Penagih / Penerima <span class="text-muted" style="font-size:10px;font-weight:600;">🔒 Sesuai Akun</span></label>
          <input name="collector_name" class="input" value="${esc(loggedPic)}" readonly style="background:var(--bg-elevated);color:var(--text-secondary);cursor:not-allowed;" title="Terkunci sesuai akun login">
        </div>
        <div class="form-group full">
          <label class="form-label">Catatan Setoran</label>
          <input id="rbPayNotes" name="notes" class="input" placeholder="Misal: Setor tunai ke kasir / bayar sebagian">
        </div>
        <div id="rbPayPreview" class="form-group full" style="padding:10px 12px;border-radius:10px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.24);margin-bottom:0;">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
            <span id="rbPayPreviewBadge" style="font-size:12px;font-weight:700;color:var(--emerald);">✓ LUNAS PENUH</span>
            <span id="rbPayPreviewRem" class="mono" style="font-size:12.5px;font-weight:800;white-space:nowrap;">Sisa Tagihan: Rp 0</span>
          </div>
          <div class="text-muted" style="font-size:11px;margin-top:4px;">⏳ Setoran otomatis masuk ke menu <b>Pelunasan Reseller</b> untuk divalidasi sebelum masuk Buku Kas Global.</div>
        </div>
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button id="rbPaySubmitBtn" type="submit" class="btn btn-primary">✓ Simpan Penerimaan</button>
      </div>
    </form>
  `, 560);

  const form = document.getElementById('rbPayForm');
  const amtEl = document.getElementById('rbPayAmt');
  const notesEl = document.getElementById('rbPayNotes');
  const prevBox = document.getElementById('rbPayPreview');
  const prevBadge = document.getElementById('rbPayPreviewBadge');
  const prevRem = document.getElementById('rbPayPreviewRem');
  const submitBtn = document.getElementById('rbPaySubmitBtn');

  const syncPayPreview = () => {
    const val = Math.max(0, Number(amtEl?.value || 0));
    const afterRem = Math.max(0, Math.round((claimable - val) * 100) / 100);
    const isOver = val > claimable + 0.01;
    const isFull = !isOver && val > 0 && afterRem <= 0.01;
    if (prevBox && prevBadge && prevRem) {
      if (isOver) {
        prevBox.style.background = 'rgba(244,63,94,0.08)';
        prevBox.style.borderColor = 'rgba(244,63,94,0.3)';
        prevBadge.style.color = 'var(--rose)';
        prevBadge.textContent = '⚠ Melebihi batas yang dapat disetor';
        prevRem.textContent = `Maks: ${fmtRp(claimable)}`;
      } else if (val <= 0) {
        prevBox.style.background = 'rgba(245,158,11,0.08)';
        prevBox.style.borderColor = 'rgba(245,158,11,0.3)';
        prevBadge.style.color = '#b45309';
        prevBadge.textContent = '⏳ Masukkan nominal setor';
        prevRem.textContent = `Sisa: ${fmtRp(claimable)}`;
      } else if (isFull) {
        prevBox.style.background = 'rgba(16,185,129,0.08)';
        prevBox.style.borderColor = 'rgba(16,185,129,0.24)';
        prevBadge.style.color = 'var(--emerald)';
        prevBadge.textContent = '✓ Akan LUNAS PENUH setelah divalidasi';
        prevRem.textContent = 'Sisa Tagihan: Rp 0';
      } else {
        prevBox.style.background = 'rgba(217,119,6,0.08)';
        prevBox.style.borderColor = 'rgba(217,119,6,0.28)';
        prevBadge.style.color = '#b45309';
        prevBadge.textContent = '⏳ BAYAR SEBAGIAN (Cicilan)';
        prevRem.textContent = `Sisa Setelah Ini: ${fmtRp(afterRem)}`;
      }
    }
    if (notesEl) {
      notesEl.placeholder = (!isFull && val > 0 && !isOver)
        ? `Misal: Bayar sebagian ${fmtRp(val)} via penagih`
        : 'Misal: Setor tunai ke kasir / pelunasan';
    }
    if (submitBtn) {
      submitBtn.textContent = (!isFull && val > 0 && !isOver)
        ? '✓ Simpan Bayar Sebagian'
        : '✓ Simpan Penerimaan';
    }
  };

  form?.querySelectorAll('[data-rbamt]').forEach(btn => {
    btn.addEventListener('click', () => {
      if (amtEl) {
        amtEl.value = btn.dataset.rbamt;
        syncPayPreview();
      }
    });
  });
  document.getElementById('rbCustomPartialBtn')?.addEventListener('click', () => {
    if (amtEl) {
      amtEl.value = '';
      amtEl.focus();
      syncPayPreview();
    }
  });
  amtEl?.addEventListener('input', syncPayPreview);
  syncPayPreview();

  form?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.bill_id = Number(body.bill_id);
    body.amount = Number(body.amount);
    if (!Number.isFinite(body.amount) || body.amount <= 0) {
      toast('Nominal diterima harus lebih besar dari Rp 0.', 'error');
      amtEl?.focus();
      return;
    }
    if (body.amount > claimable + 0.01) {
      toast(`Nominal (${fmtRp(body.amount)}) melebihi sisa dapat disetor (${fmtRp(claimable)}).`, 'error');
      amtEl?.focus();
      return;
    }
    body.validation_mode = 'pending';
    try {
      const res = await api('reseller_bill_receive', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      window.App?.refreshNavBadges?.();
      navigate('reseller_settlements');
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openResellerPromiseModal(billId) {
  const b = _rbRowsCache.find(x => Number(x.id) === Number(billId));
  if (!b) return;
  const defDate = b.promised_date || new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10);
  openModal(`📅 Janji Bayar — ${esc(b.bill_no)}`, `
    <form id="rbPromForm">
      <input type="hidden" name="bill_id" value="${b.id}">
      <div class="form-group">
        <label class="form-label">Tanggal Janji Bayar (Kosongkan untuk menghapus janji)</label>
        <input type="date" name="promised_date" class="input" value="${esc(defDate)}">
      </div>
      <div class="form-group">
        <label class="form-label">Catatan Janji Bayar</label>
        <input name="promise_note" class="input" value="${esc(b.promise_note || '')}" placeholder="Misal: Reseller janji transfer Jumat sore">
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Janji Bayar</button>
      </div>
    </form>
  `, 440);
  document.getElementById('rbPromForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.bill_id = Number(body.bill_id);
    try {
      const res = await api('reseller_bill_promise', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      navigate('reseller_billing');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function openResellerBillDetailModal(billId) {
  try {
    const res = await api('reseller_bill_detail', { params: { id: billId } });
    const b = res.data;
    const pays = b.payments || [];
    const billTypeLabel = b.bill_type === 'topup_credit'
      ? '💳 Isi Saldo Kasbon'
      : (b.bill_type === 'konsinyasi' ? '🤝 Konsinyasi' : '⏳ Kasbon Voucher');
    openModal(`🧾 Detail Tagihan ${esc(b.bill_no)}`, `
      <div style="padding:12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12.5px;">
        <div><b>${esc(b.reseller_name)}</b> (${esc(b.reseller_phone || '-')})</div>
        <div class="text-muted">Tipe: <b>${billTypeLabel}</b> • Penagih: <b>${esc(b.collector_name || '-')}</b>${b.due_date ? ` • Tempo: <b>${esc(fmtIdDate(b.due_date))}</b>` : ''}${b.batch_code ? ` • Batch: <span class="mono">${esc(b.batch_code)}</span>` : ''}</div>
        <div style="margin-top:6px;">Total: <b class="mono">${fmtRp(b.total_amount)}</b> • Terbayar: <b class="mono" style="color:var(--emerald);">${fmtRp(b.paid_amount)}</b> • Sisa: <b class="mono" style="color:var(--accent);">${fmtRp(Math.max(0, Number(b.total_amount) - Number(b.paid_amount)))}</b></div>
      </div>
      <div style="font-weight:700;font-size:12px;margin-bottom:6px;">Riwayat Penerimaan Uang (${pays.length})</div>
      ${pays.length ? `
        <div class="table-wrap"><table class="data-table">
          <thead><tr><th>No. Kwitansi</th><th>Tanggal</th><th>Metode</th><th>Penagih</th><th>Nominal</th></tr></thead>
          <tbody>
            ${pays.map(p => `<tr><td class="mono">${esc(p.payment_no)}</td><td>${esc(String(p.paid_at || '').slice(0, 16))}</td><td>${esc(p.payment_method)}</td><td>${esc(p.collector_name || '-')}</td><td class="mono" style="font-weight:700;color:var(--emerald);">${fmtRp(p.amount)}</td></tr>`).join('')}
          </tbody>
        </table></div>
      ` : '<div class="text-muted" style="font-size:12px;padding:8px 0;">Belum ada pembayaran diterima.</div>'}
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;">
        <a class="btn btn-primary btn-sm" href="print.php?type=reseller_bill&id=${b.id}" target="_blank">🖨 Print Kwitansi</a>
        <button type="button" class="btn btn-ghost btn-sm" onclick="App.closeModal()">Tutup</button>
      </div>
    `, 580);
  } catch (err) { toast(err.message, 'error'); }
}

async function deleteResellerBill(id, billNo) {
  const bill = _rbRowsCache.find(x => Number(x.id) === Number(id));
  const extraHint = bill?.bill_type === 'topup_credit'
    ? 'Catatan: tagihan Isi Saldo Kasbon yang dihapus juga akan menarik balik saldo deposit mitra (jika saldo belum terpakai).'
    : 'Catatan: jika terkait batch voucher kasbon yang belum terpakai, voucher tersebut juga akan dihapus.';
  if (!confirm(`Hapus tagihan ${billNo}?\n\n${extraHint}`)) return;
  try {
    const res = await api('reseller_bill_delete', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
    window.App?.refreshNavBadges?.();
    navigate('reseller_billing');
  } catch (err) { toast(err.message, 'error'); }
}

// =========================================================================
// PELUNASAN RESELLER (VALIDASI SETORAN KASBON & KONSINYASI -> BUKU KAS)
// =========================================================================
let _rsTab = 'pending';
let _rsFilters = { q: '', area: 'all', collector: 'all', method: 'all', bill_type: 'all', date_from: '', date_to: '' };
let _rsOpenBillsCache = [];
let _rsSelectedIds = new Set();

function fmtTimeWib(dt) {
  if (!dt || String(dt).length < 16) return '-';
  const hm = String(dt).slice(11, 16).replace(':', '.');
  return `${hm} WIB`;
}

async function reseller_settlements(el, forcedTab = null) {
  if (forcedTab) _rsTab = forcedTab;
  _rsSelectedIds = new Set();

  const res = await api('reseller_settlements', {
    params: {
      tab: _rsTab,
      q: _rsFilters.q,
      area: _rsFilters.area,
      collector: _rsFilters.collector,
      method: _rsFilters.method,
      bill_type: _rsFilters.bill_type,
      date_from: _rsFilters.date_from,
      date_to: _rsFilters.date_to,
    },
  });
  const d = res.data || {};
  const rows = d.rows || [];
  const s = d.summary || {};
  const tc = d.tab_counts || {};
  const areas = d.areas || [];
  const collectors = d.collectors || [];
  const methods = d.methods || [];
  _rsOpenBillsCache = d.open_bills || [];

  const setBadge = document.getElementById('badgeResellerSettlements');
  if (setBadge) {
    const pc = Number(s.pending_count || 0);
    setBadge.textContent = pc;
    setBadge.style.display = pc > 0 ? 'inline-flex' : 'none';
  }

  const hasFilter = Boolean(
    _rsFilters.q || _rsFilters.area !== 'all' || _rsFilters.collector !== 'all'
    || _rsFilters.method !== 'all' || _rsFilters.bill_type !== 'all'
    || _rsFilters.date_from || _rsFilters.date_to
  );

  const activeRsCnt = [
    Boolean(_rsFilters.q),
    _rsFilters.area !== 'all',
    _rsFilters.collector !== 'all',
    _rsFilters.method !== 'all',
    _rsFilters.bill_type !== 'all',
    Boolean(_rsFilters.date_from),
    Boolean(_rsFilters.date_to),
  ].filter(Boolean).length;
  const rsFilterOpen = isFinFilterOpen('rs');

  el.innerHTML = `
    <div class="fin-page">
      <div class="ex-kpi-row ex-kpi-4">
        <div class="ex-kpi-card ${_rsTab === 'pending' ? 'is-active' : ''}" style="--ex-accent:#f59e0b;" onclick="Views.switchResellerSettlementTab('pending')">
          <div>
            <div class="ex-kpi-lbl">MENUNGGU VALIDASI</div>
            <div class="ex-kpi-val" style="color:#d97706;">${fmtRp(s.pending_total || 0)}</div>
            <div class="ex-kpi-sub">${Number(s.pending_count || 0)} setoran · ${Number(s.pending_kasbon_count || 0)} · ${Number(s.pending_konsinyasi_count || 0)}</div>
          </div>
          ${_rsTab === 'pending' ? '<span class="badge badge-warning inv-tag-xs">Aktif</span>' : '<div class="ex-kpi-ico">⏳</div>'}
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#0284c7;">
          <div>
            <div class="ex-kpi-lbl">TERVALIDASI HARI INI</div>
            <div class="ex-kpi-val" style="color:#0284c7;">${fmtRp(s.validated_today_total || 0)}</div>
            <div class="ex-kpi-sub">${Number(s.validated_today_count || 0)} setoran masuk hari ini</div>
          </div>
          <div class="ex-kpi-ico">✓</div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#4f46e5;">
          <div>
            <div class="ex-kpi-lbl">TERVALIDASI BULAN INI</div>
            <div class="ex-kpi-val" style="color:#4f46e5;">${fmtRp(s.validated_month_total || 0)}</div>
            <div class="ex-kpi-sub">${Number(s.validated_month_count || 0)} setoran masuk bulan ini</div>
          </div>
          <div class="ex-kpi-ico">🗓</div>
        </div>
        <div class="ex-kpi-card ${_rsTab === 'validated' ? 'is-active' : ''}" style="--ex-accent:#10b981;" onclick="Views.switchResellerSettlementTab('validated')">
          <div>
            <div class="ex-kpi-lbl">TOTAL TERVALIDASI</div>
            <div class="ex-kpi-val" style="color:var(--emerald);">${fmtRp(s.validated_all_total || 0)}</div>
            <div class="ex-kpi-sub">${Number(s.validated_all_count || 0)} masuk kas · ${Number(s.validated_kasbon_count || 0)} · ${Number(s.validated_konsinyasi_count || 0)}</div>
          </div>
          ${_rsTab === 'validated' ? '<span class="badge badge-success inv-tag-xs">Aktif</span>' : '<div class="ex-kpi-ico">💰</div>'}
        </div>
      </div>

      <div class="ex-filter-bar">
        <div class="ex-search-wrap">
          <span class="ex-search-ico">🔍</span>
          <input id="rsQueryInp" type="text" class="input" value="${esc(_rsFilters.q)}" placeholder="Cari nama reseller, invoice, penagih..." onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyResellerSettlementFilters();}">
        </div>
        ${renderFinFilterToggle('rs', 'rsFilterPanel', 'rsFilterToggleBtn', 'rsQuickResetBtn', activeRsCnt, 'Views.resetResellerSettlementFilters()')}
        <button type="button" class="btn btn-sm" style="background:#0f172a;color:#fff;" onclick="Views.applyResellerSettlementFilters()">Terapkan</button>
        <button type="button" class="btn btn-emerald btn-sm" onclick="Views.openSubmitResellerSettlementModal()">+ Input Setoran</button>
      </div>

      <div id="rsFilterPanel" class="fin-filter-panel ${rsFilterOpen ? '' : 'is-hidden'}" style="margin-bottom:12px;">
        <div class="fin-filter-grid">
          <div>
            <label class="fin-filter-lbl">Wilayah / Area</label>
            <select id="rsAreaSel" class="input" onchange="Views.applyResellerSettlementFilters()">
              <option value="all" ${_rsFilters.area === 'all' ? 'selected' : ''}>Semua Wilayah</option>
              ${areas.map(a => `<option value="${esc(a)}" ${_rsFilters.area === a ? 'selected' : ''}>${esc(a)}</option>`).join('')}
            </select>
          </div>
          <div>
            <label class="fin-filter-lbl">Petugas Penagih</label>
            <select id="rsCollectorSel" class="input" onchange="Views.applyResellerSettlementFilters()">
              <option value="all" ${_rsFilters.collector === 'all' ? 'selected' : ''}>Semua Petugas Penagih</option>
              ${collectors.map(c => `<option value="${esc(c)}" ${_rsFilters.collector === c ? 'selected' : ''}>${esc(c)}</option>`).join('')}
            </select>
          </div>
          <div>
            <label class="fin-filter-lbl">Metode Bayar</label>
            <select id="rsMethodSel" class="input" onchange="Views.applyResellerSettlementFilters()">
              <option value="all" ${_rsFilters.method === 'all' ? 'selected' : ''}>Semua Metode</option>
              ${methods.map(m => `<option value="${esc(m)}" ${_rsFilters.method === m ? 'selected' : ''}>${esc(m)}</option>`).join('')}
            </select>
          </div>
          <div>
            <label class="fin-filter-lbl">Jenis Setoran</label>
            <select id="rsBillTypeSel" class="input" onchange="Views.applyResellerSettlementFilters()">
              <option value="all" ${_rsFilters.bill_type === 'all' ? 'selected' : ''}>Semua Jenis</option>
              <option value="kasbon" ${_rsFilters.bill_type === 'kasbon' ? 'selected' : ''}>⏳ Kasbon Voucher</option>
              <option value="konsinyasi" ${_rsFilters.bill_type === 'konsinyasi' ? 'selected' : ''}>🤝 Konsinyasi</option>
              <option value="topup_credit" ${_rsFilters.bill_type === 'topup_credit' ? 'selected' : ''}>💳 Isi Saldo Kasbon</option>
            </select>
          </div>
          <div>
            <label class="fin-filter-lbl">Dari Tanggal</label>
            <input id="rsFromInp" type="date" class="input mono" value="${esc(_rsFilters.date_from)}" onchange="Views.applyResellerSettlementFilters()">
          </div>
          <div>
            <label class="fin-filter-lbl">Sampai Dengan</label>
            <input id="rsToInp" type="date" class="input mono" value="${esc(_rsFilters.date_to)}" onchange="Views.applyResellerSettlementFilters()">
          </div>
        </div>
        <div style="display:flex;justify-content:flex-end;gap:6px;">
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyResellerSettlementFilters()">Terapkan</button>
          ${hasFilter ? '<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetResellerSettlementFilters()" title="Reset Filter">↺ Reset</button>' : ''}
        </div>
      </div>

      <!-- VALIDATION QUEUE TABLE CARD -->
      <div class="card" style="padding:14px 16px;">
        <div class="card-header" style="margin-bottom:10px;align-items:center;flex-wrap:wrap;gap:10px;">
          <div>
            <h3 class="card-title" style="margin:0;">Validasi Setoran Reseller (Kasbon &amp; Konsinyasi)</h3>
            <div class="card-subtitle">Verifikasi setoran kasbon &amp; titip jual sebelum masuk ke Buku Kas Umum</div>
          </div>
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <button id="rsBatchValidateBtn" type="button" class="btn btn-emerald btn-sm" style="display:none;" onclick="Views.validateBatchResellerSettlements()">✓ Validasi Terpilih (<span id="rsBatchCnt">0</span>)</button>
            <div class="ex-card-tabs">
              <button type="button" class="ex-card-tab-btn ${_rsTab === 'pending' ? 'is-active' : ''}" onclick="Views.switchResellerSettlementTab('pending')">Menunggu Validasi <span class="ex-ch-cnt">${tc.pending ?? 0}</span></button>
              <button type="button" class="ex-card-tab-btn ${_rsTab === 'validated' ? 'is-active' : ''}" onclick="Views.switchResellerSettlementTab('validated')">Sudah Tervalidasi <span class="ex-ch-cnt">${tc.validated ?? 0}</span></button>
              ${(tc.cancelled || 0) > 0 || _rsTab === 'cancelled' ? `<button type="button" class="ex-card-tab-btn ${_rsTab === 'cancelled' ? 'is-active' : ''}" onclick="Views.switchResellerSettlementTab('cancelled')">Dibatalkan <span class="ex-ch-cnt">${tc.cancelled ?? 0}</span></button>` : ''}
            </div>
          </div>
        </div>

        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                ${_rsTab === 'pending' && rows.length ? '<th style="width:32px;"><input type="checkbox" id="rsChkAll" onchange="Views.toggleSelectAllSettlements(this.checked)"></th>' : ''}
                <th>TANGGAL TERIMA</th>
                <th>RESELLER / INVOICE</th>
                <th>PENAGIH &amp; METODE</th>
                <th>RINCIAN PEMBAYARAN</th>
                <th class="text-right">AKSI</th>
              </tr>
            </thead>
            <tbody>
              ${rows.length ? rows.map(r => {
                const isPend = r.validation_status === 'pending';
                const isCanc = r.validation_status === 'cancelled';
                const isKons = r.bill_type === 'konsinyasi';
                const isTopupKasbon = r.bill_type === 'topup_credit';
                const btBadgeCls = isKons ? 'badge-warning' : (isTopupKasbon ? 'badge-purple' : 'badge-info');
                const btBadgeLbl = isKons ? '🤝 Konsinyasi' : (isTopupKasbon ? '💳 Isi Saldo Kasbon' : '⏳ Kasbon');
                const initials = String(r.effective_collector || 'A').trim().charAt(0).toUpperCase();
                const waPhone = (r.effective_phone || '').replace(/\D+/g, '').replace(/^0/, '62');
                const waMsg = `Halo ${r.reseller_name}, setoran ${r.payment_no} untuk ${r.bill_no} sebesar ${fmtRp(r.amount)} ${isPend ? 'sedang diverifikasi admin' : 'telah divalidasi masuk kas'}. Terima kasih.`;
                const refLine = r.batch_code
                  ? `REF: <span class="mono">${esc(r.batch_code)}</span> • ${r.batch_sold_count > 0 ? `${r.batch_sold_count}/${r.batch_total_vouchers} terjual` : `${r.voucher_count} vch`}`
                  : `REF: <span class="mono">${esc(r.bill_no)}</span>${r.package_name ? ` • ${esc(r.package_name)}` : ''}`;

                return `
                  <tr>
                    ${_rsTab === 'pending' ? `<td><input type="checkbox" class="rs-row-chk" value="${r.id}" onchange="Views.updateSettlementSelection()"></td>` : ''}
                    <td style="white-space:nowrap;">
                      <div style="font-weight:700;font-size:13px;">${esc(fmtIdDate(r.paid_at))}</div>
                      <div class="mono text-muted" style="font-size:11px;">${esc(fmtTimeWib(r.paid_at))}</div>
                    </td>
                    <td>
                      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                        <b style="font-size:13.5px;cursor:pointer;" onclick="Views.openResellerBillDetailModal(${r.bill_id})">${esc(r.reseller_name)}</b>
                        <span class="badge ${btBadgeCls}" style="font-size:10px;padding:1.5px 7px;">${btBadgeLbl}</span>
                      </div>
                      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:3px;font-size:11.5px;">
                        <span class="mono" style="color:var(--primary,#4f46e5);font-weight:700;">${esc(r.reseller_code || r.bill_no)}</span>
                        ${r.effective_phone ? `<span class="text-muted">(${esc(r.effective_phone)})</span>` : ''}
                        ${waPhone ? `<button type="button" class="btn btn-ghost btn-sm" style="padding:1px 6px;font-size:10px;color:var(--emerald);" onclick="Views.quickSendWa(null, '${escJs(r.reseller_name)}', '${escJs(r.effective_phone)}', '${escJs(waMsg)}')">🟢 WA</button>` : ''}
                      </div>
                      <div class="text-muted" style="font-size:11px;margin-top:2px;">${refLine}</div>
                    </td>
                    <td>
                      <div style="display:flex;align-items:center;gap:7px;">
                        <span style="width:22px;height:22px;border-radius:50%;background:var(--accent-soft);color:var(--accent);font-weight:800;font-size:11px;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;">${esc(initials)}</span>
                        <span style="font-weight:600;font-size:12.5px;">${esc(r.effective_collector)}</span>
                      </div>
                      <div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:4px;">
                        <span class="badge badge-info" style="font-size:10px;">${esc(r.payment_method || 'Cash')}</span>
                        <span class="badge ${r.will_settle_bill ? 'badge-success' : 'badge-warning'}" style="font-size:10px;">${r.will_settle_bill ? '✓ Lunas' : 'Cicilan'}</span>
                      </div>
                    </td>
                    <td>
                      <div style="display:flex;align-items:center;gap:6px;">
                        <span class="badge badge-success" style="font-size:9.5px;padding:1px 6px;">SETOR</span>
                        <b class="mono" style="font-size:13.5px;color:var(--emerald);">${fmtRp(r.amount)}</b>
                      </div>
                      <div style="font-size:11px;margin-top:3px;">
                        ${r.will_settle_bill
                          ? '<span style="color:var(--emerald);font-weight:600;">✓ Lunas Wajib Setor</span>'
                          : `<span style="color:var(--gold);font-weight:600;">Sisa Tagihan: ${fmtRp(r.remaining_after_validate || 0)}</span>`}
                        ${r.notes ? ` <span class="text-muted">• ${esc(r.notes)}</span>` : ''}
                      </div>
                      ${isCanc && r.cancel_reason ? `<div style="font-size:10.5px;color:var(--rose);margin-top:2px;">Alasan: ${esc(r.cancel_reason)}</div>` : ''}
                    </td>
                    <td class="text-right" style="white-space:nowrap;">
                      ${isPend ? `
                        <div style="display:inline-flex;gap:6px;">
                          <button type="button" class="btn btn-emerald btn-sm" onclick="Views.validateResellerSettlement(${r.id}, '${escJs(r.reseller_name)}', ${Number(r.amount || 0)})">✓ Validasi</button>
                          <button type="button" class="btn btn-danger btn-sm" onclick="Views.openCancelResellerSettlementModal(${r.id}, '${escJs(r.payment_no)}', '${escJs(r.reseller_name)}', ${Number(r.amount || 0)})">✕ Cancel</button>
                        </div>
                      ` : (!isCanc ? `
                        <div style="display:inline-flex;flex-direction:column;align-items:flex-end;gap:4px;">
                          <div style="display:inline-flex;gap:5px;align-items:center;">
                            <span class="badge badge-success" style="font-size:10px;">✓ Masuk Kas</span>
                            <a class="btn btn-ghost btn-sm" style="padding:2px 8px;font-size:11px;" href="print.php?type=reseller_bill&id=${r.bill_id}" target="_blank">🖨 Kuitansi</a>
                          </div>
                          ${r.validated_by ? `<span class="text-muted" style="font-size:10px;">Oleh ${esc(r.validated_by)}</span>` : ''}
                        </div>
                      ` : `
                        <div>
                          <span class="badge badge-danger" style="font-size:10px;">✕ Dibatalkan</span>
                          ${r.cancelled_by ? `<div class="text-muted" style="font-size:10px;margin-top:2px;">Oleh ${esc(r.cancelled_by)}</div>` : ''}
                        </div>
                      `)}
                    </td>
                  </tr>`;
              }).join('') : `<tr><td colspan="${_rsTab === 'pending' ? 6 : 5}" class="text-center text-muted" style="padding:36px;">Tidak ada data setoran reseller pada tab &amp; filter ini.</td></tr>`}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  `;
}

function switchResellerSettlementTab(tab) {
  _rsTab = tab;
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) reseller_settlements(el);
}

function applyResellerSettlementFilters() {
  _rsFilters = {
    q: (document.getElementById('rsQueryInp')?.value || '').trim(),
    area: document.getElementById('rsAreaSel')?.value || 'all',
    collector: document.getElementById('rsCollectorSel')?.value || 'all',
    method: document.getElementById('rsMethodSel')?.value || 'all',
    bill_type: document.getElementById('rsBillTypeSel')?.value || 'all',
    date_from: document.getElementById('rsFromInp')?.value || '',
    date_to: document.getElementById('rsToInp')?.value || '',
  };
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) reseller_settlements(el);
}

function resetResellerSettlementFilters() {
  _rsFilters = { q: '', area: 'all', collector: 'all', method: 'all', bill_type: 'all', date_from: '', date_to: '' };
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) reseller_settlements(el);
}

function toggleSelectAllSettlements(checked) {
  document.querySelectorAll('.rs-row-chk').forEach(chk => { chk.checked = !!checked; });
  updateSettlementSelection();
}

function updateSettlementSelection() {
  _rsSelectedIds = new Set();
  document.querySelectorAll('.rs-row-chk:checked').forEach(chk => _rsSelectedIds.add(Number(chk.value)));
  const btn = document.getElementById('rsBatchValidateBtn');
  const cntEl = document.getElementById('rsBatchCnt');
  if (btn && cntEl) {
    cntEl.textContent = _rsSelectedIds.size;
    btn.style.display = _rsSelectedIds.size > 0 ? 'inline-flex' : 'none';
  }
}

async function validateResellerSettlement(paymentId, resellerName, amount) {
  if (!confirm(`Validasi setoran dari ${resellerName} sebesar ${fmtRp(amount)}?\n\nDana akan dicatat masuk ke Buku Kas Umum dan tagihan reseller akan diperbarui.`)) return;
  try {
    const res = await api('reseller_settlement_validate', { method: 'POST', body: { payment_id: paymentId } });
    toast(res.message, 'success');
    const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (el) reseller_settlements(el);
  } catch (err) { toast(err.message, 'error'); }
}

async function validateBatchResellerSettlements() {
  const ids = Array.from(_rsSelectedIds);
  if (!ids.length) return;
  if (!confirm(`Validasi ${ids.length} setoran reseller terpilih sekaligus?\n\nSemua setoran akan masuk ke Buku Kas Umum.`)) return;
  try {
    const res = await api('reseller_settlement_validate_batch', { method: 'POST', body: { ids } });
    toast(res.message, 'success');
    const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (el) reseller_settlements(el);
  } catch (err) { toast(err.message, 'error'); }
}

function openCancelResellerSettlementModal(paymentId, payNo, resellerName, amount) {
  openModal(`✕ Batalkan Setoran — ${esc(payNo)}`, `
    <div style="padding:10px 12px;border-radius:10px;background:rgba(244,63,94,0.08);border:1px solid rgba(244,63,94,0.3);margin-bottom:12px;font-size:12.5px;">
      <b>${esc(resellerName)}</b> • Nominal Setoran: <b class="mono">${fmtRp(amount)}</b><br>
      <span class="text-muted">Setoran yang dibatalkan tidak masuk ke Buku Kas Umum dan tagihan reseller tetap terbuka.</span>
    </div>
    <form id="rsCancelForm">
      <input type="hidden" name="payment_id" value="${paymentId}">
      <div class="form-group">
        <label class="form-label">Alasan Pembatalan *</label>
        <input class="input" name="reason" required placeholder="Misal: Salah input nominal / bukti transfer belum masuk mutasi" value="Salah input / dana belum diterima di kas">
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Tutup</button>
        <button type="submit" class="btn btn-danger">✕ Konfirmasi Batalkan</button>
      </div>
    </form>
  `, 460);
  document.getElementById('rsCancelForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.payment_id = Number(body.payment_id);
    try {
      const res = await api('reseller_settlement_cancel', { method: 'POST', body });
      closeModal();
      toast(res.message, 'warning');
      const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
      if (el) reseller_settlements(el);
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openSubmitResellerSettlementModal() {
  if (!_rsOpenBillsCache.length) {
    toast('Tidak ada tagihan kasbon / konsinyasi reseller yang masih memiliki sisa tagihan.', 'info');
    return;
  }
  const first = _rsOpenBillsCache[0];
  const defRem = Math.round(Number(first.claimable_remaining ?? first.remaining_amount ?? 0) * 100) / 100;
  const loggedPic = window.App?.state?.user?.full_name || 'Admin';
  openModal('💳 Input Setoran Reseller (Kasbon & Konsinyasi)', `
    <form id="rsSubmitForm">
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Pilih Tagihan Reseller *</label>
          <select id="rsSubmitBillSel" name="bill_id" class="input" required>
            ${_rsOpenBillsCache.map(b => {
              const cr = Number(b.claimable_remaining ?? b.remaining_amount ?? 0);
              const btText = b.bill_type === 'konsinyasi' ? 'Konsinyasi' : (b.bill_type === 'topup_credit' ? 'Isi Saldo Kasbon' : 'Kasbon');
              return `<option value="${b.id}" data-rem="${cr}" data-hasres="${b.reseller_id ? '1' : '0'}">${esc(b.reseller_name)} — ${esc(b.bill_no)} (${btText} • Sisa ${fmtRp(cr)})</option>`;
            }).join('')}
          </select>
        </div>
        <div class="form-group full">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;flex-wrap:wrap;gap:6px;">
            <label class="form-label" style="margin:0;">Nominal Setoran (Rp) *</label>
            <div style="display:flex;gap:5px;flex-wrap:wrap;">
              <button type="button" id="rsPresetFullBtn" class="btn btn-ghost btn-sm inv-btn-xs">✓ Penuh</button>
              <button type="button" id="rsPresetHalfBtn" class="btn btn-ghost btn-sm inv-btn-xs">50% Sebagian</button>
            </div>
          </div>
          <input id="rsSubmitAmt" type="number" name="amount" class="input mono" min="1" max="${defRem}" step="any" value="${defRem}" required>
        </div>
        <div class="form-group">
          <label class="form-label">Metode Pembayaran *</label>
          <select id="rsSubmitMethodSel" name="payment_method" class="input">
            <option value="Cash">💵 Cash / Tunai</option>
            <option value="Transfer Bank">🏦 Transfer Bank</option>
            <option value="QRIS">📱 QRIS</option>
            <option value="Saldo Deposit" ${first.reseller_id ? '' : 'disabled'}>💳 Potong Saldo Deposit</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Petugas Penagih / Penerima <span class="text-muted" style="font-size:10px;font-weight:600;">🔒 Sesuai Akun</span></label>
          <input id="rsSubmitCol" name="collector_name" class="input" value="${esc(loggedPic)}" readonly style="background:var(--bg-elevated);color:var(--text-secondary);cursor:not-allowed;" title="Terkunci sesuai akun login">
        </div>
        <div class="form-group full">
          <label class="form-label">Catatan Setoran</label>
          <input name="notes" class="input" placeholder="Misal: Setor tunai atau bayar sebagian kasbon / konsinyasi">
        </div>
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">✓ Simpan Setoran</button>
      </div>
    </form>
  `, 560);

  const bSel = document.getElementById('rsSubmitBillSel');
  const aInp = document.getElementById('rsSubmitAmt');
  const mSel = document.getElementById('rsSubmitMethodSel');
  const getCurRem = () => Number(bSel?.options?.[bSel.selectedIndex]?.dataset?.rem || 0);
  const syncRsBill = () => {
    const opt = bSel?.options?.[bSel.selectedIndex];
    const r = Math.round(Number(opt?.dataset?.rem || 0) * 100) / 100;
    if (aInp) { aInp.value = r; aInp.max = r; }
    const depOpt = mSel?.querySelector('option[value="Saldo Deposit"]');
    if (depOpt) {
      const hasRes = opt?.dataset?.hasres === '1';
      depOpt.disabled = !hasRes;
      if (!hasRes && mSel.value === 'Saldo Deposit') mSel.value = 'Cash';
    }
  };
  bSel?.addEventListener('change', syncRsBill);
  document.getElementById('rsPresetFullBtn')?.addEventListener('click', () => { if (aInp) aInp.value = Math.round(getCurRem() * 100) / 100; });
  document.getElementById('rsPresetHalfBtn')?.addEventListener('click', () => { if (aInp) aInp.value = Math.max(1, Math.round(getCurRem() * 0.5)); });

  document.getElementById('rsSubmitForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.bill_id = Number(body.bill_id);
    body.amount = Number(body.amount);
    const maxR = getCurRem();
    if (!Number.isFinite(body.amount) || body.amount <= 0 || body.amount > maxR + 0.01) {
      toast(`Nominal setoran harus antara Rp 1 s/d ${fmtRp(maxR)}.`, 'error');
      return;
    }
    body.validation_mode = 'pending';
    try {
      const res = await api('reseller_bill_receive', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      window.App?.refreshNavBadges?.();
      const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
      if (el) reseller_settlements(el, 'pending');
    } catch (err) { toast(err.message, 'error'); }
  });
}

export const exportsMap = {
  reseller_billing,
  switchResellerBillingTab,
  applyResellerBillingFilters,
  resetResellerBillingFilters,
  openCreateResellerBillModal,
  openReceiveResellerPayModal,
  openResellerPromiseModal,
  openResellerBillDetailModal,
  deleteResellerBill,
  reseller_settlements,
  switchResellerSettlementTab,
  applyResellerSettlementFilters,
  resetResellerSettlementFilters,
  toggleSelectAllSettlements,
  updateSettlementSelection,
  validateResellerSettlement,
  validateBatchResellerSettlements,
  openCancelResellerSettlementModal,
  openSubmitResellerSettlementModal,
};
