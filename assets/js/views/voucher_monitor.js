/**
 * VizBill â€” Voucher Online & Offline Monitor + RADIUS/MikroTik Action Center
 */
import { api, fmtRp, esc, escJs, toast, openModal, closeModal, renderExecutiveTiles, EXEC_ICONS } from './shared.js?v=10.69';

let _vmTab = 'online';
let _vmFilters = { router_id: 'all', batch: 'all', package_id: 'all', reseller: 'all', q: '' };
let _vmRowsCache = [];
let _vmAutoRefresh = false;
let _vmTimer = null;

function fmtBytes(b) {
  const n = Number(b || 0);
  if (n <= 0) return '0 B';
  if (n >= 1073741824) return (n / 1073741824).toFixed(2) + ' GB';
  if (n >= 1048576) return (n / 1048576).toFixed(1) + ' MB';
  if (n >= 1024) return Math.round(n / 1024) + ' KB';
  return n + ' B';
}

function fmtRemSeconds(sec) {
  if (sec === null || sec === undefined) return 'Unlimited';
  const s = Math.max(0, Number(sec || 0));
  if (s <= 0) return 'Habis / Kadaluarsa';
  const d = Math.floor(s / 86400);
  const h = Math.floor((s % 86400) / 3600);
  const m = Math.floor((s % 3600) / 60);
  if (d > 0) return `${d}h ${h}j`;
  if (h > 0) return `${h}j ${m}m`;
  return `${m} mnt`;
}

function clearMonitorTimer() {
  if (_vmTimer) {
    clearInterval(_vmTimer);
    _vmTimer = null;
  }
}

export async function voucher_monitor(el, forcedTab = null) {
  if (forcedTab) _vmTab = forcedTab;
  const res = await api('voucher_monitor', {
    params: {
      tab: _vmTab,
      router_id: _vmFilters.router_id,
      batch: _vmFilters.batch,
      package_id: _vmFilters.package_id,
      reseller: _vmFilters.reseller,
      q: _vmFilters.q,
    },
  });
  const d = res.data || {};
  const s = d.summary || {};
  const cnt = d.counts || {};
  const rows = d.items || [];
  const alerts = d.smart_alerts || [];
  const routers = d.routers || [];
  const batches = d.batches || [];
  const pkgs = d.packages || [];
  const resellers = d.resellers || [];
  _vmRowsCache = rows;

  const sbBadge = document.getElementById('badgeVoucherOnline');
  if (sbBadge) {
    const oc = Number(s.online_count || 0);
    sbBadge.textContent = oc > 0 ? `${oc} ON` : '0';
    sbBadge.style.display = oc > 0 ? 'inline-flex' : 'none';
  }

  clearMonitorTimer();
  if (_vmAutoRefresh) {
    _vmTimer = setInterval(() => {
      if (window.App?.state?.route === 'voucher_monitor') {
        const vc = document.getElementById('viewContainer');
        if (vc && !document.getElementById('activeModalBackdrop')) {
          voucher_monitor(vc);
        }
      } else {
        clearMonitorTimer();
      }
    }, 15000);
  }

  const hasFilter = Boolean(
    _vmFilters.router_id !== 'all' || _vmFilters.batch !== 'all'
    || _vmFilters.package_id !== 'all' || _vmFilters.reseller !== 'all' || _vmFilters.q
  );

  el.innerHTML = `
    <div style="display:flex;flex-direction:column;gap:14px;">
      ${alerts.length ? `
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:10px;">
        ${alerts.map(a => `
          <div style="padding:11px 14px;border-radius:12px;border:1px solid ${a.level === 'danger' ? 'rgba(244,63,94,0.38)' : 'rgba(245,158,11,0.45)'};background:${a.level === 'danger' ? 'rgba(244,63,94,0.06)' : 'rgba(245,158,11,0.07)'};display:flex;justify-content:space-between;align-items:center;gap:10px;">
            <div>
              <div style="font-weight:700;font-size:12.5px;color:${a.level === 'danger' ? 'var(--rose)' : '#b45309'};">${esc(a.title)}</div>
              <div class="text-secondary" style="font-size:11.5px;margin-top:2px;">${esc(a.detail)}</div>
            </div>
            ${a.action === 'cleanup_expired'
              ? `<button type="button" class="btn btn-danger btn-sm" style="white-space:nowrap;" onclick="Views.cleanupExpiredVouchers()">${esc(a.cta)}</button>`
              : `<button type="button" class="btn btn-ghost btn-sm" style="white-space:nowrap;" onclick="Views.switchVoucherMonitorTab('disabled')">${esc(a.cta)}</button>`}
          </div>
        `).join('')}
      </div>` : ''}

      <!-- 4 EXECUTIVE TILES -->
      ${renderExecutiveTiles([
        {
          key: 'online', cls: 'crm-tile-emerald', icon: EXEC_ICONS.pulse,
          title: 'Voucher Online', count: Number(s.online_count || 0), unit: 'Aktif',
          pct: Number(s.total_count || 0) > 0 ? Math.round((Number(s.online_count || 0) / Number(s.total_count || 1)) * 100) : 0,
          pill: `${Number(s.online_live_radius || 0)} RADIUS`,
          meta: `Sesi live aktif hotspot`,
          onclick: "Views.switchVoucherMonitorTab('online')",
        },
        {
          key: 'offline', cls: 'crm-tile-rose', icon: EXEC_ICONS.wifi,
          title: 'Voucher Offline', count: Number(s.offline_count || 0), unit: 'Putus',
          pct: Number(s.total_count || 0) > 0 ? Math.round((Number(s.offline_count || 0) / Number(s.total_count || 1)) * 100) : 0,
          pill: 'Terputus',
          meta: 'Pernah login / jeda sesi',
          onclick: "Views.switchVoucherMonitorTab('offline')",
        },
        {
          key: 'unused', cls: 'crm-tile-amber', icon: EXEC_ICONS.ticket,
          title: 'Stok & Status', count: Number(s.unused_count || 0), unit: 'Siap Jual',
          pct: Number(s.total_count || 0) > 0 ? Math.round((Number(s.unused_count || 0) / Number(s.total_count || 1)) * 100) : 0,
          pill: `${Number(s.disabled_count || 0)} blokir`,
          meta: `Kadaluarsa: ${Number(s.expired_count || 0)} â€¢ Blokir: ${Number(s.disabled_count || 0)}`,
          onclick: "Views.switchVoucherMonitorTab('unused')",
        },
        {
          key: 'all', cls: 'crm-tile-indigo', icon: EXEC_ICONS.server,
          title: 'Traffic Hotspot', count: fmtBytes(Number(s.total_rx_bytes || 0) + Number(s.total_tx_bytes || 0)), unit: '',
          pct: 100, pill: `${Number(s.total_count || 0)} Total`,
          meta: `â†“ ${fmtBytes(s.total_tx_bytes || 0)} â€¢ â†‘ ${fmtBytes(s.total_rx_bytes || 0)}`,
          onclick: "Views.switchVoucherMonitorTab('all')",
        },
      ], _vmTab, 4, 'margin-bottom:0;')}

      <!-- FILTER & LIVE CONTROL BAR -->
      <div class="card" style="padding:14px 16px;">
        <div style="display:grid;grid-template-columns:1.4fr 1fr 1fr 1fr 1fr auto;gap:10px;align-items:end;">
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">CARI KODE / MAC / IP / NAS</label>
            <input id="vmQueryInp" class="input" value="${esc(_vmFilters.q)}" placeholder="ðŸ” Kode voucher, MAC, IP, reseller..." onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyVoucherMonitorFilters();}">
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">ROUTER / NAS</label>
            <select id="vmRouterSel" class="input" onchange="Views.applyVoucherMonitorFilters()">
              <option value="all">Semua Router</option>
              ${routers.map(r => `<option value="${r.id}" ${String(_vmFilters.router_id) === String(r.id) ? 'selected' : ''}>${esc(r.name)}</option>`).join('')}
            </select>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">BATCH VOUCHER</label>
            <select id="vmBatchSel" class="input" onchange="Views.applyVoucherMonitorFilters()">
              <option value="all">Semua Batch</option>
              ${batches.map(b => `<option value="${esc(b)}" ${_vmFilters.batch === b ? 'selected' : ''}>${esc(b)}</option>`).join('')}
            </select>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">PROFIL PAKET</label>
            <select id="vmPkgSel" class="input" onchange="Views.applyVoucherMonitorFilters()">
              <option value="all">Semua Paket</option>
              ${pkgs.map(p => `<option value="${p.id}" ${String(_vmFilters.package_id) === String(p.id) ? 'selected' : ''}>${esc(p.name)}</option>`).join('')}
            </select>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:10.5px;">RESELLER / SUMBER</label>
            <select id="vmResSel" class="input" onchange="Views.applyVoucherMonitorFilters()">
              <option value="all">Semua Sumber</option>
              <option value="__direct__" ${_vmFilters.reseller === '__direct__' ? 'selected' : ''}>Retail / Portal</option>
              ${resellers.map(r => `<option value="${esc(r)}" ${_vmFilters.reseller === r ? 'selected' : ''}>${esc(r)}</option>`).join('')}
            </select>
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <button type="button" class="btn btn-primary" onclick="Views.applyVoucherMonitorFilters()">Filter</button>
            ${hasFilter ? '<button type="button" class="btn btn-ghost" onclick="Views.resetVoucherMonitorFilters()" title="Reset Filter">â†º</button>' : ''}
          </div>
        </div>

        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-top:10px;padding-top:10px;border-top:1px solid var(--border);">
          <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
            <button type="button" class="btn ${_vmAutoRefresh ? 'btn-emerald' : 'btn-ghost'} btn-sm" onclick="Views.toggleVoucherMonitorAutoRefresh()">
              ${_vmAutoRefresh ? 'ðŸ”„ Auto-Refresh 15d: ON' : 'â¸ Auto-Refresh: OFF'}
            </button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.applyVoucherMonitorFilters()">âŸ³ Refresh Live</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.cleanupExpiredVouchers()">ðŸ§¹ Putus Kadaluarsa</button>
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('vouchers')">ðŸŽ« Generator &amp; Cetak Voucher</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('voucher_finance')">ðŸ’µ Keuangan Voucher</button>
          </div>
        </div>
      </div>

      <!-- STATUS TABS + BATCH ACTION BAR + TABLE -->
      <div class="card">
        <div class="card-header" style="align-items:center;flex-wrap:wrap;gap:10px;">
          <div class="segmented-tabs">
            <button type="button" class="segmented-tab ${_vmTab === 'online' ? 'active' : ''}" onclick="Views.switchVoucherMonitorTab('online')">â— Online (${cnt.online ?? 0})</button>
            <button type="button" class="segmented-tab ${_vmTab === 'offline' ? 'active' : ''}" onclick="Views.switchVoucherMonitorTab('offline')">â—‹ Offline (${cnt.offline ?? 0})</button>
            <button type="button" class="segmented-tab ${_vmTab === 'expired' ? 'active' : ''}" onclick="Views.switchVoucherMonitorTab('expired')">â° Kadaluarsa (${cnt.expired ?? 0})</button>
            <button type="button" class="segmented-tab ${_vmTab === 'disabled' ? 'active' : ''}" onclick="Views.switchVoucherMonitorTab('disabled')">ðŸš« Diblokir (${cnt.disabled ?? 0})</button>
            <button type="button" class="segmented-tab ${_vmTab === 'unused' ? 'active' : ''}" onclick="Views.switchVoucherMonitorTab('unused')">ðŸŽ« Siap Jual (${cnt.unused ?? 0})</button>
            <button type="button" class="segmented-tab ${_vmTab === 'all' ? 'active' : ''}" onclick="Views.switchVoucherMonitorTab('all')">Semua (${cnt.all ?? 0})</button>
          </div>

          <div id="vmBatchBar" style="display:none;align-items:center;gap:6px;flex-wrap:wrap;">
            <span class="mono" style="font-size:11.5px;font-weight:700;"><span id="vmSelCnt">0</span> dipilih:</span>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.runVoucherBatch('kick')">âš¡ Kick</button>
            <button type="button" class="btn btn-ghost btn-sm" style="color:var(--rose);" onclick="Views.runVoucherBatch('block')">ðŸš« Blokir</button>
            <button type="button" class="btn btn-ghost btn-sm" style="color:var(--emerald);" onclick="Views.runVoucherBatch('unblock')">â™»ï¸ Buka Blokir</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.runVoucherBatch('reset_mac')">ðŸ”“ Reset MAC</button>
            <button type="button" class="btn btn-danger btn-sm" onclick="Views.runVoucherBatch('delete')">ðŸ—‘ Hapus</button>
          </div>
        </div>

        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                ${rows.length ? '<th style="width:32px;"><input type="checkbox" id="vmChkAll" onchange="Views.toggleSelectAllMonitorVouchers(this.checked)"></th>' : ''}
                <th>KODE VOUCHER &amp; STATUS</th>
                <th>PAKET, SPEED &amp; KUOTA</th>
                <th>IP / MAC / ROUTER NAS</th>
                <th>SISA WAKTU &amp; TRAFFIC</th>
                <th class="text-right">AKSI KONTROL</th>
              </tr>
            </thead>
            <tbody>
              ${rows.length ? rows.map(v => {
                const ls = v.live_state;
                const stBadge = ls === 'online'
                  ? (v.is_live_session ? '<span class="badge badge-success">â— ONLINE (RADIUS Live)</span>' : '<span class="badge badge-success">â— AKTIF / ONLINE</span>')
                  : (ls === 'offline' ? '<span class="badge badge-danger">â—‹ OFFLINE</span>'
                  : (ls === 'expired' ? '<span class="badge badge-warning">â° KADALUARSA</span>'
                  : (ls === 'disabled' ? '<span class="badge badge-danger">ðŸš« DIBLOKIR</span>'
                  : '<span class="badge badge-info">ðŸŽ« SIAP JUAL</span>')));
                const isSep = v.user_mode === 'separate' && v.password && v.password !== v.code;
                const credCopy = isSep ? `User: ${v.code} | Pass: ${v.password}` : String(v.code || '');
                const quotaMb = Number(v.quota_mb || 0);
                return `
                  <tr>
                    <td><input type="checkbox" class="vm-row-chk" value="${v.id}" onchange="Views.updateVoucherMonitorSelection()"></td>
                    <td>
                      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                        <b class="mono" style="font-size:13.5px;color:var(--accent);cursor:pointer;" onclick="Views.openVoucherMonitorDetail(${v.id})">${esc(v.code)}</b>
                        <button type="button" class="btn btn-ghost btn-sm" style="padding:1px 6px;font-size:10px;" onclick="Views.copyCode('${escJs(credCopy)}')" title="Salin Kredensial">ðŸ“‹</button>
                      </div>
                      <div style="margin-top:4px;">${stBadge}</div>
                      <div class="text-muted" style="font-size:10.5px;margin-top:3px;">
                        ${esc(v.batch_code)}${v.reseller_name ? ` â€¢ ðŸª ${esc(v.reseller_name)}` : ''}
                      </div>
                      ${ls === 'disabled' && v.disabled_reason ? `<div style="font-size:10.5px;color:var(--rose);margin-top:2px;">Alasan: ${esc(v.disabled_reason)}</div>` : ''}
                    </td>
                    <td>
                      <div style="font-weight:700;font-size:12.5px;">${esc(v.package_name || v.profile_name)}</div>
                      <div class="mono text-muted" style="font-size:11px;margin-top:2px;">Speed: ${esc(v.eff_rate_limit)} â€¢ ${Number(v.shared_users || 1)} dev</div>
                      ${quotaMb > 0 ? `
                        <div style="margin-top:4px;max-width:160px;">
                          <div style="display:flex;justify-content:space-between;font-size:10px;">
                            <span>Kuota ${quotaMb} MB</span><span>${v.quota_used_pct}%</span>
                          </div>
                          <div style="height:4px;background:var(--bg-elevated);border-radius:3px;overflow:hidden;"><div style="width:${Math.min(100, Number(v.quota_used_pct || 0))}%;height:100%;background:${Number(v.quota_used_pct || 0) > 85 ? 'var(--rose)' : 'var(--accent)'};"></div></div>
                        </div>` : '<div class="text-muted" style="font-size:10.5px;">Kuota: Unlimited</div>'}
                    </td>
                    <td>
                      <div class="mono" style="font-size:12px;">IP: <b>${esc(v.active_ip || '-')}</b></div>
                      <div style="display:flex;align-items:center;gap:5px;margin-top:2px;">
                        <span class="mono text-muted" style="font-size:11px;">MAC: ${esc(v.active_mac || '-')}</span>
                        ${v.active_mac ? `<button type="button" class="btn btn-ghost btn-sm" style="padding:0 5px;font-size:10px;" onclick="Views.resetVoucherMac(${v.id}, '${escJs(v.code)}')" title="Reset MAC Binding">ðŸ”“</button>` : ''}
                      </div>
                      <div class="text-muted" style="font-size:10.5px;margin-top:2px;">NAS: ${esc(v.router_name || v.active_nas || 'FreeRADIUS')}</div>
                    </td>
                    <td>
                      <div style="font-weight:700;font-size:12px;color:${ls === 'expired' ? 'var(--rose)' : 'var(--text-primary)'};">${fmtRemSeconds(v.remaining_seconds)}</div>
                      <div class="mono text-muted" style="font-size:10.5px;margin-top:2px;">â†“ ${fmtBytes(v.tx_bytes)} â€¢ â†‘ ${fmtBytes(v.rx_bytes)}</div>
                      <div class="text-muted" style="font-size:10px;margin-top:2px;">
                        ${ls === 'online' ? `Login: ${esc(String(v.session_start_at || '-').slice(11, 16))}` : (v.last_stop_at ? `Putus: ${esc(String(v.last_stop_at).slice(0, 16))}` : (v.used_at ? `Mulai: ${esc(String(v.used_at).slice(0, 16))}` : 'Belum dipakai'))}
                        ${Number(v.total_sessions || 0) > 0 ? ` â€¢ ${v.total_sessions}x sesi` : ''}
                      </div>
                    </td>
                    <td class="text-right" style="white-space:nowrap;">
                      <div style="display:inline-flex;gap:5px;flex-wrap:wrap;justify-content:flex-end;">
                        ${ls === 'online' ? `<button type="button" class="btn btn-ghost btn-sm" style="color:var(--rose);border-color:rgba(244,63,94,0.35);" onclick="Views.kickVoucherNow(${v.id}, '${escJs(v.code)}')" title="Putus Sesi / CoA Disconnect">âš¡ Kick</button>` : ''}
                        ${(ls === 'offline' || ls === 'unused') ? `<button type="button" class="btn btn-emerald btn-sm" onclick="Views.connectVoucherNow(${v.id}, '${escJs(v.code)}')" title="Aktifkan &amp; Hubungkan Sesi">â–¶ Online</button>` : ''}
                        ${ls !== 'disabled' ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.openExtendVoucherModal(${v.id})" title="Perpanjang Waktu / Kuota / Ubah Speed CoA">â±ï¸ Edit</button>` : ''}
                        ${ls !== 'disabled'
                          ? `<button type="button" class="btn btn-ghost btn-sm" style="color:var(--rose);" onclick="Views.openBlockVoucherModal(${v.id}, '${escJs(v.code)}')" title="Blokir / Suspend Voucher">ðŸš« Blokir</button>`
                          : `<button type="button" class="btn btn-emerald btn-sm" onclick="Views.unblockVoucherNow(${v.id}, '${escJs(v.code)}')">â™»ï¸ Buka Blokir</button>`}
                        <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openVoucherMonitorDetail(${v.id})" title="Log Sesi &amp; RADIUS">ðŸ”</button>
                        ${ls !== 'online' ? `<button type="button" class="btn btn-ghost btn-sm" style="color:var(--rose);" onclick="Views.deleteSingleVoucher(${v.id}, '${escJs(v.code)}')" title="Hapus Permanen">ðŸ—‘</button>` : ''}
                      </div>
                    </td>
                  </tr>`;
              }).join('') : `<tr><td colspan="5" class="text-center text-muted" style="padding:38px;">Tidak ada voucher pada tab <b>${esc(_vmTab.toUpperCase())}</b> &amp; filter ini.</td></tr>`}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  `;
}

function switchVoucherMonitorTab(tab) {
  _vmTab = tab;
  const vc = document.getElementById('viewContainer');
  if (vc) voucher_monitor(vc);
}

function applyVoucherMonitorFilters() {
  _vmFilters = {
    q: (document.getElementById('vmQueryInp')?.value || '').trim(),
    router_id: document.getElementById('vmRouterSel')?.value || 'all',
    batch: document.getElementById('vmBatchSel')?.value || 'all',
    package_id: document.getElementById('vmPkgSel')?.value || 'all',
    reseller: document.getElementById('vmResSel')?.value || 'all',
  };
  const vc = document.getElementById('viewContainer');
  if (vc) voucher_monitor(vc);
}

function resetVoucherMonitorFilters() {
  _vmFilters = { router_id: 'all', batch: 'all', package_id: 'all', reseller: 'all', q: '' };
  const vc = document.getElementById('viewContainer');
  if (vc) voucher_monitor(vc);
}

function toggleVoucherMonitorAutoRefresh() {
  _vmAutoRefresh = !_vmAutoRefresh;
  const vc = document.getElementById('viewContainer');
  if (vc) voucher_monitor(vc);
}

function toggleSelectAllMonitorVouchers(checked) {
  document.querySelectorAll('.vm-row-chk').forEach(cb => { cb.checked = checked; });
  updateVoucherMonitorSelection();
}

function updateVoucherMonitorSelection() {
  const checked = [...document.querySelectorAll('.vm-row-chk:checked')];
  const bar = document.getElementById('vmBatchBar');
  const cnt = document.getElementById('vmSelCnt');
  if (cnt) cnt.textContent = String(checked.length);
  if (bar) bar.style.display = checked.length > 0 ? 'inline-flex' : 'none';
}

async function runVoucherBatch(action) {
  const ids = [...document.querySelectorAll('.vm-row-chk:checked')].map(cb => Number(cb.value)).filter(Boolean);
  if (!ids.length) return;
  let reason = '';
  if (action === 'block') {
    reason = prompt(`Alasan pemblokiran ${ids.length} voucher terpilih:`, 'Diblokir massal oleh Admin') || '';
    if (!reason) return;
  } else if (!confirm(`Jalankan aksi "${action.toUpperCase()}" pada ${ids.length} voucher terpilih?`)) {
    return;
  }
  try {
    const res = await api('voucher_batch_action', { method: 'POST', body: { ids, action, reason } });
    toast(res.message, 'success');
    const vc = document.getElementById('viewContainer');
    if (vc) voucher_monitor(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function kickVoucherNow(id, code) {
  if (!confirm(`Putus paksa sesi aktif voucher ${code} (CoA Disconnect)?\n\nPelanggan dapat login ulang jika sisa masa aktif masih tersedia.`)) return;
  try {
    const res = await api('voucher_kick', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
    const vc = document.getElementById('viewContainer');
    if (vc) voucher_monitor(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function connectVoucherNow(id, code) {
  try {
    const res = await api('voucher_connect', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const vc = document.getElementById('viewContainer');
    if (vc) voucher_monitor(vc, 'online');
  } catch (err) { toast(err.message, 'error'); }
}

function openBlockVoucherModal(id, code) {
  openModal(`ðŸš« Blokir Voucher â€” ${esc(code)}`, `
    <form id="vmBlockForm">
      <input type="hidden" name="id" value="${id}">
      <div style="padding:10px 12px;border-radius:10px;background:rgba(244,63,94,0.07);border:1px solid rgba(244,63,94,0.28);margin-bottom:12px;font-size:12.5px;">
        Voucher <b>${esc(code)}</b> akan langsung diputus dari router/NAS dan ditolak di FreeRADIUS (<code class="mono">Auth-Type := Reject</code>).
      </div>
      <div class="form-group">
        <label class="form-label">Alasan Pemblokiran *</label>
        <input class="input" name="reason" required value="Voucher diblokir / disalahgunakan">
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-danger">ðŸš« Blokir &amp; Putus Sekarang</button>
      </div>
    </form>
  `, 460);
  document.getElementById('vmBlockForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    body.id = Number(body.id);
    try {
      const res = await api('voucher_block', { method: 'POST', body });
      closeModal();
      toast(res.message, 'warning');
      const vc = document.getElementById('viewContainer');
      if (vc) voucher_monitor(vc);
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function unblockVoucherNow(id, code) {
  try {
    const res = await api('voucher_unblock', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const vc = document.getElementById('viewContainer');
    if (vc) voucher_monitor(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function resetVoucherMac(id, code) {
  if (!confirm(`Reset MAC Address binding untuk voucher ${code}?\n\nBerguna jika user berganti HP atau MAC acak.`)) return;
  try {
    const res = await api('voucher_reset_mac', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const vc = document.getElementById('viewContainer');
    if (vc) voucher_monitor(vc);
  } catch (err) { toast(err.message, 'error'); }
}

function openExtendVoucherModal(id) {
  const v = _vmRowsCache.find(x => Number(x.id) === Number(id));
  if (!v) return;
  openModal(`â±ï¸ Perpanjang & Pengaturan Live â€” ${esc(v.code)}`, `
    <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12px;">
      Paket: <b>${esc(v.package_name || v.profile_name)}</b> â€¢ Durasi: <b>${v.validity_hours} Jam</b> â€¢ Kuota: <b>${v.quota_mb > 0 ? v.quota_mb + ' MB' : 'Unlimited'}</b> â€¢ Exp: <span class="mono">${esc(v.expires_at || '-')}</span>
    </div>
    <form id="vmExtForm">
      <input type="hidden" name="id" value="${v.id}">
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Tambah Durasi (Jam)</label>
          <input id="vmExtHrsInp" type="number" class="input mono" name="add_hours" min="0" value="24">
          <div style="display:flex;gap:4px;margin-top:5px;">
            <button type="button" class="btn btn-ghost btn-sm" style="font-size:10px;padding:1px 7px;" onclick="document.getElementById('vmExtHrsInp').value=6">+6j</button>
            <button type="button" class="btn btn-ghost btn-sm" style="font-size:10px;padding:1px 7px;" onclick="document.getElementById('vmExtHrsInp').value=24">+1 Hari</button>
            <button type="button" class="btn btn-ghost btn-sm" style="font-size:10px;padding:1px 7px;" onclick="document.getElementById('vmExtHrsInp').value=168">+7 Hari</button>
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">Tambah Kuota (MB, 0 = Tidak)</label>
          <input type="number" class="input mono" name="add_quota_mb" min="0" value="0">
        </div>
        <div class="form-group full">
          <label class="form-label">Ubah Speed Limit Live via CoA (Opsional)</label>
          <input class="input mono" name="rate_limit_str" value="${esc(v.rate_limit_str || '')}" placeholder="Contoh: 5M/10M atau kosongkan untuk tetap">
        </div>
        <label class="form-group full" style="display:flex;align-items:center;gap:8px;cursor:pointer;">
          <input type="checkbox" name="reset_mac" value="1">
          <span>ðŸ”“ Sekaligus Reset MAC Binding perangkat lama</span>
        </label>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">âœ“ Simpan &amp; Sync RADIUS</button>
      </div>
    </form>
  `, 520);
  document.getElementById('vmExtForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    body.id = Number(body.id);
    body.add_hours = Number(body.add_hours || 0);
    body.add_quota_mb = Number(body.add_quota_mb || 0);
    body.reset_mac = fd.has('reset_mac') ? 1 : 0;
    try {
      const res = await api('voucher_extend', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      const vc = document.getElementById('viewContainer');
      if (vc) voucher_monitor(vc);
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function deleteSingleVoucher(id, code) {
  if (!confirm(`Hapus permanen voucher ${code} dari database & FreeRADIUS?`)) return;
  try {
    const res = await api('voucher_delete', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
    const vc = document.getElementById('viewContainer');
    if (vc) voucher_monitor(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function cleanupExpiredVouchers() {
  try {
    const res = await api('voucher_cleanup_expired', { method: 'POST', body: {} });
    toast(res.message, 'success');
    const vc = document.getElementById('viewContainer');
    if (vc) voucher_monitor(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function openVoucherMonitorDetail(id) {
  try {
    const res = await api('voucher_detail', { params: { id } });
    const v = res.data.voucher || {};
    const sessions = res.data.sessions || [];
    const logs = res.data.auth_logs || [];
    openModal(`ðŸ” Detail Sesi & Log RADIUS â€” ${esc(v.code)}`, `
      <div style="padding:11px 13px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12px;">
        <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px;">
          <div><b>${esc(v.code)}</b> â€¢ Password: <code class="mono">${esc(v.password)}</code> â€¢ Batch: <span class="mono">${esc(v.batch_code)}</span></div>
          <div>Harga: <b class="mono">${fmtRp(v.price)}</b></div>
        </div>
        <div class="text-muted" style="margin-top:4px;">Paket: ${esc(v.package_name || v.profile_name)} â€¢ MAC: ${esc(v.used_by_mac || '-')} â€¢ Exp: ${esc(v.expires_at || '-')}</div>
      </div>
      <h4 style="margin:6px 0;">Riwayat Sesi Accounting (radacct â€¢ ${sessions.length})</h4>
      <div class="table-wrap" style="max-height:220px;overflow:auto;margin-bottom:12px;">
        <table class="data-table" style="font-size:11.5px;">
          <thead><tr><th>Mulai</th><th>Berhenti</th><th>IP / MAC</th><th>Traffic</th><th>Penyebab Putus</th></tr></thead>
          <tbody>
            ${sessions.length ? sessions.map(s => `
              <tr>
                <td class="mono">${esc(s.acctstarttime || '-')}</td>
                <td class="mono">${s.acctstoptime ? esc(s.acctstoptime) : '<span class="badge badge-success">ONLINE</span>'}</td>
                <td class="mono">${esc(s.framedipaddress || '-')}<div class="text-muted">${esc(s.callingstationid || '-')}</div></td>
                <td class="mono">â†“ ${fmtBytes(s.acctoutputoctets)} / â†‘ ${fmtBytes(s.acctinputoctets)}</td>
                <td>${esc(s.acctterminatecause || '-')}</td>
              </tr>
            `).join('') : '<tr><td colspan="5" class="text-center text-muted">Belum ada catatan sesi login RADIUS.</td></tr>'}
          </tbody>
        </table>
      </div>
      <h4 style="margin:6px 0;">Log Autentikasi Terakhir (${logs.length})</h4>
      <div style="max-height:130px;overflow:auto;">
        ${logs.length ? logs.map(l => `<div class="mono" style="font-size:11px;padding:4px 0;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;"><span>${esc(l.authdate)}</span><span class="badge ${l.reply === 'Access-Accept' ? 'badge-success' : 'badge-danger'}">${esc(l.reply)}</span></div>`).join('') : '<div class="text-muted" style="font-size:11.5px;">Belum ada log radpostauth.</div>'}
      </div>
    `, 660);
  } catch (err) { toast(err.message, 'error'); }
}

export const exportsMap = {
  voucher_monitor,
  switchVoucherMonitorTab,
  applyVoucherMonitorFilters,
  resetVoucherMonitorFilters,
  toggleVoucherMonitorAutoRefresh,
  toggleSelectAllMonitorVouchers,
  updateVoucherMonitorSelection,
  runVoucherBatch,
  kickVoucherNow,
  connectVoucherNow,
  openBlockVoucherModal,
  unblockVoucherNow,
  resetVoucherMac,
  openExtendVoucherModal,
  deleteSingleVoucher,
  cleanupExpiredVouchers,
  openVoucherMonitorDetail,
};
