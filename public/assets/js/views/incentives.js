/**
 * VizBill — Menu Insentif & Potongan (Manual & Auto Engine)
 */
import { api, fmtRp, esc, escJs, statusBadge, toast, openModal, closeModal, navigate, getInitials, isFinFilterOpen, renderFinFilterToggle, renderFinKpis } from './shared.js?v=11.33';

let _incTab = 'adjustments';
let _incPeriod = new Date().toISOString().slice(0, 7);
let _incFilters = { adj_type: 'all', source_mode: 'all', employee_id: 'all', department: 'all', q: '' };
let _incCache = null;

const TRIGGER_LABELS = {
  fixed_monthly: 'Rutin Bulanan (Tetap)',
  per_psb: 'Per Aktivasi PSB (Teknisi)',
  per_sla_ticket: 'Per Tiket SLA Resolved',
  collector_pct: 'Komisi Kolektor (% Setoran)',
  collector_count: 'Komisi Kolektor (Per Nota)',
  pop_uptime: 'Bonus Uptime POP (%)',
  installment_loan: 'Cicilan Kasbon Berkala',
};

function sourceBadgeHtml(src) {
  if (src === 'auto_rule') return '<span class="badge badge-info" style="font-size:10px;">⚡ AUTO RULE</span>';
  if (src === 'psb_fee') return '<span class="badge badge-purple" style="font-size:10px;">🔧 FEE PSB</span>';
  return '<span class="badge badge-muted" style="font-size:10px;">✍ MANUAL</span>';
}

function previewStatusBadge(st) {
  if (st === 'synced') return '<span class="badge badge-success" style="font-size:10px;">✓ Tersinkron</span>';
  if (st === 'update') return '<span class="badge badge-warning" style="font-size:10px;">↻ Perlu Update</span>';
  if (st === 'locked_paid') return '<span class="badge badge-muted" style="font-size:10px;">🔒 Slip Lunas</span>';
  return '<span class="badge badge-info" style="font-size:10px;">+ Siap Ditambahkan</span>';
}

async function incentives_deductions(el, forcedTab = null) {
  if (forcedTab) _incTab = forcedTab;
  const res = await api('incentives_overview', {
    params: {
      period: _incPeriod,
      adj_type: _incFilters.adj_type,
      source_mode: _incFilters.source_mode,
      employee_id: _incFilters.employee_id,
      department: _incFilters.department,
      q: _incFilters.q,
    },
  });
  const d = res.data || {};
  _incCache = d;
  const s = d.summary || {};
  const items = d.items || [];
  const rules = d.rules || [];
  const previewItems = d.preview?.items || [];
  const empMatrix = d.employee_summary || [];
  const employees = d.employees || [];
  const departments = d.departments || [];

  const net = Number(s.net_adjustment || 0);
  const activeTile = _incTab === 'rules' ? 'rules' : (_incFilters.adj_type !== 'all' ? _incFilters.adj_type : 'all');

  const activeIncCnt = [
    Boolean(_incFilters.q),
    _incFilters.adj_type !== 'all',
    _incFilters.source_mode !== 'all',
    _incFilters.department !== 'all',
    _incFilters.employee_id !== 'all',
  ].filter(Boolean).length;
  const incFilterOpen = isFinFilterOpen('inc');

  const kpiCards = [
    {
      key: 'incentive', tone: 'fin-tone-emerald',
      title: 'Total Insentif', value: '+' + fmtRp(s.total_incentives || 0),
      pill: 'Masuk Slip', valStyle: 'color:var(--emerald);',
      meta: `Manual: ${fmtRp(s.manual_incentives || 0)} • Auto: ${fmtRp(s.auto_incentives || 0)}`,
      onclick: "Views.applyIncTileFilter('incentive')",
    },
    {
      key: 'deduction', tone: 'fin-tone-rose',
      title: 'Total Potongan', value: '-' + fmtRp(s.total_deductions || 0),
      pill: 'Kurangi Slip', valStyle: 'color:var(--rose);',
      meta: `Manual: ${fmtRp(s.manual_deductions || 0)} • Auto: ${fmtRp(s.auto_deductions || 0)}`,
      onclick: "Views.applyIncTileFilter('deduction')",
    },
    {
      key: 'all', tone: 'fin-tone-sky',
      title: 'Dampak Netto Payroll', value: (net >= 0 ? '+' : '') + fmtRp(net),
      pill: `${s.items_count || 0} item`, valStyle: `color:${net >= 0 ? '#0284c7' : 'var(--rose)'};`,
      meta: `${s.employees_with_adj || 0} karyawan • Periode ${esc(d.period)}`,
      onclick: "Views.applyIncTileFilter('all')",
    },
    {
      key: 'rules', tone: 'fin-tone-amber',
      title: 'Aturan Auto Engine', value: `${s.active_rules_count || 0} / ${s.total_rules_count || 0} Aktif`,
      pill: `${s.preview_ready_count || 0} terhitung`,
      meta: `Estimasi Auto: ${fmtRp(s.preview_total_amount || 0)}`,
      onclick: "Views.switchIncentiveTab('rules')",
    },
  ];

  let tabContent = '';

  if (_incTab === 'adjustments') {
    tabContent = `
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Karyawan</th>
              <th>Tipe &amp; Sumber</th>
              <th>Kategori &amp; Keterangan</th>
              <th class="text-right">Qty × Tarif</th>
              <th class="text-right">Nominal</th>
              <th>Slip Payroll</th>
              <th class="text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            ${items.length ? items.map(it => {
              const isInc = it.adj_type === 'incentive';
              const locked = it.slip_status === 'paid';
              const qty = Number(it.qty || 1);
              const rate = Number(it.unit_rate || it.amount || 0);
              return `
                <tr>
                  <td>
                    <div style="display:flex;align-items:center;gap:10px;">
                      <span class="crm-avatar">${esc(getInitials(it.full_name))}</span>
                      <div style="min-width:0;">
                        <div style="font-weight:700;">${esc(it.full_name)}</div>
                        <div class="mono text-muted" style="font-size:11px;">${esc(it.employee_code)} • ${esc(it.department)}</div>
                      </div>
                    </div>
                  </td>
                  <td>
                    <div style="display:flex;gap:5px;flex-wrap:wrap;align-items:center;">
                      ${isInc ? '<span class="badge badge-success">+ INSENTIF</span>' : '<span class="badge badge-danger">- POTONGAN</span>'}
                      ${sourceBadgeHtml(it.source_mode)}
                    </div>
                    ${it.rule_code ? `<div class="mono text-muted" style="font-size:10.5px;margin-top:3px;">${esc(it.rule_code)}</div>` : ''}
                  </td>
                  <td>
                    <div style="font-weight:600;">${esc(it.title)}</div>
                    <div class="text-muted" style="font-size:11.5px;">${esc(it.category)}${it.notes ? ` • ${esc(it.notes)}` : ''}</div>
                  </td>
                  <td class="text-right mono" style="font-size:11.5px;color:var(--text-secondary);">
                    ${qty > 1 ? `${qty} × ${fmtRp(rate)}` : '1 × Tetap'}
                  </td>
                  <td class="text-right mono" style="font-weight:800;color:${isInc ? 'var(--emerald)' : 'var(--rose)'};">
                    ${isInc ? '+' : '-'}${fmtRp(it.amount)}
                  </td>
                  <td>
                    ${it.slip_status ? statusBadge(it.slip_status) : '<span class="badge badge-muted">Draft</span>'}
                    <div class="mono text-muted" style="font-size:10.5px;margin-top:2px;">${esc(it.slip_no || it.period)}</div>
                  </td>
                  <td class="text-right" style="white-space:nowrap;">
                    ${locked
                      ? '<span class="badge badge-muted" title="Slip gaji sudah dibayar dan terkunci">🔒 Terkunci</span>'
                      : `
                        <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openManualAdjModalById(${it.id})">Edit</button>
                        <button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteIncentiveAdj(${it.id}, '${escJs(it.title)}')">Hapus</button>
                      `}
                  </td>
                </tr>
              `;
            }).join('') : '<tr><td colspan="7" class="text-center text-muted" style="padding:32px;">Belum ada item insentif atau potongan untuk filter dan periode ini.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;
  } else if (_incTab === 'rules') {
    tabContent = `
      <div class="toolbar" style="margin-bottom:12px;">
        <div class="text-secondary" style="font-size:12.5px;">
          Aturan Otomatis mengevaluasi metrik nyata ISP (Setoran Kolektor, Tiket SLA, Aktivasi PSB, Uptime POP, &amp; Cicilan Kasbon) tanpa duplikasi.
        </div>
        <div class="toolbar-group">
          <button type="button" class="btn btn-emerald btn-sm" onclick="Views.syncIncentiveAutoRules()">⚡ Jalankan Semua Auto-Sync (${esc(d.period)})</button>
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.openAutoRuleModal()">+ Buat Aturan Auto Baru</button>
        </div>
      </div>

      <div class="table-wrap" style="margin-bottom:18px;">
        <table class="data-table">
          <thead>
            <tr>
              <th>Kode &amp; Nama Aturan</th>
              <th>Tipe &amp; Pemicu</th>
              <th>Target Penerima</th>
              <th class="text-right">Tarif / Rumus</th>
              <th>Tersinkron (${esc(d.period)})</th>
              <th>Status</th>
              <th class="text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            ${rules.length ? rules.map(r => {
              const isInc = r.adj_type === 'incentive';
              const isAct = Number(r.is_active) === 1;
              const rateStr = (r.calc_type === 'percent_base' || r.calc_type === 'percent_metric')
                ? `${Number(r.amount_or_rate)}%`
                : fmtRp(r.amount_or_rate);
              const scopeTxt = r.target_scope === 'department'
                ? `Dept: ${r.target_department}`
                : (r.target_scope === 'position'
                    ? `Jabatan: ${r.target_position_name || '-'}`
                    : (r.target_scope === 'employee' ? `Staf: ${r.target_employee_name || '-'}` : 'Semua Karyawan Aktif'));
              return `
                <tr style="${isAct ? '' : 'opacity:0.65;'}">
                  <td>
                    <div class="mono" style="font-size:11px;font-weight:700;color:var(--accent);">${esc(r.rule_code)}</div>
                    <div style="font-weight:700;">${esc(r.name)}</div>
                    ${r.notes ? `<div class="text-muted" style="font-size:11px;">${esc(r.notes)}</div>` : ''}
                  </td>
                  <td>
                    <div>${isInc ? '<span class="badge badge-success">+ INSENTIF</span>' : '<span class="badge badge-danger">- POTONGAN</span>'}</div>
                    <div style="font-size:11.5px;margin-top:3px;font-weight:600;">${esc(TRIGGER_LABELS[r.trigger_mode] || r.trigger_mode)}</div>
                    ${r.trigger_mode === 'installment_loan' && r.remaining_cycles !== null ? `<div class="text-muted mono" style="font-size:10.5px;">Sisa cicilan: ${r.remaining_cycles}x</div>` : ''}
                  </td>
                  <td>
                    <span class="badge badge-muted">${esc(scopeTxt)}</span>
                    ${Number(r.threshold_min || 0) > 0 ? `<div class="text-muted mono" style="font-size:10.5px;margin-top:3px;">Min: ${r.threshold_min}</div>` : ''}
                  </td>
                  <td class="text-right mono" style="font-weight:800;color:${isInc ? 'var(--emerald)' : 'var(--rose)'};">
                    ${rateStr}
                    <div class="text-muted" style="font-size:10px;font-weight:500;">${esc(r.calc_type)}</div>
                  </td>
                  <td class="mono" style="font-size:11.5px;">
                    <b>${r.synced_count || 0}</b> staf
                    <div class="text-muted">${fmtRp(r.synced_amount || 0)}</div>
                  </td>
                  <td>
                    <button type="button" class="badge ${isAct ? 'badge-success' : 'badge-muted'}" style="cursor:pointer;" onclick="Views.toggleAutoRuleNow(${r.id})">
                      ${isAct ? '● AKTIF' : '○ NONAKTIF'}
                    </button>
                  </td>
                  <td class="text-right" style="white-space:nowrap;">
                    ${isAct ? `<button type="button" class="btn btn-emerald btn-sm" onclick="Views.syncIncentiveAutoRules(${r.id})" title="Jalankan rule ini ke periode ${esc(d.period)}">⚡ Sync</button>` : ''}
                    <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openAutoRuleModalById(${r.id})">Edit</button>
                    <button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteAutoRuleNow(${r.id}, '${escJs(r.name)}')">Hapus</button>
                  </td>
                </tr>
              `;
            }).join('') : '<tr><td colspan="7" class="text-center text-muted" style="padding:28px;">Belum ada aturan otomatis. Klik "+ Buat Aturan Auto Baru".</td></tr>'}
          </tbody>
        </table>
      </div>

      <div style="padding:14px 16px;border-radius:12px;border:1px solid var(--border);background:var(--bg-elevated);">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px;">
          <div>
            <b style="font-size:13.5px;">🔍 Live Preview Hitungan Auto Engine — Periode ${esc(d.period)}</b>
            <div class="text-muted" style="font-size:11.5px;">Simulasi real-time dari data Setoran Kolektor, Tiket SLA, PSB Aktif &amp; Uptime POP sebelum masuk ke slip gaji</div>
          </div>
          ${previewItems.length ? `<button type="button" class="btn btn-primary btn-sm" onclick="Views.syncIncentiveAutoRules()">⚡ Terapkan ${previewItems.length} Hitungan ke Slip</button>` : ''}
        </div>
        <div class="table-wrap">
          <table class="data-table">
            <thead><tr><th>Karyawan</th><th>Rule &amp; Keterangan</th><th class="text-right">Qty × Tarif</th><th class="text-right">Estimasi</th><th>Status Sinkron</th></tr></thead>
            <tbody>
              ${previewItems.length ? previewItems.map(p => `
                <tr>
                  <td><b>${esc(p.employee_name)}</b><div class="mono text-muted" style="font-size:10.5px;">${esc(p.department)}</div></td>
                  <td><div style="font-weight:600;">${esc(p.title)}</div><div class="text-muted" style="font-size:11px;">${esc(p.rule_code)} • ${esc(p.notes)}</div></td>
                  <td class="text-right mono" style="font-size:11.5px;">${p.qty} × ${fmtRp(p.unit_rate)}</td>
                  <td class="text-right mono" style="font-weight:800;color:${p.adj_type === 'incentive' ? 'var(--emerald)' : 'var(--rose)'};">${p.adj_type === 'incentive' ? '+' : '-'}${fmtRp(p.amount)}</td>
                  <td>${previewStatusBadge(p.sync_status)}</td>
                </tr>
              `).join('') : '<tr><td colspan="5" class="text-center text-muted" style="padding:22px;">Belum ada pemicu auto aktif yang menghasilkan nominal pada periode ini.</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>
    `;
  } else {
    tabContent = `
      <div class="toolbar" style="margin-bottom:12px;">
        <div class="text-secondary" style="font-size:12.5px;">Rekap dampak Insentif &amp; Potongan terhadap Take Home Pay per karyawan pada periode <b class="mono">${esc(d.period)}</b>.</div>
        <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('payroll')">Buka Slip Gaji A4 →</button>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Karyawan</th>
              <th class="text-right">Pokok + Tunj.</th>
              <th class="text-right">Insentif Auto/AI</th>
              <th class="text-right">Insentif Manual/PSB</th>
              <th class="text-right">Potongan Auto/Man</th>
              <th class="text-right">BPJS + PPh21</th>
              <th class="text-right">Take Home Pay</th>
              <th>Slip</th>
              <th class="text-right">Aksi Cepat</th>
            </tr>
          </thead>
          <tbody>
            ${empMatrix.map(m => {
              const autoAll = Number(m.smart_isp_incentive || 0) + Number(m.auto_inc || 0);
              const manPsb = Number(m.manual_inc || 0) + Number(m.psb_inc || 0);
              const dedAll = Number(m.manual_ded || 0) + Number(m.auto_ded || 0);
              const locked = m.slip_status === 'paid';
              return `
                <tr>
                  <td>
                    <div style="display:flex;align-items:center;gap:9px;">
                      <span class="crm-avatar">${esc(getInitials(m.full_name))}</span>
                      <div>
                        <div style="font-weight:700;">${esc(m.full_name)}</div>
                        <div class="mono text-muted" style="font-size:11px;">${esc(m.position)} • ${esc(m.pop_code)}</div>
                      </div>
                    </div>
                  </td>
                  <td class="text-right mono">${fmtRp(m.base_plus_allowances)}</td>
                  <td class="text-right mono" style="color:var(--emerald);">+${fmtRp(autoAll)}</td>
                  <td class="text-right mono" style="color:var(--emerald);">+${fmtRp(manPsb)}</td>
                  <td class="text-right mono" style="color:var(--rose);">-${fmtRp(dedAll)}</td>
                  <td class="text-right mono text-muted">-${fmtRp(m.statutory_ded)}</td>
                  <td class="text-right mono" style="font-weight:800;color:var(--accent);">${fmtRp(m.net_salary)}</td>
                  <td>${statusBadge(m.slip_status)}</td>
                  <td class="text-right" style="white-space:nowrap;">
                    ${locked
                      ? '<span class="badge badge-muted">🔒 Lunas</span>'
                      : `
                        <button type="button" class="btn btn-emerald btn-sm" onclick="Views.openManualAdjModal('incentive', ${m.employee_id})">+ Insentif</button>
                        <button type="button" class="btn btn-danger btn-sm" onclick="Views.openManualAdjModal('deduction', ${m.employee_id})">- Potongan</button>
                      `}
                  </td>
                </tr>
              `;
            }).join('')}
          </tbody>
        </table>
      </div>
    `;
  }

  el.innerHTML = `
    <div class="fin-page">
      <!-- PERIOD, ACTIONS & COLLAPSIBLE FILTER BAR -->
      <div class="fin-cmd-bar">
        <div class="fin-cmd-top">
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <input id="incPeriodInput" type="month" class="input mono" style="width:155px;padding:6px 10px;font-size:12px;" value="${esc(d.period)}" onchange="Views.changeIncentivePeriod(this.value)">
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.syncIncentiveAutoRules()">⚡ Sync Auto (${s.preview_ready_count || 0})</button>
          </div>
          <div class="fin-cmd-actions">
            ${_incTab === 'adjustments' ? renderFinFilterToggle('inc', 'incFilterPanel', 'incFilterToggleBtn', 'incQuickResetBtn', activeIncCnt, 'Views.resetIncentiveFilters()') : ''}
            <button type="button" class="btn btn-emerald btn-sm" onclick="Views.openManualAdjModal('incentive')">+ Insentif</button>
            <button type="button" class="btn btn-danger btn-sm" onclick="Views.openManualAdjModal('deduction')">- Potongan</button>
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.openAutoRuleModal()">⚙ + Aturan Auto</button>
          </div>
        </div>

        ${_incTab === 'adjustments' ? `
          <div id="incFilterPanel" class="fin-filter-panel ${incFilterOpen ? '' : 'is-hidden'}">
            <div class="fin-filter-grid">
              <div>
                <label class="fin-filter-lbl">Cari Karyawan / Judul</label>
                <input id="incSearchInp" class="input" placeholder="🔍 Cari karyawan, judul, rule..." value="${esc(_incFilters.q)}" onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyIncentiveFilters();}">
              </div>
              <div>
                <label class="fin-filter-lbl">Tipe Item</label>
                <select id="incTypeSel" class="input" onchange="Views.applyIncentiveFilters()">
                  <option value="all" ${_incFilters.adj_type === 'all' ? 'selected' : ''}>Semua Tipe</option>
                  <option value="incentive" ${_incFilters.adj_type === 'incentive' ? 'selected' : ''}>+ Insentif</option>
                  <option value="deduction" ${_incFilters.adj_type === 'deduction' ? 'selected' : ''}>- Potongan</option>
                </select>
              </div>
              <div>
                <label class="fin-filter-lbl">Sumber</label>
                <select id="incSrcSel" class="input" onchange="Views.applyIncentiveFilters()">
                  <option value="all" ${_incFilters.source_mode === 'all' ? 'selected' : ''}>Semua Sumber</option>
                  <option value="manual" ${_incFilters.source_mode === 'manual' ? 'selected' : ''}>✍ Manual</option>
                  <option value="auto_rule" ${_incFilters.source_mode === 'auto_rule' ? 'selected' : ''}>⚡ Auto Engine</option>
                  <option value="psb_fee" ${_incFilters.source_mode === 'psb_fee' ? 'selected' : ''}>🔧 Fee PSB Aktivasi</option>
                </select>
              </div>
              <div>
                <label class="fin-filter-lbl">Departemen</label>
                <select id="incDeptSel" class="input" onchange="Views.applyIncentiveFilters()">
                  <option value="all">Semua Departemen</option>
                  ${departments.map(dep => `<option value="${esc(dep)}" ${_incFilters.department === dep ? 'selected' : ''}>${esc(dep)}</option>`).join('')}
                </select>
              </div>
              <div>
                <label class="fin-filter-lbl">Karyawan</label>
                <select id="incEmpSel" class="input" onchange="Views.applyIncentiveFilters()">
                  <option value="all">Semua Karyawan</option>
                  ${employees.map(e => `<option value="${e.id}" ${String(_incFilters.employee_id) === String(e.id) ? 'selected' : ''}>${esc(e.full_name)}</option>`).join('')}
                </select>
              </div>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:6px;">
              <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyIncentiveFilters()">Terapkan</button>
              ${activeIncCnt > 0 ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetIncentiveFilters()">↺ Reset</button>` : ''}
            </div>
          </div>
        ` : ''}
      </div>

      <!-- Compact 4 Executive KPIs -->
      ${renderFinKpis(kpiCards, activeTile, 4)}

      <!-- MAIN CARD WITH SEGMENTED TABS -->
      <div class="card" style="padding:16px 18px;">
        <div class="card-header" style="margin-bottom:14px;flex-wrap:wrap;gap:10px;">
          <div class="segmented-tabs">
            <button type="button" class="segmented-tab ${_incTab === 'adjustments' ? 'active' : ''}" onclick="Views.switchIncentiveTab('adjustments')">Daftar Insentif &amp; Potongan (${items.length})</button>
            <button type="button" class="segmented-tab ${_incTab === 'rules' ? 'active' : ''}" onclick="Views.switchIncentiveTab('rules')">Aturan Otomatis (${rules.length})</button>
            <button type="button" class="segmented-tab ${_incTab === 'summary' ? 'active' : ''}" onclick="Views.switchIncentiveTab('summary')">Rekap per Karyawan (${empMatrix.length})</button>
          </div>
          <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('payroll')">Slip Gaji &amp; Payroll →</button>
        </div>
        ${tabContent}
      </div>
    </div>
  `;
}

function switchIncentiveTab(tab) {
  _incTab = tab;
  const el = document.getElementById('viewContainer');
  if (el) incentives_deductions(el);
}

function applyIncTileFilter(key) {
  _incTab = 'adjustments';
  _incFilters.adj_type = (key === 'incentive' || key === 'deduction') ? key : 'all';
  const el = document.getElementById('viewContainer');
  if (el) incentives_deductions(el);
}

function changeIncentivePeriod(val) {
  if (val) _incPeriod = val;
  const el = document.getElementById('viewContainer');
  if (el) incentives_deductions(el);
}

function applyIncentiveFilters() {
  _incFilters = {
    q: (document.getElementById('incSearchInp')?.value || '').trim(),
    adj_type: document.getElementById('incTypeSel')?.value || 'all',
    source_mode: document.getElementById('incSrcSel')?.value || 'all',
    department: document.getElementById('incDeptSel')?.value || 'all',
    employee_id: document.getElementById('incEmpSel')?.value || 'all',
  };
  const el = document.getElementById('viewContainer');
  if (el) incentives_deductions(el);
}

function resetIncentiveFilters() {
  _incFilters = { adj_type: 'all', source_mode: 'all', employee_id: 'all', department: 'all', q: '' };
  const el = document.getElementById('viewContainer');
  if (el) incentives_deductions(el);
}

function openManualAdjModalById(id) {
  const row = (_incCache?.items || []).find(x => Number(x.id) === Number(id));
  if (!row) return;
  openManualAdjModal(row.adj_type, row.employee_id, row);
}

function openManualAdjModal(adjType = 'incentive', preselectEmpId = null, existing = null) {
  const ex = existing || {};
  const isEdit = Boolean(ex.id);
  const typeVal = ex.adj_type || adjType;
  const isInc = typeVal === 'incentive';
  const cats = isInc
    ? ['Uang Lembur / Standby', 'Bonus Target Koleksi', 'Insentif Pasang Baru (PSB)', 'Bonus SLA Tiket NOC', 'Komisi Kolektor / Sales', 'Tunjangan Kehadiran', 'THR / Bonus Tahunan', 'Bonus Lainnya']
    : ['Potongan Kasbon / Pinjaman', 'Potongan Telat / Absensi', 'Potongan Kerusakan Alat', 'Potongan BPJS Tambahan', 'Potongan Koperasi / Sosial', 'Potongan Lainnya'];
  const employees = _incCache?.employees || state.cache.employees || [];
  const departments = _incCache?.departments || [...new Set(employees.map(e => e.department).filter(Boolean))];
  const initQty = Number(ex.qty || 1);
  const initRate = Number(ex.unit_rate || ex.amount || (isInc ? 150000 : 100000));
  const initAmt = Number(ex.amount || (initQty * initRate));

  openModal(isEdit ? `Edit ${isInc ? 'Insentif' : 'Potongan'} — ${esc(ex.title)}` : (isInc ? '+ Tambah Insentif Manual' : '- Tambah Potongan Manual'), `
    <form id="incManualForm">
      <input type="hidden" name="id" value="${ex.id || ''}">
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Tipe Penyesuaian</label>
          <select class="input" name="adj_type" ${isEdit ? '' : ''}>
            <option value="incentive" ${isInc ? 'selected' : ''}>+ Insentif / Bonus</option>
            <option value="deduction" ${!isInc ? 'selected' : ''}>- Potongan / Kasbon</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Periode Payroll</label>
          <input class="input mono" type="month" name="period" required value="${esc(ex.period || _incPeriod)}">
        </div>

        ${isEdit ? `
          <div class="form-group full">
            <label class="form-label">Karyawan</label>
            <select class="input" name="employee_id" required>
              ${employees.map(e => `<option value="${e.id}" ${Number(ex.employee_id) === Number(e.id) ? 'selected' : ''}>${esc(e.employee_code)} — ${esc(e.full_name)} (${esc(e.position)})</option>`).join('')}
            </select>
          </div>
        ` : `
          <div class="form-group full">
            <label class="form-label">Mode Penerima (Single / Massal)</label>
            <select id="incTargetMode" class="input">
              <option value="single">1 Karyawan Tertentu</option>
              <option value="multi">Pilih Beberapa Karyawan Sekaligus (Batch)</option>
              <option value="dept">Seluruh Departemen</option>
            </select>
          </div>
          <div class="form-group full" id="incSingleEmpBox">
            <label class="form-label">Pilih Karyawan *</label>
            <select class="input" name="employee_id" id="incSingleEmpSel">
              ${employees.map(e => `<option value="${e.id}" ${Number(preselectEmpId) === Number(e.id) ? 'selected' : ''}>${esc(e.employee_code)} — ${esc(e.full_name)} (${esc(e.position)})</option>`).join('')}
            </select>
          </div>
          <div class="form-group full" id="incMultiEmpBox" style="display:none;">
            <label class="form-label">Centang Karyawan Penerima</label>
            <div style="max-height:150px;overflow-y:auto;border:1px solid var(--border);border-radius:10px;padding:8px 10px;display:grid;grid-template-columns:1fr 1fr;gap:6px;">
              ${employees.map(e => `
                <label style="display:flex;align-items:center;gap:6px;font-size:12px;cursor:pointer;">
                  <input type="checkbox" class="inc-batch-chk" value="${e.id}" ${Number(preselectEmpId) === Number(e.id) ? 'checked' : ''}>
                  <span>${esc(e.full_name)}</span>
                </label>
              `).join('')}
            </div>
          </div>
          <div class="form-group full" id="incDeptEmpBox" style="display:none;">
            <label class="form-label">Pilih Departemen Target</label>
            <select class="input" id="incDeptBatchSel">
              ${departments.map(dep => `<option value="${esc(dep)}">${esc(dep)}</option>`).join('')}
            </select>
          </div>
        `}

        <div class="form-group">
          <label class="form-label">Kategori</label>
          <select class="input" name="category">
            ${cats.map(c => `<option value="${esc(c)}" ${ex.category === c ? 'selected' : ''}>${esc(c)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Judul / Keterangan *</label>
          <input class="input" name="title" required value="${esc(ex.title || '')}" placeholder="${isInc ? 'Contoh: Lembur Maintenance OLT' : 'Contoh: Cicilan Kasbon Alat'}">
        </div>

        <div class="form-group">
          <label class="form-label">Qty (Jam / Unit)</label>
          <input id="incQtyInp" class="input mono" type="number" step="0.5" min="0.5" name="qty" value="${initQty}">
        </div>
        <div class="form-group">
          <label class="form-label">Tarif Satuan (Rp)</label>
          <input id="incRateInp" class="input mono" type="number" min="0" name="unit_rate" value="${initRate}">
        </div>
        <div class="form-group">
          <label class="form-label">Total Nominal (Rp) *</label>
          <input id="incAmtInp" class="input mono" type="number" min="1" required name="amount" value="${initAmt}">
        </div>
        <div class="form-group">
          <label class="form-label">Catatan Tambahan</label>
          <input class="input" name="notes" value="${esc(ex.notes || '')}" placeholder="Opsional">
        </div>
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn ${isInc ? 'btn-emerald' : 'btn-danger'}">${isEdit ? '💾 Simpan Perubahan' : (isInc ? '+ Simpan Insentif' : '- Simpan Potongan')}</button>
      </div>
    </form>
  `, 580);

  const qtyEl = document.getElementById('incQtyInp');
  const rateEl = document.getElementById('incRateInp');
  const amtEl = document.getElementById('incAmtInp');
  const syncCalc = () => {
    const qv = Number(qtyEl.value || 0);
    const rv = Number(rateEl.value || 0);
    if (qv > 0 && rv > 0) amtEl.value = String(Math.round(qv * rv));
  };
  qtyEl?.addEventListener('input', syncCalc);
  rateEl?.addEventListener('input', syncCalc);

  const typeSel = document.querySelector('#incManualForm select[name="adj_type"]');
  const catSel = document.querySelector('#incManualForm select[name="category"]');
  const INC_CATS = ['Uang Lembur / Standby', 'Bonus Target Koleksi', 'Insentif Pasang Baru (PSB)', 'Bonus SLA Tiket NOC', 'Komisi Kolektor / Sales', 'Tunjangan Kehadiran', 'THR / Bonus Tahunan', 'Bonus Lainnya'];
  const DED_CATS = ['Potongan Kasbon / Pinjaman', 'Potongan Telat / Absensi', 'Potongan Kerusakan Alat', 'Potongan BPJS Tambahan', 'Potongan Koperasi / Sosial', 'Potongan Lainnya'];
  typeSel?.addEventListener('change', () => {
    if (!catSel) return;
    const list = typeSel.value === 'deduction' ? DED_CATS : INC_CATS;
    catSel.innerHTML = list.map(c => `<option value="${esc(c)}">${esc(c)}</option>`).join('');
  });

  const modeSel = document.getElementById('incTargetMode');
  if (modeSel) {
    modeSel.addEventListener('change', () => {
      const m = modeSel.value;
      document.getElementById('incSingleEmpBox').style.display = m === 'single' ? '' : 'none';
      document.getElementById('incMultiEmpBox').style.display = m === 'multi' ? '' : 'none';
      document.getElementById('incDeptEmpBox').style.display = m === 'dept' ? '' : 'none';
    });
  }

  document.getElementById('incManualForm')?.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const body = Object.fromEntries(new FormData(ev.target).entries());
    if (!isEdit && modeSel) {
      if (modeSel.value === 'multi') {
        delete body.employee_id;
        body.employee_ids = [...document.querySelectorAll('.inc-batch-chk:checked')].map(cb => Number(cb.value));
      } else if (modeSel.value === 'dept') {
        delete body.employee_id;
        body.department_batch = document.getElementById('incDeptBatchSel')?.value || '';
      }
    }
    try {
      const res = await api('adjustment_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const vc = document.getElementById('viewContainer');
      if (vc) incentives_deductions(vc, 'adjustments');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function deleteIncentiveAdj(id, title) {
  if (!confirm(`Hapus item '${title}'? Slip gaji draft periode terkait akan dihitung ulang otomatis.`)) return;
  try {
    const res = await api('payroll_adj_delete', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
    const vc = document.getElementById('viewContainer');
    if (vc) incentives_deductions(vc);
  } catch (err) { toast(err.message, 'error'); }
}

function openAutoRuleModalById(id) {
  const row = (_incCache?.rules || []).find(x => Number(x.id) === Number(id));
  if (!row) return;
  openAutoRuleModal(row);
}

function openAutoRuleModal(existing = null) {
  const r = existing || {};
  const employees = _incCache?.employees || [];
  const positions = _incCache?.positions || [];
  const departments = _incCache?.departments || [];
  const scope = r.target_scope || 'all';
  const trig = r.trigger_mode || 'fixed_monthly';

  openModal(r.id ? `Edit Aturan Auto — ${esc(r.name)}` : '⚙ + Buat Aturan Insentif / Potongan Otomatis', `
    <form id="incRuleForm">
      <input type="hidden" name="id" value="${r.id || ''}">
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Kode Aturan</label>
          <input class="input mono" name="rule_code" value="${esc(r.rule_code || '')}" placeholder="Otomatis (RULE-INC-001)">
        </div>
        <div class="form-group">
          <label class="form-label">Tipe Penyesuaian</label>
          <select class="input" name="adj_type">
            <option value="incentive" ${(r.adj_type || 'incentive') === 'incentive' ? 'selected' : ''}>+ Insentif Otomatis</option>
            <option value="deduction" ${r.adj_type === 'deduction' ? 'selected' : ''}>- Potongan Otomatis</option>
          </select>
        </div>
        <div class="form-group full">
          <label class="form-label">Nama Aturan *</label>
          <input class="input" name="name" required value="${esc(r.name || '')}" placeholder="Contoh: Komisi Kolektor 2% Setoran Tervalidasi">
        </div>
        <div class="form-group">
          <label class="form-label">Pemicu Otomatis (Trigger)</label>
          <select id="ruleTrigSel" class="input" name="trigger_mode">
            ${Object.entries(TRIGGER_LABELS).map(([k, lbl]) => `<option value="${k}" ${trig === k ? 'selected' : ''}>${esc(lbl)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Rumus Hitung</label>
          <select class="input" name="calc_type">
            <option value="fixed" ${(r.calc_type || 'fixed') === 'fixed' ? 'selected' : ''}>Nominal Tetap (Rp)</option>
            <option value="per_unit" ${r.calc_type === 'per_unit' ? 'selected' : ''}>Tarif × Jumlah Unit (Rp/Unit)</option>
            <option value="percent_metric" ${r.calc_type === 'percent_metric' ? 'selected' : ''}>Persentase Metrik (% Setoran)</option>
            <option value="percent_base" ${r.calc_type === 'percent_base' ? 'selected' : ''}>Persentase dari Gaji Pokok (%)</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Nominal (Rp) atau Rate (%) *</label>
          <input class="input mono" type="number" step="0.1" min="0.1" required name="amount_or_rate" value="${Number(r.amount_or_rate || 50000)}">
        </div>
        <div class="form-group">
          <label class="form-label">Ambang Min. (Opsional)</label>
          <input class="input mono" type="number" step="0.1" min="0" name="threshold_min" value="${Number(r.threshold_min || 0)}" placeholder="0 (cth: 85 utk uptime)">
        </div>
        <div class="form-group">
          <label class="form-label">Kategori Slip</label>
          <input class="input" name="category" value="${esc(r.category || 'Bonus / Potongan Otomatis')}">
        </div>
        <div class="form-group" id="ruleCyclesWrap" style="${trig === 'installment_loan' ? '' : 'display:none;'}">
          <label class="form-label">Sisa Siklus Cicilan (Bulan)</label>
          <input class="input mono" type="number" min="1" name="remaining_cycles" value="${r.remaining_cycles ?? 4}">
        </div>
        <div class="form-group">
          <label class="form-label">Target Penerima</label>
          <select id="ruleScopeSel" class="input" name="target_scope">
            <option value="all" ${scope === 'all' ? 'selected' : ''}>Semua Karyawan Aktif</option>
            <option value="department" ${scope === 'department' ? 'selected' : ''}>Per Departemen</option>
            <option value="position" ${scope === 'position' ? 'selected' : ''}>Per Jabatan</option>
            <option value="employee" ${scope === 'employee' ? 'selected' : ''}>Karyawan Tertentu</option>
          </select>
        </div>
        <div class="form-group" id="ruleDeptBox" style="${scope === 'department' ? '' : 'display:none;'}">
          <label class="form-label">Departemen Target</label>
          <select class="input" name="target_department">
            ${departments.map(dep => `<option value="${esc(dep)}" ${r.target_department === dep ? 'selected' : ''}>${esc(dep)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group" id="rulePosBox" style="${scope === 'position' ? '' : 'display:none;'}">
          <label class="form-label">Jabatan Target</label>
          <select class="input" name="target_position_id">
            ${positions.map(p => `<option value="${p.id}" ${Number(r.target_position_id) === Number(p.id) ? 'selected' : ''}>${esc(p.name)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group" id="ruleEmpBox" style="${scope === 'employee' ? '' : 'display:none;'}">
          <label class="form-label">Karyawan Target</label>
          <select class="input" name="target_employee_id">
            ${employees.map(e => `<option value="${e.id}" ${Number(r.target_employee_id) === Number(e.id) ? 'selected' : ''}>${esc(e.full_name)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group full">
          <label class="form-label">Status &amp; Catatan</label>
          <div style="display:flex;gap:8px;align-items:center;">
            <select class="input" name="is_active" style="max-width:140px;">
              <option value="1" ${Number(r.is_active ?? 1) === 1 ? 'selected' : ''}>Aktif</option>
              <option value="0" ${Number(r.is_active ?? 1) === 0 ? 'selected' : ''}>Nonaktif</option>
            </select>
            <input class="input" name="notes" value="${esc(r.notes || '')}" placeholder="Keterangan aturan">
          </div>
        </div>
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">💾 Simpan Aturan Auto</button>
      </div>
    </form>
  `, 600);

  document.getElementById('ruleTrigSel')?.addEventListener('change', (e) => {
    document.getElementById('ruleCyclesWrap').style.display = e.target.value === 'installment_loan' ? '' : 'none';
  });
  document.getElementById('ruleScopeSel')?.addEventListener('change', (e) => {
    const sc = e.target.value;
    document.getElementById('ruleDeptBox').style.display = sc === 'department' ? '' : 'none';
    document.getElementById('rulePosBox').style.display = sc === 'position' ? '' : 'none';
    document.getElementById('ruleEmpBox').style.display = sc === 'employee' ? '' : 'none';
  });

  document.getElementById('incRuleForm')?.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    try {
      const res = await api('payroll_rule_save', { method: 'POST', body: Object.fromEntries(new FormData(ev.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      const vc = document.getElementById('viewContainer');
      if (vc) incentives_deductions(vc, 'rules');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function toggleAutoRuleNow(id) {
  try {
    const res = await api('payroll_rule_toggle', { method: 'POST', body: { id } });
    toast(res.message, 'info');
    const vc = document.getElementById('viewContainer');
    if (vc) incentives_deductions(vc, 'rules');
  } catch (err) { toast(err.message, 'error'); }
}

async function deleteAutoRuleNow(id, name) {
  if (!confirm(`Hapus aturan otomatis '${name}'?`)) return;
  try {
    const res = await api('payroll_rule_delete', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
    const vc = document.getElementById('viewContainer');
    if (vc) incentives_deductions(vc, 'rules');
  } catch (err) { toast(err.message, 'error'); }
}

async function syncIncentiveAutoRules(ruleId = null) {
  try {
    const res = await api('payroll_auto_sync', {
      method: 'POST',
      body: { period: _incPeriod, rule_id: ruleId },
    });
    toast(res.message || 'Auto-Sync selesai.', 'success');
    const vc = document.getElementById('viewContainer');
    if (vc) incentives_deductions(vc, 'adjustments');
  } catch (err) { toast(err.message, 'error'); }
}

export const exportsMap = {
  incentives_deductions,
  switchIncentiveTab,
  applyIncTileFilter,
  changeIncentivePeriod,
  applyIncentiveFilters,
  resetIncentiveFilters,
  openManualAdjModal,
  openManualAdjModalById,
  deleteIncentiveAdj,
  openAutoRuleModal,
  openAutoRuleModalById,
  toggleAutoRuleNow,
  deleteAutoRuleNow,
  syncIncentiveAutoRules,
};
