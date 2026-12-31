/**
 * VizBill — Modul Remote ONT via IP (Simple Online Table + Klik IP + Reverse Proxy + MikroTik Ping & NAT)
 */
import { api, esc, escJs, statusBadge, opticalBadge, toast, copyCode, renderExecutiveTiles, getInitials, EXEC_ICONS } from './shared.js?v=11.77';

let _roState = {
  tab: 'online',
  ip: '',
  port: 80,
  scheme: 'http',
  customer_id: '',
  router_id: '',
  custFilter: '',
  routerFilter: 'all',
  probeResult: null,
  pingResult: null,
  proxySession: null,
  matchedCustomer: null,
  cache: null,
  showPrereq: false,
};

let _pendingLaunchTarget = null;

function openRemoteOntByIp(ip, customerId = null, port = 80, scheme = 'http', routerId = '') {
  _pendingLaunchTarget = {
    ip: String(ip || '').trim(),
    customer_id: customerId ? String(customerId) : '',
    port: Number(port || 80) || 80,
    scheme: String(scheme || (Number(port) === 443 || Number(port) === 8443 ? 'https' : 'http')),
    router_id: routerId ? String(routerId) : '',
  };
  if (window.App && typeof window.App.navigate === 'function') {
    window.App.navigate('remote_ont');
  }
}

function buildTargetUrl(ip, port = 80, scheme = 'http') {
  const sc = scheme === 'https' ? 'https' : 'http';
  const p = Number(port || 80) || 80;
  const hidePort = (sc === 'http' && p === 80) || (sc === 'https' && p === 443);
  return `${sc}://${ip}${hidePort ? '' : ':' + p}/`;
}

async function remote_ont(el) {
  const res = await api('remote_ont_overview');
  const d = res.data || {};
  _roState.cache = d;
  const customers = d.customers || [];

  // Consume external quick-jump target if provided
  let autoProbe = false;
  if (_pendingLaunchTarget) {
    const t = _pendingLaunchTarget;
    _pendingLaunchTarget = null;
    _roState.ip = t.ip;
    _roState.customer_id = t.customer_id;
    _roState.port = t.port || 80;
    _roState.scheme = t.scheme || 'http';
    _roState.router_id = t.router_id || '';
    _roState.probeResult = null;
    _roState.pingResult = null;
    _roState.proxySession = null;
    if (t.customer_id) {
      const found = customers.find(c => String(c.id) === String(t.customer_id));
      if (found) {
        _roState.matchedCustomer = found;
        if (!_roState.ip) _roState.ip = found.resolved_ip || '';
        if (!t.port && found.ont_mgmt_port) _roState.port = Number(found.ont_mgmt_port);
        if (!t.scheme && found.ont_mgmt_scheme) _roState.scheme = found.ont_mgmt_scheme;
        if (!_roState.router_id && found.router_id) _roState.router_id = String(found.router_id);
      }
    } else if (_roState.ip) {
      _roState.matchedCustomer = customers.find(c => c.resolved_ip === _roState.ip || c.static_ip === _roState.ip || c.ont_mgmt_ip === _roState.ip) || null;
      if (_roState.matchedCustomer) {
        _roState.customer_id = String(_roState.matchedCustomer.id);
        if (!_roState.router_id && _roState.matchedCustomer.router_id) _roState.router_id = String(_roState.matchedCustomer.router_id);
      }
    }
    autoProbe = Boolean(_roState.ip);
  } else if (_roState.customer_id) {
    _roState.matchedCustomer = customers.find(c => String(c.id) === String(_roState.customer_id)) || null;
  }

  renderRemoteOntView(el);

  if (autoProbe) {
    runRemoteOntProbe(true);
  }
}

function renderRemoteOntView(el) {
  const d = _roState.cache || {};
  const customers = d.customers || [];
  const routers = d.routers || [];
  const tunnels = d.active_tunnels || [];
  const recents = d.recent_sessions || [];
  const s = d.summary || {};

  const onlineCustomers = customers.filter(c => Number(c.is_online) === 1);
  const q = _roState.custFilter.trim().toLowerCase();
  const baseList = _roState.tab === 'all' ? customers : onlineCustomers;
  const tableRows = baseList.filter(c => {
    if (_roState.routerFilter !== 'all' && String(c.router_id || '') !== String(_roState.routerFilter)) return false;
    if (!q) return true;
    const hay = `${c.full_name} ${c.customer_code} ${c.pppoe_username || ''} ${c.resolved_ip || ''} ${c.static_ip || ''} ${c.ont_name || ''} ${c.ont_serial || ''} ${c.router_name || ''} ${c.odp_code || ''}`.toLowerCase();
    return hay.includes(q);
  });

  const mc = _roState.matchedCustomer;
  const pr = _roState.probeResult;
  const pg = _roState.pingResult;
  const px = _roState.proxySession;

  const onlineCount = s.online_count ?? onlineCustomers.length;
  const onlineWithIp = s.online_with_ip ?? onlineCustomers.filter(c => Boolean(c.resolved_ip)).length;
  const tiles = [
    {
      key: 'online', cls: 'crm-tile-emerald', icon: EXEC_ICONS.pulse,
      title: 'Pelanggan Online', count: onlineCount, unit: 'Online',
      pct: Number(s.total_customers || 0) > 0 ? Math.round((Number(onlineCount) / Number(s.total_customers || 1)) * 100) : 0,
      pill: `${onlineWithIp} Punya IP`,
      meta: 'Klik langsung IP di tabel untuk buka ONT',
      onclick: "Views.switchRemoteOntTab('online')",
    },
    {
      key: 'all', cls: 'crm-tile-indigo', icon: EXEC_ICONS.fiber,
      title: 'Total Pelanggan ONT', count: s.total_customers || 0, unit: 'ONT',
      pct: Number(s.total_customers || 0) > 0 ? Math.round((Number(s.static_or_mgmt_count || 0) / Number(s.total_customers || 1)) * 100) : 0,
      pill: `${s.static_or_mgmt_count || 0} Static`,
      meta: 'Semua pelanggan PPPoE / Static / Hotspot',
      onclick: "Views.switchRemoteOntTab('all')",
    },
    {
      key: 'tunnels', cls: 'crm-tile-amber', icon: EXEC_ICONS.globe,
      title: 'Tunnel DST-NAT', count: s.active_tunnels_count || 0, unit: 'Aktif',
      pct: Number(s.active_tunnels_count || 0) > 0 ? 100 : 0, pill: 'NAT',
      meta: 'Port-forwarding MikroTik sementara',
      onclick: "Views.switchRemoteOntTab('tunnels')",
    },
    {
      key: 'history', cls: 'crm-tile-sky', icon: EXEC_ICONS.clock,
      title: 'Riwayat Remote', count: s.recent_count || 0, unit: 'Log',
      pct: 100, pill: 'Audit',
      meta: 'Histori Proxy WebUI, Probe & Ping',
      onclick: "Views.switchRemoteOntTab('history')",
    },
  ];

  const renderCustomerRows = (rows) => {
    if (!rows.length) {
      return `<tr><td colspan="5" class="text-center text-muted" style="padding:32px;">Tidak ada pelanggan yang sesuai filter.</td></tr>`;
    }
    return rows.map(c => {
      const isOn = Number(c.is_online) === 1;
      const ip = c.resolved_ip || '';
      const port = Number(c.ont_mgmt_port || 80) || 80;
      const scheme = c.ont_mgmt_scheme || (port === 443 || port === 8443 ? 'https' : 'http');
      const directHref = ip ? buildTargetUrl(ip, port, scheme) : '';
      return `
        <tr>
          <td>
            <div style="display:flex;align-items:center;gap:10px;">
              <span class="crm-avatar">${esc(getInitials(c.full_name))}</span>
              <div style="min-width:0;">
                <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                  <b style="cursor:pointer;color:var(--text-primary);" onclick="Views.openCustomerDrawer(${c.id})">${esc(c.full_name)}</b>
                  <span class="badge ${isOn ? 'badge-success' : 'badge-muted'}" style="font-size:9.5px;padding:1px 6px;">${isOn ? '● ONLINE' : '○ OFF'}</span>
                </div>
                <div class="mono text-muted" style="font-size:11px;">${esc(c.pppoe_username || c.customer_code)} • ${esc(c.package_name || '-')}</div>
              </div>
            </div>
          </td>
          <td>
            <div style="font-weight:600;font-size:12.5px;">${esc(c.ont_name || 'ONT Pelanggan')}</div>
            <div class="mono text-muted" style="font-size:11px;">
              ${c.ont_serial ? esc(c.ont_serial) + ' • ' : ''}${esc(c.router_name || '-')}
            </div>
          </td>
          <td>
            ${c.odp_code ? `<div class="mono" style="font-size:11.5px;">${esc(c.odp_code)} #${c.odp_port || 0}</div>` : ''}
            <div style="margin-top:2px;">${opticalBadge(c.rx_power_dbm)}</div>
          </td>
          <td>
            ${ip ? `
              <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                <button type="button" class="btn btn-primary btn-sm mono" style="padding:4px 10px;font-size:12px;" onclick="Views.quickRemoteOntByIp('${escJs(ip)}', ${c.id}, ${port}, '${escJs(scheme)}', '${escJs(c.router_id || '')}')" title="Klik untuk langsung membuka Remote WebUI ONT via Server Proxy">
                  🌐 ${esc(ip)}${port !== 80 ? ':' + port : ''}
                </button>
                <a class="btn btn-ghost btn-sm mono" style="padding:4px 8px;font-size:11px;" href="${esc(directHref)}" target="_blank" rel="noopener" title="Buka langsung http(s)://ip di tab baru (jika berada di jaringan/VPN yang sama)">↗ Direct</a>
              </div>
            ` : `<span class="text-muted" style="font-size:11.5px;">Belum ada IP aktif</span>`}
          </td>
          <td class="text-right" style="white-space:nowrap;">
            ${ip ? `
              <button type="button" class="btn btn-ghost btn-sm" onclick="Views.quickProbeCustomerOnt('${escJs(ip)}', ${c.id}, ${port}, '${escJs(scheme)}', '${escJs(c.router_id || '')}')" title="Probe &amp; Scan Port">🔍</button>
              <button type="button" class="btn btn-ghost btn-sm" onclick="Views.quickPingCustomerOnt('${escJs(ip)}', ${c.id}, '${escJs(c.router_id || '')}', ${port}, '${escJs(scheme)}')" title="Ping dari Router MikroTik">📡</button>
              <button type="button" class="btn btn-ghost btn-sm" onclick="Views.quickTunnelCustomerOnt('${escJs(ip)}', ${c.id}, ${port}, '${escJs(scheme)}', '${escJs(c.router_id || '')}')" title="Buat Tunnel DST-NAT MikroTik">🔀 NAT</button>
            ` : `
              <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openRemoteOntByIp('', ${c.id}, ${port}, '${escJs(scheme)}', '${escJs(c.router_id || '')}')">Set IP</button>
            `}
          </td>
        </tr>
      `;
    }).join('');
  };

  let tabContent = '';
  if (_roState.tab === 'online' || _roState.tab === 'all') {
    tabContent = `
      <div class="toolbar" style="margin-bottom:12px;">
        <div class="toolbar-group" style="flex:1;">
          <input id="roCustSearch" class="input" style="width:260px;" placeholder="🔍 Cari nama, IP, PPPoE, ONT, ODP..." value="${esc(_roState.custFilter)}" oninput="Views.filterRemoteOntTable(this.value)">
          <select id="roRouterFilterSel" class="input" style="width:210px;" onchange="Views.filterRemoteOntRouter(this.value)">
            <option value="all">Semua Router NAS</option>
            ${routers.map(r => `<option value="${r.id}" ${String(_roState.routerFilter) === String(r.id) ? 'selected' : ''}>${esc(r.name)}</option>`).join('')}
          </select>
        </div>
        <div class="text-muted" style="font-size:12px;">Klik tombol <b>🌐 IP</b> untuk membuka ONT via Server Proxy, atau <b>↗ Direct</b> untuk tab langsung.</div>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Pelanggan &amp; Akun</th>
              <th>Modem ONT &amp; Router</th>
              <th>ODP &amp; Optik</th>
              <th>Alamat IP (Klik untuk Remote)</th>
              <th class="text-right">Diagnostik</th>
            </tr>
          </thead>
          <tbody>
            ${renderCustomerRows(tableRows)}
          </tbody>
        </table>
      </div>
    `;
  } else if (_roState.tab === 'tunnels') {
    tabContent = `
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Target ONT</th><th>Router &amp; Port Publik</th><th>Pelanggan</th><th class="text-right">Aksi</th></tr></thead>
          <tbody>
            ${tunnels.length ? tunnels.map(t => {
              const pubHost = (t.router_public_ip && String(t.router_public_ip).trim()) ? t.router_public_ip : (t.router_host || '');
              const tUrl = `${t.scheme || 'http'}://${pubHost}:${t.tunnel_public_port}/`;
              const natCli = `/ip firewall nat add chain=dstnat protocol=tcp dst-port=${t.tunnel_public_port} action=dst-nat to-addresses=${t.target_ip} to-ports=${t.target_port} comment="${t.tunnel_rule_comment || ''}"`;
              return `
                <tr>
                  <td>
                    <div class="mono" style="font-weight:700;">${esc(t.target_ip)}:${t.target_port}</div>
                    <div class="text-muted" style="font-size:11px;">${esc(t.tunnel_rule_comment || '')}</div>
                  </td>
                  <td>
                    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                      <b>${esc(t.router_name || '-')}</b>
                      <span class="badge ${t.router_mode === 'live' ? 'badge-success' : 'badge-indigo'}" style="font-size:9.5px;padding:1px 6px;">${t.router_mode === 'live' ? 'LIVE' : 'SIMULATOR'}</span>
                      ${t.router_connection_type === 'vpn' ? '<span class="badge badge-info" style="font-size:9.5px;padding:1px 6px;">VPN</span>' : ''}
                    </div>
                    <div class="mono" style="font-size:11.5px;color:var(--accent);">${esc(tUrl)}</div>
                  </td>
                  <td>${t.full_name ? `<b>${esc(t.full_name)}</b><div class="mono text-muted" style="font-size:11px;">${esc(t.customer_code)}</div>` : '<span class="text-muted">IP Manual</span>'}</td>
                  <td class="text-right" style="white-space:nowrap;">
                    <a class="btn btn-primary btn-sm" href="${esc(tUrl)}" target="_blank" rel="noopener">↗ Buka Tunnel</a>
                    <button type="button" class="btn btn-ghost btn-sm" onclick="Views.copyRemoteOntCli('${escJs(natCli)}')" title="Salin CLI RouterOS DST-NAT">📋 CLI</button>
                    <button type="button" class="btn btn-danger btn-sm" onclick="Views.closeRemoteOntTunnel(${t.id})">Tutup &amp; Hapus</button>
                  </td>
                </tr>
              `;
            }).join('') : '<tr><td colspan="4" class="text-center text-muted" style="padding:30px;">Belum ada tunnel DST-NAT aktif.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;
  } else {
    tabContent = `
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Target IP (Klik Panggil)</th><th>Mode &amp; Status</th><th>Pelanggan</th><th>Petugas &amp; Waktu</th></tr></thead>
          <tbody>
            ${recents.length ? recents.map(r => `
              <tr>
                <td>
                  <button type="button" class="btn btn-ghost btn-sm mono" style="color:var(--accent);font-weight:700;" onclick="Views.quickRemoteOntByIp('${escJs(r.target_ip)}', ${r.customer_id || 'null'}, ${Number(r.target_port || 80) || 80}, '${escJs(r.scheme === 'https' ? 'https' : 'http')}', '${escJs(r.router_id || '')}')">
                    🌐 ${esc(r.target_ip)}${Number(r.target_port) > 0 ? `:${r.target_port}` : ''}
                  </button>
                </td>
                <td>
                  <span class="badge badge-muted" style="font-size:10px;">${esc(String(r.access_mode || 'probe').toUpperCase())}</span>
                  <span style="font-size:11.5px;margin-left:4px;">${Number(r.reachable) ? `<span style="color:var(--emerald);">● ${r.latency_ms} ms</span>` : '<span class="text-muted">○ Tidak langsung</span>'}</span>
                </td>
                <td>${r.full_name ? `<b>${esc(r.full_name)}</b>` : '<span class="text-muted">IP Manual</span>'}</td>
                <td class="text-muted" style="font-size:11.5px;">${esc(r.actor_name || '-')} • <span class="mono">${esc(String(r.created_at || '').slice(5, 16))}</span></td>
              </tr>
            `).join('') : '<tr><td colspan="4" class="text-center text-muted" style="padding:30px;">Belum ada riwayat akses Remote ONT.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;
  }

  el.innerHTML = `
    <div style="display:flex;flex-direction:column;gap:14px;">
      <!-- 4 SUMMARY TILES -->
      ${renderExecutiveTiles(tiles, _roState.tab, 4, 'margin-bottom:0;')}

      <!-- SIMPLE 1-BAR DIRECT IP CALLER -->
      <div class="card" style="padding:14px 16px;">
        <div style="display:grid;grid-template-columns:1.25fr 0.6fr 0.55fr 1fr auto;gap:10px;align-items:end;">
          <div class="form-group" style="margin:0;">
            <label class="form-label">Panggil Langsung dari IP Target * <a href="javascript:void(0)" onclick="Views.resolveRemoteOntByTypedIp()" style="font-size:11px;color:var(--accent);text-decoration:none;">Cek Pemilik IP</a></label>
            <input id="roIpInput" class="input mono" value="${esc(_roState.ip)}" placeholder="Ketik IP (mis. 10.200.4.33) atau klik IP di tabel bawah" oninput="Views.updateRemoteOntField('ip', this.value)" onkeydown="if(event.key==='Enter'){event.preventDefault();Views.launchRemoteOntProxy(false);}">
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label">Protokol</label>
            <select id="roSchemeSelect" class="input" onchange="Views.updateRemoteOntField('scheme', this.value)">
              <option value="http" ${_roState.scheme === 'http' ? 'selected' : ''}>HTTP</option>
              <option value="https" ${_roState.scheme === 'https' ? 'selected' : ''}>HTTPS</option>
            </select>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label">Port</label>
            <input id="roPortInput" type="number" min="1" max="65535" class="input mono" value="${Number(_roState.port || 80)}" oninput="Views.updateRemoteOntField('port', this.value)">
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label">Router MikroTik (Ping/NAT)</label>
            <select id="roRouterSelect" class="input" onchange="Views.updateRemoteOntField('router_id', this.value)">
              <option value="">Otomatis Ikuti Pelanggan</option>
              ${routers.map(r => `<option value="${r.id}" ${String(_roState.router_id) === String(r.id) ? 'selected' : ''}>${esc(r.name)}</option>`).join('')}
            </select>
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.launchRemoteOntProxy(false)">🌐 Buka WebUI</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.runRemoteOntProbe(true)" title="Probe &amp; Scan Port">🔍 Probe</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.runRemoteOntPing()" title="Ping dari MikroTik">📡 Ping</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.createRemoteOntTunnel()" title="Buat Tunnel DST-NAT">🔀 NAT</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.toggleRemoteOntPrereq()" title="Cek Setingan Khusus Router &amp; ONT">⚙️ Syarat</button>
          </div>
        </div>
        ${_roState.showPrereq ? `
          <div style="margin-top:10px;padding:12px 14px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12px;line-height:1.6;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
              <b>⚙️ Prasyarat &amp; Setingan Khusus agar Remote ONT Berjalan Lancar (Live Production)</b>
              <button type="button" class="btn btn-ghost btn-sm" style="padding:2px 8px;font-size:11px;" onclick="Views.toggleRemoteOntPrereq()">Tutup</button>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:10px;color:var(--text-secondary);">
              <div>
                <b style="color:var(--text-primary);">1. Pada ONT / Modem Pelanggan</b><br>
                • Aktifkan <b>Remote WAN Access / HTTP(S) Management</b> (secara default ZTE/Huawei/FiberHome memblokir WebUI dari WAN/PPPoE).<br>
                • Izinkan source IP server billing / subnet NOC pada ACL ONT jika ada.<br>
                • Port standar <code>80</code>/<code>443</code> atau port kustom (<code>8080</code>/<code>8443</code>) bisa disimpan via tombol <i>Simpan Port/IP</i>.
              </div>
              <div>
                <b style="color:var(--text-primary);">2. Jaringan Server Proxy ↔ ONT</b><br>
                • Agar tombol <b>🌐 Buka WebUI (Proxy)</b> &amp; <b>Probe</b> bisa langsung membuka ONT IP privat/PPPoE, server billing harus memiliki <b>route / VPN WireGuard/SSTP</b> menuju pool IP PPPoE di Router MikroTik.
              </div>
              <div>
                <b style="color:var(--text-primary);">3. Router MikroTik (Ping &amp; Tunnel NAT)</b><br>
                • Aktifkan <code>/ip service set api disabled=no port=8728</code> dengan user berhak <code>read,write,api,test</code> dan Mode Router = <b>LIVE</b>.<br>
                • Pastikan firewall WAN MikroTik mengizinkan port tunnel (<code>18080–18999/tcp</code>) saat memakai <b>🔀 NAT</b>.
              </div>
            </div>
          </div>
        ` : ''}
        ${mc ? `
          <div style="margin-top:10px;padding-top:10px;border-top:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;font-size:12px;">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <span class="badge ${Number(mc.is_online) === 1 ? 'badge-success' : 'badge-muted'}">${Number(mc.is_online) === 1 ? '● ONLINE' : '○ OFF'}</span>
              <b>${esc(mc.full_name)}</b>
              <span class="mono text-muted">${esc(mc.pppoe_username || mc.customer_code)}</span>
              <span>• ONT: <b>${esc(mc.ont_name || '-')}</b></span>
              ${opticalBadge(mc.rx_power_dbm)}
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;">
              <button type="button" class="btn btn-ghost btn-sm" style="padding:3px 9px;font-size:11px;" onclick="Views.saveCustomerOntTargetNow()">💾 Simpan Port/IP ke Pelanggan</button>
              <button type="button" class="btn btn-ghost btn-sm" style="padding:3px 9px;font-size:11px;" onclick="Views.openCustomerDrawer(${mc.id})">360° →</button>
            </div>
          </div>
        ` : ''}
      </div>

      <!-- EMBEDDED REVERSE PROXY CONSOLE (ACTIVE WHEN CLICKED) -->
      ${px ? `
        <div class="card">
          <div class="card-header" style="margin-bottom:10px;flex-wrap:wrap;">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <span class="badge badge-success">PROXY AKTIF</span>
              <h3 class="card-title">Remote WebUI ONT — <code class="mono">${esc(px.scheme)}://${esc(px.ip)}:${px.port}</code></h3>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;">
              <button type="button" class="btn btn-ghost btn-sm" onclick="Views.reloadRemoteOntFrame()">⟳ Muat Ulang</button>
              <a class="btn btn-primary btn-sm" href="${esc(px.proxy_url)}" target="_blank" rel="noopener">↗ Tab Penuh</a>
              <button type="button" class="btn btn-danger btn-sm" onclick="Views.closeRemoteOntFrame()">✕ Tutup</button>
            </div>
          </div>
          <div style="border:1px solid var(--border);border-radius:12px;overflow:hidden;background:#fff;">
            <iframe id="remoteOntProxyFrame" src="${esc(px.proxy_url)}" style="width:100%;height:580px;border:none;display:block;" referrerpolicy="no-referrer"></iframe>
          </div>
        </div>
      ` : ''}

      <!-- DIAGNOSTIC RESULTS (PROBE / PING) ONLY WHEN RUN -->
      ${(pr || pg) ? `
        <div class="grid-${pr && pg ? '2' : '1'}" style="margin-bottom:0;align-items:start;">
          ${pr ? `
            <div class="card">
              <div class="card-header" style="margin-bottom:8px;">
                <div>
                  <h3 class="card-title">Hasil Probe ONT — <code class="mono">${esc(pr.direct_url)}</code></h3>
                  <div class="card-subtitle">${esc(pr.detected_vendor || 'Generic ONT')} • ${esc(pr.default_creds_hint || '')}</div>
                </div>
                <div style="display:flex;gap:6px;align-items:center;">
                  <span class="badge ${pr.reachable ? 'badge-success' : 'badge-danger'}">${pr.reachable ? `OPEN • ${pr.latency_ms} ms` : 'UNREACHABLE'}</span>
                  <button type="button" class="btn btn-ghost btn-sm" onclick="Views.clearRemoteOntDiag('probe')">✕</button>
                </div>
              </div>
              ${(pr.port_scan && pr.port_scan.length) ? `
                <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px;">
                  ${pr.port_scan.map(ps => `
                    <button type="button" class="badge ${ps.open ? 'badge-success' : 'badge-muted'}" style="cursor:pointer;" onclick="Views.applyRemoteOntPreset(${ps.port}, '${ps.port === 443 || ps.port === 8443 ? 'https' : 'http'}')">
                      :${ps.port} (${esc(ps.label)}) ${ps.open ? '✓' : '✕'}
                    </button>
                  `).join('')}
                </div>
              ` : ''}
              <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;padding:8px 10px;border-radius:9px;background:var(--bg-elevated);border:1px solid var(--border);font-size:11.5px;">
                <code class="mono" style="color:var(--accent);word-break:break-all;">${esc(pr.routeros_nat_cli || '')}</code>
                <button type="button" class="btn btn-ghost btn-sm" onclick="Views.copyRemoteOntCli('${escJs(pr.routeros_nat_cli || '')}')">📋 Salin NAT</button>
              </div>
            </div>
          ` : ''}
          ${pg ? `
            <div class="card">
              <div class="card-header" style="margin-bottom:8px;">
                <div>
                  <h3 class="card-title">Ping dari ${esc(pg.router_name || 'Router')} → <code class="mono">${esc(pg.ip)}</code></h3>
                  <div class="card-subtitle">${esc(pg.message || '')}</div>
                </div>
                <div style="display:flex;gap:6px;align-items:center;">
                  <span class="badge ${pg.ok ? 'badge-success' : 'badge-danger'}">${pg.mode === 'live' ? 'LIVE' : 'SIMULATOR'}</span>
                  <button type="button" class="btn btn-ghost btn-sm" onclick="Views.clearRemoteOntDiag('ping')">✕</button>
                </div>
              </div>
              <div style="display:flex;gap:12px;font-size:12px;flex-wrap:wrap;">
                <span>Reply: <b class="mono">${pg.received || 0}/${pg.sent || 0}</b></span>
                <span>Loss: <b class="mono">${pg.packet_loss ?? 0}%</b></span>
                ${pg.avg_ms !== null && pg.avg_ms !== undefined ? `<span>Avg: <b class="mono">${pg.avg_ms} ms</b></span>` : ''}
              </div>
            </div>
          ` : ''}
        </div>
      ` : ''}

      <!-- MAIN TABBED ONLINE CUSTOMERS & CLICKABLE IP TABLE -->
      <div class="card">
        <div class="card-header" style="margin-bottom:12px;flex-wrap:wrap;gap:10px;">
          <div class="segmented-tabs">
            <button type="button" class="segmented-tab ${_roState.tab === 'online' ? 'active' : ''}" onclick="Views.switchRemoteOntTab('online')">● Pelanggan Online (${onlineCustomers.length})</button>
            <button type="button" class="segmented-tab ${_roState.tab === 'all' ? 'active' : ''}" onclick="Views.switchRemoteOntTab('all')">Semua Pelanggan (${customers.length})</button>
            <button type="button" class="segmented-tab ${_roState.tab === 'tunnels' ? 'active' : ''}" onclick="Views.switchRemoteOntTab('tunnels')">Tunnel NAT (${tunnels.length})</button>
            <button type="button" class="segmented-tab ${_roState.tab === 'history' ? 'active' : ''}" onclick="Views.switchRemoteOntTab('history')">Riwayat (${recents.length})</button>
          </div>
        </div>
        ${tabContent}
      </div>
    </div>
  `;
}

function toggleRemoteOntPrereq() {
  _roState.showPrereq = !_roState.showPrereq;
  const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
  if (el) renderRemoteOntView(el);
}

function switchRemoteOntTab(tab) {
  _roState.tab = tab;
  const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
  if (el) renderRemoteOntView(el);
}

function filterRemoteOntTable(val) {
  _roState.custFilter = String(val || '');
  const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
  if (el) {
    renderRemoteOntView(el);
    const inp = document.getElementById('roCustSearch');
    if (inp && typeof inp.focus === 'function') {
      inp.focus();
      if (typeof inp.setSelectionRange === 'function') {
        const len = String(inp.value || '').length;
        inp.setSelectionRange(len, len);
      }
    }
  }
}

function filterRemoteOntRouter(val) {
  _roState.routerFilter = String(val || 'all');
  const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
  if (el) renderRemoteOntView(el);
}

function _applyTargetMeta(ip, customerId, port, scheme, routerId) {
  const nextIp = String(ip || '').trim();
  const nextCust = customerId ? String(customerId) : '';
  const nextPort = Number(port || 80) || 80;
  const nextScheme = scheme || (nextPort === 443 || nextPort === 8443 ? 'https' : 'http');
  if (nextIp !== _roState.ip || nextCust !== _roState.customer_id || nextPort !== _roState.port || nextScheme !== _roState.scheme) {
    _roState.probeResult = null;
    _roState.pingResult = null;
    _roState.proxySession = null;
  }
  _roState.ip = nextIp;
  _roState.customer_id = nextCust;
  _roState.port = nextPort;
  _roState.scheme = nextScheme;
  _roState.router_id = routerId ? String(routerId) : '';
  const custs = _roState.cache?.customers || [];
  _roState.matchedCustomer = _roState.customer_id
    ? (custs.find(c => String(c.id) === String(_roState.customer_id)) || null)
    : (custs.find(c => c.resolved_ip === _roState.ip || c.static_ip === _roState.ip || c.ont_mgmt_ip === _roState.ip) || null);
}

async function quickRemoteOntByIp(ip, customerId = null, port = 80, scheme = 'http', routerId = '') {
  _applyTargetMeta(ip, customerId, port, scheme, routerId);
  await launchRemoteOntProxy(false);
}

async function quickProbeCustomerOnt(ip, customerId = null, port = 80, scheme = 'http', routerId = '') {
  _applyTargetMeta(ip, customerId, port, scheme, routerId);
  await runRemoteOntProbe(true);
}

async function quickPingCustomerOnt(ip, customerId = null, routerId = '', port = 80, scheme = 'http') {
  _applyTargetMeta(ip, customerId, port, scheme, routerId);
  await runRemoteOntPing();
}

async function quickTunnelCustomerOnt(ip, customerId = null, port = 80, scheme = 'http', routerId = '') {
  _applyTargetMeta(ip, customerId, port, scheme, routerId);
  await createRemoteOntTunnel();
}

function updateRemoteOntField(field, value) {
  if (field === 'port') _roState.port = Number(value || 80) || 80;
  else _roState[field] = String(value || '');
}

function applyRemoteOntPreset(port, scheme) {
  _roState.port = Number(port);
  _roState.scheme = scheme;
  const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
  if (el) renderRemoteOntView(el);
}

function clearRemoteOntDiag(kind) {
  if (kind === 'probe') _roState.probeResult = null;
  if (kind === 'ping') _roState.pingResult = null;
  const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
  if (el) renderRemoteOntView(el);
}

async function resolveRemoteOntByTypedIp() {
  const ip = (_roState.ip || document.getElementById('roIpInput')?.value || '').trim();
  if (!ip) { toast('Masukkan alamat IPv4 terlebih dahulu.', 'warning'); return; }
  try {
    const res = await api('remote_ont_resolve_ip', { params: { ip } });
    const d = res.data || {};
    _roState.ip = ip;
    _roState.probeResult = null;
    _roState.pingResult = null;
    _roState.proxySession = null;
    if (d.matched && d.customer) {
      _roState.matchedCustomer = d.customer;
      _roState.customer_id = String(d.customer.id);
      if (d.customer.ont_mgmt_port) _roState.port = Number(d.customer.ont_mgmt_port) || 80;
      if (d.customer.ont_mgmt_scheme) _roState.scheme = d.customer.ont_mgmt_scheme;
      if (d.customer.router_id) _roState.router_id = String(d.customer.router_id);
      toast(`IP ${ip} teridentifikasi milik ${d.customer.full_name}`, 'success');
    } else {
      _roState.matchedCustomer = null;
      _roState.customer_id = '';
      toast(`IP ${ip} tidak terikat pada pelanggan aktif (akses IP manual).`, 'info');
    }
    const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
    if (el) renderRemoteOntView(el);
  } catch (err) { toast(err.message, 'error'); }
}

async function runRemoteOntProbe(scanPorts = true) {
  const ip = (_roState.ip || document.getElementById('roIpInput')?.value || '').trim();
  if (!ip) { toast('Masukkan atau klik IP target ONT terlebih dahulu.', 'warning'); return; }
  try {
    const res = await api('remote_ont_probe', {
      method: 'POST',
      body: {
        ip,
        port: Number(_roState.port || 80),
        scheme: _roState.scheme || 'http',
        customer_id: _roState.customer_id ? Number(_roState.customer_id) : null,
        router_id: _roState.router_id ? Number(_roState.router_id) : null,
        scan_ports: scanPorts ? 1 : 0,
      },
    });
    _roState.probeResult = res.data;
    if (res.data?.customer && !_roState.matchedCustomer) {
      _roState.matchedCustomer = res.data.customer;
      _roState.customer_id = String(res.data.customer.id);
    }
    toast(res.data?.reachable ? `ONT ${ip}:${_roState.port} terjangkau (${res.data.latency_ms} ms)` : `IP ${ip}:${_roState.port} tidak terjangkau langsung dari server.`, res.data?.reachable ? 'success' : 'warning');
    const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
    if (el) remote_ont(el);
  } catch (err) { toast(err.message, 'error'); }
}

async function runRemoteOntPing() {
  const ip = (_roState.ip || document.getElementById('roIpInput')?.value || '').trim();
  if (!ip) { toast('Masukkan atau klik IP target ONT terlebih dahulu.', 'warning'); return; }
  try {
    const res = await api('remote_ont_ping', {
      method: 'POST',
      body: {
        ip,
        customer_id: _roState.customer_id ? Number(_roState.customer_id) : null,
        router_id: _roState.router_id ? Number(_roState.router_id) : null,
        count: 4,
      },
    });
    _roState.pingResult = res.data;
    toast(res.data?.message || 'Ping selesai.', res.data?.ok ? 'success' : 'warning');
    const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
    if (el) remote_ont(el);
  } catch (err) { toast(err.message, 'error'); }
}

async function launchRemoteOntProxy(newTab = false) {
  const ip = (_roState.ip || document.getElementById('roIpInput')?.value || '').trim();
  if (!ip) { toast('Masukkan atau klik IP target ONT terlebih dahulu.', 'warning'); return; }
  try {
    const res = await api('remote_ont_proxy_session', {
      method: 'POST',
      body: {
        ip,
        port: Number(_roState.port || 80),
        scheme: _roState.scheme || 'http',
        customer_id: _roState.customer_id ? Number(_roState.customer_id) : null,
      },
    });
    _roState.proxySession = res.data;
    if (newTab && res.data?.proxy_url) {
      window.open(res.data.proxy_url, '_blank', 'noopener');
    }
    const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
    if (el) remote_ont(el);
  } catch (err) { toast(err.message, 'error'); }
}

async function createRemoteOntTunnel() {
  const ip = (_roState.ip || document.getElementById('roIpInput')?.value || '').trim();
  if (!ip) { toast('Masukkan atau klik IP target ONT terlebih dahulu.', 'warning'); return; }
  try {
    const res = await api('remote_ont_tunnel_create', {
      method: 'POST',
      body: {
        ip,
        port: Number(_roState.port || 80),
        scheme: _roState.scheme || 'http',
        customer_id: _roState.customer_id ? Number(_roState.customer_id) : null,
        router_id: _roState.router_id ? Number(_roState.router_id) : null,
      },
    });
    _roState.tab = 'tunnels';
    toast(res.message || 'Tunnel DST-NAT aktif.', 'success');
    const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
    if (el) remote_ont(el);
  } catch (err) { toast(err.message, 'error'); }
}

async function closeRemoteOntTunnel(id) {
  if (!confirm('Tutup tunnel & hapus rule DST-NAT dari Router MikroTik?')) return;
  try {
    const res = await api('remote_ont_tunnel_close', { method: 'POST', body: { id } });
    toast(res.message || 'Tunnel ditutup.', 'success');
    const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
    if (el) remote_ont(el);
  } catch (err) { toast(err.message, 'error'); }
}

async function saveCustomerOntTargetNow() {
  if (!_roState.customer_id) { toast('Pilih pelanggan terlebih dahulu.', 'warning'); return; }
  try {
    const res = await api('remote_ont_save_target', {
      method: 'POST',
      body: {
        customer_id: Number(_roState.customer_id),
        ont_mgmt_ip: (_roState.ip || '').trim(),
        ont_mgmt_port: Number(_roState.port || 80),
        ont_mgmt_scheme: _roState.scheme || 'http',
      },
    });
    toast(res.message || 'Target ONT tersimpan.', 'success');
    const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
    if (el) remote_ont(el);
  } catch (err) { toast(err.message, 'error'); }
}

function reloadRemoteOntFrame() {
  const fr = document.getElementById('remoteOntProxyFrame');
  if (fr) fr.src = fr.src;
}

function closeRemoteOntFrame() {
  _roState.proxySession = null;
  const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
  if (el) renderRemoteOntView(el);
}

function copyRemoteOntCli(cmd) {
  if (cmd) copyCode(cmd);
}

export const exportsMap = {
  remote_ont,
  openRemoteOntByIp,
  toggleRemoteOntPrereq,
  switchRemoteOntTab,
  filterRemoteOntTable,
  filterRemoteOntRouter,
  quickRemoteOntByIp,
  quickProbeCustomerOnt,
  quickPingCustomerOnt,
  quickTunnelCustomerOnt,
  updateRemoteOntField,
  applyRemoteOntPreset,
  clearRemoteOntDiag,
  resolveRemoteOntByTypedIp,
  runRemoteOntProbe,
  runRemoteOntPing,
  launchRemoteOntProxy,
  createRemoteOntTunnel,
  closeRemoteOntTunnel,
  saveCustomerOntTargetNow,
  reloadRemoteOntFrame,
  closeRemoteOntFrame,
  copyRemoteOntCli,
};
