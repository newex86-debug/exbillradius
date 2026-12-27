/**
 * VizBill â€” Penagihan Reseller Voucher (Kasbon, Konsinyasi, Janji Bayar & Penerimaan Setoran)
 */
import { api, fmtRp, esc, escJs, toast, openModal, closeModal, navigate, renderExecutiveTiles, EXEC_ICONS } from './shared.js?v=10.69';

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
    ['today', 'â€¢ Isi Saldo Hari Ini', counts.today || 0, 'info'],
    ['upcoming', 'â€¢ Berjalan / H-1', counts.upcoming || 0, 'sky'],
    ['due_today', 'â€¢ Jatuh Tempo', counts.due_today || 0, 'amber'],
    ['overdue', 'â€¢ Menunggak', counts.overdue || 0, 'rose'],
    ['partial', 'Bayar Sebagian', counts.partial || 0, 'muted'],
    ['promised', 'Janji Bayar', counts.promised || 0, 'muted'],
    ['paid', 'Sudah Lunas', counts.paid || 0, 'muted'],
  ];

  el.innerHTML = `
    <div style="display:flex;flex-direction:column;gap:14px;">
      <!-- Top Filter Bar -->
      <div class="card" style="padding:14px 16px;">
        <div style="display:grid;grid-template-columns:1.1fr 0.9fr 0.9fr 1.3fr auto;gap:10px;align-items:end;">
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">WILAYAH / AREA RESELLER</label>
            <select id="rbAreaSel" class="input" onchange="Views.applyResellerBillingFilters()">
              <option value="all" ${_rbFilters.area === 'all' ? 'selected' : ''}>Semua Wilayah / Area</option>
              ${areas.map(a => `<option value="${esc(a)}" ${_rbFilters.area === a ? 'selected' : ''}>${esc(a)}</option>`).join('')}
            </select>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">JATUH TEMPO DARI</label>
            <input type="date" id="rbFromInp" class="input" value="${esc(_rbFilters.due_from)}" onchange="Views.applyResellerBillingFilters()">
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">SAMPAI DENGAN</label>
            <input type="date" id="rbToInp" class="input" value="${esc(_rbFilters.due_to)}" onchange="Views.applyResellerBillingFilters()">
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">PENCARIAN CEPAT</label>
            <input type="text" id="rbQueryInp" class="input" value="${esc(_rbFilters.q)}" placeholder="ðŸ” Cari reseller, telepon, invoice..." onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyResellerBillingFilters();}">
          </div>
          <div style="display:flex;gap:7px;flex-wrap:wrap;justify-content:flex-end;">
            <button type="button" class="btn btn-emerald btn-sm" onclick="Views.openCreateResellerBillModal()">+ Tagihan</button>
            <a class="btn btn-primary btn-sm" href="${esc(buildPrintQuery(false))}" target="_blank">ðŸ–¨ Print Penagihan</a>
            <a class="btn btn-ghost btn-sm" style="color:var(--rose);border-color:rgba(244,63,94,0.35);" href="${esc(buildPrintQuery(true))}" target="_blank">ðŸ“„ PDF</a>
          </div>
        </div>
        ${(_rbFilters.area !== 'all' || _rbFilters.due_from || _rbFilters.due_to || _rbFilters.q) ? `
          <div style="display:flex;justify-content:space-between;align-items:center;margin-top:10px;padding-top:8px;border-top:1px dashed var(--border);font-size:11.5px;">
            <span class="text-muted">Filter aktif â€¢ Sisa Kasbon Terbuka: <b class="mono" style="color:var(--gold);">${fmtRp(summary.unpaid_total || 0)}</b> â€¢ Tertagih Hari Ini: <b class="mono" style="color:var(--emerald);">${fmtRp(summary.collected_today || 0)}</b></span>
            <button type="button" class="btn btn-ghost btn-sm" style="padding:2px 9px;font-size:11px;" onclick="Views.resetResellerBillingFilters()">â†º Reset Filter</button>
          </div>
        ` : ''}
      </div>

      <!-- Main Table Card -->
      <div class="card">
        <div class="card-header" style="margin-bottom:10px;">
          <div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <h3 class="card-title" style="margin:0;">Daftar Tagihan Kasbon Reseller</h3>
              <span class="badge badge-info" style="font-size:11px;">${esc(TAB_LABELS[_rbTab] || 'Semua')}</span>
            </div>
            <div class="card-subtitle">Menampilkan kasbon deposit voucher reseller sesuai tab dan filter yang dipilih â€¢ Tertagih Hari Ini: <b class="mono" style="color:var(--emerald);">${fmtRp(summary.collected_today || 0)}</b></div>
          </div>
          <div style="text-align:right;">
            <div style="font-size:11px;color:var(--text-muted);">Total Piutang Aktif</div>
            <div class="mono" style="font-size:16px;font-weight:900;color:var(--accent);">${fmtRp(summary.unpaid_total || 0)}</div>
          </div>
        </div>

        <!-- Primary & Secondary Pill Tabs -->
        <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px;">
          <div style="display:flex;gap:6px;flex-wrap:wrap;padding:6px;border-radius:12px;background:var(--bg-elevated);border:1px solid var(--border);">
            ${primaryTabs.map(([k, lbl, cnt]) => {
              const active = _rbTab === k;
              return `
                <button type="button"
                  onclick="Views.switchResellerBillingTab('${k}')"
                  style="display:inline-flex;align-items:center;gap:6px;padding:6px 11px;border-radius:9px;border:0;cursor:pointer;font-size:12px;font-weight:${active ? '800' : '600'};transition:all .15s;${active ? 'background:var(--primary,#4f46e5);color:#fff;box-shadow:0 3px 10px rgba(79,70,229,0.28);' : 'background:transparent;color:var(--text-main);'}">
                  <span>${lbl}</span>
                  <span style="padding:1px 6px;border-radius:99px;font-size:10.5px;font-weight:800;${active ? 'background:rgba(255,255,255,0.24);color:#fff;' : 'background:rgba(148,163,184,0.16);color:var(--text-muted);'}">${cnt}</span>
                </button>
              `;
            }).join('')}
          </div>

          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="button"
              onclick="Views.switchResellerBillingTab('konsinyasi')"
              style="display:inline-flex;align-items:center;gap:7px;padding:6px 13px;border-radius:10px;cursor:pointer;font-size:12px;font-weight:700;border:1.5px solid ${_rbTab === 'konsinyasi' ? '#d97706' : 'rgba(245,158,11,0.4)'};background:${_rbTab === 'konsinyasi' ? 'rgba(245,158,11,0.22)' : 'rgba(245,158,11,0.09)'};color:#b45309;">
              <span>ðŸ¤ Konsinyasi</span>
              <span class="mono" style="background:rgba(245,158,11,0.22);padding:1px 7px;border-radius:99px;font-size:11px;">${counts.konsinyasi || 0}</span>
            </button>
            <button type="button"
              onclick="Views.switchResellerBillingTab('transactions')"
              style="display:inline-flex;align-items:center;gap:7px;padding:6px 13px;border-radius:10px;cursor:pointer;font-size:12px;font-weight:700;border:1.5px solid ${_rbTab === 'transactions' ? '#4f46e5' : 'rgba(99,102,241,0.35)'};background:${_rbTab === 'transactions' ? 'rgba(99,102,241,0.2)' : 'rgba(99,102,241,0.08)'};color:#4f46e5;">
              <span>ðŸ’³ Reseller Transaksi</span>
              <span class="mono" style="background:rgba(99,102,241,0.18);padding:1px 7px;border-radius:99px;font-size:11px;">${counts.transactions || 0}</span>
            </button>
          </div>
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
                  <th>Saldo Sebelum â†’ Sesudah</th>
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
                      <div class="text-muted" style="font-size:11px;">${esc(t.reseller_area || '-')} ${t.reference_code ? `â€¢ <span class="mono">${esc(t.reference_code)}</span>` : ''}</div>
                    </td>
                    <td>
                      <span class="badge badge-info" style="font-size:10.5px;">${esc(t.tx_type)}</span>
                      <div class="text-muted" style="font-size:11px;margin-top:2px;">${esc(t.payment_method || '-')}</div>
                    </td>
                    <td class="mono" style="font-weight:800;color:${t.direction === 'credit' ? 'var(--emerald)' : 'var(--accent)'};">${fmtRp(t.net_amount || 0)}</td>
                    <td class="mono" style="font-size:11.5px;">${fmtRp(t.balance_before || 0)} â†’ <b>${fmtRp(t.balance_after || 0)}</b></td>
                    <td>
                      ${t.status === 'completed'
                        ? '<span class="badge badge-success">âœ“ Completed</span>'
                        : '<span class="badge badge-danger">â³ Unpaid</span>'}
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
                  if (isPaid) statusPill = '<span class="badge badge-success">âœ“ Sudah Lunas</span>';
                  else if (r.is_overdue) statusPill = '<span class="badge badge-danger">Menunggak</span>';
                  else if (r.status === 'partial') statusPill = '<span class="badge badge-warning">Bayar Sebagian</span>';
                  else if (r.promised_date) statusPill = '<span class="badge badge-purple">Janji Bayar</span>';

                  let countdownChip = '';
                  if (!isPaid) {
                    if (days < 0) countdownChip = `<span class="badge badge-danger" style="font-size:10.5px;">âš  Terlambat ${Math.abs(days)} hari</span>`;
                    else if (days === 0) countdownChip = '<span class="badge badge-warning" style="font-size:10.5px;">â° Jatuh Tempo Hari Ini</span>';
                    else countdownChip = `<span class="badge badge-success" style="font-size:10.5px;">ðŸ“… Sisa ${days} hari</span>`;
                  }

                  const waPhone = (r.effective_phone || '').replace(/\D+/g, '').replace(/^0/, '62');
                  const waMsg = `Halo ${r.reseller_name}, mengingatkan tagihan ${r.bill_no} (${r.package_name || 'Voucher Reseller'}) sisa ${fmtRp(r.remaining_amount)} jatuh tempo ${fmtIdDate(r.due_date)}. Terima kasih.`;

                  return `
                    <tr>
                      <td>
                        <div class="mono" style="font-weight:800;font-size:13px;cursor:pointer;color:var(--text-main);" onclick="Views.openResellerBillDetailModal(${r.id})">${esc(r.bill_no)}</div>
                        <div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:4px;">
                          ${statusPill}
                          ${r.bill_type === 'konsinyasi' ? '<span class="badge badge-info" style="font-size:10px;">ðŸ¤ Konsinyasi</span>' : ''}
                        </div>
                      </td>
                      <td>
                        <div style="font-weight:700;font-size:13.5px;">${esc(r.reseller_name)}</div>
                        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:3px;">
                          ${r.collector_name ? `<span class="badge badge-warning" style="font-size:10.5px;padding:1px 7px;">âœ ${esc(r.collector_name)}</span>` : ''}
                          ${r.effective_area ? `<span class="text-muted" style="font-size:11px;">ðŸ“ ${esc(r.effective_area)}</span>` : ''}
                        </div>
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-top:4px;font-size:11.5px;color:var(--text-muted);">
                          <span>${esc(r.effective_phone || '-')}</span>
                          ${waPhone ? `<button type="button" class="btn btn-ghost btn-sm" style="padding:1px 6px;font-size:10.5px;color:var(--emerald);" onclick="Views.quickSendWa(null, '${escJs(r.reseller_name)}', '${escJs(r.effective_phone)}', '${escJs(waMsg)}')">ðŸŸ¢ WA</button>` : ''}
                          ${r.batch_code ? `<span class="badge badge-muted mono" style="font-size:10px;padding:1px 6px;">ðŸ“ ${esc(r.batch_code)} (${r.voucher_count} vcr â€¢ terjual ${r.sold_vouchers || 0})</span>` : (r.voucher_count > 0 ? `<span class="badge badge-muted" style="font-size:10px;padding:1px 6px;">ðŸŽ« ${r.voucher_count} vcr</span>` : '')}
                        </div>
                      </td>
                      <td>
                        <div class="text-muted mono" style="font-size:12px;">Total: ${fmtRp(r.total_amount)}</div>
                        ${isPaid
                          ? `<div class="mono" style="font-weight:800;color:var(--emerald);margin-top:2px;">Lunas: ${fmtRp(r.paid_amount)}</div>`
                          : `<div class="mono" style="font-weight:800;font-size:13.5px;color:var(--primary,#4f46e5);margin-top:2px;">Sisa: ${fmtRp(r.remaining_amount)}</div>`}
                        ${!isPaid && Number(r.paid_amount || 0) > 0 ? `<div class="text-muted mono" style="font-size:10.5px;">Terbayar: ${fmtRp(r.paid_amount)}</div>` : ''}
                        ${!isPaid && Number(r.pending_amount || 0) > 0 ? `<div class="badge badge-warning mono" style="font-size:10px;margin-top:3px;cursor:pointer;" onclick="Views.reseller_settlements(document.getElementById('viewContainer'), 'pending')">â³ Menunggu Validasi: ${fmtRp(r.pending_amount)}</div>` : ''}
                      </td>
                      <td>
                        <div style="font-weight:700;font-size:13px;">${esc(fmtIdDate(r.due_date))}</div>
                        <div style="font-size:11px;color:var(--text-muted);margin-top:2px;">
                          Order: ${esc(fmtIdDate(r.order_date, true))}
                          ${r.order_date === todayIso ? ' <span class="badge badge-info" style="font-size:9.5px;padding:1px 5px;">Hari Ini</span>' : ''}
                        </div>
                        <div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:4px;">
                          ${countdownChip}
                          ${r.promised_date && !isPaid ? `<span class="badge badge-purple" style="font-size:10px;">ðŸ—“ Janji: ${esc(fmtIdDate(r.promised_date, true))}</span>` : ''}
                        </div>
                      </td>
                      <td class="text-right" style="white-space:nowrap;">
                        <div style="display:inline-flex;gap:5px;flex-wrap:wrap;justify-content:flex-end;">
                          ${!isPaid ? `<button type="button" class="btn btn-primary btn-sm" onclick="Views.openReceiveResellerPayModal(${r.id})">ðŸ’° Terima Uang</button>` : ''}
                          ${!isPaid ? `<button type="button" class="btn btn-ghost btn-sm" style="color:#d97706;border-color:rgba(245,158,11,0.38);" onclick="Views.openResellerPromiseModal(${r.id})">ðŸ“… Janji Bayar</button>` : `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.openResellerBillDetailModal(${r.id})">ðŸ‘ Detail</button>`}
                          <a class="btn btn-ghost btn-sm" style="color:var(--emerald);border-color:rgba(16,185,129,0.35);" href="print.php?type=reseller_bill&id=${r.id}" target="_blank">ðŸ–¨ Print</a>
                          ${(!isPaid && Number(r.paid_amount || 0) <= 0.01) ? `<button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteResellerBill(${r.id}, '${escJs(r.bill_no)}')">ðŸ—‘ Hapus</button>` : ''}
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
  const el = document.getElementById('viewContainer');
  if (el) reseller_billing(el);
}

function applyResellerBillingFilters() {
  _rbFilters = {
    area: document.getElementById('rbAreaSel')?.value || 'all',
    due_from: document.getElementById('rbFromInp')?.value || '',
    due_to: document.getElementById('rbToInp')?.value || '',
    q: (document.getElementById('rbQueryInp')?.value || '').trim(),
  };
  const el = document.getElementById('viewContainer');
  if (el) reseller_billing(el);
}

function resetResellerBillingFilters() {
  _rbFilters = { area: 'all', due_from: '', due_to: '', q: '' };
  const el = document.getElementById('viewContainer');
  if (el) reseller_billing(el);
}

function openCreateResellerBillModal() {
  const defaultDue = new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10);
  openModal('âž• Buat Tagihan Kasbon / Konsinyasi Reseller', `
    <form id="rbCreateForm">
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Pilih Reseller / Agen *</label>
          <select id="rbCRSel" name="reseller_id" class="input" required>
            <option value="">-- Pilih Reseller --</option>
            ${_rbResellersCache.map(a => `<option value="${a.id}" data-name="${esc(a.name)}" data-phone="${esc(a.phone || '')}" data-area="${esc(a.area || '')}">${esc(a.name)} (${esc(a.code)} â€¢ Saldo ${fmtRp(a.balance || 0)})</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Jenis Tagihan *</label>
          <select name="bill_type" class="input">
            <option value="kasbon">â³ Kasbon Voucher</option>
            <option value="konsinyasi">ðŸ¤ Konsinyasi Titip Jual</option>
            <option value="topup_credit">ðŸ’³ Isi Saldo Kasbon (Top-up Tempo)</option>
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
    toast(`Tagihan ${b.bill_no} sudah memiliki setoran Rp ${fmtRp(pend)} menunggu validasi di menu Pelunasan Reseller.`, 'warning');
    return;
  }
  openModal(`ðŸ’° Terima Uang â€” ${esc(b.bill_no)}`, `
    <div style="padding:11px 13px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:14px;">
      <div style="font-weight:800;font-size:14px;">${esc(b.reseller_name)}</div>
      <div style="font-size:12px;color:var(--text-muted);margin-top:2px;">Total: ${fmtRp(b.total_amount)} â€¢ Terbayar: ${fmtRp(b.paid_amount)}${pend > 0 ? ` â€¢ Menunggu Validasi: <b style="color:var(--gold);">${fmtRp(pend)}</b>` : ''} â€¢ <b style="color:var(--accent);">Dapat Disetor: ${fmtRp(claimable)}</b></div>
    </div>
    <form id="rbPayForm">
      <input type="hidden" name="bill_id" value="${b.id}">
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Nominal Diterima (Rp) *</label>
          <input id="rbPayAmt" type="number" name="amount" class="input mono" min="1" max="${Math.ceil(claimable)}" step="1" value="${Math.round(claimable)}" required>
          <div style="display:flex;gap:5px;margin-top:6px;">
            <button type="button" class="btn btn-ghost btn-sm" style="font-size:10.5px;padding:2px 8px;" onclick="document.getElementById('rbPayAmt').value=${Math.round(claimable)}">Penuh (${fmtRp(claimable)})</button>
            ${claimable >= 2000 ? `<button type="button" class="btn btn-ghost btn-sm" style="font-size:10.5px;padding:2px 8px;" onclick="document.getElementById('rbPayAmt').value=${Math.round(claimable / 2)}">50% Sebagian</button>` : ''}
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">Metode Pembayaran *</label>
          <select name="payment_method" class="input">
            <option value="Cash">ðŸ’µ Cash / Tunai</option>
            <option value="Transfer Bank">ðŸ¦ Transfer Bank</option>
            <option value="QRIS">ðŸ“± QRIS</option>
            ${b.reseller_id ? '<option value="Saldo Deposit">ðŸ’³ Potong Saldo Deposit Mitra</option>' : ''}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Nama Penagih / Penerima</label>
          <input name="collector_name" class="input" value="${esc(b.collector_name || window.App?.state?.user?.full_name || 'Admin')}">
        </div>
        <div class="form-group">
          <label class="form-label">Alur Validasi Kas</label>
          <select name="validation_mode" class="input">
            <option value="pending" selected>â³ Kirim ke Pelunasan Reseller (Menunggu Validasi)</option>
            <option value="validated">âœ“ Langsung Validasi &amp; Masuk Buku Kas Umum</option>
          </select>
        </div>
        <div class="form-group full">
          <label class="form-label">Catatan Setoran</label>
          <input name="notes" class="input" placeholder="Misal: Setor tunai ke kasir / titip penagih lapangan">
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">âœ“ Simpan Penerimaan</button>
      </div>
    </form>
  `, 540);
  document.getElementById('rbPayForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.bill_id = Number(body.bill_id);
    body.amount = Number(body.amount);
    try {
      const res = await api('reseller_bill_receive', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      navigate(body.validation_mode === 'pending' ? 'reseller_settlements' : 'reseller_billing');
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openResellerPromiseModal(billId) {
  const b = _rbRowsCache.find(x => Number(x.id) === Number(billId));
  if (!b) return;
  const defDate = b.promised_date || new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10);
  openModal(`ðŸ“… Janji Bayar â€” ${esc(b.bill_no)}`, `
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
    openModal(`ðŸ§¾ Detail Tagihan ${esc(b.bill_no)}`, `
      <div style="padding:12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12.5px;">
        <div><b>${esc(b.reseller_name)}</b> (${esc(b.reseller_phone || '-')})</div>
        <div class="text-muted">Tipe: <b>${esc(String(b.bill_type).toUpperCase())}</b> â€¢ Penagih: <b>${esc(b.collector_name || '-')}</b> â€¢ Batch: <span class="mono">${esc(b.batch_code || '-')}</span></div>
        <div style="margin-top:6px;">Total: <b class="mono">${fmtRp(b.total_amount)}</b> â€¢ Terbayar: <b class="mono" style="color:var(--emerald);">${fmtRp(b.paid_amount)}</b> â€¢ Sisa: <b class="mono" style="color:var(--accent);">${fmtRp(Math.max(0, Number(b.total_amount) - Number(b.paid_amount)))}</b></div>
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
        <a class="btn btn-primary btn-sm" href="print.php?type=reseller_bill&id=${b.id}" target="_blank">ðŸ–¨ Print Kwitansi</a>
        <button type="button" class="btn btn-ghost btn-sm" onclick="App.closeModal()">Tutup</button>
      </div>
    `, 580);
  } catch (err) { toast(err.message, 'error'); }
}

async function deleteResellerBill(id, billNo) {
  if (!confirm(`Hapus tagihan ${billNo}?\n\nCatatan: jika terkait batch voucher kasbon yang belum terpakai, voucher tersebut juga akan dihapus.`)) return;
  try {
    const res = await api('reseller_bill_delete', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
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

  el.innerHTML = `
    <div style="display:flex;flex-direction:column;gap:14px;">
      <!-- 4 EXECUTIVE TILES -->
      ${renderExecutiveTiles([
        {
          key: 'pending', cls: 'crm-tile-amber', icon: EXEC_ICONS.clock,
          title: 'Menunggu Validasi', count: fmtRp(s.pending_total || 0), unit: '',
          pct: 100, pill: `${Number(s.pending_count || 0)} antrean`,
          meta: `Kasbon: ${Number(s.pending_kasbon_count || 0)} â€¢ Konsinyasi: ${Number(s.pending_konsinyasi_count || 0)}`,
          onclick: "Views.switchResellerSettlementTab('pending')",
        },
        {
          key: 'today', cls: 'crm-tile-sky', icon: EXEC_ICONS.trendUp,
          title: 'Tervalidasi Hari Ini', count: fmtRp(s.validated_today_total || 0), unit: '',
          pct: 100, pill: 'Hari Ini',
          meta: `${Number(s.validated_today_count || 0)} setoran masuk kas`,
        },
        {
          key: 'month', cls: 'crm-tile-violet', icon: EXEC_ICONS.wallet,
          title: 'Tervalidasi Bulan Ini', count: fmtRp(s.validated_month_total || 0), unit: '',
          pct: 100, pill: 'Bulan Ini',
          meta: `${Number(s.validated_month_count || 0)} setoran masuk kas`,
        },
        {
          key: 'validated', cls: 'crm-tile-emerald', icon: EXEC_ICONS.check,
          title: 'Total Tervalidasi', count: fmtRp(s.validated_all_total || 0), unit: '',
          pct: 100, pill: `${Number(s.validated_all_count || 0)} masuk kas`,
          meta: `Kasbon: ${Number(s.validated_kasbon_count || 0)} â€¢ Konsinyasi: ${Number(s.validated_konsinyasi_count || 0)}`,
          onclick: "Views.switchResellerSettlementTab('validated')",
        },
      ], _rsTab, 4, 'margin-bottom:0;')}

      <!-- FILTER PANEL -->
      <div class="card" style="padding:14px 16px;">
        <div style="display:grid;grid-template-columns:1.35fr 1fr 1fr 1fr auto;gap:10px;align-items:end;margin-bottom:10px;">
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">PENCARIAN DATA</label>
            <input id="rsQueryInp" type="text" class="input" value="${esc(_rsFilters.q)}" placeholder="ðŸ” Cari nama reseller, invoice, penagih..." onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyResellerSettlementFilters();}">
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">WILAYAH / AREA</label>
            <select id="rsAreaSel" class="input" onchange="Views.applyResellerSettlementFilters()">
              <option value="all" ${_rsFilters.area === 'all' ? 'selected' : ''}>Semua Wilayah</option>
              ${areas.map(a => `<option value="${esc(a)}" ${_rsFilters.area === a ? 'selected' : ''}>${esc(a)}</option>`).join('')}
            </select>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">PETUGAS PENAGIH</label>
            <select id="rsCollectorSel" class="input" onchange="Views.applyResellerSettlementFilters()">
              <option value="all" ${_rsFilters.collector === 'all' ? 'selected' : ''}>Semua Petugas Penagih</option>
              ${collectors.map(c => `<option value="${esc(c)}" ${_rsFilters.collector === c ? 'selected' : ''}>${esc(c)}</option>`).join('')}
            </select>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">METODE PEMBAYARAN</label>
            <select id="rsMethodSel" class="input" onchange="Views.applyResellerSettlementFilters()">
              <option value="all" ${_rsFilters.method === 'all' ? 'selected' : ''}>Semua Metode</option>
              ${methods.map(m => `<option value="${esc(m)}" ${_rsFilters.method === m ? 'selected' : ''}>${esc(m)}</option>`).join('')}
            </select>
          </div>
          <div style="display:flex;gap:6px;">
            <button type="button" class="btn btn-primary" onclick="Views.applyResellerSettlementFilters()">â³ Filter</button>
            ${hasFilter ? '<button type="button" class="btn btn-ghost" onclick="Views.resetResellerSettlementFilters()" title="Reset Filter">â†º</button>' : ''}
          </div>
        </div>

        <div style="display:grid;grid-template-columns:1.1fr 1fr 1fr auto;gap:10px;align-items:end;">
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">JENIS SETORAN</label>
            <select id="rsBillTypeSel" class="input" onchange="Views.applyResellerSettlementFilters()">
              <option value="all" ${_rsFilters.bill_type === 'all' ? 'selected' : ''}>Semua Jenis (Kasbon &amp; Konsinyasi)</option>
              <option value="kasbon" ${_rsFilters.bill_type === 'kasbon' ? 'selected' : ''}>â³ Kasbon Voucher</option>
              <option value="konsinyasi" ${_rsFilters.bill_type === 'konsinyasi' ? 'selected' : ''}>ðŸ¤ Konsinyasi Titip Jual</option>
              <option value="topup_credit" ${_rsFilters.bill_type === 'topup_credit' ? 'selected' : ''}>ðŸ’³ Isi Saldo Kasbon</option>
            </select>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">TANGGAL TERIMA DARI</label>
            <input id="rsFromInp" type="date" class="input" value="${esc(_rsFilters.date_from)}" onchange="Views.applyResellerSettlementFilters()">
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">SAMPAI DENGAN TANGGAL</label>
            <input id="rsToInp" type="date" class="input" value="${esc(_rsFilters.date_to)}" onchange="Views.applyResellerSettlementFilters()">
          </div>
          <div style="display:flex;gap:6px;justify-content:flex-end;">
            <button type="button" class="btn btn-emerald" onclick="Views.openSubmitResellerSettlementModal()">+ Input Setoran</button>
            <button type="button" class="btn btn-ghost" onclick="App.navigate('finance')" title="Lihat Buku Kas Umum">ðŸ“’ Buku Kas</button>
          </div>
        </div>
      </div>

      <!-- VALIDATION QUEUE TABLE CARD -->
      <div class="card">
        <div class="card-header" style="margin-bottom:10px;align-items:center;flex-wrap:wrap;gap:10px;">
          <div>
            <h3 class="card-title" style="margin:0;">Validasi Setoran Reseller (Kasbon &amp; Konsinyasi)</h3>
            <div class="card-subtitle">Uang setoran kasbon maupun titip jual konsinyasi diverifikasi di sini sebelum masuk ke Buku Kas Umum.</div>
          </div>
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <button id="rsBatchValidateBtn" type="button" class="btn btn-emerald btn-sm" style="display:none;" onclick="Views.validateBatchResellerSettlements()">âœ“ Validasi Terpilih (<span id="rsBatchCnt">0</span>)</button>
            <div style="display:inline-flex;gap:4px;padding:4px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);">
              <button type="button" class="btn ${_rsTab === 'pending' ? 'btn-primary' : 'btn-ghost'} btn-sm" onclick="Views.switchResellerSettlementTab('pending')">
                Menunggu Validasi <span class="badge ${_rsTab === 'pending' ? 'badge-warning' : 'badge-muted'}" style="margin-left:4px;font-size:10px;padding:1px 6px;">${tc.pending ?? 0}</span>
              </button>
              <button type="button" class="btn ${_rsTab === 'validated' ? 'btn-primary' : 'btn-ghost'} btn-sm" onclick="Views.switchResellerSettlementTab('validated')">
                Sudah Tervalidasi <span class="badge ${_rsTab === 'validated' ? 'badge-success' : 'badge-muted'}" style="margin-left:4px;font-size:10px;padding:1px 6px;">${tc.validated ?? 0}</span>
              </button>
              ${(tc.cancelled || 0) > 0 || _rsTab === 'cancelled' ? `
              <button type="button" class="btn ${_rsTab === 'cancelled' ? 'btn-primary' : 'btn-ghost'} btn-sm" onclick="Views.switchResellerSettlementTab('cancelled')">
                Dibatalkan <span class="badge badge-danger" style="margin-left:4px;font-size:10px;padding:1px 6px;">${tc.cancelled ?? 0}</span>
              </button>` : ''}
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
                const initials = String(r.effective_collector || 'A').trim().charAt(0).toUpperCase();
                const waPhone = (r.effective_phone || '').replace(/\D+/g, '').replace(/^0/, '62');
                const waMsg = `Halo ${r.reseller_name}, setoran ${r.payment_no} untuk ${r.bill_no} sebesar ${fmtRp(r.amount)} ${isPend ? 'sedang diverifikasi admin' : 'telah divalidasi masuk kas'}. Terima kasih.`;
                const refLine = r.batch_code
                  ? `REF: <span class="mono">${esc(r.batch_code)}</span> â€¢ ${r.batch_sold_count > 0 ? `${r.batch_sold_count}/${r.batch_total_vouchers} terjual` : `${r.voucher_count} vch`}`
                  : `REF: <span class="mono">${esc(r.bill_no)}</span>${r.package_name ? ` â€¢ ${esc(r.package_name)}` : ''}`;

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
                        <span class="badge ${isKons ? 'badge-warning' : 'badge-info'}" style="font-size:10px;padding:1.5px 7px;">${isKons ? 'ðŸ¤ Konsinyasi' : 'ðŸ’³ Kasbon'}</span>
                      </div>
                      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:3px;font-size:11.5px;">
                        <span class="mono" style="color:var(--primary,#4f46e5);font-weight:700;">${esc(r.reseller_code || r.bill_no)}</span>
                        ${r.effective_phone ? `<span class="text-muted">(${esc(r.effective_phone)})</span>` : ''}
                        ${waPhone ? `<button type="button" class="btn btn-ghost btn-sm" style="padding:1px 6px;font-size:10px;color:var(--emerald);" onclick="Views.quickSendWa(null, '${escJs(r.reseller_name)}', '${escJs(r.effective_phone)}', '${escJs(waMsg)}')">ðŸŸ¢ WA</button>` : ''}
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
                        <span class="badge ${r.will_settle_bill ? 'badge-success' : 'badge-warning'}" style="font-size:10px;">${r.will_settle_bill ? 'âœ“ Lunas' : 'Cicilan'}</span>
                      </div>
                    </td>
                    <td>
                      <div style="display:flex;align-items:center;gap:6px;">
                        <span class="badge badge-success" style="font-size:9.5px;padding:1px 6px;">SETOR</span>
                        <b class="mono" style="font-size:13.5px;color:var(--emerald);">${fmtRp(r.amount)}</b>
                      </div>
                      <div style="font-size:11px;margin-top:3px;">
                        ${r.will_settle_bill
                          ? '<span style="color:var(--emerald);font-weight:600;">âœ“ Lunas Wajib Setor</span>'
                          : `<span style="color:var(--gold);font-weight:600;">Sisa Tagihan: ${fmtRp(r.remaining_after_validate || 0)}</span>`}
                        ${r.notes ? ` <span class="text-muted">â€¢ ${esc(r.notes)}</span>` : ''}
                      </div>
                      ${isCanc && r.cancel_reason ? `<div style="font-size:10.5px;color:var(--rose);margin-top:2px;">Alasan: ${esc(r.cancel_reason)}</div>` : ''}
                    </td>
                    <td class="text-right" style="white-space:nowrap;">
                      ${isPend ? `
                        <div style="display:inline-flex;gap:6px;">
                          <button type="button" class="btn btn-emerald btn-sm" onclick="Views.validateResellerSettlement(${r.id}, '${escJs(r.reseller_name)}', ${Number(r.amount || 0)})">âœ“ Validasi</button>
                          <button type="button" class="btn btn-danger btn-sm" onclick="Views.openCancelResellerSettlementModal(${r.id}, '${escJs(r.payment_no)}', '${escJs(r.reseller_name)}', ${Number(r.amount || 0)})">âœ• Cancel</button>
                        </div>
                      ` : (!isCanc ? `
                        <div style="display:inline-flex;flex-direction:column;align-items:flex-end;gap:4px;">
                          <div style="display:inline-flex;gap:5px;align-items:center;">
                            <span class="badge badge-success" style="font-size:10px;">âœ“ Masuk Kas</span>
                            <a class="btn btn-ghost btn-sm" style="padding:2px 8px;font-size:11px;" href="print.php?type=reseller_bill&id=${r.bill_id}" target="_blank">ðŸ–¨ Kuitansi</a>
                          </div>
                          ${r.validated_by ? `<span class="text-muted" style="font-size:10px;">Oleh ${esc(r.validated_by)}</span>` : ''}
                        </div>
                      ` : `
                        <div>
                          <span class="badge badge-danger" style="font-size:10px;">âœ• Dibatalkan</span>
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
  const el = document.getElementById('viewContainer');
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
  const el = document.getElementById('viewContainer');
  if (el) reseller_settlements(el);
}

function resetResellerSettlementFilters() {
  _rsFilters = { q: '', area: 'all', collector: 'all', method: 'all', bill_type: 'all', date_from: '', date_to: '' };
  const el = document.getElementById('viewContainer');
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
    const el = document.getElementById('viewContainer');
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
    const el = document.getElementById('viewContainer');
    if (el) reseller_settlements(el);
  } catch (err) { toast(err.message, 'error'); }
}

function openCancelResellerSettlementModal(paymentId, payNo, resellerName, amount) {
  openModal(`âœ• Batalkan Setoran â€” ${esc(payNo)}`, `
    <div style="padding:10px 12px;border-radius:10px;background:rgba(244,63,94,0.08);border:1px solid rgba(244,63,94,0.3);margin-bottom:12px;font-size:12.5px;">
      <b>${esc(resellerName)}</b> â€¢ Nominal Setoran: <b class="mono">${fmtRp(amount)}</b><br>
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
        <button type="submit" class="btn btn-danger">âœ• Konfirmasi Batalkan</button>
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
      const el = document.getElementById('viewContainer');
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
  const defRem = Math.round(Number(first.claimable_remaining ?? first.remaining_amount ?? 0));
  openModal('ðŸ’³ Input Setoran Reseller (Kasbon & Konsinyasi)', `
    <form id="rsSubmitForm">
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Pilih Tagihan Reseller *</label>
          <select id="rsSubmitBillSel" name="bill_id" class="input" required>
            ${_rsOpenBillsCache.map(b => {
              const cr = Number(b.claimable_remaining ?? b.remaining_amount ?? 0);
              return `<option value="${b.id}" data-rem="${cr}" data-collector="${esc(b.collector_name || '')}" data-hasres="${b.reseller_id ? '1' : '0'}">${esc(b.reseller_name)} â€” ${esc(b.bill_no)} (${b.bill_type === 'konsinyasi' ? 'Konsinyasi' : 'Kasbon'} â€¢ Sisa ${fmtRp(cr)})</option>`;
            }).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Nominal Setoran (Rp) *</label>
          <input id="rsSubmitAmt" type="number" name="amount" class="input mono" min="1" max="${Math.ceil(defRem)}" step="1" value="${defRem}" required>
        </div>
        <div class="form-group">
          <label class="form-label">Metode Pembayaran *</label>
          <select name="payment_method" class="input">
            <option value="Cash">ðŸ’µ Cash / Tunai</option>
            <option value="Transfer Bank">ðŸ¦ Transfer Bank</option>
            <option value="QRIS">ðŸ“± QRIS</option>
            <option value="Saldo Deposit">ðŸ’³ Potong Saldo Deposit</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Petugas Penagih / Penerima</label>
          <input id="rsSubmitCol" name="collector_name" class="input" value="${esc(first.collector_name || window.App?.state?.user?.full_name || 'Admin')}">
        </div>
        <div class="form-group">
          <label class="form-label">Status Validasi</label>
          <select name="validation_mode" class="input">
            <option value="pending" selected>â³ Menunggu Validasi (Antrean Kas)</option>
            <option value="validated">âœ“ Langsung Validasi &amp; Masuk Kas</option>
          </select>
        </div>
        <div class="form-group full">
          <label class="form-label">Catatan Setoran</label>
          <input name="notes" class="input" placeholder="Misal: Setor tunai kasbon voucher / konsinyasi">
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">âœ“ Simpan Setoran</button>
      </div>
    </form>
  `, 560);

  const bSel = document.getElementById('rsSubmitBillSel');
  const aInp = document.getElementById('rsSubmitAmt');
  const cInp = document.getElementById('rsSubmitCol');
  bSel?.addEventListener('change', () => {
    const opt = bSel.options[bSel.selectedIndex];
    const r = Math.round(Number(opt?.dataset?.rem || 0));
    if (aInp) { aInp.value = r; aInp.max = Math.ceil(r); }
    if (cInp && opt?.dataset?.collector) cInp.value = opt.dataset.collector;
  });

  document.getElementById('rsSubmitForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.bill_id = Number(body.bill_id);
    body.amount = Number(body.amount);
    try {
      const res = await api('reseller_bill_receive', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const el = document.getElementById('viewContainer');
      if (el) reseller_settlements(el, body.validation_mode === 'validated' ? 'validated' : 'pending');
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
