import { api, fmtRp, esc, escJs, statusBadge, opticalBadge, toast, openModal, closeModal, openDrawer, closeDrawer, navigate, state, isFinFilterOpen, renderFinFilterToggle, renderFinKpis, showProfileSyncResultModal } from './shared.js?v=12.67';

// =========================================================================
// 8. HOTSPOT & VOUCHER GENERATOR (SMART MIKHMON-CLASS ENGINE)
// =========================================================================
let _voucherTab = 'list';
let _voucherChannel = 'all'; // 'all' | 'konsinyasi' | 'reseller' | 'office'
let _voucherBillMode = 'all'; // 'all' | 'kasbon' | 'konsinyasi_unpaid'
let _voucherFilter = { batch: 'all', status: 'all', reseller: 'all', package_id: 'all', q: '' };
let _vcrPage = 1;
let _vcrPageSize = 25;
let _voucherResellersCache = [];
let _vcrFreeSubTab = 'free'; // 'free' | 'ont' | 'expired'
let _vcrFreeChip = 'all'; // 'all' | 'unused' | 'in_use' | 'online' | 'offline' | 'expired'
let _vcrFreeQ = '';
let _vcrRowsCache = [];
let _vcrFreeAllCache = [];
let _vcrFreeOntCache = [];
let _vcrRouteMode = 'vouchers';

function fmtVcrDate(dt) {
  if (!dt) return '-';
  const p = String(dt).slice(0, 10).split('-');
  if (p.length !== 3) return String(dt);
  const m = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  return `${Number(p[2])} ${m[Math.max(0, Number(p[1]) - 1)] || p[1]} ${p[0]}, ${String(dt).slice(11, 16)}`;
}

function fmtVoucherDuration(hours) {
  const h = Number(hours || 0);
  if (h <= 0) return '-';
  if (h % 720 === 0) return `${h / 720} Bulan`;
  if (h % 24 === 0) return `${h / 24} Hari`;
  return `${h} Jam`;
}

function fmtVoucherQuota(mb) {
  const m = Number(mb || 0);
  if (m <= 0) return 'Unlimited';
  if (m >= 1024) {
    const gb = m / 1024;
    return `${Number.isInteger(gb) ? gb : gb.toFixed(1)} GB`;
  }
  return `${m} MB`;
}

function fmtVoucherUsage(v) {
  if (!v || (v.status === 'unused' && !v.used_at)) return '-';
  const durShort = v.validity_hours ? `${v.validity_hours}h` : '-';
  const sec = Math.max(0, Number(v.used_seconds || 0));
  if (sec <= 0) return `0 mnt / ${durShort}`;
  const mins = Math.floor(sec / 60);
  if (mins < 60) return `${mins} mnt / ${durShort}`;
  const hrs = Math.floor(mins / 60);
  const remM = mins % 60;
  return `${hrs}j ${remM}m / ${durShort}`;
}

let _vcrPageRowsCache = [];
let _vcrOutsideMenuBound = false;
function bindVcrOutsideMenuCloser() {
  if (_vcrOutsideMenuBound || typeof document === 'undefined' || !document.addEventListener) return;
  _vcrOutsideMenuBound = true;
  document.addEventListener('click', (e) => {
    if (!e?.target?.closest || !e.target.closest('.ex-act-dropdown')) {
      document.querySelectorAll('.ex-act-dropdown.open').forEach(d => d.classList.remove('open', 'open-up'));
    }
  });
}

function toggleVcrActionMenu(btn) {
  const dd = btn?.closest?.('.ex-act-dropdown');
  if (!dd) return;
  const wasOpen = dd.classList.contains('open');
  document.querySelectorAll('.ex-act-dropdown.open').forEach(d => d.classList.remove('open', 'open-up'));
  if (wasOpen) return;
  dd.classList.remove('open-up');
  dd.classList.add('open');
  try {
    const tr = dd.closest('tr');
    const tbody = tr?.parentElement;
    if (tbody && tbody.children && tr) {
      const idx = Array.prototype.indexOf.call(tbody.children, tr);
      if (tbody.children.length >= 3 && idx >= tbody.children.length - 2) {
        dd.classList.add('open-up');
      }
    }
  } catch (_) {}
}

async function vouchers(el, overrideFilter = null) {
  _vcrRouteMode = 'vouchers';
  if (overrideFilter && typeof overrideFilter === 'object') {
    _voucherFilter = { ..._voucherFilter, ...overrideFilter };
  }
  const params = {};
  if (_voucherFilter.batch && _voucherFilter.batch !== 'all') params.batch = _voucherFilter.batch;
  if (_voucherFilter.status && _voucherFilter.status !== 'all') params.status = _voucherFilter.status;
  if (_voucherFilter.reseller && _voucherFilter.reseller !== 'all') params.reseller = _voucherFilter.reseller;
  if (_voucherFilter.package_id && _voucherFilter.package_id !== 'all') params.package_id = _voucherFilter.package_id;
  if (_voucherChannel && _voucherChannel !== 'all') params.channel = _voucherChannel;
  if (_voucherFilter.q) params.q = _voucherFilter.q;

  bindVcrOutsideMenuCloser();
  const res = await api('vouchers', { params });
  let items = res.data.items || [];
  if (_voucherBillMode === 'kasbon') {
    items = items.filter(v => Number(v.is_kasbon || 0) === 1 && String(v.kasbon_status || '') !== 'paid');
  } else if (_voucherBillMode === 'konsinyasi_unpaid') {
    items = items.filter(v => String(v.reseller_pay_method || '').toLowerCase() === 'konsinyasi' && String(v.kasbon_status || '') !== 'paid');
  }
  _vcrRowsCache = items;

  const totalMatching = Number(res.data.total_matching ?? items.length);
  const st = res.data.stats || {};
  const chSt = res.data.channel_stats || st;
  const chCnt = res.data.channel_counts || {};
  const billAl = res.data.bill_alerts || {};
  const batches = res.data.batches || [];
  const resellers = res.data.resellers || [];
  const profiles = res.data.profiles || [];
  const kasbonBatches = res.data.kasbon_batches || [];
  const openResellerBills = res.data.open_reseller_bills || [];
  _voucherResellersCache = resellers;
  window._voucherResellerAgentsCache = res.data.reseller_agents || [];
  window._voucherProfilesCache = profiles;
  window._vcrOpenBillsCache = openResellerBills;

  const batchCodesInKasbon = new Set(kasbonBatches.map(k => String(k.batch_code || '')).filter(Boolean));
  const standaloneBills = openResellerBills.filter(ob => !ob.batch_code || !batchCodesInKasbon.has(String(ob.batch_code)));
  const totalOpenBatchBills = kasbonBatches.filter(k => k.kasbon_status !== 'paid').length + standaloneBills.length;

  const unpaidKasbonCnt = Number(billAl.kasbon_cnt ?? kasbonBatches.filter(k => k.kasbon_status === 'unpaid').length);
  const unpaidKasbonSum = Number(billAl.kasbon_amt ?? kasbonBatches.filter(k => k.kasbon_status === 'unpaid').reduce((s, k) => s + Number(k.net_billable ?? k.total_amount ?? 0), 0));
  const unpaidKonsCnt = Number(billAl.konsinyasi_cnt || 0);
  const unpaidKonsSum = Number(billAl.konsinyasi_amt || 0);

  const chLabelMap = { all: 'Semua kanal voucher', konsinyasi: 'Kanal: Konsinyasi', reseller: 'Kanal: Dijual Reseller', office: 'Kanal: Dijual Kantor' };
  const activeChLabel = chLabelMap[_voucherChannel] || 'Semua kanal voucher';
  const soldRev = Number(chSt.sold_revenue || 0);
  const potRev = Number(chSt.potential_revenue || 0);
  const totalVcrAll = Math.max(0, Number(chSt.total ?? items.length));
  const unusedCnt = Number(chSt.unused_cnt || 0);
  const activeCnt = Number(chSt.active_cnt || 0);
  const inUseCnt = Number(chSt.in_use_cnt ?? (activeCnt + Number(chSt.used_only_cnt || 0)));
  const expiredCnt = Number(chSt.expired_cnt || 0);
  const liveOnlineCnt = Number(chSt.live_online_cnt ?? items.filter(v => v.is_live_session).length);
  const liveOfflineCnt = Number(chSt.live_offline_cnt ?? Math.max(0, inUseCnt - liveOnlineCnt));

  const totalPages = Math.max(1, Math.ceil(items.length / _vcrPageSize));
  if (_vcrPage > totalPages) _vcrPage = totalPages;
  if (_vcrPage < 1) _vcrPage = 1;
  const vStartIdx = (_vcrPage - 1) * _vcrPageSize;
  const pageItems = items.slice(vStartIdx, vStartIdx + _vcrPageSize);
  _vcrPageRowsCache = pageItems;

  const activeVcrCnt = [
    _voucherFilter.batch !== 'all',
    _voucherFilter.status !== 'all',
    _voucherFilter.reseller !== 'all',
    _voucherFilter.package_id !== 'all',
    _voucherBillMode !== 'all',
  ].filter(Boolean).length;
  const vcrFilterOpen = isFinFilterOpen('vcr');

  el.innerHTML = `
    <div class="fin-page">
      <div class="ex-ch-tabs" style="justify-content:space-between;">
        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
          <button type="button" class="ex-ch-pill ${_voucherTab === 'list' && _voucherChannel === 'all' ? 'is-active' : ''}" onclick="Views.switchVoucherChannel('all')"><span>Semua Voucher</span><span class="ex-ch-cnt">${Number(chCnt.all ?? st.total ?? totalVcrAll)}</span></button>
          <button type="button" class="ex-ch-pill ${_voucherTab === 'list' && _voucherChannel === 'konsinyasi' ? 'is-active' : ''}" onclick="Views.switchVoucherChannel('konsinyasi')"><span>Konsinyasi</span><span class="ex-ch-cnt">${Number(chCnt.konsinyasi ?? 0)}</span></button>
          <button type="button" class="ex-ch-pill ${_voucherTab === 'list' && _voucherChannel === 'reseller' ? 'is-active' : ''}" onclick="Views.switchVoucherChannel('reseller')"><span>Dijual Reseller</span><span class="ex-ch-cnt">${Number(chCnt.reseller ?? 0)}</span></button>
          <button type="button" class="ex-ch-pill ${_voucherTab === 'list' && _voucherChannel === 'office' ? 'is-active' : ''}" onclick="Views.switchVoucherChannel('office')"><span>Dijual Kantor</span><span class="ex-ch-cnt">${Number(chCnt.office ?? 0)}</span></button>
        </div>
        <div style="display:flex;align-items:center;gap:4px;flex-wrap:wrap;">
          <button type="button" class="btn ${_voucherTab === 'batches' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchVoucherTab('batches')">Batch (${batches.length})</button>
          <button type="button" class="btn ${_voucherTab === 'profiles' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchVoucherTab('profiles')">Profil (${profiles.length})</button>
          <button type="button" class="btn ${_voucherTab === 'kasbon' ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" onclick="Views.switchVoucherTab('kasbon')">Tagihan Batch (${totalOpenBatchBills})</button>
        </div>
      </div>

      <div class="ex-kpi-row ex-kpi-5">
        <div class="ex-kpi-card ${_voucherTab === 'list' && _voucherFilter.status === 'all' ? 'is-active' : ''}" style="--ex-accent:#4f46e5;" onclick="Views.quickFilterVoucherStatus('all')">
          <div>
            <div class="ex-kpi-lbl">TOTAL VOUCHER</div>
            <div class="ex-kpi-val">${totalVcrAll.toLocaleString('id-ID')}</div>
            <div class="ex-kpi-sub">${esc(activeChLabel)}</div>
          </div>
          <div class="ex-kpi-ico">🎫</div>
        </div>
        <div class="ex-kpi-card ${_voucherFilter.status === 'unused' ? 'is-active' : ''}" style="--ex-accent:#0284c7;" onclick="Views.quickFilterVoucherStatus('unused')">
          <div>
            <div class="ex-kpi-lbl">TERSEDIA</div>
            <div class="ex-kpi-val" style="color:#0284c7;">${unusedCnt.toLocaleString('id-ID')} <span style="font-size:11px;font-weight:700;" class="text-muted">${fmtRp(potRev)}</span></div>
            <div class="ex-kpi-sub">Siap jual / aktivasi</div>
          </div>
          <div class="ex-kpi-ico">🕒</div>
        </div>
        <div class="ex-kpi-card ${_voucherFilter.status === 'in_use' || _voucherFilter.status === 'active' ? 'is-active' : ''}" style="--ex-accent:#10b981;" onclick="Views.quickFilterVoucherStatus('in_use')">
          <div>
            <div class="ex-kpi-lbl">DIGUNAKAN</div>
            <div class="ex-kpi-val" style="color:var(--emerald);">${inUseCnt.toLocaleString('id-ID')}</div>
            <div class="ex-kpi-sub">● ${liveOnlineCnt} online · ● ${liveOfflineCnt} offline</div>
          </div>
          <div class="ex-kpi-ico">👥</div>
        </div>
        <div class="ex-kpi-card ${_voucherFilter.status === 'expired' ? 'is-active' : ''}" style="--ex-accent:#e11d48;" onclick="Views.quickFilterVoucherStatus('expired')">
          <div>
            <div class="ex-kpi-lbl">EXPIRED</div>
            <div class="ex-kpi-val" style="color:var(--rose);">${expiredCnt.toLocaleString('id-ID')} <span style="font-size:11px;font-weight:700;" class="text-muted">Habis</span></div>
            <div class="ex-kpi-sub">Selesai masa aktif</div>
          </div>
          <div class="ex-kpi-ico">⏰</div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#7c3aed;" onclick="Views.switchVoucherTab('batches')">
          <div>
            <div class="ex-kpi-lbl">OMSET TERPAKAI</div>
            <div class="ex-kpi-val" style="color:#7c3aed;">${fmtRp(soldRev)}</div>
            <div class="ex-kpi-sub">${activeCnt + Number(chSt.used_cnt || 0)} voucher aktif/habis</div>
          </div>
          <div class="ex-kpi-ico">💲</div>
        </div>
      </div>

      ${(unpaidKasbonCnt > 0 || unpaidKonsCnt > 0) ? `
      <div class="ex-split-alerts">
        <div class="ex-alert-box" style="border-color:rgba(225,29,72,0.28);">
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <b>${unpaidKasbonCnt} Kasbon Belum Lunas</b>
            <span class="badge badge-danger inv-tag-xs">${fmtRp(unpaidKasbonSum)}</span>
          </div>
          <button type="button" class="btn btn-danger btn-sm inv-btn-xs" onclick="Views.filterVoucherBillAlert('kasbon')">${_voucherBillMode === 'kasbon' ? '✓ Filter Aktif (Reset)' : 'Lihat Tagihan Kasbon'}</button>
        </div>
        <div class="ex-alert-box" style="border-color:rgba(79,70,229,0.28);">
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <b>${unpaidKonsCnt} Konsinyasi Belum Disetor</b>
            <span class="badge badge-info inv-tag-xs">${fmtRp(unpaidKonsSum)}</span>
          </div>
          <button type="button" class="btn btn-primary btn-sm inv-btn-xs" onclick="Views.filterVoucherBillAlert('konsinyasi_unpaid')">${_voucherBillMode === 'konsinyasi_unpaid' ? '✓ Filter Aktif (Reset)' : 'Lihat Tagihan Konsinyasi'}</button>
        </div>
      </div>` : ''}

      <div class="ex-filter-bar">
        <div class="ex-search-wrap">
          <span class="ex-search-ico">🔍</span>
          <input id="vcrFilterQ" class="input" placeholder="Cari kode, username, pembeli, no hp, reseller..." value="${esc(_voucherFilter.q)}" onkeydown="if(event.key==='Enter')Views.applyVoucherFilters()">
        </div>
        ${renderFinFilterToggle('vcr', 'vcrFilterPanel', 'vcrFilterToggleBtn', 'vcrQuickResetBtn', activeVcrCnt, 'Views.resetVoucherFilters()')}
        <button type="button" id="vcrPrintPageBtn" class="btn btn-ghost btn-sm" ${pageItems.length ? '' : 'disabled'} onclick="Views.printPageVouchers()">🖨 Cetak Halaman</button>
        <button type="button" class="btn btn-emerald btn-sm" ${items.length ? '' : 'disabled'} onclick="Views.printFilteredVouchers()">🖨 Cetak Semua (${items.length})</button>
        <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openVoucherProfileModal()">+ Profil</button>
        <button type="button" class="btn btn-sm" style="background:#0f172a;color:#fff;" onclick="Views.openVoucherModal()">⚡ + Generate Voucher</button>
      </div>

      ${_voucherTab === 'list' ? `
        <div id="vcrFilterPanel" class="fin-filter-panel ${vcrFilterOpen ? '' : 'is-hidden'}" style="margin-bottom:12px;">
          <div class="fin-filter-grid">
            <div>
              <label class="fin-filter-lbl">Batch Voucher</label>
              <select id="vcrFilterBatch" class="input" onchange="Views.applyVoucherFilters()">
                <option value="all">Semua Batch (${batches.length})</option>
                ${batches.map(b => `<option value="${esc(b.batch_code)}" ${_voucherFilter.batch === b.batch_code ? 'selected' : ''}>${esc(b.batch_code)} (${b.unused_cnt}/${b.total_cnt})</option>`).join('')}
              </select>
            </div>
            <div>
              <label class="fin-filter-lbl">Status Voucher</label>
              <select id="vcrFilterStatus" class="input" onchange="Views.applyVoucherFilters()">
                <option value="all" ${_voucherFilter.status === 'all' ? 'selected' : ''}>Semua Status</option>
                <option value="unused" ${_voucherFilter.status === 'unused' ? 'selected' : ''}>Siap Jual</option>
                <option value="in_use" ${_voucherFilter.status === 'in_use' ? 'selected' : ''}>Digunakan (Aktif/Offline)</option>
                <option value="live_online" ${_voucherFilter.status === 'live_online' ? 'selected' : ''}>Online Saja</option>
                <option value="live_offline" ${_voucherFilter.status === 'live_offline' ? 'selected' : ''}>Offline Saja</option>
                <option value="active" ${_voucherFilter.status === 'active' ? 'selected' : ''}>Status Active</option>
                <option value="used" ${_voucherFilter.status === 'used' ? 'selected' : ''}>Status Terpakai</option>
                <option value="expired" ${_voucherFilter.status === 'expired' ? 'selected' : ''}>Kadaluarsa (Expired)</option>
                <option value="blocked" ${_voucherFilter.status === 'blocked' ? 'selected' : ''}>Diblokir (Blocked)</option>
              </select>
            </div>
            <div>
              <label class="fin-filter-lbl">Mitra Reseller</label>
              <select id="vcrFilterReseller" class="input" onchange="Views.applyVoucherFilters()">
                <option value="all">Semua Reseller</option>
                ${resellers.map(r => `<option value="${esc(r)}" ${_voucherFilter.reseller === r ? 'selected' : ''}>🏪 ${esc(r)}</option>`).join('')}
              </select>
            </div>
          </div>
          <div style="display:flex;justify-content:flex-end;gap:6px;">
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyVoucherFilters()">Terapkan</button>
            ${activeVcrCnt > 0 ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetVoucherFilters()">↺ Reset</button>` : ''}
          </div>
        </div>
      ` : ''}

      <div class="card inv-surface-card">
      ${_voucherTab === 'list' ? `
        <div class="ex-summary-bar" style="margin-bottom:10px;">
          <span class="text-muted" style="font-weight:700;font-size:11px;">SESI:</span>
          <span class="badge ${_voucherFilter.status === 'live_online' ? 'badge-primary' : 'badge-success'} inv-tag-xs" style="cursor:pointer;" onclick="Views.quickFilterVoucherStatus('live_online')">● Online (${liveOnlineCnt})</span>
          <span class="badge ${_voucherFilter.status === 'live_offline' ? 'badge-primary' : 'badge-danger'} inv-tag-xs" style="cursor:pointer;" onclick="Views.quickFilterVoucherStatus('live_offline')">● Offline (${liveOfflineCnt})</span>
          <div style="margin-left:auto;display:flex;align-items:center;gap:8px;">
            <span class="text-muted" style="font-size:11px;">Real-time RADIUS</span>
            <select id="vcrPageSizeSel" class="input input-sm" style="width:auto;min-width:92px;" onchange="Views.changeVoucherPageSize(this.value)">
              <option value="25" ${_vcrPageSize === 25 ? 'selected' : ''}>25 / hal</option>
              <option value="50" ${_vcrPageSize === 50 ? 'selected' : ''}>50 / hal</option>
              <option value="100" ${_vcrPageSize === 100 ? 'selected' : ''}>100 / hal</option>
            </select>
          </div>
        </div>
        <div class="table-wrap">
          <table class="data-table gcb-table">
            <thead>
              <tr>
                <th style="width:28px;"><input type="checkbox" id="vcrChkAll" onchange="Views.toggleSelectAllVouchers(this.checked)"></th>
                <th>AKSI</th>
                <th>KODE / USER</th>
                <th>PASSWORD</th>
                <th>PROFIL</th>
                <th>PEMILIK / AREA</th>
                <th>STATUS</th>
                <th>TERPAKAI SEJAK</th>
                <th>AKTIF SAMPAI</th>
                <th>PENGGUNAAN</th>
              </tr>
            </thead>
            <tbody>
              ${pageItems.length ? pageItems.map(v => {
                const isSep = v.user_mode === 'separate' && v.password && v.password !== v.code;
                const copyPayload = isSep ? `User: ${v.code} | Pass: ${v.password}` : String(v.code || '');
                const pm = String(v.reseller_pay_method || '').toLowerCase();
                const sc = String(v.sale_channel || '').toLowerCase();
                const isPortalVcr = String(v.batch_code || '').toUpperCase().startsWith('PORTAL-') || String(v.reseller_name || '').toLowerCase().includes('portal mandiri');
                const payBadge = (pm === 'konsinyasi' || v.channel_group === 'konsinyasi' || sc === 'reseller_konsinyasi')
                  ? '<span class="badge badge-info inv-tag-xs">🤝 Konsinyasi</span>'
                  : (Number(v.is_kasbon || 0) === 1 || pm === 'kasbon'
                    ? '<span class="badge badge-warning inv-tag-xs">⏳ Kasbon</span>'
                    : (v.channel_group === 'reseller'
                      ? (pm === 'tunai' || sc === 'reseller_tunai'
                        ? '<span class="badge badge-success inv-tag-xs">💵 Tunai</span>'
                        : '<span class="badge badge-purple inv-tag-xs">💳 Saldo</span>')
                      : (sc === 'kantor_qris'
                        ? '<span class="badge badge-info inv-tag-xs">📱 QRIS</span>'
                        : (sc === 'kantor_transfer'
                          ? '<span class="badge badge-info inv-tag-xs">🏦 Transfer</span>'
                          : (isPortalVcr || sc === 'system_portal'
                            ? '<span class="badge badge-info inv-tag-xs">🌐 Portal</span>'
                            : (pm === 'tunai' || sc === 'kantor_cash'
                              ? '<span class="badge badge-success inv-tag-xs">💵 Tunai</span>'
                              : '<span class="badge badge-muted inv-tag-xs">⚡ System</span>'))))));
                const durShort = v.validity_hours ? `${v.validity_hours}h` : '-';
                const ownerName = v.reseller_name || 'Kantor / System';
                const stPill = v.status === 'unused'
                  ? '<span class="badge badge-info inv-tag-xs">TERSEDIA</span>'
                  : (v.status === 'expired'
                    ? '<span class="badge badge-danger inv-tag-xs">EXPIRED</span>'
                    : (v.status === 'blocked' || v.status === 'disabled'
                      ? '<span class="badge badge-danger inv-tag-xs">BLOKIR</span>'
                      : '<span class="badge badge-success inv-tag-xs">DIGUNAKAN</span>'));
                return `
                  <tr>
                    <td><input type="checkbox" class="vcr-row-chk" value="${v.id}" onchange="Views.updateVoucherSelection()"></td>
                    <td>
                      <div class="ex-act-dropdown">
                        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.toggleVcrActionMenu(this)">Aksi ∨</button>
                        <div class="ex-act-menu">
                          <button type="button" class="ex-act-item" onclick="this.closest('.ex-act-dropdown').classList.remove('open','open-up');Views.copyVoucherCred('${escJs(copyPayload)}')">📋 Salin Kode</button>
                          <button type="button" class="ex-act-item" onclick="this.closest('.ex-act-dropdown').classList.remove('open','open-up');Views.filterVoucherByBatch('${escJs(v.batch_code)}')">🔍 Filter Batch Ini</button>
                          ${v.status === 'unused' ? `<button type="button" class="ex-act-item" onclick="this.closest('.ex-act-dropdown').classList.remove('open','open-up');Views.markVoucherSold(${v.id}, '${escJs(v.code)}')">✓ Tandai Terjual</button>` : ''}
                          <a class="ex-act-item" href="print.php?type=vouchers&batch=${encodeURIComponent(v.batch_code)}&cols=3" target="_blank" style="text-decoration:none;">🖨 Cetak Batch</a>
                          <button type="button" class="ex-act-item danger" onclick="this.closest('.ex-act-dropdown').classList.remove('open','open-up');Views.deleteVoucher(${v.id}, '${escJs(v.code)}', '${escJs(v.status || '')}')">🗑 Hapus Voucher</button>
                        </div>
                      </div>
                    </td>
                    <td>
                      <div class="mono" style="font-weight:800;font-size:13px;color:var(--text-primary);">${esc(v.code)}</div>
                      <div style="display:flex;gap:4px;flex-wrap:wrap;margin-top:3px;">
                        <span class="badge badge-warning inv-tag-xs">${Number(v.price || 0) > 0 ? '💰 Berbayar' : '🎁 Gratis'}</span>
                        ${payBadge}
                      </div>
                    </td>
                    <td class="mono" style="font-size:12px;">${esc(v.password || v.code)}</td>
                    <td>
                      <div style="font-weight:700;font-size:12px;">${esc(v.package_name || v.profile_name)}</div>
                      <div class="text-muted mono" style="font-size:10.5px;">${durShort}</div>
                    </td>
                    <td>
                      <div style="display:flex;gap:4px;flex-wrap:wrap;">
                        <span class="badge badge-info inv-tag-xs">👤 ${esc(ownerName)}</span>
                        ${v.reseller_area ? `<span class="badge badge-success inv-tag-xs">📍 ${esc(v.reseller_area)}</span>` : ''}
                      </div>
                      <div style="display:flex;gap:4px;flex-wrap:wrap;margin-top:3px;">
                        <span class="badge badge-muted inv-tag-xs">${v.channel_group === 'konsinyasi' ? '🤝 Konsinyasi' : (v.channel_group === 'reseller' ? '🏪 Dijual Reseller' : '🏢 Dijual Kantor')}</span>
                      </div>
                    </td>
                    <td>
                      <div style="display:flex;flex-direction:column;gap:3px;align-items:flex-start;">
                        ${stPill}
                        ${v.is_live_session
                          ? '<span class="badge badge-success inv-tag-xs">● Online</span>'
                          : '<span class="badge badge-danger inv-tag-xs">● Offline</span>'}
                        <span class="text-muted mono" style="font-size:10px;">🕒 Cetak: ${esc(fmtVcrDate(v.created_at))}</span>
                      </div>
                    </td>
                    <td class="mono" style="font-size:11.5px;white-space:nowrap;">${v.used_at ? esc(fmtVcrDate(v.used_at)) : '-'}</td>
                    <td class="mono" style="font-size:11.5px;white-space:nowrap;">${v.expires_at ? esc(fmtVcrDate(v.expires_at)) : '-'}</td>
                    <td class="mono" style="font-size:11.5px;">${esc(fmtVoucherUsage(v))}</td>
                  </tr>
                `;
              }).join('') : `<tr><td colspan="10" class="text-center text-muted" style="padding:32px;">${_voucherChannel === 'konsinyasi' && unpaidKonsCnt > 0 ? `Belum ada stok voucher batch konsinyasi, namun terdapat <b>${unpaidKonsCnt} tagihan Konsinyasi (${fmtRp(unpaidKonsSum)})</b> di penagihan reseller. <button type="button" class="btn btn-primary btn-sm inv-btn-xs" style="margin-left:6px;" onclick="Views.switchVoucherTab('kasbon')">Lihat Tagihan Batch →</button>` : 'Belum ada voucher yang cocok dengan filter. Klik <b>⚡ + Generate Voucher</b> untuk membuat batch baru.'}</td></tr>`}
            </tbody>
          </table>
        </div>
        ${items.length > 0 ? `
        <div style="display:flex;justify-content:space-between;align-items:center;padding-top:9px;border-top:1px solid var(--border);margin-top:8px;font-size:11.5px;">
          <div class="text-muted">Menampilkan <b>${vStartIdx + 1}–${Math.min(vStartIdx + _vcrPageSize, items.length)}</b> dari <b>${items.length}</b> voucher${totalMatching > items.length ? ` (${totalMatching})` : ''}</div>
          <div style="display:flex;gap:6px;align-items:center;">
            <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" ${_vcrPage <= 1 ? 'disabled' : ''} onclick="Views.goVoucherPage(${_vcrPage - 1})">← Sebelumnya</button>
            <span class="mono" style="font-size:11px;">Hal ${_vcrPage} / ${totalPages}</span>
            <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" ${_vcrPage >= totalPages ? 'disabled' : ''} onclick="Views.goVoucherPage(${_vcrPage + 1})">Berikutnya →</button>
          </div>
        </div>` : ''}
      ` : ''}
      ${_voucherTab === 'batches' ? `
        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>Kode Batch &amp; Tanggal</th>
                <th>Paket &amp; Layanan</th>
                <th>Reseller / Agen</th>
                <th>Stok Voucher</th>
                <th>Nilai Kotor / Komisi / Net Setoran</th>
                <th class="text-right">Cetak &amp; Kelola</th>
              </tr>
            </thead>
            <tbody>
              ${batches.length ? batches.map(b => {
                const tot = Math.max(1, Number(b.total_cnt || 0));
                const sold = Number(b.active_cnt || 0) + Number(b.used_cnt || 0);
                const pct = Math.round((sold / tot) * 100);
                const unused = Number(b.unused_cnt || 0);
                const commPct = Number(b.reseller_commission_pct || 0);
                return `
                  <tr>
                    <td>
                      <div class="mono" style="font-weight:800;color:var(--accent);">${esc(b.batch_code)}</div>
                      <div class="text-muted" style="font-size:11px;">${esc(String(b.created_at || '').slice(0, 16))} • ${b.user_mode === 'separate' ? '🔐 User+Pass' : '🎫 User=Pass'}</div>
                    </td>
                    <td>
                      <div style="font-weight:600;">${esc(b.package_name || b.profile_name)}</div>
                      <div class="text-muted" style="font-size:11px;">${b.router_name ? `${esc(b.router_name)} • ` : ''}${fmtVoucherDuration(b.validity_hours)} • ${fmtRp(b.unit_price)}/lbr</div>
                    </td>
                    <td>
                      ${b.reseller_name
                        ? `<div style="font-weight:600;color:var(--emerald);">🏪 ${esc(b.reseller_name)}</div>
                           <div style="display:flex;align-items:center;gap:4px;flex-wrap:wrap;margin-top:2px;">
                             <span class="text-muted" style="font-size:11px;">Komisi ${commPct}%</span>
                             ${b.reseller_pay_method === 'konsinyasi' ? '<span class="badge badge-info inv-tag-xs">🤝 Konsinyasi</span>'
                               : (b.reseller_pay_method === 'kasbon' ? '<span class="badge badge-warning inv-tag-xs">⏳ Kasbon</span>'
                               : (b.reseller_pay_method === 'tunai' ? '<span class="badge badge-success inv-tag-xs">💵 Tunai</span>'
                               : (b.reseller_pay_method === 'saldo' ? '<span class="badge badge-purple inv-tag-xs">💳 Saldo</span>' : '')))}
                             ${Number(b.is_kasbon || 0) === 1 ? (b.kasbon_status === 'paid' ? '<span class="badge badge-success inv-tag-xs">✓ Lunas</span>' : '<span class="badge badge-danger inv-tag-xs">⏳ Belum Lunas</span>') : ''}
                           </div>`
                        : `<div class="text-muted">Penjualan Langsung (ISP)</div>`
                      }
                    </td>
                    <td style="min-width:155px;">
                      <div style="display:flex;justify-content:space-between;font-size:11.5px;margin-bottom:4px;">
                        <span>Siap: <b style="color:var(--accent);">${unused}</b></span>
                        <span>Terjual: <b style="color:var(--emerald);">${sold}/${b.total_cnt}</b></span>
                      </div>
                      <div style="height:6px;border-radius:99px;background:rgba(148,163,184,0.22);overflow:hidden;">
                        <div style="height:100%;width:${pct}%;background:linear-gradient(90deg,var(--accent),var(--emerald));"></div>
                      </div>
                    </td>
                    <td>
                      <div class="mono" style="font-size:11.5px;color:var(--text-muted);">Kotor: ${fmtRp(b.total_value)} ${commPct > 0 ? `• Komisi: ${fmtRp(b.commission_value)}` : ''}</div>
                      <div class="mono" style="font-weight:800;color:var(--emerald);font-size:13px;margin-top:2px;">Net Setor: ${fmtRp(b.net_deposit)}</div>
                    </td>
                    <td class="text-right" style="white-space:nowrap;">
                      <a class="btn btn-gold btn-sm inv-btn-xs" href="print.php?type=vouchers&batch=${encodeURIComponent(b.batch_code)}&cols=3" target="_blank" title="Cetak A4 3 Kolom">🖨 3-Kol</a>
                      <a class="btn btn-ghost btn-sm inv-btn-xs" href="print.php?type=vouchers&batch=${encodeURIComponent(b.batch_code)}&cols=4" target="_blank" title="Cetak A4 4 Kolom Hemat Kertas">4-Kol</a>
                      <button class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.filterVoucherByBatch('${escJs(b.batch_code)}')" title="Lihat daftar voucher">🔍</button>
                      ${unused > 0 ? `<button class="btn btn-danger btn-sm inv-btn-xs" onclick="Views.deleteVoucherBatch('${escJs(b.batch_code)}', ${unused})" title="${Number(b.is_kasbon || 0) === 1 ? 'Retur / hapus sisa voucher belum terjual' : 'Hapus voucher yang belum terjual'}">${b.reseller_pay_method === 'konsinyasi' ? '↩ Retur Sisa' : '🗑'}</button>` : ''}
                    </td>
                  </tr>
                `;
              }).join('') : `<tr><td colspan="6" class="text-center text-muted" style="padding:32px;">Belum ada batch voucher.</td></tr>`}
            </tbody>
          </table>
        </div>
      ` : ''}
      ${_voucherTab === 'profiles' ? `
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px;">
          <div class="text-secondary" style="font-size:12.5px;">Kelola profil tarif, durasi sesi MikroTik, limit rate, shared user, margin mitra, visibilitas Portal Beli, &amp; aturan Kasbon.</div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button class="btn btn-emerald btn-sm" onclick="Views.syncVoucherProfileNetwork(0)">⚡ Sync Semua Profil ke MikroTik</button>
            <button class="btn btn-primary btn-sm" onclick="Views.openVoucherProfileModal()">+ Tambah Profil Voucher Baru</button>
          </div>
        </div>
        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>Profil Voucher &amp; Mode</th>
                <th>Tarif &amp; Margin Reseller</th>
                <th>Durasi &amp; Limit Rate</th>
                <th>Shared &amp; Portal</th>
                <th class="text-right">Aksi</th>
              </tr>
            </thead>
            <tbody>
              ${profiles.length ? profiles.map(pf => {
                const isUnl = Number(pf.is_unlimited_free || 0) === 1;
                const isFreeCust = Number(pf.is_free_customer_profile || 0) === 1;
                const margin = Number(pf.reseller_margin || 0);
                const modal = Math.max(0, Number(pf.price || 0) - margin);
                const durStr = isUnl ? '∞ Unlimited' : (pf.session_duration || `${pf.validity_days || 1}${pf.validity_unit === 'hours' ? 'h' : 'd'}`);
                return `
                  <tr>
                    <td>
                      <div style="font-weight:700;">${esc(pf.name)}</div>
                      <div class="mono text-muted" style="font-size:11px;">${esc(pf.code)} • ${esc(pf.mikrotik_profile || '')}</div>
                      <div style="display:flex;gap:4px;flex-wrap:wrap;margin-top:4px;">
                        ${isFreeCust ? '<span class="badge badge-purple">Gratis Pelanggan Aktivasi</span>' : ''}
                        ${isUnl ? '<span class="badge badge-success">∞ Gratis Selamanya</span>' : ''}
                        ${Number(pf.require_kasbon || 0) === 1 ? '<span class="badge badge-danger">⏳ Wajib Kasbon System</span>' : ''}
                        ${Number(pf.is_active ?? 1) === 0 ? '<span class="badge badge-muted">Nonaktif</span>' : ''}
                      </div>
                      ${pf.description ? `<div class="text-muted" style="font-size:11px;margin-top:3px;">${esc(pf.description)}</div>` : ''}
                    </td>
                    <td>
                      <div class="mono" style="font-weight:800;color:var(--emerald);">${Number(pf.price || 0) <= 0 ? 'Rp 0 (Gratis)' : fmtRp(pf.price)}</div>
                      ${Number(pf.price || 0) > 0 ? `<div class="text-muted" style="font-size:11px;">Margin: <b class="mono">${fmtRp(margin)}</b> • Modal: <b class="mono">${fmtRp(modal)}</b></div>` : '<div class="text-muted" style="font-size:11px;">Tidak tampil di Reseller</div>'}
                    </td>
                    <td>
                      <div class="mono" style="font-weight:700;">⏱ ${esc(durStr)}</div>
                      <div class="mono text-muted" style="font-size:11px;">⚡ Rate: ${esc(pf.rate_limit_str || pf.mikrotik_rate_limit || '-')}</div>
                    </td>
                    <td>
                      <div>${Number(pf.shared_users || 1) === 1 ? '<span class="badge badge-warning">🔒 Strict 1 Device</span>' : `<span class="badge badge-info">👥 ${Number(pf.shared_users)} Device</span>`}</div>
                      <div style="margin-top:4px;font-size:11px;">${Number(pf.show_in_portal ?? 1) === 1 ? '<span style="color:var(--emerald);">✓ Tampil di /hotspot/beli</span>' : '<span class="text-muted">Tidak tampil di portal beli</span>'}</div>
                    </td>
                    <td class="text-right" style="white-space:nowrap;">
                      <button class="btn btn-emerald btn-sm" onclick="Views.syncVoucherProfileNetwork(${pf.id})" title="Push profil ke FreeRADIUS & Hotspot User Profile MikroTik">⚡ Sync</button>
                      <button class="btn btn-primary btn-sm" onclick="Views.openVoucherModal(${pf.id})">⚡ Generate</button>
                      <button class="btn btn-ghost btn-sm" onclick="Views.openVoucherProfileModalById(${pf.id})">✎ Edit</button>
                      <button class="btn btn-danger btn-sm" onclick="Views.deletePackage(${pf.id}, '${escJs(pf.name)}')">🗑</button>
                    </td>
                  </tr>
                `;
              }).join('') : `<tr><td colspan="5" class="text-center text-muted" style="padding:32px;">Belum ada profil voucher. Klik <b>+ Tambah Profil Voucher Baru</b>.</td></tr>`}
            </tbody>
          </table>
        </div>
      ` : ''}
      ${_voucherTab === 'kasbon' ? `
        <div class="text-secondary" style="font-size:12.5px;margin-bottom:12px;">
          Daftar batch <b>Kasbon System</b>, <b>Kasbon Reseller</b>, &amp; <b>Konsinyasi Titip Jual</b>. Untuk Konsinyasi yang masih ada sisa tak terjual, klik <b>↩ Retur Sisa</b> agar tagihan otomatis dihitung sesuai voucher terjual saja.
        </div>
        <div class="table-wrap">
          <table class="data-table gcb-table">
            <thead>
              <tr>
                <th>Batch &amp; Tanggal</th>
                <th>Profil &amp; Mitra</th>
                <th>Terjual vs Sisa</th>
                <th>Total Tagihan Setoran</th>
                <th>Status</th>
                <th class="text-right">Aksi</th>
              </tr>
            </thead>
            <tbody>
              ${kasbonBatches.length ? kasbonBatches.map(kb => `
                <tr>
                  <td>
                    <div class="mono" style="font-weight:800;color:var(--accent);">${esc(kb.batch_code)}</div>
                    <div class="text-muted" style="font-size:11px;">${esc(String(kb.created_at || '').slice(0, 16))}</div>
                  </td>
                  <td>
                    <div style="font-weight:600;">${esc(kb.package_name || kb.profile_name)}</div>
                    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:2px;">
                      ${kb.reseller_name ? `<span style="font-size:11px;font-weight:700;color:var(--emerald);">🏪 ${esc(kb.reseller_name)}</span>` : ''}
                      ${kb.reseller_pay_method === 'konsinyasi'
                        ? '<span class="badge badge-info inv-tag-xs">🤝 Konsinyasi</span>'
                        : (kb.reseller_name ? '<span class="badge badge-warning inv-tag-xs">⏳ Kasbon Reseller</span>' : '<span class="badge badge-muted inv-tag-xs">🏢 Kantor</span>')}
                      <span class="text-muted" style="font-size:11px;">${esc(kb.comment || 'Generate Voucher')}</span>
                    </div>
                  </td>
                  <td>
                    <b class="mono">${kb.total_cnt}</b> lbr
                    <div class="text-muted" style="font-size:11px;">Terjual: <b class="mono" style="color:var(--emerald);">${kb.used_cnt || 0}</b> • Sisa: <b class="mono" style="color:var(--accent);">${kb.unused_cnt ?? 0}</b></div>
                  </td>
                  <td>
                    <b class="mono" style="color:var(--gold);">${fmtRp(kb.net_billable ?? kb.total_amount ?? 0)}</b>
                    ${Number(kb.reseller_commission_pct || 0) > 0 ? `<div class="text-muted mono" style="font-size:10px;">Kotor ${fmtRp(kb.total_amount || 0)} (-${kb.reseller_commission_pct}%)</div>` : ''}
                  </td>
                  <td>
                    ${kb.kasbon_status === 'paid'
                      ? `<span class="badge badge-success inv-tag-xs">✓ LUNAS</span><div class="text-muted mono" style="font-size:10px;margin-top:2px;">${esc(String(kb.kasbon_paid_at || '').slice(0, 16))}</div>`
                      : (kb.reseller_pay_method === 'konsinyasi'
                          ? '<span class="badge badge-warning inv-tag-xs">🤝 TITIP JUAL / BELUM SETOR</span>'
                          : '<span class="badge badge-danger inv-tag-xs">⏳ BELUM LUNAS</span>')
                    }
                  </td>
                  <td class="text-right" style="white-space:nowrap;">
                    <button class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.filterVoucherByBatch('${escJs(kb.batch_code)}')">🔍 Lihat</button>
                    ${kb.kasbon_status !== 'paid' && Number(kb.unused_cnt || 0) > 0 ? `<button class="btn btn-ghost btn-sm inv-btn-xs" style="color:var(--rose);border-color:rgba(159,41,66,0.28);" onclick="Views.deleteVoucherBatch('${escJs(kb.batch_code)}', ${Number(kb.unused_cnt || 0)})" title="Retur &amp; hapus sisa voucher belum terjual; tagihan disesuaikan otomatis">↩ Retur Sisa</button>` : ''}
                    ${kb.kasbon_status !== 'paid' ? `<button class="btn btn-emerald btn-sm inv-btn-xs" onclick="Views.payKasbonBatch('${escJs(kb.batch_code)}', ${Number(kb.net_billable ?? kb.total_amount ?? 0)})">✓ Lunasi Tagihan</button>` : ''}
                  </td>
                </tr>
              `).join('') : ''}
              ${standaloneBills.map(ob => {
                const rem = Math.max(0, Number(ob.total_amount || 0) - Number(ob.paid_amount || 0));
                const isKons = String(ob.bill_type || '') === 'konsinyasi';
                return `
                  <tr>
                    <td>
                      <div class="mono" style="font-weight:800;color:var(--accent);">${esc(ob.bill_no)}</div>
                      <div class="text-muted" style="font-size:11px;">JT: ${esc(String(ob.due_date || '-'))}</div>
                    </td>
                    <td>
                      <div style="font-weight:600;">${esc(ob.package_name || 'Tagihan Mitra Reseller')}</div>
                      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:2px;">
                        <span style="font-size:11px;font-weight:700;color:var(--emerald);">🏪 ${esc(ob.reseller_name || 'Mitra')}</span>
                        <span class="badge ${isKons ? 'badge-info' : 'badge-warning'} inv-tag-xs">${isKons ? '🤝 Konsinyasi' : '⏳ Kasbon'}</span>
                      </div>
                    </td>
                    <td>
                      <b class="mono">${Number(ob.voucher_count || 0)}</b> lbr
                      <div class="text-muted" style="font-size:11px;">Terbayar: <b class="mono">${fmtRp(ob.paid_amount || 0)}</b></div>
                    </td>
                    <td>
                      <b class="mono" style="color:var(--gold);">${fmtRp(rem)}</b>
                      <div class="text-muted mono" style="font-size:10px;">Total ${fmtRp(ob.total_amount || 0)}</div>
                    </td>
                    <td>
                      <span class="badge ${isKons ? 'badge-warning' : 'badge-danger'} inv-tag-xs">${isKons ? '🤝 BELUM SETOR' : '⏳ BELUM LUNAS'}</span>
                    </td>
                    <td class="text-right" style="white-space:nowrap;">
                      <button type="button" class="btn btn-primary btn-sm inv-btn-xs" onclick="App.navigate('reseller_billing')">💳 Bayar di Penagihan Reseller</button>
                    </td>
                  </tr>
                `;
              }).join('')}
              ${(!kasbonBatches.length && !standaloneBills.length) ? `<tr><td colspan="6" class="text-center text-muted" style="padding:32px;">Belum ada tagihan kasbon atau konsinyasi aktif.</td></tr>` : ''}
            </tbody>
          </table>
        </div>
      ` : ''}
    </div>
  `;
}

function switchVoucherTab(tab) {
  _voucherTab = tab;
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) (_vcrRouteMode === 'free' ? free_vouchers(el) : vouchers(el));
}

function switchVoucherChannel(ch) {
  _voucherChannel = ch || 'all';
  _voucherBillMode = 'all';
  _voucherTab = 'list';
  _vcrPage = 1;
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) vouchers(el);
}

function filterVoucherBillAlert(mode) {
  if (_voucherBillMode === mode) {
    _voucherBillMode = 'all';
    _voucherTab = 'list';
    _vcrPage = 1;
    const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (el) vouchers(el);
    return;
  }
  const hasBatchTag = (_vcrRowsCache || []).some(v => mode === 'konsinyasi_unpaid'
    ? (String(v.reseller_pay_method || '').toLowerCase() === 'konsinyasi' && String(v.kasbon_status || '') !== 'paid')
    : (Number(v.is_kasbon || 0) === 1 && String(v.kasbon_status || '') !== 'paid'));
  _voucherChannel = 'all';
  _vcrPage = 1;
  if (hasBatchTag) {
    _voucherBillMode = mode;
    _voucherTab = 'list';
  } else {
    _voucherBillMode = mode;
    _voucherTab = 'kasbon';
  }
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) vouchers(el);
}

function toggleSelectAllVouchers(checked) {
  document.querySelectorAll('.vcr-row-chk').forEach(c => { c.checked = !!checked; });
  updateVoucherSelection();
}

function getSelectedVoucherIds() {
  const checked = Array.from(document.querySelectorAll('.vcr-row-chk:checked')).map(c => Number(c.value)).filter(n => n > 0);
  return checked;
}

function updateVoucherSelection() {
  const btn = document.getElementById('vcrPrintPageBtn');
  if (!btn) return;
  const sel = getSelectedVoucherIds();
  btn.textContent = sel.length > 0 ? `🖨 Cetak Terpilih (${sel.length})` : '🖨 Cetak Halaman';
  btn.disabled = sel.length === 0 && _vcrPageRowsCache.length === 0;
}

function printPageVouchers() {
  const sel = getSelectedVoucherIds();
  const ids = sel.length > 0 ? sel : _vcrPageRowsCache.map(v => Number(v.id)).filter(n => n > 0);
  if (!ids.length) {
    toast('Belum ada voucher pada halaman ini untuk dicetak.', 'info');
    return;
  }
  window.open(`print.php?type=vouchers&ids=${encodeURIComponent(ids.join(','))}&cols=3`, '_blank');
}

function printFilteredVouchers() {
  const sel = getSelectedVoucherIds();
  const ids = (sel.length > 0 ? sel : _vcrRowsCache.map(v => Number(v.id)).filter(n => n > 0)).slice(0, 500);
  if (!ids.length) {
    toast('Belum ada voucher pada daftar saat ini untuk dicetak.', 'info');
    return;
  }
  window.open(`print.php?type=vouchers&ids=${encodeURIComponent(ids.join(','))}&cols=3`, '_blank');
}

async function free_vouchers(el) {
  _vcrRouteMode = 'free';
  const params = { free_only: 1 };
  if (_vcrFreeQ) params.q = _vcrFreeQ;
  const res = await api('vouchers', { params });
  const d = res.data || {};
  const allFree = d.items || [];
  const fst = d.free_stats || {};
  let ontCusts = d.free_hotspot_customers || [];
  if (_vcrFreeQ) {
    const fq = _vcrFreeQ.toLowerCase();
    ontCusts = ontCusts.filter(c => [c.full_name, c.customer_code, c.phone, c.area, c.bonus_hotspot_username, c.package_name]
      .some(x => String(x || '').toLowerCase().includes(fq)));
  }
  const profiles = d.profiles || [];
  window._voucherProfilesCache = profiles;
  window._voucherResellerAgentsCache = d.reseller_agents || [];
  _vcrFreeAllCache = allFree;
  _vcrFreeOntCache = ontCusts;

  const expRows = allFree.filter(v => v.status === 'expired');
  let listRows = _vcrFreeSubTab === 'expired' ? expRows : allFree;
  if (_vcrFreeSubTab === 'free' && _vcrFreeChip !== 'all') {
    listRows = listRows.filter(v => {
      if (_vcrFreeChip === 'unused') return v.status === 'unused';
      if (_vcrFreeChip === 'in_use') return v.status === 'active' || v.status === 'used';
      if (_vcrFreeChip === 'online') return v.is_live_session || v.status === 'active';
      if (_vcrFreeChip === 'offline') return !v.is_live_session && v.status === 'used';
      if (_vcrFreeChip === 'expired') return v.status === 'expired';
      return true;
    });
  }
  const freePkg = profiles.find(p => Number(p.is_unlimited_free || 0) === 1 || Number(p.price || 0) <= 0);

  el.innerHTML = `
    <div class="fin-page">
      <div class="ex-kpi-row ex-kpi-5">
        <div class="ex-kpi-card ${_vcrFreeSubTab === 'free' && _vcrFreeChip === 'all' ? 'is-active' : ''}" style="--ex-accent:#4f46e5;" onclick="Views.switchFreeSubTab('free')">
          <div>
            <div class="ex-kpi-lbl">VOUCHER GRATIS</div>
            <div class="ex-kpi-val">${Number(fst.total || allFree.length)}</div>
            <div class="ex-kpi-sub">Total gratis &amp; tester</div>
          </div>
          <div class="ex-kpi-ico">🎁</div>
        </div>
        <div class="ex-kpi-card ${_vcrFreeSubTab === 'free' && _vcrFreeChip === 'unused' ? 'is-active' : ''}" style="--ex-accent:#0284c7;" onclick="Views.filterVoucherFreeChip('unused')">
          <div>
            <div class="ex-kpi-lbl">TERSEDIA</div>
            <div class="ex-kpi-val" style="color:#0284c7;">${Number(fst.unused_cnt || 0)}</div>
            <div class="ex-kpi-sub">Belum digunakan</div>
          </div>
          <div class="ex-kpi-ico">🕒</div>
        </div>
        <div class="ex-kpi-card ${_vcrFreeSubTab === 'free' && (_vcrFreeChip === 'in_use' || _vcrFreeChip === 'online') ? 'is-active' : ''}" style="--ex-accent:#10b981;" onclick="Views.filterVoucherFreeChip('in_use')">
          <div>
            <div class="ex-kpi-lbl">DIGUNAKAN</div>
            <div class="ex-kpi-val" style="color:var(--emerald);">${Number(fst.used_cnt || 0)}</div>
            <div class="ex-kpi-sub">Aktif / terpakai</div>
          </div>
          <div class="ex-kpi-ico">👥</div>
        </div>
        <div class="ex-kpi-card ${_vcrFreeSubTab === 'expired' ? 'is-active' : ''}" style="--ex-accent:#e11d48;" onclick="Views.switchFreeSubTab('expired')">
          <div>
            <div class="ex-kpi-lbl">EXPIRED</div>
            <div class="ex-kpi-val" style="color:var(--rose);">${Number(fst.expired_cnt || expRows.length)}</div>
            <div class="ex-kpi-sub">Masa aktif habis</div>
          </div>
          <div class="ex-kpi-ico">⏰</div>
        </div>
        <div class="ex-kpi-card ${_vcrFreeSubTab === 'ont' ? 'is-active' : ''}" style="--ex-accent:#d97706;" onclick="Views.switchFreeSubTab('ont')">
          <div>
            <div class="ex-kpi-lbl">PELANGGAN ONT</div>
            <div class="ex-kpi-val" style="color:#d97706;">${ontCusts.length}</div>
            <div class="ex-kpi-sub">Hotspot gratis ONT</div>
          </div>
          <div class="ex-kpi-ico">📡</div>
        </div>
      </div>

      <div class="ex-ch-tabs">
        <button type="button" class="ex-ch-pill ${_vcrFreeSubTab === 'free' ? 'is-active' : ''}" onclick="Views.switchFreeSubTab('free')"><span>🎁 Voucher Gratis</span><span class="ex-ch-cnt">${allFree.length}</span></button>
        <button type="button" class="ex-ch-pill ${_vcrFreeSubTab === 'ont' ? 'is-active' : ''}" onclick="Views.switchFreeSubTab('ont')"><span>📡 Hotspot Pelanggan ONT</span><span class="ex-ch-cnt">${ontCusts.length}</span></button>
        <button type="button" class="ex-ch-pill ${_vcrFreeSubTab === 'expired' ? 'is-active' : ''}" onclick="Views.switchFreeSubTab('expired')"><span>⏰ Voucher Expired</span><span class="ex-ch-cnt">${expRows.length}</span></button>
      </div>

      <div class="ex-filter-bar">
        <div class="ex-search-wrap">
          <span class="ex-search-ico">🔍</span>
          <input id="vcrFreeQ" class="input" placeholder="Cari kode, username, pelanggan ONT, catatan..." value="${esc(_vcrFreeQ)}" onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyFreeVoucherSearch();}">
        </div>
        <button type="button" class="btn btn-ghost btn-sm" onclick="Views.applyFreeVoucherSearch()">🔍 Cari</button>
        ${_vcrFreeQ ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetFreeVoucherSearch()">↺ Reset</button>` : ''}
        <button type="button" class="btn btn-sm" style="background:#0f172a;color:#fff;" onclick="Views.openVoucherModal(${freePkg ? freePkg.id : 'null'}, 'free')">🎁 + Generate Gratis</button>
      </div>

      ${_vcrFreeSubTab === 'free' ? `
      <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px;">
        ${[['all', 'Semua'], ['unused', 'Tersedia'], ['online', '● Online'], ['offline', '● Offline'], ['expired', 'Expired']].map(([k, lbl]) => `
          <button type="button" class="btn ${_vcrFreeChip === k ? 'btn-primary' : 'btn-ghost'} btn-sm inv-btn-xs" style="border-radius:99px;" onclick="Views.filterVoucherFreeChip('${k}')">${lbl}</button>
        `).join('')}
      </div>` : ''}

      <div class="card inv-surface-card">
        ${_vcrFreeSubTab === 'ont' ? `
          <div class="table-wrap">
            <table class="data-table gcb-table">
              <thead><tr><th>PELANGGAN</th><th>USERNAME HOTSPOT</th><th>PASSWORD</th><th>PROFIL / AREA</th><th>STATUS</th></tr></thead>
              <tbody>
                ${ontCusts.length ? ontCusts.map(c => `
                  <tr>
                    <td><b>${esc(c.full_name)}</b><div class="mono text-muted" style="font-size:10.5px;">${esc(c.customer_code)} • ${esc(c.phone || '-')}</div></td>
                    <td><b class="mono" style="color:var(--accent);">${esc(c.bonus_hotspot_username)}</b> <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.copyVoucherCred('User: ${escJs(c.bonus_hotspot_username)} | Pass: ${escJs(c.bonus_hotspot_password || '')}')">📋</button></td>
                    <td class="mono">${esc(c.bonus_hotspot_password || '-')}</td>
                    <td><div>${esc(c.package_name || c.mikrotik_profile || 'Bonus Hotspot ONT')}</div><div class="text-muted" style="font-size:10.5px;">📍 ${esc(c.area || '-')}</div></td>
                    <td><span class="badge ${c.is_online ? 'badge-success' : 'badge-danger'} inv-tag-xs">${c.is_online ? '● Online' : '● Offline'}</span></td>
                  </tr>
                `).join('') : '<tr><td colspan="5" class="text-center text-muted" style="padding:36px;">Belum ada pelanggan dengan bonus hotspot ONT aktif.</td></tr>'}
              </tbody>
            </table>
          </div>
        ` : `
          <div class="table-wrap">
            <table class="data-table gcb-table">
              <thead><tr><th>AKSI</th><th>KODE / USER</th><th>PASSWORD</th><th>PROFIL / CATATAN</th><th>PEMILIK / AREA</th><th>STATUS</th><th>WAKTU</th></tr></thead>
              <tbody>
                ${listRows.length ? listRows.map(v => `
                  <tr>
                    <td><button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.copyVoucherCred('${escJs(v.code)}')">📋</button> <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" style="color:var(--rose);" onclick="Views.deleteVoucher(${v.id}, '${escJs(v.code)}', '${escJs(v.status || '')}')">🗑</button></td>
                    <td><b class="mono">${esc(v.code)}</b><div><span class="badge badge-success inv-tag-xs">🎁 Gratis / Tester</span></div></td>
                    <td class="mono">${esc(v.password || v.code)}</td>
                    <td><b>${esc(v.package_name || v.profile_name)}</b>${v.comment ? `<div class="text-muted" style="font-size:10.5px;">${esc(v.comment)}</div>` : ''}</td>
                    <td>${esc(v.reseller_name || 'Kantor / Tester')}</td>
                    <td>${statusBadge(v.status)} ${v.is_live_session ? '<span class="badge badge-success inv-tag-xs">● Online</span>' : ''}</td>
                    <td class="mono" style="font-size:11px;">${esc(fmtVcrDate(v.created_at))}</td>
                  </tr>
                `).join('') : '<tr><td colspan="7" class="text-center text-muted" style="padding:36px;">Tidak ada voucher gratis pada filter ini. Klik <b>🎁 + Generate Gratis</b> untuk membuat.</td></tr>'}
              </tbody>
            </table>
          </div>
        `}
      </div>
    </div>
  `;
}

function switchFreeSubTab(st) {
  _vcrFreeSubTab = st || 'free';
  _vcrFreeChip = 'all';
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) free_vouchers(el);
}

function filterVoucherFreeChip(ch) {
  _vcrFreeSubTab = 'free';
  _vcrFreeChip = ch || 'all';
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) free_vouchers(el);
}

function applyFreeVoucherSearch() {
  _vcrFreeQ = (document.getElementById('vcrFreeQ')?.value || '').trim();
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) free_vouchers(el);
}

function resetFreeVoucherSearch() {
  _vcrFreeQ = '';
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) free_vouchers(el);
}

function applyVoucherFilters() {
  _voucherTab = 'list';
  _vcrPage = 1;
  _voucherFilter = {
    ..._voucherFilter,
    q: (document.getElementById('vcrFilterQ')?.value || '').trim(),
    batch: document.getElementById('vcrFilterBatch')?.value || 'all',
    status: document.getElementById('vcrFilterStatus')?.value || 'all',
    reseller: document.getElementById('vcrFilterReseller')?.value || 'all',
  };
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) vouchers(el);
}

function resetVoucherFilters() {
  _vcrPage = 1;
  _voucherChannel = 'all';
  _voucherBillMode = 'all';
  _voucherFilter = { batch: 'all', status: 'all', reseller: 'all', package_id: 'all', q: '' };
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) vouchers(el);
}

function quickFilterVoucherStatus(st) {
  _voucherTab = 'list';
  _vcrPage = 1;
  _voucherFilter.status = _voucherFilter.status === st ? 'all' : st;
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) vouchers(el);
}

function changeVoucherPageSize(val) {
  _vcrPageSize = Math.max(10, Number(val || 25));
  _vcrPage = 1;
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) vouchers(el);
}

function goVoucherPage(page) {
  _vcrPage = Math.max(1, Number(page || 1));
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) vouchers(el);
}

function filterVoucherByBatch(batchCode) {
  _voucherTab = 'list';
  _vcrPage = 1;
  _voucherFilter = { ..._voucherFilter, batch: batchCode };
  const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (el) vouchers(el);
}

function copyVoucherCred(text) {
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(text).then(() => toast(`Disalin: ${text}`, 'success')).catch(() => toast(text, 'info'));
  } else {
    toast(`Kode: ${text}`, 'info');
  }
}

async function markVoucherSold(id, code) {
  if (!confirm(`Tandai voucher ${code} sebagai terjual & aktif sekarang?`)) return;
  try {
    const res = await api('voucher_mark_sold', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (el) vouchers(el);
  } catch (err) { toast(err.message, 'error'); }
}

async function deleteVoucher(id, code, status = '') {
  const isUnused = status === 'unused';
  const msg = isUnused
    ? `Hapus voucher ${code}?\n\nVoucher ini akan dihapus beserta akun EXRadius-nya (jika terhubung ke tagihan kasbon reseller yang belum dibayar, total tagihan otomatis disesuaikan).`
    : `Hapus voucher ${code} (status: ${status || 'aktif'})?\n\nSesi WiFi aktif dan akses EXRadius akan langsung diputus dan dihapus permanen. Catatan pembayaran kas yang sudah masuk tetap terjaga.`;
  if (!confirm(msg)) return;
  try {
    const res = await api('voucher_delete', { method: 'POST', body: { id } });
    toast(res.message || `Voucher ${code} berhasil dihapus.`, 'success');
    const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (el) (_vcrRouteMode === 'free' ? free_vouchers(el) : vouchers(el));
  } catch (err) { toast(err.message, 'error'); }
}

async function deleteVoucherBatch(batchCode, unusedCount) {
  if (!confirm(`Retur & hapus ${unusedCount} voucher berstatus 'Siap Jual' (unused) pada batch ${batchCode} beserta data EXRadius-nya?\n\nTagihan Kasbon/Konsinyasi reseller (jika ada) akan otomatis menyesuaikan sisa voucher terjual, dan voucher yang sudah terjual/aktif TIDAK dihapus.`)) return;
  try {
    const res = await api('voucher_batch_delete', { method: 'POST', body: { batch_code: batchCode } });
    toast(res.message, 'success');
    if (_voucherFilter.batch === batchCode) _voucherFilter.batch = 'all';
    const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (el) vouchers(el);
  } catch (err) { toast(err.message, 'error'); }
}

async function payKasbonBatch(batchCode, amount) {
  if (!confirm(`Tandai Tagihan Batch ${batchCode} (${fmtRp(amount)}) sebagai LUNAS? Penerimaan akan langsung tercatat di Keuangan & Buku Kas.`)) return;
  try {
    const res = await api('voucher_kasbon_pay', { method: 'POST', body: { batch_code: batchCode } });
    toast(res.message, 'success');
    const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (el) vouchers(el);
  } catch (err) { toast(err.message, 'error'); }
}

function openVoucherProfileModalById(id) {
  const pf = (window._voucherProfilesCache || []).find(x => Number(x.id) === Number(id))
    || (state.cache.packages || []).find(x => Number(x.id) === Number(id));
  if (pf) openVoucherProfileModal(pf);
}

function openVoucherProfileModal(existing = null) {
  const p = existing || {};
  const isEdit = Boolean(p.id);
  const initFreeCust = Number(p.is_free_customer_profile || 0) === 1;
  const initUnlFree = Number(p.is_unlimited_free || 0) === 1;
  const initPrice = (initFreeCust || initUnlFree) ? 0 : Math.round(Number(p.price || 0));
  const initMargin = (initFreeCust || initUnlFree) ? 0 : Math.round(Number(p.reseller_margin || 0));
  const initRate = p.rate_limit_str || (p.speed_up_mbps || p.speed_down_mbps ? `${p.speed_up_mbps || 1}M/${p.speed_down_mbps || 1}M` : '');
  const initShared = Math.max(1, Number(p.shared_users || 1));
  const initPortal = isEdit ? Number(p.show_in_portal ?? 1) === 1 : true;
  const initKasbon = Number(p.require_kasbon || 0) === 1;

  const stdDurations = [
    ['30m', '30m (30 Menit)'],
    ['1h', '1h (1 Jam)'],
    ['2h', '2h (2 Jam)'],
    ['3h', '3h (3 Jam)'],
    ['6h', '6h (6 Jam)'],
    ['12h', '12h (12 Jam)'],
    ['1d', '1d (1 Hari / 24 Jam)'],
    ['2d', '2d (2 Hari)'],
    ['3d', '3d (3 Hari)'],
    ['7d', '7d (7 Hari / 1 Minggu)'],
    ['14d', '14d (14 Hari / 2 Minggu)'],
    ['30d', '30d (30 Hari / 1 Bulan)'],
  ];
  let initDur = String(p.session_duration || '').trim();
  const durAliases = { '60m': '1h', '24h': '1d', '48h': '2d', '72h': '3d', '168h': '7d', '336h': '14d', '720h': '30d' };
  if (durAliases[initDur]) initDur = durAliases[initDur];
  if (!initDur && isEdit && !initUnlFree && !initFreeCust) {
    initDur = p.validity_unit === 'hours' ? `${p.validity_days || 1}h` : `${p.validity_days || 1}d`;
    if (durAliases[initDur]) initDur = durAliases[initDur];
  }
  const isCustomDur = Boolean(initDur && !initUnlFree && !stdDurations.some(([k]) => k === initDur));

  openModal(`📄 ${isEdit ? 'Edit Profil Voucher' : 'Tambah Profil Voucher Baru'}`, `
    <div class="text-muted" style="font-size:12px;margin:-6px 0 14px;">Atur tarif, durasi sesi MikroTik, limit kecepatan, batas shared user, dan fee reseller.</div>
    <form id="vpForm">
      ${isEdit ? `<input type="hidden" name="id" value="${p.id}">` : ''}
      <input type="hidden" name="category" value="hotspot">
      <input type="hidden" name="is_voucher_profile" value="1">

      <label style="display:flex;align-items:flex-start;gap:10px;padding:12px 14px;border-radius:12px;background:rgba(168,85,247,0.08);border:1.5px solid rgba(168,85,247,0.35);margin-bottom:10px;cursor:pointer;">
        <input type="checkbox" id="vpFreeCustChk" name="is_free_customer_profile" value="1" ${initFreeCust ? 'checked' : ''} style="margin-top:3px;">
        <div>
          <div style="font-weight:700;font-size:13px;color:var(--purple);">Profil Khusus Hotspot Gratis Pelanggan</div>
          <div class="text-secondary" style="font-size:11.5px;line-height:1.45;margin-top:2px;">Voucher khusus 1 user hotspot gratis yang diberikan saat aktivasi pelanggan. Masa aktif otomatis mengikuti status aktif pelanggan.</div>
        </div>
      </label>

      <label style="display:flex;align-items:flex-start;gap:10px;padding:12px 14px;border-radius:12px;background:rgba(16,185,129,0.08);border:1.5px solid rgba(16,185,129,0.35);margin-bottom:14px;cursor:pointer;">
        <input type="checkbox" id="vpUnlFreeChk" name="is_unlimited_free" value="1" ${initUnlFree ? 'checked' : ''} style="margin-top:3px;">
        <div>
          <div style="font-weight:700;font-size:13px;color:var(--emerald);">∞ Voucher Gratis Tanpa Batas Durasi (Unlimited / Selamanya)</div>
          <div class="text-secondary" style="font-size:11.5px;line-height:1.45;margin-top:2px;">Voucher gratis aktif selamanya tanpa timeout durasi. Harga &amp; fee otomatis dikunci Rp 0 (khusus menu Voucher Gratis, tidak tampil di akun reseller).</div>
        </div>
      </label>

      <div class="form-group" style="margin-bottom:12px;">
        <label class="form-label">Nama Profil Voucher *</label>
        <input class="input" id="vpNameInp" name="name" required value="${esc(p.name || '')}" placeholder="Contoh: 1 Jam - Rp 3.000 / 1 Hari Unlimited">
      </div>

      <div class="form-group" style="margin-bottom:14px;">
        <label class="form-label">Deskripsi Profil (Opsional)</label>
        <textarea class="input" name="description" rows="2" placeholder="Contoh: Cocok untuk browsing cepat, streaming YouTube tanpa buffering">${esc(p.description || '')}</textarea>
      </div>

      <!-- TARIF & BAGI HASIL RESELLER / MITRA -->
      <div style="padding:14px;border-radius:14px;background:rgba(16,185,129,0.06);border:1.5px solid rgba(16,185,129,0.32);margin-bottom:14px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
          <div style="font-size:11.5px;font-weight:800;color:var(--emerald);text-transform:uppercase;letter-spacing:0.05em;">💲 TARIF &amp; BAGI HASIL RESELLER / MITRA</div>
          <span class="text-muted" style="font-size:11px;">Kalkulator Otomatis</span>
        </div>
        <div class="form-grid" style="margin-bottom:10px;">
          <div class="form-group" style="margin:0;">
            <label class="form-label">Harga Jual ke Pelanggan *</label>
            <div style="display:flex;align-items:center;gap:6px;">
              <span class="mono text-muted" style="font-size:12px;font-weight:700;">Rp</span>
              <input id="vpPriceInp" name="price" class="input mono" type="number" min="0" step="500" value="${initPrice}">
            </div>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label">Fee Reseller / Margin Mitra *</label>
            <div style="display:flex;align-items:center;gap:6px;">
              <span class="mono text-muted" style="font-size:12px;font-weight:700;">Rp</span>
              <input id="vpMarginInp" name="reseller_margin" class="input mono" type="number" min="0" step="100" value="${initMargin}">
            </div>
          </div>
        </div>
        <div style="padding:11px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border-strong);">
          <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:8px;text-align:center;margin-bottom:8px;">
            <div>
              <div class="text-muted" style="font-size:10px;font-weight:700;">HARGA JUAL</div>
              <div id="vpSumSell" class="mono" style="font-size:15px;font-weight:800;">${fmtRp(initPrice)}</div>
            </div>
            <div>
              <div class="text-muted" style="font-size:10px;font-weight:700;color:var(--accent);">MARGIN RESELLER</div>
              <div id="vpSumMargin" class="mono" style="font-size:15px;font-weight:800;color:var(--accent);">${fmtRp(initMargin)}</div>
            </div>
            <div>
              <div class="text-muted" style="font-size:10px;font-weight:700;color:var(--emerald);">MODAL RESELLER</div>
              <div id="vpSumModal" class="mono" style="font-size:15px;font-weight:800;color:var(--emerald);">${fmtRp(Math.max(0, initPrice - initMargin))}</div>
            </div>
          </div>
          <div id="vpMarginHint" class="text-secondary" style="font-size:11px;text-align:center;"></div>
        </div>
      </div>

      <!-- DURASI SESI (MIKROTIK FORMAT) -->
      <div class="form-group" style="margin-bottom:14px;">
        <label class="form-label">Durasi Sesi (MikroTik Format) *</label>
        <select id="vpDurSel" class="input">
          <option value="">-- Pilih Durasi --</option>
          ${stdDurations.map(([v, lbl]) => `<option value="${v}" ${initDur === v ? 'selected' : ''}>${esc(lbl)}</option>`).join('')}
          <option value="custom" ${isCustomDur ? 'selected' : ''}>Custom Durasi (mis. 5h / 45m / 90d)</option>
        </select>
        <input id="vpDurCustom" class="input mono" placeholder="Contoh: 45m, 5h, 15d" value="${isCustomDur ? esc(initDur) : ''}" style="margin-top:6px;display:${isCustomDur ? 'block' : 'none'};">
        <div id="vpDurUnlNote" style="display:none;margin-top:6px;padding:8px 10px;border-radius:9px;background:rgba(16,185,129,0.1);border:1px solid rgba(16,185,129,0.3);font-size:11.5px;color:var(--emerald);font-weight:700;">
          ∞ Unlimited / Selamanya (Session-Timeout EXRadius dihapus — aktif tanpa batas waktu)
        </div>
        <div id="vpDurFcNote" style="display:none;margin-top:6px;padding:8px 10px;border-radius:9px;background:rgba(168,85,247,0.1);border:1px solid rgba(168,85,247,0.3);font-size:11.5px;color:var(--purple);font-weight:700;">
          👤 Masa aktif otomatis mengikuti status layanan aktif pelanggan (PPPoE/Hotspot tetap aktif selama tidak terisolir)
        </div>
      </div>

      <!-- LIMIT RATE (KECEPATAN DOWNLOAD/UPLOAD) -->
      <div class="form-group" style="margin-bottom:14px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;gap:8px;flex-wrap:wrap;">
          <label class="form-label" style="margin:0;">Limit Rate (Kecepatan Download/Upload)</label>
          <span class="text-muted" style="font-size:11px;">Format: Upload/Download (Contoh: 1M/1M)</span>
        </div>
        <div style="display:flex;gap:8px;">
          <input id="vpRateInp" name="rate_limit_str" class="input mono" value="${esc(initRate)}" placeholder="Contoh: 1M/1M">
          <button type="button" id="vpRateCalcBtn" class="btn btn-ghost btn-sm" style="white-space:nowrap;">🧮 Kalkulator</button>
        </div>
        <div id="vpRateCalcBox" style="display:none;margin-top:8px;padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border-strong);">
          <div style="display:grid;grid-template-columns:1fr 1fr auto;gap:8px;align-items:end;">
            <div>
              <label class="form-label" style="font-size:11px;">Upload (Up)</label>
              <div style="display:flex;gap:4px;">
                <input id="vpCalcUpVal" class="input mono" type="number" min="64" value="1">
                <select id="vpCalcUpUnit" class="input" style="width:68px;"><option value="k">k</option><option value="M" selected>M</option></select>
              </div>
            </div>
            <div>
              <label class="form-label" style="font-size:11px;">Download (Down)</label>
              <div style="display:flex;gap:4px;">
                <input id="vpCalcDownVal" class="input mono" type="number" min="64" value="1">
                <select id="vpCalcDownUnit" class="input" style="width:68px;"><option value="k">k</option><option value="M" selected>M</option></select>
              </div>
            </div>
            <button type="button" id="vpCalcApplyBtn" class="btn btn-primary btn-sm">Terapkan</button>
          </div>
        </div>
        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:8px;">
          <span class="text-muted" style="font-size:11px;">Preset Cepat:</span>
          ${['512k/512k', '1M/1M', '2M/2M', '3M/3M', '5M/5M', '10M/10M'].map(r => `<button type="button" class="btn btn-ghost btn-sm" style="padding:2px 9px;font-size:11px;" data-vprate="${r}">${r}</button>`).join('')}
        </div>
      </div>

      <!-- SHARED USERS -->
      <div style="padding:12px 14px;border-radius:12px;background:var(--bg-surface);border:1px solid var(--border-strong);margin-bottom:12px;">
        <label class="form-label">Shared Users (Batas Perangkat Simultan) *</label>
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;">
          <input id="vpSharedInp" name="shared_users" class="input mono" type="number" min="1" max="50" value="${initShared}" style="max-width:130px;text-align:center;font-weight:800;">
          <span class="text-secondary" style="font-size:12.5px;">Perangkat bersamaan</span>
        </div>
        <div id="vpSharedBanner" style="padding:10px 12px;border-radius:10px;font-size:11.5px;line-height:1.45;"></div>
      </div>

      <!-- PORTAL BELI & KASBON FLAGS -->
      <label id="vpPortalCard" style="display:flex;align-items:flex-start;gap:10px;padding:12px 14px;border-radius:12px;background:rgba(16,185,129,0.08);border:1.5px solid rgba(16,185,129,0.35);margin-bottom:10px;cursor:pointer;">
        <input type="checkbox" id="vpPortalChk" name="show_in_portal" value="1" ${initPortal && !initFreeCust && !initUnlFree ? 'checked' : ''} style="margin-top:3px;">
        <div>
          <div style="font-weight:700;font-size:12.5px;color:var(--emerald);">Tampilkan di Portal Beli Voucher Login Page (/hotspot/beli)</div>
          <div class="text-secondary" style="font-size:11.5px;line-height:1.45;margin-top:2px;">Jika dicentang, pembeli yang terhubung ke WiFi Hotspot dapat membeli paket ini secara mandiri melalui halaman portal login MikroTik.</div>
        </div>
      </label>

      <label id="vpKasbonCard" style="display:flex;align-items:flex-start;gap:10px;padding:12px 14px;border-radius:12px;background:rgba(244,63,94,0.08);border:1.5px solid rgba(244,63,94,0.32);margin-bottom:16px;cursor:pointer;">
        <input type="checkbox" id="vpKasbonChk" name="require_kasbon" value="1" ${initKasbon ? 'checked' : ''} style="margin-top:3px;">
        <div>
          <div style="font-weight:700;font-size:12.5px;color:var(--rose);">⏳ Wajib Masuk Penagihan Kasbon (Generate System)</div>
          <div class="text-secondary" style="font-size:11.5px;line-height:1.45;margin-top:2px;">Jika diaktifkan, setiap voucher berbayar dari profil ini yang di-generate melalui <b>System / Kantor (tanpa Reseller)</b> akan <b>otomatis berstatus Kasbon</b> dan menerbitkan tagihan resmi di menu <b>Penagihan Kasbon</b>.</div>
        </div>
      </label>

      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding-top:12px;padding-bottom:4px;border-top:1px solid var(--border);">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" id="vpSaveBtn" class="btn btn-primary">${isEdit ? 'Simpan Perubahan Profil' : 'Simpan Profil'}</button>
      </div>
    </form>
  `, 660);

  const chkFreeCust = document.getElementById('vpFreeCustChk');
  const chkUnl = document.getElementById('vpUnlFreeChk');
  const inpPrice = document.getElementById('vpPriceInp');
  const inpMargin = document.getElementById('vpMarginInp');
  const sumSell = document.getElementById('vpSumSell');
  const sumMargin = document.getElementById('vpSumMargin');
  const sumModal = document.getElementById('vpSumModal');
  const marginHint = document.getElementById('vpMarginHint');
  const selDur = document.getElementById('vpDurSel');
  const inpDurCust = document.getElementById('vpDurCustom');
  const unlNote = document.getElementById('vpDurUnlNote');
  const inpRate = document.getElementById('vpRateInp');
  const inpShared = document.getElementById('vpSharedInp');
  const sharedBanner = document.getElementById('vpSharedBanner');
  const chkPortal = document.getElementById('vpPortalChk');
  const chkKasbon = document.getElementById('vpKasbonChk');

  const syncProfileModal = () => {
    const isFc = chkFreeCust.checked;
    const isUnl = chkUnl.checked;
    const isZeroLocked = isFc || isUnl;

    const curPrice = isZeroLocked ? 0 : Math.max(0, Number(inpPrice.value || 0));
    if (isZeroLocked) {
      inpPrice.value = 0;
      inpMargin.value = 0;
      inpPrice.readOnly = true;
      inpMargin.readOnly = true;
      inpPrice.style.opacity = '0.55';
      inpMargin.style.opacity = '0.55';
      chkPortal.checked = false;
      chkPortal.disabled = true;
      chkKasbon.checked = false;
      chkKasbon.disabled = true;
    } else {
      inpPrice.readOnly = false;
      inpMargin.readOnly = false;
      inpPrice.style.opacity = '1';
      inpMargin.style.opacity = '1';
      chkPortal.disabled = curPrice <= 0;
      if (curPrice <= 0) chkPortal.checked = false;
      chkKasbon.disabled = curPrice <= 0;
      if (curPrice <= 0) chkKasbon.checked = false;
    }

    const sell = Math.max(0, Number(inpPrice.value || 0));
    const marg = Math.max(0, Number(inpMargin.value || 0));
    const modal = Math.max(0, sell - marg);
    sumSell.textContent = fmtRp(sell);
    sumMargin.textContent = fmtRp(marg);
    sumModal.textContent = fmtRp(modal);
    const vpSaveBtnEl = document.getElementById('vpSaveBtn');
    if (marg > sell) {
      marginHint.innerHTML = '<span style="color:var(--rose);font-weight:700;">⚠ Fee Reseller tidak boleh melebihi Harga Jual ke Pelanggan!</span>';
      if (vpSaveBtnEl) vpSaveBtnEl.disabled = true;
    } else {
      if (vpSaveBtnEl) vpSaveBtnEl.disabled = false;
      const commWarning = (!isZeroLocked && sell > 0 && marg > sell * 0.6)
        ? '<div style="color:#b45309;font-size:10.5px;margin-top:3px;font-weight:700;">⚠ Generator voucher otomatis membatasi komisi maksimal 60% dari harga jual.</div>'
        : '';
      marginHint.innerHTML = `💡 Saat reseller generate voucher, saldo mereka dipotong <b>${fmtRp(modal)}</b> (Modal) dan mendapat keuntungan <b>${fmtRp(marg)}</b> per voucher.${commWarning}`;
    }

    const fcNote = document.getElementById('vpDurFcNote');
    if (isUnl) {
      selDur.disabled = true;
      selDur.style.display = 'none';
      inpDurCust.style.display = 'none';
      unlNote.style.display = 'block';
      if (fcNote) fcNote.style.display = 'none';
    } else if (isFc) {
      selDur.disabled = true;
      selDur.style.display = 'none';
      inpDurCust.style.display = 'none';
      unlNote.style.display = 'none';
      if (fcNote) fcNote.style.display = 'block';
    } else {
      selDur.disabled = false;
      selDur.style.display = 'block';
      unlNote.style.display = 'none';
      if (fcNote) fcNote.style.display = 'none';
      inpDurCust.style.display = selDur.value === 'custom' ? 'block' : 'none';
    }

    const sh = Math.max(1, Number(inpShared.value || 1));
    if (sh <= 1) {
      sharedBanner.style.background = 'rgba(245,158,11,0.1)';
      sharedBanner.style.border = '1px solid rgba(245,158,11,0.35)';
      sharedBanner.style.color = 'var(--text-main)';
      sharedBanner.innerHTML = `<div style="font-weight:700;color:var(--gold);margin-bottom:2px;">🔒 Proteksi Ketat 1 Perangkat Aktif (Strict Port-Limit &amp; Simultaneous-Use)</div>1 kode voucher ini hanya dapat digunakan oleh <b>1 HP/Laptop</b> dalam satu waktu. Jika perangkat kedua mencoba login saat voucher sedang aktif, router MikroTik dan RADIUS akan <b>langsung menolak login</b>.`;
    } else {
      sharedBanner.style.background = 'rgba(56,189,248,0.1)';
      sharedBanner.style.border = '1px solid rgba(56,189,248,0.35)';
      sharedBanner.style.color = 'var(--text-main)';
      sharedBanner.innerHTML = `<div style="font-weight:700;color:var(--accent);margin-bottom:2px;">👥 Mode Multi-Perangkat (${sh} Perangkat Simultan)</div>1 kode voucher ini dapat dipakai bersama hingga <b>${sh} perangkat</b> secara simultan sesuai batas Simultaneous-Use EXRadius.`;
    }
  };

  chkFreeCust.addEventListener('change', () => {
    if (chkFreeCust.checked) {
      chkUnl.checked = false;
      inpShared.value = 1;
    }
    syncProfileModal();
  });
  chkUnl.addEventListener('change', () => {
    if (chkUnl.checked) chkFreeCust.checked = false;
    syncProfileModal();
  });
  [inpPrice, inpMargin, inpShared].forEach(el => el.addEventListener('input', syncProfileModal));
  selDur.addEventListener('change', syncProfileModal);

  document.getElementById('vpRateCalcBtn').addEventListener('click', () => {
    const box = document.getElementById('vpRateCalcBox');
    box.style.display = box.style.display === 'none' ? 'block' : 'none';
  });
  document.getElementById('vpCalcApplyBtn').addEventListener('click', () => {
    const uv = Math.max(1, Number(document.getElementById('vpCalcUpVal').value || 1));
    const uu = document.getElementById('vpCalcUpUnit').value || 'M';
    const dv = Math.max(1, Number(document.getElementById('vpCalcDownVal').value || 1));
    const du = document.getElementById('vpCalcDownUnit').value || 'M';
    inpRate.value = `${uv}${uu}/${dv}${du}`;
    document.getElementById('vpRateCalcBox').style.display = 'none';
  });
  document.querySelectorAll('#vpForm [data-vprate]').forEach(btn => {
    btn.addEventListener('click', () => {
      inpRate.value = btn.getAttribute('data-vprate') || '';
    });
  });

  syncProfileModal();

  document.getElementById('vpForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const sell = Math.max(0, Number(inpPrice.value || 0));
    const marg = Math.max(0, Number(inpMargin.value || 0));
    if (!chkUnl.checked && !chkFreeCust.checked && marg > sell) {
      toast('Fee Reseller / Margin Mitra tidak boleh melebihi Harga Jual.', 'error');
      return;
    }
    const durVal = chkUnl.checked ? 'unlimited' : (chkFreeCust.checked ? '' : (selDur.value === 'custom' ? (inpDurCust.value || '').trim() : selDur.value));
    if (!chkUnl.checked && !chkFreeCust.checked) {
      if (!durVal) {
        toast('Pilih Durasi Sesi (MikroTik Format) terlebih dahulu.', 'error');
        return;
      }
      if (!/^(\d+[smhdw])+$/i.test(durVal)) {
        toast('Format Durasi Sesi tidak valid. Gunakan angka + satuan (contoh: 30m, 3h, 1d, 7d).', 'error');
        return;
      }
    }
    const rawRate = (inpRate.value || '').trim();
    if (rawRate && !/^\d+(?:\.\d+)?[kKmMgG]?\s*\/\s*\d+(?:\.\d+)?[kKmMgG]?(\s+.*)?$/.test(rawRate)) {
      toast('Format Limit Rate tidak valid. Contoh: 1M/1M atau 512k/2M.', 'error');
      return;
    }
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    body.is_free_customer_profile = chkFreeCust.checked ? 1 : 0;
    body.is_unlimited_free = chkUnl.checked ? 1 : 0;
    body.show_in_portal = chkPortal.checked ? 1 : 0;
    body.require_kasbon = chkKasbon.checked ? 1 : 0;
    body.session_duration = durVal;
    const btn = document.getElementById('vpSaveBtn');
    if (btn) { btn.disabled = true; btn.textContent = '⏳ Menyimpan Profil...'; }
    try {
      const res = await api('voucher_profile_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      await App.prefetchReferenceData();
      if (state.route === 'vouchers') {
        _voucherTab = 'profiles';
        const el = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
        if (el) vouchers(el);
      } else {
        navigate(state.route || 'packages');
      }
    } catch (err) {
      toast(err.message, 'error');
      if (btn) { btn.disabled = false; btn.textContent = isEdit ? 'Simpan Perubahan Profil' : 'Simpan Profil'; }
    }
  });
}

async function openVoucherModal(preselectPkgId = null, modeOrTariff = null) {
  const initTariffFree = modeOrTariff === 'free' || (modeOrTariff && modeOrTariff.tariff === 'free');
  const initTabMode = (modeOrTariff && typeof modeOrTariff === 'object' && modeOrTariff.tab === 'batch') ? 'batch' : 'single';
  if (!state.cache.packages || !state.cache.packages.length) {
    try { const p = await api('packages'); state.cache.packages = p.data || []; } catch (_) {}
  }
  if (!window._voucherResellerAgentsCache) {
    try {
      const vRes = await api('vouchers');
      window._voucherResellerAgentsCache = vRes.data?.reseller_agents || [];
      if (vRes.data?.resellers) _voucherResellersCache = vRes.data.resellers;
      if (vRes.data?.profiles) window._voucherProfilesCache = vRes.data.profiles;
    } catch (_) {
      window._voucherResellerAgentsCache = [];
    }
  }

  const allPkgs = state.cache.packages || [];
  const hsPkgs = allPkgs.filter(p => p.category === 'hotspot');
  const pkgOptions = hsPkgs.length ? hsPkgs : allPkgs;
  const resellerAgents = window._voucherResellerAgentsCache || [];
  const ispBrand = ((state.branding && state.branding.isp_name) || state.ispName || 'VizBill').trim() || 'VizBill';
  const ispDnsSlug = ispBrand.toLowerCase().replace(/[^a-z0-9]/g, '') || 'vizbill';
  const defaultVoucherDns = `wifi.${ispDnsSlug}.net`;
  const firstPkg = (preselectPkgId && pkgOptions.find(p => Number(p.id) === Number(preselectPkgId))) || pkgOptions[0] || { id: 0, name: 'Hotspot 24 Jam', price: 5000, validity_days: 1, validity_unit: 'days', shared_users: 1, mikrotik_profile: 'PROF-HS-24H', speed_down_mbps: 10, speed_up_mbps: 5 };
  const defaultHours = firstPkg.validity_unit === 'hours' ? Number(firstPkg.validity_days || 24) : Number(firstPkg.validity_days || 1) * 24;

  const genRandCode = (mode = 'alnum_upper', len = 7) => {
    const sets = {
      digits_only: '0123456789',
      alpha_lower: 'abcdefghjkmnpqrstuvwxyz',
      alnum_lower: 'abcdefghjkmnpqrstuvwxyz23456789',
      alnum_upper: 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789',
    };
    const s = sets[mode] || sets.alnum_upper;
    let out = '';
    for (let i = 0; i < len; i++) out += s[Math.floor(Math.random() * s.length)];
    return out;
  };

  const initSingleCode = genRandCode('alnum_upper', 7);
  const initSinglePass = genRandCode('alnum_upper', 6);
  const initSinglePkgId = preselectPkgId ? String(preselectPkgId) : (firstPkg && firstPkg.id ? String(firstPkg.id) : '');

  const fmtShortDur = (p) => {
    if (!p) return '-';
    if (Number(p.is_unlimited_free || 0) === 1) return '∞ Unlimited';
    if (p.session_duration) return p.session_duration;
    return p.validity_unit === 'hours' ? `${p.validity_days || 1}h` : `${p.validity_days || 1}d`;
  };

  const resellerSelectOptions = `
    <option value="">-- System (Tanpa Reseller) --</option>
    ${resellerAgents.map(a => `<option value="agent:${a.id}" data-id="${a.id}" data-name="${esc(a.name)}" data-disc="${Number(a.voucher_discount_pct || 0)}" data-balance="${Number(a.balance || 0)}" data-limit="${Number(a.credit_limit || 0)}" data-scheme="${esc(a.voucher_payment_scheme || 'flexible')}" data-pkgs="${esc(JSON.stringify(a.allowed_package_ids || []))}">${esc(a.name)} (Saldo: ${fmtRp(a.balance || 0)})${a.voucher_payment_scheme === 'konsinyasi' ? ' • Konsinyasi' : ''}</option>`).join('')}
    ${(_voucherResellersCache || []).filter(n => !resellerAgents.some(a => a.name === n)).map(n => `<option value="name:${esc(n)}" data-id="" data-name="${esc(n)}" data-disc="0" data-balance="0" data-limit="0" data-scheme="flexible" data-pkgs="[]">${esc(n)}</option>`).join('')}
  `;

  openModal('🎫 Generator Voucher Hotspot', `
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin:-8px 0 10px;">
      <span class="text-muted" style="font-size:12px;">Buat voucher kustom satuan atau cetak voucher massal otomatis</span>
      <span class="badge badge-info" style="font-size:10px;">MikroTik / RADIUS</span>
    </div>

    <!-- Tab Switcher -->
    <div style="display:flex;gap:8px;border-bottom:1.5px solid var(--border);margin-bottom:12px;padding-bottom:8px;">
      <button type="button" id="vgTabSingle" class="btn btn-primary btn-sm" style="gap:6px;">
        <span>👤 Single Voucher (Satuan)</span>
        <span class="badge" style="background:rgba(255,255,255,0.18);color:inherit;font-size:9.5px;padding:1px 6px;">Kustom</span>
      </button>
      <button type="button" id="vgTabBatch" class="btn btn-ghost btn-sm" style="gap:6px;">
        <span>🖨 Generate Massal (Batch)</span>
        <span class="badge badge-muted" style="font-size:9.5px;padding:1px 6px;">Otomatis</span>
      </button>
    </div>

    <!-- ================= TAB 1: SINGLE VOUCHER (SATUAN KUSTOM) ================= -->
    <form id="vcrSingleForm">
      <div class="form-grid" style="gap:14px;align-items:start;">
        <!-- Left Column -->
        <div style="display:flex;flex-direction:column;gap:12px;">
          <div class="form-group" style="margin:0;">
            <label class="form-label">PILIH PROFIL PAKET HOTSPOT *</label>
            <select class="input" id="vsPkgSel" name="package_id">
              <option value="">-- Pilih Profil Paket --</option>
              ${pkgOptions.map(p => {
                const h = fmtShortDur(p);
                return `<option value="${p.id}" ${initSinglePkgId === String(p.id) ? 'selected' : ''}>${esc(p.name)} • Durasi: ${esc(h)} • Tarif: ${Number(p.price || 0) <= 0 ? 'Gratis' : fmtRp(p.price)}</option>`;
              }).join('')}
            </select>
          </div>

          <div class="form-group" style="margin:0;">
            <label class="form-label">JENIS TARIF VOUCHER *</label>
            <input type="hidden" id="vsTariffHid" name="tariff_mode" value="paid">
            <div class="inv-radio-grid-2" id="vsTariffCards">
              <button type="button" class="inv-radio-card active" data-val="paid" style="padding:9px 11px;">
                <div><b style="font-size:12.5px;">💰 Berbayar</b><div class="text-muted" style="font-size:10.5px;">Sesuai tarif</div></div>
                <span class="inv-radio-dot">✓</span>
              </button>
              <button type="button" class="inv-radio-card" data-val="free" style="padding:9px 11px;">
                <div><b style="font-size:12.5px;">🎁 Gratis</b><div class="text-muted" style="font-size:10.5px;">Rp 0 / Free</div></div>
                <span class="inv-radio-dot">✓</span>
              </button>
            </div>
          </div>

          <div class="form-group" style="margin:0;">
            <label class="form-label">FORMAT KREDENSIAL LOGIN *</label>
            <input type="hidden" id="vsCredModeHid" name="user_mode" value="same">
            <div class="inv-radio-grid-2" id="vsCredModeCards">
              <button type="button" class="inv-radio-card active" data-val="same" style="padding:8px 10px;">
                <span style="font-size:12px;font-weight:700;">👤 User = Password</span>
              </button>
              <button type="button" class="inv-radio-card" data-val="separate" style="padding:8px 10px;">
                <span style="font-size:12px;font-weight:700;">🔑 User &amp; Pass Beda</span>
              </button>
            </div>
          </div>

          <div style="padding:11px 12px;border-radius:12px;background:var(--bg-elevated);border:1px solid var(--border-strong);">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
              <label class="form-label" style="margin:0;">Username / Kode Login *</label>
              <button type="button" id="vsRandCodeBtn" class="btn btn-ghost btn-sm" style="padding:2px 8px;font-size:11px;color:var(--accent);">↻ Acak</button>
            </div>
            <input id="vsCodeInp" name="custom_code" class="input mono" required maxlength="40" value="${esc(initSingleCode)}" placeholder="Contoh: VCSJYG5" style="font-size:15px;font-weight:800;letter-spacing:0.06em;">
            <div id="vsCodeHint" style="display:none;margin-top:4px;font-size:10.5px;color:var(--rose);font-weight:600;"></div>
            <div id="vsPassWrap" style="display:none;margin-top:10px;padding-top:8px;border-top:1px dashed var(--border);">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:5px;">
                <label class="form-label" style="margin:0;">Password Login *</label>
                <button type="button" id="vsRandPassBtn" class="btn btn-ghost btn-sm" style="padding:2px 8px;font-size:11px;color:var(--gold);">🎲 Acak</button>
              </div>
              <input id="vsPassInp" name="custom_password" class="input mono" maxlength="40" value="${esc(initSinglePass)}" placeholder="Min. 3 karakter" style="font-weight:700;">
            </div>
          </div>
        </div>

        <!-- Right Column -->
        <div style="display:flex;flex-direction:column;gap:12px;">
          <div style="padding:11px 13px;border-radius:12px;background:rgba(16,185,129,0.08);border:1.5px solid rgba(16,185,129,0.32);">
            <div style="font-size:12px;font-weight:700;color:var(--emerald);margin-bottom:8px;">💬 Data Pembeli (Opsional — untuk kirim WA)</div>
            <div class="form-grid" style="gap:8px;">
              <div class="form-group" style="margin:0;">
                <label class="form-label" style="font-size:11px;">Nama Pembeli</label>
                <input id="vsBuyerName" name="buyer_name" class="input" placeholder="Contoh: Budi">
              </div>
              <div class="form-group" style="margin:0;">
                <label class="form-label" style="font-size:11px;">No. WhatsApp</label>
                <input id="vsBuyerPhone" name="buyer_phone" class="input mono" placeholder="Contoh: 08123456789">
              </div>
            </div>
          </div>

          <div style="padding:11px 13px;border-radius:12px;background:var(--bg-elevated);border:1px solid var(--border-strong);">
            <label class="form-label">Peruntukan Reseller (Opsional)</label>
            <select id="vsResellerSel" class="input" style="margin-bottom:10px;">
              ${resellerSelectOptions}
            </select>

            <div id="vsResellerPayWrap" style="display:none;">
              <label class="form-label" style="font-size:11.5px;margin-bottom:6px;">Metode Pembayaran Reseller:</label>
              <input type="hidden" id="vsResellerPayHid" name="reseller_pay_method" value="saldo">
              <div class="inv-radio-grid-2" id="vsResellerPayCards" style="gap:7px;">
                <button type="button" class="inv-radio-card active" data-val="saldo" style="padding:7px 10px;justify-content:flex-start;gap:7px;">
                  <span class="inv-radio-dot" style="margin-left:0;">✓</span>
                  <span style="font-size:12px;font-weight:700;">💳 Saldo</span>
                </button>
                <button type="button" class="inv-radio-card" data-val="tunai" style="padding:7px 10px;justify-content:flex-start;gap:7px;">
                  <span class="inv-radio-dot" style="margin-left:0;">✓</span>
                  <span style="font-size:12px;font-weight:700;color:var(--emerald);">💵 Tunai</span>
                </button>
                <button type="button" class="inv-radio-card" data-val="kasbon" style="padding:7px 10px;justify-content:flex-start;gap:7px;">
                  <span class="inv-radio-dot" style="margin-left:0;">✓</span>
                  <span style="font-size:12px;font-weight:700;color:var(--rose);">⏳ Kasbon</span>
                </button>
                <button type="button" class="inv-radio-card" data-val="konsinyasi" style="padding:7px 10px;justify-content:flex-start;gap:7px;">
                  <span class="inv-radio-dot" style="margin-left:0;">✓</span>
                  <span style="font-size:12px;font-weight:700;color:#0284c7;">🤝 Konsinyasi</span>
                </button>
              </div>
              <div id="vsResellerPayNote" style="margin-top:8px;font-size:11px;line-height:1.45;padding:6px 9px;border-radius:8px;display:none;"></div>
            </div>

            <div id="vsOfficePayWrap">
              <label class="form-label" style="font-size:11.5px;">Status Pembayaran Kantor:</label>
              <input type="hidden" id="vsOfficePayHid" name="office_payment_status" value="paid">
              <div class="inv-radio-grid-2" id="vsOfficePayCards">
                <button type="button" class="inv-radio-card active" data-val="paid" style="padding:8px 10px;">
                  <span style="font-size:12px;font-weight:700;">⚡ Lunas / System</span>
                  <span class="inv-radio-dot">✓</span>
                </button>
                <button type="button" class="inv-radio-card" data-val="kasbon" style="padding:8px 10px;">
                  <span style="font-size:12px;font-weight:700;">⏳ Kasbon / Belum Bayar</span>
                  <span class="inv-radio-dot">✓</span>
                </button>
              </div>
            </div>
          </div>

          <!-- Dark Live Preview Card -->
          <div style="padding:13px 14px;border-radius:13px;background:linear-gradient(135deg,#0f172a,#1e1b4b);border:1.5px solid rgba(99,102,241,0.35);color:#f8fafc;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
              <span style="font-size:10px;font-weight:800;letter-spacing:0.08em;color:#34d399;">● LIVE PREVIEW</span>
              <span id="vsPrevPriceBadge" class="badge mono" style="background:rgba(59,130,246,0.28);color:#93c5fd;font-size:11px;font-weight:800;">Rp 0</span>
            </div>
            <div style="display:flex;justify-content:space-between;align-items:flex-end;gap:10px;">
              <div style="min-width:0;">
                <div style="font-size:12.5px;color:#cbd5e1;">Username: <b id="vsPrevCode" class="mono" style="font-size:15px;color:#ffffff;letter-spacing:0.06em;">${esc(initSingleCode)}</b></div>
                <div id="vsPrevPassLine" style="display:none;font-size:12px;color:#cbd5e1;margin-top:2px;">Password: <b id="vsPrevPass" class="mono" style="color:#fcd34d;"></b></div>
                <div id="vsPrevModeTxt" style="font-size:10.5px;color:#94a3b8;font-style:italic;margin-top:3px;">User = Password</div>
              </div>
              <div style="text-align:right;flex-shrink:0;">
                <div id="vsPrevPkgName" style="font-weight:800;font-size:12.5px;color:#ffffff;">Pilih Profil</div>
                <div id="vsPrevMeta" class="mono" style="font-size:10px;color:#94a3b8;margin-top:2px;">-</div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:14px;padding-top:12px;padding-bottom:4px;border-top:1px solid var(--border);">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" id="vsSubmitBtn" class="btn btn-primary" ${initSinglePkgId ? '' : 'disabled'}>Buat 1 Voucher</button>
      </div>
    </form>

    <!-- ================= TAB 2: GENERATE MASSAL (BATCH OTOMATIS) ================= -->
    <form id="vcrForm" style="display:none;">
      <!-- Row 1: Profil & Jenis Tarif -->
      <div class="form-grid" style="gap:12px;margin-bottom:12px;align-items:start;">
        <div class="form-group" style="margin:0;">
          <label class="form-label" style="font-size:11px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;">PILIH PROFIL <span style="color:#ef4444;">*</span></label>
          <select class="input" name="package_id" id="vcrPkg">
            ${pkgOptions.map(p => `<option value="${p.id}" ${Number(p.id) === Number(firstPkg.id) ? 'selected' : ''}>${esc(p.name)} (${Number(p.price || 0) <= 0 ? 'Gratis' : fmtRp(p.price)})</option>`).join('')}
          </select>
        </div>
        <div class="form-group" style="margin:0;">
          <label class="form-label" style="font-size:11px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;">JENIS TARIF <span style="color:#ef4444;">*</span></label>
          <input type="hidden" id="vcrTariffHid" name="tariff_mode" value="${initTariffFree ? 'free' : 'paid'}">
          <div class="inv-radio-grid-2" id="vcrTariffCards" style="gap:8px;">
            <button type="button" class="inv-radio-card ${initTariffFree ? '' : 'active'}" data-val="paid" style="padding:8px 12px;justify-content:flex-start;gap:8px;">
              <span class="vcr-radio-dot"></span>
              <span style="font-size:12.5px;font-weight:700;">💰 Berbayar</span>
            </button>
            <button type="button" class="inv-radio-card ${initTariffFree ? 'active' : ''}" data-val="free" style="padding:8px 12px;justify-content:flex-start;gap:8px;">
              <span class="vcr-radio-dot"></span>
              <span style="font-size:12.5px;font-weight:700;">🎁 Gratis</span>
            </button>
          </div>
        </div>
      </div>

      <!-- Row 2: Jumlah Generate -->
      <div class="form-group" style="margin-bottom:12px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:5px;gap:8px;flex-wrap:wrap;">
          <label class="form-label" style="margin:0;font-size:11px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;">JUMLAH GENERATE <span style="color:#ef4444;">*</span></label>
          <div style="display:flex;gap:5px;">
            ${[10, 25, 50, 100].map(q => `<button type="button" class="vcr-qty-pill ${q === 10 ? 'active' : ''}" data-vqty="${q}">${q}</button>`).join('')}
          </div>
        </div>
        <input class="input mono" type="number" min="1" max="500" name="qty" id="vcrQty" value="10" required style="font-weight:700;">
      </div>

      <!-- Row 3: Panjang Karakter & Prefix -->
      <div class="form-grid" style="gap:12px;margin-bottom:12px;">
        <div class="form-group" style="margin:0;">
          <label class="form-label" style="font-size:11px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;">PANJANG KARAKTER <span style="color:#ef4444;">*</span></label>
          <input class="input mono" type="number" min="4" max="10" name="code_length" id="vcrLen" value="6" style="font-weight:700;">
        </div>
        <div class="form-group" style="margin:0;">
          <label class="form-label" style="font-size:11px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;">PREFIX (OPSIONAL)</label>
          <input class="input mono" name="prefix" id="vcrPrefix" value="" maxlength="6" placeholder="CONTOH: VC" style="text-transform:uppercase;">
        </div>
      </div>

      <!-- Row 4: Kombinasi & Tipe Login -->
      <div class="form-grid" style="gap:12px;margin-bottom:12px;">
        <div class="form-group" style="margin:0;">
          <label class="form-label" style="font-size:11px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;">KOMBINASI <span style="color:#ef4444;">*</span></label>
          <select class="input" name="char_mode" id="vcrCharMode">
            <option value="alnum_upper" selected>Huruf Besar &amp; Angka (A1B2C)</option>
            <option value="digits_only">Angka Saja (0-9)</option>
            <option value="alpha_lower">Huruf Kecil Saja (a-z)</option>
            <option value="alnum_lower">Huruf Kecil &amp; Angka (a1b2c)</option>
          </select>
        </div>
        <div class="form-group" style="margin:0;">
          <label class="form-label" style="font-size:11px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;">TIPE LOGIN <span style="color:#ef4444;">*</span></label>
          <select class="input" name="user_mode" id="vcrUserMode">
            <option value="same" selected>Satu Kode (User = Password)</option>
            <option value="separate">Username &amp; Password Terpisah</option>
          </select>
        </div>
      </div>

      <!-- Box Generate Untuk Reseller (Opsional) -->
      <div id="vcrResellerSection" style="padding:12px 14px;border-radius:12px;background:var(--bg-elevated);border:1.5px solid var(--border-strong);margin-bottom:10px;">
        <label class="form-label" style="font-size:11.5px;font-weight:700;margin-bottom:6px;">Generate Untuk Reseller (Opsional)</label>
        <select class="input" id="vcrResellerSel">
          ${resellerSelectOptions}
        </select>
        <input type="hidden" name="reseller_id" id="vcrResellerIdHid" value="">
        <input type="hidden" name="reseller_name" id="vcrReseller" value="">

        <!-- Office Payment (when System / Tanpa Reseller selected) -->
        <div id="vcrBatchOfficePayWrap" style="margin-top:10px;padding-top:10px;border-top:1px solid var(--border);">
          <label class="form-label" style="font-size:11.5px;font-weight:600;margin-bottom:7px;">Status Pembayaran Kantor:</label>
          <input type="hidden" id="vcrBatchOfficePay" name="office_payment_status" value="paid">
          <div class="inv-radio-grid-2" id="vcrBatchOfficePayCards" style="gap:8px;">
            <button type="button" class="inv-radio-card active" data-val="paid" style="padding:8px 12px;justify-content:flex-start;gap:8px;">
              <span class="vcr-radio-dot"></span>
              <span style="font-size:12px;font-weight:700;">⚡ Otomatis / System</span>
            </button>
            <button type="button" class="inv-radio-card" data-val="kasbon" style="padding:8px 12px;justify-content:flex-start;gap:8px;">
              <span class="vcr-radio-dot"></span>
              <span style="font-size:12px;font-weight:700;color:#be123c;">⏳ Kasbon / Belum Bayar</span>
            </button>
          </div>
        </div>

        <!-- Reseller Payment (when Reseller selected) -->
        <div id="vcrBatchResellerPayWrap" style="display:none;margin-top:10px;padding-top:10px;border-top:1px solid var(--border);">
          <label class="form-label" style="font-size:11.5px;font-weight:600;margin-bottom:7px;">Metode Pembayaran Reseller:</label>
          <input type="hidden" id="vcrBatchResellerPayHid" name="reseller_pay_method" value="saldo">
          <div class="inv-radio-grid-2" id="vcrBatchResellerPayCards" style="gap:8px;">
            <button type="button" class="inv-radio-card active" data-val="saldo" style="padding:8px 12px;justify-content:flex-start;gap:8px;">
              <span class="vcr-radio-dot"></span>
              <span style="font-size:12px;font-weight:700;">💳 Potong Saldo</span>
            </button>
            <button type="button" class="inv-radio-card" data-val="tunai" style="padding:8px 12px;justify-content:flex-start;gap:8px;">
              <span class="vcr-radio-dot"></span>
              <span style="font-size:12px;font-weight:700;color:#047857;">💵 Bayar Tunai (Beli Putus)</span>
            </button>
            <button type="button" class="inv-radio-card" data-val="kasbon" style="padding:8px 12px;justify-content:flex-start;gap:8px;">
              <span class="vcr-radio-dot"></span>
              <span style="font-size:12px;font-weight:700;color:#be123c;">⏳ Kasbon / Tempo</span>
            </button>
            <button type="button" class="inv-radio-card" data-val="konsinyasi" style="padding:8px 12px;justify-content:flex-start;gap:8px;">
              <span class="vcr-radio-dot"></span>
              <span style="font-size:12px;font-weight:700;color:#0284c7;">🤝 Konsinyasi (Titip Jual)</span>
            </button>
          </div>
          <div id="vcrBatchDueDateWrap" style="display:none;margin-top:8px;">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <label class="form-label" style="margin:0;font-size:11px;white-space:nowrap;">Jatuh Tempo Tagihan:</label>
              <input type="date" class="input mono" name="due_date" id="vcrBatchDueDate" value="${new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10)}" style="max-width:165px;height:30px;padding:3px 8px;font-size:11.5px;">
            </div>
          </div>
          <div id="vcrBatchResellerPayNote" style="margin-top:8px;font-size:11px;line-height:1.45;padding:6px 10px;border-radius:8px;display:none;"></div>
        </div>
      </div>

      <!-- Compact Summary & Collapsible Options Bar -->
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;padding:6px 10px;border-radius:10px;background:rgba(15,23,42,0.03);border:1px solid var(--border);margin-bottom:10px;">
        <div id="vcrBatchSummaryLine" style="font-size:11px;color:var(--text-secondary);"></div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <label style="display:inline-flex;align-items:center;gap:5px;font-size:11px;cursor:pointer;color:var(--text-secondary);">
            <input type="checkbox" id="vcrAutoPrint" checked>
            <span>🖨 Cetak</span>
          </label>
          <button type="button" id="vcrAdvToggleBtn" class="btn btn-ghost btn-sm" style="padding:2px 9px;font-size:11px;border:1px solid var(--border-strong);">⚙ Lanjutan &amp; Preview ▾</button>
        </div>
      </div>

      <!-- Collapsible Advanced, WA Pembeli & Preview Panel -->
      <div id="vcrAdvPanel" style="display:none;padding:12px;border-radius:12px;background:var(--bg-elevated);border:1px solid var(--border-strong);margin-bottom:12px;">
        <div class="form-grid" style="gap:10px;margin-bottom:10px;">
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:11px;">Harga Jual / Lembar (Rp)</label>
            <input class="input mono" type="number" min="0" step="500" name="price" id="vcrPrice" value="${Math.round(Number(firstPkg.price || 5000))}">
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:11px;">Masa Aktif (Jam)</label>
            <input class="input mono" type="number" min="1" max="8760" name="validity_hours" id="vcrHours" value="${defaultHours}">
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:11px;">Komisi / Margin Reseller (%)</label>
            <input class="input mono" type="number" min="0" max="60" step="0.5" name="reseller_commission_pct" id="vcrComm" value="0">
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:11px;">Shared Users / Voucher</label>
            <input class="input mono" type="number" min="1" max="50" name="shared_users" id="vcrShared" value="${Number(firstPkg.shared_users || 1)}">
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:11px;">Kuota Data (MB, 0 = Unlimited)</label>
            <input class="input mono" type="number" min="0" step="256" name="quota_mb" id="vcrQuota" value="0">
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:11px;">DNS Login &amp; Format Cetak</label>
            <div style="display:flex;gap:6px;">
              <input class="input mono" name="dns_name" id="vcrDns" value="${esc(defaultVoucherDns)}" placeholder="wifi.domain.net" style="flex:1;">
              <select id="vcrPrintCols" class="input" style="width:auto;font-size:11px;">
                <option value="3">3-Kolom</option>
                <option value="4">4-Kolom</option>
              </select>
            </div>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:11px;">Nama Pembeli (WA Opsional)</label>
            <input id="vcrBuyerName" name="buyer_name" class="input" placeholder="Contoh: Budi">
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:11px;">No. WhatsApp Pembeli</label>
            <input id="vcrBuyerPhone" name="buyer_phone" class="input mono" placeholder="08123456789">
          </div>
          <div class="form-group full" style="margin:0;">
            <label class="form-label" style="font-size:11px;">Catatan Batch (Opsional)</label>
            <input class="input" name="comment" id="vcrComment" placeholder="Contoh: Titip Warung Kopi Blok B">
          </div>
        </div>
        <div class="grid-2" style="gap:10px;">
          <div style="padding:10px 12px;border-radius:10px;background:rgba(56,189,248,0.06);border:1px solid rgba(56,189,248,0.28);">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
              <span style="font-size:10px;font-weight:800;color:var(--accent);">🎫 PREVIEW KARTU</span>
              <button type="button" class="btn btn-ghost btn-sm" id="vcrRerollBtn" style="padding:1px 7px;font-size:10px;">🔄 Acak</button>
            </div>
            <div id="vcrCardPreview" style="background:var(--bg-card);border:1px dashed rgba(56,189,248,0.45);border-radius:8px;padding:8px 10px;"></div>
          </div>
          <div style="padding:10px 12px;border-radius:10px;background:rgba(16,185,129,0.06);border:1px solid rgba(16,185,129,0.28);">
            <div style="font-size:10px;font-weight:800;color:var(--emerald);margin-bottom:6px;">💰 RINCIAN MODAL &amp; RADIUS</div>
            <div id="vcrFinPreview" style="font-size:11.5px;line-height:1.55;"></div>
          </div>
        </div>
      </div>

      <!-- Footer -->
      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding-top:12px;padding-bottom:2px;border-top:1px solid var(--border);">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" id="vcrSubmitBtn" class="btn btn-primary" style="background:linear-gradient(135deg,#4f46e5,#4338ca);border-color:#4338ca;min-width:170px;">Generate 10 Voucher</button>
      </div>
    </form>
  `, 820);

  // Tab switching
  const tabSingleBtn = document.getElementById('vgTabSingle');
  const tabBatchBtn = document.getElementById('vgTabBatch');
  const singleForm = document.getElementById('vcrSingleForm');
  const form = document.getElementById('vcrForm');

  const switchGenMode = (m) => {
    const isSingle = m === 'single';
    singleForm.style.display = isSingle ? 'block' : 'none';
    form.style.display = isSingle ? 'none' : 'block';
    tabSingleBtn.className = isSingle ? 'btn btn-primary btn-sm' : 'btn btn-ghost btn-sm';
    tabBatchBtn.className = !isSingle ? 'btn btn-primary btn-sm' : 'btn btn-ghost btn-sm';
  };
  tabSingleBtn.addEventListener('click', () => switchGenMode('single'));
  tabBatchBtn.addEventListener('click', () => switchGenMode('batch'));

  // ================= TAB 1 WIRING (SINGLE VOUCHER) =================
  const vsPkgSel = document.getElementById('vsPkgSel');
  const vsTariffHid = document.getElementById('vsTariffHid');
  const vsCredModeHid = document.getElementById('vsCredModeHid');
  const vsCodeInp = document.getElementById('vsCodeInp');
  const vsPassWrap = document.getElementById('vsPassWrap');
  const vsPassInp = document.getElementById('vsPassInp');
  const vsResellerSel = document.getElementById('vsResellerSel');
  const vsResellerPayWrap = document.getElementById('vsResellerPayWrap');
  const vsResellerPayHid = document.getElementById('vsResellerPayHid');
  const vsResellerPayNote = document.getElementById('vsResellerPayNote');
  const vsOfficePayWrap = document.getElementById('vsOfficePayWrap');
  const vsOfficePayHid = document.getElementById('vsOfficePayHid');
  const vsSubmitBtn = document.getElementById('vsSubmitBtn');

  const bindSingleCards = (wrapId, hidEl, onPick = null) => {
    const wrap = document.getElementById(wrapId);
    if (!wrap || !hidEl) return;
    wrap.querySelectorAll('.inv-radio-card[data-val]').forEach(btn => {
      btn.addEventListener('click', () => {
        if (btn.disabled) return;
        wrap.querySelectorAll('.inv-radio-card').forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
        hidEl.value = btn.getAttribute('data-val') || '';
        if (onPick) onPick(hidEl.value);
        syncSinglePreview();
      });
    });
  };

  const setActiveCardVal = (wrapId, hidEl, val) => {
    const wrap = document.getElementById(wrapId);
    if (!wrap || !hidEl) return;
    hidEl.value = val;
    wrap.querySelectorAll('.inv-radio-card[data-val]').forEach(b => {
      b.classList.toggle('active', b.getAttribute('data-val') === val);
    });
  };

  const syncSinglePreview = () => {
    const pkg = pkgOptions.find(p => Number(p.id) === Number(vsPkgSel.value));
    const isUnl = pkg && Number(pkg.is_unlimited_free || 0) === 1;
    const isFreeCust = pkg && Number(pkg.is_free_customer_profile || 0) === 1;

    const tariffPaidBtn = document.querySelector('#vsTariffCards .inv-radio-card[data-val="paid"]');
    if (isUnl || isFreeCust) {
      if (tariffPaidBtn) tariffPaidBtn.disabled = true;
      setActiveCardVal('vsTariffCards', vsTariffHid, 'free');
    } else {
      if (tariffPaidBtn) tariffPaidBtn.disabled = false;
    }

    const isFree = vsTariffHid.value === 'free' || isUnl || isFreeCust || (pkg && Number(pkg.price || 0) <= 0);
    const price = (!pkg || isFree) ? 0 : Math.round(Number(pkg.price || 0));
    const hasReseller = Boolean(vsResellerSel.value);
    vsResellerPayWrap.style.display = (!isFree && hasReseller) ? 'block' : 'none';
    vsOfficePayWrap.style.display = (!isFree && !hasReseller) ? 'block' : 'none';

    let singleSaldoBlocked = false;
    if (vsResellerPayNote) {
      if (!isFree && hasReseller && pkg) {
        const rOpt = vsResellerSel.options[vsResellerSel.selectedIndex];
        const rId = rOpt?.dataset?.id || '';
        const rBal = Number(rOpt?.dataset?.balance || 0);
        const rLim = Number(rOpt?.dataset?.limit || 0);
        const rDisc = Number(rOpt?.dataset?.disc || 0);
        const rScheme = rOpt?.dataset?.scheme || 'flexible';
        let rAllowedPkgs = [];
        try { rAllowedPkgs = JSON.parse(rOpt?.dataset?.pkgs || '[]'); } catch (_) {}
        if (!Array.isArray(rAllowedPkgs)) rAllowedPkgs = [];
        const singlePkgDenied = rAllowedPkgs.length > 0 && !rAllowedPkgs.includes(Number(pkg.id));
        document.querySelectorAll('#vsResellerPayCards .inv-radio-card').forEach(b => {
          b.disabled = (rScheme === 'konsinyasi' && b.dataset.val !== 'konsinyasi');
        });
        if (rScheme === 'konsinyasi' && vsResellerPayHid.value !== 'konsinyasi') {
          setActiveCardVal('vsResellerPayCards', vsResellerPayHid, 'konsinyasi');
        }
        const pkgMarg = Number(pkg.reseller_margin || 0);
        const effCommPct = pkgMarg > 0 && price > 0 ? Math.min(60, Math.round((Math.min(price, pkgMarg) / price) * 10000) / 100) : Math.min(60, Math.max(0, rDisc));
        const discAmt = Math.round(price * (effCommPct / 100));
        const modal = Math.max(0, price - discAmt);
        const payMode = vsResellerPayHid.value || 'saldo';
        vsResellerPayNote.style.display = 'block';
        if (singlePkgDenied) {
          singleSaldoBlocked = true;
          vsResellerPayNote.style.background = 'rgba(244,63,94,0.1)';
          vsResellerPayNote.style.color = '#be123c';
          vsResellerPayNote.innerHTML = `🔒 Mitra ini dibatasi paketnya dan tidak memiliki akses profil <b>${esc(pkg.name)}</b>.`;
        } else if (payMode === 'saldo') {
          if (!rId) {
            singleSaldoBlocked = true;
            vsResellerPayNote.style.background = 'rgba(245,158,11,0.12)';
            vsResellerPayNote.style.color = '#b45309';
            vsResellerPayNote.innerHTML = `ℹ Reseller belum terdaftar di dompet saldo — pilih <b>Tunai / Kasbon / Konsinyasi</b>.`;
          } else if ((rBal + rLim) < modal) {
            singleSaldoBlocked = true;
            vsResellerPayNote.style.background = 'rgba(244,63,94,0.1)';
            vsResellerPayNote.style.color = '#be123c';
            vsResellerPayNote.innerHTML = `⚠ Saldo <b>${fmtRp(rBal)}</b> kurang dari modal <b>${fmtRp(modal)}</b>${discAmt > 0 ? ` (Margin ${fmtRp(discAmt)})` : ''}. Pilih Tunai/Kasbon/Konsinyasi atau topup saldo.`;
          } else {
            vsResellerPayNote.style.background = 'rgba(16,185,129,0.1)';
            vsResellerPayNote.style.color = '#047857';
            vsResellerPayNote.innerHTML = `✓ Saldo dipotong modal <b>${fmtRp(modal)}</b>${discAmt > 0 ? ` • Margin reseller <b>${fmtRp(discAmt)}</b>` : ''}.`;
          }
        } else if (payMode === 'tunai') {
          vsResellerPayNote.style.background = 'rgba(16,185,129,0.1)';
          vsResellerPayNote.style.color = '#047857';
          vsResellerPayNote.innerHTML = `💵 Lunas Tunai modal <b>${fmtRp(modal)}</b>${discAmt > 0 ? ` (Margin ${fmtRp(discAmt)})` : ''} — saldo reseller tidak terpotong.`;
        } else if (payMode === 'kasbon') {
          vsResellerPayNote.style.background = 'rgba(245,158,11,0.12)';
          vsResellerPayNote.style.color = '#b45309';
          vsResellerPayNote.innerHTML = `⏳ Masuk Penagihan Kasbon reseller sebesar modal <b>${fmtRp(modal)}</b>.`;
        } else {
          vsResellerPayNote.style.background = 'rgba(56,189,248,0.12)';
          vsResellerPayNote.style.color = '#0369a1';
          vsResellerPayNote.innerHTML = `🤝 Titip Jual Konsinyasi modal <b>${fmtRp(modal)}</b> — masuk pemantauan Konsinyasi.`;
        }
      } else {
        vsResellerPayNote.style.display = 'none';
      }
    }

    const isSep = vsCredModeHid.value === 'separate';
    vsPassWrap.style.display = isSep ? 'block' : 'none';

    const rawCodeVal = (vsCodeInp.value || '').trim();
    const codeValid = /^[a-zA-Z0-9._@-]{3,40}$/.test(rawCodeVal);
    const vsCodeHint = document.getElementById('vsCodeHint');
    if (vsCodeHint) {
      if (rawCodeVal && !codeValid) {
        vsCodeHint.style.display = 'block';
        vsCodeHint.textContent = 'Harus 3–40 karakter tanpa spasi (huruf, angka, ., _, @, -).';
      } else {
        vsCodeHint.style.display = 'none';
      }
    }
    const codeVal = rawCodeVal || '-';
    const passVal = isSep ? ((vsPassInp.value || '').trim() || '-') : codeVal;

    document.getElementById('vsPrevPriceBadge').textContent = isFree ? 'Rp 0' : fmtRp(price);
    document.getElementById('vsPrevCode').textContent = codeVal;
    document.getElementById('vsPrevPassLine').style.display = isSep ? 'block' : 'none';
    document.getElementById('vsPrevPass').textContent = passVal;
    document.getElementById('vsPrevModeTxt').textContent = isSep ? 'User & Pass Beda' : 'User = Password';
    document.getElementById('vsPrevPkgName').textContent = pkg ? pkg.name : 'Pilih Profil';
    if (pkg) {
      const dur = fmtShortDur(pkg);
      const payLabels = { saldo: '💳 Saldo', tunai: '💵 Tunai', kasbon: '⏳ Kasbon', konsinyasi: '🤝 Konsinyasi' };
      const payTag = isFree ? '' : (hasReseller ? ` • ${payLabels[vsResellerPayHid.value] || 'Reseller'}` : (vsOfficePayHid.value === 'kasbon' ? ' • ⏳ Kasbon' : ''));
      document.getElementById('vsPrevMeta').textContent = `Durasi: ${dur}${payTag}`;
    } else {
      document.getElementById('vsPrevMeta').textContent = '-';
    }

    vsSubmitBtn.disabled = !pkg || !codeValid || (isSep && passVal.length < 3) || singleSaldoBlocked;
  };

  bindSingleCards('vsTariffCards', vsTariffHid);
  bindSingleCards('vsCredModeCards', vsCredModeHid);
  bindSingleCards('vsResellerPayCards', vsResellerPayHid);
  bindSingleCards('vsOfficePayCards', vsOfficePayHid);

  const syncSinglePkgDefaults = (pkg) => {
    if (!pkg) return;
    if (Number(pkg.is_unlimited_free || 0) === 1 || Number(pkg.is_free_customer_profile || 0) === 1 || Number(pkg.price || 0) <= 0) {
      setActiveCardVal('vsTariffCards', vsTariffHid, 'free');
    } else {
      setActiveCardVal('vsTariffCards', vsTariffHid, 'paid');
    }
    if (Number(pkg.require_kasbon || 0) === 1) {
      setActiveCardVal('vsOfficePayCards', vsOfficePayHid, 'kasbon');
    } else {
      setActiveCardVal('vsOfficePayCards', vsOfficePayHid, 'paid');
    }
  };
  vsPkgSel.addEventListener('change', () => {
    syncSinglePkgDefaults(pkgOptions.find(p => Number(p.id) === Number(vsPkgSel.value)));
    syncSinglePreview();
  });
  if (initSinglePkgId) {
    syncSinglePkgDefaults(pkgOptions.find(p => Number(p.id) === Number(initSinglePkgId)));
  }

  document.getElementById('vsRandCodeBtn').addEventListener('click', () => {
    vsCodeInp.value = genRandCode('alnum_upper', 7);
    syncSinglePreview();
  });
  document.getElementById('vsRandPassBtn').addEventListener('click', () => {
    vsPassInp.value = genRandCode('alnum_upper', 6);
    syncSinglePreview();
  });
  [vsCodeInp, vsPassInp].forEach(el => el.addEventListener('input', syncSinglePreview));
  vsResellerSel.addEventListener('change', syncSinglePreview);

  if (initTariffFree && vsTariffHid) {
    setActiveCardVal('vsTariffCards', vsTariffHid, 'free');
  }
  syncSinglePreview();

  singleForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!vsPkgSel.value) { toast('Pilih Profil Paket Hotspot terlebih dahulu.', 'error'); return; }
    const rOpt = vsResellerSel.options[vsResellerSel.selectedIndex];
    const body = {
      gen_mode: 'single',
      qty: 1,
      package_id: Number(vsPkgSel.value),
      tariff_mode: vsTariffHid.value,
      user_mode: vsCredModeHid.value,
      custom_code: (vsCodeInp.value || '').trim(),
      custom_password: vsCredModeHid.value === 'separate' ? (vsPassInp.value || '').trim() : (vsCodeInp.value || '').trim(),
      buyer_name: (document.getElementById('vsBuyerName').value || '').trim(),
      buyer_phone: (document.getElementById('vsBuyerPhone').value || '').trim(),
      reseller_id: rOpt?.dataset?.id ? Number(rOpt.dataset.id) : null,
      reseller_name: rOpt?.dataset?.name || '',
      reseller_pay_method: rOpt?.dataset?.name ? vsResellerPayHid.value : '',
      office_payment_status: vsOfficePayHid.value,
      dns_name: defaultVoucherDns,
    };
    vsSubmitBtn.disabled = true;
    vsSubmitBtn.textContent = '⏳ Membuat Voucher...';
    try {
      const res = await api('vouchers_generate', { method: 'POST', body });
      window._voucherResellerAgentsCache = null;
      const sv = res.data?.single_voucher || {};
      toast(res.message, 'success');
      openModal('🎫 Voucher Satuan Berhasil Dibuat!', `
        <div style="text-align:center;padding:8px 0 12px;">
          <div style="font-size:34px;margin-bottom:4px;">✅</div>
          <div style="font-size:16px;font-weight:800;">${esc(sv.package_name || 'Voucher Hotspot')}</div>
          <div class="text-secondary" style="font-size:12.5px;margin-top:2px;">Tersinkronisasi langsung ke EXRadius${sv.wa_sent ? ' &amp; terkirim ke WhatsApp pembeli!' : ''}</div>
        </div>
        <div class="card" style="padding:14px;background:var(--bg-elevated);text-align:center;margin-bottom:14px;">
          <div class="text-muted" style="font-size:11px;text-transform:uppercase;">${sv.user_mode === 'separate' ? 'Username & Password Login' : 'Kode Voucher Login'}</div>
          <div class="mono" style="font-size:24px;font-weight:900;letter-spacing:0.1em;color:var(--accent);margin:6px 0;">${esc(sv.code)}</div>
          ${sv.user_mode === 'separate' ? `<div class="mono" style="font-size:14px;">Password: <b style="color:var(--gold);">${esc(sv.password)}</b></div>` : ''}
          <div class="text-secondary" style="font-size:12px;margin-top:8px;">
            Tarif: <b>${Number(sv.price || 0) > 0 ? fmtRp(sv.price) : 'GRATIS'}</b> • Durasi: <b>${esc(sv.duration || '-')}</b>
            ${res.data?.is_kasbon ? ' • <span class="badge badge-danger">⏳ Masuk Penagihan Kasbon</span>' : ''}
          </div>
        </div>
        <div style="display:flex;gap:8px;justify-content:center;flex-wrap:wrap;">
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.copyVoucherCred('${escJs(sv.user_mode === 'separate' ? `User: ${sv.code} | Pass: ${sv.password}` : sv.code)}')">📋 Salin Kode</button>
          ${res.data?.batch_code ? `<a class="btn btn-primary btn-sm" href="print.php?type=vouchers&batch=${encodeURIComponent(res.data.batch_code)}&cols=3" target="_blank">🖨 Cetak Kartu</a>` : ''}
          <button type="button" class="btn btn-emerald btn-sm" onclick="App.closeModal();Views.switchVoucherTab('list');">Selesai</button>
        </div>
      `, 480);
    } catch (err) {
      toast(err.message, 'error');
      vsSubmitBtn.disabled = false;
      vsSubmitBtn.textContent = 'Buat 1 Voucher';
    }
  });

  // ================= TAB 2 WIRING (GENERATE MASSAL BATCH) =================
  const elPkg = document.getElementById('vcrPkg');
  const elTariffHid = document.getElementById('vcrTariffHid');
  const elQty = document.getElementById('vcrQty');
  const elUserMode = document.getElementById('vcrUserMode');
  const elCharMode = document.getElementById('vcrCharMode');
  const elPrefix = document.getElementById('vcrPrefix');
  const elLen = document.getElementById('vcrLen');
  const elPrice = document.getElementById('vcrPrice');
  const elHours = document.getElementById('vcrHours');
  const elQuota = document.getElementById('vcrQuota');
  const elShared = document.getElementById('vcrShared');
  const elResellerSec = document.getElementById('vcrResellerSection');
  const elResellerSel = document.getElementById('vcrResellerSel');
  const elResellerIdHid = document.getElementById('vcrResellerIdHid');
  const elReseller = document.getElementById('vcrReseller');
  const elComm = document.getElementById('vcrComm');
  const elBatchResellerPayWrap = document.getElementById('vcrBatchResellerPayWrap');
  const elBatchResellerPayHid = document.getElementById('vcrBatchResellerPayHid');
  const elBatchResellerPayNote = document.getElementById('vcrBatchResellerPayNote');
  const elBatchDueDateWrap = document.getElementById('vcrBatchDueDateWrap');
  const elBatchOfficePay = document.getElementById('vcrBatchOfficePay');
  const elBatchOfficePayWrap = document.getElementById('vcrBatchOfficePayWrap');
  const elDns = document.getElementById('vcrDns');
  const elSummaryLine = document.getElementById('vcrBatchSummaryLine');
  const elAdvBtn = document.getElementById('vcrAdvToggleBtn');
  const elAdvPanel = document.getElementById('vcrAdvPanel');
  const elCardPrev = document.getElementById('vcrCardPreview');
  const elFinPrev = document.getElementById('vcrFinPreview');

  if (elAdvBtn && elAdvPanel) {
    elAdvBtn.addEventListener('click', () => {
      const open = elAdvPanel.style.display === 'none';
      elAdvPanel.style.display = open ? 'block' : 'none';
      elAdvBtn.textContent = open ? '⚙ Sembunyikan Lanjutan ▴' : '⚙ Lanjutan & Preview ▾';
    });
  }

  let sampleSeed = Math.random();
  const genSample = (mode, len) => {
    const sets = {
      digits_only: '0123456789',
      alpha_lower: 'abcdefghjkmnpqrstuvwxyz',
      alnum_lower: 'abcdefghjkmnpqrstuvwxyz23456789',
      alnum_upper: 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789',
    };
    const s = sets[mode] || sets.alnum_upper;
    let out = '';
    let x = Math.floor(sampleSeed * 999983) + 17;
    for (let i = 0; i < len; i++) {
      x = (x * 48271) % 2147483647;
      out += s[x % s.length];
    }
    return out;
  };

  const updatePreview = () => {
    const pkg = pkgOptions.find(p => Number(p.id) === Number(elPkg.value)) || firstPkg;
    const isUnlPkg = Number(pkg.is_unlimited_free || 0) === 1 || Number(pkg.is_free_customer_profile || 0) === 1;
    const pkgPrice = Math.max(0, Number(pkg.price || 0));
    const paidCardBtn = document.querySelector('#vcrTariffCards .inv-radio-card[data-val="paid"]');
    if (isUnlPkg || pkgPrice <= 0) {
      if (paidCardBtn) paidCardBtn.disabled = true;
      setActiveCardVal('vcrTariffCards', elTariffHid, 'free');
    } else if (paidCardBtn) {
      paidCardBtn.disabled = false;
    }

    const isFreeMode = (elTariffHid?.value === 'free') || isUnlPkg || pkgPrice <= 0;
    const qty = Math.max(1, Math.min(500, Number(elQty.value || 1)));

    // Sync active state of 10 | 25 | 50 | 100 quick pills
    form.querySelectorAll('[data-vqty]').forEach(btn => {
      btn.classList.toggle('active', Number(btn.dataset.vqty) === qty);
    });

    if (isFreeMode) {
      elPrice.value = 0;
      elPrice.readOnly = true;
      if (elResellerSec) elResellerSec.style.display = 'none';
      if (elResellerSel) elResellerSel.value = '';
      if (elResellerIdHid) elResellerIdHid.value = '';
      if (elReseller) elReseller.value = '';
      elComm.disabled = true;
      elComm.value = 0;
    } else {
      elPrice.readOnly = false;
      if (elResellerSec) elResellerSec.style.display = 'block';
      elComm.disabled = false;
    }

    if (!isFreeMode && elResellerSel) {
      const bOpt = elResellerSel.options[elResellerSel.selectedIndex];
      elResellerIdHid.value = bOpt?.dataset?.id || '';
      elReseller.value = bOpt?.dataset?.name || '';
    }

    const resName = isFreeMode ? '' : (elReseller.value || '').trim();
    const hasBatchReseller = Boolean(resName);
    if (!isFreeMode) {
      elComm.readOnly = !hasBatchReseller;
      elComm.style.opacity = hasBatchReseller ? '1' : '0.6';
      if (!hasBatchReseller) elComm.value = 0;
    }

    const price = isFreeMode ? 0 : Math.max(0, Number(elPrice.value || 0));
    const hours = isUnlPkg ? 0 : Math.max(1, Number(elHours.value || 24));
    const quotaMb = Math.max(0, Number(elQuota.value || 0));
    const shared = Math.max(1, Math.min(50, Number(elShared.value || 1)));
    const commPct = hasBatchReseller ? Math.max(0, Math.min(60, Number(elComm.value || 0))) : 0;
    const prefix = String(elPrefix.value || '').toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 6);
    const len = Math.max(4, Math.min(10, Number(elLen.value || 6)));
    const userMode = elUserMode.value;
    const charMode = elCharMode.value;
    const dns = (elDns.value || defaultVoucherDns).trim() || defaultVoucherDns;

    if (elBatchResellerPayWrap) {
      elBatchResellerPayWrap.style.display = (!isFreeMode && price > 0 && hasBatchReseller) ? 'block' : 'none';
    }
    if (elBatchOfficePayWrap) {
      elBatchOfficePayWrap.style.display = (!isFreeMode && price > 0 && !hasBatchReseller) ? 'block' : 'none';
    }

    const bOptFin = elResellerSel ? elResellerSel.options[elResellerSel.selectedIndex] : null;
    const bResBal = Number(bOptFin?.dataset?.balance || 0);
    const bResLim = Number(bOptFin?.dataset?.limit || 0);
    const bResId = bOptFin?.dataset?.id || '';
    const bResScheme = String(bOptFin?.dataset?.scheme || 'flexible');
    let bAllowedPkgs = [];
    try { bAllowedPkgs = JSON.parse(bOptFin?.dataset?.pkgs || '[]') || []; } catch (_) { bAllowedPkgs = []; }
    const bPkgDenied = hasBatchReseller && bAllowedPkgs.length > 0 && !bAllowedPkgs.includes(Number(pkg.id || 0));

    document.querySelectorAll('#vcrBatchResellerPayCards .inv-radio-card').forEach(card => {
      const lockOther = hasBatchReseller && bResScheme === 'konsinyasi' && card.dataset.val !== 'konsinyasi';
      card.disabled = lockOther;
      card.style.opacity = lockOther ? '0.45' : '1';
      card.title = lockOther ? 'Mitra ini dikunci ke skema Wajib Konsinyasi' : '';
    });
    if (hasBatchReseller && bResScheme === 'konsinyasi' && elBatchResellerPayHid && elBatchResellerPayHid.value !== 'konsinyasi') {
      setActiveCardVal('vcrBatchResellerPayCards', elBatchResellerPayHid, 'konsinyasi');
    }

    const resPayMethod = hasBatchReseller ? (elBatchResellerPayHid?.value || 'saldo') : '';
    if (elBatchDueDateWrap) {
      elBatchDueDateWrap.style.display = (!isFreeMode && hasBatchReseller && (resPayMethod === 'kasbon' || resPayMethod === 'konsinyasi')) ? 'block' : 'none';
    }

    const isKasbonBatch = !isFreeMode && price > 0 && (
      (!hasBatchReseller && elBatchOfficePay && elBatchOfficePay.value === 'kasbon')
      || (hasBatchReseller && (resPayMethod === 'kasbon' || resPayMethod === 'konsinyasi'))
    );

    const sampleCode = prefix + genSample(charMode, len);
    const samplePass = genSample('alnum_upper', Math.max(4, Math.min(8, len)));

    if (elCardPrev) {
      elCardPrev.innerHTML = `
        <div style="display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid var(--border);padding-bottom:6px;margin-bottom:7px;">
          <div>
            <div style="font-size:11px;font-weight:800;color:var(--text-main);">${esc(ispBrand.toUpperCase())} WIFI</div>
            <div style="font-size:9.5px;color:var(--text-muted);">${esc(pkg.name || 'Hotspot')}</div>
          </div>
          <span style="background:${isFreeMode ? '#10b981' : 'var(--accent)'};color:${isFreeMode ? '#fff' : '#06121f'};font-weight:800;font-size:11px;padding:2px 8px;border-radius:99px;">${isFreeMode ? 'GRATIS' : fmtRp(price)}</span>
        </div>
        ${userMode === 'separate' ? `
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;text-align:center;margin-bottom:7px;">
            <div style="background:rgba(56,189,248,0.1);border-radius:7px;padding:5px;">
              <div style="font-size:9px;color:var(--text-muted);text-transform:uppercase;">Username</div>
              <div class="mono" style="font-weight:800;font-size:13px;color:var(--accent);letter-spacing:0.06em;">${esc(sampleCode)}</div>
            </div>
            <div style="background:rgba(245,158,11,0.12);border-radius:7px;padding:5px;">
              <div style="font-size:9px;color:var(--text-muted);text-transform:uppercase;">Password</div>
              <div class="mono" style="font-weight:800;font-size:13px;color:var(--gold);letter-spacing:0.06em;">${esc(samplePass)}</div>
            </div>
          </div>
        ` : `
          <div style="text-align:center;background:rgba(56,189,248,0.1);border-radius:7px;padding:7px;margin-bottom:7px;">
            <div style="font-size:9px;color:var(--text-muted);text-transform:uppercase;">Kode Login Voucher</div>
            <div class="mono" style="font-weight:900;font-size:16px;color:var(--accent);letter-spacing:0.12em;">${esc(sampleCode)}</div>
          </div>
        `}
        <div style="display:flex;justify-content:space-between;font-size:10px;color:var(--text-muted);">
          <span>⏱ ${isUnlPkg ? '∞ Unlimited' : fmtVoucherDuration(hours)} • ${fmtVoucherQuota(quotaMb)} • ${shared} Dev</span>
          <span class="mono">http://${esc(dns)}</span>
        </div>
        ${resName ? `<div style="font-size:9.5px;color:var(--emerald);margin-top:4px;text-align:right;">Agen: ${esc(resName)}</div>` : ''}
      `;
    }

    const gross = Math.round(qty * price);
    const comm = Math.round(gross * (commPct / 100));
    const net = gross - comm;
    const batchSaldoShort = !isFreeMode && price > 0 && hasBatchReseller && resPayMethod === 'saldo' && (!bResId || (bResBal + bResLim) < net);
    const batchBlocked = batchSaldoShort || bPkgDenied;

    if (elSummaryLine) {
      elSummaryLine.innerHTML = isFreeMode
        ? `<b>${qty}× Gratis</b> • Profil RADIUS: <span class="mono">${esc(pkg.mikrotik_profile || '-')}</span>`
        : `Estimasi: <b>${qty} × ${fmtRp(price)} = ${fmtRp(gross)}</b>${comm > 0 ? ` • Modal: <b style="color:#047857;">${fmtRp(net)}</b>` : ''} • Profil: <span class="mono">${esc(pkg.mikrotik_profile || '-')}</span>`;
    }

    if (elBatchResellerPayNote) {
      if (!isFreeMode && price > 0 && hasBatchReseller) {
        elBatchResellerPayNote.style.display = 'block';
        if (bPkgDenied) {
          elBatchResellerPayNote.style.background = 'rgba(244,63,94,0.1)';
          elBatchResellerPayNote.style.color = '#be123c';
          elBatchResellerPayNote.innerHTML = `🔒 Mitra ini dibatasi paketnya dan tidak memiliki akses profil <b>${esc(pkg.name || '-')}</b>.`;
        } else if (resPayMethod === 'saldo') {
          if (!bResId) {
            elBatchResellerPayNote.style.background = 'rgba(245,158,11,0.12)';
            elBatchResellerPayNote.style.color = '#b45309';
            elBatchResellerPayNote.innerHTML = 'ℹ Reseller belum terdaftar di dompet saldo — pilih <b>Bayar Tunai / Kasbon / Konsinyasi</b>.';
          } else if ((bResBal + bResLim) < net) {
            elBatchResellerPayNote.style.background = 'rgba(244,63,94,0.1)';
            elBatchResellerPayNote.style.color = '#be123c';
            elBatchResellerPayNote.innerHTML = `⚠ Saldo <b>${fmtRp(bResBal)}</b> kurang dari modal <b>${fmtRp(net)}</b> (${qty} lbr${comm > 0 ? `, komisi ${fmtRp(comm)}` : ''}). Pilih Bayar Tunai / Kasbon / Konsinyasi.`;
          } else {
            elBatchResellerPayNote.style.background = 'rgba(16,185,129,0.1)';
            elBatchResellerPayNote.style.color = '#047857';
            elBatchResellerPayNote.innerHTML = `✓ Saldo dipotong modal <b>${fmtRp(net)}</b>${comm > 0 ? ` • Komisi <b>${fmtRp(comm)}</b>` : ''} • Sisa saldo <b>${fmtRp(bResBal - net)}</b>.`;
          }
        } else if (resPayMethod === 'tunai') {
          elBatchResellerPayNote.style.background = 'rgba(16,185,129,0.1)';
          elBatchResellerPayNote.style.color = '#047857';
          elBatchResellerPayNote.innerHTML = `💵 Lunas Tunai modal <b>${fmtRp(net)}</b> (masuk Buku Kas otomatis) — saldo agen tidak terpotong.`;
        } else if (resPayMethod === 'kasbon') {
          elBatchResellerPayNote.style.background = 'rgba(245,158,11,0.12)';
          elBatchResellerPayNote.style.color = '#b45309';
          elBatchResellerPayNote.innerHTML = `⏳ Masuk <b>Penagihan Reseller</b> sebesar modal <b>${fmtRp(net)}</b>.`;
        } else {
          elBatchResellerPayNote.style.background = 'rgba(56,189,248,0.12)';
          elBatchResellerPayNote.style.color = '#0369a1';
          elBatchResellerPayNote.innerHTML = `🤝 Titip Jual Konsinyasi modal <b>${fmtRp(net)}</b> — masuk tab <b>Konsinyasi</b> & <b>Penagihan Reseller</b>.`;
        }
      } else {
        elBatchResellerPayNote.style.display = 'none';
      }
    }

    if (elFinPrev) {
      elFinPrev.innerHTML = `
        <div style="display:flex;justify-content:space-between;">
          <span class="text-muted">Nilai Kotor (${qty} × ${fmtRp(price)}):</span>
          <span class="mono" style="font-weight:700;">${fmtRp(gross)}</span>
        </div>
        <div style="display:flex;justify-content:space-between;">
          <span class="text-muted">Komisi Reseller (${commPct}%):</span>
          <span class="mono" style="color:var(--gold);">${comm > 0 ? '- ' + fmtRp(comm) : 'Rp 0'}</span>
        </div>
        <div style="display:flex;justify-content:space-between;border-top:1px dashed var(--border);margin-top:5px;padding-top:5px;font-size:12.5px;">
          <span style="font-weight:700;">Net Setoran / Modal ISP:</span>
          <span class="mono" style="font-weight:800;color:var(--emerald);">${fmtRp(net)}</span>
        </div>
        <div style="margin-top:7px;padding-top:6px;border-top:1px solid var(--border);font-size:10.5px;color:var(--text-muted);line-height:1.45;">
          <div>🛡 EXRadius Profile: <b class="mono" style="color:var(--text-main);">${esc(pkg.mikrotik_profile || 'PROF-HS-24H')}</b></div>
          <div style="word-break:break-word;">📶 Rate Limit: <b class="mono">${esc(pkg.rate_limit_str || pkg.mikrotik_rate_limit || '-')}</b></div>
          <div>⚡ Timeout: <b class="mono">${isUnlPkg ? '∞ Tanpa Timeout' : `${hours * 3600}s`}</b> • Shared: <b>${shared}</b> • Quota: <b>${fmtVoucherQuota(quotaMb)}</b></div>
          ${isKasbonBatch ? `<div style="color:var(--rose);font-weight:700;margin-top:2px;">${resPayMethod === 'konsinyasi' ? '🤝 Batch Konsinyasi — masuk pantauan Konsinyasi' : '⏳ Batch Kasbon — masuk pantauan Kasbon'}</div>` : ''}
        </div>
      `;
    }

    const batchSubmitBtn = document.getElementById('vcrSubmitBtn');
    if (batchSubmitBtn) {
      batchSubmitBtn.disabled = Boolean(batchBlocked);
      batchSubmitBtn.textContent = isFreeMode ? `Generate ${qty} Voucher Gratis` : `Generate ${qty} Voucher`;
    }
  };

  bindSingleCards('vcrTariffCards', elTariffHid, () => updatePreview());
  bindSingleCards('vcrBatchResellerPayCards', elBatchResellerPayHid, () => updatePreview());
  bindSingleCards('vcrBatchOfficePayCards', elBatchOfficePay, () => updatePreview());

  const applyBatchCommissionDefault = () => {
    const bOpt = elResellerSel ? elResellerSel.options[elResellerSel.selectedIndex] : null;
    if (!bOpt?.value) {
      elComm.value = 0;
      return;
    }
    const disc = Number(bOpt?.dataset?.disc || 0);
    const pkg = pkgOptions.find(p => Number(p.id) === Number(elPkg.value));
    const pPrice = Number(elPrice.value || pkg?.price || 0);
    const pMarg = Number(pkg?.reseller_margin || 0);
    if (pPrice > 0 && pMarg > 0) {
      elComm.value = Math.min(60, Math.round((Math.min(pPrice, pMarg) / pPrice) * 1000) / 10);
    } else if (disc > 0) {
      elComm.value = Math.min(60, disc);
    } else {
      elComm.value = 0;
    }
  };
  if (elResellerSel) {
    elResellerSel.addEventListener('change', () => {
      applyBatchCommissionDefault();
      updatePreview();
    });
  }

  const syncBatchPkgDefaults = (pkg) => {
    if (!pkg) return;
    const pPrice = Number(pkg.price || 0);
    const isPkgFree = Number(pkg.is_unlimited_free || 0) === 1 || Number(pkg.is_free_customer_profile || 0) === 1 || pPrice <= 0;
    elPrice.value = Math.round(pPrice);
    elHours.value = pkg.validity_unit === 'hours' ? Number(pkg.validity_days || 1) : Number(pkg.validity_days || 1) * 24;
    elShared.value = Number(pkg.shared_users || 1);
    if (isPkgFree) {
      setActiveCardVal('vcrTariffCards', elTariffHid, 'free');
    } else if (!initTariffFree) {
      setActiveCardVal('vcrTariffCards', elTariffHid, 'paid');
    }
    applyBatchCommissionDefault();
    setActiveCardVal('vcrBatchOfficePayCards', elBatchOfficePay, Number(pkg.require_kasbon || 0) === 1 ? 'kasbon' : 'paid');
  };
  elPkg.addEventListener('change', () => {
    syncBatchPkgDefaults(pkgOptions.find(p => Number(p.id) === Number(elPkg.value)));
    updatePreview();
  });
  syncBatchPkgDefaults(firstPkg);
  if (initTariffFree) setActiveCardVal('vcrTariffCards', elTariffHid, 'free');

  form.querySelectorAll('input, select').forEach(inp => {
    inp.addEventListener('input', updatePreview);
    inp.addEventListener('change', updatePreview);
  });

  const rerollBtn = document.getElementById('vcrRerollBtn');
  if (rerollBtn) {
    rerollBtn.addEventListener('click', () => {
      sampleSeed = Math.random();
      updatePreview();
    });
  }

  form.querySelectorAll('[data-vqty]').forEach(btn => btn.addEventListener('click', () => {
    elQty.value = btn.dataset.vqty;
    updatePreview();
  }));

  if (initTabMode === 'batch') switchGenMode('batch');
  updatePreview();

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const submitBtn = document.getElementById('vcrSubmitBtn');
    const qtyVal = Math.max(1, Math.min(500, Number(elQty.value || 1)));
    const isFreeSubmit = elTariffHid?.value === 'free';
    if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = '⏳ Membuat Batch & Sync RADIUS...'; }
    try {
      const body = Object.fromEntries(new FormData(e.target).entries());
      body.gen_mode = 'batch';
      body.tariff_mode = elTariffHid ? elTariffHid.value : 'paid';
      body.reseller_id = (!isFreeSubmit && body.reseller_id) ? Number(body.reseller_id) : null;
      if (isFreeSubmit || !body.reseller_name) {
        body.reseller_name = '';
        body.reseller_pay_method = '';
      }
      if (isFreeSubmit) {
        body.price = 0;
        body.office_payment_status = 'paid';
      }
      const autoPrint = document.getElementById('vcrAutoPrint')?.checked;
      const cols = document.getElementById('vcrPrintCols')?.value || '3';
      const res = await api('vouchers_generate', { method: 'POST', body });
      window._voucherResellerAgentsCache = null;
      closeModal();
      toast(res.message + (res.data?.wa_sent ? ' • Daftar voucher terkirim ke WhatsApp!' : ''), 'success');
      if (autoPrint && res.data && res.data.batch_code) {
        window.open(`print.php?type=vouchers&batch=${encodeURIComponent(res.data.batch_code)}&cols=${encodeURIComponent(cols)}`, '_blank');
      }
      _voucherFilter = { batch: res.data?.batch_code || 'all', status: 'all', reseller: 'all', q: '' };
      _voucherTab = 'list';
      navigate(isFreeSubmit ? 'free_vouchers' : 'vouchers');
    } catch (err) {
      toast(err.message, 'error');
      if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.textContent = isFreeSubmit ? `Generate ${qtyVal} Voucher Gratis` : `Generate ${qtyVal} Voucher`;
      }
    }
  });
}


async function syncVoucherProfileNetwork(pkgId = 0) {
  const isAll = Number(pkgId || 0) <= 0;
  toast(isAll ? 'Menyinkronkan seluruh profil hotspot ke EXRadius & Router MikroTik...' : 'Menyinkronkan profil hotspot ke EXRadius & Router MikroTik...', 'info');
  try {
    const res = await api('voucher_profile_sync', {
      method: 'POST',
      body: isAll ? { sync_all: 1 } : { id: Number(pkgId) },
    });
    const d = res.data || {};
    toast(res.message, 'success');
    if (!isAll && d.mikrotik) {
      showProfileSyncResultModal(d, 'Sync Real Profil Hotspot');
    }
  } catch (err) {
    toast(err.message, 'error');
  }
}

export const exportsMap = {
  vouchers,
  free_vouchers,
  switchVoucherChannel,
  switchFreeSubTab,
  filterVoucherFreeChip,
  applyFreeVoucherSearch,
  resetFreeVoucherSearch,
  filterVoucherBillAlert,
  toggleSelectAllVouchers,
  toggleVcrActionMenu,
  updateVoucherSelection,
  printPageVouchers,
  printFilteredVouchers,
  openVoucherModal,
  openVoucherProfileModal,
  openVoucherProfileModalById,
  syncVoucherProfileNetwork,
  payKasbonBatch,
  switchVoucherTab,
  applyVoucherFilters,
  resetVoucherFilters,
  quickFilterVoucherStatus,
  changeVoucherPageSize,
  goVoucherPage,
  filterVoucherByBatch,
  copyVoucherCred,
  markVoucherSold,
  deleteVoucher,
  deleteVoucherBatch,
};
