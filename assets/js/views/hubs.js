/**
 * VizBill â€” Unified Tabbed Hub Views (Jaringan & NOC, Master Data, Komunikasi & Sistem)
 */
import { esc } from './shared.js?v=10.69';

const HUB_DEFS = {
  network_hub: {
    title: 'Jaringan, RADIUS & NOC',
    subtitle: 'FreeRADIUS 3.x / NAS, MikroTik Live Monitor, Peta FTTH (OLT/ODP) & Remote ONT via IP',
    tabs: [
      { id: 'radius',     label: 'RADIUS & NAS Server',  icon: 'ðŸ›¡ï¸', badge: 'AAA' },
      { id: 'routers',    label: 'Data Router Mikrotik', icon: 'ðŸ–§',  badge: 'RTR' },
      { id: 'noc',        label: 'MikroTik & Live NOC',  icon: 'ðŸ“¡' },
      { id: 'ftth',        label: 'Data Jaringan ODP',      icon: 'ðŸ—ºï¸' },
      { id: 'radar_tikor', label: 'Radar Tikor & Terdekat', icon: 'ðŸŽ¯', badge: 'GPS' },
      { id: 'remote_ont',  label: 'Remote ONT (IP)',        icon: 'ðŸŒ', badge: 'IP' },
    ],
  },
  master_hub: {
    title: 'Master Data & Pengaturan Inti',
    subtitle: 'Wilayah/ONT, Paket Internet, POP/Cabang, Karyawan & Payroll, Pengaturan Invoice & Payment Gateway',
    tabs: [
      { id: 'master_data',   label: 'Wilayah, ONT & Referensi', icon: 'ðŸ—‚ï¸', badge: 'REF' },
      { id: 'packages',      label: 'Paket Internet',           icon: 'âš¡' },
      { id: 'pops',          label: 'Manajemen POP / Cabang',   icon: 'ðŸ“', badge: 'POP' },
      { id: 'payroll',       label: 'Karyawan & Payroll',       icon: 'ðŸ‘¥', badge: 'HR' },
      { id: 'billing_cycle', label: 'Pengaturan Invoice',       icon: 'ðŸ—“ï¸', badge: 'AUTO' },
      { id: 'gateway',       label: 'Payment Gateway',          icon: 'ðŸ’³', badge: 'QRIS' },
    ],
  },
  system_hub: {
    title: 'Komunikasi & Sistem',
    subtitle: 'Smart AI Insights, WhatsApp Gateway, Pengaturan Aplikasi & Manajemen Sewa SaaS',
    tabs: [
      { id: 'intelligence', label: 'Smart AI Insights',  icon: 'ðŸ§ ', badge: 'AI' },
      { id: 'whatsapp',     label: 'WhatsApp Gateway',   icon: 'ðŸ’¬' },
      { id: 'settings',     label: 'Pengaturan & Audit',  icon: 'âš™ï¸' },
      { id: 'saas_manager', label: 'Sewa SaaS & Tenant',  icon: 'ðŸ’¼', badge: 'SAAS' },
      { id: 'migration',    label: 'Migrasi Billing Lain', icon: 'ðŸšš', badge: 'IMPORT' },
    ],
  },
};

const _activeHubTab = {
  network_hub: 'radius',
  master_hub: 'master_data',
  system_hub: 'intelligence',
};

function renderHubShell(el, hubKey, activeTab) {
  const def = HUB_DEFS[hubKey];
  if (!def) return null;

  const existingBar = el.querySelector(`.hub-shell[data-hub="${hubKey}"]`);
  const barHtml = `
    <div id="hubTabBar" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:10px 14px;border-radius:14px;background:var(--bg-surface);border:1px solid var(--border);margin-bottom:14px;box-shadow:var(--shadow-sm,0 1px 3px rgba(0,0,0,0.04));">
      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
        ${def.tabs.map(t => {
          const isAct = t.id === activeTab;
          return `
            <button type="button" class="btn ${isAct ? 'btn-primary' : 'btn-ghost'} btn-sm" style="display:inline-flex;align-items:center;gap:6px;padding:7px 13px;font-weight:${isAct ? '700' : '600'};" onclick="Views.switchHubTab('${hubKey}', '${t.id}')">
              <span>${t.icon}</span>
              <span>${esc(t.label)}</span>
              ${t.badge ? `<span class="badge ${isAct ? '' : 'badge-info'}" style="${isAct ? 'background:rgba(255,255,255,0.22);color:#fff;border-color:transparent;' : ''}font-size:9.5px;padding:1px 6px;">${esc(t.badge)}</span>` : ''}
            </button>`;
        }).join('')}
      </div>
      <div class="text-muted" style="font-size:11.5px;display:flex;align-items:center;gap:6px;">
        <span class="badge badge-muted" style="font-size:10px;">${def.tabs.length} Tab Terpadu</span>
      </div>
    </div>
  `;

  if (existingBar) {
    const oldBar = existingBar.querySelector('#hubTabBar');
    if (oldBar) {
      oldBar.outerHTML = barHtml;
    }
    return existingBar.querySelector('#hubSubContent');
  }

  el.innerHTML = `
    <div class="hub-shell" data-hub="${esc(hubKey)}">
      ${barHtml}
      <div id="hubSubContent">
        <div class="card" style="text-align:center;padding:42px;color:var(--text-secondary);">Memuat tab modul...</div>
      </div>
    </div>
  `;
  return el.querySelector('#hubSubContent');
}

async function renderHub(el, hubKey, forcedTab = null) {
  const def = HUB_DEFS[hubKey];
  if (!def) return;

  const validIds = def.tabs.map(t => t.id);
  const tabId = (forcedTab && validIds.includes(forcedTab))
    ? forcedTab
    : (_activeHubTab[hubKey] || validIds[0]);
  _activeHubTab[hubKey] = tabId;

  const subEl = renderHubShell(el, hubKey, tabId);
  if (!subEl) return;

  subEl.innerHTML = `<div class="card" style="text-align:center;padding:42px;color:var(--text-secondary);">Memuat ${esc(def.tabs.find(t => t.id === tabId)?.label || tabId)}...</div>`;

  if (window.Views && typeof window.Views.ensureRoute === 'function') {
    await window.Views.ensureRoute(tabId);
  }
  if (window.Views && typeof window.Views[tabId] === 'function') {
    await window.Views[tabId](subEl);
  } else {
    subEl.innerHTML = `<div class="card" style="border-color:var(--rose);">Tab modul <b>${esc(tabId)}</b> tidak ditemukan.</div>`;
  }
}

export async function network_hub(el, forcedTab = null) {
  return renderHub(el, 'network_hub', forcedTab);
}

export async function master_hub(el, forcedTab = null) {
  return renderHub(el, 'master_hub', forcedTab);
}

export async function system_hub(el, forcedTab = null) {
  return renderHub(el, 'system_hub', forcedTab);
}

function switchHubTab(hubKey, tabId) {
  _activeHubTab[hubKey] = tabId;
  if (window.App && typeof window.App.navigate === 'function') {
    window.App.navigate(tabId);
    return;
  }
  const el = document.getElementById('viewContainer');
  if (el) renderHub(el, hubKey, tabId);
}

function getActiveHubTab(hubKey) {
  return _activeHubTab[hubKey] || HUB_DEFS[hubKey]?.tabs?.[0]?.id || '';
}

export const exportsMap = {
  network_hub,
  master_hub,
  system_hub,
  switchHubTab,
  getActiveHubTab,
};
