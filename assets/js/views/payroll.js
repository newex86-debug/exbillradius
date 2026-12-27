import { api, fmtRp, esc, escJs, statusBadge, opticalBadge, toast, openModal, closeModal, openDrawer, closeDrawer, navigate, state } from './shared.js?v=10.69';

// =========================================================================
// 17. DATA KARYAWAN, INSENTIF, POTONGAN & SMART PAYROLL
// =========================================================================
let _payrollTab = 'slips';
let _payrollPeriod = new Date().toISOString().slice(0, 7);

async function payroll(el, tab = null) {
  if (tab) _payrollTab = tab;
  const res = await api('payroll_overview', { params: { period: _payrollPeriod } });
  const d = res.data;
  const s = d.summary;
  window._payrollEmpCache = d.employees || [];
  window._payrollPosCache = d.positions || [];

  const tabBtn = (id, label) =>
    `<button class="btn ${_payrollTab === id ? 'btn-primary' : 'btn-ghost'} btn-sm" onclick="Views.switchPayrollTab('${id}')">${label}</button>`;

  let tabBody = '';

  if (_payrollTab === 'slips') {
    tabBody = `
      <div class="toolbar">
        <div class="toolbar-group">
          <label class="text-secondary" style="font-size:12.5px;">Periode Gaji:</label>
          <input id="payrollPeriodInput" class="input mono" type="month" style="width:165px;padding:7px 10px;" value="${esc(d.period)}" onchange="Views.changePayrollPeriod(this.value)">
          <button class="btn btn-primary btn-sm" onclick="Views.generatePayroll()">âš¡ Hitung / Generate Ulang</button>
        </div>
        <div class="toolbar-group">
          <a class="btn btn-ghost btn-sm" href="api.php?action=payroll_export_csv&period=${encodeURIComponent(d.period)}">â¬‡ Export CSV Bank</a>
          <button class="btn btn-emerald btn-sm" onclick="Views.payAllPayroll()">âœ“ Bayar Semua &amp; Masuk Kas</button>
        </div>
      </div>

      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Slip / Karyawan</th>
              <th class="text-right">Pokok &amp; Tunj.</th>
              <th class="text-right">Insentif (+Rp)</th>
              <th class="text-right">Potongan (-Rp)</th>
              <th class="text-right">Take Home Pay</th>
              <th>Status</th>
              <th class="text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            ${d.payrolls.map(p => {
              const totInc = Number(p.smart_isp_incentive) + Number(p.manual_incentives_total);
              return `
                <tr>
                  <td>
                    <div style="font-weight:700;">${esc(p.full_name)}</div>
                    <div class="mono text-muted" style="font-size:11px;">${esc(p.slip_no)} â€¢ ${esc(p.position)} â€¢ ${esc(p.pop_code || 'POP')}</div>
                  </td>
                  <td class="text-right mono" style="font-size:12px;">
                    <div>${fmtRp(Number(p.base_salary) + Number(p.allowances_total))}</div>
                    <div class="text-muted" style="font-size:10.5px;">Pokok ${fmtRp(p.base_salary)}</div>
                  </td>
                  <td class="text-right mono" style="color:var(--emerald);font-weight:700;">
                    <div>+${fmtRp(totInc)}</div>
                    ${Number(p.smart_isp_incentive) > 0 ? `<div class="text-muted" style="font-size:10.5px;">AI ISP ${fmtRp(p.smart_isp_incentive)}</div>` : ''}
                  </td>
                  <td class="text-right mono" style="color:var(--rose);">
                    <div>-${fmtRp(p.total_deductions)}</div>
                    <div class="text-muted" style="font-size:10.5px;">BPJS+PPh ${fmtRp(Number(p.bpjs_deduction) + Number(p.pph21_deduction))}</div>
                  </td>
                  <td class="text-right mono" style="font-weight:800;font-size:14px;color:var(--accent);">${fmtRp(p.net_salary)}</td>
                  <td>${statusBadge(p.status)}</td>
                  <td class="text-right" style="white-space:nowrap;">
                    ${p.status === 'draft' ? `<button class="btn btn-ghost btn-sm" onclick="Views.approvePayrollSlip(${p.id})">Approve</button>` : ''}
                    ${p.status !== 'paid' ? `<button class="btn btn-emerald btn-sm" onclick="Views.payPayrollSlip(${p.id})">âœ“ Bayar</button>` : ''}
                    <a class="btn btn-primary btn-sm" href="print.php?type=payslip&payroll_id=${p.id}" target="_blank">ðŸ–¨ Slip A4</a>
                  </td>
                </tr>
              `;
            }).join('')}
          </tbody>
        </table>
      </div>
    `;
  } else if (_payrollTab === 'employees') {
    tabBody = `
      <div class="toolbar">
        <div class="text-secondary">Master Data <b>${d.employees.length} Karyawan</b> (Gaji Pokok, Tunjangan, BPJS, PTKP &amp; Rekening Transfer)</div>
        <button class="btn btn-primary btn-sm" onclick="Views.openEmployeeModal()">+ Tambah Karyawan</button>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Karyawan &amp; Jabatan</th><th>POP / Tipe</th><th>Rekening Bank</th><th class="text-right">Gaji Pokok + Tunj.</th><th>PTKP / BPJS</th><th>Status</th><th class="text-right">Aksi</th></tr></thead>
          <tbody>
            ${d.employees.map(e => {
              const totFixed = Number(e.base_salary) + Number(e.position_allowance) + Number(e.transport_allowance) + Number(e.meal_allowance);
              return `
                <tr>
                  <td>
                    <div style="font-weight:700;">${esc(e.full_name)}</div>
                    <div class="mono text-muted" style="font-size:11px;">${esc(e.employee_code)} â€¢ ${esc(e.position)} (${esc(e.department)})</div>
                  </td>
                  <td><span class="badge badge-info mono">${esc(e.pop_code || 'PUSAT')}</span><div class="text-muted" style="font-size:11px;margin-top:2px;">${esc(e.employment_type)}</div></td>
                  <td class="mono" style="font-size:11.5px;"><b>${esc(e.bank_name)}</b> ${esc(e.bank_account || '-')}<div class="text-muted">${esc(e.phone || '')}</div></td>
                  <td class="text-right mono"><b>${fmtRp(totFixed)}</b><div class="text-muted" style="font-size:10.5px;">Pokok ${fmtRp(e.base_salary)}</div></td>
                  <td class="mono" style="font-size:11.5px;">${esc(e.ptkp_status)}<div class="text-muted">BPJS ${e.bpjs_kesehatan_pct}%+${e.bpjs_tk_pct}%</div></td>
                  <td>${statusBadge(e.status)}</td>
                  <td class="text-right" style="white-space:nowrap;">
                    <button class="btn btn-emerald btn-sm" onclick="Views.openAdjModal('incentive', ${e.id})">+ Insentif</button>
                    <button class="btn btn-danger btn-sm" onclick="Views.openAdjModal('deduction', ${e.id})">- Potongan</button>
                    <button class="btn btn-ghost btn-sm" onclick="Views.openEmployeeModalById(${e.id})">Edit</button>
                  </td>
                </tr>
              `;
            }).join('')}
          </tbody>
        </table>
      </div>
    `;
  } else if (_payrollTab === 'adjustments') {
    tabBody = `
      <div class="toolbar">
        <div class="text-secondary">Daftar Insentif, Bonus, Lembur &amp; Potongan periode <b class="mono">${esc(d.period)}</b> (otomatis memperbarui slip gaji draft)</div>
        <div class="toolbar-group">
          <button class="btn btn-emerald btn-sm" onclick="Views.openAdjModal('incentive')">+ Tambah Insentif / Bonus</button>
          <button class="btn btn-danger btn-sm" onclick="Views.openAdjModal('deduction')">- Tambah Potongan / Kasbon</button>
        </div>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Karyawan</th><th>Tipe</th><th>Kategori &amp; Keterangan</th><th class="text-right">Nominal</th><th>Dicatat Oleh</th><th class="text-right">Hapus</th></tr></thead>
          <tbody>
            ${d.adjustments.length ? d.adjustments.map(a => `
              <tr>
                <td><div style="font-weight:700;">${esc(a.full_name)}</div><div class="mono text-muted" style="font-size:11px;">${esc(a.employee_code)} â€¢ ${esc(a.department)}</div></td>
                <td>${a.adj_type === 'incentive' ? '<span class="badge badge-success">+ INSENTIF</span>' : '<span class="badge badge-danger">- POTONGAN</span>'}</td>
                <td><div style="font-weight:600;">${esc(a.title)}</div><div class="text-muted" style="font-size:11.5px;">${esc(a.category)} ${a.notes ? 'â€¢ ' + esc(a.notes) : ''}</div></td>
                <td class="text-right mono" style="font-weight:800;color:${a.adj_type === 'incentive' ? 'var(--emerald)' : 'var(--rose)'};">
                  ${a.adj_type === 'incentive' ? '+' : '-'}${fmtRp(a.amount)}
                </td>
                <td class="text-muted" style="font-size:12px;">${esc(a.created_by)}</td>
                <td class="text-right"><button class="btn btn-danger btn-sm" onclick="Views.deleteAdj(${a.id})">âœ•</button></td>
              </tr>
            `).join('') : '<tr><td colspan="6" class="text-muted" style="text-align:center;padding:24px;">Belum ada insentif atau potongan pada periode ini.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;
  } else if (_payrollTab === 'positions') {
    const posList = d.positions || [];
    tabBody = `
      <div class="toolbar">
        <div class="text-secondary">Master <b>${posList.length} Jabatan &amp; Standar Kompensasi</b> â€” saat memilih jabatan di form Karyawan, Gaji Pokok, Tunjangan &amp; Tarif Insentif SLA/PSB otomatis terisi!</div>
        <button class="btn btn-primary btn-sm" onclick="Views.openPositionModal()">+ Tambah Jabatan Baru</button>
      </div>
      <div class="grid-2">
        ${posList.map(pos => {
          const totalStd = Number(pos.default_base_salary) + Number(pos.default_position_allowance) + Number(pos.default_transport_allowance) + Number(pos.default_meal_allowance);
          const gradeCls = pos.hierarchy_rank <= 2 ? 'badge-warning' : (pos.hierarchy_rank === 3 ? 'badge-purple' : 'badge-info');
          return `
            <div class="card" style="padding:18px;background:var(--bg-elevated);">
              <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;margin-bottom:10px;">
                <div>
                  <div style="display:flex;align-items:center;gap:6px;margin-bottom:4px;">
                    <span class="mono" style="color:var(--accent);font-weight:800;font-size:12px;">${esc(pos.code)}</span>
                    <span class="badge ${gradeCls}">${esc(pos.level_grade)}</span>
                    <span class="badge badge-muted">${esc(pos.department)}</span>
                  </div>
                  <h3 style="margin:0;font-size:16px;">${esc(pos.name)}</h3>
                </div>
                <div class="text-right">
                  <span class="badge badge-success">${pos.headcount} Karyawan</span>
                  <div class="mono text-muted" style="font-size:10.5px;margin-top:3px;">Role: ${esc((pos.default_app_role || '-').toUpperCase())}</div>
                </div>
              </div>

              <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;padding:10px 12px;border-radius:10px;background:var(--bg-card-solid);border:1px solid var(--border);margin-bottom:10px;font-size:12px;">
                <div><div class="text-muted" style="font-size:10px;">GAJI POKOK STANDAR</div><b class="mono">${fmtRp(pos.default_base_salary)}</b></div>
                <div><div class="text-muted" style="font-size:10px;">TOTAL PAKET TETAP</div><b class="mono" style="color:var(--accent);">${fmtRp(totalStd)}</b></div>
                <div><div class="text-muted" style="font-size:10px;">TUNJ. JABATAN / TRANS / MAKAN</div><span class="mono" style="font-size:11px;">${fmtRp(pos.default_position_allowance)} / ${fmtRp(pos.default_transport_allowance)} / ${fmtRp(pos.default_meal_allowance)}</span></div>
                <div><div class="text-muted" style="font-size:10px;">INSENTIF SLA / PSB / UPTIME</div><span class="mono" style="font-size:11px;color:var(--emerald);">${fmtRp(pos.sla_ticket_bonus)} / ${fmtRp(pos.psb_install_bonus)} / ${fmtRp(pos.pop_uptime_bonus)}</span></div>
              </div>

              <div class="text-secondary" style="font-size:12px;margin-bottom:12px;">
                <div>ðŸŽ¯ <b>KPI:</b> ${esc(pos.kpi_target || '-')}</div>
                <div class="text-muted" style="margin-top:2px;">â± Lembur: <span class="mono">${fmtRp(pos.overtime_hourly_rate)}/jam</span> â€¢ ${esc(pos.description || '')}</div>
              </div>

              <div style="display:flex;gap:8px;">
                <button class="btn btn-ghost btn-sm" style="flex:1;" onclick="Views.openPositionModalById(${pos.id})">Edit Jabatan &amp; Standar Gaji</button>
                <button class="btn btn-danger btn-sm" onclick="Views.deletePosition(${pos.id})">Hapus</button>
              </div>
            </div>
          `;
        }).join('')}
      </div>
    `;
  } else {
    tabBody = `
      <div class="text-secondary" style="margin-bottom:14px;">Distribusi beban gaji, insentif, dan potongan per Departemen pada periode <b class="mono">${esc(d.period)}</b>.</div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Departemen</th><th>Jumlah SDM</th><th class="text-right">Total Bruto</th><th class="text-right">Total Insentif</th><th class="text-right">Total Potongan</th><th class="text-right">Take Home Pay</th><th>Porsi Beban</th></tr></thead>
          <tbody>
            ${d.by_department.map(dep => {
              const share = s.total_net > 0 ? Math.round((dep.net / s.total_net) * 100) : 0;
              return `
                <tr>
                  <td style="font-weight:700;">${esc(dep.department)}</td>
                  <td><span class="badge badge-info">${dep.headcount} org</span></td>
                  <td class="text-right mono">${fmtRp(dep.gross)}</td>
                  <td class="text-right mono" style="color:var(--emerald);">+${fmtRp(dep.incentives)}</td>
                  <td class="text-right mono" style="color:var(--rose);">-${fmtRp(dep.deductions)}</td>
                  <td class="text-right mono" style="font-weight:800;color:var(--accent);">${fmtRp(dep.net)}</td>
                  <td style="min-width:130px;">
                    <div style="font-size:11.5px;font-weight:700;margin-bottom:3px;">${share}%</div>
                    <div class="progress-track"><div class="progress-fill" style="width:${share}%;background:var(--accent);"></div></div>
                  </td>
                </tr>
              `;
            }).join('')}
          </tbody>
        </table>
      </div>
    `;
  }

  state.cache.employees = d.employees || [];
  state.cache.positions = d.positions || [];

  el.innerHTML = `
    <div class="ai-banner">
      <div>
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px;">
          <span class="badge badge-info">âœ¦ SMART ISP PAYROLL &amp; JABATAN ENGINE</span>
          <span class="badge badge-success">Periode ${esc(d.period)} â€¢ ${s.paid_count}/${s.total_slips} Slip Dibayar</span>
        </div>
        <div style="font-size:14px;font-weight:700;">
          Master Jabatan terintegrasi otomatis ke Gaji Pokok, Tunjangan, Tarif Insentif SLA/PSB/Uptime POP, BPJS, PPh 21 TER &amp; Slip Gaji A4!
        </div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <button class="btn btn-gold btn-sm" onclick="Views.openPositionModal()">+ Jabatan</button>
        <button class="btn btn-emerald btn-sm" onclick="Views.openAdjModal('incentive')">+ Insentif</button>
        <button class="btn btn-danger btn-sm" onclick="Views.openAdjModal('deduction')">- Potongan</button>
        <button class="btn btn-primary btn-sm" onclick="Views.openEmployeeModal()">+ Karyawan</button>
      </div>
    </div>

    <div class="grid-kpi">
      <div class="kpi-card">
        <div class="kpi-label">Karyawan Aktif</div>
        <div class="kpi-value" style="margin-top:6px;">${s.active_employees} <span style="font-size:14px;color:var(--text-muted);">SDM</span></div>
        <div class="kpi-meta">Slip terbit: <b>${s.total_slips}</b> (${s.paid_count} lunas)</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Total Take Home Pay</div>
        <div class="kpi-value" style="color:var(--accent);margin-top:6px;">${fmtRp(s.total_net)}</div>
        <div class="kpi-meta">Rasio Payroll / MRR: <b>${s.payroll_to_mrr_pct}%</b></div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Total Insentif &amp; Bonus</div>
        <div class="kpi-value" style="color:var(--emerald);margin-top:6px;">+${fmtRp(s.total_incentives)}</div>
        <div class="kpi-meta">Termasuk Insentif Cerdas ISP &amp; PSB</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Total Potongan</div>
        <div class="kpi-value" style="color:var(--rose);margin-top:6px;">-${fmtRp(s.total_deductions)}</div>
        <div class="kpi-meta">BPJS + PPh 21 TER + Kasbon/Absensi</div>
      </div>
    </div>

    <div class="card">
      <div class="toolbar" style="border-bottom:1px solid var(--border);padding-bottom:14px;">
        <div class="toolbar-group">
          ${tabBtn('slips', `Payroll & Slip Gaji (${d.payrolls.length})`)}
          ${tabBtn('employees', `Data Karyawan (${d.employees.length})`)}
          ${tabBtn('positions', `ðŸ… Master Jabatan (${(d.positions || []).length})`)}
          ${tabBtn('adjustments', `Insentif & Potongan (${d.adjustments.length})`)}
          ${tabBtn('analytics', 'ðŸ“Š Analitik SDM & Departemen')}
        </div>
        <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('incentives_deductions')">âš¡ Pusat Insentif &amp; Potongan Auto â†’</button>
      </div>
      ${tabBody}
    </div>
  `;
}

function switchPayrollTab(tab) { _payrollTab = tab; navigate('payroll'); }
function changePayrollPeriod(per) { _payrollPeriod = per; navigate('payroll'); }

function openEmployeeModal(existing = null) {
  const e = existing || {};
  const positions = state.cache.positions || [];
  openModal(e.id ? `Edit Karyawan â€” ${e.full_name}` : 'Tambah Data Karyawan Baru', `
    <form id="empForm">
      <input type="hidden" name="id" value="${e.id || ''}">
      <div class="form-grid">
        <div class="form-group"><label class="form-label">Nama Lengkap *</label><input class="input" name="full_name" required value="${esc(e.full_name || '')}"></div>
        <div class="form-group">
          <label class="form-label">Master Jabatan (Auto-Fill Gaji &amp; Tunjangan) *</label>
          <select id="empPosSelect" class="input" name="position_id">
            <option value="">-- Pilih Jabatan Standar --</option>
            ${positions.map(p => `<option value="${p.id}" data-name="${esc(p.name)}" data-dept="${esc(p.department)}" data-base="${p.default_base_salary}" data-posa="${p.default_position_allowance}" data-trans="${p.default_transport_allowance}" data-meal="${p.default_meal_allowance}" ${Number(e.position_id) === Number(p.id) ? 'selected' : ''}>${esc(p.code)} â€” ${esc(p.name)} (${esc(p.level_grade)})</option>`).join('')}
          </select>
        </div>
        <div class="form-group"><label class="form-label">Nama Jabatan *</label><input id="empPosName" class="input" name="position" required value="${esc(e.position || '')}" placeholder="Otomatis terisi dari Master Jabatan"></div>
        <div class="form-group"><label class="form-label">Departemen</label>
          <select id="empDeptSelect" class="input" name="department">
            ${['NOC & Jaringan', 'Teknisi Lapangan', 'Finance & Billing', 'Sales & Marketing', 'Manajemen'].map(dep => `<option ${e.department === dep ? 'selected' : ''}>${dep}</option>`).join('')}
          </select>
        </div>
        <div class="form-group"><label class="form-label">POP / Cabang</label>
          <select class="input" name="pop_id">
            ${(state.cache.pops || []).map(p => `<option value="${p.id}" ${Number(e.pop_id || state.selectedPopId) === Number(p.id) ? 'selected' : ''}>${esc(p.code)} â€” ${esc(p.city)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group"><label class="form-label">No WhatsApp</label><input class="input mono" name="phone" value="${esc(e.phone || '')}" placeholder="62812..."></div>
        <div class="form-group"><label class="form-label">Status &amp; PTKP</label>
          <div style="display:flex;gap:8px;">
            <select class="input" name="employment_type">
              ${['Tetap', 'Kontrak', 'Probation'].map(t => `<option ${e.employment_type === t ? 'selected' : ''}>${t}</option>`).join('')}
            </select>
            <select class="input" name="ptkp_status">
              ${['TK/0', 'K/0', 'K/1', 'K/2', 'K/3'].map(pt => `<option ${e.ptkp_status === pt ? 'selected' : ''}>${pt}</option>`).join('')}
            </select>
          </div>
        </div>
        <div class="form-group"><label class="form-label">Gaji Pokok (Rp) *</label><input id="empBaseSal" class="input mono" type="number" name="base_salary" required value="${e.base_salary || 5500000}"></div>
        <div class="form-group"><label class="form-label">Tunjangan Jabatan (Rp)</label><input id="empPosAllow" class="input mono" type="number" name="position_allowance" value="${e.position_allowance || 500000}"></div>
        <div class="form-group"><label class="form-label">Tunjangan Transport (Rp)</label><input id="empTransAllow" class="input mono" type="number" name="transport_allowance" value="${e.transport_allowance || 600000}"></div>
        <div class="form-group"><label class="form-label">Tunjangan Makan (Rp)</label><input id="empMealAllow" class="input mono" type="number" name="meal_allowance" value="${e.meal_allowance || 550000}"></div>
        <div class="form-group"><label class="form-label">Nama Bank</label><input class="input" name="bank_name" value="${esc(e.bank_name || 'BCA')}"></div>
        <div class="form-group"><label class="form-label">No Rekening</label><input class="input mono" name="bank_account" value="${esc(e.bank_account || '')}"></div>
        <div class="form-group"><label class="form-label">NIK KTP</label><input class="input mono" name="nik_ktp" value="${esc(e.nik_ktp || '')}"></div>
        <div class="form-group"><label class="form-label">NPWP</label><input class="input mono" name="npwp" value="${esc(e.npwp || '')}"></div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Karyawan</button>
      </div>
    </form>
  `);

  const posSel = document.getElementById('empPosSelect');
  if (posSel) {
    posSel.addEventListener('change', () => {
      const opt = posSel.options[posSel.selectedIndex];
      if (!opt || !opt.value) return;
      document.getElementById('empPosName').value = opt.getAttribute('data-name') || '';
      document.getElementById('empDeptSelect').value = opt.getAttribute('data-dept') || 'Teknisi Lapangan';
      document.getElementById('empBaseSal').value = opt.getAttribute('data-base') || 5000000;
      document.getElementById('empPosAllow').value = opt.getAttribute('data-posa') || 0;
      document.getElementById('empTransAllow').value = opt.getAttribute('data-trans') || 500000;
      document.getElementById('empMealAllow').value = opt.getAttribute('data-meal') || 500000;
      toast(`Standar gaji & tunjangan ${opt.getAttribute('data-name')} otomatis diisi!`, 'info');
    });
  }

  document.getElementById('empForm').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    try {
      const res = await api('employee_save', { method: 'POST', body: Object.fromEntries(new FormData(ev.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      navigate('payroll');
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openPositionModal(existing = null) {
  const p = existing || {};
  openModal(p.id ? `Edit Master Jabatan â€” ${p.name}` : 'Tambah Master Jabatan & Grade Baru', `
    <form id="posForm">
      <input type="hidden" name="id" value="${p.id || ''}">
      <div class="form-grid">
        <div class="form-group"><label class="form-label">Kode Jabatan *</label><input class="input mono" name="code" required value="${esc(p.code || '')}" placeholder="POS-NOC-JR"></div>
        <div class="form-group"><label class="form-label">Level / Grade</label>
          <select class="input" name="level_grade">
            ${['Executive', 'Manager', 'Supervisor', 'Senior Staff', 'Staff', 'Junior'].map(g => `<option ${p.level_grade === g ? 'selected' : ''}>${g}</option>`).join('')}
          </select>
        </div>
        <div class="form-group full"><label class="form-label">Nama Jabatan *</label><input class="input" name="name" required value="${esc(p.name || '')}" placeholder="Contoh: Network Security & Core Engineer"></div>
        <div class="form-group"><label class="form-label">Departemen</label>
          <select class="input" name="department">
            ${['NOC & Jaringan', 'Teknisi Lapangan', 'Finance & Billing', 'Sales & Marketing', 'Manajemen'].map(dep => `<option ${p.department === dep ? 'selected' : ''}>${dep}</option>`).join('')}
          </select>
        </div>
        <div class="form-group"><label class="form-label">Mapping Role Sistem</label>
          <select class="input" name="default_app_role">
            ${['superadmin', 'admin', 'noc', 'finance', 'technician'].map(rl => `<option value="${rl}" ${p.default_app_role === rl ? 'selected' : ''}>${rl.toUpperCase()}</option>`).join('')}
          </select>
        </div>
        <div class="form-group"><label class="form-label">Gaji Pokok Standar (Rp)</label><input class="input mono" type="number" name="default_base_salary" value="${p.default_base_salary || 5500000}"></div>
        <div class="form-group"><label class="form-label">Tunjangan Jabatan Standar (Rp)</label><input class="input mono" type="number" name="default_position_allowance" value="${p.default_position_allowance || 500000}"></div>
        <div class="form-group"><label class="form-label">Tunjangan Transport (Rp)</label><input class="input mono" type="number" name="default_transport_allowance" value="${p.default_transport_allowance || 600000}"></div>
        <div class="form-group"><label class="form-label">Tunjangan Makan (Rp)</label><input class="input mono" type="number" name="default_meal_allowance" value="${p.default_meal_allowance || 550000}"></div>
        <div class="form-group"><label class="form-label">Bonus Tiket SLA / Tiket (Rp)</label><input class="input mono" type="number" name="sla_ticket_bonus" value="${p.sla_ticket_bonus || 0}"></div>
        <div class="form-group"><label class="form-label">Bonus Pasang Baru / PSB (Rp)</label><input class="input mono" type="number" name="psb_install_bonus" value="${p.psb_install_bonus || 0}"></div>
        <div class="form-group"><label class="form-label">Bonus Uptime POP &gt;85% (Rp)</label><input class="input mono" type="number" name="pop_uptime_bonus" value="${p.pop_uptime_bonus || 0}"></div>
        <div class="form-group"><label class="form-label">Tarif Lembur / Jam (Rp)</label><input class="input mono" type="number" name="overtime_hourly_rate" value="${p.overtime_hourly_rate || 40000}"></div>
        <div class="form-group full"><label class="form-label">Target KPI Jabatan</label><input class="input" name="kpi_target" value="${esc(p.kpi_target || '')}" placeholder="Contoh: SLA Gangguan < 4 Jam & Redaman <= -22 dBm"></div>
        <div class="form-group full"><label class="form-label">Deskripsi Tugas</label><textarea class="input" name="description">${esc(p.description || '')}</textarea></div>
        ${p.id ? `
        <div class="form-group full">
          <label style="display:flex;align-items:center;gap:8px;padding:9px 12px;border-radius:10px;background:var(--gold-soft);border:1px solid rgba(234,179,8,0.35);cursor:pointer;">
            <input type="checkbox" name="sync_existing_employees" value="1">
            <span style="font-size:12.5px;font-weight:600;">Terapkan perubahan standar Gaji Pokok &amp; Tunjangan ke seluruh karyawan yang memegang jabatan ini</span>
          </label>
        </div>` : ''}
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Master Jabatan</button>
      </div>
    </form>
  `);
  document.getElementById('posForm').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const fd = new FormData(ev.target);
    const body = Object.fromEntries(fd.entries());
    body.sync_existing_employees = fd.has('sync_existing_employees') ? 1 : 0;
    try {
      const res = await api('position_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      navigate('payroll');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function deletePosition(id) {
  if (!confirm('Hapus jabatan ini dari Master Jabatan?')) return;
  try {
    const res = await api('position_delete', { method: 'POST', body: { id } });
    toast(res.message, 'info');
    navigate('payroll');
  } catch (err) { toast(err.message, 'error'); }
}

function openAdjModal(adjType = 'incentive', preselectEmpId = null) {
  const isInc = adjType === 'incentive';
  const cats = isInc
    ? ['Insentif Pasang Baru (PSB)', 'Bonus SLA Tiket NOC', 'Komisi Kolektor / Sales', 'Uang Lembur / Standby', 'Bonus Target Koleksi', 'THR / Bonus Tahunan']
    : ['Potongan Kasbon / Pinjaman', 'Potongan Telat / Absensi', 'Potongan Kerusakan Alat', 'Potongan BPJS Tambahan', 'Potongan Lainnya'];
  const emps = state.cache.employees || [];

  openModal(isInc ? '+ Tambah Insentif / Bonus / Lembur' : '- Tambah Potongan / Kasbon', `
    <form id="adjForm">
      <input type="hidden" name="adj_type" value="${adjType}">
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Pilih Karyawan *</label>
          <select class="input" name="employee_id" required>
            ${emps.map(e => `<option value="${e.id}" ${Number(preselectEmpId) === Number(e.id) ? 'selected' : ''}>${esc(e.employee_code)} â€” ${esc(e.full_name)} (${esc(e.position)})</option>`).join('')}
          </select>
        </div>
        <div class="form-group"><label class="form-label">Periode Payroll</label><input class="input mono" type="month" name="period" value="${esc(_payrollPeriod)}" required></div>
        <div class="form-group"><label class="form-label">Kategori</label>
          <select class="input" name="category">${cats.map(c => `<option>${esc(c)}</option>`).join('')}</select>
        </div>
        <div class="form-group full"><label class="form-label">Keterangan / Judul *</label><input class="input" name="title" required placeholder="${isInc ? 'Contoh: Insentif 5 Pasang Baru FTTH' : 'Contoh: Cicilan Kasbon Bulan Ini'}"></div>
        <div class="form-group"><label class="form-label">Nominal (Rp) *</label><input class="input mono" type="number" name="amount" required min="1000" value="${isInc ? 350000 : 250000}"></div>
        <div class="form-group"><label class="form-label">Catatan Tambahan</label><input class="input" name="notes" placeholder="Opsional"></div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn ${isInc ? 'btn-emerald' : 'btn-danger'}">${isInc ? '+ Simpan Insentif' : '- Simpan Potongan'}</button>
      </div>
    </form>
  `, 520);

  document.getElementById('adjForm').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    try {
      const res = await api('payroll_adj_add', { method: 'POST', body: Object.fromEntries(new FormData(ev.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      navigate('payroll');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function deleteAdj(id) {
  if (!confirm('Hapus item insentif/potongan ini?')) return;
  try {
    const res = await api('payroll_adj_delete', { method: 'POST', body: { id } });
    toast(res.message, 'info');
    navigate('payroll');
  } catch (err) { toast(err.message, 'error'); }
}

async function generatePayroll() {
  try {
    const res = await api('payroll_generate', { method: 'POST', body: { period: _payrollPeriod } });
    toast(res.message, 'success');
    navigate('payroll');
  } catch (err) { toast(err.message, 'error'); }
}

async function approvePayrollSlip(id) {
  try {
    const res = await api('payroll_approve', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    navigate('payroll');
  } catch (err) { toast(err.message, 'error'); }
}

async function payPayrollSlip(id) {
  if (!confirm('Konfirmasi pembayaran gaji? Nominal Take Home Pay akan otomatis dicatat ke Buku Pengeluaran Keuangan & slip dikirim via WhatsApp.')) return;
  try {
    const res = await api('payroll_pay', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    navigate('payroll');
  } catch (err) { toast(err.message, 'error'); }
}

async function payAllPayroll() {
  if (!confirm(`Bayarkan semua slip gaji yang belum lunas untuk periode ${_payrollPeriod} dan catat otomatis ke Keuangan?`)) return;
  try {
    const res = await api('payroll_pay_all', { method: 'POST', body: { period: _payrollPeriod } });
    toast(res.message, 'success');
    navigate('payroll');
  } catch (err) { toast(err.message, 'error'); }
}

function openEmployeeModalById(id) {
  const e = (window._payrollEmpCache || []).find(x => Number(x.id) === Number(id));
  if (e) openEmployeeModal(e);
}
function openPositionModalById(id) {
  const pos = (window._payrollPosCache || []).find(x => Number(x.id) === Number(id));
  if (pos) openPositionModal(pos);
}

export const exportsMap = {
  payroll,
  switchPayrollTab,
  changePayrollPeriod,
  openEmployeeModal,
  openEmployeeModalById,
  openPositionModal,
  openPositionModalById,
  deletePosition,
  openAdjModal,
  deleteAdj,
  generatePayroll,
  approvePayrollSlip,
  payPayrollSlip,
  payAllPayroll,
};
