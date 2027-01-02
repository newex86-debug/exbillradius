import { api, esc, escJs, statusBadge, toast, openModal, closeModal, navigate, state, copyCode } from './shared.js?v=12.71';

// =========================================================================
// EXRADIUS & MIKROTIK MANAGEMENT SUITE (NAS, SCRIPT, ROUTERS, ONLINE, LOGS)
// =========================================================================
let _nasCache = [];
let _nasSearch = '';
let _revealedSecrets = new Set();
let _scriptCfg = {
  nas_id: 0,
  ros_version: 'auto',
  wan_mode: 'single',
  wan_gw_1: '192.168.1.1',
  wan_gw_2: '192.168.2.1',
  wan_gw_3: '',
  vps_ip: '',
  snmp_enabled: 1,
  snmp_interface: '',
  snippet_mode: 'full',
};
let _scriptOut = null;
let _lastLoadedNasId = 0;

function renderRosOptionsHtml(catalog, selectedKey = 'auto') {
  const cur = String(selectedKey || 'auto');
  const groups = [];
  const byGroup = new Map();
  (catalog || []).forEach(v => {
    const g = v.group || 'Pilihan Versi RouterOS';
    if (!byGroup.has(g)) {
      byGroup.set(g, []);
      groups.push(g);
    }
    byGroup.get(g).push(v);
  });
  return groups.map(g => {
    const opts = byGroup.get(g).map(v => `<option value="${esc(v.key)}" ${cur === v.key ? 'selected' : ''}>${esc(v.label)}</option>`).join('');
    return `<optgroup label="${esc(g)}">${opts}</optgroup>`;
  }).join('');
}

function renderRosDetectedHintHtml(scriptOut, activeNas, selectedKey, rosCatalog) {
  const detRaw = scriptOut?.detected_ros_raw || activeNas?.detected_ros_raw || '';
  const detKey = scriptOut?.detected_ros_key || activeNas?.detected_ros_key || '';
  const detShort = scriptOut?.detected_ros_short || activeNas?.detected_ros_short || detKey;
  const selMeta = (rosCatalog || []).find(v => v.key === selectedKey) || null;
  if (detRaw && detKey) {
    if (selectedKey === 'auto') {
      return `<div style="margin-top:5px;display:flex;align-items:center;justify-content:space-between;gap:6px;flex-wrap:wrap;font-size:11px;color:#059669;font-weight:600;"><span>✓ Router terdeteksi: ROS ${esc(detRaw)} (${esc(detShort)}) • Mode Auto siap</span><button type="button" class="btn btn-ghost btn-xs" style="padding:1px 7px;font-size:10.5px;" onclick="Views.applyRosPreset('${escJs(detKey)}')">Kunci ${esc(detShort)}</button></div>`;
    }
    if (selectedKey === detKey) {
      return `<div style="margin-top:5px;display:flex;align-items:center;justify-content:space-between;gap:6px;flex-wrap:wrap;font-size:11px;color:#059669;font-weight:600;"><span>✓ Cocok dengan Router: ROS ${esc(detRaw)}</span><button type="button" class="btn btn-ghost btn-xs" style="padding:1px 7px;font-size:10.5px;" onclick="Views.applyRosPreset('auto')">Mode Auto</button></div>`;
    }
    return `<div style="margin-top:5px;display:flex;align-items:center;justify-content:space-between;gap:6px;flex-wrap:wrap;font-size:11px;color:#b45309;font-weight:600;"><span>⚠ Router terdeteksi ROS ${esc(detRaw)} (${esc(detShort)})</span><span style="display:flex;gap:4px;"><button type="button" class="btn btn-ghost btn-xs" style="padding:1px 7px;font-size:10.5px;border-color:rgba(217,119,6,0.4);color:#b45309;" onclick="Views.applyRosPreset('${escJs(detKey)}')">Sesuaikan</button><button type="button" class="btn btn-ghost btn-xs" style="padding:1px 7px;font-size:10.5px;" onclick="Views.applyRosPreset('auto')">Auto</button></span></div>`;
  }
  if (selectedKey === 'auto') {
    return `<div style="margin-top:5px;font-size:11px;color:#059669;font-weight:600;">✓ Universal v6.40+ s/d v7.25+ — deteksi otomatis di router saat script di-paste.</div>`;
  }
  return `<div style="margin-top:5px;font-size:11px;color:var(--text-muted);">${esc(selMeta?.note || 'Preset versi RouterOS spesifik aktif.')}</div>`;
}

let _routerCache = [];
let _routerAreasCache = [];
let _routerEmpsCache = [];
let _routerRosCatalog = [];
let _routerSearch = '';
let _routerAreaFilter = 'all';

let _onlineTimer = null;
let _onlineRefreshSec = 0;
let _onlineFilters = { q: '', router_id: 'all', service_type: 'all' };

let _logsTimer = null;
let _logsRefreshSec = 0;
let _logsFilters = { q: '', status: 'all', time_range: 'all', account_type: 'all', page: 1, per_page: 15 };
let _logsShowAllPass = false;
let _logsRevealed = new Set();
let _logsSelected = new Set();
let _logsCache = [];

function stopRadiusTimers() {
  if (_onlineTimer) { clearInterval(_onlineTimer); _onlineTimer = null; }
  if (_logsTimer) { clearInterval(_logsTimer); _logsTimer = null; }
  if (_vpnCredPollTimer) { clearTimeout(_vpnCredPollTimer); _vpnCredPollTimer = null; }
}

function fmtBytes(bytes) {
  const b = Math.max(0, Number(bytes || 0));
  if (b >= 1099511627776) return (b / 1099511627776).toFixed(2) + ' TB';
  if (b >= 1073741824) return (b / 1073741824).toFixed(2) + ' GB';
  if (b >= 1048576) return (b / 1048576).toFixed(2) + ' MB';
  if (b >= 1024) return (b / 1024).toFixed(1) + ' KB';
  return b + ' B';
}

function relTimeId(dtStr) {
  if (!dtStr) return '';
  const ts = Date.parse(String(dtStr).replace(' ', 'T'));
  if (!Number.isFinite(ts)) return '';
  const diff = Math.max(0, Math.floor((Date.now() - ts) / 1000));
  if (diff < 60) return `${diff} dtk lalu`;
  if (diff < 3600) return `${Math.floor(diff / 60)} mnt lalu`;
  if (diff < 86400) return `${Math.floor(diff / 3600)} jam lalu`;
  return `${Math.floor(diff / 86400)} hari lalu`;
}

function randSecret(len = 24) {
  const chars = '0123456789abcdef';
  let out = '';
  for (let i = 0; i < len; i++) out += chars[Math.floor(Math.random() * chars.length)];
  return out;
}

// -------------------------------------------------------------------------
// 1. MIKROTIK (NAS EXRADIUS) & SMART SCRIPT GENERATOR
// -------------------------------------------------------------------------
async function radius(el, opts = {}) {
  stopRadiusTimers();
  const res = await api('radius_overview');
  const d = res.data || {};
  const cfg = d.config || {};
  const st = d.stats || {};
  _nasCache = d.nas_list || [];
  const rosVersions = d.ros_versions || [];
  _rosCatalogCache = rosVersions;
  const wanModes = d.multi_wan_modes || [];
  const canManageVps = (d.is_landlord !== false) && (state?.tenantInfo?.is_landlord !== false);

  if (opts.nasId) {
    _scriptCfg.nas_id = Number(opts.nasId);
  } else if ((!_scriptCfg.nas_id || !_nasCache.some(n => Number(n.id) === Number(_scriptCfg.nas_id))) && _nasCache.length) {
    _scriptCfg.nas_id = Number(_nasCache[0].id);
  }
  const activeNas = _nasCache.find(n => Number(n.id) === Number(_scriptCfg.nas_id)) || _nasCache[0] || null;
  if (activeNas && (opts.nasId || Number(activeNas.id) !== Number(_lastLoadedNasId))) {
    _scriptCfg.nas_id = Number(activeNas.id);
    _scriptCfg.ros_version = activeNas.ros_version || 'auto';
    _scriptCfg.wan_mode = activeNas.wan_mode || 'single';
    _scriptCfg.wan_gw_1 = activeNas.wan_gw_1 || '192.168.1.1';
    _scriptCfg.wan_gw_2 = activeNas.wan_gw_2 || '192.168.2.1';
    _scriptCfg.wan_gw_3 = activeNas.wan_gw_3 || '';
  }
  _lastLoadedNasId = activeNas ? Number(activeNas.id) : 0;
  if (!_scriptCfg.vps_ip || /^(10\.218\.|10\.9\.|10\.88\.)/.test(String(_scriptCfg.vps_ip))) {
    _scriptCfg.vps_ip = cfg.public_ip || '157.66.140.29';
  }

  _scriptOut = d.sample_script || null;
  if (activeNas) {
    try {
      const sRes = await api('radius_script_preview', {
        method: 'POST',
        body: { ..._scriptCfg, nas_id: activeNas.id },
      });
      _scriptOut = sRes.data;
    } catch (_) {}
  }

  const renderNasRows = () => {
    const q = _nasSearch.trim().toLowerCase();
    const list = _nasCache.filter(n => {
      if (!q) return true;
      return `${n.shortname || ''} ${n.nasname || ''} ${n.vpn_ip || ''} ${n.router_name || ''}`.toLowerCase().includes(q);
    });
    if (!list.length) {
      return '<tr><td colspan="6" class="text-center text-muted" style="padding:28px;">Belum ada klien NAS yang cocok dengan filter.</td></tr>';
    }
    return list.map(n => {
      const revealed = _revealedSecrets.has(Number(n.id));
      const online = String(n.status || '').toLowerCase() === 'online';
      const isVpn = (n.connection_type || 'public_ip') === 'vpn';
      return `
        <tr>
          <td>
            <div class="mono" style="font-weight:700;font-size:12.5px;">${esc(n.nasname)}</div>
            <div style="margin-top:3px;">
              ${isVpn
                ? `<span class="badge badge-info" style="font-size:10px;padding:1px 7px;">● VPN: ${esc(n.vpn_ip || n.nasname)}</span>`
                : `<span class="badge badge-muted" style="font-size:10px;padding:1px 7px;">🌐 IP Publik</span>`}
            </div>
          </td>
          <td>
            <div style="font-weight:700;">${esc(n.shortname || n.router_name || '-')}</div>
            <div class="text-muted" style="font-size:11px;">${esc(n.description || 'RADIUS Client')}${n.pop_code ? ` • ${esc(n.pop_code)}` : ''}</div>
          </td>
          <td>
            <span class="badge badge-info" style="font-size:10px;">${esc(String(n.type || 'mikrotik').toUpperCase())}</span>
            <span class="mono text-secondary" style="font-size:11.5px;margin-left:4px;">CoA: ${n.coa_port || 3799}</span>
          </td>
          <td>
            <span class="exr-secret-pill">
              <span id="nasSecretTxt_${n.id}">${revealed ? esc(n.secret || '') : '••••••••'}</span>
              <button type="button" id="nasSecretBtn_${n.id}" class="btn btn-ghost btn-xs" style="padding:1px 5px;" onclick="Views.toggleNasSecret(${n.id})" title="Lihat / Sembunyikan Secret">${revealed ? '🙈' : '👁'}</button>
            </span>
          </td>
          <td>
            <div style="display:flex;align-items:center;gap:6px;">
              ${online ? '<span class="badge badge-success" style="font-size:10.5px;">● Online</span>' : '<span class="badge badge-danger" style="font-size:10.5px;">● Offline</span>'}
              <button type="button" class="btn btn-ghost btn-xs" style="padding:2px 6px;" onclick="Views.testNasOne(${n.id})" title="Uji Koneksi NAS">↻</button>
            </div>
            <div class="text-muted" style="font-size:11px;margin-top:3px;">${esc(n.effective_note || '')}</div>
          </td>
          <td class="text-right" style="white-space:nowrap;">
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.selectNasForScript(${n.id})">&lt;/&gt; Script</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openNasModalById(${n.id})">Edit</button>
            <button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteNas(${n.id}, '${escJs(n.shortname || n.nasname)}')">Hapus</button>
          </td>
        </tr>
      `;
    }).join('');
  };

  const showWanInputs = _scriptCfg.wan_mode !== 'single';
  const curScriptText = (_scriptOut && _scriptOut.script) ? _scriptOut.script : '# Pilih router untuk memuat script EXRadius RouterOS.';
  const curImportCmd = (_scriptOut && _scriptOut.import_cmd) ? _scriptOut.import_cmd : '/import file-name=exradius-script.rsc';
  const curDownloadUrl = `api.php?action=radius_script_download&nas_id=${encodeURIComponent(_scriptCfg.nas_id)}&ros_version=${encodeURIComponent(_scriptCfg.ros_version)}&wan_mode=${encodeURIComponent(_scriptCfg.wan_mode)}&wan_gw_1=${encodeURIComponent(_scriptCfg.wan_gw_1)}&wan_gw_2=${encodeURIComponent(_scriptCfg.wan_gw_2)}&wan_gw_3=${encodeURIComponent(_scriptCfg.wan_gw_3)}&vps_ip=${encodeURIComponent(_scriptCfg.vps_ip)}&snmp_enabled=${encodeURIComponent(_scriptCfg.snmp_enabled)}&snmp_interface=${encodeURIComponent(_scriptCfg.snmp_interface)}&snippet_mode=${encodeURIComponent(_scriptCfg.snippet_mode)}`;

  el.innerHTML = `
    <div class="${cfg.pending_reload ? 'exr-banner-pending' : 'exr-banner-synced'}">
      <div style="display:flex;align-items:center;gap:12px;">
        <span style="font-size:20px;">${cfg.pending_reload ? '⚠️' : '✅'}</span>
        <div>
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <strong style="font-size:13.5px;">${cfg.pending_reload ? 'Konfigurasi NAS Belum Diterapkan ke EXRadius' : 'Konfigurasi NAS Aktif &amp; Tersinkronisasi di EXRadius'}</strong>
            <span class="badge ${cfg.pending_reload ? 'badge-warning' : 'badge-success'}" style="font-size:10px;">${cfg.pending_reload ? 'Pending Reload' : 'Aktif'}</span>
          </div>
          <div class="text-secondary" style="font-size:12px;margin-top:2px;">Satu router memakai satu IP sumber RADIUS unik. IP VPN SoftEther (10.218.42.x) / WireGuard (10.218.40.x) dialokasikan otomatis tanpa wildcard.${cfg.last_applied_at ? ` • Terapkan terakhir: <b class="mono">${esc(cfg.last_applied_at)}</b>` : ''}</div>
        </div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        ${canManageVps ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.openRadiusServerModal()">⚙ Server VPS</button>` : ''}
        <button type="button" class="btn btn-emerald btn-sm" onclick="Views.syncAllRadius()">↻ Sync Semua Data ke RADIUS</button>
        <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyNasRadius()">Validasi &amp; Terapkan NAS</button>
      </div>
    </div>

    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
      <div>
        <h2 style="margin:0;font-size:19px;font-weight:800;display:flex;align-items:center;gap:8px;">🧩 Mikrotik (NAS EXRadius)</h2>
        <div class="text-secondary" style="font-size:12.5px;margin-top:3px;">Generator script RouterOS cerdas (1 ISP &amp; Multi-WAN 2+ ISP), manajemen klien NAS, OpenVPN tunnel &amp; sinkronisasi EXRadius.</div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('routers')">🖧 Ke Data Router</button>
        <button type="button" class="btn btn-primary btn-sm" onclick="Views.openNasModal()">+ Tambah NAS Baru</button>
      </div>
    </div>

    <div class="exr-kpi-grid">
      <div class="exr-kpi-card">
        <div>
          <div class="exr-kpi-lbl">TOTAL NAS KLIEN</div>
          <div class="exr-kpi-val">${st.total_nas || 0}</div>
          <div class="exr-kpi-sub">Router terdaftar di EXRadius</div>
        </div>
        <div class="exr-kpi-ico" style="background:rgba(79,70,229,0.10);color:#4f46e5;">📄</div>
      </div>
      <div class="exr-kpi-card">
        <div>
          <div class="exr-kpi-lbl" style="color:var(--emerald);">NAS / ROUTER ONLINE</div>
          <div class="exr-kpi-val" style="color:var(--emerald);">${st.online_nas || 0} <span style="font-size:14px;color:var(--text-muted);font-weight:600;">/ ${st.total_nas || 0}</span></div>
          <div class="exr-kpi-sub">API terhubung &amp; responsif</div>
        </div>
        <div class="exr-kpi-ico" style="background:rgba(16,185,129,0.12);color:#059669;">✓</div>
      </div>
      <div class="exr-kpi-card">
        <div>
          <div class="exr-kpi-lbl" style="color:var(--rose);">NAS / ROUTER OFFLINE</div>
          <div class="exr-kpi-val" style="color:${Number(st.offline_nas || 0) > 0 ? 'var(--rose)' : 'var(--text-primary)'};">${st.offline_nas || 0}</div>
          <div class="exr-kpi-sub">Periksa tunnel VPN router</div>
        </div>
        <div class="exr-kpi-ico" style="background:rgba(244,63,94,0.10);color:#e11d48;">⚠</div>
      </div>
      <div class="exr-kpi-card">
        <div>
          <div class="exr-kpi-lbl" style="color:#0284c7;">STATUS EXRADIUS</div>
          <div class="exr-kpi-val" style="font-size:16px;color:${cfg.pending_reload ? '#b45309' : 'var(--emerald)'};">${cfg.pending_reload ? '● Perlu Diterapkan' : '● Aktif &amp; Sinkron'}</div>
          <div class="exr-kpi-sub">${st.online_sessions || 0} sesi aktif • ${st.total_users || 0} akun</div>
        </div>
        <div class="exr-kpi-ico" style="background:rgba(14,165,233,0.12);color:#0284c7;">🛡️</div>
      </div>
    </div>

    <div class="card" id="exrScriptGenCard" style="margin-bottom:18px;">
      <div class="card-header" style="flex-wrap:wrap;gap:10px;">
        <div>
          <h3 class="card-title">🖥 Generator Script Konfigurasi Router MikroTik</h3>
          <div class="card-subtitle">Pilih router tujuan, versi RouterOS, dan topologi WAN (Single / Multi-WAN 2+ ISP) untuk menghasilkan script siap paste ke terminal.</div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.openNasModal()">+ Generate Script Baru</button>
          ${activeNas ? `<button type="button" class="btn btn-danger btn-sm" onclick="Views.regenerateNasSecret(${activeNas.id})">↻ Regenerate Kredensial (Force)</button>` : ''}
        </div>
      </div>

      <div class="exr-callout-warn">
        <div style="font-weight:800;margin-bottom:6px;">📌 Catatan Penting Sebelum Paste Script ke Terminal MikroTik:</div>
        <div class="grid-2" style="gap:6px 18px;">
          <div>• Pastikan item RADIUS <b>EXRADIUS</b> berada di urutan teratas pada Menu <i>MikroTik &gt; Radius</i>.</div>
          <div>• Jika menggunakan <b>2+ ISP / Load Balancing</b>, pilih mode <b>Multi-WAN</b> di bawah agar trafik EXRadius &amp; VPN stabil / auto-failover.</div>
          <div>• Cukup copy dan paste seluruh isi script ke <b>New Terminal Winbox</b> satu kali saja.</div>
          <div style="color:#b91c1c;font-weight:700;">• JANGAN paste script yang sama ke lebih dari 1 router MikroTik!</div>
        </div>
      </div>

      <div class="form-grid" style="grid-template-columns:repeat(auto-fit, minmax(260px, 1fr));gap:12px;margin-bottom:12px;">
        <div class="form-group" style="margin-bottom:0;">
          <label class="form-label">VERSI ROUTEROS</label>
          <select class="input" id="scrRosVerSel" onchange="Views.onScriptControlChange()">
            ${renderRosOptionsHtml(rosVersions, _scriptCfg.ros_version)}
          </select>
          <div id="scrRosDetectedHint">${renderRosDetectedHintHtml(_scriptOut, activeNas, _scriptCfg.ros_version, rosVersions)}</div>
        </div>
        <div class="form-group" style="margin-bottom:0;">
          <label class="form-label">NAMA ROUTER / NAS TUJUAN</label>
          <select class="input" id="scrNasSel" onchange="Views.onScriptControlChange(true)">
            ${_nasCache.length ? _nasCache.map(n => `<option value="${n.id}" ${Number(_scriptCfg.nas_id) === Number(n.id) ? 'selected' : ''}>${esc(n.shortname || n.nasname)} (${n.connection_type === 'vpn' ? 'VPN: ' + esc(n.vpn_ip || n.nasname) : 'IP: ' + esc(n.nasname)})</option>`).join('') : '<option value="0">Template Default</option>'}
          </select>
        </div>
        <div class="form-group" style="margin-bottom:0;">
          <label class="form-label">TOPOLOGI WAN / MULTI-WAN (2+ ISP) ⚡</label>
          <select class="input" id="scrWanModeSel" onchange="Views.onScriptControlChange()">
            ${wanModes.map(w => `<option value="${esc(w.key)}" ${_scriptCfg.wan_mode === w.key ? 'selected' : ''}>${esc(w.label)}</option>`).join('')}
          </select>
        </div>
      </div>

      <div class="form-grid" style="grid-template-columns:repeat(auto-fit, minmax(260px, 1fr));gap:12px;margin-bottom:12px;align-items:end;">
        <div class="form-group" style="margin-bottom:0;">
          <label class="form-label">KEAMANAN MONITORING (SNMPv3)</label>
          <label style="display:flex;align-items:center;gap:10px;padding:9px 12px;border:1px solid var(--border);border-radius:10px;background:var(--bg-elevated);cursor:pointer;font-size:12px;font-weight:600;color:var(--text-primary);margin:0;">
            <input type="checkbox" id="scrSnmpChk" ${Number(_scriptCfg.snmp_enabled) ? 'checked' : ''} onchange="Views.onScriptControlChange()">
            <span>Hardening SNMPv3 NOC (UDP 161 Read-Only)</span>
          </label>
        </div>
        <div class="form-group" style="margin-bottom:0;">
          <label class="form-label">INTERFACE UPLINK OPSIONAL (CEK PREFLIGHT SNMP)</label>
          <input class="input mono" id="scrSnmpIfInp" value="${esc(_scriptCfg.snmp_interface)}" placeholder="Kosongkan jika bebas, atau isi ether1 / sfp1" onchange="Views.onScriptControlChange()">
        </div>
      </div>

      <div class="exr-wan-box" id="scrMultiWanBox" style="display:${showWanInputs ? 'block' : 'none'};">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
          <div style="font-size:12px;font-weight:800;color:#3730a3;">🌐 Konfigurasi Fleksibel 2+ ISP (Gateway &amp; Failover Pinning EXRadius)</div>
          <span class="badge badge-info" style="font-size:10px;">Otomatis bypass PCC/ECMP &amp; switch gateway</span>
        </div>
        <div class="form-grid" style="grid-template-columns:repeat(auto-fit, minmax(175px, 1fr));gap:10px;">
          <div class="form-group" style="margin-bottom:0;">
            <label class="form-label" style="font-size:11px;">Gateway ISP 1 (Utama)</label>
            <input class="input mono" id="scrGw1Inp" value="${esc(_scriptCfg.wan_gw_1)}" placeholder="Contoh: 192.168.1.1 / pppoe-isp1" onchange="Views.onScriptControlChange()">
          </div>
          <div class="form-group" style="margin-bottom:0;">
            <label class="form-label" style="font-size:11px;">Gateway ISP 2 (Cadangan)</label>
            <input class="input mono" id="scrGw2Inp" value="${esc(_scriptCfg.wan_gw_2)}" placeholder="Contoh: 192.168.2.1 / pppoe-isp2" onchange="Views.onScriptControlChange()">
          </div>
          <div class="form-group" style="margin-bottom:0;">
            <label class="form-label" style="font-size:11px;">Gateway ISP 3 (Opsional)</label>
            <input class="input mono" id="scrGw3Inp" value="${esc(_scriptCfg.wan_gw_3)}" placeholder="Kosongkan jika 2 ISP" onchange="Views.onScriptControlChange()">
          </div>
          <div class="form-group" style="margin-bottom:0;">
            <label class="form-label" style="font-size:11px;">IP Target Server EXRadius</label>
            <input class="input mono" id="scrVpsIpInp" value="${esc(_scriptCfg.vps_ip)}" placeholder="${esc(cfg.public_ip || '157.66.140.29')}" onchange="Views.onScriptControlChange()">
          </div>
        </div>
      </div>

      <div id="scrNoticeLine" class="text-secondary" style="font-size:11.5px;margin-bottom:10px;">${esc((_scriptOut && _scriptOut.notice) || '')}</div>

      <div class="exr-code-shell">
        <div class="exr-code-bar">
          <div style="font-size:11.5px;font-weight:700;color:#94a3b8;" class="mono">&lt;/&gt; OUTPUT SCRIPT ROUTEROS</div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
            ${[
              ['full', 'Full Script'],
              ['isolir', 'Profil & Isolir'],
              ['snmp', 'SNMPv3 NOC'],
              ['nat_ont', 'NAT Remote ONT Saja'],
              ['vpn_failover', 'Failover VPN Saja'],
              ['multi_wan', 'Multi-WAN Route Saja'],
              ['force', 'Force Script'],
            ].map(([sm, lbl]) => `
              <button type="button" data-snippet-btn="${sm}" class="btn ${_scriptCfg.snippet_mode === sm ? 'btn-primary' : ''} btn-sm" style="padding:4px 9px;font-size:11px;${_scriptCfg.snippet_mode === sm ? '' : 'background:rgba(255,255,255,0.1);color:#f1f5f9;border:1px solid rgba(148,163,184,0.35);'}" onclick="Views.setScriptSnippet('${sm}')">${lbl}</button>
            `).join('')}
            <button type="button" class="btn btn-emerald btn-sm" style="padding:4px 11px;font-size:11.5px;" onclick="Views.copyActiveRadiusScript()">📋 Salin Script Terminal</button>
          </div>
        </div>
        <textarea id="exrScriptOutputBox" class="exr-code-area" readonly>${esc(curScriptText)}</textarea>
      </div>

      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 13px;border-radius:11px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12px;">
        <div>
          <b>Paste lama? Pasang melalui file .rsc:</b> Unggah ke <i>Winbox &gt; Files</i>, lalu jalankan <code class="mono" id="exrImportCmdTxt">${esc(curImportCmd)}</code> di Terminal.
        </div>
        <a id="exrDownloadRscLink" class="btn btn-ghost btn-sm" href="${esc(curDownloadUrl)}" target="_blank">⬇ Unduh Script .rsc</a>
      </div>
    </div>

    <div class="card">
      <div class="card-header" style="flex-wrap:wrap;gap:10px;">
        <div>
          <h3 class="card-title">Daftar Klien Router (NAS) Terdaftar <span class="badge badge-info mono">${_nasCache.length}</span></h3>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
          <input id="nasSearchInp" class="input" style="min-width:220px;padding:6px 11px;font-size:12.5px;" value="${esc(_nasSearch)}" placeholder="Cari nama, IP NAS, IP VPN...">
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.testAllNasRadius()">↻ Cek Koneksi</button>
        </div>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>IP Sumber NAS &amp; VPN</th>
              <th>Nama Router / NAS</th>
              <th>Tipe &amp; CoA Port</th>
              <th>RADIUS Secret</th>
              <th>Status Koneksi</th>
              <th class="text-right">Aksi</th>
            </tr>
          </thead>
          <tbody id="nasListTbody">${renderNasRows()}</tbody>
        </table>
      </div>
    </div>
  `;

  document.getElementById('nasSearchInp')?.addEventListener('input', (e) => {
    _nasSearch = e.target.value;
    const tb = document.getElementById('nasListTbody');
    if (tb) tb.innerHTML = renderNasRows();
  });
  scheduleVpnCredentialSyncIfPending(curScriptText);
}

async function onScriptControlChange(nasChanged = false) {
  const rosEl = document.getElementById('scrRosVerSel');
  const nasEl = document.getElementById('scrNasSel');
  const wanEl = document.getElementById('scrWanModeSel');
  if (nasEl) _scriptCfg.nas_id = Number(nasEl.value || 0);
  if (nasChanged) {
    const chosen = _nasCache.find(n => Number(n.id) === Number(_scriptCfg.nas_id));
    if (chosen) {
      _lastLoadedNasId = Number(chosen.id);
      if (rosEl) rosEl.value = chosen.ros_version || 'auto';
      if (wanEl) wanEl.value = chosen.wan_mode || 'single';
      const g1 = document.getElementById('scrGw1Inp');
      const g2 = document.getElementById('scrGw2Inp');
      const g3 = document.getElementById('scrGw3Inp');
      if (g1) g1.value = chosen.wan_gw_1 || '192.168.1.1';
      if (g2) g2.value = chosen.wan_gw_2 || '192.168.2.1';
      if (g3) g3.value = chosen.wan_gw_3 || '';
    }
  }
  _scriptCfg.ros_version = rosEl ? rosEl.value : 'auto';
  _scriptCfg.wan_mode = wanEl ? wanEl.value : 'single';
  _scriptCfg.wan_gw_1 = document.getElementById('scrGw1Inp')?.value || '192.168.1.1';
  _scriptCfg.wan_gw_2 = document.getElementById('scrGw2Inp')?.value || '192.168.2.1';
  _scriptCfg.wan_gw_3 = document.getElementById('scrGw3Inp')?.value || '';
  _scriptCfg.vps_ip = document.getElementById('scrVpsIpInp')?.value || '';
  const snmpChk = document.getElementById('scrSnmpChk');
  _scriptCfg.snmp_enabled = snmpChk ? (snmpChk.checked ? 1 : 0) : 1;
  _scriptCfg.snmp_interface = (document.getElementById('scrSnmpIfInp')?.value || '').trim();

  const mwBox = document.getElementById('scrMultiWanBox');
  if (mwBox) mwBox.style.display = _scriptCfg.wan_mode !== 'single' ? 'block' : 'none';

  await refreshGeneratedScript();
}

async function setScriptSnippet(mode) {
  _scriptCfg.snippet_mode = mode || 'full';
  document.querySelectorAll('[data-snippet-btn]').forEach(btn => {
    const isAct = btn.getAttribute('data-snippet-btn') === _scriptCfg.snippet_mode;
    btn.className = `btn ${isAct ? 'btn-primary' : ''} btn-sm`;
    btn.style.cssText = `padding:4px 9px;font-size:11px;${isAct ? '' : 'background:rgba(255,255,255,0.1);color:#f1f5f9;border:1px solid rgba(148,163,184,0.35);'}`;
  });
  await refreshGeneratedScript();
}

let _rosCatalogCache = [];

async function applyRosPreset(rosKey) {
  const rosEl = document.getElementById('scrRosVerSel');
  if (rosEl) rosEl.value = rosKey || 'auto';
  _scriptCfg.ros_version = rosKey || 'auto';
  await refreshGeneratedScript();
}

let _vpnCredPollTimer = null;

function scheduleVpnCredentialSyncIfPending(scriptText) {
  if (_vpnCredPollTimer) {
    clearTimeout(_vpnCredPollTimer);
    _vpnCredPollTimer = null;
  }
  const s = String(scriptText || '');
  if (!s.includes('<TUNGGU-SYNC-VPN-10DTK-LALU-REFRESH>') && !s.includes('Menunggu sinkronisasi kunci router server')) {
    return;
  }
  _vpnCredPollTimer = setTimeout(() => {
    _vpnCredPollTimer = null;
    if (document.getElementById('exrScriptOutputBox')) {
      refreshGeneratedScript();
    }
  }, 6000);
}

async function refreshGeneratedScript() {
  try {
    const res = await api('radius_script_preview', { method: 'POST', body: { ..._scriptCfg, persist: 1 } });
    _scriptOut = res.data;
    const chosen = _nasCache.find(n => Number(n.id) === Number(_scriptCfg.nas_id));
    if (chosen) {
      chosen.ros_version = _scriptCfg.ros_version;
      chosen.wan_mode = _scriptCfg.wan_mode;
      chosen.wan_gw_1 = _scriptCfg.wan_gw_1;
      chosen.wan_gw_2 = _scriptCfg.wan_gw_2;
      chosen.wan_gw_3 = _scriptCfg.wan_gw_3;
    }
    const hint = document.getElementById('scrRosDetectedHint');
    if (hint) hint.innerHTML = renderRosDetectedHintHtml(_scriptOut, chosen || null, _scriptCfg.ros_version, _rosCatalogCache);
    const box = document.getElementById('exrScriptOutputBox');
    if (box) box.value = res.data.script || '';
    const note = document.getElementById('scrNoticeLine');
    if (note) note.textContent = res.data.notice || '';
    const cmd = document.getElementById('exrImportCmdTxt');
    if (cmd) cmd.textContent = res.data.import_cmd || '/import file-name=exradius-script.rsc';
    const dl = document.getElementById('exrDownloadRscLink');
    if (dl) {
      dl.href = `api.php?action=radius_script_download&nas_id=${encodeURIComponent(_scriptCfg.nas_id)}&ros_version=${encodeURIComponent(_scriptCfg.ros_version)}&wan_mode=${encodeURIComponent(_scriptCfg.wan_mode)}&wan_gw_1=${encodeURIComponent(_scriptCfg.wan_gw_1)}&wan_gw_2=${encodeURIComponent(_scriptCfg.wan_gw_2)}&wan_gw_3=${encodeURIComponent(_scriptCfg.wan_gw_3)}&vps_ip=${encodeURIComponent(_scriptCfg.vps_ip)}&snmp_enabled=${encodeURIComponent(_scriptCfg.snmp_enabled)}&snmp_interface=${encodeURIComponent(_scriptCfg.snmp_interface)}&snippet_mode=${encodeURIComponent(_scriptCfg.snippet_mode)}`;
    }
    scheduleVpnCredentialSyncIfPending(res.data?.script || '');
  } catch (err) { toast(err.message, 'error'); }
}

function copyActiveRadiusScript() {
  const txt = document.getElementById('exrScriptOutputBox')?.value || '';
  if (!txt) { toast('Script belum tersedia.', 'error'); return; }
  copyCode(txt, 'Script EXRadius RouterOS disalin ke clipboard! Siap paste ke New Terminal Winbox.');
}

async function selectNasForScript(nasId) {
  _scriptCfg.nas_id = Number(nasId);
  const vc = document.getElementById('viewContainer');
  if (vc) await radius(vc, { nasId: Number(nasId) });
  document.getElementById('exrScriptGenCard')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function toggleNasSecret(id) {
  const nid = Number(id);
  if (_revealedSecrets.has(nid)) _revealedSecrets.delete(nid);
  else _revealedSecrets.add(nid);
  const shown = _revealedSecrets.has(nid);
  const n = _nasCache.find(x => Number(x.id) === nid);
  const el = document.getElementById(`nasSecretTxt_${nid}`);
  if (el && n) el.textContent = shown ? (n.secret || '') : '••••••••';
  const btn = document.getElementById(`nasSecretBtn_${nid}`);
  if (btn) btn.textContent = shown ? '🙈' : '👁';
}

async function syncAllRadius() {
  try {
    const res = await api('radius_sync_all', { method: 'POST', body: {} });
    toast(res.message, 'success');
    navigate('radius');
  } catch (err) { toast(err.message, 'error'); }
}

async function applyNasRadius() {
  try {
    const res = await api('radius_apply_nas', { method: 'POST', body: {} });
    toast(res.message, 'success');
    navigate('radius');
  } catch (err) { toast(err.message, 'error'); }
}

async function testNasOne(id) {
  try {
    const res = await api('radius_nas_test', { method: 'POST', params: { id } });
    toast(res.message, res.data?.status === 'online' ? 'success' : 'warning');
    navigate('radius');
  } catch (err) { toast(err.message, 'error'); }
}

async function testAllNasRadius() {
  try {
    const res = await api('radius_nas_test_all', { method: 'POST', body: {} });
    toast(res.message, 'info');
    navigate('radius');
  } catch (err) { toast(err.message, 'error'); }
}

async function regenerateNasSecret(nasId) {
  if (!confirm('Generate ulang RADIUS Secret Key untuk NAS ini? Script lama pada router perlu di-update dengan script baru.')) return;
  try {
    const res = await api('radius_regenerate_secret', { method: 'POST', body: { nas_id: nasId } });
    toast(res.message, 'success');
    _revealedSecrets.add(Number(nasId));
    navigate('radius');
  } catch (err) { toast(err.message, 'error'); }
}

async function deleteNas(id, name) {
  if (!confirm(`Hapus Klien NAS "${name}" dari EXRadius?`)) return;
  try {
    const res = await api('radius_nas_delete', { method: 'POST', params: { id } });
    toast(res.message, 'success');
    navigate('radius');
  } catch (err) { toast(err.message, 'error'); }
}

function openNasModalById(id) {
  const n = _nasCache.find(x => Number(x.id) === Number(id));
  if (n) openNasModal(n);
}

function openNasModal(ex = null) {
  const isEdit = Boolean(ex && ex.id);
  const useVpn = ex ? ((ex.connection_type || 'public_ip') === 'vpn') : true;
  const initVpnProto = ex?.vpn_type || 'sstp';
  const initSecret = (ex?.secret && String(ex.secret).length >= 24) ? ex.secret : randSecret(32);
  openModal(isEdit ? `Edit Klien NAS — ${esc(ex.shortname || ex.nasname)}` : 'Tambah Klien NAS Baru', `
    <div style="font-size:12px;color:var(--text-secondary);margin:-4px 0 12px;">Konfigurasi alamat EXRadius, shared secret (min 24 karakter), dan port CoA.</div>
    <div style="padding:10px 13px;border-radius:11px;background:rgba(79,70,229,0.08);border:1px solid rgba(79,70,229,0.24);font-size:12px;color:#312e81;margin-bottom:14px;">
      <b>ℹ Alokasi Alamat IP NAS Real:</b><br>
      Pilih opsi VPN untuk mendapatkan IP tunnel unik otomatis dari server EXRadius (SoftEther <code class="mono">10.218.42.x</code> / WireGuard <code class="mono">10.218.40.x</code>). Wildcard <code class="mono">0.0.0.0/0</code> dilarang.
    </div>
    <form id="exrNasForm">
      <input type="hidden" name="id" value="${ex?.id || ''}">
      <div class="exr-modal-block">
        <label style="display:flex;align-items:center;gap:9px;font-weight:700;font-size:13px;cursor:pointer;margin-bottom:10px;">
          <input type="checkbox" id="nasUseVpnChk" name="use_vpn_auto" value="1" ${useVpn ? 'checked' : ''} style="width:17px;height:17px;accent-color:#4f46e5;">
          <span>Gunakan VPN Tunnel Server EXRadius (Alokasi IP Otomatis)</span>
        </label>
        <div id="nasVpnProtoWrap" class="form-group" style="display:${useVpn ? 'block' : 'none'};margin-bottom:10px;">
          <label class="form-label">PROTOKOL VPN TUNNEL</label>
          <select class="input" id="nasVpnTypeSel" name="vpn_type">
            <option value="sstp" ${initVpnProto === 'sstp' ? 'selected' : ''}>SSTP (SoftEther Pool 10.218.42.x — Stabil NAT/CGNAT)</option>
            <option value="openvpn" ${initVpnProto === 'openvpn' ? 'selected' : ''}>OpenVPN (SoftEther Pool 10.218.42.x)</option>
            <option value="wireguard" ${initVpnProto === 'wireguard' ? 'selected' : ''}>WireGuard (Pool 10.218.40.x — RouterOS v7+)</option>
            <option value="l2tp" ${initVpnProto === 'l2tp' ? 'selected' : ''}>L2TP/IPSec (SoftEther Pool 10.218.42.x)</option>
          </select>
        </div>
        <div class="form-group" style="margin-bottom:0;">
          <label class="form-label">IP SUMBER NAS (NASNAME)</label>
          <input class="input mono" id="nasIpInp" name="nasname" value="${esc(useVpn && !isEdit ? '' : (ex?.nasname || ''))}" placeholder="${useVpn ? 'Dialokasikan otomatis dari pool VPN Server' : 'Contoh: 103.145.22.10'}" ${useVpn && !isEdit ? 'readonly' : ''}>
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">SHORTNAME (NAMA SINGKAT ROUTER) *</label>
        <input class="input" name="shortname" value="${esc(ex?.shortname || '')}" required placeholder="CONTOH: MIKROTIK-PUSAT">
      </div>
      <div class="form-group">
        <label class="form-label">TIPE KLIEN NAS</label>
        <select class="input" name="type">
          <option value="mikrotik" ${(ex?.type || 'mikrotik') === 'mikrotik' ? 'selected' : ''}>Mikrotik (RouterOS)</option>
          <option value="other" ${ex?.type === 'other' ? 'selected' : ''}>Other / Standard NAS</option>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">RADIUS SECRET KEY * <span class="text-muted">(Min 24 Karakter)</span></label>
        <div style="display:flex;gap:8px;">
          <input class="input mono" id="nasSecretInp" name="secret" value="${esc(initSecret)}" minlength="24" required style="flex:1;">
          <button type="button" class="btn btn-ghost btn-sm" id="nasGenSecretBtn">Acak</button>
        </div>
      </div>
      <div class="form-group">
        <label class="form-label">PORT COA / DISCONNECT</label>
        <input class="input mono" type="number" name="coa_port" value="${ex?.coa_port || 3799}" min="1" max="65535" required>
        <div class="text-muted" style="font-size:11px;margin-top:4px;">Default EXRadius Change of Authorization: 3799.</div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan &amp; Generate Script</button>
      </div>
    </form>
  `, 520);

  const chk = document.getElementById('nasUseVpnChk');
  const ipInp = document.getElementById('nasIpInp');
  const protoWrap = document.getElementById('nasVpnProtoWrap');
  const protoSel = document.getElementById('nasVpnTypeSel');
  const syncVpnIpField = () => {
    const vpnOn = Boolean(chk?.checked);
    const pVal = protoSel?.value || 'sstp';
    const curVal = String(ipInp?.value || '').trim();
    if (protoWrap) protoWrap.style.display = vpnOn ? 'block' : 'none';
    if (ipInp) {
      ipInp.readOnly = vpnOn;
      ipInp.placeholder = vpnOn
        ? (pVal === 'wireguard' ? 'Otomatis Pool WireGuard (10.218.40.x)' : 'Otomatis Pool SoftEther (10.218.42.x)')
        : 'Contoh: 103.145.22.10';
      if (vpnOn && curVal !== '') {
        const wrongNet = (pVal === 'wireguard' && !curVal.startsWith('10.218.40.')) || (pVal !== 'wireguard' && !curVal.startsWith('10.218.42.'));
        if (wrongNet) ipInp.value = '';
      }
    }
  };
  chk?.addEventListener('change', syncVpnIpField);
  protoSel?.addEventListener('change', syncVpnIpField);
  document.getElementById('nasGenSecretBtn')?.addEventListener('click', () => {
    const sInp = document.getElementById('nasSecretInp');
    if (sInp) sInp.value = randSecret(32);
  });
  document.getElementById('exrNasForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    body.use_vpn_auto = chk?.checked ? 1 : 0;
    body.connection_type = chk?.checked ? 'vpn' : 'public_ip';
    if (chk?.checked) body.vpn_type = document.getElementById('nasVpnTypeSel')?.value || 'sstp';
    try {
      const res = await api('radius_nas_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      if (res.data?.id) _scriptCfg.nas_id = Number(res.data.id);
      navigate('radius');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function openRadiusServerModal() {
  if (state?.tenantInfo?.is_landlord === false) {
    toast('Pengaturan Server VPS hanya tersedia untuk Admin Owner.', 'error');
    return;
  }
  const res = await api('radius_overview');
  if (res.data?.is_landlord === false) {
    toast('Pengaturan Server VPS hanya tersedia untuk Admin Owner.', 'error');
    return;
  }
  const cfg = res.data?.config || {};
  openModal('⚙ Pengaturan Server EXRadius & VPN Pool', `
    <form id="exrServerCfgForm">
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Mode Koneksi EXRadius</label>
          <select class="input" name="connection_mode">
            <option value="hybrid" ${cfg.connection_mode === 'hybrid' ? 'selected' : ''}>Hybrid (IP Publik + VPN Tunnel)</option>
            <option value="vpn" ${cfg.connection_mode === 'vpn' ? 'selected' : ''}>VPN Tunnel Only (Terisolasi)</option>
            <option value="public_ip" ${cfg.connection_mode === 'public_ip' ? 'selected' : ''}>Direct IP Publik Only</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Protokol VPN Default</label>
          <select class="input" name="vpn_type">
            <option value="sstp" ${(cfg.vpn_type || 'sstp') === 'sstp' ? 'selected' : ''}>SSTP (10.218.42.x SoftEther Pool)</option>
            <option value="openvpn" ${cfg.vpn_type === 'openvpn' ? 'selected' : ''}>OpenVPN (10.218.42.x SoftEther Pool)</option>
            <option value="wireguard" ${cfg.vpn_type === 'wireguard' ? 'selected' : ''}>WireGuard (10.218.40.x ROS v7)</option>
            <option value="l2tp" ${cfg.vpn_type === 'l2tp' ? 'selected' : ''}>L2TP/IPSec</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">IP Publik Server EXRadius</label>
          <input class="input mono" name="public_ip" value="${esc(cfg.public_ip || '')}" required>
        </div>
        <div class="form-group">
          <label class="form-label">IP Gateway VPN Server</label>
          <input class="input mono" name="vpn_ip" value="${esc(cfg.vpn_ip || '10.218.42.1')}" required>
        </div>
        <div class="form-group">
          <label class="form-label">Auth Port</label>
          <input class="input mono" type="number" name="auth_port" value="${cfg.auth_port || 1812}">
        </div>
        <div class="form-group">
          <label class="form-label">Acct / CoA Port</label>
          <div style="display:flex;gap:8px;">
            <input class="input mono" type="number" name="acct_port" value="${cfg.acct_port || 1813}" title="Accounting Port">
            <input class="input mono" type="number" name="coa_port" value="${cfg.coa_port || 3799}" title="CoA Port">
          </div>
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">💾 Simpan Server EXRadius</button>
      </div>
    </form>
  `, 540);
  document.getElementById('exrServerCfgForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const saveRes = await api('radius_config_save', { method: 'POST', body: Object.fromEntries(new FormData(e.target).entries()) });
      closeModal();
      toast(saveRes.message, 'success');
      navigate('radius');
    } catch (err) { toast(err.message, 'error'); }
  });
}

// -------------------------------------------------------------------------
// 2. DATA ROUTER MIKROTIK
// -------------------------------------------------------------------------
async function routers(el) {
  stopRadiusTimers();
  const res = await api('routers_overview');
  const d = res.data || {};
  const s = d.summary || {};
  _routerCache = d.items || [];
  _routerAreasCache = d.areas || [];
  _routerEmpsCache = d.employees || [];
  _routerRosCatalog = d.ros_versions || [];
  state.cache.routers = _routerCache;

  const renderRouterRows = () => {
    const q = _routerSearch.trim().toLowerCase();
    const list = _routerCache.filter(r => {
      if (_routerAreaFilter !== 'all' && String(r.area_id || '') !== _routerAreaFilter && (r.area_display || '') !== _routerAreaFilter) return false;
      if (!q) return true;
      return `${r.name || ''} ${r.host || ''} ${r.vpn_ip || ''} ${r.area_display || ''} ${r.pic_name || ''}`.toLowerCase().includes(q);
    });
    if (!list.length) {
      return '<tr><td colspan="8" class="text-center text-muted" style="padding:28px;">Belum ada router MikroTik yang cocok dengan filter.</td></tr>';
    }
    return list.map(r => {
      const isVpn = (r.connection_type || 'public_ip') === 'vpn';
      const online = String(r.status || '').toLowerCase() === 'online';
      const mirrored = Number(r.backup_synced_count || 0) > 0;
      const localActive = Number(r.local_failover_active || 0) === 1;
      const autoFo = Number(r.auto_failover || 0) === 1;
      return `
        <tr>
          <td>
            <div style="font-weight:700;">${esc(r.name)}</div>
            <div style="margin-top:3px;">
              ${isVpn
                ? `<span class="badge badge-info mono" style="font-size:10px;padding:1px 7px;">● VPN: ${esc(r.vpn_ip || r.host)}</span>`
                : `<span class="badge badge-muted mono" style="font-size:10px;padding:1px 7px;">🌐 ${esc(r.host)}</span>`}
            </div>
          </td>
          <td>
            ${r.area_display ? `<span class="badge badge-info" style="font-size:10.5px;">📍 ${esc(r.area_display)}</span>` : '<span class="text-muted">-</span>'}
            <div class="text-muted" style="font-size:11px;margin-top:3px;">${r.customer_count || 0} Pelanggan • ${r.odp_count || 0} ODP</div>
          </td>
          <td class="mono" style="font-weight:700;">${r.api_port || 8728}</td>
          <td class="mono" style="font-weight:700;">${r.winbox_port || 8291}</td>
          <td>
            ${r.pic_name ? `<div style="font-weight:600;font-size:12px;">${esc(r.pic_name)}</div><div class="text-muted" style="font-size:10.5px;">${esc(r.pic_role || '')}</div>` : '<span class="text-muted">-</span>'}
          </td>
          <td>
            <div style="display:flex;gap:4px;flex-wrap:wrap;margin-bottom:4px;">
              <span class="badge ${mirrored ? 'badge-success' : 'badge-muted'}" style="font-size:10px;">${mirrored ? `✓ Mirror (${r.backup_synced_count})` : 'Belum Mirror'}</span>
              <button type="button" class="btn btn-ghost btn-xs" style="padding:2px 6px;font-size:10px;" onclick="Views.syncRouterBackup(${r.id})">↻ Sync Backup</button>
              <button type="button" class="btn ${localActive ? 'btn-emerald' : 'btn-gold'} btn-xs" style="padding:2px 6px;font-size:10px;" onclick="Views.toggleRouterLocalFailover(${r.id})">⚡ ${localActive ? 'Lokal Aktif' : 'Aktifkan Lokal'}</button>
            </div>
            <div>
              <button type="button" class="badge ${autoFo ? 'badge-info' : 'badge-muted'}" style="font-size:10px;border:none;cursor:pointer;" onclick="Views.toggleRouterAutoFailover(${r.id})">🛡 Auto-Failover ${autoFo ? 'ON' : 'OFF'}</button>
            </div>
          </td>
          <td>
            <div style="display:flex;align-items:center;gap:6px;">
              ${online ? '<span class="badge badge-success" style="font-size:10.5px;">● Online</span>' : '<span class="badge badge-danger" style="font-size:10.5px;">● Offline</span>'}
              <button type="button" class="btn btn-ghost btn-xs" style="padding:2px 6px;" onclick="Views.testRouterOne(${r.id})">↻</button>
            </div>
            <div class="text-muted" style="font-size:11px;margin-top:3px;">${esc(r.last_status_note || '')}</div>
          </td>
          <td class="text-right" style="white-space:nowrap;">
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openRouterScript(${r.id})">&lt;/&gt; Script</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openRouterModalById(${r.id})">Edit</button>
            <button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteRouterItem(${r.id}, '${escJs(r.name)}')">Hapus</button>
          </td>
        </tr>
      `;
    }).join('');
  };

  el.innerHTML = `
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
      <div>
        <h2 style="margin:0;font-size:19px;font-weight:800;">🖧 Data Router Mikrotik</h2>
        <div class="text-secondary" style="font-size:12.5px;margin-top:3px;">Kelola data router Mikrotik, coverage area, port akses API/Winbox, PIC &amp; integrasi EXRadius NAS.</div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('radius')">⚙ Kelola EXRadius (NAS)</button>
      </div>
    </div>

    <div class="exr-kpi-grid">
      <div class="exr-kpi-card">
        <div>
          <div class="exr-kpi-lbl">TOTAL ROUTER</div>
          <div class="exr-kpi-val">${s.total_routers || 0}</div>
          <div class="exr-kpi-sub">Router MikroTik terdaftar</div>
        </div>
        <div class="exr-kpi-ico" style="background:rgba(79,70,229,0.10);color:#4f46e5;">🖧</div>
      </div>
      <div class="exr-kpi-card">
        <div>
          <div class="exr-kpi-lbl" style="color:var(--emerald);">ROUTER ONLINE</div>
          <div class="exr-kpi-val" style="color:var(--emerald);">${s.online_routers || 0} <span style="font-size:14px;color:var(--text-muted);font-weight:600;">/ ${s.total_routers || 0}</span></div>
          <div class="exr-kpi-sub">API terhubung &amp; responsif</div>
        </div>
        <div class="exr-kpi-ico" style="background:rgba(16,185,129,0.12);color:#059669;">✓</div>
      </div>
      <div class="exr-kpi-card">
        <div>
          <div class="exr-kpi-lbl" style="color:var(--rose);">ROUTER OFFLINE</div>
          <div class="exr-kpi-val" style="color:${Number(s.offline_routers || 0) > 0 ? 'var(--rose)' : 'var(--text-primary)'};">${s.offline_routers || 0}</div>
          <div class="exr-kpi-sub">Periksa rute / VPN tunnel</div>
        </div>
        <div class="exr-kpi-ico" style="background:rgba(244,63,94,0.10);color:#e11d48;">⚠</div>
      </div>
      <div class="exr-kpi-card">
        <div>
          <div class="exr-kpi-lbl" style="color:#0284c7;">WILAYAH TERCOVER</div>
          <div class="exr-kpi-val" style="color:#0284c7;">${s.covered_areas || 0} <span style="font-size:14px;color:var(--text-muted);font-weight:600;">/ ${s.total_areas || 0}</span></div>
          <div class="exr-kpi-sub">Area ber-router aktif</div>
        </div>
        <div class="exr-kpi-ico" style="background:rgba(14,165,233,0.12);color:#0284c7;">📍</div>
      </div>
    </div>

    <div class="card" style="padding:12px 14px;margin-bottom:14px;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
        <div style="display:flex;gap:8px;flex-wrap:wrap;flex:1;">
          <input id="rtrSearchInp" class="input" style="min-width:220px;max-width:300px;padding:7px 11px;font-size:12.5px;" value="${esc(_routerSearch)}" placeholder="Cari router, IP, area, PIC...">
          <select id="rtrAreaSel" class="input" style="width:auto;min-width:200px;padding:7px 11px;font-size:12.5px;">
            <option value="all">Semua Area Coverage</option>
            ${_routerAreasCache.map(a => `<option value="${a.id}" ${String(_routerAreaFilter) === String(a.id) ? 'selected' : ''}>${esc(a.name)}</option>`).join('')}
          </select>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.testAllRoutersNow()">↻ Cek Koneksi</button>
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.openRouterModal()">+ Tambah Data Router</button>
        </div>
      </div>
    </div>

    <div class="card">
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Nama Router &amp; IP</th>
              <th>Area Coverage</th>
              <th>Port API</th>
              <th>Port Winbox</th>
              <th>PIC / Penanggung Jawab</th>
              <th>Backup Secret &amp; Failover</th>
              <th>Status Koneksi</th>
              <th class="text-right">Aksi</th>
            </tr>
          </thead>
          <tbody id="rtrTableTbody">${renderRouterRows()}</tbody>
        </table>
      </div>
    </div>
  `;

  document.getElementById('rtrSearchInp')?.addEventListener('input', (e) => {
    _routerSearch = e.target.value;
    const tb = document.getElementById('rtrTableTbody');
    if (tb) tb.innerHTML = renderRouterRows();
  });
  document.getElementById('rtrAreaSel')?.addEventListener('change', (e) => {
    _routerAreaFilter = e.target.value || 'all';
    const tb = document.getElementById('rtrTableTbody');
    if (tb) tb.innerHTML = renderRouterRows();
  });
}

function openRouterModalById(id) {
  const r = _routerCache.find(x => Number(x.id) === Number(id));
  if (r) openRouterModal(r);
}

function openRouterModal(ex = null) {
  const isEdit = Boolean(ex && ex.id);
  const connType = ex?.connection_type === 'vpn' ? 'vpn' : 'public_ip';
  openModal(isEdit ? `Edit Data Router MikroTik — ${esc(ex.name)}` : 'Tambah Data Router Mikrotik', `
    <div style="font-size:12px;color:var(--text-secondary);margin:-4px 0 12px;">Konfigurasi router MikroTik, coverage area, port API &amp; Winbox.</div>
    <form id="exrRouterForm">
      <input type="hidden" name="id" value="${ex?.id || ''}">

      <div class="exr-modal-block">
        <div class="exr-modal-title">ℹ Informasi Router &amp; Area</div>
        <div style="padding:9px 12px;border-radius:9px;background:rgba(245,158,11,0.12);border:1px solid rgba(245,158,11,0.32);font-size:11.5px;color:#92400e;margin-bottom:12px;">
          <b>⚠ Penting:</b> Jangan mengubah Identity MikroTik setelah router dibuat agar relasi EXRadius dan API tetap terhubung.
        </div>
        <div class="form-group">
          <label class="form-label">NAMA ROUTER *WAJIB</label>
          <input class="input" name="name" value="${esc(ex?.name || '')}" required placeholder="CONTOH: MIKROTIK-PUSAT, CCR1009, RB750GR3...">
        </div>
        <div class="form-group">
          <label class="form-label">Metode Koneksi Router</label>
          <select class="input" id="rtrConnTypeSel" name="connection_type">
            <option value="public_ip" ${connType === 'public_ip' ? 'selected' : ''}>IP Publik ISP (langsung)</option>
            <option value="vpn" ${connType === 'vpn' ? 'selected' : ''}>VPN</option>
          </select>
        </div>
        <div id="rtrPublicIpWrap" class="form-group" style="display:${connType === 'public_ip' ? 'block' : 'none'};">
          <label class="form-label">IP Sumber NAS (Mikrotik)</label>
          <input class="input mono" name="public_ip" value="${esc(ex?.public_ip || (connType === 'public_ip' ? (ex?.host || '') : ''))}" placeholder="Contoh: 192.168.1.1 atau IP Publik Mikrotik">
        </div>
        <div id="rtrVpnWrap" style="display:${connType === 'vpn' ? 'block' : 'none'};">
          <div class="form-grid" style="gap:10px;margin-bottom:10px;">
            <div class="form-group" style="margin-bottom:0;">
              <label class="form-label">Protokol VPN Tunnel</label>
              <select class="input" id="rtrVpnTypeSel" name="vpn_type">
                <option value="sstp" ${(ex?.vpn_type || 'sstp') === 'sstp' ? 'selected' : ''}>SSTP (SoftEther Auto 10.218.42.x)</option>
                <option value="openvpn" ${ex?.vpn_type === 'openvpn' ? 'selected' : ''}>OpenVPN (SoftEther Auto 10.218.42.x)</option>
                <option value="wireguard" ${ex?.vpn_type === 'wireguard' ? 'selected' : ''}>WireGuard (Auto 10.218.40.x ROS v7)</option>
                <option value="l2tp" ${ex?.vpn_type === 'l2tp' ? 'selected' : ''}>L2TP/IPSec (SoftEther Auto 10.218.42.x)</option>
              </select>
            </div>
            <div class="form-group" style="margin-bottom:0;">
              <label class="form-label">IP Tunnel VPN</label>
              <input class="input mono" id="rtrVpnIpInp" name="vpn_ip" value="${esc(ex?.vpn_ip || '')}" placeholder="Kosong = Alokasi Otomatis Pool VPN Server">
            </div>
          </div>
        </div>
        <div class="form-group" style="margin-bottom:0;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
            <label class="form-label" style="margin:0;">AREA COVERAGE / WILAYAH</label>
            <button type="button" class="btn btn-ghost btn-xs" style="color:var(--accent);font-weight:700;" onclick="Views.quickCreateAreaForRouter()">+ Buat Area Baru</button>
          </div>
          <select class="input" id="rtrModalAreaSel" name="area_id">
            <option value="">-- Pilih Area / Kelompok Wilayah --</option>
            ${_routerAreasCache.map(a => `<option value="${a.id}" ${Number(ex?.area_id) === Number(a.id) ? 'selected' : ''}>${esc(a.name)}</option>`).join('')}
          </select>
          <div class="text-muted" style="font-size:11px;margin-top:4px;">Mengelompokkan router ke area operasional untuk penanganan pelanggan di area tersebut.</div>
        </div>
      </div>

      <div class="exr-modal-block">
        <div class="exr-modal-title">💻 Port Akses Mikrotik &amp; API</div>
        <div class="form-grid" style="gap:10px;">
          <div class="form-group" style="margin-bottom:0;">
            <label class="form-label">PORT API</label>
            <input class="input mono" type="number" name="api_port" value="${ex?.api_port || 8728}" min="1" max="65535">
            <div class="text-muted" style="font-size:10.5px;margin-top:3px;">Default: 8728. Digunakan untuk monitoring &amp; isolir.</div>
          </div>
          <div class="form-group" style="margin-bottom:0;">
            <label class="form-label">PORT WINBOX</label>
            <input class="input mono" type="number" name="winbox_port" value="${ex?.winbox_port || 8291}" min="1" max="65535">
            <div class="text-muted" style="font-size:10.5px;margin-top:3px;">Default: 8291. Port remote Winbox.</div>
          </div>
          <div class="form-group" style="margin-bottom:0;">
            <label class="form-label">API USERNAME</label>
            <input class="input mono" name="username" value="${esc(ex?.username || 'exradius_api')}">
          </div>
          <div class="form-group" style="margin-bottom:0;">
            <label class="form-label">API PASSWORD ${isEdit ? '(Kosong = Tetap)' : ''}</label>
            <div style="display:flex;gap:6px;align-items:center;">
              <input id="rtrApiPassInp" class="input mono" type="password" name="password" placeholder="${isEdit ? '•••••••• (tersimpan)' : 'Password API RouterOS'}" autocomplete="new-password">
              <button type="button" class="btn btn-ghost btn-sm" style="padding:7px 9px;flex-shrink:0;" onclick="const p=document.getElementById('rtrApiPassInp');if(p)p.type=p.type==='password'?'text':'password';">👁</button>
            </div>
          </div>
          <div class="form-group" style="margin-bottom:0;">
            <label class="form-label">VERSI ROUTEROS</label>
            <select class="input" name="ros_version">
              ${renderRosOptionsHtml(_routerRosCatalog, ex?.ros_version || 'auto')}
            </select>
          </div>
        </div>
      </div>

      <div class="exr-modal-block" style="border-color:rgba(14,165,233,0.35);background:rgba(14,165,233,0.03);">
        <div class="exr-modal-title">MONITORING NOC</div>
        <div class="form-group" style="margin-bottom:6px;">
          <label class="form-label">Sumber monitoring</label>
          <select class="input" name="noc_monitor_source">
            <option value="mikrotik_api" ${(ex?.noc_monitor_source || 'mikrotik_api') === 'mikrotik_api' ? 'selected' : ''}>API MikroTik (saat ini)</option>
            <option value="snmp_v3" ${ex?.noc_monitor_source === 'snmp_v3' ? 'selected' : ''}>SNMPv3 read-only · background collector</option>
          </select>
        </div>
        <div class="text-muted" style="font-size:11px;">Hanya untuk Monitor Koneksi Mitra / MRTG NOC. API operasional dan EXRadius tetap digunakan oleh fitur lainnya.</div>
      </div>

      <div class="exr-modal-block" style="margin-bottom:0;">
        <div class="exr-modal-title">👥 Penanggung Jawab / PIC</div>
        <div class="form-group">
          <label class="form-label">ASSIGN PIC / TEKNISI / INVESTOR</label>
          <select class="input" name="pic_employee_id">
            <option value="">-- Tidak Ada / Belum Ditugaskan --</option>
            ${_routerEmpsCache.map(emp => `<option value="${emp.id}" ${Number(ex?.pic_employee_id) === Number(emp.id) ? 'selected' : ''}>${esc(emp.full_name)} (${esc(emp.position || emp.department || 'Staff')})</option>`).join('')}
          </select>
        </div>
        <label style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;cursor:pointer;padding:8px 10px;border-radius:10px;background:var(--bg-card-solid);border:1px solid var(--border);">
          <div>
            <div style="font-size:12.5px;font-weight:700;">🛡️ Auto Mirror Backup PPPoE &amp; Hotspot Lokal</div>
            <div class="text-muted" style="font-size:11px;margin-top:2px;">Menyimpan salinan PPPoE Secret &amp; Hotspot User di router dalam kondisi <b>disabled (standby)</b> agar otomatis siap dipakai saat EXRadius gangguan tanpa mengganggu monitoring RADIUS saat normal.</div>
          </div>
          <input type="checkbox" name="auto_mirror_backup" value="1" ${Number(ex?.auto_mirror_backup || 0) === 1 ? 'checked' : ''} style="width:18px;height:18px;accent-color:#4f46e5;flex-shrink:0;margin-top:2px;">
        </label>
      </div>

      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Data Router</button>
      </div>
    </form>
  `, 580);

  document.getElementById('rtrConnTypeSel')?.addEventListener('change', (e) => {
    const isVpn = e.target.value === 'vpn';
    const pWrap = document.getElementById('rtrPublicIpWrap');
    const vWrap = document.getElementById('rtrVpnWrap');
    if (pWrap) pWrap.style.display = isVpn ? 'none' : 'block';
    if (vWrap) vWrap.style.display = isVpn ? 'block' : 'none';
  });
  document.getElementById('rtrVpnTypeSel')?.addEventListener('change', (e) => {
    const ipEl = document.getElementById('rtrVpnIpInp');
    if (!ipEl) return;
    const p = e.target.value;
    const cur = String(ipEl.value || '').trim();
    const mismatch = cur !== '' && ((p === 'wireguard' && !cur.startsWith('10.218.40.')) || (p !== 'wireguard' && !cur.startsWith('10.218.42.')));
    if (mismatch) ipEl.value = '';
  });

  document.getElementById('exrRouterForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    body.auto_mirror_backup = fd.has('auto_mirror_backup') ? 1 : 0;
    if (body.connection_type === 'vpn' && !String(body.vpn_ip || '').trim()) {
      body.vpn_ip_auto = 1;
    }
    try {
      const saveRes = await api('router_save', { method: 'POST', body });
      closeModal();
      toast(saveRes.message, 'success');
      navigate('routers');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function quickCreateAreaForRouter() {
  const name = prompt('Masukkan Nama Area / Wilayah Coverage baru (contoh: BC 1 - Cibodas):');
  if (!name || !name.trim()) return;
  try {
    const code = name.trim().toUpperCase().replace(/[^A-Z0-9]+/g, '-').slice(0, 12) + '-' + String(Date.now()).slice(-3);
    const res = await api('master_area_save', { method: 'POST', body: { code, name: name.trim(), is_active: 1 } });
    toast('Area baru ditambahkan.', 'success');
    const ov = await api('routers_overview');
    _routerAreasCache = ov.data?.areas || [];
    const sel = document.getElementById('rtrModalAreaSel');
    if (sel) {
      const newId = res.data?.id || '';
      sel.innerHTML = '<option value="">-- Pilih Area / Kelompok Wilayah --</option>' +
        _routerAreasCache.map(a => `<option value="${a.id}" ${Number(a.id) === Number(newId) ? 'selected' : ''}>${esc(a.name)}</option>`).join('');
    }
  } catch (err) { toast(err.message, 'error'); }
}

async function openRouterScript(routerId) {
  const r = _routerCache.find(x => Number(x.id) === Number(routerId));
  if (r && r.nas_id) {
    _scriptCfg.nas_id = Number(r.nas_id);
    _lastLoadedNasId = 0;
  }
  await navigate('radius');
}

async function testRouterOne(id) {
  try {
    const res = await api('router_test', { method: 'POST', params: { id } });
    toast(res.message, res.data?.status === 'online' ? 'success' : 'warning');
    navigate('routers');
  } catch (err) { toast(err.message, 'error'); }
}

async function testAllRoutersNow() {
  try {
    const res = await api('router_test_all', { method: 'POST', body: {} });
    toast(res.message, 'info');
    navigate('routers');
  } catch (err) { toast(err.message, 'error'); }
}

async function syncRouterBackup(id) {
  try {
    const res = await api('router_backup_sync', { method: 'POST', params: { id } });
    toast(res.message, 'success');
    navigate('routers');
  } catch (err) { toast(err.message, 'error'); }
}

async function toggleRouterLocalFailover(id) {
  try {
    const res = await api('router_toggle_local_failover', { method: 'POST', params: { id } });
    toast(res.message, 'info');
    navigate('routers');
  } catch (err) { toast(err.message, 'error'); }
}

async function toggleRouterAutoFailover(id) {
  try {
    const res = await api('router_toggle_auto_failover', { method: 'POST', params: { id } });
    toast(res.message, 'success');
    navigate('routers');
  } catch (err) { toast(err.message, 'error'); }
}

async function deleteRouterItem(id, name) {
  if (!confirm(`Hapus Data Router "${name}" beserta entri NAS EXRadius terkait?`)) return;
  try {
    const res = await api('router_delete', { method: 'POST', params: { id } });
    toast(res.message, 'success');
    navigate('routers');
  } catch (err) { toast(err.message, 'error'); }
}

// -------------------------------------------------------------------------
// 3. PENGGUNA ONLINE (EXRADIUS)
// -------------------------------------------------------------------------
async function radius_online(el) {
  stopRadiusTimers();
  const res = await api('radius_online', { params: _onlineFilters });
  const d = res.data || {};
  const s = d.summary || {};
  const items = d.items || [];
  const routersList = d.routers || [];

  el.innerHTML = `
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
      <div>
        <h2 style="margin:0;font-size:19px;font-weight:800;display:flex;align-items:center;gap:8px;">📡 Pengguna Online (EXRadius)</h2>
        <div class="text-secondary" style="font-size:12.5px;margin-top:3px;">Monitoring sesi aktif pelanggan PPPoE dan voucher Hotspot, alokasi IP, MAC address, durasi uptime, serta kontrol pemutusan sesi (CoA / Disconnect).</div>
      </div>
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <span class="text-secondary" style="font-size:12px;">Auto Refresh:</span>
        <select id="onlAutoRefSel" class="input" style="width:auto;padding:6px 10px;font-size:12px;" onchange="Views.setOnlineAutoRefresh(this.value)">
          <option value="0" ${_onlineRefreshSec === 0 ? 'selected' : ''}>Mati (Manual)</option>
          <option value="5" ${_onlineRefreshSec === 5 ? 'selected' : ''}>Setiap 5 Detik</option>
          <option value="15" ${_onlineRefreshSec === 15 ? 'selected' : ''}>Setiap 15 Detik</option>
          <option value="30" ${_onlineRefreshSec === 30 ? 'selected' : ''}>Setiap 30 Detik</option>
        </select>
        <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('radius_online')">↻ Refresh</button>
      </div>
    </div>

    <div class="exr-kpi-grid">
      <div class="exr-kpi-card">
        <div>
          <div class="exr-kpi-lbl" style="color:var(--emerald);">TOTAL PENGGUNA ONLINE</div>
          <div class="exr-kpi-val">${s.total_online || 0}</div>
          <div class="exr-kpi-sub">Sesi aktif terhubung internet</div>
        </div>
        <div class="exr-kpi-ico" style="background:rgba(16,185,129,0.12);color:#059669;">👥</div>
      </div>
      <div class="exr-kpi-card">
        <div>
          <div class="exr-kpi-lbl" style="color:#4338ca;">TOTAL TRAFIK DOWNLOAD</div>
          <div class="exr-kpi-val" style="color:#4338ca;">${fmtBytes(s.total_dl_bytes || 0)}</div>
          <div class="exr-kpi-sub">Akumulasi sesi berjalan (↓)</div>
        </div>
        <div class="exr-kpi-ico" style="background:rgba(79,70,229,0.10);color:#4f46e5;">↓</div>
      </div>
      <div class="exr-kpi-card">
        <div>
          <div class="exr-kpi-lbl" style="color:#0284c7;">TOTAL TRAFIK UPLOAD</div>
          <div class="exr-kpi-val" style="color:#0284c7;">${fmtBytes(s.total_ul_bytes || 0)}</div>
          <div class="exr-kpi-sub">Akumulasi sesi berjalan (↑)</div>
        </div>
        <div class="exr-kpi-ico" style="background:rgba(14,165,233,0.12);color:#0284c7;">↑</div>
      </div>
      <div class="exr-kpi-card">
        <div>
          <div class="exr-kpi-lbl" style="color:#7c3aed;">ROUTER / NAS MELAYANI</div>
          <div class="exr-kpi-val" style="color:#7c3aed;">${s.serving_routers || 0} <span style="font-size:14px;color:var(--text-muted);font-weight:600;">/ ${s.total_routers || 0}</span></div>
          <div class="exr-kpi-sub">Router dengan sesi aktif</div>
        </div>
        <div class="exr-kpi-ico" style="background:rgba(124,58,237,0.10);color:#7c3aed;">🖧</div>
      </div>
    </div>

    <div class="card" style="padding:12px 14px;margin-bottom:14px;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
        <div style="display:flex;gap:8px;flex-wrap:wrap;flex:1;">
          <input id="onlSearchInp" class="input" style="min-width:220px;max-width:300px;padding:7px 11px;font-size:12.5px;" value="${esc(_onlineFilters.q)}" placeholder="Cari username, IP, MAC address...">
          <select id="onlRouterSel" class="input" style="width:auto;min-width:185px;padding:7px 11px;font-size:12.5px;" onchange="Views.applyOnlineFilters()">
            <option value="all">Semua Router (NAS)</option>
            ${routersList.map(r => `<option value="${r.id}" ${String(_onlineFilters.router_id) === String(r.id) ? 'selected' : ''}>${esc(r.name)}</option>`).join('')}
          </select>
          <select id="onlSvcSel" class="input" style="width:auto;padding:7px 11px;font-size:12.5px;" onchange="Views.applyOnlineFilters()">
            <option value="all" ${_onlineFilters.service_type === 'all' ? 'selected' : ''}>Semua Tipe (PPPoE &amp; Hotspot)</option>
            <option value="pppoe" ${_onlineFilters.service_type === 'pppoe' ? 'selected' : ''}>PPPoE Saja</option>
            <option value="hotspot" ${_onlineFilters.service_type === 'hotspot' ? 'selected' : ''}>Hotspot Saja</option>
          </select>
        </div>
        <span class="badge badge-success" style="font-size:11px;">● Monitoring Real-time via EXRadius RadAcct</span>
      </div>
    </div>

    <div class="card">
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Pengguna / Akun</th>
              <th>Alamat IP &amp; Router NAS</th>
              <th>MAC (Calling Station)</th>
              <th>Durasi Uptime</th>
              <th>Trafik Sesi (DL / UL)</th>
              <th class="text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            ${items.length ? items.map(u => `
              <tr>
                <td>
                  <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                    <span class="badge ${u.service_type === 'hotspot' ? 'badge-gold' : 'badge-info'}" style="font-size:9.5px;padding:1px 6px;">${u.service_type === 'hotspot' ? 'HOTSPOT' : 'PPPOE'}</span>
                    <span class="mono" style="font-weight:700;">${esc(u.username)}</span>
                  </div>
                  <div style="font-size:11.5px;margin-top:2px;">
                    ${u.customer_id
                      ? `<b style="cursor:pointer;color:var(--accent);" onclick="Views.openCustomerDrawer(${u.customer_id})">${esc(u.full_name)}</b>`
                      : `<b>${esc(u.full_name)}</b>`}
                    <span class="text-muted"> (${esc(u.package_label)}) • 📍 ${esc(u.area || '-')}</span>
                  </div>
                </td>
                <td>
                  <div class="mono" style="font-weight:700;color:#4f46e5;">${esc(u.framed_ip)}</div>
                  <div class="text-muted" style="font-size:11px;">• ${esc(u.router_name)} (${esc(u.nas_ip)})</div>
                </td>
                <td><code class="badge badge-muted mono">${esc(u.mac_address)}</code></td>
                <td>
                  <div style="font-weight:700;">${esc(u.uptime_formatted)}</div>
                  <div class="text-muted mono" style="font-size:10.5px;">Sejak: ${esc(u.started_at || '-')}</div>
                </td>
                <td class="mono" style="font-size:11.5px;">
                  <div><span style="color:var(--emerald);">↓ ${fmtBytes(u.dl_bytes)}</span> / <span style="color:#0284c7;">↑ ${fmtBytes(u.ul_bytes)}</span></div>
                  <div class="text-muted" style="font-size:10.5px;">Total: ${fmtBytes(u.total_bytes)}</div>
                </td>
                <td class="text-right">
                  <button type="button" class="btn btn-danger btn-sm" onclick="Views.disconnectRadiusUser(${u.radacctid}, '${escJs(u.username)}')">⊘ Disconnect</button>
                </td>
              </tr>
            `).join('') : '<tr><td colspan="6" class="text-center text-muted" style="padding:32px;">Tidak ada sesi pengguna online aktif saat ini.</td></tr>'}
          </tbody>
        </table>
      </div>
    </div>
  `;

  let _onlSearchTmr = null;
  document.getElementById('onlSearchInp')?.addEventListener('input', (e) => {
    _onlineFilters.q = e.target.value;
    clearTimeout(_onlSearchTmr);
    _onlSearchTmr = setTimeout(() => applyOnlineFilters(), 260);
  });

  if (_onlineRefreshSec > 0) {
    _onlineTimer = setInterval(() => {
      if (document.hidden || state?.route !== 'radius_online') {
        stopRadiusTimers();
        return;
      }
      const vc = document.getElementById('viewContainer');
      if (vc) radius_online(vc);
    }, _onlineRefreshSec * 1000);
  }
}

function applyOnlineFilters() {
  _onlineFilters.q = document.getElementById('onlSearchInp')?.value || '';
  _onlineFilters.router_id = document.getElementById('onlRouterSel')?.value || 'all';
  _onlineFilters.service_type = document.getElementById('onlSvcSel')?.value || 'all';
  const vc = document.getElementById('viewContainer');
  if (vc) radius_online(vc);
}

function setOnlineAutoRefresh(sec) {
  _onlineRefreshSec = Math.max(0, Number(sec || 0));
  const vc = document.getElementById('viewContainer');
  if (vc) radius_online(vc);
}

async function disconnectRadiusUser(radacctid, username) {
  if (!confirm(`Putus koneksi (CoA Disconnect) untuk user "${username}" sekarang?`)) return;
  try {
    const res = await api('radius_coa_disconnect', { method: 'POST', body: { radacctid, username } });
    toast(res.message, 'warning');
    const vc = document.getElementById('viewContainer');
    if (vc) radius_online(vc);
  } catch (err) { toast(err.message, 'error'); }
}

// -------------------------------------------------------------------------
// 4. LOG AUTENTIKASI (RADIUS)
// -------------------------------------------------------------------------
async function radius_logs(el) {
  stopRadiusTimers();
  const res = await api('radius_logs', { params: _logsFilters });
  const d = res.data || {};
  const s = d.summary || {};
  const pg = d.pagination || { page: 1, per_page: 15, total: 0, total_pages: 1 };
  _logsCache = d.items || [];

  const csvUrl = `api.php?action=radius_logs_export_csv&q=${encodeURIComponent(_logsFilters.q)}&status=${encodeURIComponent(_logsFilters.status)}&time_range=${encodeURIComponent(_logsFilters.time_range)}&account_type=${encodeURIComponent(_logsFilters.account_type)}`;

  el.innerHTML = `
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
      <div>
        <h2 style="margin:0;font-size:19px;font-weight:800;display:flex;align-items:center;gap:8px;">📋 Log Autentikasi (RADIUS) <span class="badge badge-info mono">${s.total_logs || 0} Data</span></h2>
        <div class="text-secondary" style="font-size:12.5px;margin-top:3px;">Pantau riwayat login pelanggan PPPoE &amp; voucher hotspot secara real-time, sukses maupun ditolak.</div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <select id="logAutoRefSel" class="input" style="width:auto;padding:6px 10px;font-size:12px;" onchange="Views.setLogsAutoRefresh(this.value)">
          <option value="0" ${_logsRefreshSec === 0 ? 'selected' : ''}>↻ Auto-Refresh: Off</option>
          <option value="5" ${_logsRefreshSec === 5 ? 'selected' : ''}>Auto-Refresh: 5d</option>
          <option value="15" ${_logsRefreshSec === 15 ? 'selected' : ''}>Auto-Refresh: 15d</option>
          <option value="30" ${_logsRefreshSec === 30 ? 'selected' : ''}>Auto-Refresh: 30d</option>
        </select>
        <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('radius_logs')">↻ Refresh</button>
        <a class="btn btn-emerald btn-sm" href="${esc(csvUrl)}" target="_blank">⬇ Export CSV</a>
        <button type="button" class="btn btn-danger btn-sm" onclick="Views.clearAllRadiusLogs()">🗑 Bersihkan Log</button>
      </div>
    </div>

    <div class="exr-kpi-grid">
      <div class="exr-kpi-card">
        <div>
          <div class="exr-kpi-lbl">TOTAL RIWAYAT LOG</div>
          <div class="exr-kpi-val">${Number(s.total_logs || 0).toLocaleString('id-ID')}</div>
          <div class="exr-kpi-sub">Seluruh rekaman login sistem</div>
        </div>
        <div class="exr-kpi-ico" style="background:rgba(79,70,229,0.10);color:#4f46e5;">📄</div>
      </div>
      <div class="exr-kpi-card">
        <div>
          <div class="exr-kpi-lbl" style="color:var(--emerald);">LOGIN SUKSES <span class="badge badge-success" style="font-size:9.5px;margin-left:3px;">${s.accept_pct || 0}%</span></div>
          <div class="exr-kpi-val" style="color:var(--emerald);">${Number(s.accept_count || 0).toLocaleString('id-ID')}</div>
          <div class="exr-kpi-sub">Access-Accept (Kredensial Cocok)</div>
        </div>
        <div class="exr-kpi-ico" style="background:rgba(16,185,129,0.12);color:#059669;">✓</div>
      </div>
      <div class="exr-kpi-card">
        <div>
          <div class="exr-kpi-lbl" style="color:var(--rose);">LOGIN DITOLAK / GAGAL <span class="badge badge-danger" style="font-size:9.5px;margin-left:3px;">${s.reject_pct || 0}%</span></div>
          <div class="exr-kpi-val" style="color:var(--rose);">${Number(s.reject_count || 0).toLocaleString('id-ID')}</div>
          <div class="exr-kpi-sub">Access-Reject (Salah Password/User)</div>
        </div>
        <div class="exr-kpi-ico" style="background:rgba(244,63,94,0.10);color:#e11d48;">⚠</div>
      </div>
      <div class="exr-kpi-card">
        <div>
          <div class="exr-kpi-lbl" style="color:#b45309;">AKTIVITAS HARI INI</div>
          <div class="exr-kpi-val" style="color:#b45309;">${Number(s.today_count || 0).toLocaleString('id-ID')}</div>
          <div class="exr-kpi-sub">Request autentikasi 24 jam ini</div>
        </div>
        <div class="exr-kpi-ico" style="background:rgba(245,158,11,0.14);color:#b45309;">🕒</div>
      </div>
    </div>

    <div class="card" style="padding:12px 14px;margin-bottom:14px;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
        <div style="display:flex;gap:8px;flex-wrap:wrap;flex:1;">
          <input id="logSearchInp" class="input" style="min-width:210px;max-width:280px;padding:6px 10px;font-size:12.5px;" value="${esc(_logsFilters.q)}" placeholder="Cari username, reply, nama pelanggan...">
          <select id="logStatusSel" class="input" style="width:auto;padding:6px 10px;font-size:12px;" onchange="Views.applyLogsFilters()">
            <option value="all" ${_logsFilters.status === 'all' ? 'selected' : ''}>Semua Status</option>
            <option value="accept" ${_logsFilters.status === 'accept' ? 'selected' : ''}>Access-Accept (Sukses)</option>
            <option value="reject" ${_logsFilters.status === 'reject' ? 'selected' : ''}>Access-Reject (Gagal)</option>
          </select>
          <select id="logTimeSel" class="input" style="width:auto;padding:6px 10px;font-size:12px;" onchange="Views.applyLogsFilters()">
            <option value="all" ${_logsFilters.time_range === 'all' ? 'selected' : ''}>Semua Waktu</option>
            <option value="today" ${_logsFilters.time_range === 'today' ? 'selected' : ''}>Hari Ini</option>
            <option value="7d" ${_logsFilters.time_range === '7d' ? 'selected' : ''}>7 Hari Terakhir</option>
          </select>
          <select id="logTypeSel" class="input" style="width:auto;padding:6px 10px;font-size:12px;" onchange="Views.applyLogsFilters()">
            <option value="all" ${_logsFilters.account_type === 'all' ? 'selected' : ''}>Semua Tipe Akun</option>
            <option value="pppoe" ${_logsFilters.account_type === 'pppoe' ? 'selected' : ''}>PPPoE</option>
            <option value="hotspot" ${_logsFilters.account_type === 'hotspot' ? 'selected' : ''}>Hotspot</option>
          </select>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
          ${_logsSelected.size > 0 ? `<button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteSelectedRadiusLogs()">🗑 Hapus (${_logsSelected.size})</button>` : ''}
          <button type="button" class="btn ${_logsShowAllPass ? 'btn-primary' : 'btn-ghost'} btn-sm" onclick="Views.toggleAllLogPasswords()">👁 ${_logsShowAllPass ? 'Sembunyikan Password' : 'Buka Password'}</button>
          <select id="logPerPageSel" class="input" style="width:auto;padding:6px 10px;font-size:12px;" onchange="Views.applyLogsFilters()">
            ${[15, 30, 50].map(pp => `<option value="${pp}" ${Number(_logsFilters.per_page) === pp ? 'selected' : ''}>${pp} / hal</option>`).join('')}
          </select>
        </div>
      </div>
    </div>

    <div class="card">
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th style="width:30px;"><input type="checkbox" id="logChkAll" onchange="Views.toggleAllLogsSelect(this.checked)" ${_logsCache.length && _logsCache.every(x => _logsSelected.has(Number(x.id))) ? 'checked' : ''}></th>
              <th>Tanggal &amp; Waktu</th>
              <th>Username &amp; Identitas</th>
              <th>Password Diajukan</th>
              <th>Status &amp; Diagnosa</th>
              <th>Balasan (Reply)</th>
              <th class="text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            ${_logsCache.length ? _logsCache.map(l => {
              const showPw = _logsShowAllPass || _logsRevealed.has(Number(l.id));
              return `
                <tr>
                  <td><input type="checkbox" ${_logsSelected.has(Number(l.id)) ? 'checked' : ''} onchange="Views.toggleLogSelect(${l.id}, this.checked)"></td>
                  <td>
                    <div class="mono" style="font-weight:600;font-size:12px;">${esc(l.authdate || '-')}</div>
                    <div class="text-muted" style="font-size:10.5px;">${esc(relTimeId(l.authdate))}</div>
                  </td>
                  <td>
                    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                      <span class="mono" style="font-weight:700;">${esc(l.username)}</span>
                      <span class="badge ${l.account_type === 'PPPoE' ? 'badge-info' : (l.account_type === 'Hotspot' ? 'badge-gold' : 'badge-muted')}" style="font-size:9.5px;padding:1px 6px;">${esc(l.account_type)}</span>
                    </div>
                    ${l.customer_name ? `<div style="font-size:11px;margin-top:2px;color:#4f46e5;">${esc(l.customer_name)}${l.package_name ? ` • <span class="text-muted">${esc(l.package_name)}</span>` : ''}</div>` : ''}
                  </td>
                  <td>
                    <span class="exr-secret-pill">
                      <span>${showPw ? esc(l.pass || '-') : '••••••••'}</span>
                      <button type="button" class="btn btn-ghost btn-xs" style="padding:1px 5px;" onclick="Views.toggleLogPassword(${l.id})">${showPw ? '🙈' : '👁'}</button>
                    </span>
                  </td>
                  <td>
                    <div>${l.is_accept ? '<span class="badge badge-success" style="font-size:10px;">● Sukses</span>' : '<span class="badge badge-danger" style="font-size:10px;">● Gagal</span>'}</div>
                    <div style="font-size:11.5px;margin-top:2px;color:${l.is_accept ? '#059669' : '#e11d48'};">${esc(l.reason)}</div>
                  </td>
                  <td class="mono" style="font-weight:700;color:${l.is_accept ? '#059669' : '#e11d48'};">${esc(l.reply)}</td>
                  <td class="text-right" style="white-space:nowrap;">
                    <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openLogDetailModal(${l.id})" title="Detail">👁</button>
                    <button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteSingleRadiusLog(${l.id})" title="Hapus">🗑</button>
                  </td>
                </tr>
              `;
            }).join('') : '<tr><td colspan="7" class="text-center text-muted" style="padding:32px;">Belum ada log autentikasi yang cocok dengan filter.</td></tr>'}
          </tbody>
        </table>
      </div>
      <div style="display:flex;justify-content:space-between;align-items:center;padding:12px 16px;border-top:1px solid var(--border);font-size:12px;">
        <div class="text-muted">Menampilkan halaman <b>${pg.page}</b> dari <b>${pg.total_pages}</b> (${pg.total} log)</div>
        <div style="display:flex;gap:6px;">
          <button type="button" class="btn btn-ghost btn-sm" ${pg.page <= 1 ? 'disabled' : ''} onclick="Views.goLogsPage(${pg.page - 1})">← Sebelumnya</button>
          <button type="button" class="btn btn-ghost btn-sm" ${pg.page >= pg.total_pages ? 'disabled' : ''} onclick="Views.goLogsPage(${pg.page + 1})">Berikutnya →</button>
        </div>
      </div>
    </div>
  `;

  let _logSearchTmr = null;
  document.getElementById('logSearchInp')?.addEventListener('input', (e) => {
    _logsFilters.q = e.target.value;
    clearTimeout(_logSearchTmr);
    _logSearchTmr = setTimeout(() => applyLogsFilters(), 260);
  });

  if (_logsRefreshSec > 0) {
    _logsTimer = setInterval(() => {
      if (document.hidden || state?.route !== 'radius_logs') {
        stopRadiusTimers();
        return;
      }
      const vc = document.getElementById('viewContainer');
      if (vc) radius_logs(vc);
    }, _logsRefreshSec * 1000);
  }
}

function applyLogsFilters() {
  _logsFilters.q = document.getElementById('logSearchInp')?.value || '';
  _logsFilters.status = document.getElementById('logStatusSel')?.value || 'all';
  _logsFilters.time_range = document.getElementById('logTimeSel')?.value || 'all';
  _logsFilters.account_type = document.getElementById('logTypeSel')?.value || 'all';
  _logsFilters.per_page = Number(document.getElementById('logPerPageSel')?.value || 15);
  _logsFilters.page = 1;
  const vc = document.getElementById('viewContainer');
  if (vc) radius_logs(vc);
}

function goLogsPage(page) {
  _logsFilters.page = Math.max(1, Number(page || 1));
  const vc = document.getElementById('viewContainer');
  if (vc) radius_logs(vc);
}

function setLogsAutoRefresh(sec) {
  _logsRefreshSec = Math.max(0, Number(sec || 0));
  const vc = document.getElementById('viewContainer');
  if (vc) radius_logs(vc);
}

function toggleAllLogPasswords() {
  _logsShowAllPass = !_logsShowAllPass;
  const vc = document.getElementById('viewContainer');
  if (vc) radius_logs(vc);
}

function toggleLogPassword(id) {
  const nid = Number(id);
  if (_logsRevealed.has(nid)) _logsRevealed.delete(nid);
  else _logsRevealed.add(nid);
  const vc = document.getElementById('viewContainer');
  if (vc) radius_logs(vc);
}

function toggleLogSelect(id, checked) {
  const nid = Number(id);
  if (checked) _logsSelected.add(nid);
  else _logsSelected.delete(nid);
  const vc = document.getElementById('viewContainer');
  if (vc) radius_logs(vc);
}

function toggleAllLogsSelect(checked) {
  if (checked) _logsCache.forEach(x => _logsSelected.add(Number(x.id)));
  else _logsCache.forEach(x => _logsSelected.delete(Number(x.id)));
  const vc = document.getElementById('viewContainer');
  if (vc) radius_logs(vc);
}

function openLogDetailModal(id) {
  const l = _logsCache.find(x => Number(x.id) === Number(id));
  if (!l) return;
  openModal(`Detail Log Autentikasi #${l.id}`, `
    <div class="exr-modal-block" style="margin-bottom:0;">
      <div style="display:grid;grid-template-columns:130px 1fr;gap:8px;font-size:12.5px;">
        <div class="text-muted">Waktu Request</div><div class="mono"><b>${esc(l.authdate || '-')}</b></div>
        <div class="text-muted">Username</div><div class="mono"><b>${esc(l.username)}</b> (${esc(l.account_type)})</div>
        <div class="text-muted">Pelanggan</div><div>${esc(l.customer_name || '-')} ${l.package_name ? `• ${esc(l.package_name)}` : ''}</div>
        <div class="text-muted">Password Diajukan</div><div class="mono">${esc(l.pass || '-')}</div>
        <div class="text-muted">Reply EXRadius</div><div class="mono" style="font-weight:700;color:${l.is_accept ? '#059669' : '#e11d48'};">${esc(l.reply)}</div>
        <div class="text-muted">Diagnosa</div><div>${esc(l.reason)}</div>
        <div class="text-muted">NAS IP</div><div class="mono">${esc(l.nas_ip || '-')}</div>
      </div>
    </div>
  `, 480);
}

async function deleteSingleRadiusLog(id) {
  try {
    const res = await api('radius_logs_delete', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const vc = document.getElementById('viewContainer');
    if (vc) radius_logs(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function deleteSelectedRadiusLogs() {
  if (!_logsSelected.size) return;
  if (!confirm(`Hapus ${_logsSelected.size} log autentikasi terpilih?`)) return;
  try {
    const res = await api('radius_logs_delete', { method: 'POST', body: { ids: [..._logsSelected], mode: 'selected' } });
    _logsSelected.clear();
    toast(res.message, 'success');
    const vc = document.getElementById('viewContainer');
    if (vc) radius_logs(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function clearAllRadiusLogs() {
  if (!confirm('Bersihkan SEMUA riwayat log autentikasi (radpostauth)? Aksi ini tidak bisa dibatalkan.')) return;
  try {
    const res = await api('radius_logs_delete', { method: 'POST', body: { mode: 'all' } });
    _logsSelected.clear();
    toast(res.message, 'warning');
    const vc = document.getElementById('viewContainer');
    if (vc) radius_logs(vc);
  } catch (err) { toast(err.message, 'error'); }
}

export const exportsMap = {
  stopRadiusTimers,
  radius,
  onScriptControlChange,
  applyRosPreset,
  setScriptSnippet,
  refreshGeneratedScript,
  copyActiveRadiusScript,
  selectNasForScript,
  toggleNasSecret,
  syncAllRadius,
  applyNasRadius,
  testNasOne,
  testAllNasRadius,
  regenerateNasSecret,
  deleteNas,
  openNasModal,
  openNasModalById,
  openRadiusServerModal,
  routers,
  openRouterModal,
  openRouterModalById,
  quickCreateAreaForRouter,
  openRouterScript,
  testRouterOne,
  testAllRoutersNow,
  syncRouterBackup,
  toggleRouterLocalFailover,
  toggleRouterAutoFailover,
  deleteRouterItem,
  radius_online,
  applyOnlineFilters,
  setOnlineAutoRefresh,
  disconnectRadiusUser,
  radius_logs,
  applyLogsFilters,
  goLogsPage,
  setLogsAutoRefresh,
  toggleAllLogPasswords,
  toggleLogPassword,
  toggleLogSelect,
  toggleAllLogsSelect,
  openLogDetailModal,
  deleteSingleRadiusLog,
  deleteSelectedRadiusLogs,
  clearAllRadiusLogs,
};
