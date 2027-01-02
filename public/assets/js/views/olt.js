import { api, esc, escJs, opticalBadge, toast, openModal, closeModal, copyCode } from './shared.js?v=12.60';

// =========================================================================
// REMOTE OLT MULTI-BRAND MANAGER (EPON & GPON • HIOSO, HISFOCUS, VSOL, HSGQ, ZTE, CDATA, GLOBAL)
// =========================================================================
let _oltState = {
  brand: 'all',
  pon_tech: 'ALL',
  q: '',
  cache: null,
  activeOltId: 0,
  detailTab: 'console',
  detailCache: null,
  cliHistory: [],
  provScript: '',
  onuPonFilter: 'all',
  onuSearch: '',
  onuStatusFilter: 'all',
};

const BRAND_ORDER = ['hioso', 'hisfocus', 'vsol', 'hsgq', 'zte', 'cdata', 'global'];
const TECH_ORDER = ['EPON', 'GPON', 'XG-PON', 'Combo'];

async function olt_remote(el) {
  const res = await api('olt_overview', {
    params: { brand: _oltState.brand, pon_tech: _oltState.pon_tech, q: _oltState.q },
  });
  _oltState.cache = res.data || {};
  renderOltView(el);
}

function renderOltView(el) {
  const d = _oltState.cache || {};
  const s = d.summary || {};
  const catalog = d.brand_catalog || {};
  const bc = d.brand_counts || {};
  const tc = d.tech_counts || {};
  const items = d.items || [];

  el.innerHTML = `
    <div class="hr-top-bar">
      <div style="display:flex;align-items:center;gap:12px;">
        <div class="hr-period-ico" style="background:#eff6ff;color:#2563eb;">📡</div>
        <div>
          <h3 style="margin:0;font-size:17px;font-weight:800;">Remote OLT &amp; Multi-Brand Adapter (EPON / GPON)</h3>
          <div class="text-muted" style="font-size:12px;">Kelola jarak jauh EPON &amp; GPON untuk Hioso, Hisfocus, VSOL, HSGQ, ZTE, C-Data &amp; Global OLT via VPN MikroTik NAT, Web GUI, CLI &amp; SNMP</div>
        </div>
      </div>
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <button type="button" class="btn btn-soft-blue btn-sm" onclick="Views.openOltModal(0, 'EPON')">+ Tambah OLT EPON</button>
        <button type="button" class="btn btn-primary btn-sm" onclick="Views.openOltModal(0, 'GPON')">+ Tambah OLT GPON</button>
      </div>
    </div>

    <div class="grid-kpi" style="margin-top:14px;">
      <div class="kpi-card">
        <div class="kpi-label">TOTAL OLT TERDAFTAR</div>
        <div class="kpi-value" style="margin-top:6px;">${Number(s.total_olt || 0)}</div>
        <div class="kpi-meta">🔵 ${Number(s.epon_count || 0)} EPON • 🟢 ${Number(s.gpon_count || 0)} GPON</div>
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
        <div class="kpi-meta">${Number(s.brands_supported || 7)} Brand • EPON &amp; GPON</div>
      </div>
    </div>

    <div class="card" style="margin-top:14px;">
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;padding-bottom:10px;margin-bottom:10px;border-bottom:1px solid var(--border);">
        <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
          <span class="text-muted" style="font-size:11px;font-weight:800;text-transform:uppercase;">Teknologi PON:</span>
          <button type="button" class="hr-tab-btn ${_oltState.pon_tech === 'ALL' ? 'active' : ''}" onclick="Views.setOltTechFilter('ALL')">
            Semua <span class="hr-tab-count">${Number(s.total_olt || 0)}</span>
          </button>
          <button type="button" class="hr-tab-btn ${_oltState.pon_tech === 'EPON' ? 'active' : ''}" onclick="Views.setOltTechFilter('EPON')">
            🔵 EPON <span style="font-size:10.5px;opacity:.75;">(1.25G • 1:64)</span> <span class="hr-tab-count">${Number(tc.EPON || 0)}</span>
          </button>
          <button type="button" class="hr-tab-btn ${_oltState.pon_tech === 'GPON' ? 'active' : ''}" onclick="Views.setOltTechFilter('GPON')">
            🟢 GPON <span style="font-size:10.5px;opacity:.75;">(2.5G • 1:128)</span> <span class="hr-tab-count green">${Number(tc.GPON || 0)}</span>
          </button>
          ${(Number(tc['XG-PON'] || 0) > 0 || _oltState.pon_tech === 'XG-PON') ? `
            <button type="button" class="hr-tab-btn ${_oltState.pon_tech === 'XG-PON' ? 'active' : ''}" onclick="Views.setOltTechFilter('XG-PON')">
              🟣 XG-PON <span class="hr-tab-count">${Number(tc['XG-PON'] || 0)}</span>
            </button>` : ''}
          ${(Number(tc.Combo || 0) > 0 || _oltState.pon_tech === 'Combo') ? `
            <button type="button" class="hr-tab-btn ${_oltState.pon_tech === 'Combo' ? 'active' : ''}" onclick="Views.setOltTechFilter('Combo')">
              ⚡ Combo <span class="hr-tab-count">${Number(tc.Combo || 0)}</span>
            </button>` : ''}
        </div>
        <div style="display:flex;gap:6px;align-items:center;">
          <input id="oltSearchInp" class="input input-sm" style="width:220px;" placeholder="🔍 Cari nama, IP, model OLT..." value="${esc(_oltState.q)}" onkeydown="if(event.key==='Enter')Views.applyOltSearch()">
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.applyOltSearch()">Cari</button>
        </div>
      </div>

      <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px;align-items:center;">
        <span class="text-muted" style="font-size:11px;font-weight:800;text-transform:uppercase;">Brand OLT:</span>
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
              const techCls = o.pon_tech === 'EPON' ? 'badge-info' : (o.pon_tech === 'GPON' ? 'badge-success' : 'badge-purple');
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
                    <span class="badge ${techCls} mono" style="margin-left:3px;">${esc(o.pon_tech)} • ${o.pon_ports} PON</span>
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
                    <span class="badge ${on ? 'badge-success' : (o.status === 'standby' ? 'badge-warning' : 'badge-danger')}">${on ? '● ONLINE' : (o.status === 'standby' ? '⏳ STANDBY VPN' : '● OFFLINE')}</span>
                    <div class="text-muted mono" style="font-size:10.5px;margin-top:2px;">${o.latency_ms ? (o.latency_ms + ' ms') : (o.status === 'standby' ? 'VPN standby' : 'Timeout')}</div>
                  </td>
                  <td class="text-right" style="white-space:nowrap;">
                    <div class="hr-row-actions" style="max-width:275px;">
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

async function setOltTechFilter(tech) {
  _oltState.pon_tech = tech;
  const el = document.getElementById('viewContainer');
  if (el) await olt_remote(el);
}

async function applyOltSearch() {
  _oltState.q = document.getElementById('oltSearchInp')?.value || '';
  const el = document.getElementById('viewContainer');
  if (el) await olt_remote(el);
}

function renderTechInfoNote(tech, brand) {
  const specs = (_oltState.cache?.tech_specs || {})[tech] || {};
  const catalog = _oltState.cache?.brand_catalog || {};
  const bMeta = catalog[brand] || {};
  const supported = !bMeta.tech || bMeta.tech.includes(tech);
  return `
    <div style="margin-top:8px;padding:9px 12px;border-radius:10px;background:${supported ? '#eff6ff' : '#fffbeb'};border:1px solid ${supported ? '#bfdbfe' : '#fde68a'};font-size:11.5px;">
      <div><b>${esc(specs.label || tech)}:</b> ${esc(specs.speed || '')} • <b>${esc(specs.split_ratio || '')}</b></div>
      <div class="text-muted" style="margin-top:2px;">Autentikasi: <b>${esc(specs.auth_mode || '')}</b> • Range Optik: <b>${esc(specs.rx_range || '-8 s/d -28 dBm')}</b></div>
      ${!supported ? `<div style="color:#b45309;font-weight:700;margin-top:4px;">⚠️ Brand ${esc(bMeta.label || brand)} utamanya memakai ${esc((bMeta.tech || []).join('/'))}. Pertimbangkan brand yang mendukung ${esc(tech)} (seperti VSOL, HSGQ, C-Data, Hisfocus, atau Global).</div>` : ''}
    </div>
  `;
}

function openOltModal(id = 0, presetTech = '') {
  const d = _oltState.cache || {};
  const catalog = d.brand_catalog || {};
  const modes = d.connection_modes || {};
  const routers = d.routers || [];
  const pops = d.pops || [];
  const existing = id ? (d.items || []).find(x => Number(x.id) === Number(id)) : null;

  const initPopId = pops[0]?.id || 1;
  const popMatchedRouter = routers.find(r => Number(r.pop_id) === Number(initPopId)) || routers[0] || null;
  const initTech = existing ? existing.pon_tech : (presetTech === 'EPON' || presetTech === 'GPON' ? presetTech : 'GPON');
  const initBrand = existing ? existing.brand : (initTech === 'EPON' ? 'hsgq' : 'zte');
  const initModel = existing ? existing.model : ((catalog[initBrand]?.tech_models?.[initTech]?.[0]) || (catalog[initBrand]?.models?.[0]) || '');

  const o = existing || {
    id: 0, name: '', brand: initBrand, model: initModel, pon_tech: initTech, pon_ports: initTech === 'GPON' ? 16 : 8,
    pop_id: initPopId, router_id: popMatchedRouter?.id || '', area_name: '',
    connection_mode: 'vpn_mikrotik_nat', host: popMatchedRouter?.vpn_ip || popMatchedRouter?.host || '',
    local_ip: '192.168.100.10', web_protocol: catalog[initBrand]?.defaults?.web_protocol || (initBrand === 'zte' ? 'https' : 'http'),
    web_port: catalog[initBrand]?.defaults?.web_port || 80, telnet_port: 23,
    ssh_port: 22, snmp_port: 161, nat_web_port: 8880, nat_telnet_port: 2323, nat_ssh_port: 2222,
    username: catalog[initBrand]?.defaults?.username || 'admin', password: '', snmp_version: 'v2c', snmp_community: 'public', notes: '',
  };

  openModal(o.id ? `✏️ Edit Remote OLT (${esc(o.pon_tech)}) — ${esc(o.name)}` : `+ Tambah Perangkat OLT (${esc(o.pon_tech)})`, `
    <form id="oltSaveForm">
      <input type="hidden" name="id" value="${o.id || ''}">
      <input type="hidden" id="oltTechInp" name="pon_tech" value="${esc(o.pon_tech)}">

      <div class="exr-modal-block">
        <div class="exr-modal-title">1. Pilih Teknologi PON (Cerdas Otomatis Sesuaikan Protokol &amp; Model)</div>
        <div style="display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px;">
          ${TECH_ORDER.map(t => {
            const ic = t === 'EPON' ? '🔵' : (t === 'GPON' ? '🟢' : (t === 'XG-PON' ? '🟣' : '⚡'));
            const sub = t === 'EPON' ? '1.25G • MAC/OAM' : (t === 'GPON' ? '2.5G • SN/OMCI' : (t === 'XG-PON' ? '10G PON' : 'EPON + GPON'));
            return `
              <button type="button" data-tech-btn="${t}" class="hr-prov-card ${o.pon_tech === t ? 'selected' : ''}" style="padding:10px;text-align:left;" onclick="Views.selectOltModalTech('${t}')">
                <div style="font-weight:800;font-size:12.5px;">${ic} ${t}</div>
                <div class="text-muted" style="font-size:10.5px;margin-top:2px;">${sub}</div>
              </button>
            `;
          }).join('')}
        </div>
        <div id="oltTechSpecNote">${renderTechInfoNote(o.pon_tech, o.brand)}</div>
      </div>

      <div class="exr-modal-block">
        <div class="exr-modal-title">2. Brand, Tipe &amp; Lokasi OLT</div>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label">Brand / Vendor OLT *</label>
            <select id="oltBrandSel" class="input" name="brand" onchange="Views.onOltBrandChange(this.value)">
              ${BRAND_ORDER.map(bk => {
                const m = catalog[bk] || {};
                const supp = (m.tech || []).join('/');
                return `<option value="${bk}" ${o.brand === bk ? 'selected' : ''}>${esc(m.label || bk)} (${esc(supp)})</option>`;
              }).join('')}
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Nama / Label OLT *</label>
            <input class="input" name="name" required value="${esc(o.name)}" placeholder="Contoh: OLT Hioso EPON BC1 / ZTE C320 GPON">
          </div>
          <div class="form-group">
            <label class="form-label">Tipe / Model OLT (Sesuai Teknologi)</label>
            <input id="oltModelInp" class="input" name="model" list="oltModelDatalist" value="${esc(o.model || '')}" placeholder="Pilih atau ketik model...">
            <datalist id="oltModelDatalist">
              ${(catalog[o.brand]?.tech_models?.[o.pon_tech] || catalog[o.brand]?.models || []).map(m => `<option value="${esc(m)}">`).join('')}
            </datalist>
          </div>
          <div class="form-group">
            <label class="form-label">Jumlah Port PON &amp; Area</label>
            <div style="display:flex;gap:8px;">
              <input id="oltPortsInp" class="input mono" type="number" min="1" max="64" name="pon_ports" value="${Number(o.pon_ports || 8)}" style="width:90px;" title="Jumlah Port PON">
              <input class="input" name="area_name" value="${esc(o.area_name || '')}" placeholder="Area Coverage (mis. BC 1)">
            </div>
          </div>
          <div class="form-group full">
            <label class="form-label">POP Cabang</label>
            <select id="oltPopSel" class="input" name="pop_id" onchange="Views.onOltPopChange(this.value)">
              ${pops.map(p => `<option value="${p.id}" ${Number(o.pop_id) === Number(p.id) ? 'selected' : ''}>${esc(p.code)} — ${esc(p.city)}</option>`).join('')}
            </select>
          </div>
        </div>
      </div>

      <div class="exr-modal-block">
        <div class="exr-modal-title">3. Metode Koneksi, Tunnel MikroTik &amp; Port</div>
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
              ${routers.map(r => `<option value="${r.id}" data-pop="${Number(r.pop_id || 1)}" data-ip="${esc(r.vpn_ip || r.host)}" ${Number(o.router_id) === Number(r.id) ? 'selected' : ''}>${esc(r.name)} (${esc(r.vpn_ip || r.host)})</option>`).join('')}
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">IP Remote / Tunnel / Publik *</label>
            <input id="oltHostInp" class="input mono" name="host" required value="${esc(o.host || '')}" placeholder="10.218.42.201 atau 103.x.x.x">
          </div>
          <div class="form-group">
            <label class="form-label">IP LAN OLT (Belakang MikroTik)</label>
            <input class="input mono" name="local_ip" value="${esc(o.local_ip || '')}" placeholder="Contoh: 192.168.100.10">
          </div>
          <div class="form-group">
            <label class="form-label">Protokol &amp; Port Web GUI Asli</label>
            <div style="display:flex;gap:6px;">
              <select id="oltWebProtoSel" class="input" name="web_protocol" style="width:95px;">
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
        <div class="exr-modal-title">4. Kredensial Login &amp; SNMP Telemetry</div>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label">Username OLT</label>
            <input id="oltUserInp" class="input mono" name="username" value="${esc(o.username || 'admin')}">
          </div>
          <div class="form-group">
            <label class="form-label">Password OLT ${o.id ? '(Kosongkan jika tetap)' : ''}</label>
            <div style="display:flex;gap:6px;align-items:center;">
              <input id="oltPassInp" class="input mono" type="password" name="password" placeholder="${o.id ? '•••••••• (tersimpan)' : 'Password login OLT'}" autocomplete="new-password">
              <button type="button" class="btn btn-ghost btn-sm" style="padding:7px 9px;flex-shrink:0;" title="Lihat / Sembunyikan" onclick="const inp=document.getElementById('oltPassInp');if(inp){inp.type=inp.type==='password'?'text':'password';}">👁</button>
            </div>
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
  `, 720);

  onOltConnModeChange(o.connection_mode);
  document.getElementById('oltSaveForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    try {
      const res = await api('olt_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      if (o.id && Number(_oltState.activeOltId) === Number(o.id) && document.getElementById('oltConsoleWorkspaceFlag')) {
        await openOltConsoleModal(o.id, _oltState.detailTab);
      } else {
        const vc = document.getElementById('viewContainer');
        if (vc) await olt_remote(vc);
      }
    } catch (err) { toast(err.message, 'error'); }
  });
}

function selectOltModalTech(tech) {
  const inp = document.getElementById('oltTechInp');
  if (inp) inp.value = tech;
  document.querySelectorAll('[data-tech-btn]').forEach(btn => {
    btn.classList.toggle('selected', btn.getAttribute('data-tech-btn') === tech);
  });

  const brandSel = document.getElementById('oltBrandSel');
  let brand = brandSel?.value || 'zte';
  const catalog = _oltState.cache?.brand_catalog || {};
  // Smart compatibility assist: if creating new OLT and current brand does NOT support chosen tech, pick best default brand
  const isNew = !document.querySelector('#oltSaveForm input[name="id"]')?.value;
  if (isNew && catalog[brand] && !(catalog[brand].tech || []).includes(tech)) {
    brand = tech === 'EPON' ? 'hsgq' : 'zte';
    if (brandSel) brandSel.value = brand;
    onOltBrandChange(brand, true);
  }

  const meta = catalog[brand] || {};
  const tModels = meta.tech_models?.[tech] || meta.models || [];
  const dl = document.getElementById('oltModelDatalist');
  if (dl) dl.innerHTML = tModels.map(m => `<option value="${esc(m)}">`).join('');
  const mInp = document.getElementById('oltModelInp');
  if (isNew && mInp && tModels[0]) mInp.value = tModels[0];
  const noteEl = document.getElementById('oltTechSpecNote');
  if (noteEl) noteEl.innerHTML = renderTechInfoNote(tech, brand);
}

function onOltBrandChange(brand, keepTech = false) {
  const meta = (_oltState.cache?.brand_catalog || {})[brand];
  if (!meta) return;
  const def = meta.defaults || {};
  const curTech = document.getElementById('oltTechInp')?.value || def.pon_tech || 'EPON';
  const effTech = (!keepTech && meta.tech && !meta.tech.includes(curTech)) ? (def.pon_tech || meta.tech[0]) : curTech;

  if (!keepTech && effTech !== curTech) {
    const inp = document.getElementById('oltTechInp');
    if (inp) inp.value = effTech;
    document.querySelectorAll('[data-tech-btn]').forEach(btn => {
      btn.classList.toggle('selected', btn.getAttribute('data-tech-btn') === effTech);
    });
  }

  const setVal = (id, v) => { const el = document.getElementById(id); if (el && v !== undefined) el.value = v; };
  setVal('oltPortsInp', def.pon_ports);
  setVal('oltWebProtoSel', def.web_protocol || (brand === 'zte' ? 'https' : 'http'));
  setVal('oltWebPortInp', def.web_port);
  setVal('oltTelnetInp', def.telnet_port);
  setVal('oltSshInp', def.ssh_port);
  setVal('oltSnmpInp', def.snmp_port);
  setVal('oltUserInp', def.username);

  const tModels = meta.tech_models?.[effTech] || meta.models || [];
  const dl = document.getElementById('oltModelDatalist');
  if (dl) dl.innerHTML = tModels.map(m => `<option value="${esc(m)}">`).join('');
  const mInp = document.getElementById('oltModelInp');
  if (mInp && tModels[0]) mInp.value = tModels[0];
  const noteEl = document.getElementById('oltTechSpecNote');
  if (noteEl) noteEl.innerHTML = renderTechInfoNote(effTech, brand);
}

function onOltPopChange(popId) {
  const isNew = !document.querySelector('#oltSaveForm input[name="id"]')?.value;
  if (!isNew) return;
  const rSel = document.getElementById('oltRouterSel');
  if (!rSel) return;
  const match = Array.from(rSel.options).find(opt => opt.value && Number(opt.dataset.pop || 0) === Number(popId));
  if (match) {
    rSel.value = match.value;
    onOltRouterPick();
  }
}

function onOltConnModeChange(mode) {
  const isVpn = mode === 'vpn_mikrotik_nat';
  const rw = document.getElementById('oltRouterTunnelWrap');
  const nw = document.getElementById('oltNatPortsWrap');
  const rSel = document.getElementById('oltRouterSel');
  if (rw) rw.style.display = isVpn ? '' : 'none';
  if (rSel && !isVpn) rSel.value = '';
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
    toast(res.message, res.data?.live_reachable ? 'success' : 'error');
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
  _oltState.provScript = '';
  _oltState.onuPonFilter = 'all';
  _oltState.onuSearch = '';
  _oltState.onuStatusFilter = 'all';
  try {
    const res = await api('olt_detail', { params: { id } });
    _oltState.detailCache = res.data || {};
    _oltState.cliHistory = [`# Terhubung ke ${_oltState.detailCache.olt?.name} (${_oltState.detailCache.brand_meta?.label} • ${_oltState.detailCache.olt?.pon_tech})`];
    closeModal();
    renderOltConsoleModal();
  } catch (err) { toast(err.message, 'error'); }
}

function closeOltWorkspace() {
  const vc = document.getElementById('viewContainer');
  if (vc) renderOltView(vc);
}

function renderOltConsoleModal() {
  const d = _oltState.detailCache || {};
  const o = d.olt || {};
  const meta = d.brand_meta || {};
  const tSpec = d.tech_spec || {};
  const ports = d.pon_ports || [];
  const onus = d.onus || [];
  const pkgs = d.packages || [];
  const logs = d.logs || [];
  const tab = _oltState.detailTab;

  let bodyHtml = '';
  if (tab === 'console') {
    const qCmds = meta.quick_cmds || [];
    bodyHtml = `
      <div class="card">
        <div style="margin-bottom:10px;display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
          <span class="text-muted" style="font-size:11px;font-weight:700;">Perintah Cepat ${esc(meta.label || 'OLT')} [${esc(o.pon_tech)}]:</span>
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
          <textarea id="oltCliOutput" class="exr-code-area" readonly style="min-height:340px;">${esc(_oltState.cliHistory.join('\n\n'))}</textarea>
        </div>
        <form id="oltCliForm" style="display:flex;gap:8px;margin-top:10px;">
          <input id="oltCliInp" class="input mono" placeholder="Ketik perintah CLI OLT (mis. ${esc(qCmds[0]?.cmd || 'show onu info')})..." required>
          <button type="submit" class="btn btn-primary btn-sm">▶ Eksekusi</button>
        </form>
      </div>
    `;
  } else if (tab === 'provision') {
    const defTech = o.pon_tech === 'EPON' ? 'EPON' : 'GPON';
    bodyHtml = `
      <div class="card">
        <form id="oltProvForm">
          <input type="hidden" name="olt_id" value="${o.id}">
          <div class="form-grid" style="margin-bottom:12px;">
            <div class="form-group">
              <label class="form-label">Teknologi Provisioning PON</label>
              <select id="provTechSel" class="input input-sm" name="pon_tech" onchange="Views.onProvTechChange(this.value)">
                <option value="EPON" ${defTech === 'EPON' ? 'selected' : ''}>🔵 EPON (MAC / CTC-OAM Auth)</option>
                <option value="GPON" ${defTech === 'GPON' ? 'selected' : ''}>🟢 GPON (SN / OMCI + T-CONT/GEM)</option>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">Ambil Data Pelanggan / ONT</label>
              <select id="provCustSel" class="input input-sm" onchange="Views.prefillProvFromCustomer(this.value)">
                <option value="">-- Input Manual / Baru --</option>
                ${onus.map(u => `<option value="${u.customer_id}" data-name="${esc(u.full_name)}" data-sn="${esc(u.ont_serial)}" data-user="${esc(u.pppoe_username)}" data-pon="${u.pon_port}" data-onu="${u.onu_index}">${esc(u.customer_code)} — ${esc(u.full_name)} (${esc(u.ont_serial)})</option>`).join('')}
              </select>
            </div>
            <div class="form-group">
              <label class="form-label" id="provSnLbl">${defTech === 'EPON' ? 'MAC Address ONU *' : 'Serial Number (SN) ONT *'}</label>
              <input id="provSnInp" class="input input-sm mono" name="sn_or_mac" required value="${defTech === 'EPON' ? 'a4:be:2b:11:22:33' : 'ZTEG88A12F09'}">
            </div>
            <div class="form-group">
              <label class="form-label">PON Port / ONU ID / VLAN</label>
              <div style="display:flex;gap:6px;">
                <input id="provPonInp" class="input input-sm mono" type="number" min="1" max="${o.pon_ports || 16}" name="pon_port" value="1" title="PON Port">
                <input id="provOnuInp" class="input input-sm mono" type="number" min="1" max="128" name="onu_id" value="1" title="ONU ID">
                <input id="provVlanInp" class="input input-sm mono" type="number" min="1" max="4094" name="vlan_id" value="100" title="VLAN ID">
              </div>
            </div>
            <div class="form-group">
              <label class="form-label">Mode ONT &amp; Nama Pelanggan</label>
              <div style="display:flex;gap:6px;">
                <select class="input input-sm" name="line_mode">
                  <option value="bridge">Bridge (PPPoE via Router)</option>
                  <option value="router_pppoe">Router WAN PPPoE di ONT</option>
                </select>
                <input id="provNameInp" class="input input-sm" name="customer_name" placeholder="Nama / Kode" value="Pelanggan_Baru">
              </div>
            </div>
            <div class="form-group">
              <label class="form-label">Profil Bandwidth Paket</label>
              <select id="provPkgSel" class="input input-sm" onchange="Views.onProvPkgPick(this)">
                ${pkgs.length ? pkgs.map(p => `<option value="${p.id}" data-down="${p.speed_down_mbps}" data-up="${p.speed_up_mbps}">${esc(p.name)} (${p.speed_down_mbps}M / ${p.speed_up_mbps}M)</option>`).join('') : '<option value="" data-down="50" data-up="20">Standar 50M / 20M</option>'}
              </select>
              <input type="hidden" id="provDownInp" name="speed_down_mbps" value="${pkgs[0]?.speed_down_mbps || 50}">
              <input type="hidden" id="provUpInp" name="speed_up_mbps" value="${pkgs[0]?.speed_up_mbps || 20}">
            </div>
          </div>
          <div style="display:flex;gap:8px;margin-bottom:10px;">
            <button type="submit" class="btn btn-primary btn-xs">⚡ Generate Script Provisioning (${esc(meta.label)})</button>
            <button type="button" class="btn btn-soft-green btn-xs" onclick="Views.copyProvScript()">📋 Salin Script</button>
          </div>
        </form>
        <div class="exr-terminal">
          <div class="exr-terminal-bar">
            <span style="color:#e2e8f0;font-size:11.5px;font-weight:700;">Output CLI Provisioning (${esc(meta.label)} • EPON / GPON)</span>
          </div>
          <textarea id="oltProvScriptOut" class="exr-code-area" readonly style="min-height:260px;">${esc(_oltState.provScript || '# Klik "Generate Script Provisioning" di atas untuk membuat perintah CLI tepat sesuai Brand & EPON/GPON...')}</textarea>
        </div>
      </div>
    `;
  } else if (tab === 'onu') {
    const q = _oltState.onuSearch.trim().toLowerCase();
    const filteredOnus = onus.filter(u => {
      if (_oltState.onuPonFilter !== 'all' && Number(u.pon_port) !== Number(_oltState.onuPonFilter)) return false;
      if (_oltState.onuStatusFilter === 'online' && u.status !== 'online') return false;
      if (_oltState.onuStatusFilter === 'los' && u.status === 'online') return false;
      if (_oltState.onuStatusFilter === 'weak' && !u.is_weak) return false;
      if (q) {
        const hay = `${u.customer_code} ${u.full_name} ${u.ont_serial} ${u.ont_name} ${u.odp_code} ${u.pon_slot} ${u.pppoe_username}`.toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });

    bodyHtml = `
      <div class="card" style="margin-bottom:14px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;flex-wrap:wrap;gap:8px;">
          <div>
            <h4 class="card-title" style="margin:0;">📶 Ringkasan Port PON (${ports.length} Port Tersedia)</h4>
            <div class="text-muted" style="font-size:11.5px;">Klik kartu PON di bawah untuk memfilter daftar ONT pada port tertentu secara penuh.</div>
          </div>
          <button type="button" class="btn btn-success btn-sm" onclick="Views.syncOltOptical(${o.id})">⚡ Sync ONT &amp; RX Power ke Pelanggan &amp; ODP</button>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(145px,1fr));gap:8px;">
          <button type="button" class="hr-prov-card ${_oltState.onuPonFilter === 'all' ? 'selected' : ''}" style="padding:10px;text-align:left;" onclick="Views.filterOltOnuPon('all')">
            <div style="font-weight:800;font-size:12.5px;">🌐 Semua PON</div>
            <div class="text-muted mono" style="font-size:11px;margin-top:2px;"><b>${onus.length}</b> Total ONT</div>
          </button>
          ${ports.map(p => `
            <button type="button" class="hr-prov-card ${String(_oltState.onuPonFilter) === String(p.pon_port) ? 'selected' : ''}" style="padding:10px;text-align:left;" onclick="Views.filterOltOnuPon(${p.pon_port})">
              <div style="display:flex;justify-content:space-between;align-items:center;">
                <b style="font-size:12.5px;">${esc(p.label)}</b>
                <span class="mono" style="font-size:10.5px;color:#059669;">+${p.tx_dbm}dBm</span>
              </div>
              <div class="mono" style="font-size:11px;margin-top:3px;">
                <span style="color:#059669;font-weight:700;">${p.online} On</span> • <span style="color:${p.los > 0 ? 'var(--rose)' : 'var(--text-muted)'};">${p.los} LOS</span>
              </div>
            </button>
          `).join('')}
        </div>
      </div>

      <div class="card">
        <div class="card-header" style="flex-wrap:wrap;gap:10px;">
          <div>
            <h4 class="card-title">📋 Daftar ONT &amp; Pelanggan Terhubung (${filteredOnus.length} / ${onus.length})</h4>
            <div class="text-muted" style="font-size:11.5px;">Klik <b>✏️ Edit Nama</b> untuk mengubah nama pelanggan atau Serial/Model ONT langsung tersinkron ke CRM &amp; log OLT.</div>
          </div>
          <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
            <select id="oltOnuStatusSel" class="input input-sm" style="width:170px;" onchange="Views.applyOltOnuFilters()">
              <option value="all" ${_oltState.onuStatusFilter === 'all' ? 'selected' : ''}>Semua Status ONT</option>
              <option value="online" ${_oltState.onuStatusFilter === 'online' ? 'selected' : ''}>● Online Saja</option>
              <option value="los" ${_oltState.onuStatusFilter === 'los' ? 'selected' : ''}>● LOS / Offline</option>
              <option value="weak" ${_oltState.onuStatusFilter === 'weak' ? 'selected' : ''}>⚠️ Redaman Lemah (&le; -27 dBm)</option>
            </select>
            <input id="oltOnuSearchInp" class="input input-sm" style="width:240px;" placeholder="🔍 Cari nama, ID, SN ONT, ODP..." value="${esc(_oltState.onuSearch)}" oninput="Views.applyOltOnuFilters()">
          </div>
        </div>
        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>SLOT PON</th>
                <th>SN / MAC &amp; MODEL ONT</th>
                <th>NAMA PELANGGAN &amp; PPPOE</th>
                <th>ODP / PORT</th>
                <th>OPTIK (RX POWER)</th>
                <th>STATUS</th>
                <th class="text-right">AKSI ONT</th>
              </tr>
            </thead>
            <tbody>
              ${filteredOnus.length ? filteredOnus.map(u => `
                <tr>
                  <td class="mono" style="font-weight:800;color:#4f46e5;">${esc(u.pon_slot)}</td>
                  <td>
                    <div class="mono" style="font-weight:700;font-size:12px;">${esc(u.ont_serial)}</div>
                    <div class="text-muted" style="font-size:11px;">${esc(u.ont_name)}</div>
                  </td>
                  <td>
                    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                      <span class="mono badge badge-muted" style="font-size:10px;">${esc(u.customer_code)}</span>
                      <b style="font-size:13px;">${esc(u.full_name)}</b>
                      <button type="button" class="hr-icon-edit" title="Edit Nama Pelanggan & ONT" onclick="Views.openEditOnuCustomerModal(${o.id}, ${u.customer_id})">✏️</button>
                    </div>
                    ${u.pppoe_username ? `<div class="text-muted mono" style="font-size:11px;margin-top:2px;">PPPoE: ${esc(u.pppoe_username)}</div>` : ''}
                  </td>
                  <td style="font-size:12px;">
                    <div><b>${esc(u.odp_code)}</b></div>
                    <div class="text-muted" style="font-size:11px;">Port #${u.odp_port || '-'}</div>
                  </td>
                  <td>${opticalBadge(u.rx_power_dbm)}</td>
                  <td><span class="badge ${u.status === 'online' ? 'badge-success' : 'badge-danger'}">${u.status === 'online' ? '● Online' : '● LOS / Off'}</span></td>
                  <td class="text-right" style="white-space:nowrap;">
                    <button type="button" class="btn btn-soft-blue btn-xs" onclick="Views.openEditOnuCustomerModal(${o.id}, ${u.customer_id})">✏️ Edit Nama</button>
                    <button type="button" class="btn btn-ghost btn-xs" onclick="Views.rebootOltOnu(${o.id}, ${u.customer_id}, '${escJs(u.pon_slot)}')">↻ Reboot</button>
                  </td>
                </tr>
              `).join('') : '<tr><td colspan="7" class="text-center text-muted" style="padding:36px;">Belum ada pelanggan ONT yang cocok pada filter ini.</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>
    `;
  } else if (tab === 'nat') {
    const ep = d.nat_endpoints || {};
    bodyHtml = `
      <div class="card">
        <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin-bottom:14px;">
          <div style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:12px;">
            <div class="text-muted" style="font-size:10.5px;font-weight:700;">WEB GUI REMOTE</div>
            <div class="mono" style="font-size:12px;font-weight:700;word-break:break-all;">${esc(ep.web_url || '-')}</div>
          </div>
          <div style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:12px;">
            <div class="text-muted" style="font-size:10.5px;font-weight:700;">TELNET / SSH</div>
            <div class="mono" style="font-size:12px;font-weight:700;">${esc(ep.telnet || '-')}</div>
          </div>
          <div style="background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:12px;">
            <div class="text-muted" style="font-size:10.5px;font-weight:700;">IP LOKAL OLT</div>
            <div class="mono" style="font-size:12px;font-weight:700;">${esc(ep.local_ip || '-')}</div>
          </div>
        </div>
        <div class="exr-terminal">
          <div class="exr-terminal-bar">
            <span style="color:#e2e8f0;font-size:12px;font-weight:700;">Script NAT Tunnel MikroTik (Paste di New Terminal Winbox)</span>
            <button type="button" class="btn btn-primary btn-xs" onclick="Views.copyOltNatScript()">📋 Salin Script NAT</button>
          </div>
          <textarea id="oltNatScriptTxt" class="exr-code-area" readonly style="min-height:260px;">${esc(d.nat_script || '')}</textarea>
        </div>
      </div>
    `;
  } else {
    bodyHtml = `
      <div class="card">
        <div class="table-wrap">
          <table class="data-table">
            <thead><tr><th>WAKTU</th><th>AKSI</th><th>PERINTAH / DETAIL</th><th>OPERATOR</th></tr></thead>
            <tbody>
              ${logs.length ? logs.map(l => `
                <tr>
                  <td class="mono" style="font-size:11px;white-space:nowrap;">${esc(l.created_at)}</td>
                  <td><span class="badge ${l.status === 'success' ? 'badge-success' : 'badge-warning'}">${esc(l.action_type)}</span></td>
                  <td>
                    <div class="mono" style="font-size:11px;font-weight:700;">${esc(l.command_text)}</div>
                    <div class="text-muted" style="font-size:11.5px;">${esc(String(l.output_text || '').slice(0, 180))}</div>
                  </td>
                  <td style="font-size:11.5px;">${esc(l.actor_name || 'System')}</td>
                </tr>
              `).join('') : '<tr><td colspan="4" class="text-center text-muted" style="padding:28px;">Belum ada riwayat remote log.</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>
    `;
  }

  const vc = document.getElementById('viewContainer');
  if (!vc) return;
  const webUrl = d.nat_endpoints?.web_url || `${o.web_protocol || 'http'}://${o.effective_host || o.host}:${o.effective_web_port || o.web_port || 80}/`;
  vc.innerHTML = `
    <div id="oltConsoleWorkspaceFlag" style="display:none;"></div>
    <div class="hr-top-bar" style="margin-bottom:12px;">
      <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
        <button type="button" class="btn btn-ghost btn-sm" onclick="Views.closeOltWorkspace()">← Kembali ke Daftar OLT</button>
        <div>
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <span class="badge badge-info mono">${esc(o.code)}</span>
            <h3 style="margin:0;font-size:16.5px;font-weight:800;">${esc(o.name)}</h3>
            <span class="badge" style="background:${esc(meta.badge || '#2563eb')};color:#fff;">${esc(meta.label || o.brand)}</span>
            <span class="badge ${o.pon_tech === 'EPON' ? 'badge-info' : 'badge-success'} mono">${esc(o.pon_tech)} • ${o.pon_ports} PON</span>
          </div>
          <div class="text-muted" style="font-size:11.5px;margin-top:2px;"><b>${esc(tSpec.label || o.pon_tech)}:</b> ${esc(tSpec.speed || '')} • ${esc(tSpec.auth_mode || '')}</div>
        </div>
      </div>
      <div style="display:flex;gap:8px;align-items:center;">
        <a class="btn btn-soft-blue btn-sm" target="_blank" rel="noopener noreferrer" href="${esc(webUrl)}">🌐 Buka Web GUI</a>
        <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openOltModal(${o.id})">✏️ Edit OLT</button>
      </div>
    </div>

    <div class="card" style="padding:10px 14px;margin-bottom:14px;">
      <div style="display:flex;gap:6px;flex-wrap:wrap;">
        <button type="button" class="hr-tab-btn ${tab === 'console' ? 'active' : ''}" onclick="Views.switchOltDetailTab('console')">⌨️ CLI Terminal</button>
        <button type="button" class="hr-tab-btn ${tab === 'provision' ? 'active' : ''}" onclick="Views.switchOltDetailTab('provision')">⚡ Provisioning ONT (${esc(o.pon_tech)})</button>
        <button type="button" class="hr-tab-btn ${tab === 'onu' ? 'active' : ''}" onclick="Views.switchOltDetailTab('onu')">📶 PON &amp; Daftar ONT (${onus.length})</button>
        <button type="button" class="hr-tab-btn ${tab === 'nat' ? 'active' : ''}" onclick="Views.switchOltDetailTab('nat')">🔐 Tunnel NAT MikroTik</button>
        <button type="button" class="hr-tab-btn ${tab === 'logs' ? 'active' : ''}" onclick="Views.switchOltDetailTab('logs')">📜 Log Remote (${logs.length})</button>
      </div>
    </div>

    ${bodyHtml}
  `;

  if (tab === 'console') {
    document.getElementById('oltCliForm')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const cmd = document.getElementById('oltCliInp')?.value || '';
      await runOltCli(cmd);
    });
  } else if (tab === 'provision') {
    document.getElementById('oltProvForm')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const body = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await api('olt_provision_script', { method: 'POST', body });
        _oltState.provScript = res.data?.script || '';
        const area = document.getElementById('oltProvScriptOut');
        if (area) area.value = _oltState.provScript;
        toast(`Script provisioning ${res.data?.brand} [${res.data?.pon_tech}] siap digunakan!`, 'success');
      } catch (err) { toast(err.message, 'error'); }
    });
  }
}

function filterOltOnuPon(pon) {
  _oltState.onuPonFilter = pon;
  renderOltConsoleModal();
}

function applyOltOnuFilters() {
  _oltState.onuStatusFilter = document.getElementById('oltOnuStatusSel')?.value || 'all';
  _oltState.onuSearch = document.getElementById('oltOnuSearchInp')?.value || '';
  const activeId = document.activeElement?.id;
  const pos = document.activeElement?.selectionStart;
  renderOltConsoleModal();
  if (activeId === 'oltOnuSearchInp') {
    const inp = document.getElementById('oltOnuSearchInp');
    if (inp) {
      inp.focus();
      if (typeof pos === 'number') inp.setSelectionRange(pos, pos);
    }
  }
}

function openEditOnuCustomerModal(oltId, customerId) {
  const onu = (_oltState.detailCache?.onus || []).find(u => Number(u.customer_id) === Number(customerId));
  if (!onu) return;
  openModal(`✏️ Edit Pelanggan ONT (${esc(onu.pon_slot)})`, `
    <form id="editOnuCustForm">
      <input type="hidden" name="olt_id" value="${oltId}">
      <input type="hidden" name="customer_id" value="${onu.customer_id}">
      <input type="hidden" name="pon_slot" value="${esc(onu.pon_slot)}">
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">ID Pelanggan &amp; Slot PON</label>
          <input class="input mono" disabled value="${esc(onu.customer_code)} • Slot ${esc(onu.pon_slot)} (${esc(onu.odp_code)})">
        </div>
        <div class="form-group full">
          <label class="form-label">Nama Pelanggan *</label>
          <input class="input" name="full_name" required value="${esc(onu.full_name)}" placeholder="Masukkan nama pelanggan baru...">
        </div>
        <div class="form-group">
          <label class="form-label">Serial Number / MAC ONT</label>
          <input class="input mono" name="ont_serial" value="${esc(onu.ont_serial)}">
        </div>
        <div class="form-group">
          <label class="form-label">Tipe / Model ONT</label>
          <input class="input" name="ont_name" value="${esc(onu.ont_name)}">
        </div>
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">💾 Simpan &amp; Sinkronkan</button>
      </div>
    </form>
  `, 520);

  document.getElementById('editOnuCustForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    try {
      const res = await api('olt_onu_update_customer', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      if (res.data) {
        const list = _oltState.detailCache?.onus || [];
        const idx = list.findIndex(x => Number(x.customer_id) === Number(customerId));
        if (idx >= 0) {
          list[idx].full_name = res.data.full_name;
          if (res.data.ont_serial) list[idx].ont_serial = res.data.ont_serial;
          if (res.data.ont_name) list[idx].ont_name = res.data.ont_name;
        }
      }
      renderOltConsoleModal();
    } catch (err) { toast(err.message, 'error'); }
  });
}

function onProvTechChange(tech) {
  const lbl = document.getElementById('provSnLbl');
  const inp = document.getElementById('provSnInp');
  if (lbl) lbl.textContent = tech === 'EPON' ? 'MAC Address ONU *' : 'Serial Number (SN) ONT *';
  if (inp && (inp.value === 'a4:be:2b:11:22:33' || inp.value === 'ZTEG88A12F09')) {
    inp.value = tech === 'EPON' ? 'a4:be:2b:11:22:33' : 'ZTEG88A12F09';
  }
}

function prefillProvFromCustomer(custId) {
  const sel = document.getElementById('provCustSel');
  const opt = sel?.selectedOptions?.[0];
  if (!opt || !custId) return;
  const setV = (id, v) => { const el = document.getElementById(id); if (el && v) el.value = v; };
  setV('provNameInp', opt.dataset.name);
  setV('provSnInp', opt.dataset.sn);
  setV('provPonInp', opt.dataset.pon);
  setV('provOnuInp', opt.dataset.onu);
}

function onProvPkgPick(sel) {
  const opt = sel?.selectedOptions?.[0];
  if (!opt) return;
  const dEl = document.getElementById('provDownInp');
  const uEl = document.getElementById('provUpInp');
  if (dEl) dEl.value = opt.dataset.down || 50;
  if (uEl) uEl.value = opt.dataset.up || 20;
}

function copyProvScript() {
  const txt = document.getElementById('oltProvScriptOut')?.value || '';
  copyCode(txt);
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
    _oltState.cliHistory.push(`> ${cmd}\n${out}`);
    const inp = document.getElementById('oltCliInp');
    if (inp) inp.value = '';
    const area = document.getElementById('oltCliOutput');
    if (area) {
      area.value = _oltState.cliHistory.join('\n\n');
      area.scrollTop = area.scrollHeight;
    }
  } catch (err) {
    _oltState.cliHistory.push(`> ${cmd}\n[ERROR KONEKSI REAL] ${err.message}`);
    const area = document.getElementById('oltCliOutput');
    if (area) {
      area.value = _oltState.cliHistory.join('\n\n');
      area.scrollTop = area.scrollHeight;
    }
    toast(err.message, 'error');
  }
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
  setOltTechFilter,
  applyOltSearch,
  openOltModal,
  selectOltModalTech,
  onOltBrandChange,
  onOltPopChange,
  onOltConnModeChange,
  onOltRouterPick,
  testOltNow,
  deleteOltNow,
  openOltConsoleModal,
  closeOltWorkspace,
  filterOltOnuPon,
  applyOltOnuFilters,
  openEditOnuCustomerModal,
  onProvTechChange,
  prefillProvFromCustomer,
  onProvPkgPick,
  copyProvScript,
  switchOltDetailTab,
  runOltCli,
  rebootOltOnu,
  syncOltOptical,
  copyOltNatScript,
};
export default exportsMap;
