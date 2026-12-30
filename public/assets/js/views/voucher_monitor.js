/**
 * VizBill — Voucher Online & Offline Monitor + RADIUS/MikroTik Action Center
 */
import { api, fmtRp, esc, escJs, toast, openModal, closeModal, isFinFilterOpen, renderFinFilterToggle, renderFinKpis } from './shared.js?v=11.43';

let _vmTab = 'online';
let _vmFilters = { router_id: 'all', batch: 'all', package_id: 'all', reseller: 'all', q: '' };
let _vmPage = 1;
let _vmPageSize = 25;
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
  const rowsAll = d.items || [];
  const totalItemsAll = Number(d.total_items ?? rowsAll.length);
  const totalPages = Math.max(1, Math.ceil(rowsAll.length / _vmPageSize));
  if (_vmPage > totalPages) _vmPage = totalPages;
  if (_vmPage < 1) _vmPage = 1;
  const vmStartIdx = (_vmPage - 1) * _vmPageSize;
  const rows = rowsAll.slice(vmStartIdx, vmStartIdx + _vmPageSize);
  const alerts = d.smart_alerts || [];
  const routers = d.routers || [];
  const batches = d.batches || [];
  const pkgs = d.packages || [];
  const resellers = d.resellers || [];
  _vmRowsCache = rowsAll;
  const tabLabelMap = { online: 'Online', offline: 'Offline', expired: 'Kadaluarsa', disabled: 'Diblokir', unused: 'Siap Jual', all: 'Semua' };
  const tabLabel = tabLabelMap[_vmTab] || _vmTab;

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
        const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
        if (vc && !document.getElementById('activeModalBackdrop')) {
          voucher_monitor(vc);
        }
      } else {
        clearMonitorTimer();
      }
    }, 15000);
  }

  const activeVmCnt = [
    _vmFilters.router_id !== 'all',
    _vmFilters.batch !== 'all',
    _vmFilters.package_id !== 'all',
    _vmFilters.reseller !== 'all',
    Boolean(_vmFilters.q),
  ].filter(Boolean).length;
  const hasFilter = activeVmCnt > 0;
  const vmFilterOpen = isFinFilterOpen('vm');

  el.innerHTML = `
    <div class="fin-page">
      ${alerts.length ? `
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:8px;">
        ${alerts.map(a => `
          <div style="padding:9px 13px;border-radius:10px;border:1px solid ${a.level === 'danger' ? 'rgba(244,63,94,0.35)' : 'rgba(245,158,11,0.4)'};background:${a.level === 'danger' ? 'rgba(244,63,94,0.05)' : 'rgba(245,158,11,0.06)'};display:flex;justify-content:space-between;align-items:center;gap:10px;">
            <div>
              <div style="font-weight:700;font-size:12px;color:${a.level === 'danger' ? 'var(--rose)' : '#b45309'};">${esc(a.title)}</div>
              <div class="text-secondary" style="font-size:11px;margin-top:1px;">${esc(a.detail)}</div>
            </div>
            ${a.action === 'cleanup_expired'
              ? `<button type="button" class="btn btn-danger btn-sm" style="white-space:nowrap;" onclick="Views.cleanupExpiredVouchers()">${esc(a.cta)}</button>`
              : `<button type="button" class="btn btn-ghost btn-sm" style="white-space:nowrap;" onclick="Views.switchVoucherMonitorTab('disabled')">${esc(a.cta)}</button>`}
          </div>
        `).join('')}
      </div>` : ''}

      <!-- Unified Command & Collapsible Filter Bar -->
      <div class="fin-cmd-bar">
        <div class="fin-cmd-top">
          <div class="fin-tab-pills">
            <button type="button" class="fin-tab-pill ${_vmTab === 'online' ? 'active' : ''}" onclick="Views.switchVoucherMonitorTab('online')"><span>● Online</span><span class="fin-tab-cnt">${cnt.online ?? 0}</span></button>
            <button type="button" class="fin-tab-pill ${_vmTab === 'offline' ? 'active' : ''}" onclick="Views.switchVoucherMonitorTab('offline')"><span>○ Offline</span><span class="fin-tab-cnt">${cnt.offline ?? 0}</span></button>
            <button type="button" class="fin-tab-pill ${_vmTab === 'expired' ? 'active' : ''}" onclick="Views.switchVoucherMonitorTab('expired')"><span>Kadaluarsa</span><span class="fin-tab-cnt">${cnt.expired ?? 0}</span></button>
            <button type="button" class="fin-tab-pill ${_vmTab === 'disabled' ? 'active' : ''}" onclick="Views.switchVoucherMonitorTab('disabled')"><span>Diblokir</span><span class="fin-tab-cnt">${cnt.disabled ?? 0}</span></button>
            <button type="button" class="fin-tab-pill ${_vmTab === 'unused' ? 'active' : ''}" onclick="Views.switchVoucherMonitorTab('unused')"><span>Siap Jual</span><span class="fin-tab-cnt">${cnt.unused ?? 0}</span></button>
            <button type="button" class="fin-tab-pill ${_vmTab === 'all' ? 'active' : ''}" onclick="Views.switchVoucherMonitorTab('all')"><span>Semua</span><span class="fin-tab-cnt">${cnt.all ?? 0}</span></button>
          </div>
          <div class="fin-cmd-actions">
            ${renderFinFilterToggle('vm', 'vmFilterPanel', 'vmFilterToggleBtn', 'vmQuickResetBtn', activeVmCnt, 'Views.resetVoucherMonitorFilters()')}
            <button type="button" class="btn ${_vmAutoRefresh ? 'btn-emerald' : 'btn-ghost'} btn-sm" onclick="Views.toggleVoucherMonitorAutoRefresh()">${_vmAutoRefresh ? '🔄 Live 15d' : '⏸ Auto 15d'}</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.applyVoucherMonitorFilters()">⟳ Refresh</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.cleanupExpiredVouchers()" title="Putus sesi kadaluarsa">🧹 Cleanup</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('vouchers')">🎫 Generator</button>
          </div>
        </div>

        <div id="vmFilterPanel" class="fin-filter-panel ${vmFilterOpen ? '' : 'is-hidden'}">
          <div class="fin-filter-grid">
            <div>
              <label class="fin-filter-lbl">Cari Kode / MAC / IP / NAS</label>
              <input id="vmQueryInp" class="input" value="${esc(_vmFilters.q)}" placeholder="🔍 Kode voucher, MAC, IP, reseller..." onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyVoucherMonitorFilters();}">
            </div>
            <div>
              <label class="fin-filter-lbl">Router / NAS</label>
              <select id="vmRouterSel" class="input" onchange="Views.applyVoucherMonitorFilters()">
                <option value="all">Semua Router</option>
                ${routers.map(r => `<option value="${r.id}" ${String(_vmFilters.router_id) === String(r.id) ? 'selected' : ''}>${esc(r.name)}</option>`).join('')}
              </select>
            </div>
            <div>
              <label class="fin-filter-lbl">Batch Voucher</label>
              <select id="vmBatchSel" class="input" onchange="Views.applyVoucherMonitorFilters()">
                <option value="all">Semua Batch</option>
                ${batches.map(b => `<option value="${esc(b)}" ${_vmFilters.batch === b ? 'selected' : ''}>${esc(b)}</option>`).join('')}
              </select>
            </div>
            <div>
              <label class="fin-filter-lbl">Profil Paket</label>
              <select id="vmPkgSel" class="input" onchange="Views.applyVoucherMonitorFilters()">
                <option value="all">Semua Paket</option>
                ${pkgs.map(p => `<option value="${p.id}" ${String(_vmFilters.package_id) === String(p.id) ? 'selected' : ''}>${esc(p.name)}</option>`).join('')}
              </select>
            </div>
            <div>
              <label class="fin-filter-lbl">Reseller / Sumber</label>
              <select id="vmResSel" class="input" onchange="Views.applyVoucherMonitorFilters()">
                <option value="all">Semua Sumber</option>
                <option value="__direct__" ${_vmFilters.reseller === '__direct__' ? 'selected' : ''}>Retail / Portal</option>
                ${resellers.map(r => `<option value="${esc(r)}" ${_vmFilters.reseller === r ? 'selected' : ''}>${esc(r)}</option>`).join('')}
              </select>
            </div>
          </div>
          <div style="display:flex;justify-content:flex-end;gap:6px;">
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyVoucherMonitorFilters()">Terapkan</button>
            ${hasFilter ? '<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetVoucherMonitorFilters()" title="Reset Filter">↺ Reset</button>' : ''}
          </div>
        </div>
      </div>

      <!-- Compact 4 Executive KPIs -->
      ${renderFinKpis([
        {
          key: 'online', tone: 'fin-tone-emerald',
          title: 'Voucher Online', value: `${Number(s.online_count || 0)} Aktif`,
          pill: `${Number(s.online_live_radius || 0)} RADIUS`, valStyle: 'color:var(--emerald);',
          meta: 'Sesi live aktif hotspot',
          onclick: "Views.switchVoucherMonitorTab('online')",
        },
        {
          key: 'offline', tone: 'fin-tone-rose',
          title: 'Voucher Offline', value: `${Number(s.offline_count || 0)} Putus`,
          pill: 'Terputus', meta: 'Pernah login / jeda sesi',
          onclick: "Views.switchVoucherMonitorTab('offline')",
        },
        {
          key: 'unused', tone: 'fin-tone-amber',
          title: 'Stok & Status', value: `${Number(s.unused_count || 0)} Siap Jual`,
          pill: `${Number(s.disabled_count || 0)} blokir`,
          meta: `Kadaluarsa: ${Number(s.expired_count || 0)} • Blokir: ${Number(s.disabled_count || 0)}`,
          onclick: "Views.switchVoucherMonitorTab('unused')",
        },
        {
          key: 'all', tone: 'fin-tone-sky',
          title: 'Traffic Hotspot', value: fmtBytes(Number(s.total_rx_bytes || 0) + Number(s.total_tx_bytes || 0)),
          pill: `${Number(s.total_count || 0)} Total`,
          meta: `↓ ${fmtBytes(s.total_tx_bytes || 0)} • ↑ ${fmtBytes(s.total_rx_bytes || 0)}`,
          onclick: "Views.switchVoucherMonitorTab('all')",
        },
      ], _vmTab, 4)}

      <!-- BATCH ACTION BAR + TABLE -->
      <div class="card inv-surface-card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px;">
          <div id="vmBatchBar" style="display:none;align-items:center;gap:6px;flex-wrap:wrap;padding:5px 9px;border-radius:8px;background:var(--bg-elevated);border:1px solid var(--border);">
            <span class="mono" style="font-size:11px;font-weight:700;"><span id="vmSelCnt">0</span> dipilih:</span>
            <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.runVoucherBatch('kick')">⚡ Kick</button>
            <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" style="color:var(--rose);" onclick="Views.runVoucherBatch('block')">🚫 Blokir</button>
            <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" style="color:var(--emerald);" onclick="Views.runVoucherBatch('unblock')">♻️ Buka Blokir</button>
            <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" style="color:var(--amber);" onclick="Views.runVoucherBatch('reset_mac')">🔓 Reset MAC</button>
            <button type="button" class="btn btn-danger btn-sm inv-btn-xs" onclick="Views.runVoucherBatch('delete')">🗑 Hapus</button>
          </div>
          <div class="text-muted" style="font-size:11.5px;margin-left:auto;">
            Menampilkan <b>${rowsAll.length ? `${vmStartIdx + 1}–${Math.min(vmStartIdx + _vmPageSize, rowsAll.length)}` : 0}</b> dari <b>${rowsAll.length}</b> voucher${totalItemsAll > rowsAll.length ? ` (total: ${totalItemsAll})` : ''}
            <select id="vmPageSizeSel" class="input" style="width:auto;padding:3px 7px;font-size:11px;margin-left:6px;" onchange="Views.changeVoucherMonitorPageSize(this.value)">
              <option value="25" ${_vmPageSize === 25 ? 'selected' : ''}>25 / hal</option>
              <option value="50" ${_vmPageSize === 50 ? 'selected' : ''}>50 / hal</option>
              <option value="100" ${_vmPageSize === 100 ? 'selected' : ''}>100 / hal</option>
            </select>
          </div>
        </div>

        <div class="table-wrap">
          <table class="data-table gcb-table">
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
                  ? (v.is_live_session ? '<span class="badge badge-success">● ONLINE (RADIUS Live)</span>' : '<span class="badge badge-success">● AKTIF / ONLINE</span>')
                  : (ls === 'offline' ? '<span class="badge badge-danger">○ OFFLINE</span>'
                  : (ls === 'expired' ? '<span class="badge badge-warning">⏰ KADALUARSA</span>'
                  : (ls === 'disabled' ? '<span class="badge badge-danger">🚫 DIBLOKIR</span>'
                  : '<span class="badge badge-info">🎫 SIAP JUAL</span>')));
                const isSep = v.user_mode === 'separate' && v.password && v.password !== v.code;
                const credCopy = isSep ? `User: ${v.code} | Pass: ${v.password}` : String(v.code || '');
                const quotaMb = Number(v.quota_mb || 0);
                return `
                  <tr>
                    <td><input type="checkbox" class="vm-row-chk" value="${v.id}" onchange="Views.updateVoucherMonitorSelection()"></td>
                    <td>
                      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                        <b class="mono" style="font-size:13.5px;color:var(--accent);cursor:pointer;" onclick="Views.openVoucherMonitorDetail(${v.id})">${esc(v.code)}</b>
                        <button type="button" class="btn btn-ghost btn-sm" style="padding:1px 6px;font-size:10px;" onclick="Views.copyCode('${escJs(credCopy)}')" title="Salin Kredensial">📋</button>
                      </div>
                      <div style="margin-top:4px;">${stBadge}</div>
                      <div class="text-muted" style="font-size:10.5px;margin-top:3px;">
                        ${esc(v.batch_code)}${v.reseller_name ? ` • 🏪 ${esc(v.reseller_name)}` : ''}
                      </div>
                      ${ls === 'disabled' && v.disabled_reason ? `<div style="font-size:10.5px;color:var(--rose);margin-top:2px;">Alasan: ${esc(v.disabled_reason)}</div>` : ''}
                    </td>
                    <td>
                      <div style="font-weight:700;font-size:12.5px;">${esc(v.package_name || v.profile_name)}</div>
                      <div class="mono text-muted" style="font-size:11px;margin-top:2px;">Speed: ${esc(v.eff_rate_limit)} • ${Number(v.shared_users || 1)} dev</div>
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
                        ${v.active_mac ? `<button type="button" class="btn btn-ghost btn-sm" style="padding:0 5px;font-size:10px;" onclick="Views.resetVoucherMac(${v.id}, '${escJs(v.code)}')" title="Reset MAC Binding">🔓</button>` : ''}
                      </div>
                      <div class="text-muted" style="font-size:10.5px;margin-top:2px;">NAS: ${esc(v.router_name || v.active_nas || 'FreeRADIUS')}</div>
                    </td>
                    <td>
                      <div style="font-weight:700;font-size:12px;color:${ls === 'expired' ? 'var(--rose)' : 'var(--text-primary)'};">${fmtRemSeconds(v.remaining_seconds)}</div>
                      <div class="mono text-muted" style="font-size:10.5px;margin-top:2px;">↓ ${fmtBytes(v.tx_bytes)} • ↑ ${fmtBytes(v.rx_bytes)}</div>
                      <div class="text-muted" style="font-size:10px;margin-top:2px;">
                        ${ls === 'online' ? `Login: ${esc(String(v.session_start_at || '-').slice(11, 16))}` : (v.last_stop_at ? `Putus: ${esc(String(v.last_stop_at).slice(0, 16))}` : (v.used_at ? `Mulai: ${esc(String(v.used_at).slice(0, 16))}` : 'Belum dipakai'))}
                        ${Number(v.total_sessions || 0) > 0 ? ` • ${v.total_sessions}x sesi` : ''}
                      </div>
                    </td>
                    <td class="text-right" style="white-space:nowrap;">
                      <div style="display:inline-flex;gap:4px;flex-wrap:nowrap;justify-content:flex-end;align-items:center;">
                        ${ls === 'online' ? `<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" style="color:var(--rose);border-color:rgba(244,63,94,0.35);" onclick="Views.kickVoucherNow(${v.id}, '${escJs(v.code)}')" title="${v.is_live_session ? 'Putus Sesi / CoA Disconnect' : 'Putus / Kembalikan ke Offline'}">⚡ Kick</button>` : ''}
                        ${(ls === 'offline' || ls === 'unused') ? `<button type="button" class="btn btn-emerald btn-sm inv-btn-xs" onclick="Views.connectVoucherNow(${v.id}, '${escJs(v.code)}')" title="Aktifkan &amp; Hubungkan Sesi">▶ Online</button>` : ''}
                        ${ls !== 'disabled' ? `<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.openExtendVoucherModal(${v.id})" title="Perpanjang Waktu / Kuota / Ubah Speed CoA">⏱️ Edit</button>` : ''}
                        ${ls !== 'disabled'
                          ? `<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" style="color:var(--rose);" onclick="Views.openBlockVoucherModal(${v.id}, '${escJs(v.code)}')" title="Blokir / Suspend Voucher">🚫 Blokir</button>`
                          : `<button type="button" class="btn btn-emerald btn-sm inv-btn-xs" onclick="Views.unblockVoucherNow(${v.id}, '${escJs(v.code)}')">♻️ Buka Blokir</button>`}
                        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.openVoucherMonitorDetail(${v.id})" title="Log Sesi &amp; RADIUS">🔍</button>
                        ${ls !== 'online' ? `<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" style="color:var(--rose);" onclick="Views.deleteSingleVoucher(${v.id}, '${escJs(v.code)}')" title="Hapus Permanen">🗑</button>` : ''}
                      </div>
                    </td>
                  </tr>`;
              }).join('') : `<tr><td colspan="5" class="text-center text-muted" style="padding:36px;">Tidak ada voucher pada tab <b>${esc(tabLabel)}</b> &amp; filter ini.</td></tr>`}
            </tbody>
          </table>
        </div>
        ${rowsAll.length > 0 ? `
        <div style="display:flex;justify-content:space-between;align-items:center;padding-top:9px;border-top:1px solid var(--border);margin-top:8px;font-size:11.5px;">
          <div class="text-muted">Menampilkan <b>${vmStartIdx + 1}–${Math.min(vmStartIdx + _vmPageSize, rowsAll.length)}</b> dari <b>${rowsAll.length}</b> voucher</div>
          <div style="display:flex;gap:6px;align-items:center;">
            <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" ${_vmPage <= 1 ? 'disabled' : ''} onclick="Views.goVoucherMonitorPage(${_vmPage - 1})">← Sebelumnya</button>
            <span class="mono" style="font-size:11px;">Hal ${_vmPage} / ${totalPages}</span>
            <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" ${_vmPage >= totalPages ? 'disabled' : ''} onclick="Views.goVoucherMonitorPage(${_vmPage + 1})">Berikutnya →</button>
          </div>
        </div>` : ''}
      </div>
    </div>
  `;
}

function switchVoucherMonitorTab(tab) {
  _vmTab = tab;
  _vmPage = 1;
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) voucher_monitor(vc);
}

function applyVoucherMonitorFilters() {
  _vmPage = 1;
  _vmFilters = {
    q: (document.getElementById('vmQueryInp')?.value || '').trim(),
    router_id: document.getElementById('vmRouterSel')?.value || 'all',
    batch: document.getElementById('vmBatchSel')?.value || 'all',
    package_id: document.getElementById('vmPkgSel')?.value || 'all',
    reseller: document.getElementById('vmResSel')?.value || 'all',
  };
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) voucher_monitor(vc);
}

function resetVoucherMonitorFilters() {
  _vmPage = 1;
  _vmFilters = { router_id: 'all', batch: 'all', package_id: 'all', reseller: 'all', q: '' };
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) voucher_monitor(vc);
}

function changeVoucherMonitorPageSize(val) {
  _vmPageSize = Math.max(10, Number(val || 25));
  _vmPage = 1;
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) voucher_monitor(vc);
}

function goVoucherMonitorPage(page) {
  _vmPage = Math.max(1, Number(page || 1));
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) voucher_monitor(vc);
}

function toggleVoucherMonitorAutoRefresh() {
  _vmAutoRefresh = !_vmAutoRefresh;
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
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
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) voucher_monitor(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function kickVoucherNow(id, code) {
  if (!confirm(`Putus paksa sesi aktif voucher ${code} (CoA Disconnect)?\n\nPelanggan dapat login ulang jika sisa masa aktif masih tersedia.`)) return;
  try {
    const res = await api('voucher_kick', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) voucher_monitor(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function connectVoucherNow(id, code) {
  try {
    const res = await api('voucher_connect', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) voucher_monitor(vc, 'online');
  } catch (err) { toast(err.message, 'error'); }
}

function openBlockVoucherModal(id, code) {
  openModal(`🚫 Blokir Voucher — ${esc(code)}`, `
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
        <button type="submit" class="btn btn-danger">🚫 Blokir &amp; Putus Sekarang</button>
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
      const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
      if (vc) voucher_monitor(vc);
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function unblockVoucherNow(id, code) {
  try {
    const res = await api('voucher_unblock', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) voucher_monitor(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function resetVoucherMac(id, code) {
  if (!confirm(`Reset MAC Address binding untuk voucher ${code}?\n\nBerguna jika user berganti HP atau MAC acak.`)) return;
  try {
    const res = await api('voucher_reset_mac', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) voucher_monitor(vc);
  } catch (err) { toast(err.message, 'error'); }
}

function openExtendVoucherModal(id) {
  const v = _vmRowsCache.find(x => Number(x.id) === Number(id));
  if (!v) return;
  openModal(`⏱️ Perpanjang & Pengaturan Live — ${esc(v.code)}`, `
    <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12px;">
      Paket: <b>${esc(v.package_name || v.profile_name)}</b> • Durasi: <b>${v.validity_hours} Jam</b> • Kuota: <b>${v.quota_mb > 0 ? v.quota_mb + ' MB' : 'Unlimited'}</b> • Exp: <span class="mono">${esc(v.expires_at || '-')}</span>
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
          <span>🔓 Sekaligus Reset MAC Binding perangkat lama</span>
        </label>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">✓ Simpan &amp; Sync RADIUS</button>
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
      const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
      if (vc) voucher_monitor(vc);
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function deleteSingleVoucher(id, code) {
  if (!confirm(`Hapus permanen voucher ${code} dari database & FreeRADIUS?`)) return;
  try {
    const res = await api('voucher_delete', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) voucher_monitor(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function cleanupExpiredVouchers() {
  try {
    const res = await api('voucher_cleanup_expired', { method: 'POST', body: {} });
    toast(res.message, 'success');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) voucher_monitor(vc);
  } catch (err) { toast(err.message, 'error'); }
}

async function openVoucherMonitorDetail(id) {
  try {
    const res = await api('voucher_detail', { params: { id } });
    const v = res.data.voucher || {};
    const sessions = res.data.sessions || [];
    const logs = res.data.auth_logs || [];
    openModal(`🔍 Detail Sesi & Log RADIUS — ${esc(v.code)}`, `
      <div style="padding:11px 13px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12px;">
        <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px;">
          <div><b>${esc(v.code)}</b> • Password: <code class="mono">${esc(v.password)}</code> • Batch: <span class="mono">${esc(v.batch_code)}</span></div>
          <div>Harga: <b class="mono">${fmtRp(v.price)}</b></div>
        </div>
        <div class="text-muted" style="margin-top:4px;">Paket: ${esc(v.package_name || v.profile_name)} • MAC: ${esc(v.used_by_mac || '-')} • Exp: ${esc(v.expires_at || '-')}</div>
      </div>
      <h4 style="margin:6px 0;">Riwayat Sesi Accounting (radacct • ${sessions.length})</h4>
      <div class="table-wrap" style="max-height:220px;overflow:auto;margin-bottom:12px;">
        <table class="data-table" style="font-size:11.5px;">
          <thead><tr><th>Mulai</th><th>Berhenti</th><th>IP / MAC</th><th>Traffic</th><th>Penyebab Putus</th></tr></thead>
          <tbody>
            ${sessions.length ? sessions.map(s => `
              <tr>
                <td class="mono">${esc(s.acctstarttime || '-')}</td>
                <td class="mono">${s.acctstoptime ? esc(s.acctstoptime) : '<span class="badge badge-success">ONLINE</span>'}</td>
                <td class="mono">${esc(s.framedipaddress || '-')}<div class="text-muted">${esc(s.callingstationid || '-')}</div></td>
                <td class="mono">↓ ${fmtBytes(s.acctoutputoctets)} / ↑ ${fmtBytes(s.acctinputoctets)}</td>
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
  changeVoucherMonitorPageSize,
  goVoucherMonitorPage,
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
