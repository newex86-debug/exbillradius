import { api, fmtRp, esc, escJs, statusBadge, opticalBadge, toast, openModal, closeModal, openDrawer, closeDrawer, navigate, state, copyCode } from './shared.js?v=11.86';

// =========================================================================
// 6. MIKROTIK & NOC LIVE MONITOR
// =========================================================================
let _nocSessSearch = '';
let _nocSessStatus = 'all';

async function noc(el) {
  const res = await api('noc');
  const tel = res.data.telemetry;
  const sessions = res.data.sessions || [];
  state.cache.routers = tel.routers || [];

  const renderSessionRows = () => {
    const q = _nocSessSearch.trim().toLowerCase();
    const filtered = sessions.filter(s => {
      if (_nocSessStatus === 'online' && !Number(s.is_online)) return false;
      if (_nocSessStatus === 'offline' && (Number(s.is_online) || s.status === 'isolated' || s.status === 'suspended')) return false;
      if (_nocSessStatus === 'isolated' && s.status !== 'isolated' && s.status !== 'suspended') return false;
      if (!q) return true;
      const hay = `${s.full_name || ''} ${s.pppoe_username || ''} ${s.mac_address || ''} ${s.router_name || ''} ${s.mikrotik_profile || ''} ${s.odp_code || ''}`.toLowerCase();
      return hay.includes(q);
    });
    if (!filtered.length) {
      return `<tr><td colspan="6" class="text-center text-muted" style="padding:26px;">Tidak ada sesi yang cocok dengan filter aktif.</td></tr>`;
    }
    return filtered.map(s => `
      <tr>
        <td>
          <div style="font-weight:700;cursor:pointer;" onclick="Views.openCustomerDrawer(${s.id})">${esc(s.full_name)}</div>
          <div class="mono text-muted" style="font-size:11.5px;">${esc(s.pppoe_username || '-')}${s.mac_address ? ' • ' + esc(s.mac_address) : ''}</div>
        </td>
        <td>
          <div style="font-size:12.5px;">${esc(s.router_name || '-')}</div>
          <div class="mono text-muted" style="font-size:11px;">${esc(s.mikrotik_profile || '-')} • ${esc(s.odp_code || '-')}</div>
        </td>
        <td>${s.service_type === 'hotspot' ? '<span class="badge badge-muted">WiFi</span>' : opticalBadge(s.rx_power_dbm)}</td>
        <td class="mono" style="font-size:12px;">
          <span style="color:var(--accent);">↓ ${s.current_rx_mbps}M</span> / <span style="color:var(--purple);">↑ ${s.current_tx_mbps}M</span>
        </td>
        <td>${Number(s.is_online) ? statusBadge('online') : statusBadge(s.status === 'isolated' ? 'isolated' : (s.status === 'suspended' ? 'suspended' : 'offline'))}</td>
        <td class="text-right" style="white-space:nowrap;">
          ${Number(s.is_online)
            ? `<button class="btn btn-danger btn-sm" onclick="Views.sessionAction(${s.id}, 'kick')">Kick</button>`
            : (s.status === 'active'
                ? `<button class="btn btn-emerald btn-sm" onclick="Views.sessionAction(${s.id}, 'reconnect')">Reconnect</button>`
                : `<button class="btn btn-ghost btn-sm" onclick="Views.openCustomerDrawer(${s.id})">Detail</button>`)
          }
        </td>
      </tr>
    `).join('');
  };

  el.innerHTML = `
    <div class="toolbar">
      <div style="display:flex;gap:12px;flex-wrap:wrap;">
        <span class="badge badge-info mono" id="nocTotalRxBadge">Total RX: ${Number(tel.total_rx_mbps || 0).toFixed(2)} Mbps</span>
        <span class="badge badge-purple mono" id="nocTotalTxBadge">Total TX: ${Number(tel.total_tx_mbps || 0).toFixed(2)} Mbps</span>
        <span class="badge badge-success" id="nocOnlineSessionsBadge">${sessions.filter(s => Number(s.is_online)).length} Sesi Online</span>
      </div>
    </div>

    <div class="grid-3">
      ${(tel.routers || []).length ? (tel.routers || []).map(r => `
        <div class="card" style="display:flex;flex-direction:column;">
          <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;margin-bottom:10px;">
            <div style="min-width:0;flex:1;">
              <div style="font-weight:800;font-size:15px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="${esc(r.name)}">${esc(r.name)}</div>
              <div class="mono text-muted" style="font-size:11.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="${esc(r.host)}:${r.api_port} • ${esc(r.pop_name || r.area_display || r.location || '-')}">${esc(r.host)}:${r.api_port} • ${esc(r.pop_name || r.area_display || r.location || '-')}</div>
            </div>
            ${statusBadge(r.status)}
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px;">
            <span class="badge ${r.mode === 'live' ? 'badge-success' : 'badge-purple'}">${esc((r.mode || 'simulator').toUpperCase())}</span>
            ${(r.connection_type || 'public_ip') === 'vpn'
              ? `<span class="badge badge-info">🔒 VPN ${esc((r.vpn_type || 'WG').toUpperCase())}</span>`
              : '<span class="badge badge-muted">🌐 IP Public</span>'}
            <span class="badge badge-muted mono">Up: ${esc(r.uptime || '—')}</span>
            <span class="badge badge-info" data-router-sess="${r.id}">${r.active_sessions} Online</span>
          </div>
          <div style="margin-bottom:8px;">
            <div style="display:flex;justify-content:space-between;font-size:11.5px;margin-bottom:3px;"><span>CPU Load</span><b data-router-cpu-txt="${r.id}">${r.cpu_load}%</b></div>
            <div class="progress-track"><div class="progress-fill" data-router-cpu-bar="${r.id}" style="width:${r.cpu_load}%;background:${r.cpu_load > 75 ? 'var(--rose)' : 'var(--accent)'};"></div></div>
          </div>
          <div style="margin-bottom:12px;">
            <div style="display:flex;justify-content:space-between;font-size:11.5px;margin-bottom:3px;"><span>Memory Usage</span><b data-router-ram-txt="${r.id}">${r.ram_usage}%</b></div>
            <div class="progress-track"><div class="progress-fill" data-router-ram-bar="${r.id}" style="width:${r.ram_usage}%;background:var(--purple);"></div></div>
          </div>
          <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:12px;" class="mono">
            <span style="color:var(--accent);" data-router-rx="${r.id}">↓ ${r.rx_mbps} Mbps</span>
            <span style="color:var(--purple);" data-router-tx="${r.id}">↑ ${r.tx_mbps} Mbps</span>
          </div>
        </div>
      `).join('') : `<div class="card" style="grid-column:1/-1;text-align:center;padding:28px;" class="text-muted">Belum ada node jaringan terdata pada POP ini.</div>`}
    </div>

    <div class="card" style="margin-bottom:20px;">
      <div class="card-header">
        <div><h3 class="card-title">Real-Time Backbone Throughput Oscilloscope</h3><div class="card-subtitle">Sinkron otomatis setiap 3 detik dengan total trafik router POP aktif</div></div>
      </div>
      <canvas id="liveTrafficCanvas"></canvas>
    </div>

    <div class="card">
      <div class="card-header" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
        <div><h3 class="card-title">Active PPPoE, Hotspot &amp; Dedicated Sessions</h3><div class="card-subtitle">Monitor pemakaian bandwidth pelanggan &amp; kontrol sesi aktif</div></div>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
          <input id="nocSessSearchInp" class="input" style="min-width:210px;padding:6px 10px;font-size:12px;" value="${esc(_nocSessSearch)}" placeholder="Cari pelanggan / PPPoE / router...">
          <select id="nocSessFilterSel" class="input" style="width:auto;padding:6px 10px;font-size:12px;">
            <option value="all" ${_nocSessStatus === 'all' ? 'selected' : ''}>Semua Status (${sessions.length})</option>
            <option value="online" ${_nocSessStatus === 'online' ? 'selected' : ''}>Online (${sessions.filter(s => Number(s.is_online)).length})</option>
            <option value="offline" ${_nocSessStatus === 'offline' ? 'selected' : ''}>Offline</option>
            <option value="isolated" ${_nocSessStatus === 'isolated' ? 'selected' : ''}>Isolir / Cuti</option>
          </select>
        </div>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Pelanggan / Akun</th><th>Router &amp; Profile</th><th>Optik</th><th>Live Traffic</th><th>Status</th><th class="text-right">Kontrol</th></tr></thead>
          <tbody id="nocSessionsTbody">${renderSessionRows()}</tbody>
        </table>
      </div>
    </div>
  `;

  document.getElementById('nocSessSearchInp')?.addEventListener('input', (e) => {
    _nocSessSearch = e.target.value;
    const tb = document.getElementById('nocSessionsTbody');
    if (tb) tb.innerHTML = renderSessionRows();
  });
  document.getElementById('nocSessFilterSel')?.addEventListener('change', (e) => {
    _nocSessStatus = e.target.value || 'all';
    const tb = document.getElementById('nocSessionsTbody');
    if (tb) tb.innerHTML = renderSessionRows();
  });

  requestAnimationFrame(() => {
    if (window.App?.syncTelemetrySnapshot) window.App.syncTelemetrySnapshot(tel);
  });
}


async function sessionAction(id, type) {
  try {
    const res = await api(type === 'kick' ? 'session_kick' : 'session_reconnect', { method: 'POST', body: { id } });
    toast(res.message, type === 'kick' ? 'warning' : 'success');
    navigate('noc');
  } catch (err) { toast(err.message, 'error'); }
}

// =========================================================================
// 7. PETA JARINGAN FTTH (OLT / ODC / ODP)
// =========================================================================
let _odpHostEl = null;
let _odpViewMode = 'cards';
let _odpSearch = '';
let _odpAreaFilter = '';
let _odpStatusFilter = '';
let _odpExpanded = {};
let _odpPortFilter = {};
let _odpSelectedMapId = null;
let _odpAreasCache = [];
let _odpCustomersCache = [];
let _odpPopsCache = [];

function formatPortNo(n) {
  return String(Number(n) || 0).padStart(2, '0');
}

function normalizeOdpStatusBadge(effStatus) {
  const s = String(effStatus || 'active').toLowerCase();
  if (s === 'full') return '<span class="odp-status-pill full">FULL</span>';
  if (s === 'maintenance') return '<span class="odp-status-pill maintenance">MAINTENANCE</span>';
  if (s === 'warning') return '<span class="odp-status-pill warning">WARNING</span>';
  return '<span class="odp-status-pill active">ACTIVE</span>';
}

function renderOdpPortRow(o, p) {
  const portPad = formatPortNo(p.port);
  if (p.state === 'occupied' && p.customer) {
    const c = p.customer;
    const isIsolated = c.status === 'isolated' || c.status === 'suspended';
    const isCutOff = isIsolated || c.status === 'terminated';
    const custStatusPill = isCutOff
      ? `<span class="badge badge-danger" style="font-size:10px;padding:2px 7px;">● ${c.status === 'suspended' ? 'Cuti' : 'Isolir'}</span>`
      : `<span class="badge badge-success" style="font-size:10px;padding:2px 7px;">● Aktif</span>`;
    const activeDate = c.join_date ? String(c.join_date).slice(0, 10) : '-';
    const snText = c.ont_serial ? esc(c.ont_serial) : 'BELUM-ADA-SN';
    const ontModel = c.ont_name ? esc(c.ont_name) : 'Standard ONT';
    return `
      <div class="odp-port-row">
        <div style="display:flex;align-items:flex-start;gap:10px;min-width:0;flex:1;">
          <div class="odp-port-num occupied" title="Port #${p.port} Terisi">${portPad}</div>
          <div style="min-width:0;flex:1;">
            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
              ${custStatusPill}
              <a href="javascript:void(0)" onclick="Views.openCustomerDrawer(${c.id})" style="font-weight:800;font-size:12.5px;color:var(--text-primary);text-decoration:none;">
                <span class="mono">${esc(c.customer_code)}</span> — ${esc(c.full_name)}
              </a>
            </div>
            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:4px;font-size:11px;color:var(--text-secondary);">
              <span>Aktif: ${esc(activeDate)}</span>
              <span class="odp-sn-chip">SN: ${snText}</span>
              <span>(${ontModel})</span>
              ${c.rx_power_dbm !== null && c.rx_power_dbm !== undefined ? opticalBadge(c.rx_power_dbm) : ''}
            </div>
          </div>
        </div>
        <div style="display:flex;flex-direction:column;align-items:flex-end;gap:5px;flex-shrink:0;">
          <span class="odp-mini-pill used">● TERISI</span>
          <div style="display:flex;gap:4px;">
            <button type="button" class="btn btn-ghost btn-sm" style="padding:2px 7px;font-size:10.5px;" title="Pindahkan ke ODP/Port lain" onclick="Views.openOdpPortAssignModal(${o.id}, ${p.port}, ${c.id})">⇄ Pindah</button>
            <button type="button" class="btn btn-ghost btn-sm" style="padding:2px 7px;font-size:10.5px;color:var(--rose);" title="Lepas pelanggan dari port ini" onclick="Views.releaseOdpPort(${c.id}, ${o.id})">⏏ Lepas</button>
          </div>
        </div>
      </div>`;
  }

  if (p.state === 'reserved' && p.booking) {
    const b = p.booking;
    return `
      <div class="odp-port-row reserved">
        <div style="display:flex;align-items:center;gap:10px;min-width:0;flex:1;">
          <div class="odp-port-num reserved" title="Port #${p.port} Direservasi PSB">${portPad}</div>
          <div style="min-width:0;">
            <div style="font-weight:800;font-size:12.5px;color:#b45309;">${esc(b.booking_no)} — ${esc(b.customer_name)}</div>
            <div style="font-size:11px;color:var(--text-secondary);margin-top:2px;">Reservasi Instalasi PSB ${b.survey_date ? '• Jadwal: ' + esc(String(b.survey_date).slice(0, 10)) : ''}</div>
          </div>
        </div>
        <span class="odp-status-pill warning" style="font-size:10px;">⏳ RESERVASI PSB</span>
      </div>`;
  }

  return `
    <div class="odp-port-row free">
      <div style="display:flex;align-items:center;gap:10px;min-width:0;flex:1;">
        <div class="odp-port-num free" title="Port #${p.port} Kosong">${portPad}</div>
        <div style="min-width:0;">
          <div style="font-weight:800;font-size:12.5px;color:#059669;">Port Kosong</div>
          <div style="font-size:11px;color:var(--text-secondary);">Siap dialokasikan untuk pelanggan baru</div>
        </div>
      </div>
      <button type="button" class="odp-ready-btn" onclick="Views.openOdpPortAssignModal(${o.id}, ${p.port})">⚡ SIAP PAKAI</button>
    </div>`;
}

function renderOdpScreen(el, keepSearchFocus = false) {
  if (!el) return;
  const odps = state.cache.odps || [];
  const areas = Array.from(new Set([
    ...(_odpAreasCache || []).map(a => a.name).filter(Boolean),
    ...odps.map(o => o.area).filter(Boolean),
  ])).sort((a, b) => a.localeCompare(b));

  const q = _odpSearch.trim().toLowerCase();
  const filtered = odps.filter(o => {
    if (_odpAreaFilter && String(o.area || '') !== _odpAreaFilter) return false;
    if (_odpStatusFilter && String(o.effective_status || '') !== _odpStatusFilter) return false;
    if (q) {
      const custHay = (o.customers || []).map(c => `${c.customer_code} ${c.full_name} ${c.ont_serial || ''} ${c.ont_name || ''}`).join(' ');
      const hay = `${o.code} ${o.name} ${o.area || ''} ${o.olt_name || ''} ${o.odc_code || ''} ${o.vlan_id || ''} ${o.address || ''} ${custHay}`.toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  });

  const totalOdps = odps.length;
  const coveredOdpAreas = new Set(odps.map(o => o.area).filter(Boolean)).size;
  const fullCount = odps.filter(o => o.effective_status === 'full').length;
  const maintCount = odps.filter(o => o.effective_status === 'maintenance').length;
  const totalPortsAll = odps.reduce((s, o) => s + Number(o.total_ports || 0), 0);
  const totalUsedAll = odps.reduce((s, o) => s + Number(o.used_ports || 0), 0);
  const totalCustUsedAll = odps.reduce((s, o) => s + Number(o.customer_used_count ?? (o.customers || []).length), 0);
  const totalReservedAll = odps.reduce((s, o) => s + Number(o.reserved_count || 0), 0);
  const totalFreeAll = odps.reduce((s, o) => s + Number(o.free_ports || 0), 0);
  const overallUtilPct = totalPortsAll > 0 ? Math.round((totalUsedAll / totalPortsAll) * 100) : 0;

  if (!_odpSelectedMapId && filtered.length) _odpSelectedMapId = filtered[0].id;
  const selectedMap = filtered.find(o => Number(o.id) === Number(_odpSelectedMapId)) || filtered[0] || odps[0] || null;

  let bodyHtml = '';
  if (_odpViewMode === 'map') {
    bodyHtml = `
      <div class="grid-12">
        <div class="card" style="padding:14px;">
          <div id="ftthMapStage" class="ftth-map-stage"></div>
        </div>
        <div class="card">
          ${selectedMap ? `
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;margin-bottom:12px;">
              <div>
                <div class="mono" style="color:var(--accent);font-weight:800;">${esc(selectedMap.code)}</div>
                <h3 style="margin:2px 0 0;font-size:16px;">${esc(selectedMap.name)}</h3>
                <div class="text-muted" style="font-size:12px;">Area: ${esc(selectedMap.area)} • ${esc(selectedMap.olt_name)} → ${esc(selectedMap.odc_code)}</div>
              </div>
              ${normalizeOdpStatusBadge(selectedMap.effective_status)}
            </div>
            <div style="margin-bottom:12px;">
              <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:4px;">
                <span>Okupansi Port Splitter (${esc(selectedMap.splitter_ratio || '')})</span>
                <b>${selectedMap.used_ports} / ${selectedMap.total_ports} Port (${selectedMap.utilization_pct}%)</b>
              </div>
              <div class="odp-occ-track"><div class="odp-occ-fill ${selectedMap.effective_status === 'full' ? 'full' : selectedMap.effective_status === 'warning' ? 'warning' : ''}" style="width:${selectedMap.utilization_pct}%;"></div></div>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px;">
              <button type="button" class="odp-pill-btn maps" onclick="Views.openOdpMapCoords(${Number(selectedMap.latitude || 0)}, ${Number(selectedMap.longitude || 0)}, ${selectedMap.id})">📍 Maps</button>
              <button type="button" class="odp-pill-btn" onclick="Views.openOdpModalById(${selectedMap.id})">✎ Edit Node</button>
              <button type="button" class="odp-pill-btn" onclick="Views.setOdpViewMode('cards')">🗂️ Lihat Matrix Port</button>
            </div>
            <div style="font-size:12px;margin-bottom:12px;" class="text-secondary">
              <div>📍 ${esc(selectedMap.address || '-')}</div>
              <div style="margin-top:4px;">Rata-rata Redaman: ${opticalBadge(selectedMap.avg_rx_dbm)} • VLAN: <b>${selectedMap.vlan_id ? 'VLAN ' + selectedMap.vlan_id : 'Belum diset'}</b></div>
            </div>
            <div style="display:flex;flex-direction:column;gap:7px;max-height:360px;overflow-y:auto;">
              ${(selectedMap.ports || []).map(p => renderOdpPortRow(selectedMap, p)).join('')}
            </div>
          ` : '<div class="text-muted">Belum ada data ODP.</div>'}
        </div>
      </div>`;
  } else {
    bodyHtml = filtered.length ? `
      <div class="odp-card-grid">
        ${filtered.map(o => {
          const isExpanded = !!_odpExpanded[o.id];
          const pTab = _odpPortFilter[o.id] || 'all';
          const fillClass = o.effective_status === 'full' ? 'full' : (o.effective_status === 'warning' ? 'warning' : '');
          const ports = o.ports || [];
          const filteredPorts = ports.filter(p => {
            if (pTab === 'free') return p.state === 'free';
            if (pTab === 'occupied') return p.state === 'occupied' || p.state === 'reserved';
            return true;
          });
          const hasVlan = Number(o.vlan_id || 0) > 0 || Boolean((o.olt_pon_port || '').trim());

          return `
            <div class="odp-card status-${esc(o.effective_status)}">
              <div class="odp-card-head">
                <div style="min-width:0;">
                  <div class="odp-card-title">${esc(o.name)}</div>
                  <div class="odp-card-sub">
                    <span class="mono" style="font-weight:700;color:var(--accent);">${esc(o.code)}</span>
                    <span>•</span>
                    <span>Area: <b>${esc(o.area || '-')}</b></span>
                  </div>
                  <div class="odp-card-sub" style="margin-top:2px;">
                    <span>${esc(o.olt_name || 'OLT')} → ${esc(o.odc_code || 'ODC')}</span>
                  </div>
                </div>
                ${normalizeOdpStatusBadge(o.effective_status)}
              </div>

              <div class="odp-occ-box">
                <div class="odp-occ-head">
                  <span style="font-weight:700;color:var(--text-secondary);">📊 Okupansi Port: <b style="color:var(--text-primary);">${o.used_ports} / ${o.total_ports}</b></span>
                  <span style="font-weight:800;color:${o.is_full ? '#4f46e5' : '#059669'};">${o.utilization_pct}%</span>
                </div>
                <div class="odp-occ-track"><div class="odp-occ-fill ${fillClass}" style="width:${o.utilization_pct}%;"></div></div>
                <div class="odp-occ-meta">
                  <span style="color:#059669;">● ${o.free_ports} Port Kosong (Siap Pakai)</span>
                  <span style="color:#4f46e5;">● ${o.used_ports} Port Terisi${o.reserved_count ? ` (${o.reserved_count} PSB)` : ''}</span>
                </div>
              </div>

              <div>
                <div class="odp-socket-head">
                  <span class="odp-socket-label">⚡ STATUS SOCKET PORT FISIK</span>
                  <div class="odp-socket-pills">
                    <span class="odp-mini-pill free">● Kosong (${o.free_ports})</span>
                    <span class="odp-mini-pill used">● Terisi (${o.used_ports})</span>
                  </div>
                </div>
                <div class="odp-socket-strip">
                  ${ports.map(p => {
                    if (p.state === 'occupied' && p.customer) {
                      return `<button type="button" class="odp-socket occupied" title="Port #${p.port}: ${esc(p.customer.customer_code)} — ${esc(p.customer.full_name)} (Klik untuk detail)" onclick="Views.openCustomerDrawer(${p.customer.id})">${p.port}</button>`;
                    }
                    if (p.state === 'reserved' && p.booking) {
                      return `<button type="button" class="odp-socket reserved" title="Port #${p.port}: Reservasi PSB ${esc(p.booking.booking_no)} — ${esc(p.booking.customer_name)}" onclick="Views.toggleOdpPortDrawer(${o.id}, true)">${p.port}</button>`;
                    }
                    return `<button type="button" class="odp-socket free" title="Port #${p.port} Kosong — Klik untuk alokasi pelanggan" onclick="Views.openOdpPortAssignModal(${o.id}, ${p.port})">${p.port}</button>`;
                  }).join('')}
                </div>
              </div>

              <div class="odp-quick-bar">
                <div class="odp-quick-btns">
                  <button type="button" class="odp-pill-btn maps" onclick="Views.openOdpMapCoords(${Number(o.latitude || 0)}, ${Number(o.longitude || 0)}, ${o.id})">📍 Maps</button>
                  <button type="button" class="odp-pill-btn" onclick="Views.openOdpModalById(${o.id})">✎ Edit</button>
                  <button type="button" class="odp-pill-btn danger" onclick="Views.deleteOdp(${o.id})">✕ Hapus</button>
                </div>
                <div style="font-size:11px;color:var(--text-secondary);">Avg ${opticalBadge(o.avg_rx_dbm)}</div>
              </div>

              <div class="odp-vlan-box">
                <div class="odp-vlan-title">⚡ VLAN SINKRON OLT</div>
                ${hasVlan
                  ? `<div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;font-size:11.5px;font-weight:700;color:var(--text-primary);">
                      ${Number(o.vlan_id || 0) > 0 ? `<span class="badge badge-indigo">VLAN ${o.vlan_id}</span>` : ''}
                      ${o.olt_pon_port ? `<span class="mono" style="color:var(--text-secondary);">PON ${esc(o.olt_pon_port)}</span>` : ''}
                      <span class="text-muted">• Splitter ${esc(o.splitter_ratio || ('1:' + o.total_ports))}</span>
                    </div>`
                  : `<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;font-size:11.5px;">
                      <span class="text-muted">Splitter ${esc(o.splitter_ratio || ('1:' + o.total_ports))} • VLAN OLT belum diset</span>
                      <button type="button" class="btn btn-ghost btn-sm" style="padding:2px 8px;font-size:10.5px;color:var(--accent);" onclick="Views.openOdpModalById(${o.id})">+ Set VLAN</button>
                    </div>`
                }
              </div>

              <button type="button" class="odp-drawer-toggle ${isExpanded ? 'open' : ''}" onclick="Views.toggleOdpPortDrawer(${o.id})">
                ${isExpanded ? 'Tutup rincian port' : `Lihat rincian ${o.total_ports} port & pelanggan`}
              </button>

              ${isExpanded ? `
                <div class="odp-ports-drawer">
                  <div class="odp-ports-filter-bar">
                    <span style="font-size:11px;font-weight:800;color:var(--text-secondary);letter-spacing:0.04em;">📋 DAFTAR PORT FISIK (${o.total_ports})</span>
                    <div class="odp-tab-pills">
                      <button type="button" class="odp-tab-pill ${pTab === 'all' ? 'active-all' : ''}" onclick="Views.setOdpPortTab(${o.id}, 'all')">Semua (${o.total_ports})</button>
                      <button type="button" class="odp-tab-pill ${pTab === 'free' ? 'active-free' : ''}" onclick="Views.setOdpPortTab(${o.id}, 'free')">Kosong (${o.free_ports})</button>
                      <button type="button" class="odp-tab-pill ${pTab === 'occupied' ? 'active-used' : ''}" onclick="Views.setOdpPortTab(${o.id}, 'occupied')">Terisi (${o.used_ports})</button>
                    </div>
                  </div>
                  ${filteredPorts.length
                    ? filteredPorts.map(p => renderOdpPortRow(o, p)).join('')
                    : '<div class="text-muted" style="font-size:12px;padding:10px;text-align:center;">Tidak ada port pada filter ini.</div>'
                  }
                </div>
              ` : ''}
            </div>`;
        }).join('')}
      </div>
    ` : `
      <div class="card" style="text-align:center;padding:34px 20px;">
        <div style="font-size:32px;margin-bottom:8px;">🔌</div>
        <div style="font-weight:800;font-size:15px;">Belum ada data ODP yang cocok dengan filter</div>
        <div class="text-muted" style="font-size:12.5px;margin:6px 0 14px;">Tambahkan Node ODP baru atau reset pencarian untuk melihat seluruh jaringan ODP.</div>
        <div style="display:flex;justify-content:center;gap:8px;">
          ${(q || _odpAreaFilter || _odpStatusFilter) ? '<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetOdpFilters()">Reset Filter</button>' : ''}
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.openOdpModal()">+ Tambah Data ODP</button>
        </div>
      </div>`;
  }

  el.innerHTML = `
    <div class="grid-4" style="margin-bottom:14px;">
      <div class="kpi-card">
        <div class="kpi-top"><span class="kpi-label">TOTAL NODE ODP</span><span class="kpi-icon">🔌</span></div>
        <div class="kpi-value">${totalOdps}</div>
        <div class="kpi-meta">${fullCount} Full • ${maintCount} Maintenance • ${coveredOdpAreas} Area ODP</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-top"><span class="kpi-label">TOTAL PORT FISIK</span><span class="kpi-icon">🧮</span></div>
        <div class="kpi-value">${totalPortsAll}</div>
        <div class="kpi-meta">Kapasitas splitter semua node ODP</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-top"><span class="kpi-label">PORT TERISI &amp; RESERVASI</span><span class="kpi-icon">⚡</span></div>
        <div class="kpi-value">${totalUsedAll} <span style="font-size:13px;font-weight:600;color:var(--text-muted);">(${overallUtilPct}%)</span></div>
        <div class="kpi-meta">${totalCustUsedAll} Pelanggan Aktif • ${totalReservedAll} PSB</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-top"><span class="kpi-label">PORT KOSONG SIAP PAKAI</span><span class="kpi-icon">✅</span></div>
        <div class="kpi-value" style="color:var(--emerald);">${totalFreeAll}</div>
        <div class="kpi-meta">Siap dialokasikan untuk pelanggan baru</div>
      </div>
    </div>

    <div class="card" style="padding:12px 14px;margin-bottom:16px;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;flex:1;">
          <input id="odpSearchInput" class="input" style="max-width:290px;" value="${esc(_odpSearch)}" placeholder="Cari kode, nama ODP, area, OLT, VLAN, SN ONT..." oninput="Views.applyOdpFilters(true)">
          <select id="odpAreaFilter" class="input" style="max-width:190px;" onchange="Views.applyOdpFilters(false)">
            <option value="">Semua Area Coverage</option>
            ${areas.map(a => `<option value="${esc(a)}" ${_odpAreaFilter === a ? 'selected' : ''}>Area: ${esc(a)}</option>`).join('')}
          </select>
          <select id="odpStatusFilter" class="input" style="max-width:170px;" onchange="Views.applyOdpFilters(false)">
            <option value="">Semua Status ODP</option>
            <option value="active" ${_odpStatusFilter === 'active' ? 'selected' : ''}>Active / Tersedia</option>
            <option value="full" ${_odpStatusFilter === 'full' ? 'selected' : ''}>Full (100%)</option>
            <option value="warning" ${_odpStatusFilter === 'warning' ? 'selected' : ''}>Warning</option>
            <option value="maintenance" ${_odpStatusFilter === 'maintenance' ? 'selected' : ''}>Maintenance</option>
          </select>
          ${(q || _odpAreaFilter || _odpStatusFilter) ? '<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetOdpFilters()">✕ Reset</button>' : ''}
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <div style="display:inline-flex;border:1px solid var(--border-strong);border-radius:10px;overflow:hidden;background:var(--bg-surface);">
            <button type="button" class="btn btn-sm" style="border-radius:0;border:none;${_odpViewMode === 'cards' ? 'background:var(--accent);color:#fff;' : 'background:transparent;color:var(--text-secondary);'}" onclick="Views.setOdpViewMode('cards')">🗂️ Kartu Port ODP</button>
            <button type="button" class="btn btn-sm" style="border-radius:0;border:none;${_odpViewMode === 'map' ? 'background:var(--accent);color:#fff;' : 'background:transparent;color:var(--text-secondary);'}" onclick="Views.setOdpViewMode('map')">🔌 Topologi OLT–ODP</button>
          </div>
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.openOdpModal()">+ Tambah Data ODP</button>
        </div>
      </div>
    </div>

    ${bodyHtml}
  `;

  if (keepSearchFocus) {
    const inp = document.getElementById('odpSearchInput');
    if (inp) {
      inp.focus();
      const len = inp.value.length;
      inp.setSelectionRange(len, len);
    }
  }

  if (_odpViewMode === 'map' && document.getElementById('ftthMapStage')) {
    NexaCharts.renderFtthMap(
      document.getElementById('ftthMapStage'),
      filtered.length ? filtered : odps,
      selectedMap ? selectedMap.id : null,
      (id) => selectOdpMapNode(id)
    );
  }
}

async function ftth(el, selectedOdpId = null) {
  _odpHostEl = el;
  if (selectedOdpId) _odpSelectedMapId = Number(selectedOdpId);
  const res = await api('odp_overview');
  const d = res.data || {};
  state.cache.odps = d.odps || [];
  _odpAreasCache = d.areas || [];
  _odpCustomersCache = d.customers || [];
  _odpPopsCache = d.pops || (state.cache.pops || []);
  renderOdpScreen(el, false);
}

function applyOdpFilters(keepFocus = false) {
  const inp = document.getElementById('odpSearchInput');
  const areaEl = document.getElementById('odpAreaFilter');
  const statEl = document.getElementById('odpStatusFilter');
  _odpSearch = inp ? inp.value : '';
  _odpAreaFilter = areaEl ? areaEl.value : '';
  _odpStatusFilter = statEl ? statEl.value : '';
  renderOdpScreen(_odpHostEl, keepFocus);
}

function resetOdpFilters() {
  _odpSearch = '';
  _odpAreaFilter = '';
  _odpStatusFilter = '';
  renderOdpScreen(_odpHostEl, false);
}

function setOdpViewMode(mode) {
  _odpViewMode = mode === 'map' ? 'map' : 'cards';
  renderOdpScreen(_odpHostEl, false);
}

function selectOdpMapNode(odpId) {
  _odpSelectedMapId = Number(odpId);
  renderOdpScreen(_odpHostEl, false);
}

function toggleOdpPortDrawer(odpId, forceOpen = null) {
  const next = forceOpen !== null ? !!forceOpen : !_odpExpanded[odpId];
  _odpExpanded[odpId] = next;
  renderOdpScreen(_odpHostEl, false);
}

function setOdpPortTab(odpId, tab) {
  _odpPortFilter[odpId] = tab;
  _odpExpanded[odpId] = true;
  renderOdpScreen(_odpHostEl, false);
}

function openOdpMapCoords(lat, lng, odpId = null) {
  const validLat = Number.isFinite(Number(lat)) && Number(lat) !== 0;
  const validLng = Number.isFinite(Number(lng)) && Number(lng) !== 0;
  if (validLat && validLng) {
    window.open(`https://www.google.com/maps?q=${lat},${lng}`, '_blank', 'noopener,noreferrer');
    return;
  }
  toast('Koordinat GPS belum diisi. Lengkapi Latitude & Longitude pada form Edit ODP.', 'warning');
  if (odpId) openOdpModalById(odpId);
}

function openOdpModalById(id) {
  const odp = (state.cache.odps || []).find(o => Number(o.id) === Number(id));
  if (odp) openOdpModal(odp);
}

function openOdpModal(existing = null) {
  const isEdit = Boolean(existing && existing.id);
  const pops = (_odpPopsCache && _odpPopsCache.length) ? _odpPopsCache : (state.cache.pops || []);
  const areas = Array.from(new Set([
    ...(_odpAreasCache || []).map(a => a.name).filter(Boolean),
    ...((state.cache.odps || []).map(o => o.area).filter(Boolean)),
  ])).sort((a, b) => a.localeCompare(b));
  const currentArea = existing ? String(existing.area || '') : (areas[0] || 'Pusat');
  const portChoices = [4, 8, 12, 16, 24, 32];
  const curPorts = Number(existing?.total_ports || 8);

  openModal(isEdit ? `Edit Data ODP — ${esc(existing.code)}` : 'Tambah Data Jaringan ODP Baru', `
    <form id="odpForm">
      ${isEdit ? `<input type="hidden" name="id" value="${existing.id}">` : ''}
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Kode ODP *</label>
          <input class="input mono" name="code" required value="${esc(existing?.code || '')}" placeholder="ODP-CBG-01">
        </div>
        <div class="form-group">
          <label class="form-label">Nama Lokasi ODP *</label>
          <input class="input" name="name" required value="${esc(existing?.name || '')}" placeholder="odp cibogo">
        </div>
        <div class="form-group">
          <label class="form-label">Area Coverage / Wilayah *</label>
          <input class="input" name="area" list="odpAreaDataList" required value="${esc(currentArea)}" placeholder="Jasinga / Menteng">
          <datalist id="odpAreaDataList">
            ${areas.map(a => `<option value="${esc(a)}">`).join('')}
          </datalist>
        </div>
        <div class="form-group">
          <label class="form-label">POP / Cabang</label>
          <select class="input" name="pop_id">
            ${pops.map(p => `<option value="${p.id}" ${Number(existing?.pop_id || state.selectedPopId || 1) === Number(p.id) ? 'selected' : ''}>${esc(p.code)} — ${esc(p.city || p.name)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Kapasitas Port Fisik</label>
          <select class="input" name="total_ports">
            ${portChoices.map(n => `<option value="${n}" ${curPorts === n ? 'selected' : ''}>${n} Port (Splitter 1:${n})</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Status Operasional ODP</label>
          <select class="input" name="status">
            <option value="healthy" ${['healthy','active',''].includes(String(existing?.status || 'healthy')) ? 'selected' : ''}>Active (Normal / Siap Pakai)</option>
            <option value="warning" ${existing?.status === 'warning' ? 'selected' : ''}>Warning (Redaman / Kapasitas Tinggi)</option>
            <option value="maintenance" ${existing?.status === 'maintenance' ? 'selected' : ''}>Maintenance (Dalam Perbaikan)</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Nama OLT Induk</label>
          <input class="input mono" name="olt_name" value="${esc(existing?.olt_name || 'OLT-ZTE-C600-01')}" placeholder="OLT-ZTE-C600-01">
        </div>
        <div class="form-group">
          <label class="form-label">Kode ODC Induk</label>
          <input class="input mono" name="odc_code" value="${esc(existing?.odc_code || 'ODC-MAIN-01')}" placeholder="ODC-MAIN-01">
        </div>
        <div class="form-group">
          <label class="form-label">VLAN Sinkron OLT (Opsional)</label>
          <input class="input mono" type="number" min="1" max="4094" name="vlan_id" value="${existing?.vlan_id ? Number(existing.vlan_id) : ''}" placeholder="Kosongkan jika belum diset">
        </div>
        <div class="form-group">
          <label class="form-label">Port PON OLT (Opsional)</label>
          <input class="input mono" name="olt_pon_port" value="${esc(existing?.olt_pon_port || '')}" placeholder="0/1/3">
        </div>
        <div class="form-group">
          <label class="form-label">Latitude GPS</label>
          <input class="input mono" type="number" step="any" name="latitude" value="${existing?.latitude ?? -6.25}">
        </div>
        <div class="form-group">
          <label class="form-label">Longitude GPS</label>
          <input class="input mono" type="number" step="any" name="longitude" value="${existing?.longitude ?? 106.81}">
        </div>
        <div class="form-group full">
          <label class="form-label">Alamat Tiang / Lokasi Lengkap</label>
          <input class="input" name="address" value="${esc(existing?.address || '')}" placeholder="Jl. Raya Cibogo Tiang #04">
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">${isEdit ? 'Simpan Perubahan ODP' : 'Simpan Data ODP'}</button>
      </div>
    </form>
  `);

  document.getElementById('odpForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('odp_save', { method: 'POST', body: Object.fromEntries(new FormData(e.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      if (_odpHostEl && document.body.contains(_odpHostEl)) {
        await ftth(_odpHostEl);
      } else {
        navigate('ftth');
      }
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function deleteOdp(id) {
  const odp = (state.cache.odps || []).find(o => Number(o.id) === Number(id));
  if (!odp) return;
  if (!confirm(`Hapus Node ODP "${odp.name}" (${odp.code})?\n\nPastikan seluruh port pelanggan aktif dan reservasi PSB sudah dilepas terlebih dahulu.`)) return;
  try {
    const res = await api('odp_delete', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
    if (_odpHostEl) await ftth(_odpHostEl);
  } catch (err) { toast(err.message, 'error'); }
}

function openOdpPortAssignModal(odpId, portNo, preselectCustId = null) {
  const allOdps = state.cache.odps || [];
  let odp = allOdps.find(o => Number(o.id) === Number(odpId));
  if (!odp) return;
  const isMoveMode = Number(preselectCustId || 0) > 0;
  const getFreePorts = (o) => (o?.ports || []).filter(p => p.state === 'free').map(p => p.port);
  let selectablePorts = isMoveMode
    ? getFreePorts(odp)
    : Array.from(new Set([Number(portNo), ...getFreePorts(odp)])).sort((a, b) => a - b);

  // When moving from a full ODP, allow choosing another ODP with free ports!
  if (isMoveMode && !selectablePorts.length) {
    const altOdp = allOdps.find(o => Number(o.id) !== Number(odp.id) && getFreePorts(o).length > 0);
    if (!altOdp) {
      toast('Semua port pada seluruh node ODP sudah penuh/direservasi.', 'warning');
      return;
    }
    odp = altOdp;
    selectablePorts = getFreePorts(odp);
  } else if (!isMoveMode && !selectablePorts.length) {
    toast(`Semua port di ${odp.code} sudah terisi/direservasi.`, 'warning');
    return;
  }

  const freeOdps = allOdps.filter(o => Number(o.id) === Number(odp.id) || getFreePorts(o).length > 0);
  const allCusts = _odpCustomersCache || [];
  const targetPortDefault = (Number(odp.id) === Number(odpId) && !isMoveMode) ? Number(portNo) : selectablePorts[0];
  const preCust = preselectCustId ? allCusts.find(c => Number(c.id) === Number(preselectCustId)) : null;

  openModal(
    isMoveMode
      ? `Pindah ODP / Port Pelanggan`
      : `Alokasi Pelanggan ke ${esc(odp.code)} Port #${formatPortNo(portNo)}`,
    `
    <form id="odpPortAssignForm">
      <div id="odpAssignSummary" style="padding:10px 12px;border-radius:10px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.28);margin-bottom:14px;font-size:12px;">
        <div style="font-weight:800;color:#059669;">🔌 ${esc(odp.name)} (${esc(odp.code)}) • Area ${esc(odp.area || '-')}</div>
        <div class="text-secondary" style="margin-top:2px;">Port tersedia: ${getFreePorts(odp).length} dari ${odp.total_ports} port fisik</div>
      </div>

      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Node ODP Tujuan *</label>
          <select id="odpAssignTargetOdp" class="input" name="odp_id" required>
            ${freeOdps.map(o => `<option value="${o.id}" ${Number(o.id) === Number(odp.id) ? 'selected' : ''}>${esc(o.code)} — ${esc(o.name)} (${getFreePorts(o).length} port kosong)</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Nomor Socket Port Fisik *</label>
          <select id="odpAssignPortSel" class="input mono" name="odp_port" required>
            ${selectablePorts.map(p => `<option value="${p}" ${Number(targetPortDefault) === Number(p) ? 'selected' : ''}>Port #${formatPortNo(p)} (Siap Pakai)</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Filter Daftar Pelanggan</label>
          <input id="odpAssignCustSearch" class="input" placeholder="Ketik nama / kode CUS..." autocomplete="off" onkeydown="if(event.key==='Enter')event.preventDefault()">
        </div>
        <div class="form-group full">
          <label class="form-label">Pilih Pelanggan *</label>
          <select id="odpAssignCustSelect" class="input" name="customer_id" required>
            <option value="">-- Pilih Pelanggan --</option>
            ${allCusts.map(c => {
              const curTag = c.current_odp_code ? `[Saat ini: ${c.current_odp_code} #${c.odp_port || '?'}]` : '[Belum ada ODP]';
              return `<option value="${c.id}" ${Number(preselectCustId) === Number(c.id) ? 'selected' : ''} data-rx="${c.rx_power_dbm ?? ''}" data-sn="${esc(c.ont_serial || '')}" data-ont="${esc(c.ont_name || '')}">${esc(c.customer_code)} — ${esc(c.full_name)} ${curTag}</option>`;
            }).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">SN ONT / Modem (Opsional)</label>
          <input id="odpAssignSn" class="input mono" name="ont_serial" value="${esc(preCust?.ont_serial || '')}" placeholder="ZTEG12345678">
        </div>
        <div class="form-group">
          <label class="form-label">Nama / Tipe ONT (Opsional)</label>
          <input id="odpAssignOnt" class="input" name="ont_name" value="${esc(preCust?.ont_name || '')}" placeholder="ZTE F609 / Huawei HG8245H">
        </div>
        <div class="form-group">
          <label class="form-label">Redaman Optik Rx (dBm)</label>
          <input id="odpAssignRx" class="input mono" type="number" step="0.1" name="rx_power_dbm" value="${preCust?.rx_power_dbm ?? -19.5}">
        </div>
      </div>

      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">⚡ Alokasikan ke Port</button>
      </div>
    </form>
  `);

  const targetOdpSel = document.getElementById('odpAssignTargetOdp');
  const portSel = document.getElementById('odpAssignPortSel');
  const summaryEl = document.getElementById('odpAssignSummary');
  targetOdpSel?.addEventListener('change', () => {
    const chosen = allOdps.find(o => Number(o.id) === Number(targetOdpSel.value));
    if (!chosen || !portSel) return;
    const fp = getFreePorts(chosen);
    portSel.innerHTML = fp.map(p => `<option value="${p}">Port #${formatPortNo(p)} (Siap Pakai)</option>`).join('');
    if (summaryEl) {
      summaryEl.innerHTML = `<div style="font-weight:800;color:#059669;">🔌 ${esc(chosen.name)} (${esc(chosen.code)}) • Area ${esc(chosen.area || '-')}</div><div class="text-secondary" style="margin-top:2px;">Port tersedia: ${fp.length} dari ${chosen.total_ports} port fisik</div>`;
    }
  });

  const sel = document.getElementById('odpAssignCustSelect');
  const searchInp = document.getElementById('odpAssignCustSearch');
  if (searchInp && sel) {
    searchInp.addEventListener('input', () => {
      const needle = searchInp.value.trim().toLowerCase();
      Array.from(sel.options).forEach((opt, idx) => {
        if (idx === 0) return;
        opt.hidden = needle !== '' && !opt.text.toLowerCase().includes(needle);
      });
    });
  }
  if (sel) {
    sel.addEventListener('change', () => {
      const opt = sel.options[sel.selectedIndex];
      if (!opt || !opt.value) return;
      const rx = opt.getAttribute('data-rx');
      const sn = opt.getAttribute('data-sn');
      const ont = opt.getAttribute('data-ont');
      if (rx) document.getElementById('odpAssignRx').value = rx;
      if (sn !== null) document.getElementById('odpAssignSn').value = sn;
      if (ont !== null) document.getElementById('odpAssignOnt').value = ont;
    });
  }

  document.getElementById('odpPortAssignForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const body = Object.fromEntries(new FormData(e.target).entries());
      const res = await api('odp_port_assign', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      _odpExpanded[Number(body.odp_id || odp.id)] = true;
      if (_odpHostEl) await ftth(_odpHostEl);
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function releaseOdpPort(custId, odpId) {
  const odp = (state.cache.odps || []).find(o => Number(o.id) === Number(odpId));
  const cust = odp ? (odp.customers || []).find(c => Number(c.id) === Number(custId)) : null;
  const label = cust ? `${cust.full_name} (${cust.customer_code}) dari ${odp.code} Port #${formatPortNo(cust.odp_port)}` : `pelanggan ini dari port ODP`;
  if (!confirm(`Lepas ${label}?\n\nPort akan langsung kembali berstatus Kosong / Siap Pakai.`)) return;
  try {
    const res = await api('odp_port_release', { method: 'POST', body: { customer_id: custId, odp_id: odpId } });
    toast(res.message, 'warning');
    if (odpId) _odpExpanded[odpId] = true;
    if (_odpHostEl) await ftth(_odpHostEl);
  } catch (err) { toast(err.message, 'error'); }
}


// =========================================================================
// 9. TIKET GANGGUAN & TEKNISI SLA
// =========================================================================
async function tickets(el) {
  const res = await api('tickets');
  const items = res.data || [];

  el.innerHTML = `
    <div class="card">
      <div class="toolbar">
        <div style="display:flex;gap:10px;">
          <span class="badge badge-warning">Terbuka: ${items.filter(t => t.status === 'open').length}</span>
          <span class="badge badge-info">Diproses: ${items.filter(t => t.status === 'in_progress').length}</span>
          <span class="badge badge-success">Selesai: ${items.filter(t => t.status === 'resolved').length}</span>
        </div>
        <button class="btn btn-primary btn-sm" onclick="Views.openTicketModal()">+ Buat Tiket Gangguan</button>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>No Tiket &amp; Keluhan</th><th>Pelanggan</th><th>Prioritas</th><th>Teknisi / SLA</th><th>Status</th><th class="text-right">Update</th></tr></thead>
          <tbody>
            ${items.map(t => `
              <tr>
                <td style="max-width:280px;">
                  <div class="mono" style="font-weight:700;color:var(--accent);">${esc(t.ticket_no)}</div>
                  <div style="font-weight:600;">${esc(t.subject)}</div>
                  <div class="text-muted" style="font-size:11.5px;">${esc(t.category)} • ${esc(t.description || '')}</div>
                </td>
                <td>
                  <div style="font-weight:600;cursor:pointer;" onclick="Views.openCustomerDrawer(${t.customer_id})">${esc(t.full_name)}</div>
                  <div class="text-muted" style="font-size:11.5px;">${esc(t.area)} • ${opticalBadge(t.rx_power_dbm)}</div>
                </td>
                <td>${statusBadge(t.priority)}</td>
                <td style="font-size:12px;">
                  <div><b>${esc(t.assigned_to)}</b></div>
                  <div class="mono text-muted" style="font-size:11px;">SLA: ${esc(t.sla_deadline)}</div>
                </td>
                <td>${statusBadge(t.status)}</td>
                <td class="text-right" style="white-space:nowrap;">
                  ${t.status === 'open' ? `<button class="btn btn-primary btn-sm" onclick="Views.updateTicketStatus(${t.id}, 'in_progress', '${escJs(t.assigned_to)}')">Proses</button>` : ''}
                  ${t.status !== 'resolved' ? `<button class="btn btn-emerald btn-sm" onclick="Views.updateTicketStatus(${t.id}, 'resolved', '${escJs(t.assigned_to)}')">Selesai</button>` : '<span class="text-muted">✓ Closed</span>'}
                </td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div>
    </div>
  `;
}

async function openTicketModal() {
  const custRes = await api('customers');
  const custs = custRes.data.items || [];
  openModal('Buat Tiket Gangguan / Pemasangan', `
    <form id="tktForm">
      <div class="form-grid">
        <div class="form-group full"><label class="form-label">Pelanggan *</label>
          <select class="input" name="customer_id" required>
            ${custs.map(c => `<option value="${c.id}">${esc(c.customer_code)} — ${esc(c.full_name)} (${esc(c.area)})</option>`).join('')}
          </select>
        </div>
        <div class="form-group"><label class="form-label">Kategori</label>
          <select class="input" name="category">
            <option>LOS Merah / Putus</option>
            <option>Koneksi Lambat / Ping Tinggi</option>
            <option>Redaman Tinggi</option>
            <option>Upgrade Paket</option>
            <option>Relokasi / Pindah ODP</option>
          </select>
        </div>
        <div class="form-group"><label class="form-label">Prioritas SLA</label>
          <select class="input" name="priority">
            <option value="urgent">Urgent (SLA 4 Jam)</option>
            <option value="high" selected>High (SLA 8 Jam)</option>
            <option value="normal">Normal (SLA 24 Jam)</option>
            <option value="low">Low (SLA 48 Jam)</option>
          </select>
        </div>
        <div class="form-group full"><label class="form-label">Judul Gangguan *</label><input class="input" name="subject" required placeholder="Contoh: ONT LOS merah pasca hujan"></div>
        <div class="form-group"><label class="form-label">Teknisi Ditugaskan</label><input class="input" name="assigned_to" value="Budi Santoso"></div>
        <div class="form-group full"><label class="form-label">Detail Laporan</label><textarea class="input" name="description"></textarea></div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Terbitkan Tiket</button>
      </div>
    </form>
  `);
  document.getElementById('tktForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('ticket_create', { method: 'POST', body: Object.fromEntries(new FormData(e.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      navigate('tickets');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function updateTicketStatus(id, status, assignedTo) {
  try {
    const res = await api('ticket_update', {
      method: 'POST',
      body: { id, status, assigned_to: assignedTo, resolution_notes: status === 'resolved' ? 'Diselesaikan & sinyal normal kembali.' : '' },
    });
    toast(res.message, 'success');
    navigate('tickets');
  } catch (err) { toast(err.message, 'error'); }
}



export const exportsMap = {
  noc,
  ftth,
  tickets,
  sessionAction,
  openOdpModal,
  openOdpModalById,
  deleteOdp,
  applyOdpFilters,
  resetOdpFilters,
  setOdpViewMode,
  selectOdpMapNode,
  toggleOdpPortDrawer,
  setOdpPortTab,
  openOdpPortAssignModal,
  releaseOdpPort,
  openOdpMapCoords,
  openTicketModal,
  updateTicketStatus,
};
