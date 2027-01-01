import { api, fmtRp, esc, escJs, toast, openModal, closeModal, navigate } from './shared.js?v=12.25';

// =========================================================================
// HR, GAJI, BPJS, INSENTIF/POTONGAN, MASTER KATEGORI & AUTO TRANSFER SUITE
// =========================================================================
const MONTHS_ID = [
  'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
  'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
];
const BANK_LIST = ['BCA', 'BRI', 'BNI', 'Mandiri', 'BSI', 'CIMB Niaga', 'DANA', 'OVO', 'GoPay', 'ShopeePay', 'SeaBank', 'Bank Jago'];

let _payState = {
  month: new Date().getMonth() + 1,
  year: new Date().getFullYear(),
  position: 'all',
  q: '',
  cache: null,
};

let _adjState = {
  all_time: false,
  month: new Date().getMonth() + 1,
  year: new Date().getFullYear(),
  employee_id: 'all',
  area: 'all',
  adj_type: 'all',
  source_mode: 'all',
  payout_status: 'all',
  category: 'all',
  q: '',
  selected: new Set(),
  cache: null,
};

let _catState = {
  adj_type: 'all',
  q: '',
  cache: null,
};

let _setState = {
  activeConfigTab: 'flip',
  data: null,
  showSecrets: {},
};

function currentPayPeriod() {
  return `${_payState.year}-${String(_payState.month).padStart(2, '0')}`;
}

function fmtDateShortId(dt) {
  const s = String(dt || '').slice(0, 10);
  if (!/^\d{4}-\d{2}-\d{2}$/.test(s)) return s || '-';
  const [y, m, d] = s.split('-');
  const mShort = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Ags', 'Sep', 'Okt', 'Nov', 'Des'][Number(m) - 1] || m;
  return `${Number(d)} ${mShort} ${y}`;
}

function initialsOf(name) {
  const parts = String(name || 'S').trim().split(/\s+/);
  return (parts[0]?.[0] || 'S').toUpperCase();
}

function avatarHue(name) {
  const palette = ['#6366f1', '#4f46e5', '#7c3aed', '#0ea5e9', '#059669', '#d97706'];
  let h = 0;
  for (let i = 0; i < String(name || '').length; i++) h = (h * 31 + name.charCodeAt(i)) % palette.length;
  return palette[Math.abs(h)];
}

// =========================================================================
// 1. GAJI, INSENTIF & BPJS
// =========================================================================
async function payroll(el) {
  const res = await api('payroll_overview', {
    params: {
      period: currentPayPeriod(),
      position: _payState.position,
      q: _payState.q,
    },
  });
  _payState.cache = res.data || {};
  renderPayrollView(el);
}

function renderPayrollView(el) {
  const d = _payState.cache || {};
  const s = d.summary || {};
  const items = d.items || [];
  const posCounts = d.position_counts || {};
  const waitingCnt = Number(s.waiting_count || 0);
  const yearNow = new Date().getFullYear();
  const years = [];
  for (let y = yearNow - 2; y <= yearNow + 2; y++) years.push(y);

  el.innerHTML = `
    <div class="hr-top-bar">
      <div class="hr-period-left">
        <div class="hr-period-ico">💼</div>
        <div>
          <div class="hr-period-title">Periode Gaji &amp; BPJS</div>
          <div class="hr-period-sub">Pilih bulan penggajian</div>
        </div>
        <select id="payMonthSel" class="input input-sm" style="width:130px;">
          ${MONTHS_ID.map((m, idx) => `<option value="${idx + 1}" ${_payState.month === (idx + 1) ? 'selected' : ''}>${m}</option>`).join('')}
        </select>
        <select id="payYearSel" class="input input-sm" style="width:92px;">
          ${years.map(y => `<option value="${y}" ${_payState.year === y ? 'selected' : ''}>${y}</option>`).join('')}
        </select>
        <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyPayrollPeriod()">Tampilkan</button>
      </div>
      <div class="hr-period-actions">
        <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('payroll_settings')">⚙ Setup Auto Transfer</button>
        <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openTarifBpjsModal()">⚙ Tarif BPJS &amp; Jadwal Cair</button>
        <button type="button" class="btn btn-danger-soft btn-sm" onclick="Views.cleanupOrphanPayroll()">🧹 Bersihkan Insentif Tanpa Pelanggan</button>
        <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openEmployeePayrollModal(0)">+ Tambah Karyawan</button>
        <button type="button" class="btn btn-success btn-sm" ${waitingCnt === 0 ? 'disabled' : ''} onclick="Views.openPayrollDisburseModal(0)">⚡ Cairkan Semua (${waitingCnt} Staf)</button>
      </div>
    </div>

    <div class="grid-kpi" style="margin-top:14px;">
      <div class="kpi-card">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;">
          <div>
            <div class="kpi-label">TOTAL GAJI BERSIH (NET)</div>
            <div class="kpi-value" style="margin-top:6px;">${fmtRp(s.total_net_salary || 0)}</div>
            <div class="kpi-meta">Take Home Pay staf</div>
          </div>
          <div class="hr-kpi-ico" style="background:#fef3c7;color:#d97706;">💰</div>
        </div>
      </div>
      <div class="kpi-card">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;">
          <div>
            <div class="kpi-label" style="color:var(--rose);">IURAN BPJS KARYAWAN</div>
            <div class="kpi-value" style="color:var(--rose);margin-top:6px;">${fmtRp(s.total_bpjs_emp || 0)}</div>
            <div class="kpi-meta">Dipotong dari gaji staf</div>
          </div>
          <div class="hr-kpi-ico" style="background:#ffe4e6;color:#e11d48;">📉</div>
        </div>
      </div>
      <div class="kpi-card">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;">
          <div>
            <div class="kpi-label" style="color:#6366f1;">TUNJANGAN BPJS KANTOR</div>
            <div class="kpi-value" style="color:#6366f1;margin-top:6px;">${fmtRp(s.total_bpjs_comp || 0)}</div>
            <div class="kpi-meta">Beban ditanggung kantor</div>
          </div>
          <div class="hr-kpi-ico" style="background:#eef2ff;color:#4f46e5;">🏢</div>
        </div>
      </div>
      <div class="kpi-card">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;">
          <div>
            <div class="kpi-label" style="color:#059669;">TOTAL SETORAN BPJS</div>
            <div class="kpi-value" style="color:#059669;margin-top:6px;">${fmtRp(s.total_bpjs_all || 0)}</div>
            <div class="kpi-meta">${Number(s.ks_count || 0)} KS • ${Number(s.tk_count || 0)} TK</div>
          </div>
          <div class="hr-kpi-ico" style="background:#ecfdf5;color:#059669;">🛡️</div>
        </div>
      </div>
    </div>

    <div class="card" style="margin-top:14px;">
      <div class="card-header" style="flex-wrap:wrap;gap:10px;">
        <div>
          <h3 class="card-title">👥 Daftar Penggajian &amp; BPJS Karyawan</h3>
          <div class="text-muted" style="font-size:12px;">Rincian gaji pokok, bonus/insentif, potongan BPJS, rekening transfer, dan pencairan.</div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
          <select id="payPosSel" class="input input-sm" style="width:190px;" onchange="Views.applyPayrollFilters()">
            <option value="all" ${_payState.position === 'all' ? 'selected' : ''}>Semua Jabatan (${Number(s.total_staff || 0)})</option>
            ${Object.entries(posCounts).map(([pos, cnt]) => `<option value="${esc(pos)}" ${_payState.position === pos ? 'selected' : ''}>${esc(pos)} (${cnt})</option>`).join('')}
          </select>
          <input id="paySearchInp" class="input input-sm" style="width:220px;" placeholder="🔍 Cari nama karyawan..." value="${esc(_payState.q)}" onkeydown="if(event.key==='Enter')Views.applyPayrollFilters()">
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.applyPayrollFilters()">Cari</button>
        </div>
      </div>

      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>KARYAWAN &amp; STATUS BPJS</th>
              <th>REKENING TRANSFER</th>
              <th>GAJI POKOK</th>
              <th>INSENTIF &amp; BONUS</th>
              <th>POTONGAN (BPJS, ABSENSI &amp; KASBON)</th>
              <th>GAJI BERSIH (NET)</th>
              <th>STATUS</th>
              <th class="text-right">AKSI</th>
            </tr>
          </thead>
          <tbody>
            ${items.length ? items.map(it => {
              const paid = it.status === 'paid';
              return `
                <tr>
                  <td>
                    <div style="display:flex;align-items:center;gap:10px;">
                      <div class="hr-avatar" style="background:${avatarHue(it.full_name)};">${esc(initialsOf(it.full_name))}</div>
                      <div>
                        <div style="font-weight:700;color:var(--text-primary);">${esc(it.full_name)}</div>
                        <div style="display:flex;gap:4px;flex-wrap:wrap;margin-top:3px;">
                          <span class="badge badge-muted" style="font-size:10px;padding:1px 6px;">${esc(it.position)}</span>
                          ${it.username ? `<span class="badge ${it.user_active === false ? 'badge-danger' : 'badge-info'}" style="font-size:9.5px;padding:1px 6px;" title="Terhubung ke akun login aplikasi">@${esc(it.username)}${it.user_active === false ? ' • Nonaktif' : ''}</span>` : ''}
                          ${it.bpjs_ks_active ? '<span class="badge badge-success" style="font-size:9.5px;padding:1px 5px;">KS</span>' : ''}
                          ${it.bpjs_tk_active ? '<span class="badge badge-info" style="font-size:9.5px;padding:1px 5px;">TK</span>' : ''}
                        </div>
                      </div>
                    </div>
                  </td>
                  <td>
                    <div style="font-weight:700;font-size:12px;">${esc(it.bank_name)}</div>
                    <div class="mono" style="font-size:11.5px;color:#4f46e5;">${esc(it.bank_account)}</div>
                    <div class="text-muted" style="font-size:11px;">a.n ${esc(it.bank_holder)}</div>
                  </td>
                  <td>
                    <div style="display:flex;align-items:center;gap:6px;">
                      <span class="mono" style="font-weight:700;">${fmtRp(it.base_salary)}</span>
                      ${!paid ? `<button type="button" class="hr-icon-edit" title="Edit Gaji Pokok" onclick="Views.openQuickSalaryModal(${it.employee_id})">✏️</button>` : ''}
                    </div>
                  </td>
                  <td>
                    <div class="mono" style="font-weight:700;color:#059669;">+ ${fmtRp(it.inc_total)}</div>
                    <div class="text-muted" style="font-size:11px;">Auto: +${fmtRp(it.inc_auto)}${it.inc_already_disbursed > 0 ? ` • Cair: ${fmtRp(it.inc_already_disbursed)}` : ''}</div>
                  </td>
                  <td>
                    <div class="mono" style="font-weight:700;color:var(--rose);">- ${fmtRp(it.bpjs_emp_total + it.ded_other)}</div>
                    ${it.bpjs_emp_total > 0 ? `<div class="text-muted" style="font-size:10.5px;">BPJS: ${fmtRp(it.bpjs_emp_total)}</div>` : ''}
                  </td>
                  <td>
                    <span class="hr-net-pill mono">${fmtRp(it.net_salary)}</span>
                  </td>
                  <td>
                    ${paid
                      ? `<span class="badge badge-success">✓ SUDAH CAIR</span><div class="text-muted mono" style="font-size:10px;margin-top:2px;">${esc(it.slip_no || '')}</div>`
                      : `<span class="badge badge-warning">⏳ MENUNGGU</span>`}
                  </td>
                  <td class="text-right" style="white-space:nowrap;">
                    <div class="hr-row-actions">
                      <button type="button" class="btn btn-ghost btn-xs" onclick="Views.openPayrollSlipModal(${it.employee_id})">📄 Slip</button>
                      <button type="button" class="btn btn-soft-purple btn-xs" onclick="Views.openEmployeePayrollModal(${it.employee_id})">⚙ Gaji/BPJS</button>
                      ${!paid ? `<button type="button" class="btn btn-soft-blue btn-xs" onclick="Views.openQuickAdjModal(${it.employee_id}, 'incentive')">+Bonus</button>` : ''}
                      ${!paid ? `<button type="button" class="btn btn-danger-soft btn-xs" onclick="Views.openQuickAdjModal(${it.employee_id}, 'deduction')">-Kasbon</button>` : ''}
                      ${!paid ? `<button type="button" class="btn btn-success btn-xs" onclick="Views.openPayrollDisburseModal(${it.employee_id})">⚡ Cairkan</button>` : ''}
                    </div>
                  </td>
                </tr>
              `;
            }).join('') : '<tr><td colspan="8" class="text-center text-muted" style="padding:36px;">Belum ada data karyawan yang sesuai filter.</td></tr>'}
          </tbody>
        </table>
      </div>
    </div>
  `;
}

async function applyPayrollPeriod() {
  const m = document.getElementById('payMonthSel')?.value;
  const y = document.getElementById('payYearSel')?.value;
  if (m) _payState.month = Number(m);
  if (y) _payState.year = Number(y);
  const el = document.getElementById('viewContainer');
  if (el) await payroll(el);
}

async function applyPayrollFilters() {
  _payState.position = document.getElementById('payPosSel')?.value || 'all';
  _payState.q = document.getElementById('paySearchInp')?.value || '';
  const el = document.getElementById('viewContainer');
  if (el) await payroll(el);
}

async function cleanupOrphanPayroll() {
  if (!confirm('Bersihkan insentif otomatis pada periode ini yang pelanggannya sudah tidak aktif / dihapus?')) return;
  try {
    const res = await api('payroll_cleanup_orphan', { method: 'POST', body: { period: currentPayPeriod() } });
    toast(res.message, 'success');
    const el = document.getElementById('viewContainer');
    if (el) await payroll(el);
  } catch (err) { toast(err.message, 'error'); }
}

function openQuickSalaryModal(empId) {
  const row = (_payState.cache?.items || []).find(x => Number(x.employee_id) === Number(empId));
  if (!row) return;
  openModal(`Edit Gaji Pokok — ${esc(row.full_name)}`, `
    <form id="quickSalaryForm">
      <input type="hidden" name="employee_id" value="${row.employee_id}">
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Nominal Gaji Pokok (Rp) *</label>
          <input class="input mono" type="number" min="0" step="1000" name="base_salary" required value="${Number(row.base_salary || 0)}">
        </div>
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">💾 Simpan Gaji Pokok</button>
      </div>
    </form>
  `, 420);
  document.getElementById('quickSalaryForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    try {
      const res = await api('payroll_salary_quick', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const el = document.getElementById('viewContainer');
      if (el) await payroll(el);
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openEmployeePayrollModal(empId) {
  const d = _payState.cache || {};
  const row = empId ? (d.items || []).find(x => Number(x.employee_id) === Number(empId)) : null;
  const pops = d.pops || [];
  const positions = d.positions || [];
  const unlinkedUsers = d.unlinked_users || [];
  const canCreateLogin = ['superadmin', 'admin'].includes(String(state.user?.role || ''));
  const canSuper = String(state.user?.role || '') === 'superadmin' && !state.user?.pop_id;
  const r = row || {
    employee_id: 0, user_id: null, username: '', user_role: '', email: '',
    full_name: '', position: 'Teknisi', department: 'Teknisi Lapangan', area_name: '',
    pop_id: pops[0]?.id || 1, bank_name: 'BCA', bank_account: '', bank_holder: '', phone: '',
    base_salary: 0, allowances_total: 0, bpjs_ks_active: false, bpjs_tk_active: false,
    bpjs_ks_pct: d.settings?.bpjs_ks_emp_pct ?? 1.0, bpjs_tk_pct: d.settings?.bpjs_tk_emp_pct ?? 2.0,
  };

  const loginSectionHtml = r.user_id && r.username
    ? `<div class="form-group full" style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:10px;padding:10px 12px;display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
         <div style="font-size:12px;color:#065f46;"><strong>✅ Akun Login Terhubung:</strong> <span class="mono">@${esc(r.username)}</span> (${esc(String(r.user_role || '').toUpperCase())})</div>
         <span class="text-xs muted">Nama &amp; No. WA tersinkron ke akun login</span>
       </div>`
    : (canCreateLogin
      ? `<div class="form-group full" style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:12px;">
           <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:8px;flex-wrap:wrap;">
             <div style="font-size:11.5px;font-weight:800;text-transform:uppercase;color:#0284c7;">🔐 Akses Login Aplikasi (Sinkron Staff)</div>
             <select id="empLoginModeSel" name="login_mode" class="input input-sm" style="width:auto;min-width:230px;">
               <option value="none">Hanya Data Karyawan (Tanpa Login)</option>
               <option value="new">Sekaligus Buatkan Akun Login Baru</option>
               ${unlinkedUsers.length ? `<option value="link">Tautkan ke Akun Login (${unlinkedUsers.length} tersedia)</option>` : ''}
             </select>
           </div>
           <div id="empLoginNewBox" style="display:none;grid-template-columns:1fr 1fr;gap:8px;">
             <div><label class="form-label" style="font-size:11px;">Username *</label><input class="input input-sm mono" name="login_username" id="empLoginUserInp" placeholder="misal: budi.teknisi"></div>
             <div><label class="form-label" style="font-size:11px;">Email *</label><input class="input input-sm" type="email" name="login_email" id="empLoginEmailInp" placeholder="budi@isp.id"></div>
             <div><label class="form-label" style="font-size:11px;">Password * (min 6 karakter)</label><input class="input input-sm" type="password" name="login_password" id="empLoginPassInp" minlength="6" placeholder="••••••"></div>
             <div>
               <label class="form-label" style="font-size:11px;">Role Akses</label>
               <select class="input input-sm" name="login_role">
                 <option value="technician">Teknisi Lapangan</option>
                 <option value="collector">Collector / Penagih</option>
                 <option value="sales">Sales / Marketing</option>
                 <option value="cs">Customer Service (CS)</option>
                 <option value="noc">NOC Engineer</option>
                 <option value="finance">Finance / Kasir</option>
                 <option value="admin">Admin Billing</option>
                 ${canSuper ? '<option value="superadmin">Superadmin</option>' : ''}
               </select>
             </div>
           </div>
           ${unlinkedUsers.length ? `
             <div id="empLoginLinkBox" style="display:none;">
               <label class="form-label" style="font-size:11px;">Pilih Akun Login yang Belum Tertaut</label>
               <select class="input input-sm" name="link_user_id">
                 <option value="">— Pilih Akun Login —</option>
                 ${unlinkedUsers.map(u => `<option value="${u.id}">@${esc(u.username)} — ${esc(u.full_name)} (${esc(String(u.role).toUpperCase())})</option>`).join('')}
               </select>
             </div>` : ''}
         </div>`
      : '');

  openModal(r.employee_id ? `Pengaturan Gaji, Rekening & BPJS — ${esc(r.full_name)}` : '+ Tambah Karyawan & Pengaturan Gaji', `
    <form id="empPayrollForm">
      <input type="hidden" name="employee_id" value="${r.employee_id || ''}">
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Nama Lengkap Staf *</label>
          <input class="input" name="full_name" required value="${esc(r.full_name || '')}" placeholder="Contoh: Budi Santoso">
        </div>
        <div class="form-group">
          <label class="form-label">Jabatan</label>
          <input class="input" name="position" list="empPosList" value="${esc(r.position || '')}" placeholder="Teknisi / Koordinator Wilayah">
          <datalist id="empPosList">${positions.map(p => `<option value="${esc(p.name)}">`).join('')}</datalist>
        </div>
        <div class="form-group">
          <label class="form-label">Area / POP</label>
          <input class="input" name="area_name" value="${esc(r.area_name || '')}" placeholder="Contoh: BC 1 / Pusat">
        </div>
        <div class="form-group">
          <label class="form-label">Gaji Pokok (Rp)</label>
          <input class="input mono" type="number" min="0" step="1000" name="base_salary" value="${Number(r.base_salary || 0)}">
        </div>
        <div class="form-group">
          <label class="form-label">Tunjangan Tetap (Rp)</label>
          <input class="input mono" type="number" min="0" step="1000" name="position_allowance" value="${Number(r.allowances_total || 0)}">
        </div>
        <div class="form-group">
          <label class="form-label">Bank / E-Wallet Transfer</label>
          <select class="input" name="bank_name">
            ${BANK_LIST.map(b => `<option value="${b}" ${String(r.bank_name || '').toUpperCase() === b.toUpperCase() ? 'selected' : ''}>${b}</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Nomor Rekening / E-Wallet</label>
          <input class="input mono" name="bank_account" value="${esc(r.bank_account === '-' ? '' : (r.bank_account || ''))}" placeholder="1473423725">
        </div>
        <div class="form-group">
          <label class="form-label">Atas Nama Rekening</label>
          <input class="input" name="bank_holder" value="${esc(r.bank_holder || '')}" placeholder="Sesuai buku tabungan">
        </div>
        <div class="form-group">
          <label class="form-label">No. WhatsApp Staf</label>
          <input class="input mono" name="phone" value="${esc(r.phone || '')}" placeholder="62812...">
        </div>
        <div class="form-group full" style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:12px;">
          <div style="font-size:11.5px;font-weight:800;text-transform:uppercase;color:#4f46e5;margin-bottom:8px;">Kepesertaan &amp; Tarif BPJS Staf</div>
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
            <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;cursor:pointer;">
              <input type="checkbox" name="bpjs_ks_active" value="1" ${r.bpjs_ks_active ? 'checked' : ''}>
              <span>Aktifkan BPJS Kesehatan (KS)</span>
            </label>
            <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;cursor:pointer;">
              <input type="checkbox" name="bpjs_tk_active" value="1" ${r.bpjs_tk_active ? 'checked' : ''}>
              <span>Aktifkan BPJS Ketenagakerjaan (TK)</span>
            </label>
            <div>
              <label class="form-label" style="font-size:11px;">Potongan BPJS KS (%)</label>
              <input class="input input-sm mono" type="number" step="0.1" min="0" max="10" name="bpjs_kesehatan_pct" value="${Number(r.bpjs_ks_pct ?? 1.0)}">
            </div>
            <div>
              <label class="form-label" style="font-size:11px;">Potongan BPJS TK (%)</label>
              <input class="input input-sm mono" type="number" step="0.1" min="0" max="15" name="bpjs_tk_pct" value="${Number(r.bpjs_tk_pct ?? 2.0)}">
            </div>
          </div>
        </div>
        ${loginSectionHtml}
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">💾 Simpan Data Karyawan</button>
      </div>
    </form>
  `, 620);

  const modeSel = document.getElementById('empLoginModeSel');
  if (modeSel) {
    const syncLoginBox = () => {
      const m = modeSel.value;
      const newBox = document.getElementById('empLoginNewBox');
      const linkBox = document.getElementById('empLoginLinkBox');
      if (newBox) newBox.style.display = m === 'new' ? 'grid' : 'none';
      if (linkBox) linkBox.style.display = m === 'link' ? 'block' : 'none';
      ['empLoginUserInp', 'empLoginEmailInp', 'empLoginPassInp'].forEach(fid => {
        const el = document.getElementById(fid);
        if (el) el.required = (m === 'new');
      });
    };
    modeSel.addEventListener('change', syncLoginBox);
    syncLoginBox();
  }

  // Auto-align login_role when selecting a standard job position on new employee creation
  if (!r.employee_id && positions.length) {
    const posInp = document.querySelector('#empPayrollForm input[name="position"]');
    const roleSel = document.querySelector('#empPayrollForm select[name="login_role"]');
    posInp?.addEventListener('change', () => {
      const val = String(posInp.value || '').trim().toLowerCase();
      const matched = positions.find(p => String(p.name || '').trim().toLowerCase() === val);
      if (matched?.default_app_role && roleSel) {
        const cand = String(matched.default_app_role).toLowerCase();
        if ([...roleSel.options].some(o => o.value === cand)) roleSel.value = cand;
      } else if (roleSel && val.includes('sales')) {
        roleSel.value = 'sales';
      }
    });
  }

  document.getElementById('empPayrollForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    body.bpjs_ks_active = fd.get('bpjs_ks_active') ? 1 : 0;
    body.bpjs_tk_active = fd.get('bpjs_tk_active') ? 1 : 0;
    if (body.login_mode === 'new') {
      body.create_login = 1;
      delete body.link_user_id;
    } else if (body.login_mode === 'link') {
      delete body.create_login;
    } else {
      delete body.link_user_id;
      delete body.create_login;
    }
    try {
      const res = await api('payroll_employee_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const el = document.getElementById('viewContainer');
      if (el) await payroll(el);
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openTarifBpjsModal() {
  const s = _payState.cache?.settings || {};
  openModal('⚙ Tarif BPJS & Jadwal Cair Gaji', `
    <form id="bpjsRateForm">
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">BPJS KS — Potongan Karyawan (%)</label>
          <input class="input mono" type="number" step="0.1" min="0" name="bpjs_ks_emp_pct" value="${Number(s.bpjs_ks_emp_pct ?? 1.0)}">
        </div>
        <div class="form-group">
          <label class="form-label">BPJS KS — Tanggungan Kantor (%)</label>
          <input class="input mono" type="number" step="0.1" min="0" name="bpjs_ks_comp_pct" value="${Number(s.bpjs_ks_comp_pct ?? 4.0)}">
        </div>
        <div class="form-group">
          <label class="form-label">BPJS TK — Potongan Karyawan (%)</label>
          <input class="input mono" type="number" step="0.1" min="0" name="bpjs_tk_emp_pct" value="${Number(s.bpjs_tk_emp_pct ?? 2.0)}">
        </div>
        <div class="form-group">
          <label class="form-label">BPJS TK — Tanggungan Kantor (%)</label>
          <input class="input mono" type="number" step="0.1" min="0" name="bpjs_tk_comp_pct" value="${Number(s.bpjs_tk_comp_pct ?? 3.7)}">
        </div>
        <div class="form-group">
          <label class="form-label">Plafon Upah BPJS KS (Rp)</label>
          <input class="input mono" type="number" step="100000" min="0" name="bpjs_salary_cap_ks" value="${Number(s.bpjs_salary_cap_ks ?? 12000000)}">
        </div>
        <div class="form-group">
          <label class="form-label">Tanggal Pembayaran / Gajian (1–28)</label>
          <input class="input mono" type="number" min="1" max="28" name="pay_day" value="${Number(s.pay_day ?? 13)}">
        </div>
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">💾 Simpan Tarif &amp; Jadwal</button>
      </div>
    </form>
  `, 540);
  document.getElementById('bpjsRateForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    try {
      const res = await api('payroll_settings_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const el = document.getElementById('viewContainer');
      if (el) await payroll(el);
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function openPayrollSlipModal(empId) {
  try {
    const res = await api('payroll_slip_detail', { params: { employee_id: empId, period: currentPayPeriod() } });
    const slip = res.data || {};
    const emp = slip.employee || {};
    const incLines = slip.incentive_lines || [];
    const dedLines = slip.deduction_lines || [];
    openModal(`📄 Slip Gaji — ${esc(emp.full_name)} (${esc(slip.period)})`, `
      <div style="display:grid;gap:12px;">
        <div style="display:flex;justify-content:space-between;background:#f8fafc;padding:12px 14px;border-radius:10px;border:1px solid var(--border);font-size:12.5px;">
          <div><b>${esc(emp.full_name)}</b><div class="text-muted">${esc(emp.position)} • ${esc(emp.employee_code)}</div></div>
          <div style="text-align:right;"><b>${esc(emp.bank_name)} ${esc(emp.bank_account)}</b><div class="text-muted">a.n ${esc(emp.bank_holder)}</div></div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
          <div style="border:1px solid var(--border);border-radius:10px;padding:12px;">
            <div style="font-size:11px;font-weight:800;text-transform:uppercase;color:#059669;margin-bottom:8px;">Penerimaan &amp; Bonus</div>
            <div class="hr-slip-row"><span>Gaji Pokok</span><b>${fmtRp(emp.base_salary)}</b></div>
            <div class="hr-slip-row"><span>Tunjangan Tetap</span><b>${fmtRp(emp.allowances_total)}</b></div>
            ${incLines.map(i => `<div class="hr-slip-row"><span>${esc(i.title)}</span><b style="color:#059669;">+${fmtRp(i.amount)}</b></div>`).join('')}
          </div>
          <div style="border:1px solid var(--border);border-radius:10px;padding:12px;">
            <div style="font-size:11px;font-weight:800;text-transform:uppercase;color:var(--rose);margin-bottom:8px;">Potongan BPJS &amp; Kasbon</div>
            <div class="hr-slip-row"><span>BPJS KS (${emp.bpjs_ks_pct}%)</span><b>-${fmtRp(emp.bpjs_ks_emp)}</b></div>
            <div class="hr-slip-row"><span>BPJS TK (${emp.bpjs_tk_pct}%)</span><b>-${fmtRp(emp.bpjs_tk_emp)}</b></div>
            ${dedLines.map(d => `<div class="hr-slip-row"><span>${esc(d.title)}</span><b style="color:var(--rose);">-${fmtRp(d.amount)}</b></div>`).join('')}
          </div>
        </div>
        <div style="display:flex;justify-content:space-between;align-items:center;background:#0f172a;color:#fff;padding:12px 16px;border-radius:10px;">
          <span style="font-size:12.5px;font-weight:700;">TAKE HOME PAY (GAJI BERSIH)</span>
          <b class="mono" style="font-size:18px;">${fmtRp(emp.net_salary)}</b>
        </div>
        <div class="text-muted" style="font-size:11.5px;">Tunjangan BPJS Kantor (Benefit): <b>${fmtRp(emp.bpjs_comp_total)}</b> • Memo: ${esc(slip.memo || '')}</div>
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Tutup</button>
        <a class="btn btn-primary" target="_blank" href="print.php?type=payslip&employee_id=${emp.employee_id}&period=${encodeURIComponent(slip.period)}">🖨️ Cetak Slip PDF</a>
      </div>
    `, 660);
  } catch (err) { toast(err.message, 'error'); }
}

function openQuickAdjModal(empId, adjType = 'incentive') {
  const row = (_payState.cache?.items || []).find(x => Number(x.employee_id) === Number(empId));
  if (!row) return;
  openAdjustmentModal({ employee_id: empId, adj_type: adjType, period: currentPayPeriod() }, async () => {
    const el = document.getElementById('viewContainer');
    if (el) await payroll(el);
  });
}

function openPayrollDisburseModal(empId) {
  const d = _payState.cache || {};
  const accs = d.cash_accounts || [];
  const prov = d.settings?.disburse_provider || 'manual';
  const target = empId ? (d.items || []).find(x => Number(x.employee_id) === Number(empId)) : null;
  const title = target ? `⚡ Cairkan Gaji — ${esc(target.full_name)}` : `⚡ Cairkan Semua Gaji (${d.summary?.waiting_count || 0} Staf)`;

  openModal(title, `
    <form id="disbursePayForm">
      <div style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:12px;margin-bottom:14px;font-size:12.5px;">
        ${target
          ? `Nominal Take Home Pay: <b class="mono" style="color:#059669;">${fmtRp(target.net_salary)}</b> ke <b>${esc(target.bank_name)} ${esc(target.bank_account)}</b>`
          : `Mencairkan semua staf berstatus <b>MENUNGGU</b> pada periode <b>${esc(currentPayPeriod())}</b>. Pengeluaran otomatis dicatat ke <b>Keuangan & Buku Kas Global</b>.`}
      </div>
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Metode / Provider Transfer</label>
          <select class="input" name="provider">
            <option value="manual" ${prov === 'manual' ? 'selected' : ''}>Manual Cash / Bank Transfer</option>
            <option value="flip" ${prov === 'flip' ? 'selected' : ''}>Flip for Business</option>
            <option value="xendit" ${prov === 'xendit' ? 'selected' : ''}>Xendit (XenDisburse)</option>
            <option value="duitku" ${prov === 'duitku' ? 'selected' : ''}>Duitku Disbursement</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Sumber Akun Kas / Bank</label>
          <select class="input" name="cash_account_id">
            ${accs.map(a => `<option value="${a.id}">${esc(a.name)}</option>`).join('')}
          </select>
        </div>
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-success">⚡ Konfirmasi Cairkan Sekarang</button>
      </div>
    </form>
  `, 520);

  document.getElementById('disbursePayForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.period = currentPayPeriod();
    if (target) body.employee_id = target.employee_id;
    try {
      const res = await api(target ? 'payroll_disburse' : 'payroll_disburse_batch', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const el = document.getElementById('viewContainer');
      if (el) await payroll(el);
    } catch (err) { toast(err.message, 'error'); }
  });
}

// =========================================================================
// 2. INSENTIF & POTONGAN
// =========================================================================
async function incentives(el) {
  const res = await api('payroll_adjustments', {
    params: {
      all_time: _adjState.all_time ? 1 : 0,
      month: _adjState.month,
      year: _adjState.year,
      employee_id: _adjState.employee_id,
      area: _adjState.area,
      adj_type: _adjState.adj_type,
      source_mode: _adjState.source_mode,
      payout_status: _adjState.payout_status,
      category: _adjState.category,
      q: _adjState.q,
    },
  });
  _adjState.cache = res.data || {};
  renderAdjustmentsView(el);
}

function renderAdjustmentsView(el) {
  const d = _adjState.cache || {};
  const s = d.summary || {};
  const tc = d.tab_counts || {};
  const items = d.items || [];
  const emps = d.employees || [];
  const areas = d.areas || [];
  const catNames = d.category_names || [];
  const yearNow = new Date().getFullYear();
  const years = [];
  for (let y = yearNow - 2; y <= yearNow + 2; y++) years.push(y);

  const tabPill = (label, count, active, onclickFn, accent = '') => `
    <button type="button" class="hr-tab-btn ${active ? 'active' : ''}" onclick="${onclickFn}">
      <span>${label}</span>
      <span class="hr-tab-count ${accent}">${count}</span>
    </button>
  `;

  el.innerHTML = `
    <div class="hr-top-bar">
      <div>
        <h3 style="margin:0;font-size:16px;font-weight:800;">Insentif &amp; Potongan</h3>
        <div class="text-muted" style="font-size:12px;">Daftar semua bonus, insentif, dan potongan karyawan</div>
      </div>
      <div style="display:flex;gap:8px;align-items:center;">
        <button type="button" class="btn btn-primary btn-sm" onclick="Views.openAdjustmentModal()">+ Tambah Manual</button>
      </div>
    </div>

    <div class="grid-kpi" style="margin-top:14px;">
      <div class="kpi-card">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;">
          <div>
            <div class="kpi-label">TOTAL INSENTIF</div>
            <div class="kpi-value" style="color:#059669;margin-top:6px;">${fmtRp(s.total_incentive || 0)}</div>
            <div class="kpi-meta">Siap Cair: ${fmtRp(s.incentive_ready_finance || 0)} • Gaji: ${fmtRp(s.incentive_pending_payroll || 0)} • Cair: ${fmtRp(s.incentive_disbursed || 0)}</div>
          </div>
          <div class="hr-kpi-ico" style="background:#ecfdf5;color:#059669;">↗</div>
        </div>
      </div>
      <div class="kpi-card">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;">
          <div>
            <div class="kpi-label">TOTAL POTONGAN</div>
            <div class="kpi-value" style="color:var(--rose);margin-top:6px;">${fmtRp(s.total_deduction || 0)}</div>
            <div class="kpi-meta">Potongan Auto: ${Number(s.deduction_auto_count || 0)} • Potongan Manual: ${Number(s.deduction_manual_count || 0)}</div>
          </div>
          <div class="hr-kpi-ico" style="background:#ffe4e6;color:#e11d48;">↘</div>
        </div>
      </div>
      <div class="kpi-card">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;">
          <div>
            <div class="kpi-label">KOMPONEN OTOMATIS</div>
            <div class="kpi-value" style="margin-top:6px;">${Number(s.auto_total || 0)}</div>
            <div class="kpi-meta">Insentif: ${Number(s.auto_incentive_count || 0)} • Potongan: ${Number(s.auto_deduction_count || 0)}</div>
          </div>
          <div class="hr-kpi-ico" style="background:#eef2ff;color:#4f46e5;">⚡</div>
        </div>
      </div>
      <div class="kpi-card">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;">
          <div>
            <div class="kpi-label">KOMPONEN MANUAL</div>
            <div class="kpi-value" style="margin-top:6px;">${Number(s.manual_total || 0)}</div>
            <div class="kpi-meta">Insentif: ${Number(s.manual_incentive_count || 0)} • Potongan: ${Number(s.manual_deduction_count || 0)}</div>
          </div>
          <div class="hr-kpi-ico" style="background:#f0fdf4;color:#16a34a;">📝</div>
        </div>
      </div>
    </div>

    <div class="card" style="margin-top:14px;">
      <div class="card-header" style="padding-bottom:10px;">
        <div style="display:flex;align-items:center;gap:8px;">
          <span style="font-size:12px;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:var(--text-secondary);">▽ FILTER INSENTIF &amp; POTONGAN</span>
          <span class="badge badge-success" style="font-size:10.5px;">${_adjState.all_time ? 'Semua Waktu' : `${MONTHS_ID[_adjState.month - 1]} ${_adjState.year}`}</span>
        </div>
        <button type="button" class="btn btn-ghost btn-xs" onclick="Views.toggleAdjAllTime()">📅 Mode: ${_adjState.all_time ? 'Semua Waktu' : 'Bulan &amp; Tahun'}</button>
      </div>
      <div class="hr-filter-grid">
        <div>
          <label class="hr-flbl">Bulan</label>
          <select id="adjMonthSel" class="input input-sm" ${_adjState.all_time ? 'disabled' : ''} onchange="Views.applyAdjFilters()">
            ${MONTHS_ID.map((m, idx) => `<option value="${idx + 1}" ${_adjState.month === (idx + 1) ? 'selected' : ''}>${m}</option>`).join('')}
          </select>
        </div>
        <div>
          <label class="hr-flbl">Tahun</label>
          <select id="adjYearSel" class="input input-sm" ${_adjState.all_time ? 'disabled' : ''} onchange="Views.applyAdjFilters()">
            ${years.map(y => `<option value="${y}" ${_adjState.year === y ? 'selected' : ''}>${y}</option>`).join('')}
          </select>
        </div>
        <div>
          <label class="hr-flbl">Karyawan / Staf</label>
          <select id="adjEmpSel" class="input input-sm" onchange="Views.applyAdjFilters()">
            <option value="all" ${_adjState.employee_id === 'all' ? 'selected' : ''}>Semua Karyawan</option>
            ${emps.map(e => `<option value="${e.id}" ${String(_adjState.employee_id) === String(e.id) ? 'selected' : ''}>${esc(e.full_name)}</option>`).join('')}
          </select>
        </div>
        <div>
          <label class="hr-flbl">Area / Wilayah</label>
          <select id="adjAreaSel" class="input input-sm" onchange="Views.applyAdjFilters()">
            <option value="all" ${_adjState.area === 'all' ? 'selected' : ''}>Semua Wilayah</option>
            ${areas.map(a => `<option value="${esc(a)}" ${_adjState.area === a ? 'selected' : ''}>${esc(a)}</option>`).join('')}
          </select>
        </div>
        <div>
          <label class="hr-flbl">Tipe Transaksi</label>
          <select id="adjTypeSel" class="input input-sm" onchange="Views.applyAdjFilters()">
            <option value="all" ${_adjState.adj_type === 'all' ? 'selected' : ''}>Semua Tipe</option>
            <option value="incentive" ${_adjState.adj_type === 'incentive' ? 'selected' : ''}>Insentif / Bonus</option>
            <option value="deduction" ${_adjState.adj_type === 'deduction' ? 'selected' : ''}>Potongan / Kasbon</option>
          </select>
        </div>
        <div>
          <label class="hr-flbl">Mode Transaksi</label>
          <select id="adjModeSel" class="input input-sm" onchange="Views.applyAdjFilters()">
            <option value="all" ${_adjState.source_mode === 'all' ? 'selected' : ''}>Semua Mode</option>
            <option value="auto" ${_adjState.source_mode === 'auto' ? 'selected' : ''}>Auto (Otomatis)</option>
            <option value="manual" ${_adjState.source_mode === 'manual' ? 'selected' : ''}>Manual</option>
          </select>
        </div>
        <div>
          <label class="hr-flbl">Status Pencairan</label>
          <select id="adjStatusSel" class="input input-sm" onchange="Views.applyAdjFilters()">
            <option value="all" ${_adjState.payout_status === 'all' ? 'selected' : ''}>Semua Status</option>
            <option value="ready_finance" ${_adjState.payout_status === 'ready_finance' ? 'selected' : ''}>Siap Cair (Finance)</option>
            <option value="pending_payroll" ${_adjState.payout_status === 'pending_payroll' ? 'selected' : ''}>Gabung Gaji (Pending)</option>
            <option value="disbursed" ${_adjState.payout_status === 'disbursed' ? 'selected' : ''}>Sudah Cair</option>
          </select>
        </div>
        <div>
          <label class="hr-flbl">Kategori Komponen</label>
          <select id="adjCatSel" class="input input-sm" onchange="Views.applyAdjFilters()">
            <option value="all" ${_adjState.category === 'all' ? 'selected' : ''}>Semua Kategori</option>
            ${catNames.map(c => `<option value="${esc(c)}" ${_adjState.category === c ? 'selected' : ''}>${esc(c)}</option>`).join('')}
          </select>
        </div>
        <div>
          <label class="hr-flbl">Pencarian Bebas</label>
          <input id="adjSearchInp" class="input input-sm" placeholder="🔍 Cari nama, ket..." value="${esc(_adjState.q)}" onkeydown="if(event.key==='Enter')Views.applyAdjFilters()">
        </div>
      </div>
    </div>

    <div class="card" style="margin-top:14px;">
      <div class="hr-tab-strip">
        ${tabPill('Semua', tc.all || 0, _adjState.adj_type === 'all' && _adjState.source_mode === 'all' && _adjState.payout_status === 'all', "Views.setAdjQuickTab('all')")}
        ${tabPill('Insentif', tc.incentive || 0, _adjState.adj_type === 'incentive' && _adjState.payout_status === 'all', "Views.setAdjQuickTab('incentive')", 'green')}
        ${tabPill('Potongan', tc.deduction || 0, _adjState.adj_type === 'deduction', "Views.setAdjQuickTab('deduction')", 'rose')}
        ${tabPill('Auto', tc.auto || 0, _adjState.source_mode === 'auto', "Views.setAdjQuickTab('auto')")}
        ${tabPill('Manual', tc.manual || 0, _adjState.source_mode === 'manual', "Views.setAdjQuickTab('manual')")}
        ${tabPill('⚡ Siap Cair (Finance)', tc.ready_finance || 0, _adjState.payout_status === 'ready_finance', "Views.setAdjQuickTab('ready_finance')", 'gold')}
        ${tabPill('Belum Cair (Gaji)', tc.pending_payroll || 0, _adjState.payout_status === 'pending_payroll', "Views.setAdjQuickTab('pending_payroll')", 'gold')}
        ${tabPill('Sudah Cair', tc.disbursed || 0, _adjState.payout_status === 'disbursed', "Views.setAdjQuickTab('disbursed')", 'green')}
      </div>

      ${_adjState.selected.size > 0 ? `
        <div style="display:flex;justify-content:space-between;align-items:center;padding:8px 14px;background:#eef2ff;border-bottom:1px solid #c7d2fe;">
          <span style="font-size:12.5px;font-weight:700;color:#4338ca;">${_adjState.selected.size} item dipilih</span>
          <div style="display:flex;gap:8px;">
            <button type="button" class="btn btn-success btn-xs" onclick="Views.disburseAdjBatch()">⚡ Cairkan Terpilih</button>
            <button type="button" class="btn btn-danger-soft btn-xs" onclick="Views.deleteAdjBatch()">🗑️ Hapus Terpilih</button>
          </div>
        </div>
      ` : ''}

      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th style="width:32px;"><input type="checkbox" onchange="Views.toggleSelectAllAdj(this.checked)"></th>
              <th>KARYAWAN &amp; AREA</th>
              <th>TIPE</th>
              <th>MODE</th>
              <th>JUMLAH</th>
              <th>KETERANGAN</th>
              <th>TANGGAL</th>
              <th class="text-right">AKSI</th>
            </tr>
          </thead>
          <tbody>
            ${items.length ? items.map(it => {
              const isInc = it.adj_type === 'incentive';
              const isDisb = it.payout_status === 'disbursed';
              const pLbl = isDisb ? '✓ Sudah Cair' : (it.payout_status === 'ready_finance' ? '⚡ Siap Cair' : '⏳ Gabung Gaji (Pending)');
              const pCls = isDisb ? 'badge-success' : (it.payout_status === 'ready_finance' ? 'badge-warning' : 'badge-muted');
              return `
                <tr>
                  <td><input type="checkbox" ${_adjState.selected.has(it.id) ? 'checked' : ''} onchange="Views.toggleAdjRow(${it.id}, this.checked)"></td>
                  <td>
                    <div style="font-weight:700;">${esc(it.full_name)}</div>
                    ${it.area_name ? `<div style="margin-top:2px;"><span class="badge badge-info" style="font-size:10px;padding:1px 6px;">📍 ${esc(it.area_name)}</span></div>` : ''}
                  </td>
                  <td><span class="badge ${isInc ? 'badge-info' : 'badge-danger'}">${isInc ? 'Insentif' : 'Potongan'}</span></td>
                  <td><span class="badge ${it.source_mode === 'auto' ? 'badge-purple' : 'badge-muted'}">${it.source_mode === 'auto' ? 'Auto' : 'Manual'}</span></td>
                  <td class="mono" style="font-weight:800;color:${isInc ? '#059669' : 'var(--rose)'};">${isInc ? '+' : '-'}${fmtRp(it.amount)}</td>
                  <td>
                    <div style="font-weight:600;">${esc(it.title)}</div>
                    ${it.notes ? `<div class="text-muted" style="font-size:11.5px;">${esc(it.notes)}</div>` : ''}
                  </td>
                  <td>
                    <div style="font-size:12px;">${esc(fmtDateShortId(it.tx_date))}</div>
                    <div style="margin-top:2px;"><span class="badge ${pCls}" style="font-size:10px;padding:1px 6px;">${pLbl}</span></div>
                  </td>
                  <td class="text-right" style="white-space:nowrap;">
                    ${!isDisb && isInc ? `<button type="button" class="btn btn-success btn-xs" onclick="Views.disburseSingleAdj(${it.id})">⚡ Cairkan</button>` : ''}
                    ${!isDisb ? `<button type="button" class="btn btn-danger-soft btn-xs" onclick="Views.deleteSingleAdj(${it.id})">🗑️</button>` : '<span class="text-muted" style="font-size:11px;">Terkunci</span>'}
                  </td>
                </tr>
              `;
            }).join('') : '<tr><td colspan="8" class="text-center text-muted" style="padding:36px;">Belum ada data insentif atau potongan pada filter ini.</td></tr>'}
          </tbody>
        </table>
      </div>
    </div>
  `;
}

async function applyAdjFilters() {
  _adjState.month = Number(document.getElementById('adjMonthSel')?.value || _adjState.month);
  _adjState.year = Number(document.getElementById('adjYearSel')?.value || _adjState.year);
  _adjState.employee_id = document.getElementById('adjEmpSel')?.value || 'all';
  _adjState.area = document.getElementById('adjAreaSel')?.value || 'all';
  _adjState.adj_type = document.getElementById('adjTypeSel')?.value || 'all';
  _adjState.source_mode = document.getElementById('adjModeSel')?.value || 'all';
  _adjState.payout_status = document.getElementById('adjStatusSel')?.value || 'all';
  _adjState.category = document.getElementById('adjCatSel')?.value || 'all';
  _adjState.q = document.getElementById('adjSearchInp')?.value || '';
  const el = document.getElementById('viewContainer');
  if (el) await incentives(el);
}

async function toggleAdjAllTime() {
  _adjState.all_time = !_adjState.all_time;
  const el = document.getElementById('viewContainer');
  if (el) await incentives(el);
}

async function setAdjQuickTab(mode) {
  _adjState.adj_type = 'all';
  _adjState.source_mode = 'all';
  _adjState.payout_status = 'all';
  if (mode === 'incentive' || mode === 'deduction') _adjState.adj_type = mode;
  else if (mode === 'auto' || mode === 'manual') _adjState.source_mode = mode;
  else if (['ready_finance', 'pending_payroll', 'disbursed'].includes(mode)) _adjState.payout_status = mode;
  const el = document.getElementById('viewContainer');
  if (el) await incentives(el);
}

function toggleSelectAllAdj(checked) {
  _adjState.selected.clear();
  if (checked) (_adjState.cache?.items || []).forEach(it => _adjState.selected.add(it.id));
  const el = document.getElementById('viewContainer');
  if (el) renderAdjustmentsView(el);
}

function toggleAdjRow(id, checked) {
  if (checked) _adjState.selected.add(Number(id));
  else _adjState.selected.delete(Number(id));
  const el = document.getElementById('viewContainer');
  if (el) renderAdjustmentsView(el);
}

async function openAdjustmentModal(preset = {}, onDone = null) {
  let emps = _adjState.cache?.employees || _payState.cache?.items || [];
  let cats = _adjState.cache?.categories || _catState.cache?.items || [];
  if (!emps.length || !cats.length) {
    try {
      const [ar, cr] = await Promise.all([api('payroll_adjustments', { params: { all_time: 1 } }), api('payroll_categories')]);
      emps = ar.data?.employees || [];
      cats = cr.data?.items || [];
    } catch (_) {}
  }

  const defType = preset.adj_type || 'incentive';
  const today = new Date().toISOString().slice(0, 10);

  openModal('+ Tambah Insentif / Potongan', `
    <form id="adjCreateForm">
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Jenis</label>
          <select id="adjFormType" class="input" name="adj_type">
            <option value="incentive" ${defType === 'incentive' ? 'selected' : ''}>Bonus / Insentif</option>
            <option value="deduction" ${defType === 'deduction' ? 'selected' : ''}>Potongan / Kasbon / Denda</option>
          </select>
        </div>
        <div class="form-group full">
          <label class="form-label">Karyawan</label>
          <select class="input" name="employee_id" required>
            <option value="">Pilih Karyawan</option>
            ${emps.map(e => {
              const id = e.id || e.employee_id;
              return `<option value="${id}" ${Number(preset.employee_id || 0) === Number(id) ? 'selected' : ''}>${esc(e.full_name)} ${e.position ? `(${esc(e.position)})` : ''}</option>`;
            }).join('')}
          </select>
        </div>
        <div class="form-group full">
          <label class="form-label">Tanggal</label>
          <input class="input" type="date" name="tx_date" value="${today}" required>
        </div>
        <div class="form-group full">
          <label class="form-label">Kategori Master (Opsional)</label>
          <select id="adjFormCatSel" class="input" name="category_id">
            <option value="">-- Pilih dari Master Kategori --</option>
            ${cats.map(c => `<option value="${c.id}" data-amt="${Number(c.default_amount || 0)}" data-name="${esc(c.name)}">${esc(c.name)} (${c.adj_type === 'incentive' ? 'Insentif' : 'Potongan'})</option>`).join('')}
          </select>
        </div>
        <div class="form-group full">
          <label class="form-label">Nominal (Rp)</label>
          <input id="adjFormAmt" class="input mono" type="number" min="1" step="500" name="amount" required placeholder="Contoh: 50000">
        </div>
        <div class="form-group full">
          <label class="form-label">Kategori / Keterangan</label>
          <input id="adjFormTitle" class="input" name="title" list="adjCatSuggestions" placeholder="Pilih atau ketik keterangan...">
          <datalist id="adjCatSuggestions">${cats.map(c => `<option value="${esc(c.name)}">`).join('')}</datalist>
        </div>
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Data</button>
      </div>
    </form>
  `, 460);

  document.getElementById('adjFormCatSel')?.addEventListener('change', (e) => {
    const opt = e.target.selectedOptions[0];
    if (!opt || !opt.value) return;
    const amt = Number(opt.dataset.amt || 0);
    const name = opt.dataset.name || '';
    const amtEl = document.getElementById('adjFormAmt');
    const titleEl = document.getElementById('adjFormTitle');
    if (amt > 0 && amtEl) amtEl.value = amt;
    if (name && titleEl && !titleEl.value.trim()) titleEl.value = name;
  });

  document.getElementById('adjCreateForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    if (preset.period) body.period = preset.period;
    try {
      const res = await api('payroll_adjustment_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      if (typeof onDone === 'function') await onDone();
      else {
        const el = document.getElementById('viewContainer');
        if (el) await incentives(el);
      }
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function disburseSingleAdj(id) {
  if (!confirm('Cairkan komponen insentif ini sekarang dan catat sebagai pengeluaran ke Buku Kas Global?')) return;
  try {
    const accs = _adjState.cache?.cash_accounts || [];
    const res = await api('payroll_adjustment_disburse', { method: 'POST', body: { ids: [id], cash_account_id: accs[0]?.id || null } });
    toast(res.message, 'success');
    _adjState.selected.delete(Number(id));
    const el = document.getElementById('viewContainer');
    if (el) await incentives(el);
  } catch (err) { toast(err.message, 'error'); }
}

async function disburseAdjBatch() {
  const ids = Array.from(_adjState.selected);
  if (!ids.length) return;
  if (!confirm(`Cairkan ${ids.length} insentif terpilih ke Keuangan & Buku Kas Global?`)) return;
  try {
    const accs = _adjState.cache?.cash_accounts || [];
    const res = await api('payroll_adjustment_disburse', { method: 'POST', body: { ids, cash_account_id: accs[0]?.id || null } });
    toast(res.message, 'success');
    _adjState.selected.clear();
    const el = document.getElementById('viewContainer');
    if (el) await incentives(el);
  } catch (err) { toast(err.message, 'error'); }
}

async function deleteSingleAdj(id) {
  if (!confirm('Hapus item insentif/potongan ini?')) return;
  try {
    const res = await api('payroll_adjustment_delete', { method: 'POST', body: { ids: [id] } });
    toast(res.message, 'warning');
    _adjState.selected.delete(Number(id));
    const el = document.getElementById('viewContainer');
    if (el) await incentives(el);
  } catch (err) { toast(err.message, 'error'); }
}

async function deleteAdjBatch() {
  const ids = Array.from(_adjState.selected);
  if (!ids.length || !confirm(`Hapus ${ids.length} item terpilih?`)) return;
  try {
    const res = await api('payroll_adjustment_delete', { method: 'POST', body: { ids } });
    toast(res.message, 'warning');
    _adjState.selected.clear();
    const el = document.getElementById('viewContainer');
    if (el) await incentives(el);
  } catch (err) { toast(err.message, 'error'); }
}

// =========================================================================
// 3. MASTER INSENTIF & POTONGAN
// =========================================================================
async function incentive_categories(el) {
  const res = await api('payroll_categories', { params: { adj_type: _catState.adj_type, q: _catState.q } });
  _catState.cache = res.data || {};
  renderCategoriesView(el);
}

function renderCategoriesView(el) {
  const d = _catState.cache || {};
  const s = d.summary || {};
  const items = d.items || [];

  el.innerHTML = `
    <div class="hr-top-bar">
      <div style="display:flex;align-items:center;gap:12px;">
        <div class="hr-period-ico" style="background:#eef2ff;color:#4f46e5;">⚖️</div>
        <div>
          <h3 style="margin:0;font-size:17px;font-weight:800;">Master Insentif &amp; Potongan</h3>
          <div class="text-muted" style="font-size:12px;">Kelola pos kategori insentif pendapatan tambahan dan potongan gaji karyawan</div>
        </div>
      </div>
      <button type="button" class="btn btn-primary btn-sm" onclick="Views.openCategoryModal(0)">+ Tambah Kategori</button>
    </div>

    <div class="grid-kpi" style="margin-top:14px;">
      <div class="kpi-card">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;">
          <div>
            <div class="kpi-label">TOTAL KATEGORI</div>
            <div class="kpi-value" style="margin-top:6px;">${Number(s.total || 0)}</div>
            <div class="kpi-meta">Semua pos insentif &amp; potongan</div>
          </div>
          <div class="hr-kpi-ico" style="background:#eef2ff;color:#4f46e5;">🧾</div>
        </div>
      </div>
      <div class="kpi-card">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;">
          <div>
            <div class="kpi-label" style="color:#059669;">JENIS INSENTIF</div>
            <div class="kpi-value" style="color:#059669;margin-top:6px;">${Number(s.incentive_count || 0)}</div>
            <div class="kpi-meta" style="color:#059669;">Penambah gaji / komisi</div>
          </div>
          <div class="hr-kpi-ico" style="background:#ecfdf5;color:#059669;">↗</div>
        </div>
      </div>
      <div class="kpi-card">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;">
          <div>
            <div class="kpi-label" style="color:var(--rose);">JENIS POTONGAN</div>
            <div class="kpi-value" style="color:var(--rose);margin-top:6px;">${Number(s.deduction_count || 0)}</div>
            <div class="kpi-meta" style="color:var(--rose);">Pengurang kasbon / denda</div>
          </div>
          <div class="hr-kpi-ico" style="background:#ffe4e6;color:#e11d48;">↘</div>
        </div>
      </div>
      <div class="kpi-card">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;">
          <div>
            <div class="kpi-label" style="color:#4f46e5;">KATEGORI AKTIF</div>
            <div class="kpi-value" style="color:#4f46e5;margin-top:6px;">${Number(s.active_count || 0)}</div>
            <div class="kpi-meta" style="color:#4f46e5;">Siap digunakan payroll</div>
          </div>
          <div class="hr-kpi-ico" style="background:#eff6ff;color:#2563eb;">✓</div>
        </div>
      </div>
    </div>

    <div class="card" style="margin-top:14px;">
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
        <input id="catSearchInp" class="input input-sm" style="width:260px;" placeholder="🔍 Cari nama atau keterangan kategori..." value="${esc(_catState.q)}" onkeydown="if(event.key==='Enter')Views.applyCatFilters()">
        <div style="display:flex;gap:6px;background:#f8fafc;padding:4px;border-radius:10px;border:1px solid var(--border);">
          <button type="button" class="hr-tab-btn ${_catState.adj_type === 'all' ? 'active' : ''}" onclick="Views.setCatFilter('all')">Semua <span class="hr-tab-count">${Number(s.total || 0)}</span></button>
          <button type="button" class="hr-tab-btn ${_catState.adj_type === 'incentive' ? 'active' : ''}" onclick="Views.setCatFilter('incentive')"><span style="color:#059669;">●</span> Insentif <span class="hr-tab-count green">${Number(s.incentive_count || 0)}</span></button>
          <button type="button" class="hr-tab-btn ${_catState.adj_type === 'deduction' ? 'active' : ''}" onclick="Views.setCatFilter('deduction')"><span style="color:var(--rose);">●</span> Potongan <span class="hr-tab-count rose">${Number(s.deduction_count || 0)}</span></button>
        </div>
      </div>

      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>NAMA KATEGORI</th>
              <th>TIPE</th>
              <th>MODE</th>
              <th>NOMINAL DEFAULT</th>
              <th>KETERANGAN</th>
              <th>STATUS AKTIF</th>
              <th class="text-right">AKSI</th>
            </tr>
          </thead>
          <tbody>
            ${items.length ? items.map(c => {
              const isInc = c.adj_type === 'incentive';
              const isOn = Number(c.is_active) === 1;
              return `
                <tr>
                  <td>
                    <div style="font-weight:700;">${esc(c.name)}</div>
                    <div style="font-size:11px;color:${isOn ? '#059669' : '#94a3b8'};">● ${isOn ? 'Aktif dalam Sistem' : 'Nonaktif'}</div>
                  </td>
                  <td><span class="badge ${isInc ? 'badge-success' : 'badge-danger'}">${isInc ? '+ Insentif' : '— Potongan'}</span></td>
                  <td><span class="badge ${c.calc_mode === 'auto' ? 'badge-purple' : 'badge-muted'}">${c.calc_mode === 'auto' ? '⚡ Auto' : '👆 Manual'}</span></td>
                  <td class="mono" style="font-weight:700;">${fmtRp(c.default_amount)}</td>
                  <td class="text-muted" style="font-size:12px;">${esc(c.description || '-')}</td>
                  <td>
                    <label class="hr-switch">
                      <input type="checkbox" ${isOn ? 'checked' : ''} onchange="Views.toggleCategoryItem(${c.id})">
                      <span class="hr-slider"></span>
                    </label>
                  </td>
                  <td class="text-right" style="white-space:nowrap;">
                    <button type="button" class="btn btn-ghost btn-xs" onclick="Views.openCategoryModal(${c.id})">✏️</button>
                    <button type="button" class="btn btn-danger-soft btn-xs" onclick="Views.deleteCategoryItem(${c.id}, '${escJs(c.name)}')">🗑️</button>
                  </td>
                </tr>
              `;
            }).join('') : '<tr><td colspan="7" class="text-center text-muted" style="padding:36px;">Belum ada kategori.</td></tr>'}
          </tbody>
        </table>
      </div>
    </div>
  `;
}

async function applyCatFilters() {
  _catState.q = document.getElementById('catSearchInp')?.value || '';
  const el = document.getElementById('viewContainer');
  if (el) await incentive_categories(el);
}

async function setCatFilter(type) {
  _catState.adj_type = type;
  const el = document.getElementById('viewContainer');
  if (el) await incentive_categories(el);
}

async function toggleCategoryItem(id) {
  try {
    const res = await api('payroll_category_toggle', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const el = document.getElementById('viewContainer');
    if (el) await incentive_categories(el);
  } catch (err) { toast(err.message, 'error'); }
}

async function deleteCategoryItem(id, name) {
  if (!confirm(`Hapus kategori '${name}'?`)) return;
  try {
    const res = await api(`payroll_category_delete&id=${id}`, { method: 'POST' });
    toast(res.message, 'warning');
    const el = document.getElementById('viewContainer');
    if (el) await incentive_categories(el);
  } catch (err) { toast(err.message, 'error'); }
}

function openCategoryModal(id = 0) {
  const c = id ? (_catState.cache?.items || []).find(x => Number(x.id) === Number(id)) : null;
  const presets = [
    { name: 'Insentif Lembur', type: 'incentive', mode: 'manual', amt: 50000, desc: 'Tambahan upah lembur di luar jam kerja reguler' },
    { name: 'Insentif On-Call', type: 'incentive', mode: 'manual', amt: 75000, desc: 'Kompensasi siaga on-call penanganan gangguan NOC' },
    { name: 'Bonus Target Bulanan', type: 'incentive', mode: 'manual', amt: 250000, desc: 'Bonus pencapaian target bulanan staf' },
    { name: 'Tunjangan Khusus', type: 'incentive', mode: 'manual', amt: 100000, desc: 'Tunjangan penugasan khusus' },
  ];

  openModal(c ? `Edit Kategori — ${esc(c.name)}` : 'Tambah Kategori Baru', `
    <form id="catSaveForm">
      <input type="hidden" name="id" value="${c?.id || ''}">
      <div style="margin-bottom:12px;">
        <div style="font-size:11px;font-weight:800;letter-spacing:.05em;color:var(--text-secondary);margin-bottom:6px;">REKOMENDASI CEPAT (KLIK UNTUK MEMILIH):</div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          ${presets.map((p, idx) => `<button type="button" class="btn btn-soft-green btn-xs" onclick="Views.fillCatPreset(${idx})">${esc(p.name)}</button>`).join('')}
        </div>
      </div>
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">NAMA KATEGORI *</label>
          <input id="catInpName" class="input" name="name" required value="${esc(c?.name || '')}" placeholder="Contoh: Insentif Lembur / Kasbon Karyawan">
        </div>
        <div class="form-group">
          <label class="form-label">TIPE *</label>
          <select id="catInpType" class="input" name="adj_type">
            <option value="incentive" ${(c?.adj_type || 'incentive') === 'incentive' ? 'selected' : ''}>+ Insentif (Penambah)</option>
            <option value="deduction" ${c?.adj_type === 'deduction' ? 'selected' : ''}>— Potongan (Pengurang)</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">MODE PERHITUNGAN *</label>
          <select id="catInpMode" class="input" name="calc_mode">
            <option value="manual" ${(c?.calc_mode || 'manual') === 'manual' ? 'selected' : ''}>Manual (Input saat transaksi)</option>
            <option value="auto" ${c?.calc_mode === 'auto' ? 'selected' : ''}>Auto (Dihitung sistem)</option>
          </select>
        </div>
        <div class="form-group full">
          <label class="form-label">NOMINAL DEFAULT (RP)</label>
          <input id="catInpAmt" class="input mono" type="number" min="0" step="1000" name="default_amount" value="${Number(c?.default_amount || 0)}">
          <div class="text-muted" style="font-size:11px;margin-top:3px;">Isi 0 jika besaran nominal selalu bervariasi saat penginputan transaksi.</div>
        </div>
        <div class="form-group full">
          <label class="form-label">KETERANGAN / DESKRIPSI</label>
          <textarea id="catInpDesc" class="input" rows="2" name="description" placeholder="Opsional: Penjelasan aturan atau ketentuan pos ini...">${esc(c?.description || '')}</textarea>
        </div>
        <div class="form-group full" style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:10px 12px;">
          <label style="display:flex;align-items:center;justify-content:space-between;cursor:pointer;">
            <div>
              <div style="font-weight:700;font-size:12.5px;">Status Aktif</div>
              <div class="text-muted" style="font-size:11px;">Kategori aktif dapat langsung dipilih pada menu transaksi insentif &amp; potongan</div>
            </div>
            <input type="checkbox" name="is_active" value="1" ${(c?.is_active ?? 1) ? 'checked' : ''}>
          </label>
        </div>
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Kategori</button>
      </div>
    </form>
  `, 520);

  window.__hrCatPresets = presets;
  document.getElementById('catSaveForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    body.is_active = fd.get('is_active') ? 1 : 0;
    try {
      const res = await api('payroll_category_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const el = document.getElementById('viewContainer');
      if (el) await incentive_categories(el);
    } catch (err) { toast(err.message, 'error'); }
  });
}

function fillCatPreset(idx) {
  const p = (window.__hrCatPresets || [])[idx];
  if (!p) return;
  document.getElementById('catInpName').value = p.name;
  document.getElementById('catInpType').value = p.type;
  document.getElementById('catInpMode').value = p.mode;
  document.getElementById('catInpAmt').value = p.amt;
  document.getElementById('catInpDesc').value = p.desc;
}

// =========================================================================
// 4. PENGATURAN GAJI & AUTO TRANSFER
// =========================================================================
async function payroll_settings(el) {
  const res = await api('payroll_settings_get');
  _setState.data = res.data || {};
  if (['flip', 'xendit', 'duitku'].includes(_setState.data.disburse_provider)) {
    _setState.activeConfigTab = _setState.data.disburse_provider;
  }
  renderPayrollSettingsView(el);
}

function renderPayrollSettingsView(el) {
  const s = _setState.data || {};
  const prov = s.disburse_provider || 'manual';
  const tab = _setState.activeConfigTab || 'flip';
  const badgeText = prov === 'manual' ? 'MANUAL / CASH (NONAKTIF)' : `${prov.toUpperCase()} AKTIF`;

  const providerCard = (id, ico, name, feeText, desc, sub) => `
    <label class="hr-prov-card ${prov === id ? 'selected' : ''}" onclick="Views.selectDisburseProvider('${id}')">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
        <span style="font-size:20px;">${ico}</span>
        <input type="radio" name="disburse_provider" value="${id}" ${prov === id ? 'checked' : ''}>
      </div>
      <div style="font-weight:800;font-size:13.5px;">${name}</div>
      <div style="font-size:11.5px;font-weight:700;color:#d97706;margin-top:2px;">${feeText}</div>
      <div class="text-muted" style="font-size:11px;margin-top:4px;line-height:1.4;">${desc}</div>
      <div style="margin-top:10px;padding-top:8px;border-top:1px solid var(--border);display:flex;justify-content:space-between;font-size:11px;">
        <span class="text-muted">Status:</span><b>${sub}</b>
      </div>
    </label>
  `;

  let panelHtml = '';
  if (tab === 'flip') {
    const rev = !!_setState.showSecrets.flip;
    panelHtml = `
      <div class="hr-gateway-banner" style="background:linear-gradient(135deg,#2a1205 0%,#451a03 55%,#7c2d12 100%);">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
          <div>
            <div style="font-weight:800;font-size:15px;color:#fff;">Integrasi Flip for Business (Big Flip) <span class="badge" style="background:rgba(255,255,255,.15);color:#fed7aa;">${prov === 'flip' ? 'AKTIF' : 'NONAKTIF'}</span></div>
            <div style="font-size:12px;color:#fed7aa;opacity:.85;">Transfer gaji &amp; insentif teknisi langsung ke 100+ bank &amp; e-wallet (DANA, GoPay, OVO, ShopeePay)</div>
          </div>
          <label class="hr-switch"><input type="checkbox" ${prov === 'flip' ? 'checked' : ''} onchange="Views.selectDisburseProvider(this.checked ? 'flip' : 'manual')"><span class="hr-slider"></span></label>
        </div>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label" style="color:#fed7aa;">SECRET API KEY FLIP *</label>
            <div style="display:flex;gap:6px;">
              <input id="flipSecretInp" class="input mono" type="${rev ? 'text' : 'password'}" name="flip_secret_key" value="${esc(s.flip_secret_key || '')}" placeholder="Contoh: secret_api_key_flip_live_...">
              <button type="button" class="btn btn-ghost btn-sm" style="background:rgba(255,255,255,.9);" onclick="Views.toggleGatewaySecret('flip')">${rev ? 'Sembunyi' : 'Lihat'}</button>
            </div>
          </div>
          <div class="form-group">
            <label class="form-label" style="color:#fed7aa;">ENVIRONMENT *</label>
            <select class="input" name="flip_env">
              <option value="sandbox" ${s.flip_env === 'sandbox' ? 'selected' : ''}>Development (Sandbox / Uji Coba)</option>
              <option value="production" ${s.flip_env === 'production' ? 'selected' : ''}>Production (Live)</option>
            </select>
          </div>
          <div class="form-group full">
            <label class="form-label" style="color:#fed7aa;">VALIDATION TOKEN (WEBHOOK VERIFICATION)</label>
            <input class="input mono" name="flip_validation_token" value="${esc(s.flip_validation_token || '')}" placeholder="Contoh: token_validasi_webhook_flip...">
          </div>
          <div class="form-group full" style="background:rgba(255,255,255,.08);padding:10px 12px;border-radius:10px;">
            <label style="display:flex;align-items:flex-start;gap:8px;color:#fff;font-size:12.5px;cursor:pointer;">
              <input type="checkbox" name="flip_auto_disburse" value="1" ${s.flip_auto_disburse ? 'checked' : ''}>
              <div><b>Auto Disburse Flip Otomatis Saat Tombol "Cairkan" Ditekan</b><div style="font-size:11px;color:#fed7aa;">Menekan tombol Cairkan di menu Gaji &amp; BPJS langsung memicu transfer via Flip for Business.</div></div>
            </label>
          </div>
        </div>
        <div style="display:flex;gap:8px;margin-top:12px;">
          <button type="button" class="btn btn-sm" style="background:#d97706;color:#fff;" onclick="Views.testPayrollProvider('flip')">⚡ Tes Koneksi &amp; Cek Saldo Flip</button>
          <button type="button" class="btn btn-sm" style="background:rgba(255,255,255,.15);color:#fff;" onclick="Views.copyPayrollWebhook('flip')">📋 Salin Webhook URL Flip</button>
        </div>
      </div>
    `;
  } else if (tab === 'xendit') {
    const rev = !!_setState.showSecrets.xendit;
    panelHtml = `
      <div class="hr-gateway-banner" style="background:linear-gradient(135deg,#0f172a 0%,#1e1b4b 55%,#312e81 100%);">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
          <div>
            <div style="font-weight:800;font-size:15px;color:#fff;">Integrasi Xendit (XenDisburse) <span class="badge" style="background:rgba(255,255,255,.15);color:#c7d2fe;">${prov === 'xendit' ? 'AKTIF' : 'NONAKTIF'}</span></div>
            <div style="font-size:12px;color:#c7d2fe;opacity:.9;">Disbursement payroll real-time ke seluruh bank &amp; e-wallet Indonesia</div>
          </div>
          <label class="hr-switch"><input type="checkbox" ${prov === 'xendit' ? 'checked' : ''} onchange="Views.selectDisburseProvider(this.checked ? 'xendit' : 'manual')"><span class="hr-slider"></span></label>
        </div>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label" style="color:#c7d2fe;">SECRET API KEY XENDIT *</label>
            <div style="display:flex;gap:6px;">
              <input class="input mono" type="${rev ? 'text' : 'password'}" name="xendit_secret_key" value="${esc(s.xendit_secret_key || '')}" placeholder="xnd_development_... / xnd_production_...">
              <button type="button" class="btn btn-ghost btn-sm" style="background:rgba(255,255,255,.9);" onclick="Views.toggleGatewaySecret('xendit')">${rev ? 'Sembunyi' : 'Lihat'}</button>
            </div>
          </div>
          <div class="form-group">
            <label class="form-label" style="color:#c7d2fe;">ENVIRONMENT</label>
            <select class="input" name="xendit_env">
              <option value="sandbox" ${s.xendit_env === 'sandbox' ? 'selected' : ''}>Development (Sandbox)</option>
              <option value="production" ${s.xendit_env === 'production' ? 'selected' : ''}>Production (Live)</option>
            </select>
          </div>
          <div class="form-group full">
            <label class="form-label" style="color:#c7d2fe;">CALLBACK VERIFICATION TOKEN</label>
            <input class="input mono" name="xendit_callback_token" value="${esc(s.xendit_callback_token || '')}" placeholder="X-CALLBACK-TOKEN">
          </div>
          <div class="form-group full" style="background:rgba(255,255,255,.08);padding:10px 12px;border-radius:10px;">
            <label style="display:flex;align-items:center;gap:8px;color:#fff;font-size:12.5px;cursor:pointer;">
              <input type="checkbox" name="xendit_auto_disburse" value="1" ${s.xendit_auto_disburse ? 'checked' : ''}>
              <span>Auto Disburse Xendit Otomatis Saat Tombol "Cairkan" Ditekan</span>
            </label>
          </div>
        </div>
        <div style="display:flex;gap:8px;margin-top:12px;">
          <button type="button" class="btn btn-sm" style="background:#4f46e5;color:#fff;" onclick="Views.testPayrollProvider('xendit')">⚡ Tes Koneksi Xendit</button>
          <button type="button" class="btn btn-sm" style="background:rgba(255,255,255,.15);color:#fff;" onclick="Views.copyPayrollWebhook('xendit')">📋 Salin Webhook URL Xendit</button>
        </div>
      </div>
    `;
  } else {
    const rev = !!_setState.showSecrets.duitku;
    panelHtml = `
      <div class="hr-gateway-banner" style="background:linear-gradient(135deg,#022c22 0%,#064e3b 55%,#047857 100%);">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
          <div>
            <div style="font-weight:800;font-size:15px;color:#fff;">Integrasi Duitku Disbursement <span class="badge" style="background:rgba(255,255,255,.15);color:#a7f3d0;">${prov === 'duitku' ? 'AKTIF' : 'NONAKTIF'}</span></div>
            <div style="font-size:12px;color:#a7f3d0;opacity:.9;">Transfer gaji langsung dari saldo Duitku pembayaran tagihan pelanggan Anda</div>
          </div>
          <label class="hr-switch"><input type="checkbox" ${prov === 'duitku' ? 'checked' : ''} onchange="Views.selectDisburseProvider(this.checked ? 'duitku' : 'manual')"><span class="hr-slider"></span></label>
        </div>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label" style="color:#a7f3d0;">MERCHANT CODE DUITKU *</label>
            <input class="input mono" name="duitku_merchant_code" value="${esc(s.duitku_merchant_code || '')}" placeholder="DS00001">
          </div>
          <div class="form-group">
            <label class="form-label" style="color:#a7f3d0;">ENVIRONMENT</label>
            <select class="input" name="duitku_env">
              <option value="sandbox" ${s.duitku_env === 'sandbox' ? 'selected' : ''}>Sandbox</option>
              <option value="production" ${s.duitku_env === 'production' ? 'selected' : ''}>Production</option>
            </select>
          </div>
          <div class="form-group full">
            <label class="form-label" style="color:#a7f3d0;">API KEY DUITKU *</label>
            <div style="display:flex;gap:6px;">
              <input class="input mono" type="${rev ? 'text' : 'password'}" name="duitku_api_key" value="${esc(s.duitku_api_key || '')}" placeholder="API Key Duitku Disbursement">
              <button type="button" class="btn btn-ghost btn-sm" style="background:rgba(255,255,255,.9);" onclick="Views.toggleGatewaySecret('duitku')">${rev ? 'Sembunyi' : 'Lihat'}</button>
            </div>
          </div>
          <div class="form-group full" style="background:rgba(255,255,255,.08);padding:10px 12px;border-radius:10px;">
            <label style="display:flex;align-items:center;gap:8px;color:#fff;font-size:12.5px;cursor:pointer;">
              <input type="checkbox" name="duitku_auto_disburse" value="1" ${s.duitku_auto_disburse ? 'checked' : ''}>
              <span>Auto Disburse Duitku Otomatis Saat Tombol "Cairkan" Ditekan</span>
            </label>
          </div>
        </div>
        <div style="display:flex;gap:8px;margin-top:12px;">
          <button type="button" class="btn btn-sm" style="background:#059669;color:#fff;" onclick="Views.testPayrollProvider('duitku')">⚡ Tes Koneksi Duitku</button>
          <button type="button" class="btn btn-sm" style="background:rgba(255,255,255,.15);color:#fff;" onclick="Views.copyPayrollWebhook('duitku')">📋 Salin Webhook URL Duitku</button>
        </div>
      </div>
    `;
  }

  el.innerHTML = `
    <form id="payrollSettingsForm">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
        <div>
          <h3 style="margin:0;font-size:17px;font-weight:800;">💼 Pengaturan Sistem Gaji &amp; Auto Transfer</h3>
          <div class="text-muted" style="font-size:12px;">Kelola preferensi siklus gaji, memo slip gaji, serta integrasi API Flip for Business, Xendit &amp; Duitku</div>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">💾 Simpan Semua Pengaturan</button>
      </div>

      <div class="card" style="margin-bottom:14px;">
        <div class="card-header">
          <div>
            <h4 class="card-title">🚀 Provider Auto Transfer Penggajian (Disbursement)</h4>
            <div class="text-muted" style="font-size:11.5px;">Pilih penyedia layanan transfer otomatis yang aktif digunakan saat tombol "Cairkan Gaji" ditekan</div>
          </div>
          <span class="badge ${prov === 'manual' ? 'badge-muted' : 'badge-success'}">${badgeText}</span>
        </div>

        <div class="hr-prov-grid">
          ${providerCard('flip', '🟠', 'Flip for Business', '★ Biaya Hemat: Rp 1.500 – Rp 3.000 / tx', 'Bisa didaftarkan oleh Perorangan / UMKM tanpa harus memiliki badan hukum PT.', prov === 'flip' ? '● Aktif' : '○ Nonaktif')}
          ${providerCard('xendit', '⚡', 'Xendit (XenDisburse)', 'Biaya: Rp 5.000 / tx', 'Memerlukan badan usaha resmi (PT, CV, atau PT Perorangan).', prov === 'xendit' ? '● Aktif' : '○ Nonaktif')}
          ${providerCard('duitku', '🟢', 'Duitku Disbursement', '⚡ Biaya: Rp 2.500 / tx', 'Transfer langsung dari saldo Duitku pembayaran tagihan pelanggan Anda.', prov === 'duitku' ? '● Aktif' : '○ Nonaktif')}
          ${providerCard('manual', '💵', 'Nonaktif (Manual)', 'Tanpa Biaya Gateway (Rp 0)', 'Gaji ditransfer manual via M-Banking kantor atau tunai (cash). Sistem mencatat pembukuan.', 'Manual Cash/Bank')}
        </div>

        <div style="display:flex;align-items:center;gap:8px;margin:14px 0 12px;flex-wrap:wrap;">
          <span class="text-muted" style="font-size:12px;font-weight:700;">Konfigurasi API:</span>
          <button type="button" class="btn btn-xs ${tab === 'flip' ? 'btn-warning' : 'btn-ghost'}" onclick="Views.switchGatewayConfigTab('flip')">🟠 Konfigurasi Flip</button>
          <button type="button" class="btn btn-xs ${tab === 'xendit' ? 'btn-primary' : 'btn-ghost'}" onclick="Views.switchGatewayConfigTab('xendit')">⚡ Konfigurasi Xendit</button>
          <button type="button" class="btn btn-xs ${tab === 'duitku' ? 'btn-success' : 'btn-ghost'}" onclick="Views.switchGatewayConfigTab('duitku')">🟢 Konfigurasi Duitku</button>
        </div>

        ${panelHtml}
      </div>

      <div class="card" style="margin-bottom:14px;">
        <h4 class="card-title" style="margin-bottom:12px;">📅 Siklus Periode &amp; Cutoff Penggajian</h4>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label">TANGGAL CUTOFF GAJI (1 - 28) *</label>
            <input class="input mono" type="number" min="1" max="28" name="cutoff_day" value="${Number(s.cutoff_day ?? 1)}">
            <div class="text-muted" style="font-size:11px;margin-top:3px;">Batas akhir perhitungan absensi, lembur, dan insentif bulanan.</div>
          </div>
          <div class="form-group">
            <label class="form-label">TANGGAL PEMBAYARAN GAJI / GAJIAN (1 - 28) *</label>
            <input class="input mono" type="number" min="1" max="28" name="pay_day" value="${Number(s.pay_day ?? 13)}">
            <div class="text-muted" style="font-size:11px;margin-top:3px;">Jadwal resmi transfer/pembagian gaji kepada karyawan setiap bulannya.</div>
          </div>
          <div class="form-group full">
            <label class="form-label">MODE PENCAIRAN INSENTIF STAF LAPANGAN *</label>
            <select class="input" name="incentive_payout_mode">
              <option value="monthly_payroll" ${s.incentive_payout_mode === 'monthly_payroll' ? 'selected' : ''}>Bulanan (sekali sebulan bersamaan dengan Gaji Pokok)</option>
              <option value="instant_finance" ${s.incentive_payout_mode === 'instant_finance' ? 'selected' : ''}>Terpisah / Siap Cair di Finance (dapat dicairkan langsung satuan)</option>
            </select>
          </div>
          <div class="form-group full">
            <label class="form-label">CATATAN / MEMO DEFAULT SLIP GAJI (OPSIONAL)</label>
            <textarea class="input" rows="2" name="default_slip_memo" placeholder="Contoh: Terima kasih atas dedikasi dan kerja keras Anda.">${esc(s.default_slip_memo || '')}</textarea>
          </div>
        </div>
      </div>

      <div class="card">
        <h4 class="card-title" style="margin-bottom:4px;">🕒 Kebijakan Absensi, Potongan Otomatis &amp; Jadwal Roster</h4>
        <div class="text-muted" style="font-size:12px;margin-bottom:12px;">Atur apakah perusahaan menggunakan potongan absensi otomatis serta pola jadwal kerja roster.</div>
        <div style="display:flex;justify-content:space-between;align-items:center;padding:12px 14px;border:1px solid var(--border);border-radius:10px;background:#f8fafc;margin-bottom:12px;">
          <div>
            <div style="font-weight:700;font-size:13px;">Aktifkan Potongan Absensi Otomatis</div>
            <div class="text-muted" style="font-size:11.5px;">Jika dimatikan, sistem tetap mencatat absen karyawan tetapi tidak membuat potongan gaji Alpha / Terlambat secara otomatis.</div>
          </div>
          <label class="hr-switch"><input type="checkbox" name="auto_attendance_deduction" value="1" ${s.auto_attendance_deduction ? 'checked' : ''}><span class="hr-slider"></span></label>
        </div>
        <div style="font-size:11px;font-weight:800;letter-spacing:.05em;color:var(--text-secondary);margin-bottom:8px;">MODE JADWAL ROSTER KARYAWAN</div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
          <label class="hr-prov-card ${s.roster_mode === 'strict' ? 'selected' : ''}">
            <div style="display:flex;justify-content:space-between;align-items:center;"><b>Roster Shift Ketat (Standar Senin–Sabtu)</b><input type="radio" name="roster_mode" value="strict" ${s.roster_mode === 'strict' ? 'checked' : ''}></div>
            <div class="text-muted" style="font-size:11.5px;margin-top:4px;">Karyawan wajib mengikuti shift atau jadwal Senin–Sabtu; hari kerja kosong tanpa hadir dihitung Alpha.</div>
          </label>
          <label class="hr-prov-card ${s.roster_mode === 'flexible' ? 'selected' : ''}">
            <div style="display:flex;justify-content:space-between;align-items:center;"><b>Roster Fleksibel (Bebas Shift / Tanpa Alpha Otomatis)</b><input type="radio" name="roster_mode" value="flexible" ${s.roster_mode === 'flexible' ? 'checked' : ''}></div>
            <div class="text-muted" style="font-size:11.5px;margin-top:4px;">Hari kosong pada roster tidak memicu Alpha otomatis dan Jadwal Roster bisa dipakai tanpa wajib Master Shift.</div>
          </label>
        </div>
        <div style="display:flex;justify-content:flex-end;margin-top:16px;">
          <button type="submit" class="btn btn-primary">💾 Simpan Pengaturan Gaji &amp; Auto Transfer</button>
        </div>
      </div>
    </form>
  `;

  document.getElementById('payrollSettingsForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    body.flip_auto_disburse = fd.get('flip_auto_disburse') ? 1 : 0;
    body.xendit_auto_disburse = fd.get('xendit_auto_disburse') ? 1 : 0;
    body.duitku_auto_disburse = fd.get('duitku_auto_disburse') ? 1 : 0;
    body.auto_attendance_deduction = fd.get('auto_attendance_deduction') ? 1 : 0;
    try {
      const res = await api('payroll_settings_save', { method: 'POST', body });
      _setState.data = res.data || {};
      toast(res.message, 'success');
      renderPayrollSettingsView(el);
    } catch (err) { toast(err.message, 'error'); }
  });
}

function selectDisburseProvider(prov) {
  if (_setState.data) {
    _setState.data.disburse_provider = prov;
    if (['flip', 'xendit', 'duitku'].includes(prov)) _setState.activeConfigTab = prov;
  }
  const el = document.getElementById('viewContainer');
  if (el) renderPayrollSettingsView(el);
}

function switchGatewayConfigTab(tab) {
  _setState.activeConfigTab = tab;
  const el = document.getElementById('viewContainer');
  if (el) renderPayrollSettingsView(el);
}

function toggleGatewaySecret(prov) {
  _setState.showSecrets[prov] = !_setState.showSecrets[prov];
  const el = document.getElementById('viewContainer');
  if (el) renderPayrollSettingsView(el);
}

async function testPayrollProvider(prov) {
  try {
    const form = document.getElementById('payrollSettingsForm');
    if (form) {
      const fd = new FormData(form);
      const body = Object.fromEntries(fd.entries());
      await api('payroll_settings_save', { method: 'POST', body });
    }
    const res = await api('payroll_provider_test', { method: 'POST', body: { provider: prov } });
    toast(res.message, 'success');
  } catch (err) { toast(err.message, 'error'); }
}

function copyPayrollWebhook(prov) {
  const rel = _setState.data?.webhook_urls?.[prov] || `api.php?action=payroll_disburse_webhook&provider=${prov}`;
  const full = new URL(rel, window.location.href).href;
  navigator.clipboard?.writeText(full).catch(() => {});
  toast(`Webhook URL ${prov.toUpperCase()} disalin: ${full}`, 'info');
}

export const exportsMap = {
  payroll,
  applyPayrollPeriod,
  applyPayrollFilters,
  cleanupOrphanPayroll,
  openQuickSalaryModal,
  openEmployeePayrollModal,
  openTarifBpjsModal,
  openPayrollSlipModal,
  openQuickAdjModal,
  openPayrollDisburseModal,
  incentives,
  applyAdjFilters,
  toggleAdjAllTime,
  setAdjQuickTab,
  toggleSelectAllAdj,
  toggleAdjRow,
  openAdjustmentModal,
  disburseSingleAdj,
  disburseAdjBatch,
  deleteSingleAdj,
  deleteAdjBatch,
  incentive_categories,
  applyCatFilters,
  setCatFilter,
  toggleCategoryItem,
  deleteCategoryItem,
  openCategoryModal,
  fillCatPreset,
  payroll_settings,
  selectDisburseProvider,
  switchGatewayConfigTab,
  toggleGatewaySecret,
  testPayrollProvider,
  copyPayrollWebhook,
};
export default exportsMap;
