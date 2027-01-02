import { api, fmtRp, esc, escJs, statusBadge, opticalBadge, toast, openModal, closeModal, openDrawer, closeDrawer, navigate, canViewMoney, state, renderMicroCards, getInitials, EXEC_ICONS, mountOdpRadarWidget, PRORATA_MODE_LABELS, formatPayMethodLabel, formatProrataModeLabel } from './shared.js?v=12.71';

// =========================================================================
// 3. MANAJEMEN PELANGGAN & CRM
// =========================================================================
let _custCache = [];
let _custFilters = { q: '', status: 'all', area: 'all', service_type: 'all', free_only: '', online_only: '', unpaid_only: '' };
let _crmFilterOpen = (() => {
  try {
    return localStorage.getItem('vizbill_crm_filters_open') === '1';
  } catch (_) {
    return false;
  }
})();

function serviceModeBadge(stype) {
  const t = String(stype || 'pppoe').toLowerCase();
  if (t === 'hotspot') return '<span class="badge badge-purple" style="font-size:10px;padding:2px 7px;">📶 HOTSPOT</span>';
  if (t === 'dedicated') return '<span class="badge badge-warning" style="font-size:10px;padding:2px 7px;">🏢 STATIC IP</span>';
  return '<span class="badge badge-info" style="font-size:10px;padding:2px 7px;">🔌 PPPoE</span>';
}

function buildCrmExecutiveTiles(mc = {}, freeSummary = {}, activeKey = 'all') {
  const all = Math.max(0, Number(mc.all_cnt || 0));
  const denom = Math.max(1, all);
  const pppoe = Number(mc.pppoe_cnt || 0);
  const hs = Number(mc.hotspot_cnt || 0);
  const ded = Number(mc.dedicated_cnt || 0);
  const active = Number(mc.active_cnt || 0);
  const online = Number(mc.online_cnt || 0);
  const iso = Number(mc.isolated_cnt || 0);
  const susp = Number(mc.suspended_cnt || 0);
  const term = Number(mc.terminated_cnt || 0);
  const paused = Number(mc.paused_cnt || (susp + term));
  const freeCnt = Number(mc.free_cnt || freeSummary.total_free || 0);
  const bonusHs = Number(mc.bonus_hs_cnt || 0);
  const unpaidCust = Number(mc.unpaid_cust_cnt || 0);
  const mrr = Number(mc.mrr_active || 0);
  const showMoney = canViewMoney();
  const pct = (n, d = denom) => Math.max(0, Math.min(100, Math.round((Number(n) / Math.max(1, Number(d))) * 100)));

  const tiles = [
    {
      key: 'all', cls: 'crm-tile-indigo', icon: EXEC_ICONS.users,
      title: 'Total Pelanggan', count: all, unit: 'Pelanggan', pct: pct(active),
      pill: `${pct(active)}% aktif`,
      meta: showMoney ? `${active} aktif • MRR ${fmtRp(mrr)}` : `${active} pelanggan aktif`,
      onclick: "Views.applyCrmTileFilter('all')",
    },
    {
      key: 'pppoe', cls: 'crm-tile-sky', icon: EXEC_ICONS.fiber,
      title: 'PPPoE FTTH', count: pppoe, unit: 'Pelanggan', pct: pct(pppoe),
      pill: `${pct(pppoe)}%`,
      meta: 'Koneksi fiber optik ONT',
      onclick: "Views.applyCrmTileFilter('pppoe')",
    },
    {
      key: 'hotspot', cls: 'crm-tile-emerald', icon: EXEC_ICONS.wifi,
      title: 'Hotspot / Member', count: hs, unit: 'Member', pct: pct(hs),
      pill: `${pct(hs)}%`,
      meta: bonusHs > 0 ? `+${bonusHs} akun bonus hotspot` : 'Member WiFi & captive portal',
      onclick: "Views.applyCrmTileFilter('hotspot')",
    },
    {
      key: 'dedicated', cls: 'crm-tile-violet', icon: EXEC_ICONS.server,
      title: 'Static IP / Dedicated', count: ded, unit: 'Akun', pct: pct(ded),
      pill: `${pct(ded)}%`,
      meta: 'Corporate 1:1 SLA & IP publik',
      onclick: "Views.applyCrmTileFilter('dedicated')",
    },
    {
      key: 'online', cls: 'crm-tile-teal', icon: EXEC_ICONS.pulse, livePulse: online > 0,
      title: 'Online Real-Time', count: online, unit: 'Online', pct: pct(online, Math.max(1, active)),
      pill: `${pct(online, Math.max(1, active))}%`,
      meta: `Terhubung dari ${active} layanan aktif`,
      onclick: "Views.applyCrmTileFilter('online')",
    },
    {
      key: 'isolated', cls: 'crm-tile-rose', icon: EXEC_ICONS.shield,
      title: 'Terisolir', count: iso, unit: 'Isolir', pct: pct(iso),
      pill: `${pct(iso)}%`,
      meta: `${iso} terisolir • ${unpaidCust} punya tunggakan`,
      onclick: "Views.applyCrmTileFilter('isolated')",
    },
    {
      key: 'suspended', cls: 'crm-tile-amber', icon: EXEC_ICONS.pause,
      title: 'Cuti & Berhenti', count: paused, unit: 'Arsip', pct: pct(paused),
      pill: `${susp} cuti`,
      meta: `${susp} cuti sementara • ${term} berhenti`,
      onclick: "Views.applyCrmTileFilter('suspended')",
    },
    {
      key: 'free', cls: 'crm-tile-slate', icon: EXEC_ICONS.gift,
      title: 'Pelanggan Gratis', count: freeCnt, unit: 'Gratis', pct: pct(freeCnt),
      pill: 'Bebas Isolir',
      meta: showMoney ? `Subsidi ${fmtRp(freeSummary.monthly_subsidy_value || 0)}/bln` : `${freeCnt} akun bebas tagihan`,
      onclick: "Views.applyCrmTileFilter('free')",
    },
  ];

  return renderMicroCards(tiles, activeKey, 4, 'margin-bottom:10px;');
}

function getActiveCrmTileKey(f = _custFilters) {
  if (f.service_type === 'free') return 'free';
  if (f.online_only === '1') return 'online';
  if (f.status === 'isolated') return 'isolated';
  if (f.status === 'paused' || f.status === 'suspended' || f.status === 'terminated') return 'suspended';
  if (f.service_type === 'pppoe') return 'pppoe';
  if (f.service_type === 'hotspot') return 'hotspot';
  if (f.service_type === 'dedicated') return 'dedicated';
  if (f.free_only === '1') return 'free';
  return 'all';
}

function applyCrmTileFilter(key) {
  const base = { q: _custFilters.q || '', area: _custFilters.area || 'all', status: 'all', service_type: 'all', free_only: '', online_only: '', unpaid_only: '' };
  if (key === 'pppoe' || key === 'hotspot' || key === 'dedicated' || key === 'free') {
    base.service_type = key;
  } else if (key === 'isolated') {
    base.status = 'isolated';
  } else if (key === 'suspended') {
    base.status = 'paused';
  } else if (key === 'online') {
    base.online_only = '1';
  }
  _custFilters = base;
  const vc = document.getElementById('viewContainer');
  if (vc) customers(vc, _custFilters);
}

function setCustomerModeFilter(mode) {
  _custFilters = { ..._custFilters, service_type: mode, online_only: '', unpaid_only: '' };
  if (mode !== 'free' && _custFilters.free_only === '1') {
    _custFilters.free_only = '';
  }
  const vc = document.getElementById('viewContainer');
  if (vc) customers(vc, _custFilters);
}

function openCustomerModalById(id) {
  const found = _custCache.find(x => Number(x.id) === Number(id)) || _freeCache.find(x => Number(x.id) === Number(id));
  if (!found) {
    toast('Data pelanggan tidak ditemukan.', 'error');
    return;
  }
  openCustomerModal(found);
}

async function customers(el, filters = null) {
  if (filters && typeof filters === 'object') {
    _custFilters = { ..._custFilters, ...filters };
  }
  const f = _custFilters;
  const isFreeTab = f.service_type === 'free';
  if (isFreeTab) {
    return renderFreeCustomersInsideCrm(el);
  }
  const res = await api('customers', { params: f });
  const items = res.data.items || [];
  _custCache = items;
  const areas = res.data.areas || [];
  const mc = res.data.mode_counts || {};
  const freeSum = res.data.free_summary || {};
  const activeTileKey = getActiveCrmTileKey(f);

  const modeTab = (id, lbl) =>
    `<button type="button" class="segmented-tab ${(f.service_type || 'all') === id ? 'active' : ''}" onclick="Views.setCustomerModeFilter('${id}')">${lbl}</button>`;

  const advCnt = [
    f.status && f.status !== 'all',
    f.area && f.area !== 'all',
    f.free_only !== '' && f.free_only !== undefined && f.free_only !== null,
    Boolean(f.unpaid_only),
  ].filter(Boolean).length;
  const hasAnyFilter = Boolean(advCnt > 0 || f.q || f.online_only === '1' || (f.service_type && f.service_type !== 'all'));
  const crmDrawerOpen = _crmFilterOpen;

  const statusLabels = {
    active: 'Aktif',
    isolated: 'Terisolir',
    paused: 'Cuti & Berhenti',
    suspended: 'Cuti / Suspend',
    terminated: 'Berhenti Permanen',
  };
  const crmChips = [];
  if (f.online_only === '1') crmChips.push({ key: 'online_only', label: `● Online (${items.length})` });
  if (f.unpaid_only === '1') crmChips.push({ key: 'unpaid_only', label: '💳 Semua Punya Tunggakan' });
  else if (f.unpaid_only === 'overdue_prev') crmChips.push({ key: 'unpaid_only', label: '📅 Menunggak dari Bulan Lalu' });
  else if (f.unpaid_only === 'overdue_current') crmChips.push({ key: 'unpaid_only', label: '⏱ Lewat Jatuh Tempo Bulan Ini' });
  if (f.status && f.status !== 'all') crmChips.push({ key: 'status', label: `Status: ${statusLabels[f.status] || f.status}` });
  if (f.area && f.area !== 'all') crmChips.push({ key: 'area', label: `Area: ${f.area}` });
  if (f.free_only === '1') crmChips.push({ key: 'free_only', label: 'Billing: Gratis' });
  else if (f.free_only === '0') crmChips.push({ key: 'free_only', label: 'Billing: Berbayar' });
  if (f.q) crmChips.push({ key: 'q', label: `Cari: "${f.q}"` });

  const exportParams = new URLSearchParams({ action: 'export_csv', type: 'customers' });
  if (state.selectedPopId) exportParams.set('pop_id', state.selectedPopId);
  if (f.q) exportParams.set('q', f.q);
  if (f.status && f.status !== 'all') exportParams.set('status', f.status);
  if (f.area && f.area !== 'all') exportParams.set('area', f.area);
  if (f.service_type && f.service_type !== 'all') exportParams.set('service_type', f.service_type);
  if (f.free_only !== '' && f.free_only !== undefined && f.free_only !== null) exportParams.set('free_only', f.free_only);
  if (f.online_only === '1') exportParams.set('online_only', '1');
  if (f.unpaid_only) exportParams.set('unpaid_only', f.unpaid_only);

  el.innerHTML = `
    ${buildCrmExecutiveTiles(mc, freeSum, activeTileKey)}

    <div class="card cm-surface-card">
      <div class="cm-cmd-bar">
        <div class="toolbar-group">
          <div class="segmented-tabs">
            ${modeTab('all', `Semua (${mc.all_cnt || 0})`)}
            ${modeTab('pppoe', `PPPoE (${mc.pppoe_cnt || 0})`)}
            ${modeTab('hotspot', `Hotspot (${mc.hotspot_cnt || 0})`)}
            ${modeTab('dedicated', `Dedicated (${mc.dedicated_cnt || 0})`)}
            ${modeTab('free', `Gratis (${mc.free_cnt || 0})`)}
          </div>
        </div>
        <div class="cm-cmd-actions">
          <input id="custSearch" class="input cm-search-input" placeholder="🔍 Cari nama, ID, HP, User, IP..." value="${esc(f.q || '')}">
          <button id="crmFilterToggleBtn" type="button" data-adv-cnt="${advCnt}" class="btn btn-sm fin-filter-toggle ${crmDrawerOpen ? 'is-active' : ''}" aria-expanded="${crmDrawerOpen ? 'true' : 'false'}" onclick="Views.toggleCrmFilterPanel()">
            ${crmDrawerOpen ? `🔍 Filter${advCnt > 0 ? ` (${advCnt})` : ''} ▴` : `🔍 Filter${advCnt > 0 ? ` (${advCnt})` : ''} ▾`}
          </button>
          <a class="btn btn-ghost btn-sm" href="api.php?${exportParams.toString()}" title="Export CSV sesuai filter aktif">⬇ CSV</a>
          <button class="btn btn-primary btn-sm" onclick="Views.openCustomerModal()">+ Tambah</button>
        </div>
      </div>

      <div id="crmAdvFilterWrap" class="cm-adv-drawer ${crmDrawerOpen ? '' : 'is-collapsed'}" style="margin-top:8px;">
        <div class="toolbar-group" style="flex:1;flex-wrap:wrap;gap:8px;">
          <select id="custStatus" class="input" style="width:185px;">
            <option value="all">Semua Status</option>
            <option value="active" ${f.status === 'active' ? 'selected' : ''}>● Aktif</option>
            <option value="isolated" ${f.status === 'isolated' ? 'selected' : ''}>✕ Terisolir</option>
            <option value="paused" ${f.status === 'paused' ? 'selected' : ''}>⏸⛔ Cuti &amp; Berhenti</option>
            <option value="suspended" ${f.status === 'suspended' ? 'selected' : ''}>⏸ Cuti / Stop Sementara</option>
            <option value="terminated" ${f.status === 'terminated' ? 'selected' : ''}>⛔ Berhenti Permanen</option>
          </select>
          <select id="custArea" class="input" style="width:165px;">
            <option value="all">Semua Area</option>
            ${areas.map(a => `<option value="${esc(a)}" ${f.area === a ? 'selected' : ''}>${esc(a)}</option>`).join('')}
          </select>
          <select id="custFreeFilter" class="input" style="width:185px;">
            <option value="" ${!f.free_only ? 'selected' : ''}>Semua Jenis Billing</option>
            <option value="0" ${f.free_only === '0' ? 'selected' : ''}>Pelanggan Berbayar</option>
            <option value="1" ${f.free_only === '1' ? 'selected' : ''}>Pelanggan Gratis (${mc.free_cnt || 0})</option>
          </select>
          <select id="custUnpaidFilter" class="input" style="width:225px;">
            <option value="" ${!f.unpaid_only ? 'selected' : ''}>Semua Status Tagihan</option>
            <option value="1" ${f.unpaid_only === '1' ? 'selected' : ''}>💳 Semua Tunggakan (${mc.unpaid_cust_cnt || 0})</option>
            <option value="overdue_prev" ${f.unpaid_only === 'overdue_prev' ? 'selected' : ''}>📅 Tunggak Bln Lalu (${mc.overdue_prev_cust_cnt || 0})</option>
            <option value="overdue_current" ${f.unpaid_only === 'overdue_current' ? 'selected' : ''}>⏱ Lewat JT Bln Ini (${mc.overdue_curr_cust_cnt || 0})</option>
          </select>
          <button class="btn btn-primary btn-sm" id="btnCustFilter">Terapkan</button>
          ${hasAnyFilter ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetCrmFilters()">↺ Reset</button>` : ''}
        </div>
      </div>

      ${crmChips.length ? `
      <div class="cm-filter-chips" style="margin-top:8px;">
        ${crmChips.map(ch => `<span class="cm-chip">${esc(ch.label)} <button type="button" onclick="Views.removeCrmFilterChip('${escJs(ch.key)}')" title="Hapus filter">&times;</button></span>`).join('')}
        <button type="button" class="btn btn-ghost btn-sm" style="padding:2px 8px;font-size:10.5px;" onclick="Views.resetCrmFilters()">↺ Reset Semua</button>
      </div>` : ''}

      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Pelanggan</th>
              <th>Mode, Paket &amp; Akun</th>
              <th>Jaringan / ODP / IP</th>
              <th>Tunggakan</th>
              <th>Status</th>
              <th class="text-right">Aksi Cepat</th>
            </tr>
          </thead>
          <tbody>
            ${items.length ? items.map(c => {
              const st = c.service_type || 'pppoe';
              let netCell = '';
              if (st === 'hotspot') {
                netCell = `
                  <div class="mono" style="font-size:11.5px;">${c.mac_address ? '🔒 MAC: ' + esc(c.mac_address) : '📶 Captive Portal Login'}</div>
                  <div class="text-muted" style="font-size:11px;margin-top:2px;">Router: ${esc(c.router_name || '-')}</div>
                `;
              } else if (st === 'dedicated') {
                netCell = `
                  <div class="mono" style="font-size:11.5px;color:var(--gold);font-weight:700;">🌐 ${esc(c.static_ip || 'Dynamic Pool')}</div>
                  <div class="text-muted mono" style="font-size:11px;margin-top:2px;">${esc(c.odp_code || c.router_name || '-')} ${c.rx_power_dbm !== null && c.rx_power_dbm !== undefined && Number(c.rx_power_dbm) !== 0 ? '• ' + Number(c.rx_power_dbm).toFixed(1) + ' dBm' : ''}</div>
                `;
              } else {
                netCell = `
                  <div class="mono" style="font-size:12px;">${esc(c.odp_code || '-')} #${c.odp_port || '-'}</div>
                  <div style="margin-top:3px;">${c.rx_power_dbm !== null && c.rx_power_dbm !== undefined && Number(c.rx_power_dbm) !== 0 ? opticalBadge(c.rx_power_dbm) : '<span class="badge badge-muted mono" style="font-size:10px;">Belum diukur</span>'}</div>
                `;
              }
              return `
              <tr>
                <td>
                  <div style="display:flex;align-items:center;gap:10px;">
                    <span class="crm-avatar">${esc(getInitials(c.full_name))}</span>
                    <div style="min-width:0;">
                      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                        <span style="font-weight:700;cursor:pointer;color:var(--text-primary);" onclick="Views.openCustomerDrawer(${c.id})">${esc(c.full_name)}</span>
                        ${Number(c.is_free) === 1 ? `<span class="badge badge-success" style="font-size:10px;padding:1px 6px;" title="${esc(c.free_category || 'Gratis')}">GRATIS</span>` : ''}
                      </div>
                      <div class="text-muted mono" style="font-size:11px;">${esc(c.customer_code)} • ${esc(c.phone)} • ${esc(c.area)}</div>
                    </div>
                  </div>
                </td>
                <td>
                  <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                    ${serviceModeBadge(st)}
                    <span style="font-weight:600;">${esc(c.package_name || '-')}</span>
                  </div>
                  <div class="text-muted mono" style="font-size:11.5px;margin-top:3px;">${esc(c.pppoe_username || '-')}${canViewMoney() ? ` (${Number(c.is_free) === 1 ? 'Rp 0 / Gratis' : fmtRp(c.package_price) + '/bln'})` : (Number(c.is_free) === 1 ? ' (Gratis)' : '')}</div>
                </td>
                <td>${netCell}</td>
                <td class="mono" style="white-space:nowrap;font-weight:700;color:${Number(c.is_free) === 1 ? 'var(--emerald)' : ((c.has_unpaid !== undefined ? Boolean(c.has_unpaid) : Number(c.unpaid_balance || 0) > 0) ? 'var(--rose)' : 'var(--emerald)')};">
                  ${(() => {
                    if (Number(c.is_free) === 1) return '<div>🎁 Bebas Invoice</div>';
                    const hasUnpaid = c.has_unpaid !== undefined ? Boolean(c.has_unpaid) : Number(c.unpaid_balance || 0) > 0;
                    const hasPrev = c.has_overdue_prev !== undefined ? Boolean(c.has_overdue_prev) : Number(c.overdue_prev_balance || 0) > 0;
                    const hasCurr = c.has_overdue_curr !== undefined ? Boolean(c.has_overdue_curr) : Number(c.overdue_curr_balance || 0) > 0;
                    if (!canViewMoney()) {
                      return `
                        <div>${hasUnpaid ? '⏳ Belum Lunas' : '✓ Lunas'}</div>
                        ${hasPrev ? '<div style="font-size:10px;color:#b91c1c;margin-top:2px;">📅 Menunggak Bln Lalu</div>' : ''}
                        ${hasCurr ? '<div style="font-size:10px;color:#b45309;margin-top:1px;">⏱ Lewat JT Bln Ini</div>' : ''}
                      `;
                    }
                    return `
                      <div>${hasUnpaid ? fmtRp(c.unpaid_balance) : 'Lunas'}</div>
                      ${hasPrev ? `<div style="font-size:10px;color:#b91c1c;margin-top:2px;">📅 Bln Lalu: ${fmtRp(c.overdue_prev_balance)}</div>` : ''}
                      ${hasCurr ? `<div style="font-size:10px;color:#b45309;margin-top:1px;">⏱ JT Bln Ini: ${fmtRp(c.overdue_curr_balance)}</div>` : ''}
                    `;
                  })()}
                </td>
                <td>
                  ${statusBadge(c.status)}
                  <div class="text-muted" style="font-size:11px;margin-top:3px;">
                    ${c.status === 'suspended' && c.resume_date
                      ? `📅 Aktif: ${esc(c.resume_date)}`
                      : (c.status === 'terminated'
                          ? `Arsip ${esc(String(c.terminated_at || '').slice(0, 10))}`
                          : (Number(c.is_online) ? '🟢 Online' + (Number(c.current_rx_mbps) > 0 ? ' ' + c.current_rx_mbps + 'M' : '') : '⚪ Offline'))}
                  </div>
                </td>
                <td class="text-right" style="white-space:nowrap;">
                  <button class="btn btn-ghost btn-sm" onclick="Views.openCustomerDrawer(${c.id})">360°</button>
                  <button class="btn btn-ghost btn-sm" onclick="Views.openCustomerModalById(${c.id})">Edit</button>
                  ${c.status === 'active'
                    ? `<button class="btn btn-danger btn-sm" onclick="Views.toggleIsolir(${c.id}, true)">Isolir</button>`
                    : (c.status === 'terminated'
                        ? `<button class="btn btn-ghost btn-sm" onclick="Views.toggleIsolir(${c.id}, false)" title="Re-Aktivasi / Daftar Ulang">♻ Aktifkan</button>`
                        : `<button class="btn btn-emerald btn-sm" onclick="Views.toggleIsolir(${c.id}, false)">Aktifkan</button>`)
                  }
                </td>
              </tr>`;
            }).join('') : '<tr><td colspan="6" class="text-muted" style="text-align:center;padding:28px;">Tidak ada pelanggan sesuai filter yang dipilih.</td></tr>'}
          </tbody>
        </table>
      </div>
    </div>
  `;

  const applyFilter = () => {
    const pickedStatus = document.getElementById('custStatus').value;
    const incompatibleOnline = ['isolated', 'paused', 'suspended', 'terminated'].includes(pickedStatus);
    customers(el, {
      q: document.getElementById('custSearch').value,
      status: pickedStatus,
      area: document.getElementById('custArea').value,
      free_only: document.getElementById('custFreeFilter').value,
      unpaid_only: document.getElementById('custUnpaidFilter')?.value || '',
      service_type: _custFilters.service_type || 'all',
      online_only: incompatibleOnline ? '' : (_custFilters.online_only || ''),
    });
  };
  document.getElementById('btnCustFilter').addEventListener('click', applyFilter);
  document.getElementById('custSearch').addEventListener('keydown', (e) => { if (e.key === 'Enter') applyFilter(); });
  document.getElementById('custStatus').addEventListener('change', applyFilter);
  document.getElementById('custArea').addEventListener('change', applyFilter);
  document.getElementById('custFreeFilter').addEventListener('change', applyFilter);
  document.getElementById('custUnpaidFilter')?.addEventListener('change', applyFilter);
}

async function openCustomerDrawer(id) {
  try {
    const res = await api('customer_detail', { params: { id } });
    const { customer: c, invoices, tickets } = res.data;
    const st = c.service_type || 'pppoe';
    const isHs = st === 'hotspot';
    window._lastDrawerCust = c;
    window._lastDrawerUnpaid = (invoices || [])
      .filter(i => i.status !== 'paid')
      .reduce((acc, i) => acc + Math.max(0, Number(i.total_amount || 0) - Number(i.paid_amount || 0)), 0);

    const devLabels = {
      customer_owned: 'Milik Pelanggan',
      returned: '✓ Sudah Ditarik (Masuk Stok Gudang POP)',
      pending_pickup: '⏳ Perlu Ditarik Teknisi',
    };

    const lifecycleBanner = c.status === 'suspended' ? `
      <div style="padding:11px 14px;border-radius:11px;background:rgba(245,158,11,0.1);border:1px solid rgba(245,158,11,0.35);margin-bottom:14px;font-size:12.5px;">
        <div style="font-weight:800;color:var(--gold);">⏸ Layanan Sedang STOP SEMENTARA (Cuti)</div>
        <div style="margin-top:3px;">Alasan: <b>${esc(c.suspend_reason || '-')}</b></div>
        <div class="text-muted" style="font-size:11.5px;margin-top:2px;">
          Mulai: ${esc(String(c.suspended_at || '-').slice(0, 16))}
          ${c.resume_date ? ` • Dijadwalkan Auto-Aktif: <b style="color:var(--emerald);">${esc(c.resume_date)}</b>` : ' • Menunggu aktivasi manual'}
        </div>
        <div class="text-muted" style="font-size:11px;margin-top:2px;">Tagihan bulanan dijeda otomatis &amp; Port ODP tetap tersimpan.</div>
      </div>
    ` : (c.status === 'terminated' ? `
      <div style="padding:11px 14px;border-radius:11px;background:rgba(244,63,94,0.1);border:1px solid rgba(244,63,94,0.38);margin-bottom:14px;font-size:12.5px;">
        <div style="font-weight:800;color:var(--rose);">⛔ Pelanggan Berstatus STOP PERMANEN (Arsip)</div>
        <div style="margin-top:3px;">Alasan: <b>${esc(c.suspend_reason || '-')}</b></div>
        <div class="text-muted" style="font-size:11.5px;margin-top:2px;">
          Tanggal Berhenti: ${esc(String(c.terminated_at || '-').slice(0, 16))}
          ${c.device_return_status ? ` • Perangkat: <b>${esc(devLabels[c.device_return_status] || c.device_return_status)}</b>` : ''}
        </div>
        <div class="text-muted" style="font-size:11px;margin-top:2px;">Histori tagihan &amp; pembayaran tetap diarsipkan. Klik <b>♻ Re-Aktivasi</b> bila pelanggan berlangganan lagi.</div>
      </div>
    ` : '');

    const freeBanner = Number(c.is_free) === 1 ? `
      <div style="padding:11px 14px;border-radius:11px;background:rgba(16,185,129,0.1);border:1px solid rgba(16,185,129,0.38);margin-bottom:14px;font-size:12.5px;">
        <div style="font-weight:800;color:var(--emerald);">🎁 PELANGGAN GRATIS — Bebas Invoice &amp; Bebas Auto-Isolir</div>
        <div style="margin-top:3px;">Kategori: <b>${esc(c.free_category || 'Gratis')}</b>${c.free_reason ? ` • Alasan: <b>${esc(c.free_reason)}</b>` : ''}</div>
        <div class="text-muted" style="font-size:11.5px;margin-top:2px;">
          Masa Berlaku: ${c.free_until ? `<b>Berbatas s/d ${esc(c.free_until)}</b>` : '<b>∞ Gratis Permanen</b>'}${canViewMoney() ? ` • Nilai Paket Disubsidi: <b class="mono">${fmtRp(c.package_price)}/bln</b>` : ''}
        </div>
      </div>
    ` : '';

    openDrawer(`Customer 360° — ${c.full_name}`, `
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;flex-wrap:wrap;gap:10px;">
        <div>
          <div class="mono text-secondary">${esc(c.customer_code)} • PIN Portal: <b>${esc(c.portal_pin)}</b></div>
          <div style="margin-top:5px;display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            ${serviceModeBadge(st)} ${statusBadge(c.status)} ${Number(c.is_free) === 1 ? '<span class="badge badge-success">🎁 GRATIS</span>' : ''} ${!isHs ? opticalBadge(c.rx_power_dbm) : ''}
            <span class="badge ${Number(c.is_online) ? 'badge-success' : 'badge-muted'}">${Number(c.is_online) ? 'Online' + (Number(c.current_rx_mbps) > 0 ? ' ' + c.current_rx_mbps + ' Mbps' : '') : 'Offline'}</span>
          </div>
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          <button class="btn btn-ghost btn-sm" onclick="App.closeDrawer();Views.openCustomerModal(window._lastDrawerCust);">✎ Edit</button>
          ${Number(c.is_free) === 1
            ? `<button class="btn btn-ghost btn-sm" onclick="Views.openSetFreeModal(window._lastDrawerCust)">🎁 Ubah Gratis</button>`
            : `<button class="btn btn-ghost btn-sm" onclick="Views.openSetFreeModal(window._lastDrawerCust)">🎁 Jadikan Gratis</button>`
          }
          ${c.status === 'active'
            ? `<button class="btn btn-danger btn-sm" onclick="Views.toggleIsolir(${c.id}, true)">⚡ Isolir</button>`
            : (c.status === 'isolated'
                ? `<button class="btn btn-emerald btn-sm" onclick="Views.toggleIsolir(${c.id}, false)">✓ Buka Isolir</button>`
                : (c.status === 'suspended'
                    ? `<button class="btn btn-emerald btn-sm" onclick="Views.toggleIsolir(${c.id}, false)">▶ Aktifkan (Selesai Cuti)</button>`
                    : `<button class="btn btn-emerald btn-sm" onclick="Views.toggleIsolir(${c.id}, false)">♻ Re-Aktivasi</button>`))
          }
          ${c.status === 'active' || c.status === 'isolated'
            ? `<button class="btn btn-gold btn-sm" onclick="Views.openSuspendModal()">⏸ Stop Sementara</button>`
            : ''
          }
          ${c.status !== 'terminated'
            ? `<button class="btn btn-danger btn-sm" onclick="Views.openTerminateModal()">⛔ Stop Permanen</button>`
            : ''
          }
          <button class="btn btn-primary btn-sm" onclick="Views.quickSendWa(${c.id}, '${escJs(c.full_name)}', '${escJs(c.phone)}', 'Halo ${escJs(c.full_name)}, info dari Billing VizBill.')">💬 WA</button>
          ${c.status !== 'terminated' && String(c.service_type || 'pppoe').toLowerCase() !== 'hotspot'
            ? `<button class="btn btn-ghost btn-sm" onclick="Views.openReplaceOntModal(${c.id})">🔄 Ganti ONT Error</button>`
            : ''
          }
        </div>
      </div>
      ${freeBanner}
      ${lifecycleBanner}

      <div class="card" style="padding:14px;margin-bottom:14px;background:var(--bg-elevated);">
        <div style="font-weight:700;margin-bottom:8px;font-size:13px;">Data Teknis &amp; Provisioning (${isHs ? 'Hotspot Member' : (st === 'dedicated' ? 'Dedicated / Static IP' : 'FTTH PPPoE')})</div>
        <div class="form-grid" style="gap:8px;font-size:12.5px;">
          <div><span class="text-muted">Paket:</span> <b>${esc(c.package_name)}</b></div>
          <div><span class="text-muted">Tarif:</span> <b class="mono">${canViewMoney() ? fmtRp(c.package_price) : 'Terbatas (Role)'}</b></div>
          <div><span class="text-muted">${isHs ? 'Hotspot User' : 'PPPoE / Auth User'}:</span> <code class="mono">${esc(c.pppoe_username)}</code></div>
          <div><span class="text-muted">${isHs ? 'Hotspot Pass' : 'Password'}:</span> <code class="mono">${esc(c.pppoe_password)}</code></div>
          <div><span class="text-muted">Router POP:</span> ${esc(c.router_name || '-')}</div>
          <div><span class="text-muted">Node ODP:</span> ${esc(c.odp_code || '-')} ${c.odp_port ? `Port #${c.odp_port}` : ''}</div>
          <div><span class="text-muted">Nama / Tipe ONT:</span> <b>${esc(c.ont_name || '-')}</b></div>
          <div><span class="text-muted">ONT/AP Serial:</span> <code class="mono">${esc(c.ont_serial || '-')}</code></div>
          <div><span class="text-muted">IP Static:</span> <code class="mono">${esc(c.static_ip || 'Dynamic Pool')}</code></div>
          <div><span class="text-muted">${isHs ? 'MAC Binding' : 'MAC Address'}:</span> <code class="mono">${esc(c.mac_address || (isHs ? 'Bebas (Captive Portal)' : '-'))}</code></div>
          <div style="grid-column:1/-1;"><span class="text-muted">Model Invoice:</span> <span class="badge badge-info">${esc(c.billing_cycle_type === 'anniversary' ? 'Anniversary' : (c.billing_cycle_type === 'inherit' || !c.billing_cycle_type ? 'Ikut Default Sistem' : c.billing_cycle_type))}</span> ${c.billing_cycle_type !== 'anniversary' && c.invoice_issue_day ? `<span class="badge badge-muted">Terbit Tgl ${c.invoice_issue_day}</span>` : ''} <span class="badge badge-muted">${esc(c.payment_mode === 'postpaid' ? 'Pasca Bayar' : (c.payment_mode === 'prepaid' ? 'Prabayar' : 'Default Bayar'))}</span> ${c.due_mode === 'relative_days' ? `<span class="badge badge-warning">JT H+${c.due_days_after || 7}</span>` : (c.due_mode === 'fixed_day' ? `<span class="badge badge-warning">JT Tgl ${c.billing_day || 12}</span>` : '')} ${c.default_payment_method && c.default_payment_method !== 'inherit' ? `<span class="badge badge-muted">💳 ${esc(formatPayMethodLabel(c.default_payment_method))}</span>` : ''}</div>
          <div style="grid-column:1/-1;"><span class="text-muted">Biaya Pasang Baru (PSB):</span> ${(() => {
            const fee = Number(c.installation_fee || 0);
            const hasPsb = c.installation_fee_mode !== 'free_promo' && (fee > 0 || invoices.some(x => x.has_installation_fee || Number(x.installation_fee || 0) > 0));
            if (c.installation_fee_mode === 'free_promo' || (!hasPsb && fee <= 0)) {
              return `<span class="badge badge-success">🎉 Gratis Biaya Pasang Baru${canViewMoney() ? ' (Rp 0)' : ''}</span>`;
            }
            const psbPaidInv = invoices.find(x => (x.has_installation_fee || Number(x.installation_fee || 0) > 0) && x.status === 'paid');
            const psbOpenInv = invoices.find(x => (x.has_installation_fee || Number(x.installation_fee || 0) > 0) && !['paid', 'cancelled', 'void', 'written_off'].includes(x.status));
            const feeTxt = canViewMoney() ? `<b class="mono">${fmtRp(fee)}</b> ` : '';
            if (Number(c.installation_paid) === 1 || psbPaidInv) {
              return `${feeTxt}<span class="badge badge-success">✓ Lunas${psbPaidInv ? ` (${esc(psbPaidInv.invoice_no)})` : ''}</span>`;
            }
            if (psbOpenInv) {
              return `${feeTxt}<span class="badge badge-info">🕒 Bayar Setelah Aktivasi (${esc(psbOpenInv.invoice_no)})</span>`;
            }
            return `${feeTxt}<span class="badge badge-warning">🗓 Masuk Siklus Tagihan Berikutnya</span>`;
          })()}</div>
          ${Number(c.bonus_hotspot_enabled || 0) === 1 && c.bonus_hotspot_username ? `
            <div style="grid-column:1/-1;margin-top:4px;padding:8px 10px;border-radius:9px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.28);display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
              <div>
                <span style="font-weight:700;color:var(--emerald);">🎁 Bonus 1 User Hotspot:</span>
                <code class="mono">${esc(c.bonus_hotspot_username)}</code> / <code class="mono">${esc(c.bonus_hotspot_password || '-')}</code>
                ${c.bonus_hotspot_package_name ? `<span class="text-muted">(${esc(c.bonus_hotspot_package_name)})</span>` : ''}
              </div>
              <span class="badge ${c.status === 'isolated' ? 'badge-danger' : (c.status === 'active' ? 'badge-success' : 'badge-warning')}" style="font-size:10px;">
                ${c.status === 'isolated' ? '🔒 Terisolir (Ikut Paket Utama)' : (c.status === 'active' ? '✓ Aktif (Sync Paket Utama)' : '⏸ Nonaktif (Ikut Paket Utama)')}
              </span>
            </div>` : ''}
        </div>
        <div style="margin-top:8px;font-size:12px;color:var(--text-secondary);">📍 ${esc(c.address || '-')}</div>
      </div>

      <div style="font-weight:700;margin-bottom:8px;">Riwayat Tagihan (${invoices.length})</div>
      <div class="table-wrap" style="margin-bottom:16px;">
        <table class="data-table">
          <thead><tr><th>Invoice</th>${canViewMoney() ? '<th>Total</th>' : ''}<th>Status</th><th>Aksi</th></tr></thead>
          <tbody>
            ${invoices.map(i => `
              <tr>
                <td><div class="mono" style="font-size:11.5px;">${esc(i.invoice_no)}</div><div class="text-muted" style="font-size:11px;">${esc(i.billing_period)} • JT ${esc(i.due_date)}</div></td>
                ${canViewMoney() ? `<td class="mono" style="font-weight:700;">${fmtRp(i.total_amount)}</td>` : ''}
                <td>${statusBadge(i.status)}</td>
                <td>
                  ${!['paid', 'written_off', 'cancelled', 'void'].includes(i.status) && canViewMoney()
                    ? `${Number(i.claimable_remaining ?? (Number(i.total_amount || 0) - Number(i.paid_amount || 0) - Number(i.pending_amount || 0))) > 0.01
                        ? `<button class="btn ${Number(i.customer_pending_collector_cnt || 0) > 0 || Number(i.pending_amount || 0) > 0 ? 'btn-ghost' : 'btn-emerald'} btn-sm" onclick="Views.openPayModal(${i.id}, '${escJs(i.invoice_no)}', '${escJs(c.full_name)}', ${i.total_amount}, ${i.paid_amount || 0}, ${Number(i.pending_amount || 0)}, {custPendCnt:${Number(i.customer_pending_collector_cnt || 0)},custPendAmt:${Number(i.customer_pending_collector_amount || 0)}})">${Number(i.customer_pending_collector_cnt || 0) > 0 || Number(i.pending_amount || 0) > 0 ? '⏳ Antrean' : 'Bayar'}</button>`
                        : `<button class="btn btn-ghost btn-sm" style="color:var(--amber);" onclick="App.closeDrawer();App.navigate('customer_settlements')">⏳ Validasi</button>`}`
                    : `<a class="btn btn-ghost btn-sm" href="print.php?type=invoice&invoice_id=${i.id}" target="_blank">A4</a>`
                  }
                </td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div>

      <div style="font-weight:700;margin-bottom:8px;">Tiket Gangguan (${tickets.length})</div>
      ${tickets.length ? tickets.map(t => `
        <div style="padding:10px 12px;border:1px solid var(--border);border-radius:10px;margin-bottom:8px;font-size:12.5px;">
          <div style="display:flex;justify-content:space-between;"><b>${esc(t.ticket_no)} — ${esc(t.subject)}</b> ${statusBadge(t.status)}</div>
          <div class="text-muted" style="margin-top:3px;">Teknisi: ${esc(t.assigned_to)} • ${esc(t.created_at)}</div>
        </div>
      `).join('') : '<div class="text-muted" style="font-size:12.5px;">Belum pernah ada laporan gangguan.</div>'}
    `);
  } catch (err) {
    toast(err.message, 'error');
  }
}

async function openCustomerModal(existing = null, opts = {}) {
  const prefetches = [
    App.prefetchReferenceData(),
    api('packages').catch(() => null),
    api('cycle_overview').catch(() => null),
  ];
  const [, pkgRes, cycRes] = await Promise.all(prefetches);
  if (pkgRes && Array.isArray(pkgRes.data)) state.cache.packages = pkgRes.data;

  const c = existing || {};
  const gr = (cycRes && cycRes.data && cycRes.data.rules) ? cycRes.data.rules : {};
  const initFree = Number(c.is_free) === 1 || Boolean(opts && opts.forceFree);
  const allPkgs = (state.cache.packages || []).filter(p => Number(p.is_active ?? 1) === 1 || Number(p.id) === Number(c.package_id));
  const allRouters = state.cache.routers || [];
  const allOdps = state.cache.odps || [];
  const allPops = state.cache.pops || [];
  const initMode = ['pppoe', 'hotspot', 'dedicated'].includes(c.service_type) ? c.service_type : 'pppoe';
  const initPopId = Number(c.pop_id || state.selectedPopId || (allPops[0] && allPops[0].id) || 1);

  const fmtPkgPeriod = (p) => {
    let u = String(p.validity_unit || 'days').toLowerCase();
    let val = Number(p.validity_value || 0);
    const days = Math.max(1, Number(p.validity_days || 30));
    if (val <= 0 || (u === 'days' && val <= 1 && days > 1)) {
      if (days >= 360 && (days % 365) <= 5) {
        u = 'years';
        val = Math.max(1, Math.round(days / 365));
      } else if (days >= 28 && (days % 30) <= 2) {
        u = 'months';
        val = Math.max(1, Math.round(days / 30));
      } else {
        u = 'days';
        val = days;
      }
    }
    const ul = { months: 'bln', days: 'hr', hours: 'jam', weeks: 'mgg', years: 'thn' }[u] || 'hr';
    return val === 1 && u === 'months' ? '1 bln' : `${val} ${ul}`;
  };

  const gCycleLbl = gr.cycle_default_type === 'anniversary' ? 'Sesuai Tanggal Aktivasi' : `Tanggal Serentak (Terbit Tgl ${gr.cycle_issue_day || 1})`;
  const gPayLbl = gr.cycle_default_payment_mode === 'postpaid' ? 'Pasca Bayar' : 'Prabayar';
  const gPayMethLbl = formatPayMethodLabel(gr.cycle_default_payment_method || 'gateway_qris');
  const gProrataLbl = gr.cycle_default_type === 'anniversary'
    ? 'Tanpa Prorata (Anniversary)'
    : (gr.cycle_prorata_enabled ? `Prorata (${formatProrataModeLabel(gr.cycle_prorata_mode || 'daily_exact')})` : 'Tanpa Prorata');
  const gDueLbl = gr.cycle_due_mode === 'relative_days'
    ? `H+${gr.cycle_due_days_after || 7} Hari • ${gr.cycle_isolir_time || '23:59'} WIB`
    : `Tgl ${gr.cycle_due_day || 12} Tiap Bulan • ${gr.cycle_isolir_time || '23:59'} WIB`;

  const initCustom = (c.billing_cycle_type && c.billing_cycle_type !== 'inherit')
    || (c.payment_mode && c.payment_mode !== 'inherit')
    || (c.due_mode && c.due_mode !== 'inherit')
    || (c.prorata_mode && c.prorata_mode !== 'inherit')
    || (c.default_payment_method && c.default_payment_method !== 'inherit')
    || !!c.invoice_issue_day;
  const initScope = initCustom ? 'custom' : 'inherit';
  const initCycleType = (c.billing_cycle_type && c.billing_cycle_type !== 'inherit')
    ? c.billing_cycle_type
    : (gr.cycle_default_type === 'anniversary' ? 'anniversary' : 'fixed_date');
  const initPayMode = (c.payment_mode && c.payment_mode !== 'inherit')
    ? c.payment_mode
    : (gr.cycle_default_payment_mode === 'postpaid' ? 'postpaid' : 'prepaid');
  const initProrataOn = initCycleType === 'anniversary'
    ? false
    : (c.prorata_mode && c.prorata_mode !== 'inherit' ? c.prorata_mode !== 'full_no_prorata' : !!gr.cycle_prorata_enabled);
  const validCustProKeys = Object.keys(PRORATA_MODE_LABELS).filter(k => k !== 'full_no_prorata');
  const initProrataMode = validCustProKeys.includes(c.prorata_mode)
    ? c.prorata_mode
    : (validCustProKeys.includes(gr.cycle_prorata_mode) ? gr.cycle_prorata_mode : 'daily_exact');
  const initDueMode = (c.due_mode && c.due_mode !== 'inherit')
    ? c.due_mode
    : (gr.cycle_due_mode === 'relative_days' ? 'relative_days' : 'fixed_day');
  const initIssueDay = Math.max(1, Math.min(28, Number(c.invoice_issue_day || gr.cycle_issue_day || 1)));
  const initDueDay = Number(c.billing_day || gr.cycle_due_day || 12);
  const initDueDaysAfter = Number(c.due_days_after || gr.cycle_due_days_after || 7);
  const initIsolirTime = c.isolir_time || gr.cycle_isolir_time || '23:59';
  const todayWib = new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Asia/Jakarta', year: 'numeric', month: '2-digit', day: '2-digit',
  }).format(new Date());
  const initActivationDate = String(c.join_date || '').slice(0, 10);
  const initSnOn = (c.ont_serial_enabled ?? 1) != 0;
  const initMacOn = (c.mac_address_enabled ?? 1) != 0;
  const initBonusOn = Number(c.bonus_hotspot_enabled || 0) === 1;

  openModal(c.id ? `✏️ Edit Pelanggan — ${c.full_name}` : '⚡ Registrasi & Provisioning Pelanggan Baru', `
    <form id="customerForm">
      <input type="hidden" name="id" value="${c.id || ''}">
      <input type="hidden" id="custServiceTypeInput" name="service_type" value="${initMode}">
      <input type="hidden" id="custModelScope" name="invoice_model_scope" value="${initScope}">
      <input type="hidden" id="custCycleTypeHid" name="billing_cycle_type" value="${esc(initScope === 'inherit' ? 'inherit' : initCycleType)}">
      <input type="hidden" id="custPayModeHid" name="payment_mode" value="${esc(initScope === 'inherit' ? 'inherit' : initPayMode)}">
      <input type="hidden" id="custProrataModeHid" name="prorata_mode" value="${esc(initScope === 'inherit' ? 'inherit' : (initProrataOn ? initProrataMode : 'full_no_prorata'))}">
      <input type="hidden" id="custDueModeHid" name="due_mode" value="${esc(initScope === 'inherit' ? 'inherit' : initDueMode)}">
      <input type="hidden" id="custOdpPortHid" name="odp_port" value="${c.odp_port || ''}">
      <input type="hidden" name="odp_port_strict" value="1">

      <div class="mode-selector-grid" id="custModeGrid">
        <button type="button" class="mode-card-btn ${initMode === 'pppoe' ? 'active' : ''}" data-mode="pppoe">
          <b style="font-size:13px;">🔌 FTTH PPPoE</b>
          <span class="text-muted" style="font-size:11px;">Rumah / Kantor via ODP &amp; ONT</span>
        </button>
        <button type="button" class="mode-card-btn ${initMode === 'dedicated' ? 'active' : ''}" data-mode="dedicated">
          <b style="font-size:13px;">🏢 Dedicated / Static</b>
          <span class="text-muted" style="font-size:11px;">Korporat SLA &amp; IP Static</span>
        </button>
        <button type="button" class="mode-card-btn ${initMode === 'hotspot' ? 'active' : ''}" data-mode="hotspot">
          <b style="font-size:13px;">📶 Member / Hotspot</b>
          <span class="text-muted" style="font-size:11px;">Member WiFi pakai kabel (ODP &amp; ONT/AP)</span>
        </button>
      </div>

      <div id="custModeBanner" class="form-info-banner"></div>

      <div class="form-section-box">
        <div class="form-section-head">
          <span class="form-section-title"><span>👤</span> Identitas Pelanggan</span>
          <span class="form-section-sub">Data kontak &amp; verifikasi</span>
        </div>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label">Nama Pelanggan *</label>
            <input id="custFullName" class="input" name="full_name" required value="${esc(c.full_name || '')}" placeholder="Nama lengkap / PT / CV" autocomplete="off">
          </div>
          <div class="form-group">
            <label class="form-label">Nomor WhatsApp *</label>
            <input class="input mono" name="phone" required value="${esc(c.phone || '')}" placeholder="0812... / 62812..." autocomplete="off">
          </div>
          <div class="form-group">
            <label class="form-label">Email <span class="text-muted" style="font-weight:500;">Opsional</span></label>
            <input class="input" type="email" name="email" value="${esc(c.email || '')}" placeholder="opsional@email.com">
          </div>
          <div class="form-group">
            <label class="form-label">NIK / KTP <span class="text-muted" style="font-weight:500;">Opsional</span></label>
            <input class="input mono" name="identity_no" maxlength="32" value="${esc(c.identity_no || '')}" placeholder="16 digit NIK">
          </div>
          ${c.id ? `
          <div class="form-group">
            <label class="form-label" for="custActivationDate">Tanggal Aktivasi</label>
            <input class="input mono" type="date" id="custActivationDate" name="join_date" value="${esc(initActivationDate)}" max="${todayWib}" ${initActivationDate ? 'required' : ''}>
          </div>` : ''}
        </div>
      </div>

      <div class="form-section-box">
        <div class="form-section-head">
          <span class="form-section-title"><span>📍</span> Lokasi &amp; Alamat Pemasangan</span>
          <span class="form-section-sub">Cabang POP &amp; titik instalasi</span>
        </div>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label">POP / Cabang *</label>
            <select id="custPopSelect" class="input" name="pop_id">
              ${allPops.map(p => `<option value="${p.id}" ${initPopId === Number(p.id) ? 'selected' : ''}>${esc(p.code)} — ${esc(p.city)}</option>`).join('')}
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Area / Cluster</label>
            <input id="custAreaInput" class="input" name="area" list="custMasterAreaList" value="${esc(c.area || '')}" placeholder="Contoh: Kemang / Dago / BSD">
            <datalist id="custMasterAreaList">
              ${(state.cache.areas || []).map(a => `<option value="${esc(a.name)}">`).join('')}
            </datalist>
          </div>
          <div class="form-group full">
            <label class="form-label">Alamat Pemasangan Lengkap *</label>
            <textarea class="input" name="address" rows="2" required placeholder="Jl. Nama Jalan, No. Rumah, RT/RW, Patokan...">${esc(c.address || '')}</textarea>
          </div>
          <div class="form-group">
            <label class="form-label">Latitude GPS <span class="text-muted" style="font-weight:500;">Opsional (Radar Tikor)</span></label>
            <input class="input mono" name="latitude" type="number" step="any" min="-90" max="90" value="${c.latitude !== null && c.latitude !== undefined && c.latitude !== '' ? esc(c.latitude) : ''}" placeholder="-6.2615000">
          </div>
          <div class="form-group">
            <label class="form-label">Longitude GPS <span class="text-muted" style="font-weight:500;">Opsional (Radar Tikor)</span></label>
            <input class="input mono" name="longitude" type="number" step="any" min="-180" max="180" value="${c.longitude !== null && c.longitude !== undefined && c.longitude !== '' ? esc(c.longitude) : ''}" placeholder="106.8195000">
          </div>
        </div>
      </div>

      <div class="form-section-box">
        <div class="form-section-head">
          <span class="form-section-title"><span>📦</span> Paket Layanan &amp; Biaya PSB</span>
          <span id="custPkgSummary" class="badge badge-info" style="font-size:10.5px;">-</span>
        </div>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label">
              <span id="lblCustPkg">Paket Internet *</span>
              <span id="custPkgModeHint" class="badge badge-info" style="font-size:9.5px;padding:1.5px 6px;">PPPoE</span>
            </label>
            <select id="custPkgSelect" class="input" name="package_id"></select>
          </div>
          <div class="form-group">
            <label class="form-label">Diskon Bulanan (Rp)</label>
            <input id="custDiscount" class="input mono" type="number" min="0" step="1000" name="monthly_discount" value="${c.monthly_discount || 0}" placeholder="0">
          </div>
          <div id="custPsbModeWrap" class="form-group">
            <label class="form-label">Mode Biaya Pasang (PSB)</label>
            <select id="custPsbMode" class="input" name="installation_fee_mode">
              <option value="normal" ${(c.installation_fee_mode || 'normal') === 'normal' ? 'selected' : ''}>Normal (Ikut Tarif Paket)</option>
              <option value="free_promo" ${c.installation_fee_mode === 'free_promo' ? 'selected' : ''}>Promo Gratis Biaya Pasang (Rp 0)</option>
              <option value="custom" ${c.installation_fee_mode === 'custom' ? 'selected' : ''}>Nominal Custom</option>
            </select>
          </div>
          <div id="custPsbFeeWrap" class="form-group">
            <label class="form-label">
              <span>Nominal PSB (Rp)</span>
              <span id="custPsbBadge" class="badge badge-muted" style="font-size:10px;padding:1.5px 7px;">Otomatis</span>
            </label>
            <input id="custPsbFee" class="input mono" type="number" min="0" name="installation_fee" value="${c.id ? (c.installation_fee || 0) : 250000}" readonly>
          </div>
        </div>
      </div>

      <div class="form-section-box">
        <div class="form-section-head">
          <span class="form-section-title"><span>🔧</span> Jaringan, ODP, ONT &amp; Kredensial RADIUS</span>
          <span class="form-section-sub">Port ODP, perangkat &amp; akun akses</span>
        </div>
        <div class="form-grid">
          <div id="custOdpWrap" class="form-group">
            <label class="form-label" style="display:flex;justify-content:space-between;align-items:center;gap:6px;">
              <span>Node ODP FTTH</span>
              <button type="button" id="custRadarToggleBtn" class="btn btn-ghost btn-sm odp-radar-toggle-btn">🎯 Radar ODP Terdekat ▾</button>
            </label>
            <select id="custOdpSelect" class="input" name="odp_id"></select>
          </div>
          <div id="custPortRxWrap" class="form-group">
            <label class="form-label" style="display:flex;justify-content:space-between;align-items:center;">
              <span>Redaman Optik RX (dBm)</span>
              <span id="custRxBadge">${opticalBadge(c.rx_power_dbm)}</span>
            </label>
            <input id="custRxInput" class="input mono" type="number" step="any" name="rx_power_dbm" placeholder="OPM dBm (mis: -19.2)" value="${c.rx_power_dbm !== null && c.rx_power_dbm !== undefined && Number(c.rx_power_dbm) !== 0 ? c.rx_power_dbm : ''}">
          </div>
          <div class="form-group full" id="custOdpRadarWrap"></div>
          <div class="form-group full" id="custOdpMatrixWrap"></div>

          <div id="custOntWrap" class="form-group">
            <div class="form-label" style="display:flex;justify-content:space-between;align-items:center;">
              <span>Nama / Tipe ONT / AP</span>
              <span id="custOntVendorBadge" class="badge badge-muted" style="font-size:9.5px;padding:1px 6px;">Ketik / Pilih</span>
            </div>
            <input id="custOntName" class="input" name="ont_name" list="custOntModelList" maxlength="120" value="${esc(c.ont_name || '')}" placeholder="Contoh: ZTE F609 v3 / Huawei HG8245H5" autocomplete="off">
            <datalist id="custOntModelList">
              ${(() => {
                const mList = (state.cache.ontModels && state.cache.ontModels.length)
                  ? state.cache.ontModels.map(m => m.model_name)
                  : ['ZTE F609 v3', 'ZTE F670L Dual-Band', 'ZTE F663N v3a', 'Huawei EchoLife HG8245H5', 'Huawei OptiXstar EG8145V5', 'FiberHome HG6145D2', 'TP-Link XX230v', 'MikroTik hAP ac2 / AP'];
                return mList.map(m => `<option value="${esc(m)}">`).join('');
              })()}
            </datalist>
            <div style="display:flex;gap:4px;flex-wrap:wrap;margin-top:5px;">
              ${(() => {
                const chips = (state.cache.ontModels && state.cache.ontModels.length)
                  ? state.cache.ontModels.slice(0, 6).map(m => m.model_name)
                  : ['ZTE F609 v3', 'ZTE F670L', 'Huawei HG8245H5', 'FiberHome HG6145D2', 'TP-Link XX230v', 'MikroTik AP'];
                return chips.map(m => `<button type="button" class="btn btn-ghost btn-sm cust-ont-chip" data-ont="${esc(m)}" style="padding:1.5px 7px;font-size:10px;border-radius:99px;">${esc(m)}</button>`).join('');
              })()}
            </div>
          </div>

          <div class="form-group">
            <div class="form-label" style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
              <span>Serial Number ONT / ONU / AP</span>
              <span style="display:inline-flex;align-items:center;gap:6px;">
                <span id="custOntSnBadge" class="badge ${initSnOn ? 'badge-success' : 'badge-muted'}" style="font-size:9.5px;padding:1.5px 6px;">${initSnOn ? 'ON' : 'OFF'}</span>
                <label class="inv-switch inv-switch-sm" title="Aktif/Nonaktifkan Serial Number ONT">
                  <input type="checkbox" id="custOntSnToggle" name="ont_serial_enabled" value="1" ${initSnOn ? 'checked' : ''}>
                  <span class="inv-switch-slider"></span>
                </label>
              </span>
            </div>
            <input id="custOntSerialInput" class="input mono" name="ont_serial" value="${esc(initSnOn ? (c.ont_serial || '') : '')}" placeholder="${initSnOn ? 'Otomatis jika kosong (ZTEGC...)' : 'Dinonaktifkan (Tanpa SN)'}" ${initSnOn ? '' : 'disabled'} style="${initSnOn ? '' : 'opacity:0.52;'}">
            <div id="custOntSnHint" class="text-muted" style="font-size:10.5px;margin-top:4px;">${initSnOn ? 'Kosongkan untuk generate SN otomatis' : 'Mode OFF: Tanpa Serial Number ONT'}</div>
          </div>

          <div class="form-group">
            <div class="form-label" style="display:flex;justify-content:space-between;align-items:center;">
              <span id="lblCustUser">Username PPPoE</span>
              <button type="button" class="btn btn-ghost btn-sm" style="padding:1px 7px;font-size:10px;color:var(--accent);" id="btnGenCred">✨ Auto Generate</button>
            </div>
            <input id="custUsername" class="input mono" name="pppoe_username" value="${esc(c.pppoe_username || '')}" placeholder="Otomatis jika kosong" autocomplete="off">
          </div>
          <div class="form-group">
            <div class="form-label" style="display:flex;justify-content:space-between;align-items:center;">
              <span id="lblCustPass">Password PPPoE</span>
              <button type="button" class="btn btn-ghost btn-sm" style="padding:1px 7px;font-size:10px;color:var(--gold);" id="btnCustGenPass">🎲 Acak</button>
            </div>
            <input id="custPassword" class="input mono" name="pppoe_password" value="${esc(c.pppoe_password || '')}" placeholder="Otomatis jika kosong" autocomplete="off">
          </div>

          <div id="custRouterWrap" class="form-group">
            <label class="form-label">Router / NAS Provisioning</label>
            <select id="custRouterSelect" class="input" name="router_id"></select>
          </div>
          <div id="custStaticIpWrap" class="form-group">
            <label class="form-label" id="lblCustStaticIp">IP Static (Opsional — Framed-IP-Address)</label>
            <input id="custStaticIp" class="input mono" name="static_ip" value="${esc(c.static_ip || '')}" placeholder="Kosong = Dynamic Pool (103.x.x.x)">
          </div>
          <div id="custMacWrap" class="form-group">
            <div class="form-label" style="display:flex;justify-content:space-between;align-items:center;gap:6px;">
              <span id="lblCustMac">MAC Address (Opsional)</span>
              <span style="display:inline-flex;align-items:center;gap:5px;">
                <span id="custMacBadge" class="badge ${initMacOn ? 'badge-success' : 'badge-muted'}" style="font-size:9.5px;padding:1.5px 6px;">${initMacOn ? 'ON' : 'OFF'}</span>
                <label class="inv-switch inv-switch-sm" title="Aktif/Nonaktifkan MAC Address">
                  <input type="checkbox" id="custMacToggle" name="mac_address_enabled" value="1" ${initMacOn ? 'checked' : ''}>
                  <span class="inv-switch-slider"></span>
                </label>
              </span>
            </div>
            <input id="custMac" class="input mono" name="mac_address" value="${esc(initMacOn ? (c.mac_address || '') : '')}" placeholder="${initMacOn ? 'AA:BB:CC:11:22:33' : 'Dinonaktifkan (Bebas MAC)'}" ${initMacOn ? '' : 'disabled'} style="${initMacOn ? '' : 'opacity:0.52;'}">
          </div>

          <div class="form-group full" style="margin-bottom:0;">
            <div style="padding:11px 13px;border-radius:11px;border:1px solid var(--border-strong);background:var(--bg-elevated);">
              <label style="display:flex;align-items:center;justify-content:space-between;gap:8px;cursor:pointer;">
                <span style="display:flex;align-items:center;gap:8px;">
                  <input type="checkbox" id="chkCustBonusHs" name="bonus_hotspot_enabled" value="1" ${initBonusOn ? 'checked' : ''} style="width:16px;height:16px;accent-color:var(--emerald);">
                  <span>
                    <strong style="font-size:12.5px;">🎁 Gratis 1 User Hotspot (User &amp; Pass)</strong>
                    <span class="text-muted" style="display:block;font-size:11px;">Opsional &bull; Isolir otomatis mengikuti status paket utama pelanggan</span>
                  </span>
                </span>
                <span id="custBonusHsBadge" class="badge ${initBonusOn ? 'badge-success' : 'badge-muted'}" style="font-size:10px;">${initBonusOn ? 'Aktif (Sync)' : 'Tidak Dipakai'}</span>
              </label>
              <div id="custBonusHsWrap" style="display:${initBonusOn ? 'grid' : 'none'};grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;margin-top:10px;padding-top:10px;border-top:1px dashed var(--border);">
                <div>
                  <div class="form-label" style="display:flex;justify-content:space-between;align-items:center;">
                    <span>Username Hotspot</span>
                    <button type="button" class="btn btn-ghost btn-sm" id="btnCustBonusGen" style="padding:1px 6px;font-size:10px;color:var(--accent);">✨ Auto</button>
                  </div>
                  <input id="custBonusHsUser" class="input mono" name="bonus_hotspot_username" value="${esc(c.bonus_hotspot_username || '')}" placeholder="hs_user..." autocomplete="off">
                </div>
                <div>
                  <div class="form-label" style="display:flex;justify-content:space-between;align-items:center;">
                    <span>Password Hotspot</span>
                    <button type="button" class="btn btn-ghost btn-sm" id="btnCustBonusPassGen" style="padding:1px 6px;font-size:10px;color:var(--gold);">🎲 Acak</button>
                  </div>
                  <input id="custBonusHsPass" class="input mono" name="bonus_hotspot_password" value="${esc(c.bonus_hotspot_password || '')}" placeholder="HS#xxxx" autocomplete="off">
                </div>
                <div>
                  <label class="form-label">Profil Hotspot Bonus</label>
                  <select id="custBonusHsPkg" class="input" name="bonus_hotspot_package_id">
                    <option value="" ${!Number(c.bonus_hotspot_package_id || 0) ? 'selected' : ''}>✨ Default Otomatis (PROF-HS-BONUS • 1 User)</option>
                    ${(() => {
                      const hsList = allPkgs.filter(p => Number(p.is_active ?? 1) === 1 && (String(p.access_type || '') === 'hotspot' || Number(p.is_free_customer_profile || 0) === 1 || (p.category === 'hotspot' && String(p.access_type || '') !== 'voucher')));
                      const finalHs = hsList.length ? hsList : allPkgs.filter(p => p.category === 'hotspot' && Number(p.is_active ?? 1) === 1);
                      finalHs.sort((a, b) => Number(b.is_free_customer_profile || 0) - Number(a.is_free_customer_profile || 0));
                      return finalHs.map(hp => `<option value="${hp.id}" ${Number(hp.id) === Number(c.bonus_hotspot_package_id || 0) ? 'selected' : ''}>${esc(hp.name)}${Number(hp.is_free_customer_profile) === 1 ? ' ★ Bonus' : ''}</option>`).join('');
                    })()}
                  </select>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="form-section-box">
        <div class="form-section-head">
          <span class="form-section-title"><span>🧾</span> Model Invoice Pelanggan &amp; Catatan</span>
          <span class="form-section-sub">Siklus, metode bayar, prorata &amp; jatuh tempo</span>
        </div>

        <label style="display:flex;align-items:center;gap:8px;padding:9px 12px;border-radius:10px;background:rgba(16,185,129,0.09);border:1px solid rgba(16,185,129,0.32);cursor:pointer;margin-bottom:10px;">
          <input type="checkbox" id="custIsFreeChk" name="is_free" value="1" ${initFree ? 'checked' : ''}>
          <span style="font-size:12.5px;font-weight:700;color:var(--emerald);">🎁 Pelanggan Gratis / Complimentary (Tanpa Invoice Bulanan &amp; Bebas Auto-Isolir)</span>
        </label>
        <div id="custFreeFieldsWrap" style="display:${initFree ? 'block' : 'none'};padding:10px 12px;border-radius:10px;background:rgba(16,185,129,0.05);border:1px dashed rgba(16,185,129,0.35);margin-bottom:10px;">
          <div class="form-grid" style="gap:10px;">
            <div class="form-group" style="margin:0;">
              <label class="form-label">Kategori Gratis</label>
              <select class="input" name="free_category" id="custFreeCat">
                ${['Barter Lahan / ODP', 'Karyawan / Internal', 'CSR / Rumah Ibadah', 'VIP / Owner', 'Promo / Trial'].map(cat => `<option value="${esc(cat)}" ${(c.free_category || 'Barter Lahan / ODP') === cat ? 'selected' : ''}>${esc(cat)}</option>`).join('')}
              </select>
            </div>
            <div class="form-group" style="margin:0;">
              <label class="form-label">Berlaku Sampai (Kosong = Permanen)</label>
              <input class="input mono" type="date" name="free_until" value="${esc(c.free_until || '')}">
            </div>
            <div class="form-group full" style="margin:0;">
              <label class="form-label">Keterangan / Alasan Gratis</label>
              <input class="input" name="free_reason" value="${esc(c.free_reason || '')}" placeholder="Contoh: Kompensasi listrik &amp; tempat tiang ODP-BDG-01">
            </div>
          </div>
        </div>

        <div id="custBillingConfigWrap" style="display:${initFree ? 'none' : 'block'};">
          <div class="inv-radio-grid-2" id="custModelScopeCards" style="margin-bottom:10px;">
            <button type="button" class="inv-radio-card ${initScope === 'inherit' ? 'active' : ''}" data-val="inherit">
              <div>
                <div style="display:flex;align-items:center;gap:6px;margin-bottom:3px;">
                  <b style="font-size:12.5px;">🌐 Ikut Default Sistem</b>
                  <span class="badge badge-success" style="font-size:9.5px;padding:2px 6px;">Otomatis</span>
                </div>
                <div class="text-secondary" style="font-size:11px;line-height:1.45;">${esc(gCycleLbl)} • <b>${esc(gPayLbl)}</b><br>${esc(gProrataLbl)} • ${esc(gDueLbl)}<br><span style="color:var(--accent);font-weight:600;">💳 ${esc(gPayMethLbl)}</span></div>
              </div>
              <span class="inv-radio-dot">✓</span>
            </button>
            <button type="button" class="inv-radio-card ${initScope === 'custom' ? 'active' : ''}" data-val="custom">
              <div>
                <div style="font-weight:700;font-size:12.5px;margin-bottom:3px;">🎛 Sesuaikan Khusus Pelanggan Ini</div>
                <div class="text-secondary" style="font-size:11px;line-height:1.4;">Pilih sendiri siklus Anniversary/Kalender, Prabayar/Pasca Bayar, rumus Prorata, &amp; jatuh tempo pelanggan.</div>
              </div>
              <span class="inv-radio-dot">✓</span>
            </button>
          </div>

          <div id="custCustomModelWrap" style="display:${initScope === 'custom' ? 'block' : 'none'};padding:12px 14px;border-radius:12px;background:var(--bg-surface);border:1px solid var(--border-strong);margin-bottom:10px;">
            <div style="font-weight:700;font-size:12px;margin-bottom:6px;">A. Mode Penentuan Tanggal Tagihan:</div>
            <div class="inv-radio-grid-2" id="custCycleCards" style="margin-bottom:10px;">
              <button type="button" class="inv-radio-card ${initCycleType === 'anniversary' ? 'active' : ''}" data-val="anniversary" style="padding:9px 11px;">
                <div><b style="font-size:12px;">Sesuai Tanggal Aktivasi</b><div class="text-muted" style="font-size:10.5px;">Anniversary tiap bulan (tanpa prorata)</div></div>
                <span class="inv-radio-dot">✓</span>
              </button>
              <button type="button" class="inv-radio-card ${initCycleType === 'fixed_date' ? 'active' : ''}" data-val="fixed_date" style="padding:9px 11px;">
                <div><b style="font-size:12px;">Tanggal Serentak (Kalender)</b><div class="text-muted" style="font-size:10.5px;">Terbit serentak tgl kalender + opsi prorata</div></div>
                <span class="inv-radio-dot">✓</span>
              </button>
            </div>

            <div style="font-weight:700;font-size:12px;margin-bottom:6px;">B. Metode Pembayaran Tagihan:</div>
            <div class="inv-radio-grid-2" id="custPayModeCards" style="margin-bottom:10px;">
              <button type="button" class="inv-radio-card ${initPayMode === 'prepaid' ? 'active' : ''}" data-val="prepaid" style="padding:9px 11px;">
                <div><b style="font-size:12px;">Prabayar</b><div class="text-muted" style="font-size:10.5px;">Bayar dulu baru pakai (Prepaid)</div></div>
                <span class="inv-radio-dot">✓</span>
              </button>
              <button type="button" class="inv-radio-card ${initPayMode === 'postpaid' ? 'active' : ''}" data-val="postpaid" style="padding:9px 11px;">
                <div><b style="font-size:12px;">Pasca Bayar</b><div class="text-muted" style="font-size:10.5px;">Pakai dulu baru bayar (Postpaid)</div></div>
                <span class="inv-radio-dot">✓</span>
              </button>
            </div>

            <div class="inv-prorata-box" id="custProrataBox" style="margin-bottom:10px;padding:10px 12px;${initCycleType === 'anniversary' ? 'opacity:0.55;' : ''}">
              <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;">
                <div>
                  <div style="font-weight:700;font-size:12px;color:var(--accent);">C. Prorata Tagihan Pertama</div>
                  <div id="custProrataHint" class="text-muted" style="font-size:11px;">${initCycleType === 'anniversary' ? 'Otomatis nonaktif untuk siklus Anniversary (tarif penuh).' : 'Berlaku 1x di bulan pertama (bulan berikutnya tarif normal).'}</div>
                </div>
                <label class="inv-switch">
                  <input type="checkbox" id="custProrataToggle" ${initProrataOn && initCycleType !== 'anniversary' ? 'checked' : ''} ${initCycleType === 'anniversary' ? 'disabled' : ''}>
                  <span class="inv-switch-slider"></span>
                </label>
              </div>
              <div id="custProrataCardsWrap" style="display:${initProrataOn && initCycleType !== 'anniversary' ? 'block' : 'none'};margin-top:8px;">
                <div class="inv-radio-list" id="custProrataCards" style="gap:6px;">
                  <button type="button" class="inv-radio-card ${initProrataMode === 'daily_exact' ? 'active' : ''}" data-val="daily_exact" style="padding:8px 11px;">
                    <div><b style="font-size:12px;">Sangat Akurat (Bulan Berjalan)</b> <span class="badge badge-success" style="font-size:9.5px;padding:1px 6px;">Disarankan</span><div class="text-muted" style="font-size:10.5px;">Harga ÷ Total Hari Bulan Ini × Hari Pemakaian</div></div>
                    <span class="inv-radio-dot">✓</span>
                  </button>
                  <button type="button" class="inv-radio-card ${initProrataMode === 'daily_30' ? 'active' : ''}" data-val="daily_30" style="padding:8px 11px;">
                    <div><b style="font-size:12px;">Konstan 30 Hari</b><div class="text-muted" style="font-size:10.5px;">Harga ÷ 30 × Hari Pemakaian</div></div>
                    <span class="inv-radio-dot">✓</span>
                  </button>
                  <button type="button" class="inv-radio-card ${initProrataMode === 'half_month' ? 'active' : ''}" data-val="half_month" style="padding:8px 11px;">
                    <div><b style="font-size:12px;">Paruh Bulan (Cut-Off Tengah)</b><div class="text-muted" style="font-size:10.5px;">Tgl 1–15: Penuh • Tgl 16–31: Diskon 50%</div></div>
                    <span class="inv-radio-dot">✓</span>
                  </button>
                  <button type="button" class="inv-radio-card ${initProrataMode === 'weekly_tier' ? 'active' : ''}" data-val="weekly_tier" style="padding:8px 11px;">
                    <div><b style="font-size:12px;">Mingguan / 4 Tier (100% / 75% / 50% / 25%)</b><div class="text-muted" style="font-size:10.5px;">Otomatis sesuai minggu tanggal aktivasi</div></div>
                    <span class="inv-radio-dot">✓</span>
                  </button>
                  <button type="button" class="inv-radio-card ${initProrataMode === 'round_up_5000' ? 'active' : ''}" data-val="round_up_5000" style="padding:8px 11px;">
                    <div><b style="font-size:12px;">Harian Presisi + Pembulatan Rp 5.000</b><div class="text-muted" style="font-size:10.5px;">Hasil prorata dibulatkan ke atas kelipatan Rp 5.000</div></div>
                    <span class="inv-radio-dot">✓</span>
                  </button>
                </div>
              </div>
            </div>

            <div style="font-weight:700;font-size:12px;margin-bottom:6px;">D. Mode Jatuh Tempo &amp; Jam Isolir WIB:</div>
            <div class="inv-radio-grid-2" id="custDueModeCards" style="margin-bottom:8px;">
              <button type="button" class="inv-radio-card danger ${initDueMode === 'relative_days' ? 'active' : ''}" data-val="relative_days" style="padding:9px 11px;">
                <div><b style="font-size:12px;">H+Hari dari Terbit / Aktivasi</b><div class="text-muted" style="font-size:10.5px;">Dihitung X hari setelah terbit/aktivasi</div></div>
                <span class="inv-radio-dot">✓</span>
              </button>
              <button type="button" class="inv-radio-card danger ${initDueMode === 'fixed_day' ? 'active' : ''}" data-val="fixed_day" style="padding:9px 11px;">
                <div><b style="font-size:12px;">Tanggal Tetap Setiap Bulan</b><div class="text-muted" style="font-size:10.5px;">Jatuh tempo di 1 tanggal tetap (1–31)</div></div>
                <span class="inv-radio-dot">✓</span>
              </button>
            </div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
              <div id="custIssueDayWrap" class="inv-addon-group" style="display:${initCycleType === 'anniversary' ? 'none' : 'inline-flex'};" title="Tanggal terbit invoice bulanan rutin (1–28)">
                <span class="inv-addon-unit" style="border-left:none;border-right:1px solid var(--border);">Terbit Tgl</span>
                <input id="custIssueDayInput" name="invoice_issue_day" type="number" min="1" max="28" value="${initIssueDay}" style="width:58px;">
                <span class="inv-addon-unit">Tiap Bln</span>
              </div>
              <div id="custDueRelWrap" class="inv-addon-group" style="display:${initDueMode === 'relative_days' ? 'inline-flex' : 'none'};">
                <span class="inv-addon-unit" style="border-left:none;border-right:1px solid var(--border);">JT H+</span>
                <input id="custDueDaysAfterInput" name="due_days_after" type="number" min="1" max="60" value="${initDueDaysAfter}" style="width:58px;">
                <span class="inv-addon-unit">Hari</span>
              </div>
              <div id="custDueFixWrap" class="inv-addon-group" style="display:${initDueMode === 'fixed_day' ? 'inline-flex' : 'none'};">
                <span class="inv-addon-unit" style="border-left:none;border-right:1px solid var(--border);">JT Tgl</span>
                <input id="custDueDayInput" name="billing_day" type="number" min="1" max="31" value="${initDueDay}" style="width:60px;">
                <span class="inv-addon-unit">Tiap Bln</span>
              </div>
              <span class="text-muted" style="font-size:11px;font-weight:800;">PUKUL</span>
              <input id="custIsolirTimeInput" class="input mono" type="time" name="isolir_time" value="${esc(initIsolirTime)}" style="width:116px;">
              <span class="text-muted" style="font-size:11.5px;font-weight:700;">WIB</span>
            </div>
            <div id="custDueScheduleHint" class="text-muted" style="font-size:11px;margin-bottom:10px;line-height:1.45;"></div>

            <div class="form-group" style="margin:0;">
              <label class="form-label">Metode Pembayaran Default</label>
              <select class="input" name="default_payment_method">
                <option value="inherit" ${(c.default_payment_method || 'inherit') === 'inherit' ? 'selected' : ''}>Ikuti Default Global ISP</option>
                <option value="gateway_qris" ${c.default_payment_method === 'gateway_qris' ? 'selected' : ''}>QRIS Instan (Payment Gateway)</option>
                <option value="gateway_va_bca" ${c.default_payment_method === 'gateway_va_bca' ? 'selected' : ''}>BCA Virtual Account</option>
                <option value="gateway_va_mandiri" ${c.default_payment_method === 'gateway_va_mandiri' ? 'selected' : ''}>Mandiri Virtual Account</option>
                <option value="gateway_va_bri" ${c.default_payment_method === 'gateway_va_bri' ? 'selected' : ''}>BRI Virtual Account</option>
                <option value="gateway_va_bni" ${c.default_payment_method === 'gateway_va_bni' ? 'selected' : ''}>BNI Virtual Account</option>
                <option value="gateway_ewallet" ${c.default_payment_method === 'gateway_ewallet' ? 'selected' : ''}>E-Wallet (DANA/OVO/ShopeePay)</option>
                <option value="auto_deposit" ${c.default_payment_method === 'auto_deposit' ? 'selected' : ''}>Auto-Potong Saldo Deposit</option>
                <option value="manual_transfer" ${c.default_payment_method === 'manual_transfer' ? 'selected' : ''}>Transfer Bank Manual (+Kode Unik)</option>
                <option value="collector_cash" ${c.default_payment_method === 'collector_cash' ? 'selected' : ''}>Tunai / Tagih Kolektor Lapangan</option>
              </select>
            </div>
          </div>
        </div>

        <div class="form-group" style="margin:0;">
          <label class="form-label">Catatan Survey / Pemasangan</label>
          <input class="input" id="custNotesInput" name="notes" value="${esc(c.notes || '')}" placeholder="Contoh: Rumah cat putih pagar hitam, posisi ONT di ruang tengah">
        </div>
      </div>

      <div id="custProvisionPreview" style="padding:11px 14px;border-radius:12px;background:var(--bg-elevated);border:1px solid var(--border);margin:0 0 12px;font-size:12px;"></div>

      ${!c.id ? `
      <label class="form-switch-card" id="custAutoInvWrap" style="display:${initFree ? 'none' : 'flex'};">
        <span>
          <strong style="display:block;font-size:12.5px;">🧾 Terbitkan Invoice Awal (Bayar Setelah Aktivasi sesuai Aturan JT)</strong>
          <span class="text-muted" style="font-size:11px;">Pelanggan langsung aktif; tagihan Paket (Prorata) + Biaya PSB terbit ke menu Tagihan &amp; link bayar</span>
        </span>
        <input type="checkbox" id="custAutoInvChk" name="auto_create_psb_invoice" value="1" ${initFree ? '' : 'checked'} style="width:17px;height:17px;accent-color:var(--accent);cursor:pointer;">
      </label>` : ''}

      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button id="btnSaveCust" type="submit" class="btn btn-primary">💾 Simpan &amp; Provisioning</button>
      </div>
    </form>
  `, 760);

  const elModeInp = document.getElementById('custServiceTypeInput');
  const elPop = document.getElementById('custPopSelect');
  const elPkg = document.getElementById('custPkgSelect');
  const elRouter = document.getElementById('custRouterSelect');
  const elOdp = document.getElementById('custOdpSelect');
  const elOdpPortHid = document.getElementById('custOdpPortHid');
  const elOdpMatrixWrap = document.getElementById('custOdpMatrixWrap');
  const elRxInp = document.getElementById('custRxInput');
  const elRxBadge = document.getElementById('custRxBadge');
  const elPsbMode = document.getElementById('custPsbMode');
  const elPsbFee = document.getElementById('custPsbFee');
  const elPsbBadge = document.getElementById('custPsbBadge');
  const elUser = document.getElementById('custUsername');
  const elPass = document.getElementById('custPassword');
  const elStaticIp = document.getElementById('custStaticIp');
  const elMac = document.getElementById('custMac');
  const elDisc = document.getElementById('custDiscount');
  const scopeHid = document.getElementById('custModelScope');
  const cycleHid = document.getElementById('custCycleTypeHid');
  const payModeHid = document.getElementById('custPayModeHid');
  const prorataTog = document.getElementById('custProrataToggle');
  const prorataCardsWrap = document.getElementById('custProrataCardsWrap');
  const prorataModeHid = document.getElementById('custProrataModeHid');
  const prorataBox = document.getElementById('custProrataBox');
  const prorataHint = document.getElementById('custProrataHint');
  const dueModeHid = document.getElementById('custDueModeHid');
  const customWrap = document.getElementById('custCustomModelWrap');
  const custIssueWrap = document.getElementById('custIssueDayWrap');
  const custIssueEl = document.getElementById('custIssueDayInput');
  const dueRelWrap = document.getElementById('custDueRelWrap');
  const dueFixWrap = document.getElementById('custDueFixWrap');
  const custDueDayEl = document.getElementById('custDueDayInput');
  const custDueAfterEl = document.getElementById('custDueDaysAfterInput');
  const custIsolirEl = document.getElementById('custIsolirTimeInput');
  const custDueSchedHint = document.getElementById('custDueScheduleHint');

  let currentPkgId = Number(c.package_id || 0);
  let currentRouterId = Number(c.router_id || 0);
  let currentOdpId = c.id ? Number(c.odp_id || 0) : ((c.odp_id !== undefined && c.odp_id !== null) ? Number(c.odp_id || 0) : -1);
  const custFormEl = document.getElementById('customerForm');
  const custLatInp = custFormEl ? custFormEl.querySelector('input[name="latitude"]') : null;
  const custLngInp = custFormEl ? custFormEl.querySelector('input[name="longitude"]') : null;
  let custOdpRadar = null;

  async function refreshCustOdpMatrix(odpId, preferredPort = null) {
    if (!elOdpMatrixWrap) return;
    const oid = Number(odpId || 0);
    if (oid <= 0) {
      elOdpMatrixWrap.innerHTML = '<div class="text-muted" style="font-size:11.5px;padding:6px 10px;border-radius:8px;background:var(--bg-elevated);border:1px dashed var(--border);">Tanpa alokasi Node ODP — pelanggan dapat dihubungkan ke ODP nanti.</div>';
      if (elOdpPortHid) elOdpPortHid.value = '0';
      return;
    }
    elOdpMatrixWrap.innerHTML = '<div class="text-muted" style="font-size:11.5px;">Memuat matriks port ODP real-time...</div>';
    try {
      const res = await api('booking_odp_ports', { params: { odp_id: oid, customer_id: c.id || '' } });
      const d = res.data;
      const freeSet = new Set(d.ports.filter(pt => pt.status === 'free' || pt.status === 'self').map(pt => Number(pt.port)));
      const prefNum = Number(preferredPort || 0);
      const chosen = freeSet.has(prefNum) ? prefNum : (d.recommended_port || (d.ports.find(pt => pt.status === 'free' || pt.status === 'self') || {}).port || '');
      if (elOdpPortHid) elOdpPortHid.value = chosen ? String(chosen) : '';
      elOdpMatrixWrap.innerHTML = `
        <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);">
          <div style="display:flex;justify-content:space-between;align-items:center;font-size:11.5px;flex-wrap:wrap;gap:6px;">
            <span>Matriks Port <b>${esc(d.odp.code)}</b> (Terpakai: <b>${d.odp.used_ports || 0}</b> / ${d.total_ports} &bull; Tersedia: <b style="color:var(--emerald);">${d.free_count}</b>)</span>
            <span class="text-muted" style="font-size:10.5px;">Hijau=Kosong • Merah=Terpakai • Kuning=Reservasi</span>
          </div>
          <div class="odp-port-grid">
            ${d.ports.map(pt => {
              const canPick = pt.status === 'free' || pt.status === 'self';
              const isSel = Number(pt.port) === Number(chosen) && canPick;
              const cls = isSel ? 'free selected' : (pt.status === 'self' ? 'free' : pt.status);
              const title = pt.status === 'free' ? `Port ${pt.port} Tersedia` : (pt.status === 'self' ? `Port ${pt.port} (Pelanggan Ini)` : `Port ${pt.port} dipakai ${pt.owner_name} (${pt.owner_code})`);
              return `<button type="button" class="odp-port-btn ${cls}" data-port="${pt.port}" ${canPick ? '' : 'disabled'} title="${esc(title)}">#${pt.port}</button>`;
            }).join('')}
          </div>
          ${!chosen ? '<div style="margin-top:6px;font-size:11.5px;color:var(--rose);font-weight:600;">⚠ Semua port pada ODP ini sudah terpakai/direservasi. Pilih ODP lain.</div>' : ''}
        </div>
      `;
      elOdpMatrixWrap.querySelectorAll('.odp-port-btn:not([disabled])').forEach(btn => {
        btn.addEventListener('click', () => {
          elOdpMatrixWrap.querySelectorAll('.odp-port-btn').forEach(b => b.classList.remove('selected'));
          btn.classList.add('selected');
          if (elOdpPortHid) elOdpPortHid.value = btn.getAttribute('data-port') || '';
        });
      });
    } catch (err) {
      elOdpMatrixWrap.innerHTML = `<div style="color:var(--rose);font-size:11.5px;">${esc(err.message)}</div>`;
    }
  }

  function populatePopHardware(preserveSelection = false) {
    const popId = Number(elPop.value || 0);
    const selPop = allPops.find(p => Number(p.id) === popId);
    const areaInp = document.getElementById('custAreaInput');
    if (areaInp && selPop) {
      areaInp.placeholder = `Contoh: ${selPop.city || selPop.name} (otomatis jika kosong)`;
    }
    const popRouters = allRouters.filter(r => Number(r.pop_id || 0) === popId);
    const rList = popRouters.length ? popRouters : allRouters;
    const prevR = preserveSelection ? (Number(elRouter.value) || currentRouterId) : currentRouterId;
    const routerWrap = document.getElementById('custRouterWrap');

    elRouter.innerHTML = `<option value="">✨ Otomatis — EXRadius ${selPop ? esc(selPop.code) : 'POP'} (${rList[0] ? esc(rList[0].name) : 'Auto NAS'})</option>`
      + rList.map(r => `<option value="${r.id}" ${Number(r.id) === prevR && rList.length > 1 ? 'selected' : ''}>${esc(r.name)} (${esc(r.host || '')})</option>`).join('');
    if (routerWrap) {
      routerWrap.style.display = rList.length > 1 ? '' : 'none';
    }

    const popOdps = allOdps.filter(o => Number(o.pop_id || 0) === popId);
    const oList = popOdps.length ? popOdps : allOdps;
    let prevO = preserveSelection ? Number(elOdp.value || 0) : (currentOdpId >= 0 ? currentOdpId : (oList[0] ? Number(oList[0].id) : 0));
    elOdp.innerHTML = '<option value="">-- Tanpa ODP / Nanti --</option>'
      + oList.map(o => `<option value="${o.id}" ${Number(o.id) === prevO ? 'selected' : ''}>${esc(o.code)} — ${esc(o.name)} (${o.used_ports}/${o.total_ports})</option>`).join('');
    if (custOdpRadar) custOdpRadar.setOdps(oList);
    refreshCustOdpMatrix(elOdp.value, c.id ? c.odp_port : null);
    syncPsbAndPreview();
  }

  function _custPkgAt(p) {
    const raw = String(p.access_type || '').toLowerCase().trim();
    if (raw) return raw;
    const cat = String(p.category || 'pppoe').toLowerCase();
    if (cat === 'dedicated') return 'static_ip';
    if (cat === 'hotspot') return Number(p.reseller_margin || 0) > 0 || /^VCR/i.test(String(p.code || '')) ? 'voucher' : 'hotspot';
    return 'pppoe';
  }

  function populatePackagesForMode(mode) {
    const activePkgs = allPkgs.filter(p => Number(p.is_active ?? 1) === 1 && Number(p.is_free_customer_profile || 0) !== 1 && Number(p.is_unlimited_free || 0) !== 1);
    let filtered = [];
    if (mode === 'dedicated') {
      filtered = activePkgs.filter(p => _custPkgAt(p) === 'static_ip' || p.category === 'dedicated');
    } else if (mode === 'hotspot') {
      filtered = activePkgs.filter(p => _custPkgAt(p) === 'hotspot' || p.category === 'hotspot');
      filtered.sort((a, b) => {
        const aIsMem = _custPkgAt(a) === 'hotspot' && !/^VCR/i.test(String(a.code || '')) ? 0 : 1;
        const bIsMem = _custPkgAt(b) === 'hotspot' && !/^VCR/i.test(String(b.code || '')) ? 0 : 1;
        if (aIsMem !== bIsMem) return aIsMem - bIsMem;
        return Number(a.price || 0) - Number(b.price || 0);
      });
    } else {
      filtered = activePkgs.filter(p => ['pppoe', 'other'].includes(_custPkgAt(p)) && p.category !== 'dedicated' && p.category !== 'hotspot');
    }
    const usingFallback = filtered.length === 0;
    if (usingFallback) {
      const nonVcr = activePkgs.filter(p => _custPkgAt(p) !== 'voucher');
      filtered = nonVcr.length ? nonVcr : (activePkgs.length ? activePkgs : allPkgs);
    }
    const modeMeta = {
      pppoe: { label: 'FTTH PPPoE', cls: 'badge-info' },
      dedicated: { label: 'Dedicated / Static', cls: 'badge-warning' },
      hotspot: { label: 'Member / Hotspot', cls: 'badge-purple' },
    }[mode] || { label: 'PPPoE', cls: 'badge-info' };
    const hint = document.getElementById('custPkgModeHint');
    if (hint) {
      hint.className = `badge ${usingFallback ? 'badge-muted' : modeMeta.cls}`;
      hint.textContent = usingFallback ? 'Semua Paket (Kosong)' : `${modeMeta.label} (${filtered.length})`;
    }
    const hasCurrent = filtered.some(p => Number(p.id) === currentPkgId);
    const chosenId = hasCurrent ? currentPkgId : (filtered[0] ? Number(filtered[0].id) : 0);

    elPkg.innerHTML = filtered.length
      ? filtered.map(p => {
          const psbAmt = Number(p.free_installation) ? 0 : Number(p.installation_fee || 0);
          const per = fmtPkgPeriod(p);
          return `<option value="${p.id}" data-price="${p.price || 0}" data-speed="${p.speed_down_mbps || 0}" data-period="${esc(per)}" data-psb="${psbAmt}" data-profile="${esc(p.mikrotik_profile || '')}" data-ppn="${Number(p.ppn_included || 0)}" ${Number(p.id) === chosenId ? 'selected' : ''}>${esc(p.name)}${canViewMoney() ? ` — ${fmtRp(p.price)}/${esc(per)}` : ''} (${p.speed_down_mbps || 0}M)</option>`;
        }).join('')
      : '<option value="">-- Belum ada paket aktif --</option>';
  }

  function syncInvoiceModelVisuals() {
    const isCustom = scopeHid && scopeHid.value === 'custom';
    const isAnniv = cycleHid && cycleHid.value === 'anniversary';
    if (customWrap) customWrap.style.display = isCustom ? 'block' : 'none';
    if (prorataTog) {
      if (isAnniv) {
        prorataTog.checked = false;
        prorataTog.disabled = true;
      } else {
        prorataTog.disabled = false;
      }
    }
    if (prorataBox) prorataBox.style.opacity = isAnniv ? '0.55' : '1';
    if (prorataHint) {
      prorataHint.textContent = isAnniv
        ? 'Otomatis nonaktif untuk siklus Anniversary (tarif penuh).'
        : 'Berlaku 1x di bulan pertama (bulan berikutnya tarif normal).';
    }
    if (prorataCardsWrap && prorataTog) prorataCardsWrap.style.display = (!isAnniv && prorataTog.checked) ? 'block' : 'none';
    if (custIssueWrap) custIssueWrap.style.display = isAnniv ? 'none' : 'inline-flex';
    if (dueRelWrap && dueModeHid) dueRelWrap.style.display = dueModeHid.value === 'relative_days' ? 'inline-flex' : 'none';
    if (dueFixWrap && dueModeHid) dueFixWrap.style.display = dueModeHid.value === 'fixed_day' ? 'inline-flex' : 'none';
    if (custDueSchedHint) {
      const issD = Math.max(1, Math.min(28, Number(custIssueEl?.value || gr.cycle_issue_day || 1)));
      const dueD = Math.max(1, Math.min(31, Number(custDueDayEl?.value || gr.cycle_due_day || 12)));
      const aftD = Math.max(1, Math.min(60, Number(custDueAfterEl?.value || gr.cycle_due_days_after || 7)));
      const isoT = (custIsolirEl?.value || gr.cycle_isolir_time || '23:59');
      const curDm = dueModeHid ? dueModeHid.value : 'fixed_day';
      if (isAnniv) {
        custDueSchedHint.innerHTML = curDm === 'fixed_day'
          ? `📅 Siklus Anniversary: Invoice terbit otomatis tiap <b>Tgl Aktivasi</b>, jatuh tempo <b>Tgl ${dueD}</b> • Auto-Isolir <b>${esc(isoT)} WIB</b>.`
          : `📅 Siklus Anniversary: Invoice terbit otomatis tiap <b>Tgl Aktivasi</b>, jatuh tempo <b>H+${aftD} hari</b> • Auto-Isolir <b>${esc(isoT)} WIB</b>.`;
      } else {
        custDueSchedHint.innerHTML = curDm === 'fixed_day'
          ? `📄 Invoice rutin terbit tiap <b>Tgl ${issD}</b> → Jatuh tempo <b>Tgl ${dueD}</b> ${dueD < issD ? '<span style="color:var(--gold);">(bulan berikutnya)</span>' : '(bulan yang sama)'} • Auto-Isolir <b>${esc(isoT)} WIB</b>.`
          : `📄 Invoice rutin terbit tiap <b>Tgl ${issD}</b> → Jatuh tempo <b>H+${aftD} hari</b> setelah terbit • Auto-Isolir <b>${esc(isoT)} WIB</b>.`;
      }
    }
    if (prorataModeHid && prorataTog) {
      if (!isCustom) {
        prorataModeHid.value = 'inherit';
      } else if (isAnniv || !prorataTog.checked) {
        prorataModeHid.value = 'full_no_prorata';
      } else {
        const actPrCard = document.querySelector('#custProrataCards .inv-radio-card.active');
        prorataModeHid.value = (actPrCard && actPrCard.getAttribute('data-val')) || 'daily_exact';
      }
    }
  }

  function syncPsbAndPreview() {
    const mode = elModeInp.value;
    const isHs = mode === 'hotspot';
    const opt = elPkg.options[elPkg.selectedIndex];
    const pkgPrice = opt ? Number(opt.getAttribute('data-price') || 0) : 0;
    const pkgSpeed = opt ? Number(opt.getAttribute('data-speed') || 0) : 0;
    const pkgPeriod = opt ? (opt.getAttribute('data-period') || '1 bln') : '1 bln';
    const pkgPsb = opt ? Number(opt.getAttribute('data-psb') || 0) : 0;
    const pkgProfile = opt ? (opt.getAttribute('data-profile') || '-') : '-';
    const ppnInc = opt ? Number(opt.getAttribute('data-ppn') || 0) === 1 : false;

    const pkgSumEl = document.getElementById('custPkgSummary');
    if (pkgSumEl) {
      pkgSumEl.textContent = (opt && opt.value)
        ? (canViewMoney() ? `${pkgSpeed} Mbps • ${fmtRp(pkgPrice)}/${pkgPeriod}` : `${pkgSpeed} Mbps • ${pkgPeriod}`)
        : 'Belum ada paket';
    }

    if (elPsbMode.value === 'free_promo') {
      elPsbFee.value = 0;
      elPsbFee.readOnly = true;
      if (elPsbBadge) { elPsbBadge.className = 'badge badge-success'; elPsbBadge.textContent = 'Promo Rp 0'; }
    } else if (elPsbMode.value === 'normal') {
      elPsbFee.value = pkgPsb;
      elPsbFee.readOnly = true;
      if (elPsbBadge) {
        elPsbBadge.className = pkgPsb > 0 ? 'badge badge-info' : 'badge badge-success';
        elPsbBadge.textContent = pkgPsb > 0 ? 'Tarif Paket' : 'Gratis Paket';
      }
    } else {
      elPsbFee.readOnly = false;
      if (elPsbBadge) { elPsbBadge.className = 'badge badge-gold'; elPsbBadge.textContent = 'Custom'; }
    }

    const isFreeNow = Boolean(document.getElementById('custIsFreeChk')?.checked);
    const freeFieldsWrap = document.getElementById('custFreeFieldsWrap');
    const billCfgWrap = document.getElementById('custBillingConfigWrap');
    if (freeFieldsWrap) freeFieldsWrap.style.display = isFreeNow ? 'block' : 'none';
    if (billCfgWrap) billCfgWrap.style.display = isFreeNow ? 'none' : 'block';
    const autoInvWrap = document.getElementById('custAutoInvWrap');
    if (autoInvWrap) autoInvWrap.style.display = isFreeNow ? 'none' : 'flex';
    if (isFreeNow) {
      elPsbMode.value = 'free_promo';
      elPsbFee.value = 0;
      elPsbFee.readOnly = true;
      if (elPsbBadge) { elPsbBadge.className = 'badge badge-success'; elPsbBadge.textContent = 'Gratis'; }
    }

    const disc = Math.max(0, Number(elDisc.value || 0));
    const sub = isFreeNow ? 0 : Math.max(0, pkgPrice - disc);
    const psb = isFreeNow ? 0 : Math.max(0, Number(elPsbFee.value || 0));
    const tax = (ppnInc || isFreeNow) ? 0 : Math.round((sub + psb) * 0.11);
    const totalFirst = sub + psb + tax;

    const radDetail = isHs
      ? `Hotspot Portal${elMac.value.trim() ? ' + MAC Binding (' + esc(elMac.value.trim()) + ')' : ' (Bebas MAC)'}`
      : (mode === 'dedicated'
          ? `Dedicated${elStaticIp.value.trim() ? ' • Framed-IP ' + esc(elStaticIp.value.trim()) : ' • Dynamic Pool'}`
          : `PPP / Framed-User${elStaticIp.value.trim() ? ' • Static ' + esc(elStaticIp.value.trim()) : ' • Pool PPPoE'}`);

    const selPopObj = allPops.find(p => Number(p.id) === Number(elPop.value || 0));
    const selRtOpt = elRouter.options[elRouter.selectedIndex];
    const nasInfo = elRouter.value ? esc(selRtOpt?.textContent || '') : `EXRadius Auto-NAS (${selPopObj ? esc(selPopObj.code) : 'POP'})`;

    document.getElementById('custProvisionPreview').innerHTML = `
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
        <div>
          <span style="font-weight:700;color:var(--accent);">⚡ Ringkasan Provisioning:</span>
          ${serviceModeBadge(mode)} <span class="mono" style="font-size:11.5px;">Profile: <b>${esc(pkgProfile)}</b> • ${radDetail}</span>
          <div class="text-muted" style="font-size:11px;margin-top:3px;">🛡 RADIUS NAS: <b style="color:var(--text-primary);">${nasInfo}</b></div>
        </div>
        <div class="mono" style="font-size:12px;">
          ${isFreeNow
            ? `<span class="badge badge-success">🎁 GRATIS${canViewMoney() ? ' (Rp 0 • Bebas Invoice &amp; Isolir)' : ' (Bebas Invoice &amp; Isolir)'}</span>`
            : (canViewMoney()
                ? `Estimasi Awal: <b style="color:var(--emerald);">${fmtRp(totalFirst)}</b> <span class="text-muted">(${ppnInc ? 'Inc. PPN' : '+PPN 11%'}${psb > 0 ? ', inc. PSB' : ', Gratis PSB'})</span>`
                : `<span class="badge badge-info">Tagihan mengikuti kebijakan akun</span>`)
          }
        </div>
      </div>
    `;
  }

  function applyServiceMode(mode) {
    elModeInp.value = mode;
    document.querySelectorAll('#custModeGrid .mode-card-btn').forEach(b => {
      b.classList.toggle('active', b.getAttribute('data-mode') === mode);
    });

    const isHs = mode === 'hotspot';
    const isDed = mode === 'dedicated';
    const banner = document.getElementById('custModeBanner');
    if (banner) {
      banner.innerHTML = isHs
        ? `<span style="font-size:16px;flex-shrink:0;">📶</span><span>Mode <b>Member / Hotspot (Kabel)</b>: Pilihan paket diambil dari <b>Paket Internet (Hotspot Member / WiFi)</b>. Menggunakan penarikan kabel ke ODP &amp; ONT/AP serta mengikuti tarif Biaya PSB paket.</span>`
        : `<span style="font-size:16px;flex-shrink:0;">⚡</span><span><b>Registrasi &amp; Provisioning Langsung</b>: Pelanggan langsung aktif, port ODP teralokasi otomatis, serta kredensial disinkronkan ke EXRadius.</span>`;
    }

    document.getElementById('lblCustPkg').textContent = isHs ? 'Paket Hotspot (Member / WiFi) *' : (isDed ? 'Paket Dedicated Corporate *' : 'Paket Internet PPPoE *');
    document.getElementById('lblCustUser').textContent = isHs ? 'Hotspot Username' : (isDed ? 'Username Auth / Queue' : 'PPPoE Username');
    document.getElementById('lblCustPass').textContent = isHs ? 'Hotspot Password' : (isDed ? 'Password Auth' : 'PPPoE Password');
    document.getElementById('lblCustStaticIp').textContent = isDed ? 'IP Static Corporate (Disarankan — Framed-IP)' : 'IP Static (Opsional — Framed-IP-Address)';
    document.getElementById('lblCustMac').textContent = isHs ? 'MAC Address Binding (Opsional — Auto-Login)' : 'MAC Address ONT / CPE (Opsional)';
    const notesEl = document.getElementById('custNotesInput');
    if (notesEl && !notesEl.value) {
      notesEl.placeholder = isHs
        ? 'Contoh: Member WiFi kabel ke ONT/AP ruang tamu, tarikan dropcore ±75m'
        : 'Contoh: Rumah cat putih pagar hitam, posisi ONT di ruang tengah';
    }

    populatePackagesForMode(mode);
    syncPsbAndPreview();
  }

  document.querySelectorAll('#custModeGrid .mode-card-btn').forEach(btn => {
    btn.addEventListener('click', () => applyServiceMode(btn.getAttribute('data-mode')));
  });

  elPop.addEventListener('change', () => {
    currentRouterId = 0;
    currentOdpId = -1;
    populatePopHardware(false);
  });
  if (elOdp) {
    elOdp.addEventListener('change', () => refreshCustOdpMatrix(elOdp.value, c.id ? c.odp_port : null));
    custOdpRadar = mountOdpRadarWidget({
      containerEl: document.getElementById('custOdpRadarWrap'),
      selectEl: elOdp,
      toggleBtnEl: document.getElementById('custRadarToggleBtn'),
      odps: allOdps,
      initialLat: c.latitude,
      initialLng: c.longitude,
      latInputEl: custLatInp,
      lngInputEl: custLngInp,
      areaInputEl: document.getElementById('custAreaInput'),
      customerArea: c.area || '',
      customerLabel: c.full_name || 'Rumah Pelanggan',
      autoOpenIfGps: false,
    });
  }
  if (elRxInp && elRxBadge) {
    elRxInp.addEventListener('input', () => { elRxBadge.innerHTML = opticalBadge(elRxInp.value); });
  }
  elPkg.addEventListener('change', () => {
    currentPkgId = Number(elPkg.value || 0);
    syncPsbAndPreview();
  });
  [elRouter, elPsbMode, elPsbFee, elStaticIp, elMac, elDisc].forEach(n => {
    n.addEventListener('input', syncPsbAndPreview);
    n.addEventListener('change', syncPsbAndPreview);
  });
  const elFreeChk = document.getElementById('custIsFreeChk');
  if (elFreeChk) elFreeChk.addEventListener('change', syncPsbAndPreview);

  const elOntName = document.getElementById('custOntName');
  const elOntVBadge = document.getElementById('custOntVendorBadge');
  const syncCustOntChip = () => {
    const val = (elOntName ? elOntName.value : '').trim();
    const u = val.toUpperCase();
    document.querySelectorAll('.cust-ont-chip').forEach(ch => {
      ch.classList.toggle('active', ch.getAttribute('data-ont')?.toLowerCase() === val.toLowerCase());
    });
    if (elOntVBadge) {
      if (!val) { elOntVBadge.className = 'badge badge-muted'; elOntVBadge.textContent = 'Ketik / Pilih'; }
      else if (u.includes('ZTE')) { elOntVBadge.className = 'badge badge-info'; elOntVBadge.textContent = 'ZTE'; }
      else if (u.includes('HUAWEI')) { elOntVBadge.className = 'badge badge-success'; elOntVBadge.textContent = 'Huawei'; }
      else if (u.includes('FIBERHOME')) { elOntVBadge.className = 'badge badge-purple'; elOntVBadge.textContent = 'FiberHome'; }
      else if (u.includes('MIKROTIK')) { elOntVBadge.className = 'badge badge-warning'; elOntVBadge.textContent = 'MikroTik'; }
      else { elOntVBadge.className = 'badge badge-info'; elOntVBadge.textContent = val.split(' ')[0]; }
    }
  };
  if (elOntName) elOntName.addEventListener('input', syncCustOntChip);
  document.querySelectorAll('.cust-ont-chip').forEach(ch => {
    ch.addEventListener('click', () => {
      if (elOntName) {
        elOntName.value = ch.getAttribute('data-ont') || '';
        syncCustOntChip();
      }
    });
  });
  syncCustOntChip();

  const elCustBonusChk = document.getElementById('chkCustBonusHs');
  const elCustBonusWrap = document.getElementById('custBonusHsWrap');
  const elCustBonusBadge = document.getElementById('custBonusHsBadge');
  if (elCustBonusChk && elCustBonusWrap) {
    elCustBonusChk.addEventListener('change', () => {
      const on = elCustBonusChk.checked;
      elCustBonusWrap.style.display = on ? 'grid' : 'none';
      if (elCustBonusBadge) {
        elCustBonusBadge.className = `badge ${on ? 'badge-success' : 'badge-muted'}`;
        elCustBonusBadge.textContent = on ? 'Aktif (Sync)' : 'Tidak Dipakai';
      }
    });
  }
  const btnCustBonusGen = document.getElementById('btnCustBonusGen');
  if (btnCustBonusGen) {
    btnCustBonusGen.addEventListener('click', () => {
      const nm = (document.getElementById('custFullName').value || 'user').toLowerCase().replace(/[^a-z0-9]/g, '').slice(0, 10) || 'user';
      document.getElementById('custBonusHsUser').value = `hs_${nm}${Math.floor(100 + Math.random() * 899)}`;
    });
  }
  const btnCustBonusPassGen = document.getElementById('btnCustBonusPassGen');
  if (btnCustBonusPassGen) {
    btnCustBonusPassGen.addEventListener('click', () => {
      document.getElementById('custBonusHsPass').value = 'HS#' + Math.floor(1000 + Math.random() * 9000);
    });
  }

  const elCustSnTog = document.getElementById('custOntSnToggle');
  const elCustSnInp = document.getElementById('custOntSerialInput');
  const elCustSnBdg = document.getElementById('custOntSnBadge');
  const elCustSnHint = document.getElementById('custOntSnHint');
  let _savedCustSn = c.ont_serial || '';
  if (elCustSnInp) elCustSnInp.addEventListener('input', () => { _savedCustSn = elCustSnInp.value; });
  if (elCustSnTog && elCustSnInp) {
    elCustSnTog.addEventListener('change', () => {
      const on = elCustSnTog.checked;
      if (!on) { if (elCustSnInp.value.trim()) _savedCustSn = elCustSnInp.value; elCustSnInp.value = ''; }
      else if (!elCustSnInp.value.trim() && _savedCustSn) { elCustSnInp.value = _savedCustSn; }
      elCustSnInp.disabled = !on;
      elCustSnInp.style.opacity = on ? '1' : '0.52';
      elCustSnInp.placeholder = on ? 'Otomatis jika kosong (ZTEGC...)' : 'Dinonaktifkan (Tanpa SN)';
      if (elCustSnBdg) { elCustSnBdg.className = `badge ${on ? 'badge-success' : 'badge-muted'}`; elCustSnBdg.textContent = on ? 'ON' : 'OFF'; }
      if (elCustSnHint) elCustSnHint.textContent = on ? 'Kosongkan untuk generate SN otomatis' : 'Mode OFF: Tanpa Serial Number ONT';
    });
  }
  const elCustMacTog = document.getElementById('custMacToggle');
  const elCustMacBdg = document.getElementById('custMacBadge');
  let _savedCustMac = c.mac_address || '';
  if (elMac) elMac.addEventListener('input', () => { _savedCustMac = elMac.value; });
  if (elCustMacTog && elMac) {
    elCustMacTog.addEventListener('change', () => {
      const on = elCustMacTog.checked;
      if (!on) { if (elMac.value.trim()) _savedCustMac = elMac.value; elMac.value = ''; }
      else if (!elMac.value.trim() && _savedCustMac) { elMac.value = _savedCustMac; }
      elMac.disabled = !on;
      elMac.style.opacity = on ? '1' : '0.52';
      elMac.placeholder = on ? 'AA:BB:CC:11:22:33' : 'Dinonaktifkan (Bebas MAC)';
      if (elCustMacBdg) { elCustMacBdg.className = `badge ${on ? 'badge-success' : 'badge-muted'}`; elCustMacBdg.textContent = on ? 'ON' : 'OFF'; }
      syncPsbAndPreview();
    });
  }

  document.getElementById('btnGenCred').addEventListener('click', () => {
    const nm = (document.getElementById('custFullName').value || 'user').toLowerCase().replace(/[^a-z0-9]/g, '').slice(0, 10) || 'user';
    const pre = elModeInp.value === 'hotspot' ? 'hs_' : (elModeInp.value === 'dedicated' ? 'biz_' : '');
    elUser.value = `${pre}${nm}${Math.floor(100 + Math.random() * 899)}`;
    if (!elPass.value.trim()) {
      elPass.value = `${elModeInp.value === 'hotspot' ? 'HS#' : 'VB#'}${Math.floor(1000 + Math.random() * 8999)}`;
    }
    syncPsbAndPreview();
  });
  const btnCustGenPass = document.getElementById('btnCustGenPass');
  if (btnCustGenPass) {
    btnCustGenPass.addEventListener('click', () => {
      elPass.value = `${elModeInp.value === 'hotspot' ? 'HS#' : 'VB#'}${Math.floor(1000 + Math.random() * 8999)}`;
    });
  }

  const bindCustCards = (containerId, hidEl, onPick) => {
    const box = document.getElementById(containerId);
    if (!box || !hidEl) return;
    box.querySelectorAll('.inv-radio-card[data-val]').forEach(btn => {
      btn.addEventListener('click', () => {
        box.querySelectorAll('.inv-radio-card').forEach(x => x.classList.remove('active'));
        btn.classList.add('active');
        hidEl.value = btn.getAttribute('data-val') || '';
        if (onPick) onPick(hidEl.value);
        syncInvoiceModelVisuals();
      });
    });
  };
  bindCustCards('custModelScopeCards', scopeHid, (val) => {
    if (val === 'inherit') {
      if (cycleHid) cycleHid.value = 'inherit';
      if (payModeHid) payModeHid.value = 'inherit';
      if (prorataModeHid) prorataModeHid.value = 'inherit';
      if (dueModeHid) dueModeHid.value = 'inherit';
    } else {
      const pick = (sel, fb) => {
        const el = document.querySelector(`${sel} .inv-radio-card.active`);
        return (el && el.getAttribute('data-val')) || fb;
      };
      if (cycleHid) cycleHid.value = pick('#custCycleCards', 'fixed_date');
      if (payModeHid) payModeHid.value = pick('#custPayModeCards', 'prepaid');
      if (dueModeHid) dueModeHid.value = pick('#custDueModeCards', 'fixed_day');
    }
  });
  bindCustCards('custCycleCards', cycleHid, (val) => {
    if (prorataTog) prorataTog.checked = val !== 'anniversary' && !!gr.cycle_prorata_enabled;
  });
  bindCustCards('custPayModeCards', payModeHid);
  bindCustCards('custProrataCards', prorataModeHid);
  bindCustCards('custDueModeCards', dueModeHid);
  if (prorataTog) prorataTog.addEventListener('change', syncInvoiceModelVisuals);
  [custIssueEl, custDueDayEl, custDueAfterEl, custIsolirEl].forEach(el => {
    if (el) el.addEventListener('input', syncInvoiceModelVisuals);
  });

  populatePopHardware(false);
  applyServiceMode(initMode);
  syncInvoiceModelVisuals();

  document.getElementById('customerForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = document.getElementById('btnSaveCust');
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    if (body.join_date === '' && !initActivationDate) delete body.join_date;
    body.is_free = fd.has('is_free') ? 1 : 0;
    body.auto_create_psb_invoice = (!body.is_free && fd.has('auto_create_psb_invoice')) ? 1 : 0;
    body.bonus_hotspot_enabled = (elCustBonusChk && elCustBonusChk.checked) ? 1 : 0;
    body.ont_serial_enabled = (!elCustSnTog || elCustSnTog.checked) ? 1 : 0;
    body.mac_address_enabled = (!elCustMacTog || elCustMacTog.checked) ? 1 : 0;
    body.prorata_enabled = (!prorataTog || (prorataTog.checked && !prorataTog.disabled)) ? 1 : 0;
    if (!body.ont_serial_enabled) body.ont_serial = '';
    if (!body.mac_address_enabled) body.mac_address = '';
    btn.disabled = true;
    btn.textContent = 'Menyimpan & Sync RADIUS...';
    try {
      const res = await api('customer_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      App.prefetchReferenceData().catch(() => {});
      if (state.route === 'free_customers' || state.route === 'customers') {
        const vc = document.getElementById('viewContainer');
        if (vc) customers(vc);
      } else {
        navigate('dashboard');
      }
    } catch (err) {
      toast(err.message, 'error');
      btn.disabled = false;
      btn.textContent = '💾 Simpan & Provisioning';
    }
  });
}

async function toggleIsolir(customerId, doIsolir) {
  try {
    const res = await api(doIsolir ? 'customer_isolate' : 'customer_activate', {
      method: 'POST',
      body: { id: customerId },
    });
    toast(res.message, doIsolir ? 'warning' : 'success');
    closeDrawer();
    navigate(state.route);
  } catch (err) {
    toast(err.message, 'error');
  }
}

function openSuspendModal() {
  const c = window._lastDrawerCust;
  if (!c) return;
  openModal(`⏸ Stop Sementara (Cuti) — ${c.full_name}`, `
    <form id="suspendCustForm">
      <input type="hidden" name="id" value="${c.id}">
      <div style="padding:10px 12px;border-radius:10px;background:rgba(245,158,11,0.1);border:1px solid rgba(245,158,11,0.32);font-size:12px;margin-bottom:12px;">
        <b>Efek Stop Sementara (Cuti Layanan):</b>
        <ul style="margin:4px 0 0;padding-left:18px;line-height:1.55;">
          <li>Tagihan bulanan otomatis <b>dijeda</b> selama masa cuti.</li>
          <li>Koneksi langsung diputus (<b>PoD Kick</b>) &amp; EXRadius set <code>Auth-Type := Reject</code>.</li>
          <li><b>Port ODP &amp; IP Static tetap di-booking</b> milik pelanggan (tidak dilepas).</li>
        </ul>
      </div>
      <div class="form-group">
        <label class="form-label">Alasan Stop Sementara / Cuti *</label>
        <input class="input" id="suspReason" name="reason" required value="Cuti layanan / Rumah kosong sementara" placeholder="Contoh: Renovasi rumah / Mudik 1 bulan">
        <div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:6px;">
          ${['Cuti layanan / Rumah kosong sementara', 'Renovasi rumah / bangunan', 'Permintaan pelanggan sementara', 'Tunggakan berkepanjangan'].map(r => `<button type="button" class="btn btn-ghost btn-sm" style="font-size:10.5px;padding:2px 8px;" onclick="document.getElementById('suspReason').value='${escJs(r)}'">${esc(r)}</button>`).join('')}
        </div>
      </div>
      <div class="form-group">
        <label class="form-label">Tanggal Rencana Aktif Kembali (Opsional — Auto-Resume)</label>
        <input class="input mono" type="date" name="resume_date" min="${new Date().toISOString().slice(0, 10)}">
        <div class="text-muted" style="font-size:11px;margin-top:3px;">Jika diisi, Siklus Penagihan Cerdas akan otomatis mengaktifkan layanan kembali pada tanggal tersebut.</div>
      </div>
      <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;cursor:pointer;margin-bottom:14px;">
        <input type="checkbox" name="notify_wa" value="1" checked>
        <span>💬 Kirim notifikasi konfirmasi cuti ke WhatsApp pelanggan</span>
      </label>
      <div style="display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-gold">⏸ Eksekusi Stop Sementara</button>
      </div>
    </form>
  `, 540);
  document.getElementById('suspendCustForm').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const fd = new FormData(ev.target);
    const body = Object.fromEntries(fd.entries());
    body.notify_wa = fd.has('notify_wa') ? 1 : 0;
    try {
      const res = await api('customer_suspend', { method: 'POST', body });
      closeModal();
      closeDrawer();
      toast(res.message, 'warning');
      navigate(state.route);
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function openReplaceOntModal(customerOrId, ticketId = 0, defaultReason = '') {
  let c = (customerOrId && typeof customerOrId === 'object') ? customerOrId : null;
  if (!c) {
    const cid = Number(customerOrId || window._lastDrawerCust?.id || 0);
    if (!cid) {
      toast('Data pelanggan tidak ditemukan.', 'error');
      return;
    }
    try {
      const detail = await api('customer_detail', { params: { id: cid } });
      c = detail?.customer || detail;
    } catch (err) {
      toast(err.message || 'Gagal memuat detail pelanggan.', 'error');
      return;
    }
  }
  if (!c || !c.id) {
    toast('Pelanggan tidak valid.', 'error');
    return;
  }
  if (c.status === 'terminated') {
    toast('Pelanggan berstatus Stop Permanen; tidak dapat mengganti ONT.', 'warning');
    return;
  }
  if (String(c.service_type || 'pppoe').toLowerCase() === 'hotspot') {
    toast('Ganti ONT hanya untuk layanan FTTH/PPPoE atau Dedicated.', 'warning');
    return;
  }

  let readyUnits = Array.isArray(state.cache.ontStockReady) ? state.cache.ontStockReady : [];
  let models = Array.isArray(state.cache.ontModels) ? state.cache.ontModels : [];
  try {
    const mRef = await api('master_references');
    if (Array.isArray(mRef?.data?.ont_stock_ready)) {
      readyUnits = mRef.data.ont_stock_ready;
      state.cache.ontStockReady = readyUnits;
    }
    if (Array.isArray(mRef?.data?.ont_models)) {
      models = mRef.data.ont_models;
      state.cache.ontModels = models;
    }
  } catch { /* fallback cache */ }

  const tktId = Number(ticketId || 0);
  const initReason = String(defaultReason || 'ONT LOS / Error / Perangkat bermasalah').trim();

  openModal(`🔄 Ganti ONT Error (RMA Swap) — ${esc(c.full_name)}`, `
    <form id="replaceOntForm">
      <input type="hidden" name="id" value="${c.id}">
      <input type="hidden" name="ticket_id" value="${tktId}">
      ${tktId > 0 ? `
        <div style="padding:8px 12px;border-radius:8px;background:rgba(16,185,129,0.1);border:1px solid rgba(16,185,129,0.3);font-size:12px;margin-bottom:10px;color:#065f46;">
          🎫 Terhubung ke <b>Tiket #${tktId}</b> — setelah pergantian ONT disimpan, tiket gangguan otomatis ditandai <b>Selesai (Resolved)</b>.
        </div>
      ` : ''}
      <div style="padding:10px 12px;border-radius:10px;background:var(--surface-2);border:1px solid var(--border);font-size:12px;margin-bottom:12px;">
        <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
          <b>${esc(c.customer_code || '')} • ${esc(c.pppoe_username || '-')}</b>
          <span class="mono" style="color:var(--text-muted);">Rx Saat Ini: <b>${c.rx_power_dbm ?? '-'} dBm</b></span>
        </div>
        <div style="color:var(--text-muted);line-height:1.5;">
          ONT Terpasang: <b class="mono" style="color:var(--text-primary);">${esc(c.ont_serial || 'Belum diisi')}</b>
          ${c.ont_name ? `(${esc(c.ont_name)})` : ''}
          • MAC: <span class="mono">${esc(c.mac_address || '-')}</span>
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">Disposisi ONT Lama (${esc(c.ont_serial || 'Tanpa SN')})</label>
        <select class="select" name="old_ont_action">
          <option value="retired" selected>🔴 Rusak / Afkir (RMA) → Masuk Stok Cabutan status Faulty/Retired</option>
          <option value="ready">🟢 Masih Normal → Masuk Stok Siap Pakai (Cadangan / Ready)</option>
          <option value="customer_owned">⚪ Milik Pelanggan / Tidak Masuk Gudang</option>
        </select>
      </div>

      <div class="form-group">
        <label class="form-label">Ambil dari Stok ONT Siap Pakai (${readyUnits.length} unit tersedia)</label>
        <select class="select" id="rmaStockUnit" name="stock_unit_id">
          <option value="0">— Input Manual SN ONT Baru / Dari Gudang Luar —</option>
          ${readyUnits.map(u => `
            <option value="${u.id}" data-sn="${esc(u.ont_serial || '')}" data-name="${esc(u.ont_name || '')}" data-mac="${esc(u.mac_address || '')}">
              ${esc(u.ont_serial)} • ${esc(u.ont_name || u.vendor || 'ONT')}${u.source_customer_name ? ` (Ex: ${esc(u.source_customer_name)})` : ''}
            </option>
          `).join('')}
        </select>
      </div>

      <div class="grid-2" style="gap:10px;">
        <div class="form-group">
          <label class="form-label">SN ONT Pengganti *</label>
          <input class="input mono" id="rmaNewSn" name="new_ont_serial" required placeholder="Contoh: ZTEG1234ABCD" style="text-transform:uppercase;">
        </div>
        <div class="form-group">
          <label class="form-label">Merk / Tipe Model ONT Baru</label>
          <input class="input" id="rmaNewName" name="new_ont_name" list="rmaOntModelsDatalist" placeholder="Contoh: ZTE F609 V3 / Huawei HG8245H">
          <datalist id="rmaOntModelsDatalist">
            ${models.map(m => `<option value="${esc((m.vendor ? m.vendor + ' ' : '') + (m.model_name || ''))}"></option>`).join('')}
          </datalist>
        </div>
      </div>

      <div class="grid-2" style="gap:10px;">
        <div class="form-group">
          <label class="form-label">MAC Address ONT Baru (Opsional)</label>
          <input class="input mono" id="rmaNewMac" name="new_mac_address" placeholder="AA:BB:CC:DD:EE:FF" style="text-transform:uppercase;">
        </div>
        <div class="form-group">
          <label class="form-label">Redaman Rx Terukur (dBm)</label>
          <input class="input mono" id="rmaNewRx" name="rx_power_dbm" type="number" step="0.01" min="-40" max="0" value="${c.rx_power_dbm ?? ''}" placeholder="-19.50">
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">Alasan Pergantian ONT *</label>
        <input class="input" id="rmaReason" name="reason" required value="${esc(initReason)}">
        <div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:6px;">
          ${['LOS Merah / Optik Rusak', 'ONT Mati Total / Adaptor', 'WiFi / LAN Port Error', 'Hang / Restart Sendiri', 'Upgrade Tipe ONT'].map(r => `<button type="button" class="btn btn-ghost btn-sm" style="font-size:10.5px;padding:2px 8px;" onclick="document.getElementById('rmaReason').value='${escJs(r)}'">${esc(r)}</button>`).join('')}
        </div>
      </div>

      <label style="display:flex;align-items:center;gap:8px;font-size:12px;cursor:pointer;margin-bottom:14px;">
        <input type="checkbox" name="sync_radius" value="1" checked>
        <span>⚡ Auto-Reset MAC Binding, Sync EXRadius &amp; Putus Sesi Lama (PoD Kick)</span>
      </label>

      <div style="display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary" id="rmaSubmitBtn">🔄 Simpan &amp; Sinkron Ganti ONT</button>
      </div>
    </form>
  `, 600);

  const stockSel = document.getElementById('rmaStockUnit');
  stockSel?.addEventListener('change', () => {
    const opt = stockSel.options[stockSel.selectedIndex];
    if (!opt || Number(opt.value || 0) <= 0) return;
    const snEl = document.getElementById('rmaNewSn');
    const nameEl = document.getElementById('rmaNewName');
    const macEl = document.getElementById('rmaNewMac');
    if (snEl && opt.dataset.sn) snEl.value = opt.dataset.sn;
    if (nameEl && opt.dataset.name) nameEl.value = opt.dataset.name;
    if (macEl && opt.dataset.mac) macEl.value = opt.dataset.mac;
  });

  document.getElementById('replaceOntForm')?.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const btn = document.getElementById('rmaSubmitBtn');
    const fd = new FormData(ev.target);
    const body = Object.fromEntries(fd.entries());
    body.id = Number(body.id || 0);
    body.ticket_id = Number(body.ticket_id || 0);
    body.stock_unit_id = Number(body.stock_unit_id || 0);
    body.sync_radius = fd.has('sync_radius') ? 1 : 0;
    if (btn) { btn.disabled = true; btn.textContent = 'Menyimpan & Sinkron...'; }
    try {
      const res = await api('customer_replace_ont', { method: 'POST', body });
      closeModal();
      toast(res.message || 'Ganti ONT berhasil disinkronkan.', 'success');
      window.App?.prefetchReferenceData?.().catch(() => {});
      const drw = document.getElementById('drawer');
      if (drw && drw.classList.contains('open') && Number(window._lastDrawerCust?.id) === Number(body.id)) {
        openCustomerDrawer(body.id);
      }
      if (['customers', 'tickets', 'monitor', 'master_data'].includes(state.route)) {
        navigate(state.route);
      }
    } catch (err) {
      toast(err.message || 'Gagal mengganti ONT.', 'error');
      if (btn) { btn.disabled = false; btn.textContent = '🔄 Simpan & Sinkron Ganti ONT'; }
    }
  });
}

function openTerminateModal() {
  const c = window._lastDrawerCust;
  if (!c) return;
  if (window.Views && typeof window.Views.openBillingStopModal === 'function') {
    window.Views.openBillingStopModal(c.id, 'Manajemen Pelanggan & CRM');
    return;
  }
  const unpaid = Number(window._lastDrawerUnpaid || 0);
  openModal(`⛔ Stop Permanen (Terminasi) — ${c.full_name}`, `
    <form id="terminateCustForm">
      <input type="hidden" name="id" value="${c.id}">
      ${unpaid > 0 ? `
        <div style="padding:10px 12px;border-radius:10px;background:rgba(244,63,94,0.14);border:1px solid rgba(244,63,94,0.45);font-size:12.5px;margin-bottom:12px;">
          <b style="color:var(--rose);">⚠ PERINGATAN TUNGGAKAN:</b> Pelanggan ini masih memiliki tagihan belum lunas sebesar <b class="mono">${fmtRp(unpaid)}</b>. Histori tagihan tetap tersimpan di arsip agar tetap bisa ditagih/dilunasi.
        </div>
      ` : ''}
      <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12px;margin-bottom:12px;">
        <b>Efek Stop Permanen (Arsip — Data Tidak Dihapus):</b>
        <ul style="margin:4px 0 0;padding-left:18px;line-height:1.55;">
          <li>Tagihan bulanan dihentikan permanen &amp; histori invoice tetap utuh untuk pembukuan.</li>
          <li>Koneksi diputus (<b>PoD Kick</b>) &amp; kredensial <b>dihapus dari EXRadius</b>.</li>
          <li>Port ODP &amp; IP Static otomatis dilepas agar bisa digunakan pelanggan baru.</li>
        </ul>
      </div>
      <div class="form-group">
        <label class="form-label">Alasan Berhenti Berlangganan *</label>
        <input class="input" id="termReason" name="reason" required placeholder="Contoh: Pindah alamat / rumah">
        <div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:6px;">
          ${['Pindah alamat / rumah', 'Tidak lagi membutuhkan layanan', 'Pindah ke provider lain', 'Kendala biaya / harga', 'Tunggakan gagal bayar (Bad Debt)'].map(r => `<button type="button" class="btn btn-ghost btn-sm" style="font-size:10.5px;padding:2px 8px;" onclick="document.getElementById('termReason').value='${escJs(r)}'">${esc(r)}</button>`).join('')}
        </div>
      </div>
      <div class="form-group">
        <label class="form-label">Status Perangkat Modem / ONT ${c.ont_serial ? `(SN: ${esc(c.ont_serial)})` : ''}</label>
        <select class="input" name="device_return_status" id="termDevStatus">
          <option value="customer_owned">Milik Pelanggan (Tidak Perlu Ditarik)</option>
          <option value="returned">✓ Sudah Dikembalikan ke Kantor POP</option>
          <option value="pending_pickup">⏳ Belum Ditarik — Perlu Penarikan Teknisi</option>
        </select>
      </div>
      <div id="termTicketWrap" style="display:none;margin-bottom:10px;padding:8px 10px;border-radius:9px;background:rgba(56,189,248,0.08);border:1px solid rgba(56,189,248,0.25);">
        <label style="display:flex;align-items:center;gap:8px;font-size:12px;cursor:pointer;">
          <input type="checkbox" name="create_pickup_ticket" value="1" checked>
          <span>🛠 Otomatis buat <b>Tiket Penarikan Perangkat</b> ke menu Tiket Gangguan SLA untuk Teknisi</span>
        </label>
      </div>
      <div style="display:grid;gap:6px;margin-bottom:14px;font-size:12.5px;">
        ${c.odp_id ? `<label style="display:flex;align-items:center;gap:8px;cursor:pointer;"><input type="checkbox" name="release_odp" value="1" checked><span>🔌 Lepas Port ODP (${esc(c.odp_code || 'ODP')} #${c.odp_port || 1}) agar tersedia untuk pelanggan baru</span></label>` : ''}
        ${c.static_ip ? `<label style="display:flex;align-items:center;gap:8px;cursor:pointer;"><input type="checkbox" name="release_static_ip" value="1" checked><span>🌐 Lepas IP Static (<code class="mono">${esc(c.static_ip)}</code>)</span></label>` : ''}
        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;"><input type="checkbox" name="notify_wa" value="1" checked><span>💬 Kirim pesan WA konfirmasi berhenti berlangganan</span></label>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-danger">⛔ Konfirmasi Stop Permanen</button>
      </div>
    </form>
  `, 560);
  const elDev = document.getElementById('termDevStatus');
  const elTktWrap = document.getElementById('termTicketWrap');
  elDev.addEventListener('change', () => {
    elTktWrap.style.display = elDev.value === 'pending_pickup' ? 'block' : 'none';
  });
  document.getElementById('terminateCustForm').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    if (!confirm(`Yakin ingin memproses STOP PERMANEN untuk ${c.full_name}?`)) return;
    const fd = new FormData(ev.target);
    const body = Object.fromEntries(fd.entries());
    body.release_odp = fd.has('release_odp') ? 1 : 0;
    body.release_static_ip = fd.has('release_static_ip') ? 1 : 0;
    body.create_pickup_ticket = fd.has('create_pickup_ticket') ? 1 : 0;
    body.notify_wa = fd.has('notify_wa') ? 1 : 0;
    try {
      const res = await api('customer_terminate', { method: 'POST', body });
      closeModal();
      closeDrawer();
      toast(res.message, 'warning');
      App.prefetchReferenceData().catch(() => {});
      navigate(state.route);
    } catch (err) { toast(err.message, 'error'); }
  });
}

// =========================================================================
// 3B. TAB PELANGGAN GRATIS (TERINTEGRASI DI PELANGGAN & CRM)
// =========================================================================
let _freeFilters = { q: '', free_category: 'all' };
let _freeCache = [];

async function renderFreeCustomersInsideCrm(el, filters = null) {
  if (filters && typeof filters === 'object') {
    _freeFilters = { ..._freeFilters, ...filters };
  }
  const f = _freeFilters;
  const res = await api('customers', { params: { free_only: '1', q: f.q || '', free_category: f.free_category || 'all' } });
  const items = res.data.items || [];
  const sum = res.data.free_summary || {};
  const mc = res.data.mode_counts || {};
  _freeCache = items;

  const FREE_CATS = ['Barter Lahan / ODP', 'Karyawan / Internal', 'CSR / Rumah Ibadah', 'VIP / Owner', 'Promo / Trial'];
  const todayIso = new Date().toISOString().slice(0, 10);
  const modeTab = (id, lbl) =>
    `<button type="button" class="segmented-tab ${id === 'free' ? 'active' : ''}" onclick="Views.setCustomerModeFilter('${id}')">${lbl}</button>`;

  el.innerHTML = `
    ${buildCrmExecutiveTiles(mc, sum, 'free')}

    <div class="card">
      <div class="toolbar" style="border-bottom:1px solid var(--border);padding-bottom:12px;margin-bottom:12px;">
        <div class="toolbar-group">
          <div class="segmented-tabs">
            ${modeTab('all', `Semua (${mc.all_cnt || 0})`)}
            ${modeTab('pppoe', `PPPoE (${mc.pppoe_cnt || 0})`)}
            ${modeTab('hotspot', `Hotspot (${mc.hotspot_cnt || 0})`)}
            ${modeTab('dedicated', `Dedicated (${mc.dedicated_cnt || 0})`)}
            ${modeTab('free', `Gratis (${sum.total_free ?? mc.free_cnt ?? 0})`)}
          </div>
        </div>
        <div class="toolbar-group">
          <button class="btn btn-gold btn-sm" onclick="Views.openConvertToFreeModal()">🎁 Jadikan Pelanggan Ada → Gratis</button>
          <button class="btn btn-primary btn-sm" onclick="Views.openCustomerModal(null, { forceFree: true })">+ Daftar Pelanggan Gratis Baru</button>
        </div>
      </div>

      <div class="toolbar" style="margin-bottom:12px;">
        <div class="toolbar-group">
          <input id="freeSearch" class="input" style="width:240px;" placeholder="Cari nama, username, alasan..." value="${esc(f.q || '')}">
          <select id="freeCatFilter" class="input" style="width:195px;">
            <option value="all">Semua Kategori Gratis</option>
            ${FREE_CATS.map(cat => `<option value="${esc(cat)}" ${f.free_category === cat ? 'selected' : ''}>${esc(cat)}</option>`).join('')}
          </select>
          <button class="btn btn-ghost btn-sm" id="btnFreeFilter">Filter</button>
        </div>
      </div>

      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Pelanggan &amp; Akun</th>
              <th>Kategori &amp; Alasan Gratis</th>
              <th>Paket &amp; Jaringan</th>
              <th>Masa Berlaku</th>
              <th>Status</th>
              <th class="text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            ${items.length ? items.map(c => {
              const expSoon = c.free_until && c.free_until <= todayIso;
              return `
                <tr>
                  <td>
                    <div style="font-weight:700;cursor:pointer;color:var(--accent);" onclick="Views.openCustomerDrawer(${c.id})">${esc(c.full_name)}</div>
                    <div class="mono text-muted" style="font-size:11.5px;">${esc(c.customer_code)} • ${esc(c.pppoe_username || '-')} • ${esc(c.pop_code || c.area || '-')}</div>
                  </td>
                  <td>
                    <span class="badge badge-success" style="font-size:10.5px;">🎁 ${esc(c.free_category || 'Gratis')}</span>
                    <div class="text-muted" style="font-size:11.5px;margin-top:3px;">${esc(c.free_reason || 'Tanpa catatan khusus')}</div>
                  </td>
                  <td>
                    <div style="font-weight:600;">${esc(c.package_name || '-')}</div>
                    <div class="mono text-muted" style="font-size:11px;">${canViewMoney() ? `Subsidi: ${fmtRp(c.package_price)}/bln • ` : ''}${esc(c.odp_code || c.router_name || '-')}</div>
                  </td>
                  <td>
                    ${c.free_until
                      ? `<span class="badge ${expSoon ? 'badge-danger' : 'badge-warning'} mono">📅 s/d ${esc(c.free_until)}</span>`
                      : `<span class="badge badge-info">∞ Permanen</span>`
                    }
                  </td>
                  <td>
                    ${statusBadge(c.status)}
                    <div class="text-muted" style="font-size:11px;margin-top:2px;">${Number(c.is_online) ? '🟢 Online' : '⚪ Offline'}</div>
                  </td>
                  <td class="text-right" style="white-space:nowrap;">
                    <button class="btn btn-ghost btn-sm" onclick="Views.openCustomerDrawer(${c.id})">360°</button>
                    <button class="btn btn-ghost btn-sm" onclick="Views.openFreeModalById(${c.id})">✎ Ubah</button>
                    <button class="btn btn-danger btn-sm" onclick="Views.revokeFreeCustomer(${c.id}, '${escJs(c.full_name)}')">💵 Berbayar</button>
                  </td>
                </tr>
              `;
            }).join('') : `
              <tr>
                <td colspan="6" class="text-muted" style="text-align:center;padding:34px;">
                  <div style="font-size:26px;margin-bottom:6px;">🎁</div>
                  <div style="font-weight:700;color:var(--text-main);margin-bottom:4px;">Belum ada Pelanggan Gratis</div>
                  <div style="font-size:12.5px;">Klik <b>+ Daftar Pelanggan Gratis Baru</b> atau <b>Jadikan Pelanggan Ada → Gratis</b> untuk menambahkan akun barter lahan ODP, karyawan, CSR, atau VIP tanpa tagihan invoice.</div>
                </td>
              </tr>
            `}
          </tbody>
        </table>
      </div>
    </div>
  `;

  const applyFreeFilter = () => {
    renderFreeCustomersInsideCrm(el, {
      q: document.getElementById('freeSearch').value,
      free_category: document.getElementById('freeCatFilter').value,
    });
  };
  document.getElementById('btnFreeFilter').addEventListener('click', applyFreeFilter);
  document.getElementById('freeSearch').addEventListener('keydown', (e) => { if (e.key === 'Enter') applyFreeFilter(); });
  document.getElementById('freeCatFilter').addEventListener('change', applyFreeFilter);
}

async function free_customers(el, filters = null) {
  _custFilters.service_type = 'free';
  return renderFreeCustomersInsideCrm(el, filters);
}

function openFreeModalById(id) {
  const c = _freeCache.find(x => Number(x.id) === Number(id)) || _custCache.find(x => Number(x.id) === Number(id));
  if (c) openSetFreeModal(c);
}

function openSetFreeModal(cust) {
  if (!cust) return;
  const isCurrentlyFree = Number(cust.is_free) === 1;
  const FREE_CATS = ['Barter Lahan / ODP', 'Karyawan / Internal', 'CSR / Rumah Ibadah', 'VIP / Owner', 'Promo / Trial'];
  openModal(isCurrentlyFree ? `🎁 Ubah Pengaturan Gratis — ${cust.full_name}` : `🎁 Jadikan Pelanggan Gratis — ${cust.full_name}`, `
    <form id="setFreeForm">
      <input type="hidden" name="id" value="${cust.id}">
      <input type="hidden" name="is_free" value="1">
      <div style="padding:10px 12px;border-radius:10px;background:rgba(16,185,129,0.09);border:1px solid rgba(16,185,129,0.32);font-size:12px;margin-bottom:12px;">
        <b>Efek Pelanggan Gratis:</b>
        <ul style="margin:4px 0 0;padding-left:18px;line-height:1.55;">
          <li><b>Tidak akan pernah diterbitkan invoice bulanan</b> (baik generate manual maupun Siklus Penagihan Cerdas).</li>
          <li><b>Bebas Auto-Isolir</b> otomatis &amp; jika sedang terisolir langsung diaktifkan kembali.</li>
          <li>Tetap tersinkron penuh di <b>EXRadius</b> &amp; terpantau di <b>NOC / ODP</b>.</li>
        </ul>
      </div>
      <div class="form-group">
        <label class="form-label">Kategori Pelanggan Gratis *</label>
        <select class="input" name="free_category">
          ${FREE_CATS.map(cat => `<option value="${esc(cat)}" ${(cust.free_category || 'Barter Lahan / ODP') === cat ? 'selected' : ''}>${esc(cat)}</option>`).join('')}
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Alasan / Keterangan Kompensasi</label>
        <input class="input" name="free_reason" value="${esc(cust.free_reason || '')}" placeholder="Contoh: Pemilik rumah/listrik ODP-BDG-01 atau Akun Teknisi">
      </div>
      <div class="form-group">
        <label class="form-label">Berlaku Sampai Tanggal (Opsional — Kosongkan = Gratis Permanen)</label>
        <input class="input mono" type="date" name="free_until" value="${esc(cust.free_until || '')}">
        <div class="text-muted" style="font-size:11px;margin-top:3px;">Jika diisi, sistem otomatis mengembalikan ke pelanggan berbayar setelah tanggal tersebut lewat.</div>
      </div>
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-top:14px;">
        <div>
          ${isCurrentlyFree ? `<button type="button" class="btn btn-danger btn-sm" onclick="Views.revokeFreeCustomer(${cust.id}, '${escJs(cust.full_name)}')">💵 Kembalikan Berbayar</button>` : ''}
        </div>
        <div style="display:flex;gap:8px;">
          <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
          <button type="submit" class="btn btn-emerald">🎁 Simpan Status Gratis</button>
        </div>
      </div>
    </form>
  `, 540);
  document.getElementById('setFreeForm').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    try {
      const res = await api('customer_set_free', { method: 'POST', body: Object.fromEntries(new FormData(ev.target).entries()) });
      closeModal();
      closeDrawer();
      toast(res.message, 'success');
      navigate(state.route);
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function openConvertToFreeModal() {
  try {
    const res = await api('customers', { params: { free_only: '0', status: 'all' } });
    const paidList = (res.data.items || []).filter(c => c.status !== 'terminated');
    if (!paidList.length) {
      toast('Semua pelanggan aktif sudah berstatus gratis atau tidak ada pelanggan berbayar.', 'warning');
      return;
    }
    const FREE_CATS = ['Barter Lahan / ODP', 'Karyawan / Internal', 'CSR / Rumah Ibadah', 'VIP / Owner', 'Promo / Trial'];
    openModal('🎁 Jadikan Pelanggan Ada → Pelanggan Gratis', `
      <form id="convertFreeForm">
        <input type="hidden" name="is_free" value="1">
        <div class="form-group">
          <label class="form-label">Pilih Pelanggan Berbayar *</label>
          <select class="input" name="id" required>
            ${paidList.map(c => `<option value="${c.id}">${esc(c.full_name)} (${esc(c.customer_code)}) — ${esc(c.package_name || '-')} • ${esc(c.area || '-')}</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Kategori Gratis *</label>
          <select class="input" name="free_category">
            ${FREE_CATS.map(cat => `<option value="${esc(cat)}">${esc(cat)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Alasan / Catatan Kompensasi</label>
          <input class="input" name="free_reason" placeholder="Contoh: Barter listrik ODP / Keluarga / Masjid">
        </div>
        <div class="form-group">
          <label class="form-label">Berlaku Sampai (Kosong = Gratis Permanen)</label>
          <input class="input mono" type="date" name="free_until">
        </div>
        <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
          <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
          <button type="submit" class="btn btn-emerald">🎁 Tetapkan Sebagai Gratis</button>
        </div>
      </form>
    `, 520);
    document.getElementById('convertFreeForm').addEventListener('submit', async (ev) => {
      ev.preventDefault();
      try {
        const res2 = await api('customer_set_free', { method: 'POST', body: Object.fromEntries(new FormData(ev.target).entries()) });
        closeModal();
        toast(res2.message, 'success');
        const vc = document.getElementById('viewContainer');
        if (vc) customers(vc, { service_type: 'free' });
      } catch (err) { toast(err.message, 'error'); }
    });
  } catch (err) { toast(err.message, 'error'); }
}

async function revokeFreeCustomer(id, name) {
  if (!confirm(`Kembalikan "${name}" menjadi Pelanggan Berbayar (Normal)?\n\nMulai siklus penagihan berikutnya, pelanggan ini akan kembali diterbitkan invoice bulanan.`)) return;
  try {
    const res = await api('customer_set_free', { method: 'POST', body: { id, is_free: 0 } });
    closeModal();
    closeDrawer();
    toast(res.message, 'info');
    navigate(state.route);
  } catch (err) { toast(err.message, 'error'); }
}


function toggleCrmFilterPanel() {
  _crmFilterOpen = !_crmFilterOpen;
  try {
    localStorage.setItem('vizbill_crm_filters_open', _crmFilterOpen ? '1' : '0');
  } catch (_) {}
  const wrap = document.getElementById('crmAdvFilterWrap');
  const btn = document.getElementById('crmFilterToggleBtn');
  if (wrap) wrap.classList.toggle('is-collapsed', !_crmFilterOpen);
  if (btn) {
    const cnt = Number(btn.getAttribute('data-adv-cnt') || 0);
    const cntTxt = cnt > 0 ? ` (${cnt})` : '';
    btn.classList.toggle('is-active', _crmFilterOpen);
    btn.setAttribute('aria-expanded', _crmFilterOpen ? 'true' : 'false');
    btn.textContent = _crmFilterOpen ? `🔍 Filter${cntTxt} ▴` : `🔍 Filter${cntTxt} ▾`;
  }
}

function removeCrmFilterChip(key) {
  if (key === 'online_only' || key === 'unpaid_only' || key === 'free_only' || key === 'q') {
    _custFilters[key] = '';
  } else if (key === 'status' || key === 'area' || key === 'service_type') {
    _custFilters[key] = 'all';
  }
  const vc = document.getElementById('viewContainer');
  if (vc) customers(vc, _custFilters);
}

function resetCrmFilters() {
  _custFilters = { q: '', status: 'all', area: 'all', service_type: 'all', free_only: '', online_only: '', unpaid_only: '' };
  const vc = document.getElementById('viewContainer');
  if (vc) customers(vc, _custFilters);
}

export const exportsMap = {
  customers,
  free_customers,
  openCustomerDrawer,
  openCustomerModal,
  openCustomerModalById,
  setCustomerModeFilter,
  applyCrmTileFilter,
  toggleCrmFilterPanel,
  removeCrmFilterChip,
  resetCrmFilters,
  toggleIsolir,
  openSuspendModal,
  openTerminateModal,
  openSetFreeModal,
  openFreeModalById,
  openConvertToFreeModal,
  revokeFreeCustomer,
  openReplaceOntModal,
};
