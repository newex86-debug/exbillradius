/**
 * VizBill — Shared View Helpers & App Bridge for Modular ES Views
 */
export const AppRef = window.App;

export const {
  api,
  fmtRp,
  esc,
  escJs,
  statusBadge,
  opticalBadge,
  toast,
  openModal,
  closeModal,
  openDrawer,
  closeDrawer,
  navigate,
  state,
} = window.App;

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
  check: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>',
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
        return `
          <${tag} class="fin-kpi ${c.tone || 'fin-tone-slate'} ${c.onclick ? 'is-clickable' : ''} ${isAct ? 'active' : ''}" ${attr}>
            <div class="fin-kpi-top">
              <span class="fin-kpi-title"><span class="fin-kpi-dot"></span><span>${esc(c.title || '')}</span></span>
              ${c.pill ? `<span class="fin-kpi-pill">${esc(c.pill)}</span>` : ''}
            </div>
            <div class="fin-kpi-val" ${c.valStyle ? `style="${c.valStyle}"` : ''}>${esc(String(c.value ?? '0'))}</div>
            <div class="fin-kpi-meta">${c.metaHtml || esc(c.meta || '')}</div>
          </${tag}>
        `;
      }).join('')}
    </div>
  `;
}
