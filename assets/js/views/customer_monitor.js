/**
 * VizBill â€” Pelanggan Online & Offline Monitor (PPPoE, Hotspot/Member & Bonus Hotspot)
 */
import { api, fmtRp, esc, escJs, toast, openModal, closeModal, renderExecutiveTiles, getInitials, EXEC_ICONS } from './shared.js?v=10.69';

let _cmTab = 'online';
let _cmMode = 'all';
let _cmFilters = { router_id: 'all', package_id: 'all', odp_id: 'all', area: 'all', low_signal_only: false, q: '' };
let _cmRowsCache = [];
let _cmRefCache = { packages: [], routers: [] };
let _cmAutoRefresh = false;
let _cmTimer = null;

function fmtBytes(b) {
  const n = Number(b || 0);
  if (n <= 0) return '0 B';
  if (n >= 1073741824) return (n / 1073741824).toFixed(2) + ' GB';
  if (n >= 1048576) return (n / 1048576).toFixed(1) + ' MB';
  if (n >= 1024) return Math.round(n / 1024) + ' KB';
  return n + ' B';
}

function clearCustMonitorTimer() {
  if (_cmTimer) {
    clearInterval(_cmTimer);
    _cmTimer = null;
  }
}

function modeBadgeHtml(stype) {
  if (stype === 'hotspot') {
    return '<span class="badge" style="background:rgba(139,92,246,0.14);color:#6d28d9;border:1px solid rgba(139,92,246,0.3);font-size:10px;">ðŸ“¶ HOTSPOT / MEMBER</span>';
  }
  if (stype === 'static') {
    return '<span class="badge badge-warning" style="font-size:10px;">ðŸ¢ STATIC IP / 1:1</span>';
  }
  return '<span class="badge badge-info" style="font-size:10px;">ðŸ”Œ PPPoE FTTH</span>';
}

function opticalBadgeHtml(c) {
  const rx = Number(c.rx_power_dbm || 0);
  if (rx >= -1 || (!c.odp_id && c.service_type === 'hotspot')) return '';
  if (rx <= -25.5) {
    return `<span class="badge badge-danger mono" style="font-size:10px;" title="Redaman kritis">${rx.toFixed(1)} dBm âš </span>`;
  }
  if (rx <= -23.0) {
    return `<span class="badge badge-warning mono" style="font-size:10px;">${rx.toFixed(1)} dBm</span>`;
  }
  return `<span class="badge badge-success mono" style="font-size:10px;">${rx.toFixed(1)} dBm</span>`;
}

export async function customer_monitor(el, forcedTab = null, forcedMode = null) {
  if (forcedTab) _cmTab = forcedTab;
  if (forcedMode) _cmMode = forcedMode;

  const res = await api('customer_monitor', {
    params: {
      tab: _cmTab,
      mode: _cmMode,
      router_id: _cmFilters.router_id,
      package_id: _cmFilters.package_id,
      odp_id: _cmFilters.odp_id,
      area: _cmFilters.area,
      low_signal_only: _cmFilters.low_signal_only ? 1 : 0,
      q: _cmFilters.q,
    },
  });

  const d = res.data || {};
  const s = d.summary || {};
  const cnt = d.counts || {};
  const mc = d.mode_counts || {};
  const rows = d.items || [];
  const alerts = d.smart_alerts || [];
  const routers = d.routers || [];
  const pkgs = d.packages || [];
  const odps = d.odps || [];
  const areas = d.areas || [];
  _cmRowsCache = rows;
  _cmRefCache = { packages: pkgs, routers };

  const sbBadge = document.getElementById('badgeCustomerOnline');
  if (sbBadge) {
    const oc = Number(s.online_count || 0);
    sbBadge.textContent = oc > 0 ? `${oc} ON` : '0';
    sbBadge.style.display = oc > 0 ? 'inline-flex' : 'none';
  }

  clearCustMonitorTimer();
  if (_cmAutoRefresh) {
    _cmTimer = setInterval(() => {
      if (window.App?.state?.route === 'customer_monitor') {
        const vc = document.getElementById('viewContainer');
        if (vc && !document.getElementById('activeModalBackdrop')) {
          customer_monitor(vc);
        }
      } else {
        clearCustMonitorTimer();
      }
    }, 15000);
  }

  const hasFilter = Boolean(
    _cmFilters.router_id !== 'all' || _cmFilters.package_id !== 'all'
    || _cmFilters.odp_id !== 'all' || _cmFilters.area !== 'all'
    || _cmFilters.low_signal_only || _cmFilters.q || _cmMode !== 'all'
  );

  const onlinePct = Number(s.total_active_base || 0) > 0
    ? Math.round((Number(s.online_count || 0) / Number(s.total_active_base || 1)) * 100)
    : 0;

  const totalBase = Math.max(1, Number(s.total_active_base || 0));
  const allBase = Math.max(1, Number(cnt.all || totalBase));
  const cmPct = (n, d = allBase) => Math.max(0, Math.min(100, Math.round((Number(n || 0) / Math.max(1, Number(d))) * 100)));
  const cmActiveTile = _cmFilters.low_signal_only ? 'low_signal' : (_cmMode !== 'all' ? _cmMode : _cmTab);

  const cmTiles = [
    {
      key: 'online', cls: 'crm-tile-teal', icon: EXEC_ICONS.pulse,
      title: 'Pelanggan Online', count: Number(s.online_count || 0), unit: `/ ${Number(s.total_active_base || 0)}`,
      pct: onlinePct, pill: `${onlinePct}% aktif`,
      meta: `RADIUS Live: ${Number(s.online_live_radius || 0)} â€¢ Static: ${Number(s.static_online || 0)}`,
      onclick: "Views.switchCustomerMonitorTab('online')",
    },
    {
      key: 'offline', cls: 'crm-tile-rose', icon: EXEC_ICONS.wifi,
      title: 'Pelanggan Offline', count: Number(s.offline_count || 0), unit: 'Terputus',
      pct: cmPct(s.offline_count, totalBase), pill: `${cmPct(s.offline_count, totalBase)}%`,
      meta: `PPPoE Putus: ${Number(s.pppoe_offline || 0)} â€¢ Hotspot Putus: ${Number(s.hotspot_offline || 0)}`,
      onclick: "Views.switchCustomerMonitorTab('offline')",
    },
    {
      key: 'isolated', cls: 'crm-tile-amber', icon: EXEC_ICONS.shield,
      title: 'Terisolir', count: Number(s.isolated_count || 0), unit: 'Isolir',
      pct: cmPct(s.isolated_count), pill: `${cnt.isolated ?? 0} akun`,
      meta: 'Auto-isolir tagihan & pembatasan MikroTik',
      onclick: "Views.switchCustomerMonitorTab('isolated')",
    },
    {
      key: 'suspended', cls: 'crm-tile-slate', icon: EXEC_ICONS.pause,
      title: 'Cuti & Berhenti', count: Number(s.suspended_count || 0) + Number(s.terminated_count || 0), unit: 'Arsip',
      pct: cmPct(Number(s.suspended_count || 0) + Number(s.terminated_count || 0)), pill: `${Number(s.suspended_count || 0)} cuti`,
      meta: `Cuti: ${Number(s.suspended_count || 0)} â€¢ Stop Permanen: ${Number(s.terminated_count || 0)}`,
      onclick: "Views.switchCustomerMonitorTab('suspended')",
    },
    {
      key: 'pppoe', cls: 'crm-tile-sky', icon: EXEC_ICONS.fiber,
      title: 'PPPoE FTTH', count: Number(mc.pppoe || 0), unit: 'Akun',
      pct: cmPct(s.pppoe_online, Math.max(1, Number(mc.pppoe || 1))), pill: `${Number(s.pppoe_online || 0)} ON`,
      meta: `${Number(s.pppoe_online || 0)} online â€¢ ${Number(s.pppoe_offline || 0)} offline`,
      onclick: "Views.switchCustomerMonitorMode('pppoe')",
    },
    {
      key: 'hotspot', cls: 'crm-tile-emerald', icon: EXEC_ICONS.wifi,
      title: 'Hotspot / Member', count: Number(mc.hotspot || 0), unit: 'Member',
      pct: cmPct(s.hotspot_online, Math.max(1, Number(mc.hotspot || 1))), pill: `${Number(s.hotspot_online || 0)} ON`,
      meta: `${Number(s.hotspot_online || 0)} online â€¢ ${Number(s.hotspot_offline || 0)} offline`,
      onclick: "Views.switchCustomerMonitorMode('hotspot')",
    },
    {
      key: 'bonus_hotspot', cls: 'crm-tile-violet', icon: EXEC_ICONS.gift,
      title: 'Bonus Hotspot', count: Number(s.bonus_hotspot_total || 0), unit: 'User',
      pct: cmPct(s.bonus_hotspot_online, Math.max(1, Number(s.bonus_hotspot_total || 1))), pill: `${Number(s.bonus_hotspot_online || 0)} ON`,
      meta: 'Akun bonus 1-klik sync paket utama',
      onclick: "Views.switchCustomerMonitorMode('bonus_hotspot')",
    },
    {
      key: 'low_signal', cls: 'crm-tile-indigo', icon: EXEC_ICONS.server,
      title: 'Traffic & Redaman', count: Number(s.total_rx_mbps || 0).toFixed(1), unit: 'Mbps â†“',
      pct: cmPct(s.low_signal_count, totalBase), pill: `${Number(s.low_signal_count || 0)} kritis`,
      meta: `â†‘ ${Number(s.total_tx_mbps || 0).toFixed(1)} Mbps â€¢ Klik filter redaman buruk`,
      onclick: "Views.applyCustMonitorSmartFilter('low_signal')",
    },
  ];

  el.innerHTML = `
    <div style="display:flex;flex-direction:column;gap:14px;">
      ${alerts.length ? `
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:10px;">
        ${alerts.map(a => {
          let btnHtml = '';
          if (a.action === 'cleanup_stale') {
            btnHtml = `<button type="button" class="btn btn-danger btn-sm" style="white-space:nowrap;" onclick="Views.cleanupStaleCustomerSessions()">${esc(a.cta)}</button>`;
          } else if (a.action === 'filter_low_signal') {
            btnHtml = `<button type="button" class="btn btn-ghost btn-sm" style="white-space:nowrap;" onclick="Views.applyCustMonitorSmartFilter('low_signal')">${esc(a.cta)}</button>`;
          } else if (a.odp_id) {
            btnHtml = `<button type="button" class="btn btn-danger btn-sm" style="white-space:nowrap;" onclick="Views.applyCustMonitorSmartFilter('odp', ${Number(a.odp_id)})">${esc(a.cta)}</button>`;
          }
          return `
            <div style="padding:11px 14px;border-radius:12px;border:1px solid ${a.level === 'danger' ? 'rgba(244,63,94,0.38)' : 'rgba(245,158,11,0.45)'};background:${a.level === 'danger' ? 'rgba(244,63,94,0.06)' : 'rgba(245,158,11,0.07)'};display:flex;justify-content:space-between;align-items:center;gap:10px;">
              <div>
                <div style="font-weight:700;font-size:12.5px;color:${a.level === 'danger' ? 'var(--rose)' : '#b45309'};">${esc(a.title)}</div>
                <div class="text-secondary" style="font-size:11.5px;margin-top:2px;">${esc(a.detail)}</div>
              </div>
              ${btnHtml}
            </div>`;
        }).join('')}
      </div>` : ''}

      <!-- 8 MINIMAL EXECUTIVE TILES (MATCHING CRM) -->
      ${renderExecutiveTiles(cmTiles, cmActiveTile, 4, 'margin-bottom:0;')}

      <!-- DUAL MODE SWITCHER (ALL / PPPOE / HOTSPOT MEMBER / STATIC / BONUS HOTSPOT) -->
      <div class="card" style="padding:14px 16px;">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
          <div class="segmented-tabs">
            <button type="button" class="segmented-tab ${_cmMode === 'all' ? 'active' : ''}" onclick="Views.switchCustomerMonitorMode('all')">Semua Mode (${mc.all ?? 0})</button>
            <button type="button" class="segmented-tab ${_cmMode === 'pppoe' ? 'active' : ''}" onclick="Views.switchCustomerMonitorMode('pppoe')">PPPoE (${mc.pppoe ?? 0})</button>
            <button type="button" class="segmented-tab ${_cmMode === 'hotspot' ? 'active' : ''}" onclick="Views.switchCustomerMonitorMode('hotspot')">Hotspot (${mc.hotspot ?? 0})</button>
            <button type="button" class="segmented-tab ${_cmMode === 'static' ? 'active' : ''}" onclick="Views.switchCustomerMonitorMode('static')">Static IP (${mc.static ?? 0})</button>
            <button type="button" class="segmented-tab ${_cmMode === 'bonus_hotspot' ? 'active' : ''}" onclick="Views.switchCustomerMonitorMode('bonus_hotspot')">Bonus Hotspot (${mc.bonus_hotspot ?? 0})</button>
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('customers')">ðŸ‘¥ CRM Pelanggan</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('network_hub')">ðŸ›¡ï¸ RADIUS &amp; NOC</button>
          </div>
        </div>

        <div style="display:grid;grid-template-columns:1.4fr 1fr 1fr 1fr 1fr auto;gap:10px;align-items:end;">
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">CARI PELANGGAN / USER / IP / MAC / ONT</label>
            <input id="cmQueryInp" class="input" value="${esc(_cmFilters.q)}" placeholder="ðŸ” Nama, username, IP, MAC, SN ONT, HP..." onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyCustomerMonitorFilters();}">
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">ROUTER / NAS</label>
            <select id="cmRouterSel" class="input" onchange="Views.applyCustomerMonitorFilters()">
              <option value="all">Semua Router</option>
              ${routers.map(r => `<option value="${r.id}" ${String(_cmFilters.router_id) === String(r.id) ? 'selected' : ''}>${esc(r.name)}</option>`).join('')}
            </select>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">PAKET INTERNET</label>
            <select id="cmPkgSel" class="input" onchange="Views.applyCustomerMonitorFilters()">
              <option value="all">Semua Paket</option>
              ${pkgs.map(p => `<option value="${p.id}" ${String(_cmFilters.package_id) === String(p.id) ? 'selected' : ''}>${esc(p.name)}</option>`).join('')}
            </select>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">NODE ODP FTTH</label>
            <select id="cmOdpSel" class="input" onchange="Views.applyCustomerMonitorFilters()">
              <option value="all">Semua ODP</option>
              ${odps.map(o => `<option value="${o.id}" ${String(_cmFilters.odp_id) === String(o.id) ? 'selected' : ''}>${esc(o.name)}</option>`).join('')}
            </select>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">WILAYAH / AREA</label>
            <select id="cmAreaSel" class="input" onchange="Views.applyCustomerMonitorFilters()">
              <option value="all">Semua Area</option>
              ${areas.map(a => `<option value="${esc(a)}" ${_cmFilters.area === a ? 'selected' : ''}>${esc(a)}</option>`).join('')}
            </select>
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <button type="button" class="btn btn-primary" onclick="Views.applyCustomerMonitorFilters()">Filter</button>
            ${hasFilter ? '<button type="button" class="btn btn-ghost" onclick="Views.resetCustomerMonitorFilters()" title="Reset Filter">â†º</button>' : ''}
          </div>
        </div>

        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-top:10px;padding-top:10px;border-top:1px solid var(--border);">
          <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <button type="button" class="btn ${_cmAutoRefresh ? 'btn-emerald' : 'btn-ghost'} btn-sm" onclick="Views.toggleCustomerMonitorAutoRefresh()">
              ${_cmAutoRefresh ? 'ðŸ”„ Auto-Refresh 15d: ON' : 'â¸ Auto-Refresh: OFF'}
            </button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.applyCustomerMonitorFilters()">âŸ³ Refresh Live</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.cleanupStaleCustomerSessions()">ðŸ§¹ Putus Sesi Menggantung</button>
            <label style="display:inline-flex;align-items:center;gap:6px;font-size:12px;cursor:pointer;padding:4px 9px;border-radius:8px;border:1px solid var(--border);background:var(--bg-elevated);">
              <input type="checkbox" id="cmLowSigChk" ${_cmFilters.low_signal_only ? 'checked' : ''} onchange="Views.applyCustomerMonitorFilters()">
              <span>âš  Redaman Buruk (&le; -25.5 dBm)</span>
            </label>
          </div>
          <div class="text-muted mono" style="font-size:11px;">
            Total Data Terdeteksi: <b>${Number(d.total_items || 0)}</b> â€¢ Update: ${esc(String(d.now || '').slice(11, 19))}
          </div>
        </div>
      </div>

      <!-- STATUS TABS + BATCH ACTION BAR + DATA TABLE -->
      <div class="card">
        <div class="card-header" style="align-items:center;flex-wrap:wrap;gap:10px;">
          <div class="segmented-tabs">
            <button type="button" class="segmented-tab ${_cmTab === 'online' ? 'active' : ''}" onclick="Views.switchCustomerMonitorTab('online')">â— Online (${cnt.online ?? 0})</button>
            <button type="button" class="segmented-tab ${_cmTab === 'offline' ? 'active' : ''}" onclick="Views.switchCustomerMonitorTab('offline')">â—‹ Offline (${cnt.offline ?? 0})</button>
            <button type="button" class="segmented-tab ${_cmTab === 'isolated' ? 'active' : ''}" onclick="Views.switchCustomerMonitorTab('isolated')">ðŸ”’ Terisolir (${cnt.isolated ?? 0})</button>
            <button type="button" class="segmented-tab ${_cmTab === 'suspended' ? 'active' : ''}" onclick="Views.switchCustomerMonitorTab('suspended')">â¸ Cuti (${cnt.suspended ?? 0})</button>
            <button type="button" class="segmented-tab ${_cmTab === 'terminated' ? 'active' : ''}" onclick="Views.switchCustomerMonitorTab('terminated')">â›” Stop (${cnt.terminated ?? 0})</button>
            <button type="button" class="segmented-tab ${_cmTab === 'all' ? 'active' : ''}" onclick="Views.switchCustomerMonitorTab('all')">Semua (${cnt.all ?? 0})</button>
          </div>

          <div id="cmBatchBar" style="display:none;align-items:center;gap:6px;flex-wrap:wrap;">
            <span class="mono" style="font-size:11.5px;font-weight:700;"><span id="cmSelCnt">0</span> dipilih:</span>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.runCustomerMonitorBatch('kick')">âš¡ Kick</button>
            <button type="button" class="btn btn-emerald btn-sm" onclick="Views.runCustomerMonitorBatch('connect')">â–¶ Hubungkan</button>
            <button type="button" class="btn btn-ghost btn-sm" style="color:var(--rose);" onclick="Views.runCustomerMonitorBatch('isolate')">ðŸ”’ Isolir</button>
            <button type="button" class="btn btn-ghost btn-sm" style="color:var(--emerald);" onclick="Views.runCustomerMonitorBatch('activate')">âœ… Aktifkan</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.runCustomerMonitorBatch('reset_mac')">ðŸ”“ Reset MAC</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.runCustomerMonitorBatch('sync_radius')">ðŸ”„ Sync RADIUS</button>
          </div>
        </div>

        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                ${rows.length ? '<th style="width:32px;"><input type="checkbox" id="cmChkAll" onchange="Views.toggleSelectAllMonitorCustomers(this.checked)"></th>' : ''}
                <th>PELANGGAN &amp; STATUS</th>
                <th>MODE, KREDENSIAL &amp; BONUS HS</th>
                <th>IP / MAC / ODP &amp; OPTIK</th>
                <th>TRAFFIC LIVE &amp; RIWAYAT SESI</th>
                <th class="text-right">AKSI KONTROL</th>
              </tr>
            </thead>
            <tbody>
              ${rows.length ? rows.map(c => {
                const ls = c.live_state;
                const stBadge = ls === 'online'
                  ? (c.is_live_radius ? '<span class="badge badge-success">â— ONLINE (RADIUS Live)</span>' : '<span class="badge badge-success">â— ONLINE</span>')
                  : (ls === 'offline' ? '<span class="badge badge-danger">â—‹ OFFLINE (Aktif Putus)</span>'
                  : (ls === 'isolated' ? '<span class="badge badge-warning">ðŸ”’ TERISOLIR</span>'
                  : (ls === 'suspended' ? '<span class="badge badge-muted">â¸ï¸ CUTI / SUSPEND</span>'
                  : '<span class="badge badge-danger">ðŸ›‘ STOP PERMANEN</span>')));
                const credCopy = `User: ${c.pppoe_username || '-'} | Pass: ${c.pppoe_password || '-'}`;
                const bCredCopy = c.has_bonus_hotspot ? `User: ${c.bonus_hotspot_username} | Pass: ${c.bonus_hotspot_password || '-'}` : '';
                return `
                  <tr>
                    <td><input type="checkbox" class="cm-row-chk" value="${c.id}" onchange="Views.updateCustomerMonitorSelection()"></td>
                    <td>
                      <div style="display:flex;align-items:flex-start;gap:10px;">
                        <span class="crm-avatar" style="margin-top:2px;">${esc(getInitials(c.full_name))}</span>
                        <div style="min-width:0;">
                          <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                            <b style="font-size:13px;color:var(--text-primary);cursor:pointer;" onclick="Views.openCustomerMonitorDetail(${c.id})">${esc(c.full_name)}</b>
                            ${c.is_free ? '<span class="badge badge-success" style="font-size:9.5px;">GRATIS</span>' : ''}
                            ${c.has_stale_session ? '<span class="badge badge-danger" style="font-size:9.5px;">âš  SESI MENGGANTUNG</span>' : ''}
                          </div>
                          <div style="margin-top:4px;display:flex;gap:5px;flex-wrap:wrap;align-items:center;">
                            ${stBadge}
                            ${c.is_overdue_online ? `<span class="badge badge-warning" style="font-size:9.5px;" title="Tagihan jatuh tempo">${c.unpaid_cnt} Inv (${fmtRp(c.unpaid_amt)})</span>` : ''}
                          </div>
                          <div class="text-muted" style="font-size:10.5px;margin-top:3px;">
                            <span class="mono">${esc(c.customer_code)}</span>${c.area ? ` â€¢ ${esc(c.area)}` : ''}${c.pop_code ? ` (${esc(c.pop_code)})` : ''}
                          </div>
                          ${c.suspend_reason && (ls === 'suspended' || ls === 'terminated') ? `<div style="font-size:10.5px;color:var(--rose);margin-top:2px;">Alasan: ${esc(c.suspend_reason)}</div>` : ''}
                        </div>
                      </div>
                    </td>
                    <td>
                      <div style="display:flex;align-items:center;gap:5px;flex-wrap:wrap;">
                        ${modeBadgeHtml(c.service_type)}
                        <b class="mono" style="font-size:12px;color:var(--accent);">${esc(c.pppoe_username || '-')}</b>
                        ${c.pppoe_username ? `<button type="button" class="btn btn-ghost btn-sm" style="padding:0 5px;font-size:10px;" onclick="Views.copyCode('${escJs(credCopy)}')" title="Salin User/Pass">ðŸ“‹</button>` : ''}
                      </div>
                      <div style="font-weight:600;font-size:11.5px;margin-top:3px;">${esc(c.package_name || c.mikrotik_profile || '-')}</div>
                      <div class="mono text-muted" style="font-size:10.5px;">Speed: ${esc(c.eff_rate_limit)}</div>
                      ${c.has_bonus_hotspot ? `
                        <div style="margin-top:5px;padding:4px 7px;border-radius:7px;background:rgba(16,185,129,0.07);border:1px dashed rgba(16,185,129,0.35);font-size:10.5px;">
                          <div style="display:flex;align-items:center;justify-content:space-between;gap:5px;">
                            <span>ðŸŽ Bonus HS: <b class="mono">${esc(c.bonus_hotspot_username)}</b></span>
                            <span class="badge ${c.bonus_is_online ? 'badge-success' : 'badge-muted'}" style="font-size:9px;padding:1px 5px;">${c.bonus_is_online ? 'LIVE' : 'OFF'}</span>
                          </div>
                          <div class="mono text-muted" style="font-size:9.5px;margin-top:2px;display:flex;justify-content:space-between;align-items:center;">
                            <span>${c.bonus_active_ip ? `IP: ${esc(c.bonus_active_ip)}` : 'Belum login'}</span>
                            <span style="display:inline-flex;gap:3px;">
                              <button type="button" class="btn btn-ghost btn-sm" style="padding:0 4px;font-size:9.5px;" onclick="Views.copyCode('${escJs(bCredCopy)}')" title="Salin Bonus Hotspot">ðŸ“‹</button>
                              ${c.bonus_is_online
                                ? `<button type="button" class="btn btn-ghost btn-sm" style="padding:0 4px;font-size:9.5px;color:var(--rose);" onclick="Views.kickCustomerNow(${c.id}, '${escJs(c.bonus_hotspot_username)}', 'bonus')" title="Kick Sesi Bonus Hotspot">âš¡</button>`
                                : (ls !== 'isolated' && ls !== 'suspended' && ls !== 'terminated' ? `<button type="button" class="btn btn-ghost btn-sm" style="padding:0 4px;font-size:9.5px;color:var(--emerald);" onclick="Views.connectCustomerNow(${c.id}, 'bonus')" title="Simulasi Konek Bonus Hotspot">â–¶</button>` : '')}
                            </span>
                          </div>
                        </div>` : ''}
                    </td>
                    <td>
                      <div class="mono" style="font-size:11.5px;display:flex;align-items:center;gap:5px;flex-wrap:wrap;">
                        <span>IP: <b>${esc(c.active_ip || '-')}</b></span>
                        ${c.active_ip ? `<button type="button" class="btn btn-ghost btn-sm" style="padding:1px 6px;font-size:10px;color:var(--accent);" onclick="Views.openRemoteOntByIp('${escJs(c.active_ip)}', ${c.id}, ${Number(c.ont_mgmt_port || 80) || 80}, '${escJs(c.ont_mgmt_scheme || 'http')}', '${escJs(c.router_id || '')}')" title="Remote ONT via IP">ðŸŒ Remote</button>` : ''}
                      </div>
                      <div style="display:flex;align-items:center;gap:4px;margin-top:2px;">
                        <span class="mono text-muted" style="font-size:11px;">MAC: ${esc(c.active_mac || '-')}</span>
                        ${c.active_mac ? `<button type="button" class="btn btn-ghost btn-sm" style="padding:0 5px;font-size:10px;" onclick="Views.resetCustomerMacNow(${c.id}, '${escJs(c.full_name)}')" title="Reset MAC Binding">ðŸ”“</button>` : ''}
                      </div>
                      <div class="text-muted" style="font-size:10.5px;margin-top:3px;">
                        NAS: <b>${esc(c.router_name || c.active_nas || '-')}</b>${c.odp_code ? ` â€¢ ${esc(c.odp_code)} #${c.odp_port || 0}` : ''}
                      </div>
                      <div style="margin-top:3px;display:flex;gap:5px;align-items:center;flex-wrap:wrap;">
                        ${opticalBadgeHtml(c)}
                        ${c.ont_name ? `<span class="text-muted" style="font-size:10px;">${esc(c.ont_name)}</span>` : ''}
                      </div>
                    </td>
                    <td>
                      ${ls === 'online'
                        ? `<div class="mono" style="font-weight:700;font-size:12px;color:var(--emerald);">â†“ ${Number(c.current_rx_mbps || 0).toFixed(1)} <span style="font-weight:500;">Mbps</span> â€¢ <span style="color:var(--accent);">â†‘ ${Number(c.current_tx_mbps || 0).toFixed(1)} Mbps</span></div>`
                        : `<div class="mono text-muted" style="font-size:11.5px;">0.0 Mbps (Tidak Aktif)</div>`}
                      <div class="mono text-muted" style="font-size:10.5px;margin-top:2px;">
                        Total Data: â†“ ${fmtBytes(c.tx_bytes)} / â†‘ ${fmtBytes(c.rx_bytes)}
                      </div>
                      <div class="text-muted" style="font-size:10px;margin-top:2px;">
                        ${ls === 'online'
                          ? (c.session_start_at ? `Login: ${esc(String(c.session_start_at).slice(0, 16))}` : 'Sesi aktif')
                          : (c.last_stop_at ? `Putus: ${esc(String(c.last_stop_at).slice(0, 16))}` : 'Belum ada riwayat sesi')}
                        ${Number(c.total_sessions || 0) > 0 ? ` â€¢ ${c.total_sessions}x` : ''}
                      </div>
                      ${c.terminate_cause && ls !== 'online' ? `<div class="text-muted" style="font-size:10px;">Info: ${esc(c.terminate_cause)}</div>` : ''}
                    </td>
                    <td class="text-right" style="white-space:nowrap;">
                      <div style="display:inline-flex;gap:5px;flex-wrap:wrap;justify-content:flex-end;">
                        ${ls === 'online' ? `<button type="button" class="btn btn-ghost btn-sm" style="color:var(--rose);border-color:rgba(244,63,94,0.35);" onclick="Views.kickCustomerNow(${c.id}, '${escJs(c.full_name)}', '${c.has_bonus_hotspot ? 'both' : 'main'}')" title="Putus Sesi / CoA PoD Disconnect">âš¡ Kick</button>` : ''}
                        ${ls === 'offline' ? `<button type="button" class="btn btn-emerald btn-sm" onclick="Views.connectCustomerNow(${c.id}, 'main')" title="Hubungkan / Sync Sesi Pelanggan">â–¶ Online</button>` : ''}
                        ${(ls === 'isolated' || ls === 'suspended' || ls === 'terminated') ? `<button type="button" class="btn btn-emerald btn-sm" onclick="Views.activateCustomerMonitorNow(${c.id}, '${escJs(c.full_name)}')">âœ… Aktifkan</button>` : ''}
                        ${c.has_stale_session && ls !== 'online' ? `<button type="button" class="btn btn-danger btn-sm" onclick="Views.kickCustomerNow(${c.id}, '${escJs(c.full_name)}', 'both')" title="Putus Paksa Sesi Menggantung">ðŸ§¹ Kick Paksa</button>` : ''}
                        ${(ls === 'online' || ls === 'offline') ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.openCustomerServiceModal(${c.id})" title="Ubah Mode / Paket / Speed CoA / Bonus Hotspot">ðŸŽšï¸ Edit</button>` : ''}
                        ${(ls === 'online' || ls === 'offline') ? `<button type="button" class="btn btn-ghost btn-sm" style="color:#b45309;" onclick="Views.openCustomerMonitorIsolateModal(${c.id}, '${escJs(c.full_name)}')" title="Isolir Pelanggan">ðŸ”’ Isolir</button>` : ''}
                        ${(ls === 'online' || ls === 'offline') ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.openCustomerMonitorSuspendModal(${c.id}, '${escJs(c.full_name)}')" title="Cuti / Stop Sementara">â¸ï¸</button>` : ''}
                        <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openCustomerMonitorDetail(${c.id})" title="Detail Sesi radacct, Atribut FreeRADIUS &amp; Log Auth">ðŸ”</button>
                      </div>
                    </td>
                  </tr>`;
              }).join('') : `<tr><td colspan="6" class="text-center text-muted" style="padding:40px;">Tidak ada pelanggan pada tab <b>${esc(_cmTab.toUpperCase())}</b> dengan mode/filter aktif.</td></tr>`}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  `;
}

function switchCustomerMonitorTab(tab) {
  _cmTab = tab;
  const vc = document.getElementById('viewContainer');
  if (vc) customer_monitor(vc);
}

function switchCustomerMonitorMode(mode) {
  _cmMode = mode;
  const vc = document.getElementById('viewContainer');
  if (vc) customer_monitor(vc);
}

function applyCustomerMonitorFilters() {
  _cmFilters = {
    q: (document.getElementById('cmQueryInp')?.value || '').trim(),
    router_id: document.getElementById('cmRouterSel')?.value || 'all',
    package_id: document.getElementById('cmPkgSel')?.value || 'all',
    odp_id: document.getElementById('cmOdpSel')?.value || 'all',
    area: document.getElementById('cmAreaSel')?.value || 'all',
    low_signal_only: Boolean(document.getElementById('cmLowSigChk')?.checked),
  };
  const vc = document.getElementById('viewContainer');
  if (vc) customer_monitor(vc);
}

function applyCustMonitorSmartFilter(kind, val = null) {
  if (kind === 'low_signal') {
    _cmFilters.low_signal_only = true;
    _cmTab = 'all';
  } else if (kind === 'odp' && val) {
    _cmFilters.odp_id = String(val);
    _cmTab = 'offline';
  }
  const vc = document.getElementById('viewContainer');
  if (vc) customer_monitor(vc);
}

function resetCustomerMonitorFilters() {
  _cmMode = 'all';
  _cmFilters = { router_id: 'all', package_id: 'all', odp_id: 'all', area: 'all', low_signal_only: false, q: '' };
  const vc = document.getElementById('viewContainer');
  if (vc) customer_monitor(vc);
}

function toggleCustomerMonitorAutoRefresh() {
  _cmAutoRefresh = !_cmAutoRefresh;
  const vc = document.getElementById('viewContainer');
  if (vc) customer_monitor(vc);
}

function toggleSelectAllMonitorCustomers(checked) {
  document.querySelectorAll('.cm-row-chk').forEach(cb => { cb.checked = checked; });
  updateCustomerMonitorSelection();
}

function updateCustomerMonitorSelection() {
  const checked = [...document.querySelectorAll('.cm-row-chk:checked')];
  const bar = document.getElementById('cmBatchBar');
  const cnt = document.getElementById('cmSelCnt');
  if (cnt) cnt.textContent = String(checked.length);
  if (bar) bar.style.display = checked.length > 0 ? 'inline-flex' : 'none';
}

async function runCustomerMonitorBatch(action) {
  const ids = [...document.querySelectorAll('.cm-row-chk:checked')].map(cb => Number(cb.value)).filter(Boolean);
  if (!ids.length) return;
  let reason = '';
  if (action === 'isolate' || action === 'suspend') {
    reason = prompt(`Masukkan alasan ${action === 'isolate' ? 'isolir' : 'cuti/suspend'} untuk ${ids.length} pelanggan:`, action === 'isolate' ? 'Isolir massal dari Monitor' : 'Suspend massal admin') || '';
    if (!reason) return;
  } else if (!confirm(`Jalankan aksi "${action.toUpperCase()}" pada ${ids.length} pelanggan terpilih?`)) {
    return;
  }
  try {
    const res = await api('customer_monitor_batch', { method: 'POST', body: { ids, action, reason } });
    toast(res.message, 'success');
    const vc = document.getElementById('viewContainer');
    if (vc) customer_monitor(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function kickCustomerNow(id, label, target = 'main') {
  const targetTxt = target === 'bonus' ? 'User Bonus Hotspot' : (target === 'both' ? 'Sesi Utama + Bonus Hotspot' : 'Sesi Pelanggan');
  if (!confirm(`Putus paksa ${targetTxt} "${label}" via RADIUS CoA PoD & MikroTik?\n\nPelanggan masih berstatus aktif dan akan login ulang otomatis bila modem menyala.`)) return;
  try {
    const res = await api('customer_monitor_kick', { method: 'POST', body: { id, target } });
    toast(res.message, 'warning');
    const vc = document.getElementById('viewContainer');
    if (vc) customer_monitor(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function connectCustomerNow(id, target = 'main') {
  try {
    const res = await api('customer_monitor_connect', { method: 'POST', body: { id, target } });
    toast(res.message, 'success');
    const vc = document.getElementById('viewContainer');
    if (vc) customer_monitor(vc, 'online');
  } catch (err) { toast(err.message, 'error'); }
}

async function activateCustomerMonitorNow(id, name) {
  if (!confirm(`Aktifkan kembali layanan & sinkronkan FreeRADIUS untuk "${name}"?`)) return;
  try {
    const res = await api('customer_monitor_activate', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const vc = document.getElementById('viewContainer');
    if (vc) customer_monitor(vc, 'online');
  } catch (err) { toast(err.message, 'error'); }
}

async function resetCustomerMacNow(id, name) {
  if (!confirm(`Reset MAC Address binding untuk "${name}"?\n\nRouter/Perangkat baru pelanggan akan diizinkan login tanpa terblokir MAC lama.`)) return;
  try {
    const res = await api('customer_monitor_reset_mac', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const vc = document.getElementById('viewContainer');
    if (vc) customer_monitor(vc);
  } catch (err) { toast(err.message, 'error'); }
}

function openCustomerMonitorIsolateModal(id, name) {
  openModal(`ðŸ”’ Isolir Pelanggan â€” ${esc(name)}`, `
    <form id="cmIsoForm">
      <input type="hidden" name="id" value="${id}">
      <div style="padding:10px 12px;border-radius:10px;background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.35);margin-bottom:12px;font-size:12.5px;">
        Akun utama <b>dan</b> Bonus Hotspot (jika aktif) akan langsung dipindahkan ke profil <b>ISOLIR-EXPIRED</b> dan diputus melalui CoA PoD.
      </div>
      <div class="form-group">
        <label class="form-label">Alasan Isolir *</label>
        <input class="input" name="reason" required value="Tunggakan melewati jatuh tempo">
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-danger">ðŸ”’ Isolir &amp; Putus Sekarang</button>
      </div>
    </form>
  `, 460);
  document.getElementById('cmIsoForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.id = Number(body.id);
    try {
      const res = await api('customer_monitor_isolate', { method: 'POST', body });
      closeModal();
      toast(res.message, 'warning');
      const vc = document.getElementById('viewContainer');
      if (vc) customer_monitor(vc);
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openCustomerMonitorSuspendModal(id, name) {
  openModal(`â¸ï¸ Cuti / Stop Sementara â€” ${esc(name)}`, `
    <form id="cmSuspForm">
      <input type="hidden" name="id" value="${id}">
      <div style="padding:10px 12px;border-radius:10px;background:rgba(244,63,94,0.07);border:1px solid rgba(244,63,94,0.28);margin-bottom:12px;font-size:12.5px;">
        Autentikasi FreeRADIUS akan diset ke <code class="mono">Auth-Type := Reject</code> dan sesi aktif diputus hingga diaktifkan kembali.
      </div>
      <div class="form-group">
        <label class="form-label">Alasan Cuti / Suspend *</label>
        <input class="input" name="reason" required value="Cuti sementara atas permintaan pelanggan">
      </div>
      <div class="form-group">
        <label class="form-label">Rencana Aktif Kembali (Opsional)</label>
        <input type="date" class="input" name="resume_date">
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-danger">â¸ï¸ Suspend Sekarang</button>
      </div>
    </form>
  `, 460);
  document.getElementById('cmSuspForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.id = Number(body.id);
    try {
      const res = await api('customer_monitor_suspend', { method: 'POST', body });
      closeModal();
      toast(res.message, 'warning');
      const vc = document.getElementById('viewContainer');
      if (vc) customer_monitor(vc);
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function openCustomerServiceModal(id) {
  const c = _cmRowsCache.find(x => Number(x.id) === Number(id));
  if (!c) return;
  let allPkgs = window.App?.state?.cache?.packages || [];
  let allRouters = window.App?.state?.cache?.routers || [];
  if (!allPkgs.length) {
    try {
      const pRes = await api('packages');
      allPkgs = pRes.data || [];
    } catch (_) { allPkgs = _cmRefCache.packages || []; }
  }
  if (!allRouters.length) {
    allRouters = _cmRefCache.routers || [];
  }

  openModal(`ðŸŽšï¸ Kontrol Layanan, Paket &amp; CoA â€” ${esc(c.full_name)}`, `
    <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12px;">
      Username: <b class="mono">${esc(c.pppoe_username || '-')}</b> â€¢ Mode: <b>${esc(String(c.service_type || 'pppoe').toUpperCase())}</b> â€¢ IP: <span class="mono">${esc(c.active_ip || '-')}</span>
    </div>
    <form id="cmSvcForm">
      <input type="hidden" name="id" value="${c.id}">
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Mode Layanan</label>
          <select class="input" name="service_type">
            <option value="pppoe" ${c.service_type === 'pppoe' ? 'selected' : ''}>ðŸ”Œ PPPoE (FTTH)</option>
            <option value="hotspot" ${c.service_type === 'hotspot' ? 'selected' : ''}>ðŸ“¶ Hotspot / Member WiFi</option>
            <option value="static" ${c.service_type === 'static' ? 'selected' : ''}>ðŸ¢ Dedicated / Static IP</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Paket Internet</label>
          <select class="input" name="package_id">
            ${allPkgs.map(p => `<option value="${p.id}" ${Number(p.id) === Number(c.package_id) ? 'selected' : ''}>${esc(p.name)} (${esc(p.mikrotik_profile || '-')})</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Router / NAS</label>
          <select class="input" name="router_id">
            <option value="">-- Tidak Diubah --</option>
            ${allRouters.map(r => `<option value="${r.id}" ${Number(r.id) === Number(c.router_id) ? 'selected' : ''}>${esc(r.name)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Ganti Password (Kosong = Tetap)</label>
          <input class="input mono" name="pppoe_password" placeholder="Min. 4 karakter">
        </div>
        <div class="form-group">
          <label class="form-label">IP Static (Opsional)</label>
          <input class="input mono" name="static_ip" value="${esc(c.static_ip || '')}" placeholder="Contoh: 103.145.20.12">
        </div>
        <div class="form-group">
          <label class="form-label">MAC Address Binding</label>
          <input class="input mono" name="mac_address" value="${esc(c.mac_address || '')}" placeholder="AA:BB:CC:11:22:33">
        </div>
        <div class="form-group full">
          <label class="form-label">Override Speed Limit Live via CoA (Mikrotik-Rate-Limit)</label>
          <input class="input mono" name="coa_rate_limit" placeholder="Contoh: 20M/50M (Kosong = pakai profil paket)">
        </div>
        <div class="form-group full" style="padding:10px 12px;border-radius:10px;border:1px solid var(--border);background:var(--bg-elevated);">
          <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:700;font-size:12.5px;">
            <input type="checkbox" name="bonus_hotspot_enabled" value="1" ${c.bonus_hotspot_enabled ? 'checked' : ''} onchange="document.getElementById('cmBonusFields').style.display=this.checked?'grid':'none'">
            <span>ðŸŽ Aktifkan Bonus 1 User Hotspot (Auto-Sync Status Isolir)</span>
          </label>
          <div id="cmBonusFields" class="form-grid" style="margin-top:10px;display:${c.bonus_hotspot_enabled ? 'grid' : 'none'};">
            <div class="form-group" style="margin:0;">
              <label class="form-label">Username Bonus Hotspot</label>
              <input class="input mono" name="bonus_hotspot_username" value="${esc(c.bonus_hotspot_username || '')}" placeholder="Auto jika kosong">
            </div>
            <div class="form-group" style="margin:0;">
              <label class="form-label">Password Bonus Hotspot</label>
              <input class="input mono" name="bonus_hotspot_password" value="${esc(c.bonus_hotspot_password || '')}" placeholder="Auto jika kosong">
            </div>
          </div>
        </div>
        <label class="form-group full" style="display:flex;align-items:center;gap:8px;cursor:pointer;">
          <input type="checkbox" name="kick_after" value="1">
          <span>âš¡ Kick / Putus sesi lama setelah simpan agar profil baru langsung berlaku</span>
        </label>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">âœ“ Simpan &amp; Sync FreeRADIUS</button>
      </div>
    </form>
  `, 580);

  document.getElementById('cmSvcForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    body.id = Number(body.id);
    body.package_id = Number(body.package_id || 0);
    if (!body.router_id) delete body.router_id;
    else body.router_id = Number(body.router_id);
    body.bonus_hotspot_enabled = fd.has('bonus_hotspot_enabled') ? 1 : 0;
    body.kick_after = fd.has('kick_after') ? 1 : 0;
    try {
      const res = await api('customer_monitor_update', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const vc = document.getElementById('viewContainer');
      if (vc) customer_monitor(vc);
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function cleanupStaleCustomerSessions() {
  try {
    const res = await api('customer_monitor_cleanup_stale', { method: 'POST', body: {} });
    toast(res.message, 'success');
    const vc = document.getElementById('viewContainer');
    if (vc) customer_monitor(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function openCustomerMonitorDetail(id) {
  try {
    const res = await api('customer_monitor_detail', { params: { id } });
    const d = res.data || {};
    const c = d.customer || {};
    const sessions = d.sessions || [];
    const logs = d.auth_logs || [];
    const rc = d.radcheck || [];
    const rr = d.radreply || [];
    const rg = d.radusergroup || [];
    const invs = d.unpaid_invoices || [];

    openModal(`ðŸ” Detail Sesi &amp; FreeRADIUS â€” ${esc(c.full_name)}`, `
      <div style="padding:11px 13px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12px;">
        <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px;">
          <div>
            <b>${esc(c.full_name)}</b> (<span class="mono">${esc(c.customer_code)}</span>)
            â€¢ ${modeBadgeHtml(c.service_type)}
          </div>
          <div>Status: <b>${esc(String(c.status || '').toUpperCase())}</b></div>
        </div>
        <div class="text-muted" style="margin-top:5px;">
          User: <code class="mono">${esc(c.pppoe_username || '-')}</code>
          ${c.bonus_hotspot_enabled && c.bonus_hotspot_username ? ` â€¢ Bonus HS: <code class="mono">${esc(c.bonus_hotspot_username)}</code>` : ''}
          â€¢ Paket: <b>${esc(c.package_name || c.mikrotik_profile || '-')}</b>
          â€¢ NAS: <b>${esc(c.router_name || '-')}</b>
          ${c.odp_code ? ` â€¢ ODP: <b>${esc(c.odp_code)} #${c.odp_port || 0}</b>` : ''}
        </div>
      </div>

      ${invs.length ? `
      <div style="padding:9px 12px;border-radius:10px;background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.35);margin-bottom:12px;font-size:11.5px;">
        <b>Tagihan Belum Lunas (${invs.length}):</b>
        ${invs.map(i => `<span class="mono" style="margin-left:6px;">${esc(i.invoice_no)} (JT ${esc(i.due_date)}: ${fmtRp(Number(i.total_amount) - Number(i.paid_amount))})</span>`).join(' â€¢ ')}
      </div>` : ''}

      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:10px;margin-bottom:12px;">
        <div style="padding:9px 11px;border-radius:10px;border:1px solid var(--border);font-size:11px;">
          <div style="font-weight:700;margin-bottom:4px;">Group FreeRADIUS (radusergroup)</div>
          ${rg.length ? rg.map(g => `<div class="mono">${esc(g.username)} â†’ <b>${esc(g.groupname)}</b></div>`).join('') : '<div class="text-muted">Belum terdaftar di radusergroup</div>'}
        </div>
        <div style="padding:9px 11px;border-radius:10px;border:1px solid var(--border);font-size:11px;">
          <div style="font-weight:700;margin-bottom:4px;">Atribut Check/Reply (${rc.length + rr.length})</div>
          ${rc.slice(0, 4).map(a => `<div class="mono">${esc(a.attribute)} ${esc(a.op)} ${a.attribute === 'Cleartext-Password' ? 'â€¢â€¢â€¢â€¢â€¢â€¢' : esc(a.value)}</div>`).join('')}
          ${rr.slice(0, 4).map(a => `<div class="mono" style="color:var(--accent);">${esc(a.attribute)} ${esc(a.op)} ${esc(a.value)}</div>`).join('')}
        </div>
      </div>

      <h4 style="margin:6px 0;">Riwayat Sesi Accounting (radacct Utama &amp; Bonus â€¢ ${sessions.length})</h4>
      <div class="table-wrap" style="max-height:210px;overflow:auto;margin-bottom:12px;">
        <table class="data-table" style="font-size:11.5px;">
          <thead><tr><th>Akun</th><th>Mulai</th><th>Berhenti</th><th>IP / MAC</th><th>Traffic</th><th>Info Putus</th></tr></thead>
          <tbody>
            ${sessions.length ? sessions.map(s => `
              <tr>
                <td class="mono"><b>${esc(s.username)}</b><div class="text-muted">${esc(s.framedprotocol || '-')}</div></td>
                <td class="mono">${esc(s.acctstarttime || '-')}</td>
                <td class="mono">${s.acctstoptime ? esc(s.acctstoptime) : '<span class="badge badge-success">ONLINE</span>'}</td>
                <td class="mono">${esc(s.framedipaddress || '-')}<div class="text-muted">${esc(s.callingstationid || '-')}</div></td>
                <td class="mono">â†“ ${fmtBytes(s.acctoutputoctets)} / â†‘ ${fmtBytes(s.acctinputoctets)}</td>
                <td>${esc(s.acctterminatecause || '-')}</td>
              </tr>
            `).join('') : '<tr><td colspan="6" class="text-center text-muted">Belum ada catatan sesi radacct.</td></tr>'}
          </tbody>
        </table>
      </div>

      <h4 style="margin:6px 0;">Log Autentikasi &amp; CoA Terakhir (radpostauth â€¢ ${logs.length})</h4>
      <div style="max-height:130px;overflow:auto;">
        ${logs.length ? logs.map(l => `<div class="mono" style="font-size:11px;padding:4px 0;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;gap:8px;"><span>${esc(l.authdate)} â€¢ ${esc(l.username)}</span><span class="badge ${l.reply === 'Access-Accept' ? 'badge-success' : 'badge-danger'}">${esc(l.reply)}</span></div>`).join('') : '<div class="text-muted" style="font-size:11.5px;">Belum ada log radpostauth.</div>'}
      </div>
    `, 740);
  } catch (err) { toast(err.message, 'error'); }
}

export const exportsMap = {
  customer_monitor,
  switchCustomerMonitorTab,
  switchCustomerMonitorMode,
  applyCustomerMonitorFilters,
  applyCustMonitorSmartFilter,
  resetCustomerMonitorFilters,
  toggleCustomerMonitorAutoRefresh,
  toggleSelectAllMonitorCustomers,
  updateCustomerMonitorSelection,
  runCustomerMonitorBatch,
  kickCustomerNow,
  connectCustomerNow,
  activateCustomerMonitorNow,
  resetCustomerMacNow,
  openCustomerMonitorIsolateModal,
  openCustomerMonitorSuspendModal,
  openCustomerServiceModal,
  cleanupStaleCustomerSessions,
  openCustomerMonitorDetail,
};
