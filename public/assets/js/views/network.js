import { api, fmtRp, esc, escJs, statusBadge, opticalBadge, toast, openModal, closeModal, openDrawer, closeDrawer, navigate, state, copyCode } from './shared.js?v=11.75';

let _routerSearch = '';
let _routerAreaFilter = '';
let _routerAreasCache = [];
let _routerEmpsCache = [];
let _routersPayloadCache = null;

function refreshAfterRouterAction() {
  if (state.route === 'noc') {
    navigate('noc');
    return;
  }
  _radiusTab = 'routers';
  navigate('radius');
}

async function routers(el) {
  return radius(el, 'routers');
}

function renderRouterDirectory(el, data, embedded = false) {
  if (!el) return;
  const src = data || _routersPayloadCache || {};
  _routersPayloadCache = src;
  const list = src.routers || [];
  const areas = src.areas || [];
  const stats = src.stats || {};
  state.cache.routers = list;
  _routerAreasCache = areas;
  _routerEmpsCache = src.employees || [];
  const nasList = window._nasCache || [];

  const areaOptions = [...new Set([
    ...areas.map(area => area.name).filter(Boolean),
    ...list.map(router => router.area_display || router.location).filter(area => area && area !== '-'),
  ])].sort((a, b) => a.localeCompare(b));

  if (!areaOptions.includes(_routerAreaFilter)) _routerAreaFilter = '';

  el.innerHTML = `
    <section class="router-directory" aria-labelledby="routerDirectoryTitle">
      ${embedded ? `
      <div class="toolbar" style="margin-bottom:10px;flex-wrap:wrap;gap:8px;">
        <div class="text-secondary">
          Daftar Router MikroTik (${Number(stats.online_routers ?? 0)} / ${Number(stats.total_routers ?? list.length)} Online · ${Number(stats.covered_areas ?? 0)}/${Number(stats.total_areas ?? 0)} area terlayani) — otomatis tersinkron ke NAS FreeRADIUS.
        </div>
        <div class="router-directory-actions" style="display:flex;gap:8px;flex-wrap:wrap;">
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.switchRadiusTab('nas')">⇄ NAS Clients (${nasList.length})</button>
          <button type="button" class="btn router-primary btn-sm" onclick="Views.openRouterModal()">Tambah router</button>
        </div>
      </div>
      ` : `
      <header class="router-directory-header">
        <div>
          <h2 id="routerDirectoryTitle">Router MikroTik</h2>
          <p>Kelola koneksi router, area layanan, dan akses perangkat.</p>
        </div>
        <div class="router-directory-actions">
          <button type="button" class="btn btn-ghost" onclick="App.navigate('radius')">Kelola RADIUS</button>
          <button type="button" class="btn router-primary" onclick="Views.openRouterModal()">Tambah router</button>
        </div>
      </header>

      <dl class="router-summary">
        <div><dt>Total router</dt><dd>${Number(stats.total_routers ?? list.length)}</dd></div>
        <div><dt><span class="router-dot router-dot-online" aria-hidden="true"></span>Online</dt><dd>${Number(stats.online_routers ?? 0)}</dd></div>
        <div><dt><span class="router-dot router-dot-offline" aria-hidden="true"></span>Offline</dt><dd>${Number(stats.offline_routers ?? 0)}</dd></div>
        <div><dt>Area terlayani</dt><dd>${Number(stats.covered_areas ?? 0)} <span>/ ${Number(stats.total_areas ?? 0)}</span></dd></div>
      </dl>
      `}

      <div class="router-list-panel">
        <div class="router-toolbar">
          <div class="router-filters">
            <input id="rtrSearchInp" type="search" class="input" aria-label="Cari router" value="${esc(_routerSearch)}" placeholder="Cari nama, IP, area, atau PIC">
            <select id="rtrAreaFilterSel" class="input" aria-label="Filter area">
              <option value="">Semua area</option>
              ${areaOptions.map(area => `<option value="${esc(area)}" ${_routerAreaFilter === area ? 'selected' : ''}>${esc(area)}</option>`).join('')}
            </select>
          </div>
          <button type="button" class="btn btn-ghost" onclick="Views.testAllRouters()">Cek koneksi</button>
        </div>

        <div class="router-table-wrap">
          <table class="router-table" aria-label="Daftar router MikroTik">
            <thead>
              <tr>
                <th scope="col">Router</th>
                <th scope="col">Area layanan</th>
                <th scope="col">Port akses</th>
                <th scope="col">Penanggung jawab</th>
                <th scope="col">Backup &amp; failover</th>
                <th scope="col">Koneksi</th>
                <th scope="col">Aksi</th>
              </tr>
            </thead>
            <tbody id="routerDirectoryRows"></tbody>
          </table>
        </div>
        <footer class="router-list-footer" id="routerDirectoryCount" aria-live="polite"></footer>
      </div>
    </section>
  `;

  const rows = el.querySelector('#routerDirectoryRows');
  const count = el.querySelector('#routerDirectoryCount');
  const search = el.querySelector('#rtrSearchInp');
  const area = el.querySelector('#rtrAreaFilterSel');

  function renderRows() {
    const term = _routerSearch.trim().toLowerCase();
    const filtered = list.filter(router => {
      if (_routerAreaFilter && (router.area_display || router.location || '') !== _routerAreaFilter) return false;
      return [
        router.name, router.host, router.public_ip, router.vpn_ip, router.area_display,
        router.location, router.pic_display_name, router.pic_display_role,
      ].join(' ').toLowerCase().includes(term);
    });
    rows.innerHTML = filtered.length
      ? filtered.map(renderRouterRow).join('')
      : `<tr class="router-empty"><td colspan="7">${
          list.length ? 'Router tidak ditemukan. Periksa kata kunci atau filter area.' : 'Belum ada router pada cabang ini.'
        }</td></tr>`;
    count.textContent = `${filtered.length} dari ${list.length} router`;
  }

  search.addEventListener('input', () => {
    _routerSearch = search.value;
    renderRows();
  });
  area.addEventListener('change', () => {
    _routerAreaFilter = area.value;
    renderRows();
  });
  rows.addEventListener('click', event => {
    const button = event.target.closest('[data-delete-router]');
    if (button) deleteRouter(Number(button.dataset.deleteRouter), button.dataset.routerName);
  });
  renderRows();
}

const ROUTER_OS_VERSION_LIST = [
  { key: 'auto', major: 0, group: 'Universal (Otomatis)', label: 'Auto-Detect Universal (Semua RouterOS v6.40+ & v7.x)', short: 'Auto v6/v7', wireguard: true },
  { key: 'v7_16_plus', major: 7, group: 'Seri RouterOS v7', label: 'RouterOS 7.16+ – 7.18+ (Terbaru / Stable)', short: 'ROS 7.16+', wireguard: true },
  { key: 'v7_15', major: 7, group: 'Seri RouterOS v7', label: 'RouterOS 7.15 – 7.15.x', short: 'ROS 7.15', wireguard: true },
  { key: 'v7_13_14', major: 7, group: 'Seri RouterOS v7', label: 'RouterOS 7.13 – 7.14.x (Stabil Menengah)', short: 'ROS 7.13–14', wireguard: true },
  { key: 'v7_7_12', major: 7, group: 'Seri RouterOS v7', label: 'RouterOS 7.7 – 7.12.x (v7 Standar)', short: 'ROS 7.7–12', wireguard: true },
  { key: 'v7_1_6', major: 7, group: 'Seri RouterOS v7', label: 'RouterOS 7.1 – 7.6.x (v7 Awal / Legacy)', short: 'ROS 7.1–7.6', wireguard: true },
  { key: 'v6_49_18_plus', major: 6, group: 'Seri RouterOS v6', label: 'RouterOS 6.49.18+ (v6 Terakhir)', short: 'ROS 6.49.18+', wireguard: false },
  { key: 'v6_49_x', major: 6, group: 'Seri RouterOS v6', label: 'RouterOS 6.49 – 6.49.17 (Long-Term)', short: 'ROS 6.49.x', wireguard: false },
  { key: 'v6_45_48', major: 6, group: 'Seri RouterOS v6', label: 'RouterOS 6.45 – 6.48.x (Klasik LTS)', short: 'ROS 6.45–48', wireguard: false },
  { key: 'v6_40_44', major: 6, group: 'Seri RouterOS v6', label: 'RouterOS 6.40 – 6.44.x (Legacy)', short: 'ROS 6.40–44', wireguard: false },
  { key: 'v6_older', major: 6, group: 'Seri RouterOS v6', label: 'RouterOS 6.30 – 6.39.x (Ultra Legacy)', short: 'ROS 6.30–39', wireguard: false },
];

function normalizeRosKey(raw, fallback = 'auto') {
  const v = String(raw ?? '').trim();
  if (!v) return fallback;
  if (v === '7' || v === 'v7') return 'v7_16_plus';
  if (v === '6' || v === 'v6') return 'v6_49_18_plus';
  if (ROUTER_OS_VERSION_LIST.some(x => x.key === v)) return v;
  return fallback;
}

function formatRosBadge(raw) {
  const k = normalizeRosKey(raw, 'auto');
  return ROUTER_OS_VERSION_LIST.find(x => x.key === k)?.short || 'Auto v6/v7';
}

function renderRosGroupedOptions(selectedKey, customMap = null) {
  const norm = normalizeRosKey(selectedKey, customMap ? Object.keys(customMap)[0] || 'auto' : 'auto');
  const entries = customMap
    ? Object.entries(customMap).map(([key, item]) => {
        const meta = ROUTER_OS_VERSION_LIST.find(x => x.key === normalizeRosKey(key, key));
        return {
          key,
          group: item?.group || meta?.group || 'Versi RouterOS',
          label: item?.label || meta?.label || key,
        };
      })
    : ROUTER_OS_VERSION_LIST;

  const byGroup = new Map();
  entries.forEach(item => {
    if (!byGroup.has(item.group)) byGroup.set(item.group, []);
    byGroup.get(item.group).push(item);
  });

  return Array.from(byGroup.entries()).map(([group, list]) =>
    '<optgroup label="' + esc(group) + '">' +
    list.map(o => '<option value="' + esc(o.key) + '"' + (String(norm) === String(o.key) || String(selectedKey) === String(o.key) ? ' selected' : '') + '>' + esc(o.label) + '</option>').join('') +
    '</optgroup>'
  ).join('');
}

function downloadRouterScript(id, baseName = 'exradius-mikrotik') {
  const el = document.getElementById(id);
  const content = el ? String(el.value || '') : '';
  if (!content.trim()) { toast('Script belum tersedia untuk diunduh.', 'warning'); return; }
  const sel = document.getElementById(id + 'Version');
  const verSuffix = sel ? '_' + String(sel.value || 'ros').replace(/[^a-z0-9_-]/gi, '') : '';
  const safeBase = String(baseName || 'exradius-mikrotik').toLowerCase().replace(/[^a-z0-9_-]+/g, '-').replace(/^-+|-+$/g, '') || 'exradius-mikrotik';
  const blob = new Blob([content], { type: 'text/plain;charset=utf-8' });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = `${safeBase}${verSuffix}.rsc`;
  document.body.appendChild(a);
  a.click();
  setTimeout(() => { URL.revokeObjectURL(url); a.remove(); }, 250);
  toast(`File ${safeBase}${verSuffix}.rsc diunduh.`, 'success');
}

function renderRouterRow(router) {
  const id = Number(router.id);
  const online = router.status === 'online';
  const simulator = router.mode === 'simulator';
  const mirrored = Number(router.backup_synced_count || 0);
  const local = Number(router.local_failover_active) === 1;
  const auto = Number(router.auto_failover) === 1;
  const transport = router.connection_type === 'vpn'
    ? `VPN ${(router.vpn_type || '').toUpperCase()}`.trim() : 'IP publik';
  const rosLabel = router.ros_version_label || formatRosBadge(router.ros_version);
  const statusNote = simulator ? 'Mode simulasi'
    : router.last_status_note || (online ? 'API terautentikasi' : 'Menunggu pemeriksaan API');

  return `
    <tr>
      <th scope="row">
        <span class="router-row-name">${esc(router.name)}</span>
        <span class="router-endpoint"><code>${esc(router.host || '—')}</code><span>${esc(transport)} · ${esc(rosLabel)}</span></span>
      </th>
      <td data-label="Area layanan">
        <span class="router-cell-value">${esc(router.area_display || router.location || '—')}</span>
        <span class="router-cell-note">${Number(router.total_customers || 0)} pelanggan · ${Number(router.total_odps || 0)} ODP</span>
      </td>
      <td data-label="Port akses">
        <div class="router-ports"><span>API <code>${Number(router.api_port || 8728)}</code></span><span>Winbox <code>${Number(router.winbox_port || 8291)}</code></span></div>
      </td>
      <td data-label="Penanggung jawab">
        <span class="router-cell-value">${esc(router.pic_display_name || 'Admin NOC')}</span>
        <span class="router-cell-note">${esc(router.pic_display_role || 'Admin')}</span>
      </td>
      <td data-label="Backup dan failover">
        <span class="router-cell-value">${mirrored ? `${mirrored} akun dicadangkan` : 'Belum dicadangkan'}</span>
        <span class="router-cell-note">${local ? 'Failover lokal aktif' : (auto ? 'Failover otomatis aktif' : 'Failover nonaktif')}</span>
      </td>
      <td data-label="Koneksi">
        <span class="router-connection ${online ? 'is-online' : 'is-offline'}">
          <span class="router-dot router-dot-${online ? 'online' : 'offline'}" aria-hidden="true"></span>${online ? 'Online' : 'Offline'}
        </span>
        <span class="router-cell-note">${esc(statusNote)}</span>
      </td>
      <td class="router-row-actions" data-label="Aksi">
        <button type="button" class="btn btn-ghost" onclick="Views.openRouterScriptModal(${id})">Script</button>
        <details class="router-action-details">
          <summary aria-label="Kelola ${esc(router.name)}">Kelola</summary>
          <div class="router-action-list">
            <button type="button" onclick="Views.openRouterModalById(${id})">Edit router</button>
            <button type="button" onclick="Views.testRouter(${id})">Cek koneksi</button>
            <button type="button" onclick="Views.syncRouterBackup(${id})">Sinkronkan backup</button>
            <button type="button" onclick="Views.toggleRouterLocalFailover(${id})">${local ? 'Pulihkan RADIUS' : 'Aktifkan failover lokal'}</button>
            <button type="button" onclick="Views.toggleRouterAutoFailover(${id})">${auto ? 'Nonaktifkan failover otomatis' : 'Aktifkan failover otomatis'}</button>
            <button type="button" class="router-delete" data-delete-router="${id}" data-router-name="${esc(router.name || '')}">Hapus router</button>
          </div>
        </details>
      </td>
    </tr>
  `;
}

function routerScriptPicker(id, versions, selected, account = '') {
  const options = renderRosGroupedOptions(selected, versions || {});
  return '<div class="form-group"><label class="form-label" for="' + id + 'Version">Versi RouterOS Target (11 Pilihan Lengkap)</label>'
    + '<select class="input" id="' + id + 'Version">' + options + '</select>'
    + '<div id="' + id + 'Compat" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:6px;"></div></div>'
    + '<div id="' + id + 'NasWrap" class="form-group" style="display:none;">'
    + '<label class="form-label" for="' + id + 'Nas">IP tunnel NAS di EXRadius</label>'
    + '<input class="input" id="' + id + 'Nas" inputmode="decimal" autocomplete="off"></div>'
    + '<div id="' + id + 'Credentials" class="form-grid" style="display:none;">'
    + '<div class="form-group"><label class="form-label" for="' + id + 'User">Username VPN</label>'
    + '<input class="input" id="' + id + 'User" autocomplete="off" value="' + esc(account) + '"></div>'
    + '<div class="form-group"><label class="form-label" for="' + id + 'Password">Password VPN</label>'
    + '<input class="input" id="' + id + 'Password" type="password" autocomplete="off"></div></div>'
    + '<p id="' + id + 'Notice" class="text-muted" role="status" style="font-size:12px;"></p>'
    + '<div id="' + id + 'Unavailable" style="display:none;padding:16px;border-radius:12px;background:rgba(245,158,11,0.09);border:1px dashed rgba(245,158,11,0.55);color:var(--text-primary);font-size:12.5px;line-height:1.55;"></div>'
    + '<textarea id="' + id + '" class="input mono" aria-label="Script RouterOS" style="min-height:330px;font-size:11.5px;line-height:1.55;" readonly></textarea>';
}

function routerOsLiteral(value) {
  const bytes = new TextEncoder().encode(value);
  const escaped = Array.from(bytes, byte => {
    const char = String.fromCharCode(byte);
    if (byte < 32 || byte > 126 || char === '?') return '\\' + byte.toString(16).padStart(2, '0').toUpperCase();
    return ['\\', '"', '$'].includes(char) ? '\\' + char : char;
  });
  return '"' + escaped.join('') + '"';
}

function bindRouterScriptPicker(id, versions, onVersionChange = () => {}, vpnPassword = '', pickerOpts = {}) {
  const select = document.getElementById(id + 'Version');
  const compat = document.getElementById(id + 'Compat');
  const credentials = document.getElementById(id + 'Credentials');
  const nasWrap = document.getElementById(id + 'NasWrap');
  const nas = document.getElementById(id + 'Nas');
  const user = document.getElementById(id + 'User');
  const password = document.getElementById(id + 'Password');
  const notice = document.getElementById(id + 'Notice');
  const unavail = document.getElementById(id + 'Unavailable');
  const text = document.getElementById(id);
  const copy = document.getElementById(id + 'Copy');
  const dlBtn = document.getElementById(id + 'Download');
  if (!select || !text || !copy) return;
  if (password) password.value = vpnPassword;
  const serverConnMode = pickerOpts?.serverConnMode || 'both';

  function update() {
    const key = select.value;
    const version = versions?.[key] || versions?.[normalizeRosKey(key, key)];
    const meta = ROUTER_OS_VERSION_LIST.find(x => x.key === normalizeRosKey(key, key));
    if (compat) {
      const wgOk = version?.wireguard ?? meta?.wireguard ?? false;
      const majorNum = version?.major ?? meta?.major ?? 0;
      const vpnAllowed = serverConnMode !== 'public_ip';
      const pubAllowed = serverConnMode !== 'vpn';
      compat.innerHTML = [
        `<span class="badge ${wgOk && vpnAllowed ? 'badge-success' : 'badge-muted'}" style="font-size:10px;">${!vpnAllowed ? '✕ WireGuard (Server IP Public Only)' : (wgOk ? '✓ WireGuard Ready' : '✕ WireGuard (Butuh v7+)')}</span>`,
        `<span class="badge ${vpnAllowed ? 'badge-info' : 'badge-muted'}" style="font-size:10px;">${vpnAllowed ? '✓ SSTP' : '✕ SSTP'}</span>`,
        `<span class="badge ${vpnAllowed ? 'badge-info' : 'badge-muted'}" style="font-size:10px;">${vpnAllowed ? '✓ OpenVPN' : '✕ OpenVPN'}</span>`,
        `<span class="badge ${vpnAllowed ? 'badge-info' : 'badge-muted'}" style="font-size:10px;">${vpnAllowed ? '✓ L2TP/IPSec' : '✕ L2TP/IPSec'}</span>`,
        `<span class="badge ${pubAllowed ? 'badge-success' : 'badge-muted'}" style="font-size:10px;">${pubAllowed ? '✓ IP Public' : '✕ IP Public (Server VPN Only)'}</span>`,
        majorNum === 0 ? '<span class="badge badge-purple" style="font-size:10px;">⚡ Auto Syntax v6/v7</span>' : '',
      ].filter(Boolean).join('');
    }
    let script = version?.script || '';
    const showCredentials = Boolean(script && version.vpn_password);
    const showNas = Boolean(script && version.nas_address);
    if (credentials) credentials.style.display = showCredentials ? 'grid' : 'none';
    if (nasWrap) nasWrap.style.display = showNas ? '' : 'none';
    const missingCredentials = showCredentials && (!user?.value?.trim() || !password?.value);
    const address = (nas?.value || '').trim();
    const validNas = /^(?:[0-9]{1,3}\.){3}[0-9]{1,3}$/.test(address)
      && address.split('.').every(part => Number(part) <= 255 && String(Number(part)) === part);
    const missingNas = showNas && !validNas;
    if (notice) {
      notice.textContent = [
        script ? version?.notice : '',
        missingNas ? 'Masukkan IP tunnel yang tercatat pada NAS atau buka script dari data router.' : '',
        missingCredentials ? 'Isi akun VPN agar script siap ditempel. Password hanya dipakai di pratinjau ini.' : '',
      ].filter(Boolean).join(' ');
    }
    if (unavail) {
      if (!script) {
        unavail.style.display = 'block';
        unavail.innerHTML = `<b>⚠ Script Tidak Tersedia untuk Kombinasi Ini</b><div style="margin-top:4px;color:var(--text-secondary);">${esc(version?.notice || 'Pilih kombinasi metode koneksi / versi RouterOS yang kompatibel.')}</div>`;
        text.style.display = 'none';
      } else {
        unavail.style.display = 'none';
        unavail.innerHTML = '';
        text.style.display = '';
      }
    }
    const disabled = !script || missingCredentials || missingNas;
    copy.disabled = disabled;
    if (dlBtn) dlBtn.disabled = disabled;
    if (showNas && validNas) {
      script = script.replace(' "ISI_IP_TUNNEL_NAS"', ' ' + routerOsLiteral(address));
    }
    if (showCredentials) {
      script = script
        .replace(/^([ \t]*:local exVpnUser ).*$/m, (_, prefix) => prefix + routerOsLiteral(user.value.trim() || 'ISI_USERNAME_VPN'))
        .replace(/^([ \t]*:local exVpnPassword ).*$/m, (_, prefix) => prefix + routerOsLiteral(password.value || 'ISI_PASSWORD_VPN'));
    }
    text.value = script;
  }

  select.addEventListener('change', () => {
    onVersionChange(select.value);
    update();
  });
  user.addEventListener('input', update);
  password.addEventListener('input', update);
  nas.addEventListener('input', update);
  copy.addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText(text.value);
      toast('Script disalin.', 'success');
    } catch {
      text.select();
      if (document.execCommand('copy')) {
        toast('Script disalin.', 'success');
      } else {
        toast('Script sudah dipilih. Tekan Ctrl+C untuk menyalin.', 'info');
      }
    }
  });
  update();
}

async function openRouterScriptModal(id) {
  try {
    const res = await api('router_script', { params: { id } });
    const d = res.data || {};
    const safeRouterSlug = String(d.router_name || 'router').toLowerCase().replace(/[^a-z0-9]+/g, '-');
    openModal(`</> Script Integrasi RouterOS — ${esc(d.router_name || '')}`, `
      <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12px;margin-bottom:10px;display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
        <span>Jalur: <b>${d.connection_type === 'vpn' ? '🔒 VPN Tunnel' + (d.vpn_type ? ' (' + esc(String(d.vpn_type).toUpperCase()) + ')' : '') : '🌐 IP Public'}</b> • NAS: <code class="mono">${esc(d.endpoint || '-')}</code> → RADIUS: <code class="mono">${esc(d.radius_server || '-')}</code></span>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          <button type="button" id="singleRouterScriptBoxDownload" class="btn btn-ghost btn-sm" onclick="Views.downloadRouterScript('singleRouterScriptBox', 'exradius-${escJs(safeRouterSlug)}')">⬇ .rsc</button>
          <button type="button" id="singleRouterScriptBoxCopy" class="btn btn-primary btn-sm">Salin Script</button>
        </div>
      </div>
      ${routerScriptPicker('singleRouterScriptBox', d.scripts, d.ros_version, d.vpn_account)}
      <div style="display:flex;justify-content:flex-end;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Tutup</button>
      </div>
    `, 760);
    bindRouterScriptPicker('singleRouterScriptBox', d.scripts, () => {}, d.vpn_password || '');
  } catch (err) { toast(err.message, 'error'); }
}

async function testAllRouters() {
  try {
    const res = await api('router_test_all', { method: 'POST' });
    toast(res.message, res.data?.offline > 0 ? 'warning' : 'success');
    refreshAfterRouterAction();
  } catch (err) { toast(err.message, 'error'); }
}

async function syncRouterBackup(id) {
  try {
    const res = await api('router_backup_sync', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    refreshAfterRouterAction();
  } catch (err) { toast(err.message, 'error'); }
}

async function toggleRouterLocalFailover(id) {
  try {
    const res = await api('router_toggle_local_failover', { method: 'POST', body: { id } });
    toast(res.message, res.data?.local_failover_active ? 'warning' : 'success');
    refreshAfterRouterAction();
  } catch (err) { toast(err.message, 'error'); }
}

async function toggleRouterAutoFailover(id) {
  try {
    const res = await api('router_toggle_auto_failover', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    refreshAfterRouterAction();
  } catch (err) { toast(err.message, 'error'); }
}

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
          <button class="btn btn-ghost btn-sm" style="color:var(--accent);" onclick="Views.openRemoteOntByIp('${escJs(s.static_ip || '')}', ${s.id}, null, '')" title="Remote ONT via IP">🌐 ONT</button>
          ${Number(s.is_online)
            ? `<button class="btn btn-danger btn-sm" onclick="Views.sessionAction(${s.id}, 'kick')">Kick</button>`
            : (s.status === 'active'
                ? `<button class="btn btn-emerald btn-sm" onclick="Views.sessionAction(${s.id}, 'reconnect')">Reconnect</button>`
                : (s.status === 'isolated'
                    ? `<button class="btn btn-ghost btn-sm" onclick="Views.toggleIsolir(${s.id}, false)">Un-Isolir</button>`
                    : `<button class="btn btn-emerald btn-sm" onclick="Views.toggleIsolir(${s.id}, false)">▶ Aktifkan Cuti</button>`))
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
      <button class="btn btn-primary btn-sm" onclick="Views.openRouterModal()">+ Tambah Router MikroTik</button>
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
          <div style="display:flex;gap:8px;margin-top:auto;">
            <button class="btn btn-primary btn-sm" style="flex:1;" onclick="Views.testRouter(${r.id})">⟳ Test &amp; Sync API</button>
            <button class="btn btn-ghost btn-sm" onclick="Views.openRouterModalById(${r.id})">Config</button>
          </div>
        </div>
      `).join('') : `<div class="card" style="grid-column:1/-1;text-align:center;padding:28px;" class="text-muted">Belum ada router MikroTik terdaftar pada POP ini.</div>`}
    </div>

    <div class="card" style="margin-bottom:20px;">
      <div class="card-header">
        <div><h3 class="card-title">Real-Time Backbone Throughput Oscilloscope</h3><div class="card-subtitle">Sinkron otomatis setiap 3 detik dengan total trafik router POP aktif</div></div>
      </div>
      <canvas id="liveTrafficCanvas"></canvas>
    </div>

    <div class="card">
      <div class="card-header" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
        <div><h3 class="card-title">Active PPPoE, Hotspot &amp; Dedicated Sessions</h3><div class="card-subtitle">Monitor pemakaian bandwidth pelanggan &amp; kontrol sesi langsung ke FreeRADIUS / RouterOS</div></div>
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

async function openRouterModal(existing = null) {
  const r = existing || {};
  const isEdit = Boolean(r.id);
  if (!_routerAreasCache.length || !_routerEmpsCache.length) {
    try {
      const ov = (await api('routers_overview')).data || {};
      _routerAreasCache = ov.areas || [];
      _routerEmpsCache = ov.employees || [];
    } catch (_) {}
  }
  const initConn = r.connection_type === 'vpn' ? 'vpn' : 'public_ip';
  const initVpnType = r.vpn_type || 'wireguard';
  const initRosVersion = normalizeRosKey(r.ros_version, 'auto');
  const initPubIp = r.public_ip || (initConn === 'public_ip' ? (r.host || '') : '');
  const initVpnIp = r.vpn_ip || (initConn === 'vpn' ? (r.host || '') : '');
  const initVpnAuto = !isEdit || Number(r.vpn_ip_auto) === 1;
  const initMonitor = r.noc_monitor_source || 'mikrotik_api';
  const initMirror = Number(r.auto_mirror_backup || 0) === 1;
  const initAutoFo = Number(r.auto_failover || 0) === 1;
  const initPicName = r.pic_name || r.pic_display_name || '';
  const initPicRole = r.pic_role || r.pic_display_role || 'Admin';

  openModal(isEdit ? `Edit Data Router Mikrotik — ${esc(r.name)}` : 'Tambah Data Router Mikrotik', `
    <div class="text-muted" style="font-size:12px;margin:-6px 0 14px;">Konfigurasi router Mikrotik, coverage area, port API &amp; Winbox.</div>
    <form id="routerForm">
      <input type="hidden" name="id" value="${r.id || ''}">

      <div style="border:1px solid var(--border-strong);border-radius:14px;padding:14px 16px;margin-bottom:12px;background:var(--bg-card);">
        <div style="font-size:12px;font-weight:800;letter-spacing:0.04em;margin-bottom:10px;display:flex;align-items:center;gap:6px;">
          <span>ⓘ</span> <span>INFORMASI ROUTER &amp; AREA</span>
        </div>
        <div style="padding:10px 12px;border-radius:10px;background:rgba(245,158,11,0.1);border:1px solid rgba(245,158,11,0.35);color:var(--text-primary);font-size:12px;margin-bottom:12px;display:flex;align-items:flex-start;gap:8px;line-height:1.45;">
          <span style="color:var(--gold);">⚠</span>
          <span><b>Penting:</b> Jangan mengubah Identity Mikrotik setelah router dibuat agar relasi RADIUS dan API tetap terhubung.</span>
        </div>

        <div class="form-grid">
          <div class="form-group full">
            <label class="form-label">NAMA ROUTER <span style="color:var(--rose);">*WAJIB</span></label>
            <input class="input mono" name="name" required value="${esc(r.name || '')}" placeholder="CONTOH: MIKROTIK-PUSAT, CCR1009, RB750GR3...">
          </div>

          <div class="form-group full">
            <label class="form-label">Metode Koneksi Router</label>
            <select class="input" id="rtrConnTypeSel" name="connection_type">
              <option value="public_ip" ${initConn === 'public_ip' ? 'selected' : ''}>IP Publik ISP (langsung)</option>
              <option value="vpn" ${initConn === 'vpn' ? 'selected' : ''}>VPN Tunnel</option>
            </select>
          </div>

          <div class="form-group">
            <label class="form-label" for="rtrRosVersionSel">Versi RouterOS Target</label>
            <select class="input" id="rtrRosVersionSel" name="ros_version">
              ${renderRosGroupedOptions(initRosVersion)}
            </select>
            <div class="text-muted" style="font-size:11px;margin-top:3px;">Sesuaikan dengan versi RouterOS perangkat penyewa (otomatis diprioritaskan saat membuka Script Integrasi).</div>
          </div>

          <div class="form-group full" id="rtrRosVpnWarn" style="display:none;padding:9px 12px;border-radius:10px;background:rgba(245,158,11,0.1);border:1px solid rgba(245,158,11,0.4);font-size:12px;color:var(--text-primary);"></div>

          <div class="form-group full" id="rtrPubIpWrap" style="display:${initConn === 'public_ip' ? 'block' : 'none'};">
            <label class="form-label">IP Sumber NAS (Mikrotik)</label>
            <input class="input mono" id="rtrPubIpInp" name="public_ip" value="${esc(initPubIp)}" placeholder="Contoh: 192.168.1.1 atau IP Publik Mikrotik">
          </div>

          <div class="form-group" id="rtrVpnIpWrap" style="display:${initConn === 'vpn' ? 'block' : 'none'};">
            <label class="form-label" for="rtrVpnIpInp">IP Tunnel VPN Router (NAS)</label>
            <input class="input mono" id="rtrVpnIpInp" name="vpn_ip" value="${esc(initVpnIp)}" aria-describedby="rtrVpnIpStatus">
            <label id="rtrVpnAutoLabel" style="display:flex;align-items:center;gap:6px;margin-top:6px;">
              <input type="checkbox" id="rtrVpnAuto" name="vpn_ip_auto" value="1" ${initVpnAuto ? 'checked' : ''}>
              Ambil IP otomatis dari server VPN
            </label>
            <div id="rtrVpnIpStatus" class="text-muted" role="status" style="font-size:12px;margin-top:4px;"></div>
          </div>
          <div class="form-group" id="rtrVpnTypeWrap" style="display:${initConn === 'vpn' ? 'block' : 'none'};">
            <label class="form-label">Protokol Tunnel VPN</label>
            <select class="input" id="rtrVpnTypeSel" name="vpn_type">
              <option value="wireguard" ${initVpnType === 'wireguard' ? 'selected' : ''}>WireGuard (RouterOS v7)</option>
              <option value="l2tp" ${initVpnType === 'l2tp' ? 'selected' : ''}>L2TP / IPSec</option>
              <option value="sstp" ${initVpnType === 'sstp' ? 'selected' : ''}>SSTP</option>
              <option value="openvpn" ${initVpnType === 'openvpn' ? 'selected' : ''}>OpenVPN</option>
            </select>
          </div>
          <div class="form-group full" id="rtrVpnAccountWrap" style="display:none;">
            <label class="form-label" for="rtrVpnAccountInp">Akun VPN router</label>
            <input class="input mono" id="rtrVpnAccountInp" name="vpn_account" maxlength="27" autocomplete="off" readonly value="${esc(r.vpn_account || '')}" placeholder="Dibuat otomatis saat router disimpan">
            <div class="text-muted" style="font-size:12px;">Username dan password dibuat oleh server dan tersedia di Script MikroTik.</div>
          </div>

          <div class="form-group full">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:5px;">
              <label class="form-label" style="margin:0;">AREA COVERAGE / WILAYAH</label>
              <button type="button" id="rtrToggleNewAreaBtn" class="btn btn-ghost btn-sm" style="padding:2px 8px;font-size:11px;color:var(--accent);">+ Buat Area Baru</button>
            </div>
            <select class="input" id="rtrAreaSel" name="area_id">
              <option value="">-- Pilih Area / Kelompok Wilayah --</option>
              ${_routerAreasCache.map(a => `<option value="${a.id}" data-name="${esc(a.name)}" ${(Number(r.area_id) === Number(a.id) || (!r.area_id && r.area_name && r.area_name === a.name)) ? 'selected' : ''}>${esc(a.name)} (${esc(a.code)})</option>`).join('')}
            </select>
            <div id="rtrQuickAreaBox" style="display:none;margin-top:8px;padding:9px 11px;border-radius:10px;background:var(--bg-elevated);border:1px dashed var(--accent);">
              <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                <input class="input" id="rtrQuickAreaName" style="flex:1;min-width:160px;" placeholder="Nama area baru (mis: Jasinga)">
                <button type="button" id="rtrQuickAreaSave" class="btn btn-primary btn-sm">Simpan Area</button>
              </div>
            </div>
            <div class="text-muted" style="font-size:11px;margin-top:4px;">Mengelompokkan router ke area operasional untuk penanganan pelanggan di area tersebut.</div>
          </div>
        </div>
      </div>

      <div style="border:1px solid var(--border-strong);border-radius:14px;padding:14px 16px;margin-bottom:12px;background:var(--bg-card);">
        <div style="font-size:12px;font-weight:800;letter-spacing:0.04em;margin-bottom:10px;display:flex;align-items:center;gap:6px;">
          <span class="mono">&gt;_</span> <span>PORT AKSES MIKROTIK</span>
        </div>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label">PORT API</label>
            <input class="input mono" type="number" min="1" max="65535" name="api_port" value="${r.api_port || 8728}">
            <div class="text-muted" style="font-size:10.5px;margin-top:3px;">Default: 8728. Digunakan untuk monitoring &amp; isolir.</div>
          </div>
          <div class="form-group">
            <label class="form-label">PORT WINBOX</label>
            <input class="input mono" type="number" min="1" max="65535" name="winbox_port" value="${r.winbox_port || 8291}">
            <div class="text-muted" style="font-size:10.5px;margin-top:3px;">Default: 8291. Port remote Winbox.</div>
          </div>
          <div class="form-group"><label class="form-label">Username API</label><input class="input mono" name="username" value="${esc(r.username || 'api_vizbill')}"></div>
          <div class="form-group">
            <label class="form-label">Password API ${r.has_password ? '<span style="color:var(--emerald);font-weight:600;font-size:11px;">(🔑 Tersimpan)</span>' : ''}</label>
            <input class="input mono" type="password" name="password" value="" autocomplete="new-password" placeholder="${r.has_password ? 'Kosongkan jika tidak ubah' : 'Password API RouterOS'}">
          </div>
          <div class="form-group"><label class="form-label">Mode Koneksi Engine</label>
            <select class="input" name="mode">
              <option value="simulator" ${(r.mode || 'simulator') === 'simulator' ? 'selected' : ''}>Simulator NOC (Demo Aman)</option>
              <option value="live" ${r.mode === 'live' ? 'selected' : ''}>Live RouterOS Socket API</option>
            </select>
          </div>
          <div class="form-group"><label class="form-label">POP / Cabang &amp; Profile Isolir</label>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;">
              <select class="input" name="pop_id">
                ${(state.cache.pops || []).map(p => `<option value="${p.id}" ${Number(r.pop_id || state.selectedPopId) === Number(p.id) ? 'selected' : ''}>${esc(p.code)}</option>`).join('')}
              </select>
              <input class="input mono" name="isolir_profile" value="${esc(r.isolir_profile || 'ISOLIR-EXPIRED')}" title="Profile Isolir">
            </div>
          </div>
        </div>
      </div>

      <div style="border:1.5px solid rgba(56,189,248,0.45);border-radius:14px;padding:14px 16px;margin-bottom:12px;background:rgba(56,189,248,0.04);">
        <div style="font-size:12px;font-weight:800;letter-spacing:0.04em;margin-bottom:8px;">MONITORING NOC</div>
        <div class="form-group" style="margin-bottom:4px;">
          <label class="form-label">Sumber monitoring</label>
          <select class="input" name="noc_monitor_source">
            <option value="mikrotik_api" ${initMonitor === 'mikrotik_api' ? 'selected' : ''}>API MikroTik (saat ini)</option>
            <option value="snmp" ${initMonitor === 'snmp' ? 'selected' : ''}>SNMP / MRTG NOC</option>
            <option value="radius_acct" ${initMonitor === 'radius_acct' ? 'selected' : ''}>RADIUS Accounting (radacct)</option>
            <option value="hybrid" ${initMonitor === 'hybrid' ? 'selected' : ''}>Hybrid (API + RADIUS)</option>
          </select>
        </div>
        <div class="text-muted" style="font-size:11px;line-height:1.45;">Hanya untuk Monitor Koneksi Mitra / MRTG NOC. API operasional dan RADIUS tetap digunakan oleh fitur lainnya. Pengaturan ini tidak menjalankan perintah ke MikroTik.</div>
      </div>

      <div style="border:1px solid var(--border-strong);border-radius:14px;padding:14px 16px;margin-bottom:12px;background:var(--bg-card);">
        <div style="font-size:12px;font-weight:800;letter-spacing:0.04em;margin-bottom:10px;display:flex;align-items:center;gap:6px;">
          <span>👥</span> <span>PENANGGUNG JAWAB / PIC</span>
        </div>
        <div class="form-grid" style="margin-bottom:10px;">
          <div class="form-group">
            <label class="form-label">Karyawan PIC (Opsional)</label>
            <select class="input" id="rtrPicEmpSel" name="pic_employee_id">
              <option value="">-- Pilih Karyawan / Isi Manual --</option>
              ${_routerEmpsCache.map(e => `<option value="${e.id}" data-name="${esc(e.full_name)}" data-role="${esc(e.position || 'Teknisi')}" ${Number(r.pic_employee_id) === Number(e.id) ? 'selected' : ''}>${esc(e.full_name)} (${esc(e.position || e.department || 'Staff')})</option>`).join('')}
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Nama / Email PIC &amp; Role</label>
            <div style="display:grid;grid-template-columns:1.4fr 1fr;gap:6px;">
              <input class="input" id="rtrPicNameInp" name="pic_name" value="${esc(initPicName)}" placeholder="Nama / email PIC">
              <input class="input" id="rtrPicRoleInp" name="pic_role" value="${esc(initPicRole)}" placeholder="Admin / NOC">
            </div>
          </div>
        </div>

        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;padding-top:10px;border-top:1px solid var(--border);">
          <div>
            <div style="font-weight:700;font-size:13px;">🛡 Auto Mirror Backup PPPoE &amp; Hotspot Lokal</div>
            <div class="text-muted" style="font-size:11.5px;line-height:1.45;">Menyimpan salinan PPPoE Secret &amp; Hotspot User di router dalam kondisi <b>disabled (standby)</b> agar otomatis siap dipakai saat FreeRADIUS gangguan tanpa mengganggu monitoring RADIUS saat normal.</div>
          </div>
          <label class="inv-switch" title="Aktif/Nonaktifkan Auto Mirror Backup">
            <input type="checkbox" name="auto_mirror_backup" value="1" ${initMirror ? 'checked' : ''}>
            <span class="inv-switch-slider"></span>
          </label>
        </div>

        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;padding-top:10px;margin-top:10px;border-top:1px dashed var(--border);">
          <div>
            <div style="font-weight:700;font-size:12.5px;">⚡ Auto-Failover Darurat Saat FreeRADIUS Terputus</div>
            <div class="text-muted" style="font-size:11px;">Mengizinkan peralihan otomatis ke secret lokal standby saat server RADIUS tidak terjangkau.</div>
          </div>
          <label class="inv-switch inv-switch-sm" title="Aktif/Nonaktifkan Auto-Failover">
            <input type="checkbox" name="auto_failover" value="1" ${initAutoFo ? 'checked' : ''}>
            <span class="inv-switch-slider"></span>
          </label>
        </div>
      </div>

      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:10px;">
        <div>
          ${isEdit ? `<button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteRouter(${r.id}, '${escJs(r.name || '')}')">🗑 Hapus Router</button>` : ''}
        </div>
        <div style="display:flex;gap:10px;">
          <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
          <button type="submit" class="btn btn-primary">Simpan Data Router</button>
        </div>
      </div>
    </form>
  `, 720);

  const connSel = document.getElementById('rtrConnTypeSel');
  const protocolSel = document.getElementById('rtrVpnTypeSel');
  const rosSel = document.getElementById('rtrRosVersionSel');
  const rosWarn = document.getElementById('rtrRosVpnWarn');
  const syncRosVpnWarn = () => {
    if (!rosWarn || !rosSel) return;
    const isV6 = String(rosSel.value || '').startsWith('v6_');
    const isVpn = connSel && connSel.value === 'vpn';
    const isWg = protocolSel && protocolSel.value === 'wireguard';
    if (isVpn && isWg && isV6) {
      rosWarn.style.display = 'block';
      rosWarn.innerHTML = '<b>⚠ Ketidakcocokan Protokol:</b> WireGuard hanya tersedia di RouterOS v7+. Untuk router v6, ubah <i>Protokol Tunnel VPN</i> ke <b>SSTP</b>, <b>OpenVPN</b>, atau <b>L2TP / IPSec</b>.';
    } else {
      rosWarn.style.display = 'none';
      rosWarn.innerHTML = '';
    }
  };
  const vpnInput = document.getElementById('rtrVpnIpInp');
  const vpnAuto = document.getElementById('rtrVpnAuto');
  const vpnStatus = document.getElementById('rtrVpnIpStatus');
  const vpnAccount = document.getElementById('rtrVpnAccountInp');
  let previewRequest;
  let manualIp = initVpnAuto ? '' : initVpnIp;
  let wasAutomatic = false;
  const syncRtrConn = async () => {
    previewRequest?.abort();
    const isVpn = connSel.value === 'vpn';
    const protocol = protocolSel.value;
    const supported = ['wireguard', 'sstp', 'openvpn'].includes(protocol);
    vpnAuto.disabled = !isVpn || !supported;
    const automatic = !vpnAuto.disabled && vpnAuto.checked;
    const needsAccount = automatic && protocol !== 'wireguard';
    document.getElementById('rtrPubIpWrap').style.display = isVpn ? 'none' : 'block';
    document.getElementById('rtrVpnIpWrap').style.display = isVpn ? 'block' : 'none';
    document.getElementById('rtrVpnTypeWrap').style.display = isVpn ? 'block' : 'none';
    document.getElementById('rtrVpnAutoLabel').style.display = supported ? 'flex' : 'none';
    document.getElementById('rtrVpnAccountWrap').style.display = needsAccount ? 'flex' : 'none';
    vpnAccount.required = false;
    vpnAccount.disabled = !needsAccount;
    vpnInput.readOnly = automatic;
    vpnInput.required = isVpn && !automatic;
    if (!automatic) {
      if (wasAutomatic) vpnInput.value = manualIp;
      wasAutomatic = false;
      vpnStatus.textContent = '';
      return;
    }

    wasAutomatic = true;
    vpnInput.value = '';
    vpnStatus.textContent = 'Memeriksa pool IP server VPN…';
    const request = new AbortController();
    previewRequest = request;
    try {
      const response = await api('router_vpn_ip_preview', {
        params: { vpn_type: protocol, ...(r.id ? { id: r.id } : {}) },
        signal: request.signal,
      });
      if (request.signal.aborted) return;
      vpnInput.value = response.data.ip;
      vpnStatus.textContent = 'IP dicadangkan saat data router disimpan.';
    } catch (err) {
      if (!request.signal.aborted) vpnStatus.textContent = err.message;
    }
  };
  vpnInput.addEventListener('input', () => { manualIp = vpnInput.value; });
  [connSel, protocolSel, vpnAuto].forEach(control => control.addEventListener('change', () => { syncRtrConn(); syncRosVpnWarn(); }));
  rosSel?.addEventListener('change', syncRosVpnWarn);
  syncRtrConn();
  syncRosVpnWarn();

  document.getElementById('rtrToggleNewAreaBtn')?.addEventListener('click', () => {
    const box = document.getElementById('rtrQuickAreaBox');
    if (box) box.style.display = box.style.display === 'none' ? 'block' : 'none';
  });

  document.getElementById('rtrQuickAreaSave')?.addEventListener('click', async () => {
    const nmInp = document.getElementById('rtrQuickAreaName');
    const areaNm = (nmInp ? nmInp.value : '').trim();
    if (!areaNm) { toast('Masukkan nama area terlebih dahulu.', 'error'); return; }
    try {
      const aRes = await api('master_area_save', { method: 'POST', body: { name: areaNm, pop_id: state.selectedPopId || 1 } });
      const newAreaId = aRes.data?.id;
      const ov = (await api('routers_overview')).data || {};
      _routerAreasCache = ov.areas || [];
      const aSel = document.getElementById('rtrAreaSel');
      if (aSel) {
        aSel.innerHTML = '<option value="">-- Pilih Area / Kelompok Wilayah --</option>' +
          _routerAreasCache.map(a => `<option value="${a.id}" data-name="${esc(a.name)}" ${Number(a.id) === Number(newAreaId) ? 'selected' : ''}>${esc(a.name)} (${esc(a.code)})</option>`).join('');
      }
      if (nmInp) nmInp.value = '';
      document.getElementById('rtrQuickAreaBox').style.display = 'none';
      toast(aRes.message || 'Area baru berhasil dibuat.', 'success');
    } catch (err) { toast(err.message, 'error'); }
  });

  document.getElementById('rtrPicEmpSel')?.addEventListener('change', (e) => {
    const opt = e.target.selectedOptions[0];
    if (!opt || !opt.value) return;
    const nm = document.getElementById('rtrPicNameInp');
    const rl = document.getElementById('rtrPicRoleInp');
    if (nm) nm.value = opt.getAttribute('data-name') || '';
    if (rl) rl.value = opt.getAttribute('data-role') || 'Admin';
  });

  document.getElementById('routerForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const fd = new FormData(e.target);
      const body = Object.fromEntries(fd.entries());
      body.auto_mirror_backup = fd.get('auto_mirror_backup') ? 1 : 0;
      body.auto_failover = fd.get('auto_failover') ? 1 : 0;
      const aSel = document.getElementById('rtrAreaSel');
      if (aSel && aSel.selectedOptions[0]) {
        body.area_name = aSel.selectedOptions[0].getAttribute('data-name') || '';
      }
      body.host = body.connection_type === 'vpn' ? (body.vpn_ip || '').trim() : (body.public_ip || '').trim();
      if (!body.host && !body.vpn_ip_auto) {
        toast(`Masukkan ${body.connection_type === 'vpn' ? 'IP Tunnel VPN' : 'IP Sumber NAS / Public'} router terlebih dahulu.`, 'error');
        return;
      }
      const res = await api('router_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      refreshAfterRouterAction();
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function deleteRouter(id, name) {
  if (!confirm(`Hapus router "${name}" beserta entri NAS FreeRADIUS-nya?\n\nPastikan tidak ada pelanggan aktif yang masih terhubung ke router ini.`)) return;
  try {
    const res = await api('router_delete', { method: 'POST', body: { id } });
    closeModal();
    toast(res.message, 'warning');
    refreshAfterRouterAction();
  } catch (err) { toast(err.message, 'error'); }
}

async function testRouter(id) {
  try {
    const res = await api('router_test', { method: 'POST', body: { id } });
    toast(res.message, res.data.connected ? 'success' : 'error');
    refreshAfterRouterAction();
  } catch (err) { toast(err.message, 'error'); }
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
            <button type="button" class="btn btn-sm" style="border-radius:0;border:none;${_odpViewMode === 'map' ? 'background:var(--accent);color:#fff;' : 'background:transparent;color:var(--text-secondary);'}" onclick="Views.setOdpViewMode('map')">🗺️ Peta Topologi</button>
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


// =========================================================================
// 13. FULL FREERADIUS 3.x & NAS SERVER CONSOLE
// =========================================================================
let _radiusTab = 'nas';
let _radiusScriptMode = 'vpn';
let _radiusScriptVersion = 'auto';

async function radius(el, tab = null) {
  if (tab) _radiusTab = tab;
  const [res, rtrRes] = await Promise.all([
    api('radius_overview'),
    api('routers_overview').catch(() => ({ data: {} })),
  ]);
  const d = res.data;
  const rtrData = rtrRes?.data || {};
  const routersList = rtrData.routers || state.cache.routers || [];
  const rtrStats = rtrData.stats || {};
  _routersPayloadCache = rtrData;
  if (routersList.length || rtrData.routers) {
    state.cache.routers = routersList;
  }
  const st = d.stats;
  window._radiusConfigCache = {
    connection_mode: st.connection_mode || 'both',
    public_ip: st.public_ip || st.server_ip || '',
    vpn_ip: st.vpn_ip || '10.88.0.1',
    vpn_type: st.vpn_type || 'wireguard',
    vpn_subnet: st.vpn_subnet || '10.88.0.0/24',
    vpn_port: st.vpn_port || 51820,
    wireguard_public_key: st.wireguard_public_key || '',
    auth_port: st.auth_port || 1812,
    acct_port: st.acct_port || 1813,
    coa_port: st.coa_port || 3799,
    default_secret: st.default_secret || 'NexaRadiusSecret2026!',
  };
  if (st.connection_mode === 'public_ip' && _radiusScriptMode !== 'public_ip' && tab === null) {
    _radiusScriptMode = 'public_ip';
  }

  const fmtBytes = (b) => {
    const n = Number(b || 0);
    if (n >= 1073741824) return (n / 1073741824).toFixed(2) + ' GB';
    if (n >= 1048576) return (n / 1048576).toFixed(1) + ' MB';
    return Math.round(n / 1024) + ' KB';
  };
  const fmtDur = (sec) => {
    const s = Number(sec || 0);
    const h = Math.floor(s / 3600);
    const m = Math.floor((s % 3600) / 60);
    return `${h}j ${m}m`;
  };

  const tabBtn = (id, label) =>
    `<button class="btn ${_radiusTab === id ? 'btn-primary' : 'btn-ghost'} btn-sm" onclick="Views.switchRadiusTab('${id}')">${label}</button>`;

  let tabBody = '';

  if (_radiusTab === 'routers') {
    window._nasCache = d.nas || [];
    tabBody = '<div id="radiusRouterHost"></div>';
  } else if (_radiusTab === 'nas') {
    window._nasCache = d.nas || [];
    tabBody = `
      <div class="toolbar">
        <div class="text-secondary">Router NAS terdaftar di tabel <code class="mono">nas</code> FreeRADIUS — mendukung koneksi <b>IP Public Langsung</b> maupun <b>VPN Tunnel</b> (Auth :${st.auth_port} / Acct :${st.acct_port} / CoA :${st.coa_port})</div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.switchRadiusTab('routers')">🖧 Data Router MikroTik (${routersList.length})</button>
          <button class="btn btn-primary btn-sm" onclick="Views.openNasModal()">+ Tambah NAS Client</button>
        </div>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>NAS IP / Shortname</th><th>Jalur Koneksi</th><th>POP / Cabang</th><th>Tipe &amp; Port</th><th>Shared Secret</th><th>Mode CoA</th><th>Status</th><th class="text-right">Aksi</th></tr></thead>
          <tbody>
            ${d.nas.length ? d.nas.map(n => {
              const isVpn = (n.connection_type || 'public_ip') === 'vpn';
              const vpnLbl = (n.vpn_type || 'wireguard').toUpperCase();
              const secIp = isVpn ? (n.public_ip || '') : (n.vpn_ip || '');
              return `
              <tr>
                <td>
                  <div class="mono" style="font-weight:700;color:var(--accent);">${esc(n.nasname)}${n.router_id ? ` <span class="badge badge-info" style="font-size:9px;padding:0 5px;">🖧 Router #${n.router_id}</span>` : ''}</div>
                  <div class="text-muted" style="font-size:11.5px;">${esc(n.shortname)} • ${esc(n.description || '')}</div>
                  ${secIp ? `<div class="mono text-muted" style="font-size:10.5px;">${isVpn ? 'Public' : 'VPN'}: ${esc(secIp)}</div>` : ''}
                </td>
                <td>
                  ${isVpn
                    ? `<span class="badge badge-info">🔒 VPN (${esc(vpnLbl)})</span>`
                    : `<span class="badge badge-success">🌐 IP Public</span>`}
                </td>
                <td>${n.pop_code ? `<span class="badge badge-info mono">${esc(n.pop_code)}</span><div class="text-muted" style="font-size:11px;margin-top:2px;">${esc(n.pop_name || '')}</div>` : '<span class="text-muted">-</span>'}</td>
                <td class="mono" style="font-size:12px;">${esc(n.type)}${n.type === 'mikrotik' && n.ros_version ? ` <span class="badge badge-info" style="font-size:9px;padding:0 5px;">${esc(formatRosBadge(n.ros_version))}</span>` : ''} • Auth ${n.ports} / CoA ${n.coa_port}</td>
                <td class="mono" style="font-size:12px;"><code>${esc(n.secret)}</code></td>
                <td><span class="badge badge-purple">${esc((n.mode || 'simulator').toUpperCase())}</span></td>
                <td>${statusBadge(n.status || 'online')}</td>
                <td class="text-right" style="white-space:nowrap;">
                  ${n.router_id ? `<button class="btn btn-ghost btn-sm" style="color:var(--accent);" onclick="Views.openRouterScriptModal(${n.router_id})" title="Script Integrasi RouterOS">&lt;/&gt; Script</button>` : ''}
                  <button class="btn btn-emerald btn-sm" onclick="Views.testNasConnection(${n.id})" title="Uji konektivitas UDP CoA / API ke NAS">⚡ Test</button>
                  <button class="btn btn-ghost btn-sm" onclick="Views.openNasModalById(${n.id})">Edit</button>
                  <button class="btn btn-danger btn-sm" onclick="Views.deleteNas(${n.id})">Hapus</button>
                </td>
              </tr>
              `;
            }).join('') : `<tr><td colspan="8" class="text-center text-muted" style="padding:28px;">Belum ada router NAS pada POP terpilih. Klik <b>+ Tambah NAS Client</b> atau tambah dari tab <b>Data Router MikroTik</b>.</td></tr>`}
          </tbody>
        </table>
      </div>
    `;
  } else if (_radiusTab === 'radacct') {
    tabBody = `
      <div class="toolbar">
        <div class="text-secondary">Tabel Accounting <code class="mono">radacct</code> — pemakaian kuota real-time &amp; kontrol langsung RFC 5176 CoA/PoD (UDP 3799)</div>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Username / Pelanggan</th><th>Group, POP &amp; NAS</th><th>Framed IP / MAC</th><th>Durasi &amp; Kuota</th><th>Status Sesi</th><th class="text-right">CoA / PoD 3799</th></tr></thead>
          <tbody>
            ${d.radacct.length ? d.radacct.map(a => `
              <tr>
                <td>
                  <div class="mono" style="font-weight:700;color:var(--accent);">${esc(a.username)}</div>
                  <div class="text-muted" style="font-size:11.5px;">${esc(a.full_name || 'Hotspot/RADIUS User')} • ID ${esc(a.acctsessionid)}</div>
                </td>
                <td>
                  <span class="badge ${a.groupname === 'ISOLIR-EXPIRED' ? 'badge-danger' : 'badge-info'} mono">${esc(a.groupname || '-')}</span>
                  ${a.pop_code ? `<span class="badge mono" style="margin-left:4px;font-size:10px;">${esc(a.pop_code)}</span>` : ''}
                  <div class="mono text-muted" style="font-size:11px;margin-top:3px;">NAS ${esc(a.nasipaddress)}</div>
                </td>
                <td class="mono" style="font-size:11.5px;">
                  <div>${esc(a.framedipaddress || '-')}</div>
                  <div class="text-muted">${esc(a.callingstationid || '-')}</div>
                </td>
                <td class="mono" style="font-size:11.5px;">
                  <div>⏱ ${fmtDur(a.acctsessiontime)}</div>
                  <div><span style="color:var(--accent);">↓ ${fmtBytes(a.acctoutputoctets)}</span> / <span style="color:var(--purple);">↑ ${fmtBytes(a.acctinputoctets)}</span></div>
                </td>
                <td>
                  ${!a.acctstoptime
                    ? '<span class="badge badge-success">● Online</span>'
                    : `<span class="badge badge-muted">Offline</span><div class="text-muted" style="font-size:10.5px;">${esc(a.acctterminatecause || '')}</div>`
                  }
                </td>
                <td class="text-right" style="white-space:nowrap;">
                  <button class="btn btn-gold btn-sm" onclick="Views.openCoaRateModal('${escJs(a.username)}')">⚡ CoA Rate</button>
                  <button class="btn btn-danger btn-sm" onclick="Views.sendPoD('${escJs(a.username)}')">⚡ PoD Kick</button>
                </td>
              </tr>
            `).join('') : `<tr><td colspan="6" class="text-center text-muted" style="padding:28px;">Belum ada sesi accounting pada POP terpilih.</td></tr>`}
          </tbody>
        </table>
      </div>
    `;
  } else if (_radiusTab === 'postauth') {
    tabBody = `
      <div class="toolbar">
        <div class="text-secondary">Log Autentikasi <code class="mono">radpostauth</code> — riwayat Access-Accept, Access-Reject, CoA-ACK &amp; Disconnect-ACK</div>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Waktu</th><th>Username</th><th>POP &amp; NAS IP</th><th>Reply</th><th>Keterangan / Alasan</th></tr></thead>
          <tbody>
            ${d.radpostauth.length ? d.radpostauth.map(l => `
              <tr>
                <td class="mono text-muted" style="font-size:11.5px;white-space:nowrap;">${esc(l.authdate)}</td>
                <td class="mono" style="font-weight:700;">${esc(l.username)}</td>
                <td class="mono text-muted" style="font-size:12px;">${l.pop_code ? `<span class="badge mono" style="font-size:10px;margin-right:4px;">${esc(l.pop_code)}</span>` : ''}${esc(l.nasipaddress)}</td>
                <td>${statusBadge(l.reply)}</td>
                <td style="font-size:12.5px;">${esc(l.reject_reason || '-')}</td>
              </tr>
            `).join('') : `<tr><td colspan="5" class="text-center text-muted" style="padding:28px;">Belum ada log autentikasi pada POP terpilih.</td></tr>`}
          </tbody>
        </table>
      </div>
    `;
  } else if (_radiusTab === 'attrs') {
    tabBody = `
      <div class="grid-2">
        <div>
          <div class="toolbar">
            <b>Group Attributes (<code class="mono">radgroupreply</code>)</b>
            <button class="btn btn-primary btn-sm" onclick="Views.openRadiusAttrModal()">+ Atribut Group</button>
          </div>
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>Group</th><th>Attribute</th><th>Value</th><th></th></tr></thead>
              <tbody>
                ${d.radgroupreply.map(g => `
                  <tr>
                    <td><span class="badge ${g.groupname === 'ISOLIR-EXPIRED' ? 'badge-danger' : 'badge-info'} mono">${esc(g.groupname)}</span></td>
                    <td class="mono" style="font-size:12px;">${esc(g.attribute)} <span class="text-muted">${esc(g.op)}</span></td>
                    <td class="mono" style="font-size:12px;font-weight:700;">${esc(g.value)}</td>
                    <td><button class="btn btn-danger btn-sm" onclick="Views.deleteRadiusAttr(${g.id})">✕</button></td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>
        <div>
          <div class="toolbar"><b>User Auth Credentials (<code class="mono">radcheck</code>)</b></div>
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>Username &amp; POP</th><th>Group</th><th>Attribute</th><th>Value</th></tr></thead>
              <tbody>
                ${d.radcheck.slice(0, 60).map(r => `
                  <tr>
                    <td>
                      <div class="mono" style="font-weight:700;">${esc(r.username)}</div>
                      ${r.pop_code ? `<div class="mono text-muted" style="font-size:10px;">${esc(r.pop_code)}</div>` : ''}
                    </td>
                    <td><span class="badge ${r.groupname === 'ISOLIR-EXPIRED' ? 'badge-danger' : 'badge-muted'} mono">${esc(r.groupname || '-')}</span></td>
                    <td class="mono" style="font-size:11.5px;">${esc(r.attribute)}</td>
                    <td class="mono text-muted" style="font-size:11.5px;">${r.attribute === 'Cleartext-Password' ? '••••••••' : esc(r.value)}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    `;
  } else {
    const vpnTypeLbl = String(st.vpn_type || 'wireguard').toUpperCase();
    const srvConnMode = st.connection_mode || 'both';
    if (srvConnMode === 'vpn') _radiusScriptMode = 'vpn';
    else if (srvConnMode === 'public_ip') _radiusScriptMode = 'public_ip';
    const vpnAllowed = srvConnMode !== 'public_ip';
    const pubAllowed = srvConnMode !== 'vpn';
    tabBody = `
      <div class="toolbar" style="margin-bottom:12px;">
        <div class="toolbar-group">
          <button type="button" class="btn ${_radiusScriptMode === 'vpn' ? 'btn-primary' : 'btn-ghost'} btn-sm" ${vpnAllowed ? `onclick="Views.switchRadiusScriptMode('vpn')"` : `disabled style="opacity:0.45;cursor:not-allowed;" title="Dinonaktifkan: Server disetel ke mode IP Public Only"`}>🔒 Mode VPN Tunnel (${esc(vpnTypeLbl)}: ${esc(st.vpn_ip || '10.88.0.1')})${!vpnAllowed ? ' [Nonaktif]' : ''}</button>
          <button type="button" class="btn ${_radiusScriptMode === 'public_ip' ? 'btn-primary' : 'btn-ghost'} btn-sm" ${pubAllowed ? `onclick="Views.switchRadiusScriptMode('public_ip')"` : `disabled style="opacity:0.45;cursor:not-allowed;" title="Dinonaktifkan: Server disetel ke mode VPN Only"`}>🌐 Mode IP Public (${esc(st.public_ip || st.server_ip)})${!pubAllowed ? ' [Nonaktif]' : ''}</button>
        </div>
        <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openRadiusConfigModal()">⚙ Ubah Endpoint Server</button>
      </div>
      <div class="grid-2">
        <div>
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;gap:8px;flex-wrap:wrap;">
            <b>1. Script MikroTik RouterOS (${_radiusScriptMode === 'vpn' ? `VPN ${esc(vpnTypeLbl)}` : 'IP Public Langsung'})</b>
            <div style="display:flex;gap:6px;">
              <button type="button" id="mtRadScriptDownload" class="btn btn-ghost btn-sm" onclick="Views.downloadRouterScript('mtRadScript', 'exradius-${_radiusScriptMode}')">⬇ .rsc</button>
              <button type="button" id="mtRadScriptCopy" class="btn btn-primary btn-sm">Salin Script</button>
            </div>
          </div>
          ${routerScriptPicker('mtRadScript', d.mikrotik_scripts?.[_radiusScriptMode], _radiusScriptVersion)}
        </div>
        <div>
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
            <b>2. Konfigurasi FreeRADIUS 3.x &amp; Firewall VPS</b>
            <button class="btn btn-ghost btn-sm" onclick="Views.copyCode('frSqlConf')">📋 Salin Config</button>
          </div>
          <textarea id="frSqlConf" class="input mono" style="min-height:330px;font-size:11.5px;line-height:1.55;" readonly>${esc(d.freeradius_sql_conf)}</textarea>
        </div>
      </div>
    `;
  }

  const isLockedPop = st.pop_lock_mode === 'lock_pop';
  const popBreakdown = d.pop_breakdown || [];
  const activePopLabel = st.active_pop ? `📍 Scope: ${st.active_pop.code} (${st.active_pop.name})` : `🌐 Multi-POP (${popBreakdown.length} Cabang)`;
  const connModeBadge = st.connection_mode === 'vpn'
    ? '<span class="badge badge-info">🔒 VPN Tunnel</span>'
    : (st.connection_mode === 'public_ip'
      ? '<span class="badge badge-success">🌐 IP Public</span>'
      : '<span class="badge badge-info">🔄 Hybrid: VPN + IP Public</span>');

  el.innerHTML = `
    <div class="ai-banner">
      <div>
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;flex-wrap:wrap;">
          <span class="badge badge-success">● FREERADIUS 3.x MULTI-POP READY</span>
          ${connModeBadge}
          <span class="badge badge-info mono">${esc(activePopLabel)}</span>
          <span class="badge ${isLockedPop ? 'badge-warning' : 'badge-purple'}">${isLockedPop ? '🔒 Kunci Login per POP (NAS-IP-Address)' : '🌐 Roaming Lintas POP Aktif'}</span>
        </div>
        <div style="font-size:13px;font-weight:700;display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
          <span>🌐 IP Public: <code class="mono">${esc(st.public_ip || st.server_ip || '-')}</code></span>
          <span>🔒 VPN (${esc((st.vpn_type || 'wireguard').toUpperCase())}): <code class="mono">${esc(st.vpn_ip || '-')}</code></span>
          <span class="text-muted" style="font-weight:500;">(Auth :${st.auth_port} / Acct :${st.acct_port} / CoA :${st.coa_port})</span>
        </div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <button class="btn btn-primary btn-sm" onclick="Views.openRadiusConfigModal()">⚙ Koneksi VPN / IP Public</button>
        <button class="btn ${isLockedPop ? 'btn-gold' : 'btn-ghost'} btn-sm" onclick="Views.toggleRadiusPopLock('${isLockedPop ? 'roaming' : 'lock_pop'}')" title="Atur apakah pelanggan bebas login di semua NAS POP (Roaming) atau dikunci ke NAS POP miliknya (NAS-IP-Address)">
          ${isLockedPop ? '🔓 Mode Roaming' : '🔒 Kunci Per POP'}
        </button>
        <button class="btn btn-ghost btn-sm" onclick="Views.syncRadiusAll()">⟳ Sync ${st.active_pop ? esc(st.active_pop.code) : 'Semua POP'}</button>
        <a class="btn btn-gold btn-sm" href="api.php?action=radius_export_sql">⬇ Export SQL</a>
      </div>
    </div>

    ${popBreakdown.length > 1 ? `
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;margin-bottom:14px;">
        <div onclick="App.setGlobalPop('')" style="cursor:pointer;padding:10px 12px;border-radius:12px;border:1.5px solid ${!st.active_pop ? 'var(--accent)' : 'var(--border)'};background:${!st.active_pop ? 'var(--accent-soft)' : 'var(--bg-card)'};transition:all .15s;">
          <div style="display:flex;justify-content:space-between;align-items:center;">
            <span style="font-weight:800;font-size:12px;color:${!st.active_pop ? 'var(--accent)' : 'var(--text-primary)'};">🌐 Semua POP</span>
            <span class="badge badge-info" style="font-size:10px;">${popBreakdown.length} Cabang</span>
          </div>
          <div class="text-muted" style="font-size:11px;margin-top:4px;">Gabungan seluruh NAS &amp; sesi aktif</div>
        </div>
        ${popBreakdown.map(p => {
          const isSel = st.active_pop && Number(st.active_pop.id) === Number(p.id);
          return `
            <div onclick="App.setGlobalPop('${p.id}')" style="cursor:pointer;padding:10px 12px;border-radius:12px;border:1.5px solid ${isSel ? 'var(--accent)' : 'var(--border)'};background:${isSel ? 'var(--accent-soft)' : 'var(--bg-card)'};transition:all .15s;">
              <div style="display:flex;justify-content:space-between;align-items:center;">
                <span class="mono" style="font-weight:800;font-size:12px;color:${isSel ? 'var(--accent)' : 'var(--text-primary)'};">${esc(p.code)}</span>
                <span class="badge badge-success" style="font-size:10px;">${p.online_sessions} Online</span>
              </div>
              <div style="font-size:11.5px;font-weight:600;margin-top:2px;">${esc(p.name)}</div>
              <div class="text-muted mono" style="font-size:10.5px;margin-top:2px;">${p.nas_count} NAS • ${p.customers_count} Plg • ${p.traffic_gb} GB</div>
            </div>
          `;
        }).join('')}
      </div>
    ` : ''}

    <div class="grid-kpi">
      <div class="kpi-card">
        <div class="kpi-label">Router NAS &amp; MikroTik ${st.active_pop ? esc(st.active_pop.code) : ''}</div>
        <div class="kpi-value" style="margin-top:6px;">${st.nas_count} <span style="font-size:14px;color:var(--text-muted);">NAS</span> • ${routersList.length} <span style="font-size:14px;color:var(--text-muted);">RTR</span></div>
        <div class="kpi-meta">Online: <b>${Number(rtrStats.online_routers ?? routersList.filter(r => r.status === 'online').length)}/${routersList.length}</b> • User: <b>${st.total_rad_users} akun</b></div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Sesi Online (radacct)</div>
        <div class="kpi-value" style="color:var(--emerald);margin-top:6px;">${st.online_sessions}</div>
        <div class="kpi-meta">Interim Accounting aktif per 5 menit</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Total Trafik Terukur</div>
        <div class="kpi-value" style="color:var(--accent);margin-top:6px;">${st.total_dl_gb} GB</div>
        <div class="kpi-meta">Upload Total: <b style="color:var(--purple);">${st.total_ul_gb} GB</b></div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Auth Accept / Reject</div>
        <div class="kpi-value" style="margin-top:6px;"><span style="color:var(--emerald);">${st.accepts}</span> / <span style="color:var(--rose);">${st.rejects}</span></div>
        <div class="kpi-meta">Log real-time tabel <code class="mono">radpostauth</code></div>
      </div>
    </div>

    <div class="card">
      <div class="toolbar" style="border-bottom:1px solid var(--border);padding-bottom:14px;">
        <div class="toolbar-group">
          ${tabBtn('nas', `NAS Clients (${d.nas.length})`)}
          ${tabBtn('routers', `🖧 Data Router MikroTik (${routersList.length})`)}
          ${tabBtn('radacct', `Accounting & CoA (${st.online_sessions} Online)`)}
          ${tabBtn('postauth', `Auth Logs (${d.radpostauth.length})`)}
          ${tabBtn('attrs', 'Group & User Attributes')}
          ${tabBtn('scripts', '⚙ Script MikroTik & FreeRADIUS')}
        </div>
      </div>
      ${tabBody}
    </div>
  `;
  if (_radiusTab === 'routers') {
    const rHost = document.getElementById('radiusRouterHost');
    if (rHost) {
      renderRouterDirectory(rHost, rtrData, true);
    }
  }
  if (_radiusTab === 'scripts') {
    bindRouterScriptPicker('mtRadScript', d.mikrotik_scripts?.[_radiusScriptMode], version => { _radiusScriptVersion = version; }, '', { serverConnMode: st.connection_mode || 'both' });
  }
}

function switchRadiusTab(tab) {
  _radiusTab = tab;
  navigate('radius');
}

function switchRadiusScriptMode(mode) {
  const srvMode = window._radiusConfigCache?.connection_mode || 'both';
  if (srvMode === 'vpn' && mode === 'public_ip') return;
  if (srvMode === 'public_ip' && mode === 'vpn') return;
  _radiusScriptMode = mode === 'public_ip' ? 'public_ip' : 'vpn';
  navigate('radius');
}

async function openRadiusConfigModal() {
  const c = window._radiusConfigCache || (await api('radius_overview')).data?.stats || {};
  const initMode = c.connection_mode || 'both';
  const initVpnType = c.vpn_type || 'wireguard';

  openModal('⚙ Koneksi Server RADIUS (VPN & IP Public)', `
    <form id="radiusConfigForm">
      <input type="hidden" id="radCfgModeHid" name="connection_mode" value="${esc(initMode)}">
      <div class="form-grid">
        <div class="form-group full" style="margin-bottom:2px;">
          <label class="form-label">Mode Transportasi Server RADIUS</label>
          <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;" id="radCfgModeCards">
            <button type="button" class="inv-radio-card ${initMode === 'both' ? 'active' : ''}" data-val="both" style="padding:9px 10px;">
              <div>
                <b style="font-size:12px;">🔄 Hybrid (Keduanya)</b>
                <div class="text-muted" style="font-size:10px;line-height:1.3;">Dukung Router VPN &amp; IP Public sekaligus.</div>
              </div>
              <span class="inv-radio-dot">✓</span>
            </button>
            <button type="button" class="inv-radio-card ${initMode === 'vpn' ? 'active' : ''}" data-val="vpn" style="padding:9px 10px;">
              <div>
                <b style="font-size:12px;">🔒 VPN Tunnel</b>
                <div class="text-muted" style="font-size:10px;line-height:1.3;">Semua router terhubung lewat jalur VPN.</div>
              </div>
              <span class="inv-radio-dot">✓</span>
            </button>
            <button type="button" class="inv-radio-card ${initMode === 'public_ip' ? 'active' : ''}" data-val="public_ip" style="padding:9px 10px;">
              <div>
                <b style="font-size:12px;">🌐 IP Public</b>
                <div class="text-muted" style="font-size:10px;line-height:1.3;">Komunikasi langsung via IP Public VPS.</div>
              </div>
              <span class="inv-radio-dot">✓</span>
            </button>
          </div>
        </div>

        <div class="form-group" id="radCfgPubWrap">
          <label class="form-label">IP Public / Domain VPS RADIUS</label>
          <input class="input mono" name="public_ip" value="${esc(c.public_ip || c.server_ip || '')}" placeholder="103.145.22.10 atau radius.isp.id">
          <div class="text-muted" style="font-size:10.5px;margin-top:3px;">Dipakai untuk endpoint VPN maupun NAS ber-IP Public.</div>
        </div>
        <div class="form-group" id="radCfgVpnIpWrap">
          <label class="form-label">IP Tunnel VPN Server RADIUS</label>
          <input class="input mono" name="vpn_ip" value="${esc(c.vpn_ip || '10.88.0.1')}" placeholder="10.88.0.1">
          <div class="text-muted" style="font-size:10.5px;margin-top:3px;">IP interface WireGuard/L2TP pada VPS Anda.</div>
        </div>

        <div class="form-group">
          <label class="form-label">Tipe Tunnel VPN</label>
          <select class="input" name="vpn_type">
            <option value="wireguard" ${initVpnType === 'wireguard' ? 'selected' : ''}>WireGuard (RouterOS v7)</option>
            <option value="l2tp" ${initVpnType === 'l2tp' ? 'selected' : ''}>L2TP / IPSec</option>
            <option value="sstp" ${initVpnType === 'sstp' ? 'selected' : ''}>SSTP</option>
            <option value="openvpn" ${initVpnType === 'openvpn' ? 'selected' : ''}>OpenVPN</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Subnet VPN &amp; Port Listen VPN</label>
          <div style="display:grid;grid-template-columns:1.4fr 1fr;gap:8px;">
            <input class="input mono" name="vpn_subnet" value="${esc(c.vpn_subnet || '10.88.0.0/24')}" placeholder="10.88.0.0/24">
            <input class="input mono" type="number" min="1" max="65535" name="vpn_port" value="${c.vpn_port || 51820}" placeholder="51820">
          </div>
        </div>
        <div class="form-group full">
          <label class="form-label">Public Key WireGuard VPS</label>
          <input class="input mono" name="wireguard_public_key" value="${esc(c.wireguard_public_key || '')}" maxlength="44">
        </div>

        <div class="form-group">
          <label class="form-label">Port Auth / Acct / CoA (UDP)</label>
          <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:6px;">
            <input class="input mono" type="number" min="1" max="65535" name="auth_port" value="${c.auth_port || 1812}" title="Auth Port">
            <input class="input mono" type="number" min="1" max="65535" name="acct_port" value="${c.acct_port || 1813}" title="Accounting Port">
            <input class="input mono" type="number" min="1" max="65535" name="coa_port" value="${c.coa_port || 3799}" title="CoA / PoD Port">
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">Default Shared Secret *</label>
          <input class="input mono" name="default_secret" required value="${esc(c.default_secret || 'NexaRadiusSecret2026!')}">
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">💾 Simpan Konfigurasi RADIUS</button>
      </div>
    </form>
  `, 700);

  document.querySelectorAll('#radCfgModeCards .inv-radio-card').forEach(btn => {
    btn.addEventListener('click', () => {
      const val = btn.getAttribute('data-val') || 'both';
      document.getElementById('radCfgModeHid').value = val;
      document.querySelectorAll('#radCfgModeCards .inv-radio-card').forEach(cEl => cEl.classList.toggle('active', cEl.getAttribute('data-val') === val));
    });
  });

  document.getElementById('radiusConfigForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('radius_config_save', { method: 'POST', body: Object.fromEntries(new FormData(e.target).entries()) });
      const savedMode = res?.data?.connection_mode;
      if (savedMode === 'vpn' || savedMode === 'public_ip') _radiusScriptMode = savedMode;
      closeModal();
      toast(res.message, 'success');
      navigate('radius');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function testNasConnection(id) {
  try {
    const res = await api('radius_nas_test', { method: 'POST', body: { id } });
    toast(res.message, res.data?.ok ? 'success' : 'error');
    navigate('radius');
  } catch (err) { toast(err.message, 'error'); }
}

async function toggleRadiusPopLock(nextMode) {
  const desc = nextMode === 'lock_pop'
    ? 'Aktifkan KUNCI LOGIN PER POP (NAS-IP-Address)?\n\nPelanggan PPPoE/Hotspot hanya bisa login di router NAS POP miliknya sendiri dan tidak bisa roaming ke POP lain.'
    : 'Ubah ke MODE ROAMING MULTI-POP?\n\nPelanggan dan voucher bisa login secara fleksibel di router NAS POP mana saja.';
  if (!confirm(desc)) return;
  try {
    const res = await api('radius_pop_lock', { method: 'POST', body: { mode: nextMode } });
    toast(res.message, 'success');
    navigate('radius');
  } catch (err) { toast(err.message, 'error'); }
}

async function syncRadiusAll() {
  try {
    const res = await api('radius_sync_all', { method: 'POST' });
    toast(res.message, 'success');
    navigate('radius');
  } catch (err) { toast(err.message, 'error'); }
}

async function openNasModal(existing = null) {
  if (!state.cache.pops || !state.cache.pops.length) {
    try { const pp = await api('pops'); state.cache.pops = pp.data || []; } catch (_) {}
  }
  const pops = state.cache.pops || [];
  const n = existing || {};
  const defaultPopId = n.pop_id || state.selectedPopId || (pops[0]?.id || 1);
  const initConn = n.connection_type === 'vpn' ? 'vpn' : 'public_ip';
  const rawVpnType = String(n.vpn_type || 'wireguard');
  const initVpnType = ['wireguard', 'l2tp', 'sstp', 'openvpn'].includes(rawVpnType) ? rawVpnType : 'wireguard';
  const initRosVer = normalizeRosKey(n.ros_version, 'auto');
  const initVendorType = !n.type || n.type === 'mikrotik' ? 'mikrotik' : 'other';
  const initCoaMode = n.id ? (n.mode === 'live' ? 'live' : 'simulator') : 'live';
  const initVpnIp = n.vpn_ip || (initConn === 'vpn' ? (n.nasname || '') : '');
  const initPubIp = n.public_ip || (initConn === 'public_ip' ? (n.nasname || '') : '');
  const radCfg = window._radiusConfigCache || {};
  const defSecret = n.secret || radCfg.default_secret || 'NexaRadiusSecret2026!';

  openModal(n.id ? `Edit NAS Client — ${n.shortname}` : 'Tambah Router NAS FreeRADIUS (VPN / IP Public)', `
    <form id="nasForm">
      <input type="hidden" name="id" value="${n.id || ''}">
      <input type="hidden" id="nasConnTypeHid" name="connection_type" value="${initConn}">
      <div class="form-grid" style="gap:10px 12px;">
        <div class="form-group full" style="margin-bottom:0;">
          <label class="form-label">Metode Koneksi NAS ke Server RADIUS *</label>
          <div class="inv-radio-grid-2" id="nasConnCards">
            <button type="button" class="inv-radio-card ${initConn === 'public_ip' ? 'active' : ''}" data-val="public_ip" style="padding:8px 10px;">
              <div>
                <b style="font-size:12px;">🌐 IP Public Langsung</b>
                <div class="text-muted" style="font-size:10.5px;">NAS mengirim Auth &amp; menerima CoA lewat IP Public Static.</div>
              </div>
              <span class="inv-radio-dot">✓</span>
            </button>
            <button type="button" class="inv-radio-card ${initConn === 'vpn' ? 'active' : ''}" data-val="vpn" style="padding:8px 10px;">
              <div>
                <b style="font-size:12px;">🔒 VPN Tunnel (Bypass CGNAT)</b>
                <div class="text-muted" style="font-size:10.5px;">Untuk router tanpa IP Public via WireGuard / L2TP / SSTP / OpenVPN.</div>
              </div>
              <span class="inv-radio-dot">✓</span>
            </button>
          </div>
        </div>

        <div class="form-group" id="nasPubIpWrap" style="display:${initConn === 'public_ip' ? 'block' : 'none'};">
          <label class="form-label">IP Public NAS *</label>
          <input class="input mono" id="nasPubIpInp" name="public_ip" value="${esc(initPubIp)}" placeholder="103.145.22.1">
        </div>
        <div class="form-group" id="nasVpnIpWrap" style="display:${initConn === 'vpn' ? 'block' : 'none'};">
          <label class="form-label">IP Tunnel VPN NAS *</label>
          <input class="input mono" id="nasVpnIpInp" name="vpn_ip" value="${esc(initVpnIp)}" placeholder="10.88.0.11">
          <div class="text-muted" style="font-size:10px;margin-top:2px;">Isi IP tunnel manual, atau gunakan <b>+ Tambah Data Router</b> untuk alokasi IP VPN otomatis.</div>
        </div>
        <div class="form-group" id="nasVpnTypeWrap" style="display:${initConn === 'vpn' ? 'block' : 'none'};">
          <label class="form-label" for="nasVpnTypeSel">Tipe Tunnel VPN</label>
          <select class="input" id="nasVpnTypeSel" name="vpn_type">
            <option value="wireguard" ${initVpnType === 'wireguard' ? 'selected' : ''}>WireGuard (RouterOS v7)</option>
            <option value="l2tp" ${initVpnType === 'l2tp' ? 'selected' : ''}>L2TP / IPSec</option>
            <option value="sstp" ${initVpnType === 'sstp' ? 'selected' : ''}>SSTP (Port 443)</option>
            <option value="openvpn" ${initVpnType === 'openvpn' ? 'selected' : ''}>OpenVPN</option>
          </select>
        </div>

        <div class="form-group"><label class="form-label">Shortname *</label><input class="input" name="shortname" required value="${esc(n.shortname || '')}" placeholder="CCR-POP-JKT"></div>
        <div class="form-group"><label class="form-label" for="nasPopSel">POP / Cabang Induk *</label>
          <select class="input" id="nasPopSel" name="pop_id" style="text-overflow:ellipsis;overflow:hidden;">
            ${pops.map(p => `<option value="${p.id}" ${Number(defaultPopId) === Number(p.id) ? 'selected' : ''}>${esc(p.code)} — ${esc(p.name)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group"><label class="form-label">Shared Secret *</label><input class="input mono" name="secret" required value="${esc(defSecret)}"></div>
        <div class="form-group"><label class="form-label" for="nasTypeSel">Vendor / Tipe</label>
          <select class="input" id="nasTypeSel" name="type">
            <option value="mikrotik" ${initVendorType === 'mikrotik' ? 'selected' : ''}>MikroTik RouterOS</option>
            <option value="other" ${initVendorType === 'other' ? 'selected' : ''}>Standard NAS / Lainnya (RADIUS)</option>
          </select>
        </div>
        <div class="form-group" id="nasRosVerWrap" style="display:${initVendorType === 'mikrotik' ? 'block' : 'none'};">
          <label class="form-label" for="nasRosVerSel">Versi RouterOS Target</label>
          <select class="input" id="nasRosVerSel" name="ros_version">
            ${renderRosGroupedOptions(initRosVer)}
          </select>
        </div>
        <div class="form-group"><label class="form-label" for="nasCoaModeSel">Mode Eksekusi CoA</label>
          <select class="input" id="nasCoaModeSel" name="mode">
            <option value="live" ${initCoaMode === 'live' ? 'selected' : ''}>Live UDP RFC 5176 CoA</option>
            <option value="simulator" ${initCoaMode === 'simulator' ? 'selected' : ''}>Simulasi / Uji Coba (Tanpa Router Nyata)</option>
          </select>
        </div>
        <div class="form-group full" id="nasRosVpnWarn" style="display:none;padding:8px 11px;border-radius:10px;background:rgba(245,158,11,0.1);border:1px solid rgba(245,158,11,0.4);font-size:11.5px;color:var(--text-primary);margin:0;"></div>
        <div class="form-group"><label class="form-label">Port RADIUS (UDP)</label>
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
            <div>
              <div class="text-muted" style="font-size:10px;margin-bottom:2px;">Auth Port</div>
              <input class="input mono" type="number" min="1" max="65535" required name="ports" value="${n.ports || 1812}" title="Auth Port (UDP 1812)">
            </div>
            <div>
              <div class="text-muted" style="font-size:10px;margin-bottom:2px;">CoA / PoD Port</div>
              <input class="input mono" type="number" min="1" max="65535" required name="coa_port" value="${n.coa_port || 3799}" title="CoA / PoD Port (UDP 3799)">
            </div>
          </div>
        </div>
        <div class="form-group"><label class="form-label">Deskripsi</label><input class="input" name="description" value="${esc(n.description || '')}" placeholder="Contoh: MikroTik Core PPPoE &amp; Hotspot POP"></div>
      </div>
      <div style="position:sticky;bottom:-22px;background:var(--bg-card-solid);padding:10px 0 4px;margin-top:10px;border-top:1px solid var(--border);display:flex;justify-content:flex-end;gap:10px;z-index:2;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan NAS</button>
      </div>
    </form>
  `, 660);

  const nasConnHid = document.getElementById('nasConnTypeHid');
  const nasVpnTypeSel = document.getElementById('nasVpnTypeSel');
  const nasTypeSel = document.getElementById('nasTypeSel');
  const nasRosVerSel = document.getElementById('nasRosVerSel');
  const nasRosVpnWarn = document.getElementById('nasRosVpnWarn');
  const syncNasRosVpnWarn = () => {
    if (!nasRosVpnWarn) return;
    const isMikrotik = !nasTypeSel || nasTypeSel.value === 'mikrotik';
    const isVpn = nasConnHid && nasConnHid.value === 'vpn';
    const isWg = nasVpnTypeSel && nasVpnTypeSel.value === 'wireguard';
    const isV6 = nasRosVerSel && String(nasRosVerSel.value || '').startsWith('v6_');
    if (isMikrotik && isVpn && isWg && isV6) {
      nasRosVpnWarn.style.display = 'block';
      nasRosVpnWarn.innerHTML = '<b>⚠ Ketidakcocokan Protokol:</b> WireGuard hanya berjalan di RouterOS v7+. Untuk router v6, ubah <i>Tipe Tunnel VPN</i> ke <b>SSTP</b>, <b>OpenVPN</b>, atau <b>L2TP / IPSec</b>.';
    } else {
      nasRosVpnWarn.style.display = 'none';
      nasRosVpnWarn.innerHTML = '';
    }
  };
  const syncNasConn = (val) => {
    const isVpn = val === 'vpn';
    nasConnHid.value = val;
    document.getElementById('nasPubIpWrap').style.display = isVpn ? 'none' : 'block';
    document.getElementById('nasVpnIpWrap').style.display = isVpn ? 'block' : 'none';
    document.getElementById('nasVpnTypeWrap').style.display = isVpn ? 'block' : 'none';
    document.querySelectorAll('#nasConnCards .inv-radio-card').forEach(c => c.classList.toggle('active', c.getAttribute('data-val') === val));
    syncNasRosVpnWarn();
  };
  document.querySelectorAll('#nasConnCards .inv-radio-card').forEach(btn => {
    btn.addEventListener('click', () => syncNasConn(btn.getAttribute('data-val') || 'public_ip'));
  });
  nasTypeSel?.addEventListener('change', (e) => {
    const wrap = document.getElementById('nasRosVerWrap');
    if (wrap) wrap.style.display = e.target.value === 'mikrotik' ? 'block' : 'none';
    syncNasRosVpnWarn();
  });
  nasVpnTypeSel?.addEventListener('change', syncNasRosVpnWarn);
  nasRosVerSel?.addEventListener('change', syncNasRosVpnWarn);
  syncNasRosVpnWarn();

  const ipv4Re = /^((25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)$/;
  document.getElementById('nasForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const body = Object.fromEntries(new FormData(e.target).entries());
      body.nasname = body.connection_type === 'vpn' ? (body.vpn_ip || '').trim() : (body.public_ip || '').trim();
      if (!body.nasname) {
        toast(`Masukkan ${body.connection_type === 'vpn' ? 'IP Tunnel VPN NAS' : 'IP Public NAS'} terlebih dahulu.`, 'error');
        return;
      }
      if (!ipv4Re.test(body.nasname)) {
        toast('Format IPv4 NAS tidak valid (contoh yang benar: 103.145.22.1 atau 10.88.0.11).', 'error');
        return;
      }
      const pAuth = Number(body.ports || 1812);
      const pCoa = Number(body.coa_port || 3799);
      if (!Number.isInteger(pAuth) || pAuth < 1 || pAuth > 65535 || !Number.isInteger(pCoa) || pCoa < 1 || pCoa > 65535) {
        toast('Port Auth dan Port CoA harus berada di antara 1 sampai 65535.', 'error');
        return;
      }
      const res = await api('radius_nas_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      navigate('radius');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function deleteNas(id) {
  if (!confirm('Hapus NAS client ini dari FreeRADIUS?')) return;
  try {
    const res = await api('radius_nas_delete', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    navigate('radius');
  } catch (err) { toast(err.message, 'error'); }
}

async function sendPoD(username) {
  try {
    const res = await api('radius_coa_disconnect', { method: 'POST', body: { username, reason: 'Admin-Reset (CoA PoD 3799)' } });
    toast(res.message, 'warning');
    navigate('radius');
  } catch (err) { toast(err.message, 'error'); }
}

function openCoaRateModal(username) {
  openModal(`RFC 5176 CoA Dynamic Bandwidth — ${username}`, `
    <form id="coaRateForm">
      <input type="hidden" name="username" value="${esc(username)}">
      <div class="form-group">
        <label class="form-label">Mikrotik-Rate-Limit Baru (Upload/Download)</label>
        <input class="input mono" name="rate_limit" required value="100M/100M" placeholder="Contoh: 50M/100M atau 128k/128k">
      </div>
      <div class="text-secondary" style="font-size:12px;margin-bottom:16px;">
        Mengirim paket CoA-Request (UDP Code 43 + Vendor 14988 Attr 8) untuk mengubah kecepatan pelanggan secara real-time <b>tanpa memutus sesi PPPoE</b>.
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-gold">⚡ Kirim CoA Rate-Limit</button>
      </div>
    </form>
  `, 470);
  document.getElementById('coaRateForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('radius_coa_rate', { method: 'POST', body: Object.fromEntries(new FormData(e.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      navigate('radius');
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openRadiusAttrModal() {
  openModal('Tambah Atribut RADIUS Group (radgroupreply)', `
    <form id="radAttrForm">
      <div class="form-grid">
        <div class="form-group"><label class="form-label">Groupname *</label><input class="input mono" name="groupname" required placeholder="PROF-HOME-100M"></div>
        <div class="form-group"><label class="form-label">Operator</label><select class="input mono" name="op"><option value=":=">:=</option><option value="=">=</option><option value="+=">+=</option></select></div>
        <div class="form-group"><label class="form-label">Attribute *</label><input class="input mono" name="attribute" required placeholder="Mikrotik-Rate-Limit"></div>
        <div class="form-group"><label class="form-label">Value *</label><input class="input mono" name="value" required placeholder="50M/100M"></div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Atribut</button>
      </div>
    </form>
  `, 500);
  document.getElementById('radAttrForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('radius_attr_save', { method: 'POST', body: Object.fromEntries(new FormData(e.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      navigate('radius');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function deleteRadiusAttr(id) {
  try {
    const res = await api('radius_attr_delete', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    navigate('radius');
  } catch (err) { toast(err.message, 'error'); }
}


function openRouterModalById(id) {
  const r = (state.cache.routers || []).find(x => Number(x.id) === Number(id));
  if (r) openRouterModal(r);
}
function openNasModalById(id) {
  const n = (window._nasCache || []).find(x => Number(x.id) === Number(id));
  if (n) openNasModal(n);
}

export const exportsMap = {
  routers,
  noc,
  ftth,
  tickets,
  radius,
  openRouterModal,
  openRouterModalById,
  openRouterScriptModal,
  downloadRouterScript,
  deleteRouter,
  testRouter,
  testAllRouters,
  syncRouterBackup,
  toggleRouterLocalFailover,
  toggleRouterAutoFailover,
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
  switchRadiusTab,
  switchRadiusScriptMode,
  openRadiusConfigModal,
  toggleRadiusPopLock,
  syncRadiusAll,
  openNasModal,
  openNasModalById,
  testNasConnection,
  deleteNas,
  sendPoD,
  openCoaRateModal,
  openRadiusAttrModal,
  deleteRadiusAttr,
};
