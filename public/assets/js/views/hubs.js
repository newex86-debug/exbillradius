/**
 * VizBill — Unified Tabbed Hub Views (Jaringan & NOC, Master Data, Komunikasi & Sistem)
 */
import { esc } from './shared.js?v=11.63';

const HUB_DEFS = {
  voucher_hub: {
    title: 'Hotspot & Voucher Terpadu',
    subtitle: 'Data Voucher, Monitor Sesi Real-Time, Penjualan Reseller POS, Voucher Expired & Voucher Gratis ONT',
    tabs: [
      { id: 'vouchers',        label: 'Data Voucher',          icon: '🎫', badge: 'STOK' },
      { id: 'voucher_monitor', label: 'Monitor Sesi Voucher',  icon: '📡', badgeKey: 'voucher_online', badgeSuffix: ' ON' },
      { id: 'voucher_sales',   label: 'Penjualan Voucher',     icon: '🛍️', badge: 'POS' },
      { id: 'voucher_expired', label: 'Voucher Expired',       icon: '⏱️' },
      { id: 'free_vouchers',   label: 'Data Voucher Gratis',   icon: '🎁' },
    ],
  },
  mitra_hub: {
    title: 'Mitra Reseller, Master Biller & Isi Saldo',
    subtitle: 'Pendaftaran Reseller Voucher/Biller, Master Tarif & POS Loket Biller, serta Riwayat Isi Saldo',
    tabs: [
      { id: 'reseller_partners', label: 'Pendaftaran Mitra',   icon: '🏪', badge: 'MITRA' },
      { id: 'biller_master',     label: 'Master Biller',       icon: '🧾', badge: 'LOKET' },
      { id: 'reseller_topups',   label: 'Riwayat Isi Saldo',   icon: '💳', badgeKey: 'topup_pending' },
    ],
  },
  reseller_billing_hub: {
    title: 'Penagihan, Pelunasan & Keuangan Mitra',
    subtitle: 'Penagihan Kasbon & Konsinyasi, Validasi Setoran Kolektor & Analisis Profitabilitas Voucher',
    tabs: [
      { id: 'reseller_billing',     label: 'Penagihan Reseller',  icon: '📋', badgeKey: 'reseller_unpaid' },
      { id: 'reseller_settlements', label: 'Pelunasan & Validasi', icon: '✅', badgeKey: 'reseller_pending_settle' },
      { id: 'voucher_finance',      label: 'Keuangan Voucher',    icon: '📊', badge: 'P&L' },
    ],
  },
  network_hub: {
    title: 'Jaringan, RADIUS & NOC',
    subtitle: 'FreeRADIUS 3.x / NAS, MikroTik Live Monitor, Peta FTTH (OLT/ODP) & Remote ONT via IP',
    tabs: [
      { id: 'radius',     label: 'RADIUS & NAS Server',  icon: '🛡️', badge: 'AAA' },
      { id: 'routers',    label: 'Data Router Mikrotik', icon: '🖧',  badge: 'RTR' },
      { id: 'noc',        label: 'MikroTik & Live NOC',  icon: '📡' },
      { id: 'ftth',        label: 'Data Jaringan ODP',      icon: '🗺️' },
      { id: 'radar_tikor', label: 'Radar Tikor & Terdekat', icon: '🎯', badge: 'GPS' },
      { id: 'remote_ont',  label: 'Remote ONT (IP)',        icon: '🌐', badge: 'IP' },
    ],
  },
  master_hub: {
    title: 'Master Data & Pengaturan Inti',
    subtitle: 'Wilayah/ONT, Paket Internet, POP/Cabang, Karyawan & Payroll, Pengaturan Invoice & Payment Gateway',
    tabs: [
      { id: 'master_data',   label: 'Wilayah, ONT & Referensi', icon: '🗂️', badge: 'REF' },
      { id: 'packages',      label: 'Paket Internet',           icon: '⚡' },
      { id: 'pops',          label: 'Manajemen POP / Cabang',   icon: '📍', badge: 'POP' },
      { id: 'payroll',       label: 'Karyawan & Payroll',       icon: '👥', badge: 'HR' },
      { id: 'billing_cycle', label: 'Pengaturan Invoice',       icon: '🗓️', badge: 'AUTO' },
      { id: 'gateway',       label: 'Payment Gateway',          icon: '💳', badge: 'QRIS' },
    ],
  },
  system_hub: {
    title: 'Komunikasi & Sistem',
    subtitle: 'Smart AI Insights, WhatsApp Gateway, Pengaturan Aplikasi & Manajemen Sewa SaaS',
    tabs: [
      { id: 'intelligence', label: 'Smart AI Insights',  icon: '🧠', badge: 'AI' },
      { id: 'whatsapp',     label: 'WhatsApp Gateway',   icon: '💬' },
      { id: 'settings',     label: 'Pengaturan & Audit',  icon: '⚙️' },
      { id: 'saas_manager', label: 'Sewa SaaS & Tenant',  icon: '💼', badge: 'SAAS' },
      { id: 'migration',    label: 'Migrasi Billing Lain', icon: '🚚', badge: 'IMPORT' },
    ],
  },
};

const HUB_TAB_STORAGE_KEY = 'vizbill_hub_tabs';
const _activeHubTab = (() => {
  const defaults = {
    voucher_hub: 'vouchers',
    mitra_hub: 'reseller_partners',
    reseller_billing_hub: 'reseller_billing',
    network_hub: 'radius',
    master_hub: 'master_data',
    system_hub: 'intelligence',
  };
  try {
    const raw = sessionStorage.getItem(HUB_TAB_STORAGE_KEY);
    if (raw) {
      const merged = { ...defaults, ...JSON.parse(raw) };
      for (const k of Object.keys(defaults)) {
        const allowed = (HUB_DEFS[k]?.tabs || []).map(t => t.id);
        if (!allowed.includes(merged[k])) merged[k] = defaults[k];
      }
      return merged;
    }
  } catch (_) {}
  return defaults;
})();

function saveHubTabs() {
  try { sessionStorage.setItem(HUB_TAB_STORAGE_KEY, JSON.stringify(_activeHubTab)); } catch (_) {}
}

function resolveTabBadge(t) {
  const nb = window.App?.state?.navBadges;
  if (t.badgeKey && nb) {
    const val = Number(nb[t.badgeKey] || 0);
    if (val > 0) return `${val}${t.badgeSuffix || ''}`;
  }
  return t.badge || '';
}

function renderHubShell(el, hubKey, activeTab) {
  const def = HUB_DEFS[hubKey];
  if (!def) return null;

  const existingBar = el.querySelector(`.hub-shell[data-hub="${hubKey}"]`);
  const barHtml = `
    <div id="hubTabBar" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:10px 14px;border-radius:14px;background:var(--bg-surface);border:1px solid var(--border);margin-bottom:14px;box-shadow:var(--shadow-sm,0 1px 3px rgba(0,0,0,0.04));">
      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
        ${def.tabs.map(t => {
          const isAct = t.id === activeTab;
          const badgeTxt = resolveTabBadge(t);
          return `
            <button type="button" class="btn ${isAct ? 'btn-primary' : 'btn-ghost'} btn-sm" style="display:inline-flex;align-items:center;gap:6px;padding:7px 13px;font-weight:${isAct ? '700' : '600'};" onclick="Views.switchHubTab('${hubKey}', '${t.id}')">
              <span>${t.icon}</span>
              <span>${esc(t.label)}</span>
              ${badgeTxt ? `<span class="badge ${isAct ? '' : (t.badgeKey ? 'badge-warning' : 'badge-info')}" style="${isAct ? 'background:rgba(255,255,255,0.22);color:#fff;border-color:transparent;' : ''}font-size:9.5px;padding:1px 6px;">${esc(badgeTxt)}</span>` : ''}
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
  saveHubTabs();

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

export async function voucher_hub(el, forcedTab = null) {
  return renderHub(el, 'voucher_hub', forcedTab);
}

export async function mitra_hub(el, forcedTab = null) {
  return renderHub(el, 'mitra_hub', forcedTab);
}

export async function reseller_billing_hub(el, forcedTab = null) {
  return renderHub(el, 'reseller_billing_hub', forcedTab);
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
  saveHubTabs();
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

function syncActiveHubBadges() {
  const shell = document.querySelector('#viewContainer .hub-shell[data-hub]');
  if (!shell) return;
  const hubKey = shell.getAttribute('data-hub');
  const activeTab = _activeHubTab[hubKey];
  if (hubKey && activeTab) {
    renderHubShell(document.getElementById('viewContainer'), hubKey, activeTab);
  }
}

export const exportsMap = {
  voucher_hub,
  mitra_hub,
  reseller_billing_hub,
  network_hub,
  master_hub,
  system_hub,
  switchHubTab,
  getActiveHubTab,
  syncActiveHubBadges,
};
