/**
 * VizBill — Voucher Online & Offline Monitor + RADIUS/MikroTik Action Center
 */
import { api, fmtRp, esc, escJs, toast, openModal, closeModal, isFinFilterOpen, renderFinFilterToggle, renderFinKpis } from './shared.js?v=11.54';

let _vmTab = 'online';
let _vmChannel = 'all'; // 'all' | 'konsinyasi' | 'reseller' | 'office'
let _vmFilters = { router_id: 'all', batch: 'all', package_id: 'all', reseller: 'all', q: '' };
let _vmPage = 1;
let _vmPageSize = 25;
let _vmRowsCache = [];
let _vmAutoRefresh = true;
let _vmTimer = null;
let _vmMode = 'monitor'; // 'monitor' | 'expired'

function fmtDurationIndo(sec) {
  const s = Math.max(0, Number(sec || 0));
  const d = Math.floor(s / 86400);
  const h = Math.floor((s % 86400) / 3600);
  const m = Math.floor((s % 3600) / 60);
  const parts = [];
  if (d > 0) parts.push(`${d} Hari`);
  if (h > 0) parts.push(`${h} Jam`);
  parts.push(`${m} Mnt`);
  return parts.join(' ');
}

function fmtVcrTs(dt) {
  if (!dt) return '-';
  const p = String(dt).slice(0, 10).split('-');
  if (p.length !== 3) return String(dt);
  const m = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  return `${Number(p[2])} ${m[Math.max(0, Number(p[1]) - 1)] || p[1]} ${p[0]}, ${String(dt).slice(11, 16).replace(':', '.')}`;
}

function fmtShortTs(dt) {
  if (!dt) return '-';
  const p = String(dt).slice(0, 10).split('-');
  if (p.length !== 3) return String(dt);
  const m = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  return `${Number(p[2])} ${m[Math.max(0, Number(p[1]) - 1)] || p[1]}, ${String(dt).slice(11, 16).replace(':', '.')}`;
}

function fmtUptimeFromStart(dt) {
  if (!dt) return '-';
  const ts = new Date(String(dt).replace(' ', 'T')).getTime();
  if (!ts || Number.isNaN(ts)) return '-';
  const sec = Math.max(0, Math.floor((Date.now() - ts) / 1000));
  const d = Math.floor(sec / 86400);
  const h = Math.floor((sec % 86400) / 3600);
  const m = Math.floor((sec % 3600) / 60);
  const ss = sec % 60;
  if (d > 0) return `${d}d ${h}j ${m}m`;
  if (h > 0) return `${h}j ${m}m`;
  return `${m}m ${ss}d`;
}

function fmtBytes(b) {
  const n = Number(b || 0);
  if (n <= 0) return '0 B';
  if (n >= 1073741824) return (n / 1073741824).toFixed(1) + ' GB';
  if (n >= 1048576) return (n / 1048576).toFixed(1) + ' MB';
  if (n >= 1024) return (n / 1024).toFixed(1) + ' KB';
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

async function voucher_expired(el) {
  _vmMode = 'expired';
  _vmTab = 'expired';
  return voucher_monitor(el, 'expired', true);
}

export async function voucher_monitor(el, forcedTab = null, isExpiredRoute = false) {
  if (isExpiredRoute) {
    _vmMode = 'expired';
    _vmTab = 'expired';
  } else if (forcedTab) {
    _vmMode = forcedTab === 'expired' ? 'expired' : 'monitor';
    _vmTab = forcedTab;
  } else if (window.App?.state?.route === 'voucher_expired') {
    _vmMode = 'expired';
    _vmTab = 'expired';
  } else {
    _vmMode = 'monitor';
    if (_vmTab === 'expired') _vmTab = 'online';
  }

  const res = await api('voucher_monitor', {
    params: {
      tab: _vmTab,
      channel: _vmChannel,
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
  const chCnt = d.channel_counts || {};
  const expSt = d.expired_stats || {};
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
    const oc = Number(d.global_online_count ?? s.online_count ?? 0);
    sbBadge.textContent = oc > 0 ? `${oc} ON` : '0';
    sbBadge.style.display = oc > 0 ? 'inline-flex' : 'none';
  }

  clearMonitorTimer();
  if (_vmAutoRefresh && _vmMode === 'monitor') {
    _vmTimer = setInterval(() => {
      if (window.App?.state?.route === 'voucher_monitor') {
        const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
        if (vc && !document.getElementById('activeModalBackdrop')) {
          voucher_monitor(vc);
        }
      } else {
        clearMonitorTimer();
      }
    }, 30000);
  }

  const activeVmCnt = [
    _vmFilters.router_id !== 'all',
    _vmFilters.batch !== 'all',
    _vmFilters.package_id !== 'all',
    _vmFilters.reseller !== 'all',
  ].filter(Boolean).length;
  const hasFilter = activeVmCnt > 0 || Boolean(_vmFilters.q);
  const vmFilterOpen = isFinFilterOpen('vm');

  const channelTabsHtml = `
    <div class="ex-ch-tabs">
      <button type="button" class="ex-ch-pill ${_vmChannel === 'all' ? 'is-active' : ''}" onclick="Views.switchVoucherMonitorChannel('all')"><span>Semua Voucher</span><span class="ex-ch-cnt">${Number(chCnt.all ?? rowsAll.length)}</span></button>
      <button type="button" class="ex-ch-pill ${_vmChannel === 'konsinyasi' ? 'is-active' : ''}" onclick="Views.switchVoucherMonitorChannel('konsinyasi')"><span>Konsinyasi</span><span class="ex-ch-cnt">${Number(chCnt.konsinyasi ?? 0)}</span></button>
      <button type="button" class="ex-ch-pill ${_vmChannel === 'reseller' ? 'is-active' : ''}" onclick="Views.switchVoucherMonitorChannel('reseller')"><span>Dijual Reseller</span><span class="ex-ch-cnt">${Number(chCnt.reseller ?? 0)}</span></button>
      <button type="button" class="ex-ch-pill ${_vmChannel === 'office' ? 'is-active' : ''}" onclick="Views.switchVoucherMonitorChannel('office')"><span>Dijual Kantor</span><span class="ex-ch-cnt">${Number(chCnt.office ?? 0)}</span></button>
    </div>
  `;

  const filterPanelHtml = `
    <div id="vmFilterPanel" class="fin-filter-panel ${vmFilterOpen ? '' : 'is-hidden'}" style="margin-bottom:12px;">
      <div class="fin-filter-grid">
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
        ${hasFilter ? '<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetVoucherMonitorFilters()">↺ Reset</button>' : ''}
      </div>
    </div>
  `;

  if (_vmMode === 'expired') {
    el.innerHTML = `
      <div class="fin-page">
        ${channelTabsHtml}
        <div class="ex-kpi-row ex-kpi-4">
          <div class="ex-kpi-card is-active" style="--ex-accent:#e11d48;">
            <div>
              <div class="ex-kpi-lbl">TOTAL EXPIRED</div>
              <div class="ex-kpi-val" style="color:var(--rose);">${Number(expSt.total_expired ?? rowsAll.length)} <span style="font-size:11px;font-weight:700;" class="text-muted">Voucher</span></div>
              <div class="ex-kpi-sub">Masa aktif selesai</div>
            </div>
            <div class="ex-kpi-ico">⏰</div>
          </div>
          <div class="ex-kpi-card" style="--ex-accent:#4f46e5;">
            <div>
              <div class="ex-kpi-lbl">DURASI ONLINE</div>
              <div class="ex-kpi-val">${esc(fmtDurationIndo(expSt.total_duration_seconds || 0))}</div>
              <div class="ex-kpi-sub">Akumulasi sesi radacct</div>
            </div>
            <div class="ex-kpi-ico">⌛</div>
          </div>
          <div class="ex-kpi-card" style="--ex-accent:#0284c7;">
            <div>
              <div class="ex-kpi-lbl">KUOTA TERPAKAI</div>
              <div class="ex-kpi-val" style="color:#0284c7;">${fmtBytes(expSt.total_bytes || 0)} <span style="font-size:10.5px;font-weight:700;" class="text-muted">↓${fmtBytes(expSt.total_tx_bytes || 0)} ↑${fmtBytes(expSt.total_rx_bytes || 0)}</span></div>
              <div class="ex-kpi-sub">Traffic terakumulasi</div>
            </div>
            <div class="ex-kpi-ico">⇅</div>
          </div>
          <div class="ex-kpi-card" style="--ex-accent:#10b981;">
            <div>
              <div class="ex-kpi-lbl">OMSET SELESAI</div>
              <div class="ex-kpi-val" style="color:var(--emerald);">${fmtRp(expSt.total_revenue || 0)}</div>
              <div class="ex-kpi-sub">Nilai voucher expired</div>
            </div>
            <div class="ex-kpi-ico">💵</div>
          </div>
        </div>

        <div class="ex-filter-bar">
          <div class="ex-search-wrap">
            <span class="ex-search-ico">🔍</span>
            <input id="vmQueryInp" class="input" value="${esc(_vmFilters.q)}" placeholder="Cari kode, user, password, profil, reseller, area, pembeli..." onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyVoucherMonitorFilters();}">
          </div>
          ${renderFinFilterToggle('vm', 'vmFilterPanel', 'vmFilterToggleBtn', 'vmQuickResetBtn', activeVmCnt, 'Views.resetVoucherMonitorFilters()')}
          <button type="button" class="btn btn-danger btn-sm" onclick="Views.cleanupExpiredVouchers()">🗑 Bersihkan</button>
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.exportVoucherMonitorCsv('expired')">📊 Excel</button>
          <button type="button" class="btn btn-ghost btn-sm" ${rowsAll.length ? '' : 'disabled'} onclick="Views.printMonitorVouchers()">🖨 Print</button>
          <button type="button" class="btn btn-sm" style="background:#0f172a;color:#fff;" onclick="Views.applyVoucherMonitorFilters()">⟳ Refresh</button>
        </div>

        ${filterPanelHtml}

        <div class="card inv-surface-card">
          <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px;">
            <div id="vmBatchBar" style="display:none;align-items:center;gap:6px;flex-wrap:wrap;padding:5px 9px;border-radius:8px;background:var(--bg-elevated);border:1px solid var(--border);">
              <span class="mono" style="font-size:11px;font-weight:700;"><span id="vmSelCnt">0</span> dipilih:</span>
              <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.printMonitorVouchers()">🖨 Print</button>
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
                  <th style="width:28px;"><input type="checkbox" id="vmChkAll" onchange="Views.toggleSelectAllMonitorVouchers(this.checked)"></th>
                  <th>#</th>
                  <th>KODE / USER</th>
                  <th>PASSWORD</th>
                  <th>PROFIL</th>
                  <th>PEMILIK / AREA</th>
                  <th>TERPAKAI SEJAK</th>
                  <th>WAKTU HABIS</th>
                  <th>PENGGUNAAN</th>
                  <th class="text-right">AKSI</th>
                </tr>
              </thead>
              <tbody>
                ${rows.length ? rows.map((v, idx) => {
                  const durMax = v.validity_hours ? `${v.validity_hours}h` : '-';
                  const chBadge = v.channel_group === 'konsinyasi'
                    ? '<span class="badge badge-info inv-tag-xs">🤝 Konsinyasi</span>'
                    : (v.channel_group === 'reseller' ? '<span class="badge badge-purple inv-tag-xs">🏪 Dijual Reseller</span>' : '<span class="badge badge-muted inv-tag-xs">🏢 Dijual Kantor</span>');
                  return `
                    <tr>
                      <td><input type="checkbox" class="vm-row-chk" value="${v.id}" onchange="Views.updateVoucherMonitorSelection()"></td>
                      <td class="mono text-muted">${vmStartIdx + idx + 1}</td>
                      <td>
                        <div style="display:flex;align-items:center;gap:5px;flex-wrap:wrap;">
                          <span class="badge badge-muted mono" style="font-size:12px;font-weight:800;cursor:pointer;" onclick="Views.copyCode('${escJs(v.code)}')">${esc(v.code)} 📋</span>
                          <span class="badge badge-warning inv-tag-xs">${Number(v.price || 0) > 0 ? '💰 Berbayar' : '🎁 Gratis'}</span>
                        </div>
                      </td>
                      <td class="mono" style="font-size:12px;">${esc(v.password || v.code)}</td>
                      <td>
                        <div style="font-weight:700;font-size:12px;">${esc(v.package_name || v.profile_name)}</div>
                        <div class="text-muted mono" style="font-size:10.5px;">Durasi: ${durMax} • <span style="color:var(--emerald);font-weight:700;">${fmtRp(v.price)}</span></div>
                      </td>
                      <td>
                        <div style="display:flex;align-items:center;gap:4px;flex-wrap:wrap;">
                          <b style="font-size:12px;">${esc(v.reseller_name || 'Kantor / System')}</b>
                          ${chBadge}
                        </div>
                        <div style="display:flex;gap:4px;flex-wrap:wrap;margin-top:2px;">
                          ${v.reseller_name ? `<span class="badge badge-warning inv-tag-xs">${esc(v.reseller_name)}</span>` : ''}
                          ${v.reseller_area ? `<span class="badge badge-success inv-tag-xs">📍 ${esc(v.reseller_area)}</span>` : ''}
                        </div>
                      </td>
                      <td class="mono" style="font-size:11.5px;white-space:nowrap;">${esc(fmtVcrTs(v.used_at || v.session_start_at))}</td>
                      <td>
                        <div class="mono" style="font-size:11.5px;color:var(--rose);font-weight:700;white-space:nowrap;">${esc(fmtVcrTs(v.expires_at || v.last_stop_at))}</div>
                        ${(!v.expires_at && !v.last_stop_at) ? '<span class="badge badge-danger inv-tag-xs" style="margin-top:2px;">Status Expired</span>' : ''}
                        ${v.terminate_cause ? `<span class="badge badge-danger inv-tag-xs" style="margin-top:2px;">${esc(v.terminate_cause)}</span>` : ''}
                      </td>
                      <td>
                        <div class="mono" style="font-size:11.5px;font-weight:700;">${esc(fmtDurationIndo(v.sess_seconds || 0))} <span class="text-muted">/ ${durMax}</span></div>
                        <div class="mono text-muted" style="font-size:10.5px;">↓ ${fmtBytes(v.tx_bytes)} • ↑ ${fmtBytes(v.rx_bytes)}</div>
                      </td>
                      <td class="text-right" style="white-space:nowrap;">
                        <div style="display:inline-flex;gap:4px;">
                          <button type="button" class="btn btn-emerald btn-sm inv-btn-xs" onclick="Views.openExtendVoucherModal(${v.id})">🔄 Perpanjang</button>
                          <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.openVoucherMonitorDetail(${v.id})">👁 Detail</button>
                          <button type="button" class="btn btn-danger btn-sm inv-btn-xs" onclick="Views.deleteSingleVoucher(${v.id}, '${escJs(v.code)}')">🗑</button>
                        </div>
                      </td>
                    </tr>`;
                }).join('') : '<tr><td colspan="10" class="text-center text-muted" style="padding:36px;">Tidak ada voucher expired pada filter ini.</td></tr>'}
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
    return;
  }

  el.innerHTML = `
    <div class="fin-page">
      ${alerts.length ? `
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:8px;margin-bottom:10px;">
        ${alerts.map(a => `
          <div class="ex-alert-box" style="border-color:${a.level === 'danger' ? 'rgba(244,63,94,0.35)' : 'rgba(245,158,11,0.4)'};">
            <div>
              <b style="font-size:12px;color:${a.level === 'danger' ? 'var(--rose)' : '#b45309'};">${esc(a.title)}</b>
              <div class="text-secondary" style="font-size:11px;">${esc(a.detail)}</div>
            </div>
            ${a.action === 'cleanup_expired'
              ? `<button type="button" class="btn btn-danger btn-sm inv-btn-xs" onclick="Views.cleanupExpiredVouchers()">${esc(a.cta)}</button>`
              : `<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.switchVoucherMonitorTab('disabled')">${esc(a.cta)}</button>`}
          </div>
        `).join('')}
      </div>` : ''}

      ${channelTabsHtml}

      <div class="ex-kpi-row ex-kpi-5">
        <div class="ex-kpi-card ${_vmTab === 'online' ? 'is-active' : ''}" style="--ex-accent:#10b981;" onclick="Views.switchVoucherMonitorTab('online')">
          <div>
            <div class="ex-kpi-lbl">ONLINE</div>
            <div class="ex-kpi-val" style="color:var(--emerald);">${Number(s.online_count || 0)} <span style="font-size:12px;color:var(--emerald);">●</span></div>
            <div class="ex-kpi-sub">RADIUS live: ${Number(s.online_live_radius || 0)}</div>
          </div>
          <div class="ex-kpi-ico">⚡</div>
        </div>
        <div class="ex-kpi-card ${_vmTab === 'offline' ? 'is-active' : ''}" style="--ex-accent:#6366f1;" onclick="Views.switchVoucherMonitorTab('offline')">
          <div>
            <div class="ex-kpi-lbl">OFFLINE</div>
            <div class="ex-kpi-val">${Number(s.offline_count || 0)} <span style="font-size:11px;font-weight:700;" class="text-muted">Terputus</span></div>
            <div class="ex-kpi-sub">Jeda / tidak tersambung</div>
          </div>
          <div class="ex-kpi-ico">🕒</div>
        </div>
        <div class="ex-kpi-card ${_vmTab === 'all' ? 'is-active' : ''}" style="--ex-accent:#64748b;" onclick="Views.switchVoucherMonitorTab('all')">
          <div>
            <div class="ex-kpi-lbl">TOTAL SESI</div>
            <div class="ex-kpi-val">${Number(s.online_count || 0) + Number(s.offline_count || 0)} <span style="font-size:11px;font-weight:700;" class="text-muted">Tercatat</span></div>
            <div class="ex-kpi-sub">${Number(s.disabled_count || 0)} diblokir · ${Number(s.expired_count || 0)} exp</div>
          </div>
          <div class="ex-kpi-ico">🎫</div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#0284c7;">
          <div>
            <div class="ex-kpi-lbl">TOTAL UNDUHAN</div>
            <div class="ex-kpi-val" style="color:#0284c7;">↓ ${fmtBytes(s.total_tx_bytes || 0)}</div>
            <div class="ex-kpi-sub">Download terakumulasi</div>
          </div>
          <div class="ex-kpi-ico">⬇</div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#d97706;">
          <div>
            <div class="ex-kpi-lbl">TOTAL UNGGAHAN</div>
            <div class="ex-kpi-val" style="color:#d97706;">↑ ${fmtBytes(s.total_rx_bytes || 0)}</div>
            <div class="ex-kpi-sub">Upload terakumulasi</div>
          </div>
          <div class="ex-kpi-ico">⬆</div>
        </div>
      </div>

      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:10px;">
        <button type="button" class="btn ${_vmTab === 'online' ? 'btn-emerald' : 'btn-ghost'} btn-sm" style="border-radius:99px;" onclick="Views.switchVoucherMonitorTab('online')">● Voucher Online <span class="badge inv-tag-xs" style="margin-left:4px;${_vmTab === 'online' ? 'background:rgba(255,255,255,0.22);color:#fff;border-color:transparent;' : 'background:rgba(16,185,129,0.14);color:#047857;'}">${cnt.online ?? 0}</span></button>
        <button type="button" class="btn ${_vmTab === 'offline' ? 'btn-danger' : 'btn-ghost'} btn-sm" style="border-radius:99px;" onclick="Views.switchVoucherMonitorTab('offline')">● Voucher Offline <span class="badge ${_vmTab === 'offline' ? '' : 'badge-danger'} inv-tag-xs" style="margin-left:4px;${_vmTab === 'offline' ? 'background:rgba(255,255,255,0.22);color:#fff;border-color:transparent;' : ''}">${cnt.offline ?? 0}</span></button>
        ${(cnt.disabled || 0) > 0 ? `<button type="button" class="btn ${_vmTab === 'disabled' ? 'btn-primary' : 'btn-ghost'} btn-sm" style="border-radius:99px;" onclick="Views.switchVoucherMonitorTab('disabled')">🚫 Diblokir (${cnt.disabled})</button>` : ''}
      </div>

      <div class="ex-filter-bar">
        <div class="ex-search-wrap">
          <span class="ex-search-ico">🔍</span>
          <input id="vmQueryInp" class="input" value="${esc(_vmFilters.q)}" placeholder="Cari kode, user, IP, MAC, reseller, area, pembeli..." onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyVoucherMonitorFilters();}">
        </div>
        ${renderFinFilterToggle('vm', 'vmFilterPanel', 'vmFilterToggleBtn', 'vmQuickResetBtn', activeVmCnt, 'Views.resetVoucherMonitorFilters()')}
        <button type="button" class="btn btn-ghost btn-sm" onclick="Views.exportVoucherMonitorCsv('monitor')">📊 Excel</button>
        <button type="button" class="btn btn-ghost btn-sm" ${rowsAll.length ? '' : 'disabled'} onclick="Views.printMonitorVouchers()">🖨 Print</button>
        <button type="button" class="btn ${_vmAutoRefresh ? 'btn-emerald' : 'btn-ghost'} btn-sm" onclick="Views.toggleVoucherMonitorAutoRefresh()">${_vmAutoRefresh ? '● 30s' : '⏸ Auto'}</button>
        <button type="button" class="btn btn-sm" style="background:#0f172a;color:#fff;" onclick="Views.applyVoucherMonitorFilters()">⟳ Refresh</button>
      </div>

      ${filterPanelHtml}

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
                ${rows.length ? '<th style="width:28px;"><input type="checkbox" id="vmChkAll" onchange="Views.toggleSelectAllMonitorVouchers(this.checked)"></th>' : ''}
                <th>#</th>
                <th>KODE / USER</th>
                <th>PROFIL PAKET</th>
                <th>PEMILIK / AREA</th>
                <th>IP / MAC ADDRESS</th>
                <th>UPTIME &amp; LOGIN</th>
                <th>TRAFFIC</th>
                <th class="text-right">AKSI</th>
              </tr>
            </thead>
            <tbody>
              ${rows.length ? rows.map((v, idx) => {
                const ls = v.live_state;
                const isSep = v.user_mode === 'separate' && v.password && v.password !== v.code;
                const credCopy = isSep ? `User: ${v.code} | Pass: ${v.password}` : String(v.code || '');
                const durShort = v.validity_hours ? (v.validity_hours >= 24 && v.validity_hours % 24 === 0 ? `${v.validity_hours / 24}d` : `${v.validity_hours}h`) : '-';
                const chBadge = v.channel_group === 'konsinyasi'
                  ? '<span class="badge badge-info inv-tag-xs">🤝 Konsinyasi</span>'
                  : (v.channel_group === 'reseller' ? '<span class="badge badge-purple inv-tag-xs">🏪 Dijual Reseller</span>' : '<span class="badge badge-muted inv-tag-xs">🏢 Dijual Kantor</span>');
                return `
                  <tr>
                    <td><input type="checkbox" class="vm-row-chk" value="${v.id}" onchange="Views.updateVoucherMonitorSelection()"></td>
                    <td class="mono text-muted">${vmStartIdx + idx + 1}</td>
                    <td>
                      <span class="badge badge-muted mono" style="font-size:12px;font-weight:800;cursor:pointer;" onclick="Views.copyCode('${escJs(credCopy)}')" title="Salin Kredensial">${esc(v.code)} 📋</span>
                    </td>
                    <td>
                      <span class="badge badge-info inv-tag-xs">${esc(v.package_name || v.profile_name)}</span>
                      <div class="text-muted mono" style="font-size:10.5px;margin-top:3px;">Durasi: ${durShort} <span style="color:var(--emerald);font-weight:700;">${fmtRp(v.price)}</span></div>
                    </td>
                    <td>
                      <div style="display:flex;align-items:center;gap:4px;flex-wrap:wrap;">
                        <b style="font-size:12px;">${esc(v.reseller_name || 'Kantor / System')}</b>
                        ${chBadge}
                      </div>
                      <div style="display:flex;gap:4px;flex-wrap:wrap;margin-top:2px;">
                        ${v.reseller_name ? `<span class="badge badge-warning inv-tag-xs">${esc(v.reseller_name)}</span>` : ''}
                        ${v.reseller_area ? `<span class="badge badge-success inv-tag-xs">📍 ${esc(v.reseller_area)}</span>` : ''}
                      </div>
                    </td>
                    <td>
                      <div class="mono" style="font-size:12px;font-weight:700;">${esc(v.active_ip || '-')}</div>
                      <div class="mono text-muted" style="font-size:10.5px;">${esc(v.active_mac || '-')}</div>
                    </td>
                    <td>
                      <div class="mono" style="font-size:11.5px;font-weight:700;color:${ls === 'online' ? 'var(--emerald)' : 'var(--rose)'};">${ls === 'online' ? `● ${fmtUptimeFromStart(v.session_start_at)}` : '○ Terputus'}</div>
                      <div class="text-muted mono" style="font-size:10.5px;">${esc(fmtShortTs(v.session_start_at || v.last_stop_at))}</div>
                    </td>
                    <td>
                      <div class="mono" style="font-size:11px;color:#0284c7;font-weight:700;">↓ ${fmtBytes(v.tx_bytes)}</div>
                      <div class="mono" style="font-size:11px;color:#d97706;font-weight:700;">↑ ${fmtBytes(v.rx_bytes)}</div>
                    </td>
                    <td class="text-right" style="white-space:nowrap;">
                      <div style="display:inline-flex;gap:4px;flex-wrap:nowrap;justify-content:flex-end;align-items:center;">
                        ${ls === 'online'
                          ? `<button type="button" class="btn btn-danger btn-sm inv-btn-xs" onclick="Views.kickVoucherNow(${v.id}, '${escJs(v.code)}')">⚡ Kick</button>`
                          : `<button type="button" class="btn btn-emerald btn-sm inv-btn-xs" onclick="Views.connectVoucherNow(${v.id}, '${escJs(v.code)}')">▶ Online</button>`}
                        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.openVoucherMonitorDetail(${v.id})">👁 Detail</button>
                        ${ls !== 'disabled'
                          ? `<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" style="color:#b45309;border-color:rgba(217,119,6,0.35);" onclick="Views.openBlockVoucherModal(${v.id}, '${escJs(v.code)}')">Disable</button>`
                          : `<button type="button" class="btn btn-emerald btn-sm inv-btn-xs" onclick="Views.unblockVoucherNow(${v.id}, '${escJs(v.code)}')">Enable</button>`}
                      </div>
                    </td>
                  </tr>`;
              }).join('') : `<tr><td colspan="9" class="text-center text-muted" style="padding:36px;">Tidak ada voucher pada tab <b>${esc(tabLabel)}</b> &amp; filter ini.</td></tr>`}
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

function switchVoucherMonitorChannel(ch) {
  _vmChannel = ch || 'all';
  _vmPage = 1;
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) voucher_monitor(vc, _vmTab, _vmMode === 'expired');
}

function exportVoucherMonitorCsv(kind) {
  const hdr = ['Kode,Profil,Harga,Pemilik,Kanal,Area,IP,MAC,Download,Upload,Waktu Mulai'];
  const rows = (_vmRowsCache || []).map(v => [
    v.code, `"${String(v.package_name || v.profile_name || '').replace(/"/g, '""')}"`, v.price || 0,
    `"${String(v.reseller_name || 'Kantor').replace(/"/g, '""')}"`, v.channel_group || '',
    `"${String(v.reseller_area || '').replace(/"/g, '""')}"`, v.active_ip || '', v.active_mac || '',
    v.tx_bytes || 0, v.rx_bytes || 0, v.session_start_at || v.created_at || '',
  ].join(','));
  const blob = new Blob(['\uFEFF' + hdr.concat(rows).join('\n')], { type: 'text/csv;charset=utf-8;' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = `voucher-${kind}-${new Date().toISOString().slice(0, 10)}.csv`;
  a.click();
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
    ..._vmFilters,
    q: (document.getElementById('vmQueryInp')?.value || '').trim(),
    router_id: document.getElementById('vmRouterSel')?.value || 'all',
    batch: document.getElementById('vmBatchSel')?.value || 'all',
    package_id: document.getElementById('vmPkgSel')?.value || 'all',
    reseller: document.getElementById('vmResSel')?.value || 'all',
  };
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) voucher_monitor(vc, _vmTab, _vmMode === 'expired');
}

function resetVoucherMonitorFilters() {
  _vmPage = 1;
  _vmChannel = 'all';
  _vmFilters = { router_id: 'all', batch: 'all', package_id: 'all', reseller: 'all', q: '' };
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) voucher_monitor(vc, _vmTab, _vmMode === 'expired');
}

function printMonitorVouchers() {
  const checkedIds = [...document.querySelectorAll('.vm-row-chk:checked')].map(cb => Number(cb.value)).filter(n => n > 0);
  const ids = (checkedIds.length > 0 ? checkedIds : (_vmRowsCache || []).map(v => Number(v.id)).filter(n => n > 0)).slice(0, 500);
  if (!ids.length) {
    toast('Belum ada voucher pada daftar saat ini untuk dicetak.', 'info');
    return;
  }
  window.open(`print.php?type=vouchers&ids=${encodeURIComponent(ids.join(','))}&cols=3`, '_blank');
}

function changeVoucherMonitorPageSize(val) {
  _vmPageSize = Math.max(10, Number(val || 25));
  _vmPage = 1;
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) voucher_monitor(vc, _vmTab, _vmMode === 'expired');
}

function goVoucherMonitorPage(page) {
  _vmPage = Math.max(1, Number(page || 1));
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) voucher_monitor(vc, _vmTab, _vmMode === 'expired');
}

function toggleVoucherMonitorAutoRefresh() {
  _vmAutoRefresh = !_vmAutoRefresh;
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) voucher_monitor(vc, _vmTab, _vmMode === 'expired');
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
    if (vc) voucher_monitor(vc, _vmTab, _vmMode === 'expired');
  } catch (err) { toast(err.message, 'error'); }
}

async function kickVoucherNow(id, code) {
  if (!confirm(`Putus paksa sesi aktif voucher ${code} (CoA Disconnect)?\n\nPelanggan dapat login ulang jika sisa masa aktif masih tersedia.`)) return;
  try {
    const res = await api('voucher_kick', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) voucher_monitor(vc, _vmTab, _vmMode === 'expired');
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
      if (vc) voucher_monitor(vc, _vmTab, _vmMode === 'expired');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function unblockVoucherNow(id, code) {
  try {
    const res = await api('voucher_unblock', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) voucher_monitor(vc, _vmTab, _vmMode === 'expired');
  } catch (err) { toast(err.message, 'error'); }
}

async function resetVoucherMac(id, code) {
  if (!confirm(`Reset MAC Address binding untuk voucher ${code}?\n\nBerguna jika user berganti HP atau MAC acak.`)) return;
  try {
    const res = await api('voucher_reset_mac', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) voucher_monitor(vc, _vmTab, _vmMode === 'expired');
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
      if (vc) voucher_monitor(vc, _vmTab, _vmMode === 'expired');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function deleteSingleVoucher(id, code) {
  if (!confirm(`Hapus permanen voucher ${code} dari database & FreeRADIUS?`)) return;
  try {
    const res = await api('voucher_delete', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) voucher_monitor(vc, _vmTab, _vmMode === 'expired');
  } catch (err) { toast(err.message, 'error'); }
}

async function cleanupExpiredVouchers() {
  try {
    const res = await api('voucher_cleanup_expired', { method: 'POST', body: {} });
    toast(res.message, 'success');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) voucher_monitor(vc, _vmTab, _vmMode === 'expired');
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
  voucher_expired,
  switchVoucherMonitorChannel,
  exportVoucherMonitorCsv,
  printMonitorVouchers,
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
