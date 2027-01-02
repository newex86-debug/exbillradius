/**
 * VizBill — Shared View Helpers & App Bridge for Modular ES Views
 */
const appBridge = () => window.App || {};

export const AppRef = new Proxy({}, {
  get: (_, prop) => appBridge()[prop],
  set: (_, prop, val) => { if (window.App) window.App[prop] = val; return true; },
});

export const api = (...args) => appBridge().api(...args);
export const fmtRp = (...args) => appBridge().fmtRp(...args);
export const esc = (...args) => appBridge().esc(...args);
export const escJs = (...args) => appBridge().escJs(...args);
export const statusBadge = (...args) => appBridge().statusBadge(...args);
export const opticalBadge = (...args) => appBridge().opticalBadge(...args);
export const toast = (...args) => appBridge().toast(...args);
export const openModal = (...args) => appBridge().openModal(...args);
export const closeModal = (...args) => appBridge().closeModal(...args);
export const openDrawer = (...args) => appBridge().openDrawer(...args);
export const closeDrawer = (...args) => appBridge().closeDrawer(...args);
export const navigate = (...args) => appBridge().navigate(...args);
export const canViewMoney = (...args) => (typeof appBridge().canViewMoney === 'function' ? appBridge().canViewMoney(...args) : true);

export const state = new Proxy({}, {
  get: (_, prop) => {
    const s = appBridge().state;
    return s ? s[prop] : undefined;
  },
  set: (_, prop, val) => {
    if (window.App && window.App.state) window.App.state[prop] = val;
    return true;
  },
  has: (_, prop) => Boolean(appBridge().state && prop in appBridge().state),
  ownKeys: () => (appBridge().state ? Reflect.ownKeys(appBridge().state) : []),
  getOwnPropertyDescriptor: (_, prop) => (appBridge().state ? Object.getOwnPropertyDescriptor(appBridge().state, prop) : undefined),
});

export function updateBookingBadge(stats) {
  if (!stats) return;
  const setPill = (id, val, hideZero = true) => {
    const el = document.getElementById(id);
    if (!el) return;
    const cnt = Number(val || 0);
    el.textContent = cnt;
    el.style.display = (hideZero && cnt <= 0) ? 'none' : 'inline-flex';
  };
  setPill('badgeBookings', stats.open_pipeline, true);
  setPill('badgeBkAll', stats.total, false);
  setPill('badgeBkBooked', stats.booked, true);
  setPill('badgeBkScheduled', stats.survey_scheduled, true);
  setPill('badgeBkInstalling', stats.installing, true);
  setPill('badgeBkReady', stats.installed_pending_activation, true);
  setPill('badgeBkActivated', stats.activated, true);
  setPill('badgeBkCancelled', stats.cancelled, true);
}

export function getViewTarget() {
  return document.getElementById('hubSubContent') || document.getElementById('viewContainer');
}

export function copyCode(elIdOrText) {
  const el = document.getElementById(elIdOrText);
  if (el && typeof el.value === 'string') {
    el.select();
    navigator.clipboard ? navigator.clipboard.writeText(el.value) : document.execCommand('copy');
    toast('Script berhasil disalin ke clipboard!', 'success');
    return;
  }
  const txt = String(elIdOrText ?? '');
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(txt).then(() => toast(`Disalin: ${txt}`, 'success')).catch(() => toast(txt, 'info'));
  } else {
    toast(txt, 'info');
  }
}

export const EXEC_ICONS = {
  users: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
  fiber: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 13V7a2 2 0 0 1 2-2h6a2 2 0 0 1 2 2v6"/><circle cx="7" cy="16.5" r="1"/><circle cx="11" cy="16.5" r="1"/></svg>',
  wifi: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>',
  server: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="8" rx="2"/><rect x="2" y="13" width="20" height="8" rx="2"/><line x1="6" y1="7" x2="6.01" y2="7"/><line x1="6" y1="17" x2="6.01" y2="17"/></svg>',
  shield: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>',
  pulse: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>',
  pause: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><line x1="10" y1="15" x2="10" y2="9"/><line x1="14" y1="15" x2="14" y2="9"/></svg>',
  gift: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 12 20 22 4 22 4 12"/><rect x="2" y="7" width="20" height="5"/><line x1="12" y1="22" x2="12" y2="7"/><path d="M12 7H7.5a2.5 2.5 0 0 1 0-5C11 2 12 7 12 7z"/><path d="M12 7h4.5a2.5 2.5 0 0 0 0-5C13 2 12 7 12 7z"/></svg>',
  wallet: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/></svg>',
  trendUp: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></svg>',
  trendDown: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="23 18 13.5 8.5 8.5 13.5 1 6"/><polyline points="17 18 23 18 23 12"/></svg>',
  check: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.06"/></svg>',
  clock: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>',
  ticket: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z"/><path d="M13 5v2"/><path d="M13 17v2"/><path d="M13 11v2"/></svg>',
  store: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 9l2-4h14l2 4"/><path d="M3 9h18v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V9z"/><path d="M9 22V12h6v10"/></svg>',
  globe: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>',
};

export function getInitials(name) {
  const parts = String(name || '').trim().split(/\s+/).filter(Boolean);
  if (!parts.length) return 'PL';
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
}

export function renderExecutiveTiles(tiles = [], activeKey = null, cols = 4, extraStyle = '') {
  const gridCls = cols === 3 ? 'crm-tiles-grid crm-tiles-grid--3' : 'crm-tiles-grid';
  return `
    <div class="${gridCls}" ${extraStyle ? `style="${extraStyle}"` : ''}>
      ${tiles.map(t => {
        const isAct = activeKey !== null && activeKey !== '' && activeKey === t.key;
        const tag = t.onclick ? 'button' : 'div';
        const attr = t.onclick ? `type="button" onclick="${t.onclick}"` : 'style="cursor:default;"';
        const pct = Math.max(0, Math.min(100, Number(t.pct ?? 0)));
        return `
          <${tag} class="crm-tile ${t.cls || 'crm-tile-indigo'} ${isAct ? 'active' : ''}" ${attr}>
            <div class="crm-tile-top">
              <div class="crm-tile-left">
                <span class="crm-tile-icon">${t.icon || EXEC_ICONS.pulse}</span>
                <span class="crm-tile-title">${esc(t.title || '')}</span>
              </div>
              ${t.pill ? `<span class="crm-tile-pill">${esc(t.pill)}</span>` : ''}
            </div>
            <div class="crm-tile-val-row">
              <div>
                <span class="crm-tile-num" ${t.numStyle ? `style="${t.numStyle}"` : ''}>${esc(String(t.count ?? t.value ?? '0'))}</span>
                ${t.unit ? `<span class="crm-tile-unit">${esc(t.unit)}</span>` : ''}
              </div>
            </div>
            ${t.showBar !== false ? `<div class="crm-tile-track"><div class="crm-tile-fill" style="width:${pct}%;"></div></div>` : ''}
            <div class="crm-tile-meta">${t.metaHtml || esc(t.meta || '')}</div>
          </${tag}>
        `;
      }).join('')}
    </div>
  `;
}

export function renderMicroCards(cards = [], activeKey = null, cols = 4, extraStyle = '') {
  const gridCls = cols === 3 ? 'ux-micro-grid ux-micro-grid--3' : 'ux-micro-grid';
  return `
    <div class="${gridCls}" ${extraStyle ? `style="${extraStyle}"` : ''}>
      ${cards.map(c => {
        const isAct = activeKey !== null && activeKey !== '' && activeKey === c.key;
        const tag = c.onclick ? 'button' : 'div';
        const tipAttr = c.meta ? ` title="${esc(c.meta)}"` : '';
        const attr = c.onclick ? `type="button" onclick="${c.onclick}"${tipAttr}` : `style="cursor:default;"${tipAttr}`;
        const pct = Math.max(0, Math.min(100, Number(c.pct ?? 0)));
        return `
          <${tag} class="ux-micro-card ${c.cls || 'crm-tile-indigo'} ${isAct ? 'active' : ''}" ${attr}>
            <span class="ux-micro-ico">
              ${c.icon || EXEC_ICONS.pulse}
              ${c.livePulse ? '<span class="ux-micro-live-dot"></span>' : ''}
            </span>
            <div class="ux-micro-body">
              <div class="ux-micro-top">
                <span class="ux-micro-title">${esc(c.title || '')}</span>
                ${c.pill ? `<span class="ux-micro-pill">${esc(c.pill)}</span>` : ''}
              </div>
              <div class="ux-micro-bottom">
                <div class="ux-micro-val">
                  <span class="ux-micro-num" ${c.numStyle ? `style="${c.numStyle}"` : ''}>${esc(String(c.count ?? c.value ?? '0'))}</span>
                  ${c.unit ? `<span class="ux-micro-unit">${esc(c.unit)}</span>` : ''}
                </div>
                ${c.showBar !== false ? `<div class="ux-micro-track"><span class="ux-micro-fill" style="width:${pct}%;"></span></div>` : ''}
              </div>
            </div>
          </${tag}>
        `;
      }).join('')}
    </div>
  `;
}

export function isFinFilterOpen(key) {
  try {
    return localStorage.getItem(`vizbill_fin_filter_${key}`) !== '0';
  } catch (_) {
    return true;
  }
}

export function toggleFinFilterPanel(key, panelId, btnId, resetBtnId = '') {
  const next = !isFinFilterOpen(key);
  try {
    localStorage.setItem(`vizbill_fin_filter_${key}`, next ? '1' : '0');
  } catch (_) {}
  const panel = document.getElementById(panelId);
  const btn = document.getElementById(btnId);
  const resetBtn = resetBtnId ? document.getElementById(resetBtnId) : null;
  if (panel) panel.classList.toggle('is-hidden', !next);
  if (btn) {
    const cnt = Number(btn.dataset.activeCnt || 0);
    btn.setAttribute('aria-expanded', next ? 'true' : 'false');
    btn.classList.toggle('is-active', next || cnt > 0);
    btn.textContent = next
      ? `🔍 Sembunyikan Filter${cnt > 0 ? ` (${cnt})` : ''} ▴`
      : `🔍 Tampilkan Filter${cnt > 0 ? ` (${cnt} Aktif)` : ''} ▾`;
  }
  if (resetBtn) {
    const cnt = Number(btn?.dataset?.activeCnt || 0);
    resetBtn.classList.toggle('is-hidden', next || cnt === 0);
  }
  if (next && panel) {
    const inp = panel.querySelector('input:not([type="hidden"]), select');
    if (inp) inp.focus();
  }
}

export function renderFinFilterToggle(key, panelId, btnId, resetBtnId, activeCount = 0, resetOnclick = '') {
  const isOpen = isFinFilterOpen(key);
  const cnt = Number(activeCount || 0);
  const label = isOpen
    ? `🔍 Sembunyikan Filter${cnt > 0 ? ` (${cnt})` : ''} ▴`
    : `🔍 Tampilkan Filter${cnt > 0 ? ` (${cnt} Aktif)` : ''} ▾`;
  return `
    <button id="${esc(btnId)}" type="button" class="btn btn-sm fin-filter-toggle ${(isOpen || cnt > 0) ? 'is-active' : ''}" data-active-cnt="${cnt}" aria-expanded="${isOpen ? 'true' : 'false'}" onclick="Views.toggleFinFilterPanel('${escJs(key)}','${escJs(panelId)}','${escJs(btnId)}','${escJs(resetBtnId)}')" title="Tampilkan atau sembunyikan panel filter">
      ${label}
    </button>
    ${resetOnclick ? `<button id="${esc(resetBtnId)}" type="button" class="btn btn-ghost btn-sm fin-quick-reset ${(cnt > 0 && !isOpen) ? '' : 'is-hidden'}" onclick="${resetOnclick}" title="Reset semua filter aktif">↺ Reset</button>` : ''}
  `;
}

export function renderFinKpis(cards = [], activeKey = null, cols = 4) {
  const gridCls = cols === 3 ? 'fin-kpi-grid fin-kpi-grid--3' : (cols === 6 ? 'fin-kpi-grid fin-kpi-grid--6' : 'fin-kpi-grid');
  return `
    <div class="${gridCls}">
      ${cards.map(c => {
        const isAct = activeKey !== null && activeKey !== '' && activeKey === c.key;
        const tag = c.onclick ? 'button' : 'div';
        const attr = c.onclick ? `type="button" onclick="${c.onclick}"` : '';
        const hasPct = c.pct !== undefined && c.pct !== null && !Number.isNaN(Number(c.pct));
        const pctVal = hasPct ? Math.max(0, Math.min(100, Math.round(Number(c.pct)))) : 0;
        return `
          <${tag} class="fin-kpi ${c.tone || 'fin-tone-slate'} ${c.onclick ? 'is-clickable' : ''} ${isAct ? 'active' : ''}" ${attr}>
            <div class="fin-kpi-top">
              <span class="fin-kpi-title"><span class="fin-kpi-dot"></span><span>${esc(c.title || '')}</span></span>
              ${c.pill ? `<span class="fin-kpi-pill">${esc(c.pill)}</span>` : ''}
            </div>
            <div class="fin-kpi-val" ${c.valStyle ? `style="${c.valStyle}"` : ''}>${esc(String(c.value ?? '0'))}</div>
            <div class="fin-kpi-foot">
              <div class="fin-kpi-meta">${c.metaHtml || esc(c.meta || '')}</div>
              ${hasPct ? `<span class="fin-kpi-track" title="${pctVal}%"><span class="fin-kpi-fill" style="width:${pctVal}%;"></span></span>` : ''}
            </div>
          </${tag}>
        `;
      }).join('')}
    </div>
  `;
}

export const BILLING_PAY_METHOD_LABELS = {
  gateway_qris: 'QRIS Instan (Payment Gateway)',
  gateway_va_bca: 'BCA Virtual Account',
  gateway_va_mandiri: 'Mandiri Virtual Account',
  gateway_va_bri: 'BRI Virtual Account',
  gateway_va_bni: 'BNI Virtual Account',
  gateway_ewallet: 'E-Wallet (DANA/OVO/ShopeePay)',
  auto_deposit: 'Auto-Potong Saldo Deposit',
  manual_transfer: 'Transfer Bank Manual (+Kode Unik)',
  collector_cash: 'Tunai / Tagih Kolektor Lapangan',
};

export const PRORATA_MODE_LABELS = {
  daily_exact: 'Sangat Akurat (Bulan Berjalan)',
  daily_30: 'Konstan 30 Hari',
  half_month: 'Paruh Bulan (Cut-Off Tengah)',
  weekly_tier: 'Mingguan (4 Tier 100/75/50/25%)',
  cutoff_merge_next: 'Gabung Bulan Depan (+1 Bln)',
  cutoff_free_next: 'Cut-Off Akhir Bulan',
  round_up_5000: 'Bulat Rp 5.000',
  round_up_10000: 'Bulat Rp 10.000',
  full_no_prorata: 'Tanpa Pro-Rata (100%)',
};

export function formatPayMethodLabel(code) {
  return BILLING_PAY_METHOD_LABELS[code] || 'QRIS Instan (Payment Gateway)';
}

export function formatProrataModeLabel(code) {
  return PRORATA_MODE_LABELS[code] || 'Sangat Akurat';
}

export function isValidGeoCoord(lat, lng) {
  if (lat === '' || lat === null || lat === undefined || lng === '' || lng === null || lng === undefined) return false;
  const la = Number(lat);
  const ln = Number(lng);
  if (!Number.isFinite(la) || !Number.isFinite(ln)) return false;
  if (Math.abs(la) < 0.0001 && Math.abs(ln) < 0.0001) return false;
  return la >= -90 && la <= 90 && ln >= -180 && ln <= 180;
}

export function haversineDistanceM(lat1, lng1, lat2, lng2) {
  const R = 6371000;
  const toRad = (deg) => (deg * Math.PI) / 180;
  const dLat = toRad(lat2 - lat1);
  const dLng = toRad(lng2 - lng1);
  const a = Math.sin(dLat / 2) ** 2
    + Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) * Math.sin(dLng / 2) ** 2;
  return 2 * R * Math.atan2(Math.sqrt(a), Math.sqrt(Math.max(0, 1 - a)));
}

export function formatGeoDist(meters) {
  if (meters === null || meters === undefined || !Number.isFinite(Number(meters))) return '-';
  const m = Number(meters);
  return m >= 1000 ? `${(m / 1000).toFixed(2)} km` : `${Math.round(m)} m`;
}

export function parseGeoCoordPair(raw) {
  const s = String(raw || '').trim();
  if (!s) return null;
  // Prioritize exact pin coordinates (!3d/!4d & ?q=/?ll=) over viewport center (@lat,lng)
  const patterns = [
    /!3d(-?\d+(?:\.\d+)?)!4d(-?\d+(?:\.\d+)?)/,
    /[?&](?:q|ll|query|center)=(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)/,
    /@(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)/,
    /(-?\d{1,2}\.\d+)\s*[,\s;]+\s*(-?\d{1,3}\.\d+)/,
  ];
  for (const rx of patterns) {
    const m = s.match(rx);
    if (m) {
      const la = Number(m[1]);
      const ln = Number(m[2]);
      if (isValidGeoCoord(la, ln)) return { lat: la, lng: ln };
    }
  }
  return null;
}

/**
 * Shared Radar Tikor ODP Widget: computes Haversine nearest ODPs from customer GPS,
 * renders an interactive mini geo-radar canvas, and stays 2-way synced with manual <select>.
 */
export function mountOdpRadarWidget(opts = {}) {
  const {
    containerEl,
    selectEl,
    toggleBtnEl = null,
    odps: initOdps = [],
    initialLat = null,
    initialLng = null,
    latInputEl = null,
    lngInputEl = null,
    cableInputEl = null,
    areaInputEl = null,
    customerArea = '',
    customerLabel = 'Rumah Pelanggan',
    autoOpenIfGps = true,
  } = opts;

  if (!containerEl || !selectEl) return null;

  let odpsList = Array.isArray(initOdps) ? initOdps.slice() : [];
  let activeArea = String(customerArea || '');
  const hasInitGps = isValidGeoCoord(initialLat, initialLng);
  let isOpen = Boolean(autoOpenIfGps && hasInitGps);
  let drawnNodes = [];

  const renderCoordsBlock = (latInputEl && lngInputEl) ? '' : `
    <input type="number" step="any" min="-90" max="90" name="latitude" id="radarLatInp_${selectEl.id}" class="input mono odp-radar-coord-inp" value="${hasInitGps ? esc(initialLat) : ''}" placeholder="Latitude (-6.2615)">
    <input type="number" step="any" min="-180" max="180" name="longitude" id="radarLngInp_${selectEl.id}" class="input mono odp-radar-coord-inp" value="${hasInitGps ? esc(initialLng) : ''}" placeholder="Longitude (106.8195)">
  `;

  containerEl.innerHTML = `
    <div class="odp-radar-box ${isOpen ? '' : 'is-hidden'}" id="radarBox_${selectEl.id}">
      <div class="odp-radar-head">
        <div class="odp-radar-title">
          <span class="odp-radar-pulse"></span>
          <span>Radar Tikor ODP Terdekat</span>
          <span class="badge badge-info mono odp-radar-summary" id="radarSummary_${selectEl.id}">Menunggu GPS</span>
        </div>
        <button type="button" class="btn btn-ghost btn-sm odp-radar-close" id="radarClose_${selectEl.id}" title="Tutup Radar &amp; Pilih Manual">Tutup ▴</button>
      </div>
      <div class="odp-radar-controls">
        <input type="text" class="input mono odp-radar-paste" id="radarPaste_${selectEl.id}" placeholder="Tempel Link Google Maps / Tikor (-6.2615, 106.8195)..." autocomplete="off" onkeydown="if(event.key==='Enter'){event.preventDefault();}">
        ${renderCoordsBlock}
        <button type="button" class="btn btn-ghost btn-sm odp-radar-gps-btn" id="radarGpsBtn_${selectEl.id}" title="Ambil Koordinat GPS Perangkat Saat Ini">📍 GPS</button>
      </div>
      <div class="odp-radar-body">
        <div class="odp-radar-canvas-wrap">
          <canvas class="odp-radar-canvas" id="radarCanvas_${selectEl.id}"></canvas>
          <div class="odp-radar-legend">
            <span><i style="background:#f97316;"></i>Rumah</span>
            <span><i style="background:#10b981;"></i>Tersedia</span>
            <span><i style="background:#f59e0b;"></i>Hampir Penuh</span>
            <span><i style="background:#ef4444;"></i>Penuh</span>
          </div>
        </div>
        <div class="odp-radar-list" id="radarList_${selectEl.id}"></div>
      </div>
    </div>
  `;

  const box = document.getElementById(`radarBox_${selectEl.id}`);
  const summaryEl = document.getElementById(`radarSummary_${selectEl.id}`);
  const closeBtn = document.getElementById(`radarClose_${selectEl.id}`);
  const pasteInp = document.getElementById(`radarPaste_${selectEl.id}`);
  const gpsBtn = document.getElementById(`radarGpsBtn_${selectEl.id}`);
  const canvas = document.getElementById(`radarCanvas_${selectEl.id}`);
  const listEl = document.getElementById(`radarList_${selectEl.id}`);
  const latInp = latInputEl || document.getElementById(`radarLatInp_${selectEl.id}`);
  const lngInp = lngInputEl || document.getElementById(`radarLngInp_${selectEl.id}`);

  const readHomeCoords = () => {
    const la = latInp ? latInp.value : '';
    const ln = lngInp ? lngInp.value : '';
    return isValidGeoCoord(la, ln) ? { lat: Number(la), lng: Number(ln) } : null;
  };

  const computeRanked = () => {
    const home = readHomeCoords();
    const rawArea = areaInputEl ? areaInputEl.value : activeArea;
    const areaLow = String(rawArea || '').trim().toLowerCase();
    const ranked = odpsList.map(o => {
      const total = Math.max(1, Number(o.total_ports || 8));
      const used = Math.max(0, Number(o.used_ports || 0));
      const free = Math.max(0, total - used);
      const hasGps = isValidGeoCoord(o.latitude, o.longitude);
      const distM = (home && hasGps) ? haversineDistanceM(home.lat, home.lng, Number(o.latitude), Number(o.longitude)) : null;
      const areaHit = areaLow && String(o.area || o.name || '').toLowerCase().includes(areaLow);
      return { odp: o, total, used, free, hasGps, distM, areaHit };
    });

    if (home) {
      ranked.sort((a, b) => {
        if (a.distM !== null && b.distM !== null) {
          if (Math.abs(a.distM - b.distM) > 15) return a.distM - b.distM;
          return b.free - a.free;
        }
        if (a.distM !== null) return -1;
        if (b.distM !== null) return 1;
        return (b.free > 0 ? 1 : 0) - (a.free > 0 ? 1 : 0);
      });
    } else {
      ranked.sort((a, b) => {
        if (a.areaHit !== b.areaHit) return a.areaHit ? -1 : 1;
        return b.free - a.free;
      });
    }
    return { home, ranked };
  };

  const selectOdpById = (odpId, distM = null) => {
    const val = String(odpId || '');
    const hasOpt = Array.from(selectEl.options || []).some(o => String(o.value) === val);
    if (!hasOpt) {
      toast('Node ODP berada di cabang POP berbeda atau tidak tersedia pada daftar pilihan.', 'warning');
      return;
    }
    if (selectEl.value !== val) {
      selectEl.value = val;
      selectEl.dispatchEvent(new Event('change', { bubbles: true }));
    }
    if (cableInputEl && distM !== null && Number.isFinite(distM)) {
      const estCable = Math.max(15, Math.round(distM * 1.15 + 15));
      cableInputEl.value = String(estCable);
    }
    render();
  };

  const drawCanvas = (home, ranked) => {
    if (!canvas || box.classList.contains('is-hidden')) return;
    const w = canvas.clientWidth || 260;
    const h = canvas.clientHeight || 156;
    if (w < 20 || h < 20) return;
    const dpr = Math.min(2, window.devicePixelRatio || 1);
    if (canvas.width !== Math.round(w * dpr) || canvas.height !== Math.round(h * dpr)) {
      canvas.width = Math.round(w * dpr);
      canvas.height = Math.round(h * dpr);
    }
    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);

    // Background obsidian radar
    ctx.fillStyle = '#0b1120';
    ctx.fillRect(0, 0, w, h);

    const cx = w / 2;
    const cy = h / 2;
    const maxR = Math.min(w, h) * 0.43;

    // Concentric rings
    ctx.strokeStyle = 'rgba(148, 163, 184, 0.16)';
    ctx.lineWidth = 1;
    [0.35, 0.68, 1].forEach(r => {
      ctx.beginPath();
      ctx.arc(cx, cy, maxR * r, 0, Math.PI * 2);
      ctx.stroke();
    });
    ctx.beginPath();
    ctx.moveTo(cx - maxR, cy); ctx.lineTo(cx + maxR, cy);
    ctx.moveTo(cx, cy - maxR); ctx.lineTo(cx, cy + maxR);
    ctx.stroke();

    drawnNodes = [];
    const selId = Number(selectEl.value || 0);
    const gpsOdps = ranked.filter(r => r.hasGps);

    if (!home) {
      ctx.fillStyle = 'rgba(226, 232, 240, 0.78)';
      ctx.font = '600 11px Inter, system-ui, sans-serif';
      ctx.textAlign = 'center';
      ctx.fillText('Isi GPS / Tempel Link Maps Rumah', cx, cy - 4);
      ctx.fillStyle = 'rgba(148, 163, 184, 0.7)';
      ctx.font = '500 10px Inter, system-ui, sans-serif';
      ctx.fillText('untuk scan jarak ODP terdekat', cx, cy + 12);
      return;
    }

    const visible = gpsOdps.slice(0, 8);
    const selectedItem = gpsOdps.find(r => Number(r.odp.id) === selId);
    if (selectedItem && !visible.includes(selectedItem)) visible.push(selectedItem);

    const maxDist = Math.max(150, ...visible.map(r => r.distM || 0));
    const mPerDegLng = Math.cos((home.lat * Math.PI) / 180) * 111320;
    const mPerDegLat = 111320;

    // Range label
    ctx.fillStyle = 'rgba(148, 163, 184, 0.72)';
    ctx.font = '600 9px "JetBrains Mono", monospace';
    ctx.textAlign = 'left';
    ctx.fillText(`R: ${formatGeoDist(maxDist)}`, 7, 13);

    visible.forEach(item => {
      const dxM = (Number(item.odp.longitude) - home.lng) * mPerDegLng;
      const dyM = (Number(item.odp.latitude) - home.lat) * mPerDegLat;
      const px = Math.max(14, Math.min(w - 14, cx + (dxM / maxDist) * maxR * 0.92));
      const py = Math.max(14, Math.min(h - 10, cy - (dyM / maxDist) * maxR * 0.92));
      const isSel = Number(item.odp.id) === selId;
      const col = item.free <= 0 ? '#ef4444' : (item.free <= 2 ? '#f59e0b' : '#10b981');

      if (isSel) {
        ctx.save();
        ctx.setLineDash([4, 3]);
        ctx.strokeStyle = '#f97316';
        ctx.lineWidth = 1.6;
        ctx.beginPath();
        ctx.moveTo(cx, cy);
        ctx.lineTo(px, py);
        ctx.stroke();
        ctx.restore();

        ctx.beginPath();
        ctx.arc(px, py, 9, 0, Math.PI * 2);
        ctx.fillStyle = 'rgba(249, 115, 22, 0.28)';
        ctx.fill();
      }

      ctx.beginPath();
      ctx.arc(px, py, isSel ? 5.5 : 4.2, 0, Math.PI * 2);
      ctx.fillStyle = col;
      ctx.fill();
      ctx.strokeStyle = isSel ? '#ffffff' : '#0b1120';
      ctx.lineWidth = 1.4;
      ctx.stroke();

      ctx.fillStyle = isSel ? '#ffffff' : 'rgba(226, 232, 240, 0.85)';
      ctx.font = `${isSel ? '700' : '600'} 9px "JetBrains Mono", monospace`;
      const alignRight = px > w - 58 || (px < cx && px >= 58);
      ctx.textAlign = alignRight ? 'right' : 'left';
      ctx.fillText(item.odp.code, px + (alignRight ? -7 : 7), py + 3);

      drawnNodes.push({ item, x: px, y: py });
    });

    // Home marker at center
    ctx.beginPath();
    ctx.arc(cx, cy, 8.5, 0, Math.PI * 2);
    ctx.fillStyle = 'rgba(249, 115, 22, 0.26)';
    ctx.fill();
    ctx.beginPath();
    ctx.arc(cx, cy, 4.5, 0, Math.PI * 2);
    ctx.fillStyle = '#f97316';
    ctx.fill();
    ctx.strokeStyle = '#ffffff';
    ctx.lineWidth = 1.5;
    ctx.stroke();
  };

  const render = () => {
    const { home, ranked } = computeRanked();
    const selId = Number(selectEl.value || 0);
    const bestFree = ranked.find(r => r.hasGps && r.free > 0) || ranked[0];

    if (summaryEl) {
      if (home && bestFree && bestFree.distM !== null) {
        summaryEl.className = 'badge badge-success mono odp-radar-summary';
        summaryEl.textContent = `Terdekat: ${bestFree.odp.code} (${formatGeoDist(bestFree.distM)})`;
      } else if (home) {
        summaryEl.className = 'badge badge-warning mono odp-radar-summary';
        summaryEl.textContent = 'ODP belum bertikor GPS';
      } else {
        summaryEl.className = 'badge badge-muted mono odp-radar-summary';
        summaryEl.textContent = `${ranked.length} Node • Manual / Isi GPS`;
      }
    }

    if (toggleBtnEl) {
      toggleBtnEl.classList.toggle('is-active', isOpen);
      const badgeTxt = (home && bestFree && bestFree.distM !== null)
        ? `🎯 Radar ODP (${formatGeoDist(bestFree.distM)})`
        : '🎯 Radar ODP Terdekat';
      toggleBtnEl.textContent = isOpen ? `${badgeTxt} ▴` : `${badgeTxt} ▾`;
    }

    if (listEl) {
      const topList = ranked.slice(0, 5);
      if (!topList.length) {
        listEl.innerHTML = `<div class="text-muted" style="padding:14px;text-align:center;font-size:11.5px;">Belum ada data ODP di POP ini.</div>`;
      } else {
        listEl.innerHTML = topList.map((r, idx) => {
          const isSel = Number(r.odp.id) === selId;
          const isBest = idx === 0 && home && r.free > 0 && r.distM !== null;
          const estDrop = r.distM !== null ? Math.max(15, Math.round(r.distM * 1.15 + 15)) : null;
          const portBadge = r.free <= 0
            ? '<span class="badge badge-danger psb-tag-pill">Penuh 0/' + r.total + '</span>'
            : `<span class="badge ${r.free <= 2 ? 'badge-gold' : 'badge-success'} mono psb-tag-pill">${r.free}/${r.total} Kosong</span>`;
          return `
            <button type="button" class="odp-radar-item ${isSel ? 'is-selected' : ''} ${r.free <= 0 ? 'is-full' : ''}" data-oid="${r.odp.id}" data-dist="${r.distM ?? ''}">
              <div class="odp-radar-item-top">
                <span class="odp-radar-item-code mono">${esc(r.odp.code)}</span>
                <div style="display:flex;align-items:center;gap:4px;flex-wrap:wrap;">
                  ${isBest ? '<span class="badge badge-info psb-tag-pill">Terdekat</span>' : ''}
                  ${r.areaHit && !home ? '<span class="badge badge-info psb-tag-pill">Satu Area</span>' : ''}
                  ${portBadge}
                </div>
              </div>
              <div class="odp-radar-item-name">${esc(r.odp.name)}${r.odp.area ? ` • ${esc(r.odp.area)}` : ''}</div>
              <div class="odp-radar-item-meta mono">
                <span>${r.distM !== null ? `📏 Jarak: <b>${formatGeoDist(r.distM)}</b>` : '📍 Belum ada tikor GPS'}</span>
                <span>${estDrop !== null ? `🔌 Kabel ±${estDrop}m` : (isSel ? '✓ Dipilih' : 'Klik pilih')}</span>
              </div>
            </button>
          `;
        }).join('');

        listEl.querySelectorAll('.odp-radar-item').forEach(btn => {
          btn.addEventListener('click', () => {
            const oid = btn.getAttribute('data-oid');
            const dRaw = btn.getAttribute('data-dist');
            selectOdpById(oid, dRaw !== '' ? Number(dRaw) : null);
          });
        });
      }
    }

    drawCanvas(home, ranked);
  };

  const setOpen = (next) => {
    isOpen = Boolean(next);
    if (box) box.classList.toggle('is-hidden', !isOpen);
    render();
    if (isOpen) requestAnimationFrame(() => render());
  };

  if (toggleBtnEl) {
    toggleBtnEl.addEventListener('click', () => setOpen(!isOpen));
  }
  if (closeBtn) {
    closeBtn.addEventListener('click', () => setOpen(false));
  }
  if (pasteInp) {
    pasteInp.addEventListener('input', () => {
      const parsed = parseGeoCoordPair(pasteInp.value);
      if (parsed) {
        if (latInp) latInp.value = parsed.lat.toFixed(7);
        if (lngInp) lngInp.value = parsed.lng.toFixed(7);
        render();
        toast(`Koordinat terbaca: ${parsed.lat.toFixed(6)}, ${parsed.lng.toFixed(6)}`, 'success');
      } else if (/maps\.app\.goo\.gl|goo\.gl\/maps/i.test(pasteInp.value)) {
        toast('Link pendek Maps belum berisi angka tikor. Buka link dulu di browser lalu salin URL panjangnya.', 'warning');
      }
    });
  }
  if (latInp) latInp.addEventListener('input', render);
  if (lngInp) lngInp.addEventListener('input', render);
  if (areaInputEl) areaInputEl.addEventListener('input', render);
  selectEl.addEventListener('change', render);

  if (gpsBtn) {
    gpsBtn.addEventListener('click', () => {
      if (!navigator.geolocation) {
        toast('Browser tidak mendukung GPS lokasi langsung. Tempel link Google Maps / koordinat secara manual.', 'warning');
        return;
      }
      gpsBtn.disabled = true;
      gpsBtn.textContent = '⏳...';
      navigator.geolocation.getCurrentPosition(
        (pos) => {
          gpsBtn.disabled = false;
          gpsBtn.textContent = '📍 GPS';
          const la = Number(pos.coords.latitude.toFixed(7));
          const ln = Number(pos.coords.longitude.toFixed(7));
          if (latInp) latInp.value = String(la);
          if (lngInp) lngInp.value = String(ln);
          render();
          toast(`Lokasi GPS terdeteksi (${la}, ${ln})`, 'success');
        },
        (err) => {
          gpsBtn.disabled = false;
          gpsBtn.textContent = '📍 GPS';
          toast(`Gagal membaca GPS (${err.message || 'izin ditolak'}). Silakan tempel koordinat / link Maps.`, 'warning');
        },
        { enableHighAccuracy: true, timeout: 8000 }
      );
    });
  }

  if (canvas) {
    canvas.addEventListener('mousemove', (ev) => {
      const rect = canvas.getBoundingClientRect();
      const x = ev.clientX - rect.left;
      const y = ev.clientY - rect.top;
      const hit = drawnNodes.some(n => Math.hypot(n.x - x, n.y - y) <= 15);
      canvas.style.cursor = hit ? 'pointer' : 'default';
    });
    canvas.addEventListener('click', (ev) => {
      const rect = canvas.getBoundingClientRect();
      const x = ev.clientX - rect.left;
      const y = ev.clientY - rect.top;
      let best = null;
      let bestD = 16;
      drawnNodes.forEach(n => {
        const d = Math.hypot(n.x - x, n.y - y);
        if (d <= bestD) { bestD = d; best = n; }
      });
      if (best) {
        selectOdpById(best.item.odp.id, best.item.distM);
        toast(`Dipilih ${best.item.odp.code} (${formatGeoDist(best.item.distM)})`, 'info');
      }
    });
    if (typeof ResizeObserver !== 'undefined') {
      const ro = new ResizeObserver(() => {
        if (!document.body.contains(canvas)) { ro.disconnect(); return; }
        if (!box.classList.contains('is-hidden')) render();
      });
      ro.observe(canvas);
    }
  }

  render();
  if (isOpen) requestAnimationFrame(() => render());

  return {
    setOdps(nextOdps) {
      odpsList = Array.isArray(nextOdps) ? nextOdps.slice() : [];
      render();
    },
    setArea(nextArea) {
      activeArea = String(nextArea || '');
      render();
    },
    refresh: render,
    setOpen,
  };
}

/**
 * Shared 2-choice selector for Internet Nyala vs Internet Mati on Bayar Sebagian & Janji Bayar modals.
 */
export function renderServiceActionToggle(opts = {}) {
  const uid = String(opts.uid || ('svc_' + Math.random().toString(36).slice(2, 7)));
  const fieldName = String(opts.name || 'service_action');
  const def = opts.defaultAction === 'off' ? 'off' : 'on';
  const showShield = Boolean(opts.showShield);
  const shieldName = String(opts.shieldName || 'service_shield_until');
  const defShield = String(opts.defaultShieldDate || '');
  const minDate = String(opts.minDate || new Date().toISOString().slice(0, 10));
  const title = esc(opts.title || 'Kontrol Koneksi Internet Pelanggan');
  const onLabel = esc(opts.onLabel || 'Internet Nyala');
  const offLabel = esc(opts.offLabel || 'Internet Mati');
  const onDesc = esc(opts.onDesc || 'Aktifkan / buka isolir EXRadius & MikroTik');
  const offDesc = esc(opts.offDesc || 'Matikan / tetap terisolir hingga pelunasan penuh');
  const disabledAttr = opts.disabled ? 'disabled' : '';

  return `
    <div id="${uid}_wrap" class="form-group" style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:10px;">
      <label class="form-label" style="margin-bottom:8px;">${title}</label>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
        <label style="display:flex;align-items:flex-start;gap:8px;padding:8px 10px;border-radius:8px;border:1.5px solid rgba(16,185,129,0.42);background:rgba(16,185,129,0.07);cursor:pointer;">
          <input type="radio" name="${esc(fieldName)}" value="on" ${def === 'on' ? 'checked' : ''} ${disabledAttr}
            onchange="const sh=document.getElementById('${uid}_shield_wrap');if(sh)sh.style.display='';" style="margin-top:2px;accent-color:#059669;">
          <span>
            <b style="display:block;font-size:12px;color:#059669;">🟢 ${onLabel}</b>
            <span class="text-muted" style="font-size:10.5px;line-height:1.3;display:block;">${onDesc}</span>
          </span>
        </label>
        <label style="display:flex;align-items:flex-start;gap:8px;padding:8px 10px;border-radius:8px;border:1.5px solid rgba(244,63,94,0.38);background:rgba(244,63,94,0.06);cursor:pointer;">
          <input type="radio" name="${esc(fieldName)}" value="off" ${def === 'off' ? 'checked' : ''} ${disabledAttr}
            onchange="const sh=document.getElementById('${uid}_shield_wrap');if(sh)sh.style.display='none';" style="margin-top:2px;accent-color:#e11d48;">
          <span>
            <b style="display:block;font-size:12px;color:#e11d48;">🔴 ${offLabel}</b>
            <span class="text-muted" style="font-size:10.5px;line-height:1.3;display:block;">${offDesc}</span>
          </span>
        </label>
      </div>
      ${showShield ? `
        <div id="${uid}_shield_wrap" style="margin-top:8px;padding-top:8px;border-top:1px dashed var(--border);${def === 'on' ? '' : 'display:none;'}">
          <label class="form-label" style="font-size:11px;margin-bottom:4px;">Lindungi dari Auto-Isolir s/d Tanggal (Opsional — Janji Lunas Sisa)</label>
          <input type="date" name="${esc(shieldName)}" class="input mono" min="${esc(minDate)}" value="${esc(defShield)}" ${disabledAttr} style="font-size:12px;padding:5px 8px;">
        </div>
      ` : ''}
    </div>
  `;
}

/**
 * Shared Smart Settlement Discount widget ("Diskon Pelunasan") for Billing, Kolektor, & Setoran modals.
 */
export function renderSettlementDiscountBox(opts = {}) {
  const uid = String(opts.uid || 'sdisc');
  const claimable = Math.max(0, Math.round(Number(opts.claimable || 0)));
  return `
    <div id="${uid}_box" class="form-group full" style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:10px;">
      <input type="hidden" id="${uid}_disc_amt" name="discount_amount" value="0">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
        <label class="form-label" style="margin:0;">🏷️ Diskon Pelunasan (Opsional)</label>
        <span id="${uid}_badge" class="mono" style="font-size:11.5px;font-weight:700;color:var(--emerald);">Net: ${fmtRp(claimable)}</span>
      </div>
      <div style="display:grid;grid-template-columns:130px 1fr;gap:8px;align-items:center;">
        <select id="${uid}_mode" class="input" style="font-size:12px;padding:6px 8px;">
          <option value="none">Tanpa Diskon</option>
          <option value="flat">Potongan (Rp)</option>
          <option value="percent">Persen (%)</option>
        </select>
        <input id="${uid}_val" type="number" class="input mono" min="0" step="1" value="0" disabled placeholder="Nominal / %" style="font-size:12.5px;padding:6px 9px;">
      </div>
      <div id="${uid}_extra" style="display:none;margin-top:8px;">
        <div style="display:flex;gap:5px;flex-wrap:wrap;margin-bottom:6px;">
          <button type="button" class="btn btn-ghost btn-sm" data-disc-preset="pct:10" style="font-size:10.5px;padding:2px 8px;">10%</button>
          <button type="button" class="btn btn-ghost btn-sm" data-disc-preset="pct:25" style="font-size:10.5px;padding:2px 8px;">25%</button>
          <button type="button" class="btn btn-ghost btn-sm" data-disc-preset="pct:50" style="font-size:10.5px;padding:2px 8px;">50%</button>
          <button type="button" class="btn btn-ghost btn-sm" data-disc-preset="flat:20000" style="font-size:10.5px;padding:2px 8px;">Rp 20rb</button>
          <button type="button" class="btn btn-ghost btn-sm" data-disc-preset="flat:50000" style="font-size:10.5px;padding:2px 8px;">Rp 50rb</button>
        </div>
        <input id="${uid}_reason" name="discount_reason" class="input" placeholder="Alasan diskon (mis: Promo pelunasan / Kompensasi gangguan)" style="font-size:12px;padding:6px 9px;">
      </div>
    </div>
  `;
}

export function bindSettlementDiscountBox(uid, initialClaimable, hooks = {}) {
  let maxClaim = Math.max(0, Math.round(Number(initialClaimable || 0)));
  const modeEl = document.getElementById(`${uid}_mode`);
  const valEl = document.getElementById(`${uid}_val`);
  const amtEl = document.getElementById(`${uid}_disc_amt`);
  const extraEl = document.getElementById(`${uid}_extra`);
  const badgeEl = document.getElementById(`${uid}_badge`);
  const boxEl = document.getElementById(`${uid}_box`);
  const payInp = hooks.payInputId ? document.getElementById(hooks.payInputId) : null;

  const compute = (syncCash = true) => {
    const mode = modeEl?.value || 'none';
    const raw = Math.max(0, Number(valEl?.value || 0));
    let disc = 0;
    if (mode === 'percent') {
      const pct = Math.min(100, raw);
      disc = Math.round((maxClaim * pct) / 100);
    } else if (mode === 'flat') {
      disc = Math.round(Math.min(maxClaim, raw));
    }
    disc = Math.max(0, Math.min(maxClaim, disc));
    const net = Math.max(0, maxClaim - disc);

    if (valEl) {
      valEl.disabled = mode === 'none';
      valEl.max = mode === 'percent' ? '100' : String(maxClaim);
      if (mode === 'none') valEl.value = '0';
    }
    if (extraEl) extraEl.style.display = mode === 'none' ? 'none' : 'block';
    if (amtEl) amtEl.value = String(disc);
    if (badgeEl) {
      badgeEl.innerHTML = disc > 0
        ? `<span style="color:var(--amber);">-${fmtRp(disc)}</span> → <span style="color:var(--emerald);">Net: ${fmtRp(net)}</span>`
        : `Net: ${fmtRp(net)}`;
    }
    if (payInp) {
      payInp.min = net < 1000 ? '0' : '1000';
      payInp.max = String(net);
      if (syncCash && (!hooks.onlySyncWhenAuto || hooks.onlySyncWhenAuto())) {
        payInp.value = String(net);
        payInp.dispatchEvent(new Event('input'));
      } else if (Number(payInp.value || 0) > net) {
        payInp.value = String(net);
        payInp.dispatchEvent(new Event('input'));
      }
    }
    if (typeof hooks.onUpdate === 'function') {
      hooks.onUpdate({ disc, net, maxClaim });
    }
    return { disc, net, maxClaim };
  };

  modeEl?.addEventListener('change', () => compute(true));
  valEl?.addEventListener('input', () => compute(true));
  boxEl?.querySelectorAll('[data-disc-preset]').forEach(btn => {
    btn.addEventListener('click', () => {
      const [kind, numStr] = String(btn.getAttribute('data-disc-preset') || '').split(':');
      if (modeEl) modeEl.value = kind === 'pct' ? 'percent' : 'flat';
      if (valEl) valEl.value = String(Number(numStr || 0));
      compute(true);
    });
  });

  compute(false);

  return {
    setClaimable(nextClaim) {
      maxClaim = Math.max(0, Math.round(Number(nextClaim || 0)));
      return compute(true);
    },
    getState() {
      const disc = Number(amtEl?.value || 0);
      return { disc, net: Math.max(0, maxClaim - disc), maxClaim };
    },
  };
}

export function showProfileSyncResultModal(d, titlePrefix = 'Hasil Sync Real') {
  if (!d || !d.mikrotik) return;
  const rRows = d.mikrotik.router_results || [];
  const rad = d.radius || {};
  const attrRows = Object.entries(rad.radius_reply || {})
    .map(([k, v]) => `<tr><td class="mono">${esc(k)}</td><td class="mono"><b>${esc(v)}</b></td></tr>`)
    .join('');
  const chkRows = Object.entries(rad.radius_check || {})
    .map(([k, v]) => `<tr><td class="mono">${esc(k)}</td><td class="mono"><b>${esc(v)}</b></td></tr>`)
    .join('');
  openModal(`⚡ ${esc(titlePrefix)} — ${esc(d.package_name || d.mikrotik.profile)}`, `
    <div style="margin-bottom:12px;">
      <div style="font-size:12px;font-weight:800;margin-bottom:6px;">FreeRADIUS SQL Group: <code class="mono">${esc(rad.groupname || '-')}</code></div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Attribute EXRadius</th><th>Nilai Aktif (Real)</th></tr></thead>
          <tbody>${attrRows}${chkRows}</tbody>
        </table>
      </div>
    </div>
    <div>
      <div style="font-size:12px;font-weight:800;margin-bottom:6px;">Push Profil Router MikroTik API (${d.mikrotik.synced_count || 0}/${d.mikrotik.routers_total || 0} Berhasil)</div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Router</th><th>Status</th><th>Detail</th></tr></thead>
          <tbody>
            ${rRows.length ? rRows.map(rr => `
              <tr>
                <td><b>${esc(rr.router_name || '-')}</b><div class="text-muted mono" style="font-size:10.5px;">${esc(rr.host || '')}</div></td>
                <td><span class="badge ${rr.status === 'synced' ? 'badge-success' : (rr.status === 'skipped' ? 'badge-muted' : 'badge-danger')}">${esc(String(rr.status || '').toUpperCase())}</span></td>
                <td class="mono" style="font-size:11.5px;">${rr.status === 'synced' ? `${esc(rr.action)} (${esc(rr.type)}) • ${esc(rr.rate_limit || '')}${rr.session_timeout ? ' • timeout ' + esc(rr.session_timeout) : ''}` : esc(rr.message || '-')}</td>
              </tr>
            `).join('') : '<tr><td colspan="3" class="text-muted" style="text-align:center;">Belum ada router MikroTik aktif terdaftar.</td></tr>'}
          </tbody>
        </table>
      </div>
    </div>
    <div style="display:flex;justify-content:flex-end;margin-top:14px;">
      <button class="btn btn-primary btn-sm" onclick="App.closeModal()">Tutup</button>
    </div>
  `, 680);
}
