import { api, esc, escJs, opticalBadge, toast, openModal, closeModal, navigate, copyCode } from './shared.js?v=11.92';

// =========================================================================
// REMOTE OLT MULTI-BRAND MANAGER (HIOSO, HISFOCUS, VSOL, HSGQ, ZTE, CDATA, GLOBAL)
// =========================================================================
let _oltState = {
  brand: 'all',
  q: '',
  cache: null,
  activeOltId: 0,
  detailTab: 'console',
  detailCache: null,
  cliHistory: [],
};

const BRAND_ORDER = ['hioso', 'hisfocus', 'vsol', 'hsgq', 'zte', 'cdata', 'global'];

async function olt_remote(el) {
  const res = await api('olt_overview', { params: { brand: _oltState.brand, q: _oltState.q } });
  _oltState.cache = res.data || {};
  renderOltView(el);
}

function renderOltView(el) {
  const d = _oltState.cache || {};
  const s = d.summary || {};
  const catalog = d.brand_catalog || {};
  const bc = d.brand_counts || {};
  const items = d.items || [];

  el.innerHTML = `
    <div class="hr-top-bar">
      <div style="display:flex;align-items:center;gap:12px;">
        <div class="hr-period-ico" style="background:#eff6ff;color:#2563eb;">📡</div>
        <div>
          <h3 style="margin:0;font-size:17px;font-weight:800;">Remote OLT &amp; Multi-Brand Adapter</h3>
          <div class="text-muted" style="font-size:12px;">Kelola jarak jauh Hioso, Hisfocus, VSOL, HSGQ, ZTE, C-Data &amp; Global OLT (VPN DST-NAT MikroTik, Direct Public, Telnet/SSH, Web GUI &amp; SNMP)</div>
        </div>
      </div>
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <button type="button" class="btn btn-primary btn-sm" onclick="Views.openOltModal(0)">+ Tambah OLT Remote</button>
      </div>
    </div>

    <div class="grid-kpi" style="margin-top:14px;">
      <div class="kpi-card">
        <div class="kpi-label">TOTAL OLT TERDAFTAR</div>
        <div class="kpi-value" style="margin-top:6px;">${Number(s.total_olt || 0)}</div>
        <div class="kpi-meta">${Number(s.brands_supported || 7)} Brand didukung penuh</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label" style="color:#059669;">OLT ONLINE / STANDBY</div>
        <div class="kpi-value" style="color:#059669;margin-top:6px;">${Number(s.online_olt || 0)}</div>
        <div class="kpi-meta">Tunnel / Socket siap remote</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label" style="color:var(--rose);">OLT OFFLINE / TIMEOUT</div>
        <div class="kpi-value" style="color:var(--rose);margin-top:6px;">${Number(s.offline_olt || 0)}</div>
        <div class="kpi-meta">Periksa VPN atau gateway OLT</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label" style="color:#4f46e5;">KAPASITAS PORT PON</div>
        <div class="kpi-value" style="color:#4f46e5;margin-top:6px;">${Number(s.total_pon_ports || 0)} <span style="font-size:13px;font-weight:600;color:var(--text-muted);">PON</span></div>
        <div class="kpi-meta">EPON • GPON • XG-PON</div>
      </div>
    </div>

    <div class="card" style="margin-top:14px;">
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          <button type="button" class="hr-tab-btn ${_oltState.brand === 'all' ? 'active' : ''}" onclick="Views.setOltBrandFilter('all')">
            Semua Brand <span class="hr-tab-count">${Number(s.total_olt || 0)}</span>
          </button>
          ${BRAND_ORDER.map(bk => {
            const meta = catalog[bk] || { label: bk.toUpperCase() };
            return `
              <button type="button" class="hr-tab-btn ${_oltState.brand === bk ? 'active' : ''}" onclick="Views.setOltBrandFilter('${bk}')">
                ${esc(meta.label)} <span class="hr-tab-count">${Number(bc[bk] || 0)}</span>
              </button>
            `;
          }).join('')}
        </div>
        <div style="display:flex;gap:6px;align-items:center;">
          <input id="oltSearchInp" class="input input-sm" style="width:220px;" placeholder="🔍 Cari nama, IP, model OLT..." value="${esc(_oltState.q)}" onkeydown="if(event.key==='Enter')Views.applyOltSearch()">
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.applyOltSearch()">Cari</button>
        </div>
      </div>

      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>KODE &amp; NAMA OLT</th>
              <th>BRAND &amp; TEKNOLOGI</th>
              <th>METODE KONEKSI &amp; IP</th>
              <th>PORT &amp; PROTOKOL</th>
              <th>TELEMETRI &amp; ONT POP</th>
              <th>STATUS</th>
              <th class="text-right">AKSI REMOTE</th>
            </tr>
          </thead>
          <tbody>
            ${items.length ? items.map(o => {
              const on = o.status === 'online';
              const connBadge = o.connection_mode === 'vpn_mikrotik_nat'
                ? `🔐 VPN MikroTik (${esc(o.router_name || 'Router')})`
                : (o.connection_mode === 'direct_public' ? '🌐 Direct IP Publik' : (o.connection_mode === 'proxy_web' ? '🛡️ Reverse Proxy' : '📊 SNMP Telemetry'));
              return `
                <tr>
                  <td>
                    <div style="display:flex;align-items:center;gap:8px;">
                      <span class="badge badge-info mono">${esc(o.code)}</span>
                      <div>
                        <div style="font-weight:800;">${esc(o.name)}</div>
                        <div class="text-muted" style="font-size:11px;">${esc(o.pop_code || 'PUSAT')}${o.area_name ? ' • ' + esc(o.area_name) : ''}</div>
                      </div>
                    </div>
                  </td>
                  <td>
                    <span class="badge" style="background:${esc(o.brand_badge)};color:#fff;">${esc(o.brand_label)}</span>
                    <span class="badge badge-muted mono" style="margin-left:3px;">${esc(o.pon_tech)} • ${o.pon_ports} PON</span>
                    <div class="text-muted" style="font-size:11px;margin-top:3px;">${esc(o.model || '-')}</div>
                  </td>
                  <td>
                    <div style="font-size:11.5px;font-weight:700;">${connBadge}</div>
                    <div class="mono" style="font-size:11.5px;color:#4f46e5;">Target: ${esc(o.effective_host)}</div>
                    ${o.local_ip ? `<div class="text-muted mono" style="font-size:10.5px;">LAN OLT: ${esc(o.local_ip)}</div>` : ''}
                  </td>
                  <td class="mono" style="font-size:11px;">
                    <div>Web: <b>${esc(o.effective_web_port)}</b> (${esc(String(o.web_protocol).toUpperCase())})</div>
                    <div>Telnet: <b>${o.connection_mode === 'vpn_mikrotik_nat' ? o.nat_telnet_port : o.telnet_port}</b> • SSH: <b>${o.connection_mode === 'vpn_mikrotik_nat' ? o.nat_ssh_port : o.ssh_port}</b></div>
                    <div class="text-muted">SNMP ${esc(o.snmp_version)}: ${o.snmp_port}</div>
                  </td>
                  <td style="font-size:11.5px;">
                    <div>🌡️ <b>${o.board_temp_c}°C</b> • CPU <b>${o.cpu_pct}%</b></div>
                    <div class="text-muted">ONT POP: <b>${o.onu_summary?.online || 0}</b> Online / ${o.onu_summary?.total || 0} Total</div>
                  </td>
                  <td>
                    <span class="badge ${on ? 'badge-success' : 'badge-danger'}">${on ? '● ONLINE' : '● OFFLINE'}</span>
                    <div class="text-muted mono" style="font-size:10.5px;margin-top:2px;">${o.latency_ms || 0} ms</div>
                  </td>
                  <td class="text-right" style="white-space:nowrap;">
                    <div class="hr-row-actions" style="max-width:265px;">
                      <button type="button" class="btn btn-primary btn-xs" onclick="Views.openOltConsoleModal(${o.id})">🖥️ Console &amp; ONT</button>
                      <button type="button" class="btn btn-soft-green btn-xs" onclick="Views.testOltNow(${o.id})">⚡ Uji</button>
                      <a class="btn btn-soft-blue btn-xs" target="_blank" rel="noopener noreferrer" href="${esc(o.web_url)}">🌐 Web</a>
                      <button type="button" class="btn btn-ghost btn-xs" onclick="Views.openOltModal(${o.id})">✏️</button>
                      <button type="button" class="btn btn-danger-soft btn-xs" onclick="Views.deleteOltNow(${o.id}, '${escJs(o.name)}')">🗑️</button>
                    </div>
                  </td>
                </tr>
              `;
            }).join('') : '<tr><td colspan="7" class="text-center text-muted" style="padding:36px;">Belum ada perangkat OLT yang sesuai filter.</td></tr>'}
          </tbody>
        </table>
      </div>
    </div>
  `;
}

async function setOltBrandFilter(brand) {
  _oltState.brand = brand;
  const el = document.getElementById('viewContainer');
  if (el) await olt_remote(el);
}

async function applyOltSearch() {
  _oltState.q = document.getElementById('oltSearchInp')?.value || '';
  const el = document.getElementById('viewContainer');
  if (el) await olt_remote(el);
}

function openOltModal(id = 0) {
  const d = _oltState.cache || {};
  const catalog = d.brand_catalog || {};
  const modes = d.connection_modes || {};
  const routers = d.routers || [];
  const pops = d.pops || [];
  const existing = id ? (d.items || []).find(x => Number(x.id) === Number(id)) : null;

  const o = existing || {
    id: 0, name: '', brand: 'zte', model: 'ZXA10 C320', pon_tech: 'GPON', pon_ports: 16,
    pop_id: pops[0]?.id || 1, router_id: routers[0]?.id || '', area_name: '',
    connection_mode: 'vpn_mikrotik_nat', host: routers[0]?.vpn_ip || routers[0]?.host || '',
    local_ip: '192.168.100.10', web_protocol: 'http', web_port: 80, telnet_port: 23,
    ssh_port: 22, snmp_port: 161, nat_web_port: 8880, nat_telnet_port: 2323, nat_ssh_port: 2222,
    username: 'admin', password: '', snmp_version: 'v2c', snmp_community: 'public', notes: '',
  };

  openModal(o.id ? `✏️ Edit Remote OLT — ${esc(o.name)}` : '+ Tambah Perangkat OLT Remote', `
    <form id="oltSaveForm">
      <input type="hidden" name="id" value="${o.id || ''}">
      <div class="exr-modal-block">
        <div class="exr-modal-title">1. Identitas &amp; Brand OLT</div>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label">Brand / Vendor OLT *</label>
            <select id="oltBrandSel" class="input" name="brand" onchange="Views.onOltBrandChange(this.value)">
              ${BRAND_ORDER.map(bk => `<option value="${bk}" ${o.brand === bk ? 'selected' : ''}>${esc(catalog[bk]?.label || bk.toUpperCase())}</option>`).join('')}
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Nama / Label OLT *</label>
            <input class="input" name="name" required value="${esc(o.name)}" placeholder="Contoh: OLT Hioso BC1 / ZTE C320 Pusat">
          </div>
          <div class="form-group">
            <label class="form-label">Tipe / Model OLT</label>
            <input id="oltModelInp" class="input" name="model" list="oltModelDatalist" value="${esc(o.model || '')}" placeholder="HA7308 / HS-GQ / V1600D8 / C320 / FD1608S">
            <datalist id="oltModelDatalist">
              ${(catalog[o.brand]?.models || []).map(m => `<option value="${esc(m)}">`).join('')}
            </datalist>
          </div>
          <div class="form-group">
            <label class="form-label">Teknologi &amp; Jumlah Port PON</label>
            <div style="display:flex;gap:8px;">
              <select id="oltTechSel" class="input" name="pon_tech" style="flex:1;">
                ${['EPON', 'GPON', 'XG-PON', 'Combo'].map(t => `<option value="${t}" ${o.pon_tech === t ? 'selected' : ''}>${t}</option>`).join('')}
              </select>
              <input id="oltPortsInp" class="input mono" type="number" min="1" max="64" name="pon_ports" value="${Number(o.pon_ports || 8)}" style="width:90px;">
            </div>
          </div>
          <div class="form-group">
            <label class="form-label">POP Cabang</label>
            <select class="input" name="pop_id">
              ${pops.map(p => `<option value="${p.id}" ${Number(o.pop_id) === Number(p.id) ? 'selected' : ''}>${esc(p.code)} — ${esc(p.city)}</option>`).join('')}
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Area Coverage</label>
            <input class="input" name="area_name" value="${esc(o.area_name || '')}" placeholder="Contoh: BC 1 / Sirnajaya">
          </div>
        </div>
      </div>

      <div class="exr-modal-block">
        <div class="exr-modal-title">2. Metode Koneksi, Tunnel MikroTik &amp; Port</div>
        <div class="form-grid">
          <div class="form-group full">
            <label class="form-label">Metode Koneksi Remote *</label>
            <select id="oltConnModeSel" class="input" name="connection_mode" onchange="Views.onOltConnModeChange(this.value)">
              ${Object.entries(modes).map(([k, lbl]) => `<option value="${k}" ${o.connection_mode === k ? 'selected' : ''}>${esc(lbl)}</option>`).join('')}
            </select>
          </div>
          <div class="form-group" id="oltRouterTunnelWrap">
            <label class="form-label">Router MikroTik Tunnel (OpenVPN / NAS)</label>
            <select id="oltRouterSel" class="input" name="router_id" onchange="Views.onOltRouterPick()">
              <option value="">-- Tidak Menggunakan Router Tunnel --</option>
              ${routers.map(r => `<option value="${r.id}" data-ip="${esc(r.vpn_ip || r.host)}" ${Number(o.router_id) === Number(r.id) ? 'selected' : ''}>${esc(r.name)} (${esc(r.vpn_ip || r.host)})</option>`).join('')}
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">IP Remote / Tunnel / Publik *</label>
            <input id="oltHostInp" class="input mono" name="host" required value="${esc(o.host || '')}" placeholder="10.9.0.10 atau 103.x.x.x">
          </div>
          <div class="form-group">
            <label class="form-label">IP LAN OLT (Belakang MikroTik)</label>
            <input class="input mono" name="local_ip" value="${esc(o.local_ip || '')}" placeholder="Contoh: 192.168.100.10">
          </div>
          <div class="form-group">
            <label class="form-label">Protokol &amp; Port Web GUI Asli</label>
            <div style="display:flex;gap:6px;">
              <select class="input" name="web_protocol" style="width:95px;">
                <option value="http" ${o.web_protocol === 'http' ? 'selected' : ''}>HTTP</option>
                <option value="https" ${o.web_protocol === 'https' ? 'selected' : ''}>HTTPS</option>
              </select>
              <input id="oltWebPortInp" class="input mono" type="number" name="web_port" value="${Number(o.web_port || 80)}">
            </div>
          </div>
          <div class="form-group">
            <label class="form-label">Port CLI (Telnet / SSH)</label>
            <div style="display:flex;gap:6px;">
              <input id="oltTelnetInp" class="input mono" type="number" name="telnet_port" value="${Number(o.telnet_port || 23)}" title="Port Telnet">
              <input id="oltSshInp" class="input mono" type="number" name="ssh_port" value="${Number(o.ssh_port || 22)}" title="Port SSH">
            </div>
          </div>
          <div class="form-group" id="oltNatPortsWrap">
            <label class="form-label">Port DST-NAT Tunnel (Web / Telnet / SSH)</label>
            <div style="display:flex;gap:6px;">
              <input class="input mono" type="number" name="nat_web_port" value="${Number(o.nat_web_port || 8880)}" title="NAT Web">
              <input class="input mono" type="number" name="nat_telnet_port" value="${Number(o.nat_telnet_port || 2323)}" title="NAT Telnet">
              <input class="input mono" type="number" name="nat_ssh_port" value="${Number(o.nat_ssh_port || 2222)}" title="NAT SSH">
            </div>
          </div>
        </div>
      </div>

      <div class="exr-modal-block">
        <div class="exr-modal-title">3. Kredensial Login &amp; SNMP Telemetry</div>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label">Username OLT</label>
            <input id="oltUserInp" class="input mono" name="username" value="${esc(o.username || 'admin')}">
          </div>
          <div class="form-group">
            <label class="form-label">Password OLT ${o.id ? '(Kosongkan jika tetap)' : ''}</label>
            <input class="input mono" type="password" name="password" placeholder="${o.id ? '•••••••• (tersimpan)' : 'Password login OLT'}">
          </div>
          <div class="form-group">
            <label class="form-label">SNMP Version &amp; Port</label>
            <div style="display:flex;gap:6px;">
              <select class="input" name="snmp_version">
                <option value="v2c" ${o.snmp_version === 'v2c' ? 'selected' : ''}>SNMP v2c</option>
                <option value="v3" ${o.snmp_version === 'v3' ? 'selected' : ''}>SNMP v3</option>
              </select>
              <input id="oltSnmpInp" class="input mono" type="number" name="snmp_port" value="${Number(o.snmp_port || 161)}" style="width:90px;">
            </div>
          </div>
          <div class="form-group">
            <label class="form-label">SNMP Community String</label>
            <input class="input mono" name="snmp_community" value="${esc(o.snmp_community || 'public')}">
          </div>
        </div>
      </div>

      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">💾 Simpan Konfigurasi OLT</button>
      </div>
    </form>
  `, 700);

  onOltConnModeChange(o.connection_mode);
  document.getElementById('oltSaveForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    try {
      const res = await api('olt_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const vc = document.getElementById('viewContainer');
      if (vc) await olt_remote(vc);
    } catch (err) { toast(err.message, 'error'); }
  });
}

function onOltBrandChange(brand) {
  const meta = (_oltState.cache?.brand_catalog || {})[brand];
  if (!meta) return;
  const def = meta.defaults || {};
  const setVal = (id, v) => { const el = document.getElementById(id); if (el && v !== undefined) el.value = v; };
  setVal('oltTechSel', def.pon_tech);
  setVal('oltPortsInp', def.pon_ports);
  setVal('oltWebPortInp', def.web_port);
  setVal('oltTelnetInp', def.telnet_port);
  setVal('oltSshInp', def.ssh_port);
  setVal('oltSnmpInp', def.snmp_port);
  setVal('oltUserInp', def.username);
  const dl = document.getElementById('oltModelDatalist');
  if (dl) dl.innerHTML = (meta.models || []).map(m => `<option value="${esc(m)}">`).join('');
}

function onOltConnModeChange(mode) {
  const isVpn = mode === 'vpn_mikrotik_nat';
  const rw = document.getElementById('oltRouterTunnelWrap');
  const nw = document.getElementById('oltNatPortsWrap');
  if (rw) rw.style.opacity = isVpn ? '1' : '0.6';
  if (nw) nw.style.display = isVpn ? '' : 'none';
}

function onOltRouterPick() {
  const sel = document.getElementById('oltRouterSel');
  const opt = sel?.selectedOptions?.[0];
  const ip = opt?.dataset?.ip || '';
  const hostEl = document.getElementById('oltHostInp');
  if (ip && hostEl) hostEl.value = ip;
}

async function testOltNow(id) {
  try {
    const res = await api(`olt_test&id=${id}`, { method: 'POST' });
    toast(res.message, res.data?.live_reachable ? 'success' : 'info');
    const vc = document.getElementById('viewContainer');
    if (vc) await olt_remote(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function deleteOltNow(id, name) {
  if (!confirm(`Hapus perangkat OLT '${name}' beserta riwayat lognya?`)) return;
  try {
    const res = await api(`olt_delete&id=${id}`, { method: 'POST' });
    toast(res.message, 'warning');
    const vc = document.getElementById('viewContainer');
    if (vc) await olt_remote(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function openOltConsoleModal(id, tab = 'console') {
  _oltState.activeOltId = Number(id);
  _oltState.detailTab = tab;
  try {
    const res = await api('olt_detail', { params: { id } });
    _oltState.detailCache = res.data || {};
    _oltState.cliHistory = [`# Terhubung ke ${_oltState.detailCache.olt?.name} (${_oltState.detailCache.brand_meta?.label})`];
    renderOltConsoleModal();
  } catch (err) { toast(err.message, 'error'); }
}

function renderOltConsoleModal() {
  const d = _oltState.detailCache || {};
  const o = d.olt || {};
  const meta = d.brand_meta || {};
  const ports = d.pon_ports || [];
  const onus = d.onus || [];
  const logs = d.logs || [];
  const tab = _oltState.detailTab;

  let bodyHtml = '';
  if (tab === 'console') {
    const qCmds = meta.quick_cmds || [];
    bodyHtml = `
      <div style="margin-bottom:10px;display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
        <span class="text-muted" style="font-size:11px;font-weight:700;">Perintah Cepat ${esc(meta.label || 'OLT')}:</span>
        ${qCmds.map(c => `<button type="button" class="btn btn-soft-blue btn-xs" onclick="Views.runOltCli('${escJs(c.cmd)}')">${esc(c.label)}</button>`).join('')}
      </div>
      <div class="exr-terminal">
        <div class="exr-terminal-bar">
          <div style="display:flex;gap:8px;align-items:center;">
            <span class="badge badge-success">${esc(meta.label)} ${esc(o.pon_tech)}</span>
            <span class="mono" style="color:#e2e8f0;font-size:11.5px;">${esc(meta.prompt || 'OLT#')}</span>
          </div>
          <select id="oltCliProtoSel" class="input input-sm" style="width:120px;background:#0f172a;color:#e2e8f0;border-color:#334155;">
            <option value="telnet">Telnet</option>
            <option value="ssh">SSH</option>
          </select>
        </div>
        <textarea id="oltCliOutput" class="exr-code-area" readonly style="min-height:260px;">${esc(_oltState.cliHistory.join('\n\n'))}</textarea>
      </div>
      <form id="oltCliForm" style="display:flex;gap:8px;margin-top:10px;">
        <input id="oltCliInp" class="input mono" placeholder="Ketik perintah CLI OLT (mis. show onu info all)..." required>
        <button type="submit" class="btn btn-primary btn-sm">▶ Eksekusi</button>
      </form>
    `;
  } else if (tab === 'onu') {
    bodyHtml = `
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;flex-wrap:wrap;gap:8px;">
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          ${ports.slice(0, 8).map(p => `<span class="badge badge-muted mono">${esc(p.label)}: <b>${p.online}/${p.total_onu}</b> (${p.tx_dbm}dBm)</span>`).join('')}
        </div>
        <button type="button" class="btn btn-success btn-xs" onclick="Views.syncOltOptical(${o.id})">⚡ Sync ONT &amp; RX Power ke Pelanggan</button>
      </div>
      <div class="table-wrap" style="max-height:360px;overflow:auto;">
        <table class="data-table">
          <thead><tr><th>SLOT PON</th><th>SN / TIPE ONT</th><th>PELANGGAN &amp; ODP</th><th>OPTIK (RX)</th><th>STATUS</th><th class="text-right">AKSI</th></tr></thead>
          <tbody>
            ${onus.length ? onus.map(u => `
              <tr>
                <td class="mono" style="font-weight:700;">${esc(u.pon_slot)}</td>
                <td>
                  <div class="mono" style="font-weight:700;font-size:11.5px;">${esc(u.ont_serial)}</div>
                  <div class="text-muted" style="font-size:11px;">${esc(u.ont_name)}</div>
                </td>
                <td>
                  <div style="font-weight:700;">${esc(u.customer_code)} — ${esc(u.full_name)}</div>
                  <div class="text-muted" style="font-size:11px;">${esc(u.odp_code)} Port ${u.odp_port || '-'}</div>
                </td>
                <td>${opticalBadge(u.rx_power_dbm)}</td>
                <td><span class="badge ${u.status === 'online' ? 'badge-success' : 'badge-danger'}">${u.status === 'online' ? 'Online' : 'LOS / Off'}</span></td>
                <td class="text-right" style="white-space:nowrap;">
                  <button type="button" class="btn btn-ghost btn-xs" onclick="Views.rebootOltOnu(${o.id}, ${u.customer_id}, '${escJs(u.pon_slot)}')">↻ Reboot</button>
                </td>
              </tr>
            `).join('') : '<tr><td colspan="6" class="text-center text-muted" style="padding:24px;">Belum ada pelanggan terdaftar pada POP OLT ini.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;
  } else if (tab === 'nat') {
    const ep = d.nat_endpoints || {};
    bodyHtml = `
      <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin-bottom:12px;">
        <div style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:10px;">
          <div class="text-muted" style="font-size:10.5px;font-weight:700;">WEB GUI REMOTE</div>
          <div class="mono" style="font-size:11.5px;font-weight:700;word-break:break-all;">${esc(ep.web_url || '-')}</div>
        </div>
        <div style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:10px;">
          <div class="text-muted" style="font-size:10.5px;font-weight:700;">TELNET / SSH</div>
          <div class="mono" style="font-size:11.5px;font-weight:700;">${esc(ep.telnet || '-')}</div>
        </div>
        <div style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:10px;">
          <div class="text-muted" style="font-size:10.5px;font-weight:700;">IP LOKAL OLT</div>
          <div class="mono" style="font-size:11.5px;font-weight:700;">${esc(ep.local_ip || '-')}</div>
        </div>
      </div>
      <div class="exr-terminal">
        <div class="exr-terminal-bar">
          <span style="color:#e2e8f0;font-size:12px;font-weight:700;">Script NAT Tunnel MikroTik (Paste di New Terminal Winbox)</span>
          <button type="button" class="btn btn-primary btn-xs" onclick="Views.copyOltNatScript()">📋 Salin Script NAT</button>
        </div>
        <textarea id="oltNatScriptTxt" class="exr-code-area" readonly style="min-height:220px;">${esc(d.nat_script || '')}</textarea>
      </div>
    `;
  } else {
    bodyHtml = `
      <div class="table-wrap" style="max-height:360px;overflow:auto;">
        <table class="data-table">
          <thead><tr><th>WAKTU</th><th>AKSI</th><th>PERINTAH / DETAIL</th><th>OPERATOR</th></tr></thead>
          <tbody>
            ${logs.length ? logs.map(l => `
              <tr>
                <td class="mono" style="font-size:11px;white-space:nowrap;">${esc(l.created_at)}</td>
                <td><span class="badge ${l.status === 'success' ? 'badge-success' : 'badge-warning'}">${esc(l.action_type)}</span></td>
                <td>
                  <div class="mono" style="font-size:11px;font-weight:700;">${esc(l.command_text)}</div>
                  <div class="text-muted" style="font-size:11px;">${esc(String(l.output_text || '').slice(0, 140))}</div>
                </td>
                <td style="font-size:11.5px;">${esc(l.actor_name || 'System')}</td>
              </tr>
            `).join('') : '<tr><td colspan="4" class="text-center text-muted" style="padding:24px;">Belum ada riwayat remote log.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;
  }

  openModal(`🖥️ Remote OLT Workspace — ${esc(o.name)} (${esc(meta.label || o.brand)})`, `
    <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px;border-bottom:1px solid var(--border);padding-bottom:10px;">
      <button type="button" class="hr-tab-btn ${tab === 'console' ? 'active' : ''}" onclick="Views.switchOltDetailTab('console')">⌨️ CLI Terminal</button>
      <button type="button" class="hr-tab-btn ${tab === 'onu' ? 'active' : ''}" onclick="Views.switchOltDetailTab('onu')">📶 PON &amp; Daftar ONT (${onus.length})</button>
      <button type="button" class="hr-tab-btn ${tab === 'nat' ? 'active' : ''}" onclick="Views.switchOltDetailTab('nat')">🔐 Tunnel NAT MikroTik</button>
      <button type="button" class="hr-tab-btn ${tab === 'logs' ? 'active' : ''}" onclick="Views.switchOltDetailTab('logs')">📜 Log Remote (${logs.length})</button>
    </div>
    ${bodyHtml}
    <div class="modal-footer-bar">
      <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Tutup</button>
    </div>
  `, 820);

  if (tab === 'console') {
    document.getElementById('oltCliForm')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const cmd = document.getElementById('oltCliInp')?.value || '';
      await runOltCli(cmd);
    });
  }
}

function switchOltDetailTab(tab) {
  _oltState.detailTab = tab;
  renderOltConsoleModal();
}

async function runOltCli(command) {
  const cmd = String(command || '').trim();
  if (!cmd || !_oltState.activeOltId) return;
  const proto = document.getElementById('oltCliProtoSel')?.value || 'telnet';
  try {
    const res = await api('olt_exec_cli', { method: 'POST', body: { olt_id: _oltState.activeOltId, command: cmd, protocol: proto } });
    const out = res.data?.output || '';
    _oltState.cliHistory.push(out);
    const inp = document.getElementById('oltCliInp');
    if (inp) inp.value = '';
    const area = document.getElementById('oltCliOutput');
    if (area) {
      area.value = _oltState.cliHistory.join('\n\n');
      area.scrollTop = area.scrollHeight;
    }
  } catch (err) { toast(err.message, 'error'); }
}

async function rebootOltOnu(oltId, customerId, ponSlot) {
  if (!confirm(`Kirim perintah Reboot ONT pada slot ${ponSlot}?`)) return;
  try {
    const res = await api('olt_onu_reboot', { method: 'POST', body: { olt_id: oltId, customer_id: customerId, pon_slot: ponSlot } });
    toast(res.message, 'success');
    await openOltConsoleModal(oltId, 'onu');
  } catch (err) { toast(err.message, 'error'); }
}

async function syncOltOptical(oltId) {
  try {
    const res = await api('olt_sync_optical', { method: 'POST', body: { olt_id: oltId } });
    toast(res.message, 'success');
    await openOltConsoleModal(oltId, 'onu');
    const vc = document.getElementById('viewContainer');
    if (vc) await olt_remote(vc);
  } catch (err) { toast(err.message, 'error'); }
}

function copyOltNatScript() {
  const txt = document.getElementById('oltNatScriptTxt')?.value || '';
  copyCode(txt);
}

export const exportsMap = {
  olt_remote,
  setOltBrandFilter,
  applyOltSearch,
  openOltModal,
  onOltBrandChange,
  onOltConnModeChange,
  onOltRouterPick,
  testOltNow,
  deleteOltNow,
  openOltConsoleModal,
  switchOltDetailTab,
  runOltCli,
  rebootOltOnu,
  syncOltOptical,
  copyOltNatScript,
};
export default exportsMap;
