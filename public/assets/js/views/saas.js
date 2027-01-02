import { api, fmtRp, esc, escJs, statusBadge, toast, openModal, closeModal, navigate, copyCode, state, renderExecutiveTiles, EXEC_ICONS } from './shared.js?v=12.63';

// =========================================================================
// 19. COMMERCIAL ISP SAAS & MULTI-TENANT OWNER CONSOLE
// =========================================================================
const SAAS_TAB_STORAGE_KEY = 'vizbill_saas_tab';
const SAAS_VALID_TABS = ['tenants', 'registrations', 'plans', 'invoices', 'billing_cycle', 'payment_gateway', 'finance', 'domain', 'calculator'];
function loadSavedSaasTab() {
  try {
    const t = sessionStorage.getItem(SAAS_TAB_STORAGE_KEY) || 'tenants';
    return SAAS_VALID_TABS.includes(t) ? t : 'tenants';
  } catch (_) {
    return 'tenants';
  }
}
function saveActiveSaasTab(tab) {
  try {
    if (SAAS_VALID_TABS.includes(tab)) sessionStorage.setItem(SAAS_TAB_STORAGE_KEY, tab);
  } catch (_) {}
}
let _saasTab = loadSavedSaasTab();
let _saasSearch = '';
let _saasStatusFilter = 'all';
let _saasRegFilter = 'all';
let _tenantCycle = 'monthly';
let _tenantSubCache = null;
let _saasFinFilters = {
  period: new Date().toISOString().slice(0, 7),
  year: String(new Date().getFullYear()),
  direction: 'all',
  category: 'all',
  q: '',
};
let _saasFinCache = null;
let _saasCache = { stats: {}, tenants: [], plans: [], invoices: [], calc_config: {}, domain_config: {}, billing_cycle_config: {}, payment_gateway_config: {}, context: {} };

const fmtNumId = (v) => Number(v || 0).toLocaleString('id-ID');
const fmtLim = (v) => Number(v || 0) === 0 ? '∞' : fmtNumId(v);
const fmtRouterSpec = (v) => Number(v || 0) === 0 ? '> 30 Router MikroTik' : `${fmtNumId(v)} Router MikroTik`;
const fmtPppoeSpec = (v) => Number(v || 0) === 0 ? '> 5.000 PPPoE/DHCP' : `${fmtNumId(v)} PPPoE/DHCP`;
const fmtVoucherSpec = (v) => Number(v || 0) === 0 ? '> 100.000 Voucher' : `${fmtNumId(v)} Voucher`;
const fmtOnlineSpec = (v) => Number(v || 0) === 0 ? '> 6.000 User Online' : `${fmtNumId(v)} User Online`;

function renderSaasMainQuotaChecklist(p) {
  return `
    <div class="saas-spec-list" style="margin-bottom:8px;">
      <div style="font-size:10.5px;font-weight:800;letter-spacing:0.05em;color:var(--accent);text-transform:uppercase;margin-bottom:4px;">FITUR UTAMA:</div>
      <div class="saas-spec-row" style="justify-content:flex-start;gap:7px;">
        <span style="color:var(--accent);font-weight:900;">✓</span>
        <span class="mono" style="font-size:12.5px;">${fmtRouterSpec(p.max_routers)}</span>
      </div>
      <div class="saas-spec-row" style="justify-content:flex-start;gap:7px;">
        <span style="color:var(--accent);font-weight:900;">✓</span>
        <span class="mono" style="font-size:12.5px;">${fmtPppoeSpec(p.max_pppoe)}</span>
      </div>
      <div class="saas-spec-row" style="justify-content:flex-start;gap:7px;">
        <span style="color:var(--accent);font-weight:900;">✓</span>
        <span class="mono" style="font-size:12.5px;">${fmtVoucherSpec(p.max_vouchers)}</span>
      </div>
      <div class="saas-spec-row" style="justify-content:flex-start;gap:7px;">
        <span style="color:var(--accent);font-weight:900;">✓</span>
        <span class="mono" style="font-size:12.5px;font-weight:800;">${fmtOnlineSpec(p.max_online_users)}</span>
      </div>
    </div>
  `;
}

function buildSaasFinUrl(base) {
  const sp = new URLSearchParams({
    period: _saasFinFilters.period || 'all',
    year: _saasFinFilters.year || String(new Date().getFullYear()),
    direction: _saasFinFilters.direction || 'all',
    category: _saasFinFilters.category || 'all',
    q: _saasFinFilters.q || '',
  });
  return base + sp.toString();
}

function renderSaasFinSvg(series) {
  if (!series || !series.length) return '<div class="text-muted text-center" style="padding:32px;">Belum ada data bulanan.</div>';
  const maxVal = Math.max(100000, ...series.map(m => Math.max(Number(m.in || 0), Number(m.out || 0))));
  const w = 680;
  const h = 170;
  const padL = 10;
  const padB = 26;
  const ch = h - padB - 14;
  const slotW = (w - padL * 2) / series.length;
  const bars = series.map((m, i) => {
    const x = padL + i * slotW + 6;
    const bw = Math.max(18, slotW - 14);
    const half = Math.floor((bw - 3) / 2);
    const inVal = Number(m.in || 0);
    const outVal = Number(m.out || 0);
    const inH = inVal > 0 ? Math.max(4, Math.round((inVal / maxVal) * ch)) : 2;
    const outH = outVal > 0 ? Math.max(4, Math.round((outVal / maxVal) * ch)) : 2;
    const inFill = inVal > 0 ? '#059669' : 'rgba(148,163,184,0.28)';
    const outFill = outVal > 0 ? '#e11d48' : 'rgba(148,163,184,0.28)';
    return `
      <g>
        <title>${esc(m.ym)} • Masuk: ${fmtRp(inVal)} | Keluar: ${fmtRp(outVal)} | Laba: ${fmtRp(m.profit)}</title>
        <rect x="${x}" y="${14 + ch - inH}" width="${half}" height="${inH}" rx="2" fill="${inFill}"></rect>
        <rect x="${x + half + 3}" y="${14 + ch - outH}" width="${half}" height="${outH}" rx="2" fill="${outFill}" opacity="${outVal > 0 ? '0.84' : '1'}"></rect>
        <text x="${x + bw / 2}" y="${h - 8}" text-anchor="middle" font-size="10" fill="#64748b" font-family="JetBrains Mono, monospace">${esc(m.label)}</text>
      </g>`;
  }).join('');
  return `
    <div style="overflow-x:auto;">
      <svg viewBox="0 0 ${w} ${h}" style="width:100%;min-width:500px;height:180px;display:block;">
        <line x1="8" y1="${14 + ch}" x2="${w - 8}" y2="${14 + ch}" stroke="#e2e8f0" stroke-width="1"/>
        ${bars}
      </svg>
    </div>
    <div style="display:flex;gap:16px;justify-content:center;font-size:11px;color:var(--text-muted);margin-top:4px;">
      <span><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:#059669;margin-right:4px;"></span>Uang Sewa Masuk</span>
      <span><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:#e11d48;opacity:0.82;margin-right:4px;"></span>Biaya Server &amp; Ops</span>
    </div>`;
}

function getSaasQuotaRates() {
  const qr = _saasCache?.calc_config?.quota_rates || {};
  return {
    baseFee: Math.max(0, Number(qr.base_fee ?? qr.baseFee ?? 55000)),
    perRouter: Math.max(0, Number(qr.per_router ?? qr.perRouter ?? 20000)),
    perPppoe: Math.max(0, Number(qr.per_pppoe ?? qr.perPppoe ?? 100)),
    perVoucher: Math.max(0, Number(qr.per_voucher ?? qr.perVoucher ?? 2)),
    perOnline: Math.max(0, Number(qr.per_online ?? qr.perOnline ?? 100)),
  };
}

function computeSaasScaleNodes(totalTenants, totalOnlineCap, scaleStepTenants, onlinePerNode, concurrencyPct = 40) {
  const tenantNodes = totalTenants > 0 ? Math.floor(Math.max(0, totalTenants - 1) / Math.max(1, scaleStepTenants)) : 0;
  const effConcurrent = Math.round(Math.max(0, totalOnlineCap) * (Math.min(100, Math.max(10, concurrencyPct)) / 100));
  const onlineNodes = effConcurrent > 0 ? Math.floor(Math.max(0, effConcurrent - 1) / Math.max(100, onlinePerNode)) : 0;
  return {
    tenantNodes,
    onlineNodes,
    effConcurrent,
    nodes: Math.max(tenantNodes, onlineNodes),
    trigger: onlineNodes > tenantNodes ? 'beban online' : 'jumlah tenant',
  };
}

function computeSaasVpsCapacity(spec = {}, opts = {}) {
  const cpu = Math.max(1, Number(spec.cpu_cores || 4));
  const ram = Math.max(1, Number(spec.ram_gb || 8));
  const disk = Math.max(20, Number(spec.disk_gb || 120));
  const hasDedicatedRadius = Boolean(opts.hasDedicatedRadius);
  const avgConcurrentPerTenant = Math.max(50, Number(opts.avgConcurrentPerTenant || 320));
  const simTenants = Math.max(0, Number(opts.simTenants || 0));
  const simConcurrent = Math.max(0, Number(opts.simConcurrent || 0));

  const usableCpu = Math.max(0.5, cpu - (hasDedicatedRadius ? 0.5 : 0.75));
  const usableRamMb = Math.max(512, (ram * 1024) - (hasDedicatedRadius ? 768 : 1024));
  const usableDiskGb = Math.max(5, disk - 15);

  const cpuMaxOnline = Math.round(usableCpu * (hasDedicatedRadius ? 2500 : 1800));
  const cpuMaxTenants = Math.max(2, Math.floor(usableCpu * 11));
  const ramMaxOnline = Math.round(usableRamMb * 1.1);
  const ramPerTenantMb = 140 + (0.35 * avgConcurrentPerTenant);
  const ramPerTenantMbInt = Math.round(ramPerTenantMb);
  const diskPerTenantMb = 450;
  const cpuPerTenant = Number(Math.max(1 / 11, avgConcurrentPerTenant / (hasDedicatedRadius ? 2500 : 1800)).toFixed(2));
  const ramMaxTenants = Math.max(2, Math.floor(usableRamMb / ramPerTenantMb));
  const diskMaxTenants = Math.max(2, Math.floor((usableDiskGb * 1024) / diskPerTenantMb));

  const safeOnline = Math.max(200, Math.min(cpuMaxOnline, ramMaxOnline));
  const onlineMaxTenants = Math.max(1, Math.floor(safeOnline / avgConcurrentPerTenant));
  const safeTenants = Math.max(1, Math.min(cpuMaxTenants, ramMaxTenants, diskMaxTenants, onlineMaxTenants));

  let bottleneck = 'RAM';
  if (onlineMaxTenants <= ramMaxTenants && onlineMaxTenants <= cpuMaxTenants && onlineMaxTenants <= diskMaxTenants) bottleneck = 'User Online';
  else if (cpuMaxTenants <= ramMaxTenants && cpuMaxTenants <= diskMaxTenants) bottleneck = 'CPU';
  else if (diskMaxTenants <= ramMaxTenants && diskMaxTenants <= cpuMaxTenants) bottleneck = 'Storage NVMe';

  const cpuUsedPct = Math.round(((simTenants / Math.max(1, cpuMaxTenants)) * 55 + (simConcurrent / Math.max(1, cpuMaxOnline)) * 45));
  const ramUsedPct = Math.round(((simTenants * ramPerTenantMb) / usableRamMb) * 100);
  const diskUsedPct = Math.round(((simTenants * diskPerTenantMb) / (usableDiskGb * 1024)) * 100);
  const neededNodes = Math.max(1, Math.ceil(Math.max(simTenants / safeTenants, simConcurrent / safeOnline)));

  return {
    cpu, ram, disk,
    cpuPerTenant, ramPerTenantMb: ramPerTenantMbInt, diskPerTenantMb,
    cpuMaxOnline, cpuMaxTenants, ramMaxOnline, ramMaxTenants, diskMaxTenants,
    safeOnline, safeTenants, bottleneck,
    cpuUsedPct, ramUsedPct, diskUsedPct,
    neededNodes,
  };
}

function estimateSaasPriceFromQuota(q = {}, rates = null) {
  const r = rates || getSaasQuotaRates();
  const baseFee = Math.max(0, Number(r.baseFee ?? r.base_fee ?? 55000));
  const perRouter = Math.max(0, Number(r.perRouter ?? r.per_router ?? 20000));
  const perPppoe = Math.max(0, Number(r.perPppoe ?? r.per_pppoe ?? 100));
  const perVoucher = Math.max(0, Number(r.perVoucher ?? r.per_voucher ?? 2));
  const perOnline = Math.max(0, Number(r.perOnline ?? r.per_online ?? 100));

  const nRouter = Math.max(0, Number(q.max_routers || 0));
  const nPppoe = Math.max(0, Number(q.max_pppoe || 0));
  const nVoucher = Math.max(0, Number(q.max_vouchers || 0));
  const nOnline = Math.max(0, Number(q.max_online_users || 0));

  if (nRouter === 0 && nPppoe === 0 && nVoucher === 0 && nOnline === 0) {
    return {
      suggested: 2500000,
      yearly: 25000000,
      isUnlimited: true,
      breakdown: { baseFee, routerCost: 0, pppoeCost: 0, voucherCost: 0, onlineCost: 0 },
    };
  }
  const routerCost = nRouter * perRouter;
  const pppoeCost = nPppoe * perPppoe;
  const voucherCost = nVoucher * perVoucher;
  const onlineCost = nOnline * perOnline;
  const raw = baseFee + routerCost + pppoeCost + voucherCost + onlineCost;
  const suggested = Math.max(50000, Math.round(raw / 5000) * 5000);
  return {
    suggested,
    yearly: suggested * 10,
    isUnlimited: false,
    breakdown: { baseFee, routerCost, pppoeCost, voucherCost, onlineCost },
  };
}

async function saas_calculator(el) {
  return saas_manager(el, 'calculator');
}

async function saas_manager(el, forcedTab = null, keepSearchFocus = false) {
  if (forcedTab && SAAS_VALID_TABS.includes(forcedTab)) {
    _saasTab = forcedTab;
    saveActiveSaasTab(_saasTab);
  } else {
    _saasTab = loadSavedSaasTab();
  }
  const ctxSlug = state?.tenantInfo?.slug || 'default';
  const isLandlord = state?.tenantInfo?.is_landlord !== false;

  if (!isLandlord && ctxSlug !== 'default') {
    const subRes = await api('saas_subscription_status');
    const sub = subRes.data || {};
    _tenantSubCache = sub;
    const lim = sub.limits || {};
    const usg = sub.usage || {};
    const availPlans = sub.available_plans || [];
    const invoices = sub.invoices || [];
    const unpaid = sub.unpaid_invoices || [];
    const billingRules = sub.billing_rules || {};
    const payOpts = sub.payment_options || {};
    const canPg = Boolean(payOpts.pg_enabled && (payOpts.channels || []).length);
    const canManual = Boolean(payOpts.manual_transfer_enabled && (payOpts.banks || []).length);
    const defPayTab = canPg ? 'pg' : 'manual';
    const allowProrata = billingRules.allow_prorata_upgrade !== false;
    const allowDirectDown = billingRules.allow_direct_downgrade !== false;
    const fmtLim = (v) => Number(v || 0) === 0 ? 'Unlimited' : Number(v).toLocaleString('id-ID');
    const isYr = _tenantCycle === 'yearly';

    const invStatusPill = (i) => {
      if (i.status === 'paid') return '<span class="badge badge-success">✓ Lunas</span>';
      if (i.status === 'pending_verification') return '<span class="badge badge-gold">⏳ Menunggu Validasi Admin</span>';
      return '<span class="badge badge-danger">● Belum Dibayar</span>';
    };

    el.innerHTML = `
      <div style="max-width:1040px;margin:0 auto;display:flex;flex-direction:column;gap:14px;">
        ${sub.suspended ? `
          <div class="card" style="border-color:var(--rose);background:rgba(244,63,94,0.06);">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
              <div>
                <div style="font-weight:800;font-size:15px;color:var(--rose);">⛔ Workspace Ditangguhkan / Masa Aktif Berakhir</div>
                <div class="text-secondary" style="font-size:12.5px;margin-top:3px;">${esc(sub.suspend_reason || 'Segera selesaikan pembayaran paket di bawah via Payment Gateway (otomatis aktif) atau Transfer Manual untuk membuka akses kembali.')}</div>
              </div>
              ${unpaid[0] ? `<button type="button" class="btn btn-primary btn-sm" onclick="Views.openTenantPayModal(${unpaid[0].id}, '${defPayTab}')">💳 Bayar &amp; Aktifkan Sekarang</button>` : ''}
            </div>
          </div>
        ` : ''}

        <!-- KARTU STATUS LANGGANAN & KUOTA -->
        <div class="card">
          <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
            <div>
              <span class="badge ${sub.status === 'active' ? 'badge-success' : 'badge-info'}">💼 LANGGANAN SAAS (${esc((sub.status || 'trial').toUpperCase())})</span>
              <h2 style="margin:6px 0 4px;">${esc(sub.company_name || ctxSlug)} <span class="mono" style="font-size:14px;color:var(--accent);">(${esc(sub.slug)})</span></h2>
              <div class="text-secondary" style="font-size:13px;">
                Paket Aktif: <b>${esc(sub.plan_name || '-')}</b> • Masa Aktif s/d <b class="mono">${esc(sub.expires_at || '-')}</b> (${sub.days_left ?? 0} hari)
                ${Number(billingRules.grace_period_days || 0) > 0 ? `<span class="badge badge-muted" style="font-size:10px;margin-left:4px;">Toleransi ${billingRules.grace_period_days} Hari</span>` : ''}
              </div>
            </div>
            <a class="btn btn-ghost btn-sm" href="./?tenant=default">↩ Panel Owner SaaS</a>
          </div>
          <div class="grid-kpi" style="gap:12px;">
            ${[
              {
                lbl: 'ROUTER MIKROTIK',
                icon: '📡',
                used: Number(usg.routers || 0),
                max: Number(lim.max_routers || 0),
                fmtUsed: Number(usg.routers || 0).toLocaleString('id-ID'),
                maxLabel: fmtRouterSpec(lim.max_routers),
                color: 'var(--emerald)',
                sub: 'Router & Tunnel VPN/Public aktif',
              },
              {
                lbl: 'PPPOE / DHCP',
                icon: '🌐',
                used: Number(usg.pppoe || 0),
                max: Number(lim.max_pppoe || 0),
                fmtUsed: Number(usg.pppoe || 0).toLocaleString('id-ID'),
                maxLabel: fmtPppoeSpec(lim.max_pppoe),
                color: 'var(--accent)',
                sub: `Hotspot Member: ${usg.hotspot || 0}`,
              },
              {
                lbl: 'VOUCHER HOTSPOT',
                icon: '🎟',
                used: Number(usg.vouchers || 0),
                max: Number(lim.max_vouchers || 0),
                fmtUsed: Number(usg.vouchers || 0).toLocaleString('id-ID'),
                maxLabel: fmtVoucherSpec(lim.max_vouchers),
                color: '#8b5cf6',
                sub: 'Stok & voucher aktif beredar',
              },
              {
                lbl: 'USER ONLINE',
                icon: '⚡',
                used: Number(usg.online_users || 0),
                max: Number(lim.max_online_users || 0),
                fmtUsed: Number(usg.online_users || 0).toLocaleString('id-ID'),
                maxLabel: fmtOnlineSpec(lim.max_online_users),
                color: 'var(--gold)',
                sub: 'Sesi aktif bersamaan di EXRadius',
              },
            ].map(qm => {
              const pct = qm.max > 0 ? Math.min(100, Math.round((qm.used / qm.max) * 100)) : 12;
              const barTone = qm.max > 0 && pct >= 90 ? 'var(--rose)' : (qm.max > 0 && pct >= 70 ? 'var(--gold)' : qm.color);
              return `
              <div class="saas-kpi-card" style="--kpi-tone:${barTone};">
                <div class="saas-kpi-top">
                  <div class="text-muted" style="font-size:11px;font-weight:800;letter-spacing:0.03em;">${qm.lbl}</div>
                  <span class="saas-kpi-icon">${qm.icon}</span>
                </div>
                <div class="mono" style="font-size:20px;font-weight:800;margin-top:6px;color:${qm.color};">
                  ${qm.fmtUsed} <span style="font-size:12px;color:var(--text-muted);font-weight:600;">/ ${qm.maxLabel}</span>
                </div>
                <div class="saas-meter-track"><div class="saas-meter-fill" style="width:${pct}%;background:${barTone};"></div></div>
                <div class="text-muted" style="font-size:11px;margin-top:6px;">${qm.sub}${qm.max > 0 ? ` • <b>${pct}%</b>` : ''}</div>
              </div>`;
            }).join('')}
          </div>
          ${lim.has_custom_limits ? '<div style="margin-top:10px;font-size:11.5px;color:var(--accent);font-weight:700;">✦ Workspace ini menggunakan kuota khusus (Custom Override) yang disesuaikan untuk Anda.</div>' : ''}
        </div>

        <!-- TAGIHAN AKTIF / MENUNGGU PEMBAYARAN -->
        ${unpaid.length ? `
          <div class="card" style="border-color:rgba(79,70,229,0.4);background:rgba(79,70,229,0.03);">
            <div style="font-weight:800;font-size:14px;margin-bottom:10px;">🧾 Tagihan Pembayaran Paket Aktif</div>
            ${unpaid.map(i => `
              <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;padding:12px;border-radius:12px;background:var(--bg-card);border:1px solid var(--border);margin-bottom:8px;">
                <div>
                  <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    <span class="mono" style="font-weight:800;color:var(--accent);">${esc(i.invoice_no)}</span>
                    ${invStatusPill(i)}
                    <span class="badge badge-muted">${esc((i.change_type || 'renew').toUpperCase())}</span>
                  </div>
                  <div style="font-size:13px;font-weight:700;margin-top:4px;">${esc(i.plan_name || '-')} — <span class="mono" style="color:var(--emerald);">${fmtRp(i.amount)}</span></div>
                  <div class="text-muted" style="font-size:11.5px;">${esc(i.notes || '')}</div>
                  ${i.reject_reason ? `<div style="font-size:11.5px;color:var(--rose);margin-top:4px;">⚠ Konfirmasi ditolak: <b>${esc(i.reject_reason)}</b> — silakan perbarui konfirmasi atau bayar via Payment Gateway.</div>` : ''}
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                  ${i.status === 'unpaid' ? `
                    ${canPg ? `<button type="button" class="btn btn-primary btn-sm" onclick="Views.openTenantPayModal(${i.id}, 'pg')">💳 Bayar via Payment Gateway</button>` : ''}
                    ${canManual ? `<button type="button" class="btn btn-gold btn-sm" onclick="Views.openTenantPayModal(${i.id}, 'manual')">🏦 Transfer Manual</button>` : ''}
                  ` : `
                    ${canManual ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.openTenantPayModal(${i.id}, 'manual')">↻ Perbarui Konfirmasi</button>` : '<span class="text-muted" style="font-size:11.5px;">Menunggu Verifikasi</span>'}
                  `}
                </div>
              </div>
            `).join('')}
          </div>
        ` : ''}

        <!-- PILIH PAKET UPGRADE / DOWNGRADE -->
        <div class="card">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
            <div>
              <h3 style="margin:0 0 2px;font-size:15px;">🚀 Upgrade / Downgrade Paket Sewa</h3>
              <div class="text-muted" style="font-size:12px;">Semua paket mendapat <b>100% fitur lengkap yang sama</b> — pembeda hanya kapasitas <b>Router MikroTik</b>, <b>PPPoE/DHCP</b>, <b>Voucher</b> &amp; <b>User Online</b>.</div>
            </div>
            <div class="segmented-tabs">
              <button type="button" class="segmented-tab ${!isYr ? 'active' : ''}" onclick="Views.setTenantCycle('monthly')">Bulanan (30 Hr)</button>
              <button type="button" class="segmented-tab ${isYr ? 'active' : ''}" onclick="Views.setTenantCycle('yearly')">Tahunan (365 Hr • Hemat)</button>
            </div>
          </div>

          <div class="saas-tier-grid">
            ${availPlans.map(p => {
              const price = isYr ? Number(p.price_yearly || 0) : Number(p.price_monthly || 0);
              const isCur = Boolean(p.is_current);
              const rel = p.relation || 'upgrade';
              const isActivePaid = (sub.status === 'active' && Number(sub.days_left || 0) > 0);
              const tierStripe = {
                STARTER: 'linear-gradient(90deg, #0ea5e9, #38bdf8)',
                PRO: 'linear-gradient(90deg, #4f46e5, #06b6d4)',
                BUSINESS: 'linear-gradient(90deg, #10b981, #14b8a6)',
                SCALE: 'linear-gradient(90deg, #f59e0b, #f97316)',
                ISP_30: 'linear-gradient(90deg, #8b5cf6, #ec4899)',
                ENTERPRISE: 'linear-gradient(90deg, #f59e0b, #eab308)',
              }[String(p.code || '').toUpperCase()] || 'linear-gradient(90deg, #38bdf8, #6366f1)';
              return `
              <div class="saas-tier-card ${isCur ? 'featured' : ''}" style="--tier-stripe:${tierStripe};">
                <div>
                  <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;margin-bottom:8px;">
                    <span class="badge badge-muted mono" style="font-weight:800;">${esc(p.code)}</span>
                    ${isCur ? '<span class="badge badge-success">✓ PAKET AKTIF</span>' : (rel === 'upgrade' ? '<span class="badge badge-info">⬆ UPGRADE</span>' : '<span class="badge badge-gold">⬇ DOWNGRADE</span>')}
                  </div>
                  <div style="font-weight:800;font-size:17px;">${esc(p.name)}</div>
                  <div class="text-muted" style="font-size:11.5px;margin-bottom:12px;">${esc(p.tagline || '')}</div>
                  <div class="saas-tier-pricebox" style="margin-bottom:10px;">
                    <div class="mono" style="font-size:21px;font-weight:800;color:var(--accent);">${fmtRp(price)} <span class="text-muted" style="font-size:11.5px;font-weight:500;">/ ${isYr ? 'tahun' : 'bulan'}</span></div>
                  </div>
                  ${renderSaasMainQuotaChecklist(p)}
                  ${!p.can_fit ? `
                    <div style="padding:8px 10px;border-radius:8px;background:rgba(244,63,94,0.1);border:1px solid rgba(244,63,94,0.3);color:var(--rose);font-size:11px;">
                      ⚠ Pemakaian melebihi kuota: <b>${esc((p.blockers || []).join(', '))}</b>
                    </div>
                  ` : ''}
                </div>
                <div style="display:flex;flex-direction:column;gap:6px;">
                  ${!p.can_fit ? `
                    <button type="button" class="btn btn-ghost btn-sm" disabled>Tidak Memenuhi Kuota</button>
                  ` : (isCur ? `
                    <button type="button" class="btn btn-primary btn-sm" onclick="Views.requestTenantPlanSwitch(${p.id}, '${_tenantCycle}', 'full', false)">↻ Perpanjang Paket (+${isYr ? '365' : '30'} Hr)</button>
                  ` : (rel === 'upgrade' ? `
                    <button type="button" class="btn btn-primary btn-sm" onclick="Views.requestTenantPlanSwitch(${p.id}, '${_tenantCycle}', 'full', false)">⬆ Upgrade &amp; Tambah ${isYr ? '365' : '30'} Hr</button>
                    ${(isActivePaid && !isYr && allowProrata) ? `<button type="button" class="btn btn-emerald btn-sm" onclick="Views.requestTenantPlanSwitch(${p.id}, 'monthly', 'prorata', false)">⚡ Upgrade Sisa Hari (Pro-Rata ~${fmtRp(p.prorata_estimate)})</button>` : ''}
                  ` : `
                    ${(isActivePaid && allowDirectDown) ? `<button type="button" class="btn btn-gold btn-sm" onclick="Views.requestTenantPlanSwitch(${p.id}, '${_tenantCycle}', 'full', true)">⬇ Terapkan Downgrade Langsung</button>` : ''}
                    <button type="button" class="btn btn-ghost btn-sm" onclick="Views.requestTenantPlanSwitch(${p.id}, '${_tenantCycle}', 'full', false)">⬇ Downgrade &amp; Bayar ${isYr ? '365' : '30'} Hr</button>
                  `))}
                </div>
              </div>
              `;
            }).join('')}
          </div>
        </div>

        <!-- RIWAYAT TAGIHAN TENANT -->
        <div class="card">
          <div style="font-weight:800;font-size:14px;margin-bottom:10px;">📜 Riwayat Tagihan &amp; Aktivasi Sewa</div>
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>NO. INVOICE</th><th>PAKET &amp; AKSI</th><th>NOMINAL</th><th>METODE</th><th>STATUS</th><th class="text-right">AKSI</th></tr></thead>
              <tbody>
                ${invoices.length ? invoices.map(i => `
                  <tr>
                    <td class="mono" style="font-weight:700;color:var(--accent);">${esc(i.invoice_no)}</td>
                    <td><b>${esc(i.plan_name || '-')}</b><div class="text-muted" style="font-size:11px;">${esc(i.notes || i.period)}</div></td>
                    <td class="mono" style="font-weight:800;">${fmtRp(i.amount)}</td>
                    <td class="text-muted" style="font-size:11.5px;">${esc(i.payment_method || i.pg_channel || i.payment_mode || '-')}</td>
                    <td>${invStatusPill(i)}</td>
                    <td class="text-right">
                      ${i.status === 'unpaid' ? `
                        <button type="button" class="btn btn-primary btn-sm" onclick="Views.openTenantPayModal(${i.id}, '${defPayTab}')">Bayar</button>
                      ` : (i.status === 'pending_verification' ? `<span class="text-muted" style="font-size:11px;">Sedang Diverifikasi</span>` : `<span class="text-muted mono" style="font-size:11px;">${esc((i.paid_at || '').slice(0, 10))}</span>`)}
                    </td>
                  </tr>
                `).join('') : '<tr><td colspan="6" class="text-center text-muted" style="padding:20px;">Belum ada tagihan sewa. Anda sedang dalam periode Trial atau aktif tanpa tagihan tertunggak.</td></tr>'}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    `;
    return;
  }

  const res = await api('saas_overview');
  _saasCache = res.data || { stats: {}, tenants: [], plans: [], invoices: [], context: {} };
  const st = _saasCache.stats || {};
  const tenants = _saasCache.tenants || [];
  const plans = _saasCache.plans || [];
  const invoices = _saasCache.invoices || [];
  const registrations = _saasCache.registrations || [];
  const calcCfg = _saasCache.calc_config || {};
  const domCfg = _saasCache.domain_config || {};
  const bcCfg = _saasCache.billing_cycle_config || {};
  const pgCfg = _saasCache.payment_gateway_config || {};
  const rootDom = domCfg.root_domain || '';
  const domProto = domCfg.protocol === 'http' ? 'http' : 'https';

  const q = _saasSearch.trim().toLowerCase();
  const filteredTenants = tenants.filter(t => {
    if (_saasStatusFilter !== 'all') {
      const es = t.effective_status || t.status;
      if (_saasStatusFilter === 'suspended' && !['suspended', 'expired'].includes(es)) return false;
      if (_saasStatusFilter !== 'suspended' && es !== _saasStatusFilter) return false;
    }
    if (!q) return true;
    return `${t.slug || ''} ${t.company_name || ''} ${t.owner_name || ''} ${t.phone || ''} ${t.plan_name || ''}`.toLowerCase().includes(q);
  });

  const tabBtn = (id, label) =>
    `<button type="button" class="saas-tab-btn ${_saasTab === id ? 'active' : ''}" onclick="Views.switchSaasTab('${id}')">${label}</button>`;

  const fmtLim = (v) => Number(v || 0) === 0 ? '∞' : v;
  let tabBody = '';

  if (_saasTab === 'tenants') {
    tabBody = `
      <div class="toolbar" style="margin-bottom:12px;gap:10px;flex-wrap:wrap;">
        <div style="display:flex;gap:8px;flex:1;min-width:250px;flex-wrap:wrap;">
          <input id="saasSearchInp" class="input" style="max-width:260px;" value="${esc(_saasSearch)}" placeholder="🔍 Cari ISP, subdomain, owner...">
          <select id="saasStatusSel" class="input" style="max-width:190px;">
            <option value="all" ${_saasStatusFilter === 'all' ? 'selected' : ''}>Semua Status</option>
            <option value="active" ${_saasStatusFilter === 'active' ? 'selected' : ''}>Aktif Berbayar</option>
            <option value="trial" ${_saasStatusFilter === 'trial' ? 'selected' : ''}>Masa Trial</option>
            <option value="suspended" ${_saasStatusFilter === 'suspended' ? 'selected' : ''}>Suspended / Expired</option>
          </select>
        </div>
        <button type="button" class="btn btn-primary btn-sm" onclick="Views.openSaasTenantModal()">+ Tambah Penyewa ISP</button>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>ISP PENYEWA &amp; SUBDOMAIN</th>
              <th>PAKET &amp; KUOTA TERPAKAI</th>
              <th>MASA AKTIF</th>
              <th>DATABASE &amp; RADIUS</th>
              <th>STATUS</th>
              <th class="text-right">AKSI</th>
            </tr>
          </thead>
          <tbody>
            ${filteredTenants.length ? filteredTenants.map(t => {
              const u = t.usage || {};
              const es = t.effective_status || t.status;
              const badgeHtml = es === 'active'
                ? '<span class="badge badge-success">● Aktif</span>'
                : (es === 'trial'
                  ? '<span class="badge badge-info">✦ Trial</span>'
                  : (es === 'suspended'
                    ? '<span class="badge badge-danger">⏸ Suspended</span>'
                    : '<span class="badge badge-warning">⌛ Expired</span>'));
              const daysTxt = t.days_left >= 0 ? `${t.days_left} hari lagi` : `Lewat ${Math.abs(t.days_left)} hari`;
              const subDisp = rootDom ? `${t.slug}.${rootDom}` : `${t.slug}.domainanda.com`;
              const dnsStat = t.dns_status || 'local_preview';
              const dnsBadge = dnsStat === 'provisioned'
                ? '<span class="badge badge-success" style="font-size:10px;padding:1px 6px;">DNS API Aktif</span>'
                : (dnsStat === 'wildcard_ready'
                  ? '<span class="badge badge-info" style="font-size:10px;padding:1px 6px;">Wildcard *.dom</span>'
                  : (dnsStat === 'failed'
                    ? `<span class="badge badge-danger" style="font-size:10px;padding:1px 6px;" title="${esc(t.dns_error || '')}">DNS Gagal</span>`
                    : ''));
              return `
              <tr>
                <td>
                  <div style="font-weight:800;font-size:13px;">${esc(t.company_name)}</div>
                  <div class="mono" style="font-size:11.5px;color:var(--accent);">${esc(subDisp)} ${dnsBadge}</div>
                  <div class="text-muted" style="font-size:11px;">👤 ${esc(t.owner_name)} ${t.phone ? '• ' + esc(t.phone) : ''}</div>
                </td>
                <td>
                  <div style="font-weight:700;font-size:12.5px;">${esc(t.plan_name || '-')} <span class="text-muted" style="font-weight:500;">(${t.billing_cycle === 'yearly' ? 'Tahunan' : 'Bulanan'})</span> ${t.has_custom_limits ? '<span class="badge badge-info" style="font-size:9.5px;padding:1px 6px;">Custom Kuota</span>' : ''}</div>
                  <div class="mono text-muted" style="font-size:11px;margin-top:3px;">
                    Router: <b>${u.routers || 0}/${fmtLim(t.max_routers)}</b> •
                    PPPoE/DHCP: <b>${fmtNumId(u.pppoe || 0)}/${fmtLim(t.max_pppoe)}</b>
                  </div>
                  <div class="mono text-muted" style="font-size:10.5px;margin-top:2px;">
                    Voucher: <b>${fmtNumId(u.vouchers || 0)}/${fmtLim(t.max_vouchers)}</b> •
                    Online: <b>${u.online_users || 0}/${fmtLim(t.max_online_users)}</b>
                  </div>
                </td>
                <td>
                  <div class="mono" style="font-weight:700;font-size:12px;">s/d ${esc(t.expires_at || '-')}</div>
                  <div class="text-muted" style="font-size:11px;">${daysTxt}${t.unpaid_invoices > 0 ? ` • <span style="color:var(--rose);font-weight:700;">${t.unpaid_invoices} Unpaid</span>` : ''}</div>
                </td>
                <td class="mono" style="font-size:11px;">
                  <div>DB: <b>${esc(t.db_name || '-')}</b></div>
                  <div class="text-muted">Auth :${t.radius_auth_port || 1812} • VPN ${esc(t.vpn_subnet || '-')}</div>
                </td>
                <td>${badgeHtml}</td>
                <td class="text-right" style="white-space:nowrap;">
                  <div style="display:inline-flex;gap:4px;flex-wrap:wrap;justify-content:flex-end;">
                    <a class="btn btn-primary btn-sm" href="./?tenant=${encodeURIComponent(t.slug)}" title="Masuk ke workspace penyewa ini">👁 Buka</a>
                    <button type="button" class="btn btn-emerald btn-sm" onclick="Views.setSaasTenantStatus(${t.id}, 'extend', 30)" title="Perpanjang 30 Hari">+30 Hr</button>
                    <button type="button" class="btn btn-gold btn-sm" onclick="Views.openSaasInvoiceModal(${t.id})" title="Buat Tagihan Sewa">🧾 Tagih</button>
                    ${es === 'suspended' || es === 'expired'
                      ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.setSaasTenantStatus(${t.id}, 'activate')">▶ Aktifkan</button>`
                      : `<button type="button" class="btn btn-ghost btn-sm" style="color:var(--rose);" onclick="Views.setSaasTenantStatus(${t.id}, 'suspend')">⏸ Suspend</button>`}
                    <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openSaasInfraModal(${t.id})" title="Panduan Nginx & EXRadius Tenant">⚙ VPS</button>
                    ${rootDom ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.syncSaasTenantDns(${t.id})" title="Buat / Sinkronkan Record DNS Subdomain">🌐 DNS</button>` : ''}
                    <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openSaasTenantModalById(${t.id})">Edit</button>
                    <button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteSaasTenant(${t.id}, '${escJs(t.company_name)}')">✕</button>
                  </div>
                </td>
              </tr>
              `;
            }).join('') : `<tr><td colspan="6" class="text-center text-muted" style="padding:34px;">Belum ada penyewa ISP terdaftar. Klik <b>+ Tambah Penyewa ISP</b> atau bagikan portal pendaftaran mandiri <a href="saas.php" target="_blank"><b>saas.php</b></a>.</td></tr>`}
          </tbody>
        </table>
      </div>
    `;
  } else if (_saasTab === 'registrations') {
    const filteredRegs = registrations.filter(r => _saasRegFilter === 'all' || String(r.status || '') === _saasRegFilter);
    const regBadge = (r) => {
      const s = String(r.status || 'pending');
      if (s === 'pending') return '<span class="badge badge-warning">⏳ Menunggu Approval</span>';
      if (s === 'approved' || s === 'completing') return '<span class="badge badge-info">✅ Disetujui • Siap Aktivasi</span>';
      if (s === 'completed') return '<span class="badge badge-success">🚀 Selesai Aktif</span>';
      return '<span class="badge badge-danger">✕ Ditolak</span>';
    };
    tabBody = `
      <div class="toolbar" style="margin-bottom:12px;gap:10px;flex-wrap:wrap;">
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
          <select id="saasRegFilterSel" class="input" style="max-width:240px;">
            <option value="all" ${_saasRegFilter === 'all' ? 'selected' : ''}>Semua Status (${registrations.length})</option>
            <option value="pending" ${_saasRegFilter === 'pending' ? 'selected' : ''}>Menunggu Approval (${registrations.filter(r => r.status === 'pending').length})</option>
            <option value="approved" ${_saasRegFilter === 'approved' ? 'selected' : ''}>Disetujui - Belum Aktivasi (${registrations.filter(r => r.status === 'approved').length})</option>
            <option value="completed" ${_saasRegFilter === 'completed' ? 'selected' : ''}>Selesai Aktif (${registrations.filter(r => r.status === 'completed').length})</option>
            <option value="rejected" ${_saasRegFilter === 'rejected' ? 'selected' : ''}>Ditolak (${registrations.filter(r => r.status === 'rejected').length})</option>
          </select>
          <span class="text-muted" style="font-size:12px;">Klik <b>Setujui &amp; Aktifkan</b> pada pendaftar baru: seluruh data formulir akan terisi otomatis di modal panel ini untuk membuat database &amp; akun login.</span>
        </div>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>KODE &amp; WAKTU</th>
              <th>CALON PENYEWA &amp; SUBDOMAIN</th>
              <th>OWNER / KONTAK</th>
              <th>PAKET DIMINTA</th>
              <th>STATUS</th>
              <th class="text-right">AKSI</th>
            </tr>
          </thead>
          <tbody>
            ${filteredRegs.length ? filteredRegs.map(r => {
              const s = String(r.status || 'pending');
              const slugShow = r.tenant_slug || r.desired_slug || '-';
              return `
              <tr>
                <td>
                  <div class="mono" style="font-weight:800;font-size:12px;color:var(--accent);">${esc(r.reg_code)}</div>
                  <div class="mono text-muted" style="font-size:10.5px;">${esc((r.created_at || '').slice(0, 16))}</div>
                </td>
                <td>
                  <div style="font-weight:800;font-size:13px;">${esc(r.company_name)}</div>
                  <div class="mono" style="font-size:11.5px;color:var(--accent);">${esc(slugShow)}${rootDom ? '.' + esc(rootDom) : ''}</div>
                  ${r.city ? `<div class="text-muted" style="font-size:11px;">📍 ${esc(r.city)}</div>` : ''}
                  ${r.notes ? `<div class="text-muted" style="font-size:10.5px;max-width:260px;">"${esc(r.notes)}"</div>` : ''}
                </td>
                <td>
                  <div style="font-weight:700;font-size:12.5px;">👤 ${esc(r.owner_name)}</div>
                  <div class="mono text-muted" style="font-size:11px;">📱 ${esc(r.phone || '-')}</div>
                  ${r.email ? `<div class="text-muted" style="font-size:11px;">✉ ${esc(r.email)}</div>` : ''}
                </td>
                <td>
                  <div style="font-weight:700;font-size:12.5px;">${esc(r.plan_name || '-')}</div>
                  <div class="text-muted" style="font-size:11px;">${r.billing_cycle === 'yearly' ? 'Tahunan' : 'Bulanan'}</div>
                </td>
                <td>
                  ${regBadge(r)}
                  ${s === 'rejected' && r.reject_reason ? `<div class="text-muted" style="font-size:10.5px;margin-top:3px;max-width:190px;">${esc(r.reject_reason)}</div>` : ''}
                  ${s !== 'pending' && r.reviewed_by ? `<div class="text-muted" style="font-size:10px;margin-top:2px;">Oleh ${esc(r.reviewed_by)}</div>` : ''}
                </td>
                <td class="text-right" style="white-space:nowrap;">
                  <div style="display:inline-flex;gap:4px;flex-wrap:wrap;justify-content:flex-end;">
                    ${s === 'pending' ? `
                      <button type="button" class="btn btn-emerald btn-sm" onclick="Views.openApproveRegistrationModal(${r.id})">✓ Setujui &amp; Aktifkan</button>
                      <button type="button" class="btn btn-danger btn-sm" onclick="Views.rejectSaasRegistrationPrompt(${r.id})">✕ Tolak</button>
                    ` : (s === 'approved' ? `
                      <button type="button" class="btn btn-primary btn-sm" onclick="Views.openApproveRegistrationModal(${r.id})">⚡ Lanjutkan Aktivasi</button>
                      <button type="button" class="btn btn-danger btn-sm" onclick="Views.rejectSaasRegistrationPrompt(${r.id})">Tolak</button>
                    ` : (s === 'completed' ? `
                      <a class="btn btn-primary btn-sm" href="./?tenant=${encodeURIComponent(slugShow)}">👁 Buka</a>
                      <button type="button" class="btn btn-ghost btn-sm" onclick="Views.deleteSaasRegistration(${r.id}, '${escJs(r.reg_code)}')">🗑</button>
                    ` : `
                      <button type="button" class="btn btn-emerald btn-sm" onclick="Views.openApproveRegistrationModal(${r.id})">↺ Setujui &amp; Aktifkan</button>
                      <button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteSaasRegistration(${r.id}, '${escJs(r.reg_code)}')">✕</button>
                    `))}
                  </div>
                </td>
              </tr>`;
            }).join('') : `<tr><td colspan="6" class="text-center text-muted" style="padding:32px;">Belum ada pengajuan pendaftaran calon penyewa pada filter ini.</td></tr>`}
          </tbody>
        </table>
      </div>
    `;
  } else if (_saasTab === 'plans') {
    const sharedFeats = (plans[0]?.features && plans[0].features.length)
      ? plans[0].features
      : ['Full Billing ISP & FTTH', 'EXRadius VPN & Failover', 'Hotspot & POS Kasbon', 'QRIS/VA & WA Reminder', 'Payroll & AI Insights'];
    const tierAccentMap = {
      STARTER: { stripe: 'linear-gradient(90deg, #0ea5e9, #38bdf8)', icon: '🌱' },
      PRO: { stripe: 'linear-gradient(90deg, #4f46e5, #06b6d4)', icon: '🚀' },
      BUSINESS: { stripe: 'linear-gradient(90deg, #10b981, #14b8a6)', icon: '🏢' },
      SCALE: { stripe: 'linear-gradient(90deg, #f59e0b, #f97316)', icon: '⚡' },
      ISP_30: { stripe: 'linear-gradient(90deg, #8b5cf6, #ec4899)', icon: '🛰️' },
      ENTERPRISE: { stripe: 'linear-gradient(90deg, #f59e0b, #eab308)', icon: '👑' },
    };
    tabBody = `
      <div class="saas-unified-bar">
        <div style="flex:1;min-width:260px;">
          <div style="font-size:13px;font-weight:800;margin-bottom:6px;">✦ Semua Paket Mendapatkan 100% Fitur Lengkap Sama — Pembeda Hanya Kapasitas Skala Jaringan</div>
          <div class="saas-feat-chips">
            ${sharedFeats.map(f => `<span class="saas-feat-chip"><span style="color:var(--emerald);font-weight:900;">✓</span> ${esc(f)}</span>`).join('')}
          </div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.switchSaasTab('calculator')">🧮 Hitung Margin di Kalkulator</button>
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.openSaasPlanModal()">+ Tambah Paket Sewa</button>
        </div>
      </div>
      <div class="saas-tier-grid">
        ${plans.map(p => {
          const codeKey = String(p.code || '').toUpperCase();
          const meta = tierAccentMap[codeKey] || { stripe: 'linear-gradient(90deg, #38bdf8, #6366f1)', icon: '📦' };
          const isFeatured = codeKey === 'PRO' || String(p.badge_label || '').toLowerCase().includes('terlaris');
          return `
          <div class="saas-tier-card ${isFeatured ? 'featured' : ''}" style="--tier-stripe:${meta.stripe};${Number(p.is_active ?? 1) === 0 ? 'opacity:0.6;' : ''}">
            <div>
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;gap:6px;">
                <span class="badge badge-muted mono" style="font-weight:800;letter-spacing:0.04em;">${meta.icon} ${esc(p.code)}</span>
                <div style="display:flex;gap:4px;align-items:center;">
                  ${Number(p.is_active ?? 1) === 0 ? '<span class="badge badge-danger">Nonaktif</span>' : ''}
                  ${p.badge_label ? `<span class="badge ${isFeatured ? 'badge-primary' : 'badge-info'}" style="font-weight:700;">${esc(p.badge_label)}</span>` : ''}
                </div>
              </div>
              <h3 style="margin:0 0 4px;font-size:17.5px;font-weight:800;">${esc(p.name)}</h3>
              <div class="text-muted" style="font-size:11.5px;margin-bottom:12px;min-height:32px;">${esc(p.tagline || '')}</div>

              <div class="saas-tier-pricebox" style="margin-bottom:12px;">
                <div style="display:flex;align-items:baseline;justify-content:space-between;gap:8px;flex-wrap:wrap;">
                  <div class="mono" style="font-size:21px;font-weight:800;color:var(--accent);">${fmtRp(p.price_monthly)} <span class="text-muted" style="font-size:11.5px;font-weight:500;">/ bln</span></div>
                  <span class="badge badge-success" style="font-size:10px;">Trial ${p.trial_days} Hr</span>
                </div>
                <div class="mono text-muted" style="font-size:11px;margin-top:4px;">Tahunan: <b>${fmtRp(p.price_yearly)}</b></div>
              </div>

              ${renderSaasMainQuotaChecklist(p)}

              ${Number(p.max_users || 0) > 0 ? `
                <div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:8px;">
                  <span class="badge badge-muted mono">Staff Max: ${fmtLim(p.max_users)}</span>
                </div>
              ` : ''}
            </div>
            <div style="display:flex;gap:8px;padding-top:4px;">
              <button type="button" class="btn ${isFeatured ? 'btn-primary' : 'btn-ghost'} btn-sm" style="flex:1;font-weight:700;" onclick="Views.openSaasPlanModalById(${p.id})">✎ Edit Paket &amp; Kuota</button>
              <button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteSaasPlan(${p.id}, '${escJs(p.name)}')" title="Hapus Paket">✕</button>
            </div>
          </div>
          `;
        }).join('')}
      </div>
    `;
  } else if (_saasTab === 'calculator') {
    const countsByCode = calcCfg.counts_by_code || {};
    tabBody = `
      <div class="toolbar" style="margin-bottom:14px;gap:10px;flex-wrap:wrap;">
        <div>
          <div style="font-weight:800;font-size:15.5px;">🧮 Kalkulator Modal, Kapasitas VPS &amp; Untung</div>
          <div class="text-muted" style="font-size:12px;">Masukkan biaya server di kiri &amp; jumlah penyewa di kanan — kapasitas VPS, HPP per paket, BEP &amp; untung bersih otomatis tersinkron.</div>
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          <button type="button" class="btn btn-ghost btn-sm" id="btnCalcPresetHemat">💡 Hemat (1 VPS)</button>
          <button type="button" class="btn btn-ghost btn-sm" id="btnCalcPresetStd">🛡 Standar (2 VPS)</button>
          <button type="button" class="btn btn-ghost btn-sm" id="btnCalcPresetScale">🚀 Skala Besar</button>
          <button type="button" class="btn btn-emerald btn-sm" id="btnCalcLoadActual">⟳ Pakai Penyewa Asli</button>
          <button type="button" class="btn btn-primary btn-sm" id="btnCalcSave">💾 Simpan</button>
        </div>
      </div>

      <!-- 4 KARTU HASIL UTAMA (BAHASA SEDERHANA) -->
      <div class="grid-kpi" style="margin-bottom:12px;">
        <div class="kpi-card" style="border-color:rgba(79,70,229,0.28);">
          <div class="kpi-label">1. Uang Masuk Kotor / Bln</div>
          <div class="kpi-value mono" id="calcOutMrr" style="margin-top:6px;color:var(--accent);">Rp 0</div>
          <div class="kpi-meta" id="calcOutArrMeta">Total dari 0 penyewa • Setahun: Rp 0</div>
        </div>
        <div class="kpi-card" style="border-color:rgba(245,158,11,0.3);">
          <div class="kpi-label">2. Total Pengeluaran Modal / Bln</div>
          <div class="kpi-value mono" id="calcOutOpex" style="margin-top:6px;color:var(--gold);">Rp 0</div>
          <div class="kpi-meta" id="calcOutCostMeta">Modal rata-rata Rp 0 / penyewa</div>
        </div>
        <div class="kpi-card" style="border-color:rgba(16,185,129,0.35);">
          <div class="kpi-label">3. Sisa Untung Bersih / Bln</div>
          <div class="kpi-value mono" id="calcOutProfit" style="margin-top:6px;color:var(--emerald);">Rp 0</div>
          <div class="kpi-meta" id="calcOutMarginMeta">Untung: 0% dari uang masuk</div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">4. Minimal Penyewa Balik Modal</div>
          <div class="kpi-value mono" id="calcOutBep" style="margin-top:6px;">0 Penyewa</div>
          <div class="kpi-meta" id="calcOutRoiMeta">Agar biaya server tertutup</div>
        </div>
      </div>

      <!-- BAR VISUAL PEMBAGIAN OMZET & KESIMPULAN MUDAH -->
      <div class="card" style="padding:12px 15px;margin-bottom:14px;background:var(--bg-elevated);">
        <div style="display:flex;justify-content:space-between;align-items:center;font-size:12px;margin-bottom:6px;flex-wrap:wrap;gap:6px;">
          <span><b>Perbandingan Uang Masuk vs Modal:</b></span>
          <span class="mono" id="calcSplitLabel" style="font-size:11.5px;">Modal 0% • Untung Bersih 0%</span>
        </div>
        <div style="height:12px;border-radius:99px;background:var(--border);overflow:hidden;display:flex;margin-bottom:10px;">
          <div id="calcBarCost" style="width:0%;background:#f59e0b;transition:width .25s;"></div>
          <div id="calcBarProfit" style="width:0%;background:#10b981;transition:width .25s;"></div>
        </div>
        <div id="calcAdvisorBox" style="font-size:12.5px;line-height:1.55;"></div>
      </div>

      <!-- TABEL RINGKASAN ALA EXCEL: MODAL, SEWA, MARGIN & KAPASITAS VPS -->
      <div class="card" style="padding:14px 16px;margin-bottom:14px;">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap;margin-bottom:10px;">
          <div>
            <b style="font-size:14.5px;">📊 Tabel Ringkasan Bisnis per Paket (Modal, Harga Sewa, Margin &amp; Kapasitas VPS)</b>
            <div class="text-muted mono" id="calcExcelSpecStrip" style="font-size:11.5px;margin-top:2px;">Memuat spesifikasi VPS...</div>
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <button type="button" class="btn btn-ghost btn-sm" id="btnCalcCopyTsv" title="Salin tabel agar bisa langsung Ctrl+V ke Microsoft Excel / Google Sheets">📋 Salin ke Excel</button>
            <button type="button" class="btn btn-emerald btn-sm" id="btnCalcExportCsv" title="Unduh tabel dalam format file Excel (.csv)">📥 Download Excel (.csv)</button>
          </div>
        </div>
        <div id="calcVpsOverCapBanner" style="display:none;align-items:flex-start;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:10px;padding:10px 12px;border-radius:10px;background:rgba(225,29,72,0.08);border:1.5px solid rgba(225,29,72,0.45);font-size:12px;line-height:1.5;"></div>
        <div class="table-wrap">
          <table class="saas-excel-tbl" id="calcExcelTable">
            <thead>
              <tr>
                <th>NO</th>
                <th>PAKET SEWA</th>
                <th class="text-center">KAPASITAS 1× VPS</th>
                <th class="text-right" title="Porsi biaya server VPS, RADIUS, Domain & Upgrade node per penyewa">MODAL SERVER</th>
                <th class="text-right" title="Biaya WA, Payment Gateway, Support & Addon per penyewa">OPS / WA / SUP</th>
                <th class="text-right" title="Komisi sales + cadangan pajak (% x Harga Sewa)">KOMISI &amp; PAJAK</th>
                <th class="text-right" title="Modal Server + Ops + Komisi & Pajak">TOTAL MODAL / UNIT</th>
                <th class="text-right">HARGA SEWA / BLN</th>
                <th class="text-right">MARGIN / UNIT</th>
                <th class="text-center">QTY</th>
                <th class="text-right">TOTAL MODAL / BLN</th>
                <th class="text-right">TOTAL SEWA / BLN</th>
                <th class="text-right">UNTUNG BERSIH / BLN</th>
              </tr>
            </thead>
            <tbody id="calcExcelTbody"></tbody>
            <tfoot id="calcExcelTfoot"></tfoot>
          </table>
        </div>
        <div id="calcExcelModalBreakdown" style="display:flex;flex-wrap:wrap;gap:8px 14px;align-items:center;margin-top:10px;padding:9px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);font-size:11.5px;"></div>
      </div>

      <div class="saas-calc-grid">
        <!-- KIRI: LANGKAH 1 — MODAL / PENGELUARAN -->
        <div class="card" style="background:var(--bg-elevated);padding:16px;min-width:0;">
          <div style="font-weight:800;font-size:14px;margin-bottom:4px;display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
            <span>🖥 1. Biaya Modal &amp; Spec VPS</span>
            <span class="badge badge-warning mono" id="calcSubInfraBadge">Server: Rp 0/bln</span>
          </div>
          <div class="text-muted" style="font-size:11.5px;margin-bottom:12px;">Atur spek server yang disewa dari provider beserta biaya per penyewa.</div>

          <div style="font-size:11px;font-weight:800;color:var(--accent);text-transform:uppercase;letter-spacing:0.04em;margin-bottom:8px;">A. Spesifikasi VPS Sewa &amp; Biaya Server Rutin</div>
          <div style="padding:10px 12px;border-radius:10px;background:var(--bg-card);border:1px solid var(--border);margin-bottom:10px;">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:8px;">
              <span style="font-size:11px;font-weight:800;color:var(--text-secondary);">💻 Spec VPS dari Provider</span>
              <div style="display:flex;gap:4px;flex-wrap:wrap;">
                <button type="button" class="btn btn-ghost btn-sm vps-spec-preset" data-preset="2c_4g" data-cpu="2" data-ram="4" data-disk="60" data-bw="2" data-cost="150000" style="padding:2px 7px;font-size:10.5px;">2C / 4GB (150rb)</button>
                <button type="button" class="btn btn-ghost btn-sm vps-spec-preset" data-preset="4c_8g" data-cpu="4" data-ram="8" data-disk="120" data-bw="4" data-cost="250000" style="padding:2px 7px;font-size:10.5px;">4C / 8GB (250rb)</button>
                <button type="button" class="btn btn-ghost btn-sm vps-spec-preset" data-preset="8c_16g" data-cpu="8" data-ram="16" data-disk="240" data-bw="6" data-cost="550000" style="padding:2px 7px;font-size:10.5px;">8C / 16GB (550rb)</button>
                <button type="button" class="btn btn-ghost btn-sm vps-spec-preset" data-preset="16c_32g" data-cpu="16" data-ram="32" data-disk="480" data-bw="10" data-cost="1150000" style="padding:2px 7px;font-size:10.5px;">16C / 32GB (1.15jt)</button>
              </div>
            </div>
            <div style="display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:6px;margin-bottom:8px;">
              <div>
                <label class="form-label" style="font-size:10px;margin-bottom:2px;">vCPU Core</label>
                <input class="input mono calc-inp" type="number" min="1" max="256" step="1" id="ciVpsCpu" value="${Math.round(Number(calcCfg.vps_spec?.cpu_cores ?? 4))}" style="padding:5px 6px;font-size:12px;">
              </div>
              <div>
                <label class="form-label" style="font-size:10px;margin-bottom:2px;">RAM (GB)</label>
                <input class="input mono calc-inp" type="number" min="1" max="1024" step="1" id="ciVpsRam" value="${Math.round(Number(calcCfg.vps_spec?.ram_gb ?? 8))}" style="padding:5px 6px;font-size:12px;">
              </div>
              <div>
                <label class="form-label" style="font-size:10px;margin-bottom:2px;">NVMe (GB)</label>
                <input class="input mono calc-inp" type="number" min="20" max="20000" step="20" id="ciVpsDisk" value="${Math.round(Number(calcCfg.vps_spec?.disk_gb ?? 120))}" style="padding:5px 6px;font-size:12px;">
              </div>
              <div>
                <label class="form-label" style="font-size:10px;margin-bottom:2px;">BW (TB, 0=∞)</label>
                <input class="input mono calc-inp" type="number" min="0" max="1000" step="1" id="ciVpsBw" value="${Math.round(Number(calcCfg.vps_spec?.bandwidth_tb ?? 4))}" style="padding:5px 6px;font-size:12px;">
              </div>
            </div>
            <div id="calcVpsCapBox" style="padding:8px 10px;border-radius:8px;background:var(--bg-elevated);border:1px dashed var(--border-strong);font-size:11px;line-height:1.5;">
              <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:4px;">
                <span id="calcVpsVerdict">Menghitung kapasitas VPS...</span>
                <button type="button" class="btn btn-ghost btn-sm" id="btnApplyVpsCapScale" style="padding:2px 8px;font-size:10.5px;" title="Salin angka kapasitas VPS ini ke mode manual">⚡ Salin Angka</button>
              </div>
              <div id="calcVpsMeters" class="mono text-muted" style="font-size:10.5px;margin-bottom:5px;">-</div>
              <label style="display:flex;align-items:center;gap:6px;font-size:11px;font-weight:600;color:var(--text-secondary);cursor:pointer;">
                <input type="checkbox" class="calc-inp" id="ciAutoScaleFromVps" ${calcCfg.auto_scale_from_vps !== false ? 'checked' : ''} style="accent-color:var(--accent);">
                <span>🔗 Otomatis hitung tambah node VPS sesuai kapasitas spek di atas</span>
              </label>
            </div>
          </div>

          <div class="form-grid" style="gap:10px;margin-bottom:14px;">
            <div class="form-group full">
              <div style="display:flex;justify-content:space-between;align-items:center;">
                <label class="form-label" style="margin:0;">1. Sewa VPS Utama dari Provider / Bln</label>
                <span class="mono text-muted" style="font-size:11px;" data-rp-for="ciVpsApp"></span>
              </div>
              <input class="input mono calc-inp" type="number" min="0" step="10000" id="ciVpsApp" value="${Math.round(Number(calcCfg.vps_app_cost ?? 250000))}">
              <div class="text-muted" style="font-size:10.5px;margin-top:2px;">Biaya sewa VPS bulanan sesuai spesifikasi di atas.</div>
            </div>
            <div class="form-group">
              <div style="display:flex;justify-content:space-between;align-items:center;">
                <label class="form-label" style="margin:0;">2. VPS RADIUS / VPN Terpisah</label>
                <span class="mono text-muted" style="font-size:11px;" data-rp-for="ciVpsRad"></span>
              </div>
              <input class="input mono calc-inp" type="number" min="0" step="10000" id="ciVpsRad" value="${Math.round(Number(calcCfg.vps_radius_cost ?? 150000))}">
              <div class="text-muted" style="font-size:10.5px;margin-top:2px;">Isi <b>0</b> jika RADIUS digabung di 1 VPS.</div>
            </div>
            <div class="form-group">
              <div style="display:flex;justify-content:space-between;align-items:center;">
                <label class="form-label" style="margin:0;">3. Domain, SSL &amp; Backup</label>
                <span class="mono text-muted" style="font-size:11px;" data-rp-for="ciDomainBackup"></span>
              </div>
              <input class="input mono calc-inp" type="number" min="0" step="5000" id="ciDomainBackup" value="${Math.round(Number(calcCfg.domain_ssl_backup_cost ?? 50000))}">
              <div class="text-muted" style="font-size:10.5px;margin-top:2px;">Estimasi biaya domain dibagi per bulan.</div>
            </div>
          </div>

          <div style="font-size:11px;font-weight:800;color:var(--accent);text-transform:uppercase;letter-spacing:0.04em;margin-bottom:8px;">B. Biaya Tambahan Saat Penyewa Bertambah</div>
          <div class="form-grid" style="gap:10px;margin-bottom:12px;">
            <div class="form-group">
              <div style="display:flex;justify-content:space-between;align-items:center;">
                <label class="form-label" style="margin:0;">Biaya WhatsApp / Penyewa</label>
                <span class="mono text-muted" style="font-size:11px;" data-rp-for="ciWaCost"></span>
              </div>
              <input class="input mono calc-inp" type="number" min="0" step="1000" id="ciWaCost" value="${Math.round(Number(calcCfg.wa_cost_per_tenant ?? 10000))}">
              <div class="text-muted" style="font-size:10.5px;margin-top:2px;">Isi <b>0</b> jika penyewa pakai WA sendiri.</div>
            </div>
            <div class="form-group">
              <div style="display:flex;justify-content:space-between;align-items:center;">
                <label class="form-label" style="margin:0;">Biaya Support / Penyewa</label>
                <span class="mono text-muted" style="font-size:11px;" data-rp-for="ciSupportCost"></span>
              </div>
              <input class="input mono calc-inp" type="number" min="0" step="2500" id="ciSupportCost" value="${Math.round(Number(calcCfg.support_cost_per_tenant ?? 15000))}">
              <div class="text-muted" style="font-size:10.5px;margin-top:2px;">Estimasi waktu/biaya bantu teknis.</div>
            </div>
            <div class="form-group full">
              <label class="form-label">Komisi Sales / Mitra Penjual (% dari harga sewa)</label>
              <input class="input mono calc-inp" type="number" min="0" max="80" step="1" id="ciCommPct" value="${Number(calcCfg.commission_pct ?? 10)}">
              <div class="text-muted" style="font-size:10.5px;margin-top:2px;">Isi <b>0</b> jika Anda jual langsung tanpa perantara/sales.</div>
            </div>
          </div>

          <div style="margin-bottom:12px;padding:10px 12px;border-radius:11px;border:1px solid var(--border-strong);background:var(--bg-card);">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
              <div>
                <div style="font-size:11.5px;font-weight:800;color:var(--accent);text-transform:uppercase;">C. Pengeluaran Tambahan Lainnya</div>
                <div class="text-muted" style="font-size:10.5px;">Tambahkan biaya lain seperti Gaji Admin, Iklan, Listrik, atau Sewa Kantor.</div>
              </div>
              <button type="button" class="btn btn-primary btn-sm" id="btnCalcAddExpense">+ Tambah Pengeluaran</button>
            </div>
            <div style="display:flex;gap:5px;flex-wrap:wrap;margin-bottom:8px;">
              <button type="button" class="btn btn-ghost btn-sm calc-quick-exp" data-name="Gaji Admin / CS" data-type="fixed_monthly" data-amount="1500000" style="font-size:10.5px;padding:2px 8px;">+ Gaji Admin</button>
              <button type="button" class="btn btn-ghost btn-sm calc-quick-exp" data-name="Biaya Iklan & Promosi" data-type="fixed_monthly" data-amount="500000" style="font-size:10.5px;padding:2px 8px;">+ Iklan / Promo</button>
              <button type="button" class="btn btn-ghost btn-sm calc-quick-exp" data-name="Listrik & Internet Kantor" data-type="fixed_monthly" data-amount="350000" style="font-size:10.5px;padding:2px 8px;">+ Listrik &amp; Internet</button>
              <button type="button" class="btn btn-ghost btn-sm calc-quick-exp" data-name="Lisensi Software / Addon" data-type="per_tenant" data-amount="10000" style="font-size:10.5px;padding:2px 8px;">+ Addon / Penyewa</button>
            </div>
            <div id="calcExtraExpList" style="display:flex;flex-direction:column;gap:6px;"></div>
          </div>

          <details style="border:1px dashed var(--border-strong);border-radius:10px;padding:8px 12px;background:var(--bg-card);">
            <summary style="cursor:pointer;font-size:12px;font-weight:700;color:var(--text-secondary);">⚙ Pengaturan Tambahan (Modal Awal, Upgrade Server &amp; Target)</summary>
            <div class="form-grid" style="gap:10px;margin-top:10px;">
              <div class="form-group">
                <div style="display:flex;justify-content:space-between;align-items:center;">
                  <label class="form-label" style="margin:0;">Modal Awal Sekali (Setup/Iklan)</label>
                  <span class="mono text-muted" style="font-size:11px;" data-rp-for="ciCapex"></span>
                </div>
                <input class="input mono calc-inp" type="number" min="0" step="100000" id="ciCapex" value="${Math.round(Number(calcCfg.capex_setup ?? 3000000))}">
              </div>
              <div class="form-group">
                <div style="display:flex;justify-content:space-between;align-items:center;">
                  <label class="form-label" style="margin:0;">Biaya QRIS/Transfer (/penyewa)</label>
                  <span class="mono text-muted" style="font-size:11px;" data-rp-for="ciPgFee"></span>
                </div>
                <input class="input mono calc-inp" type="number" min="0" step="500" id="ciPgFee" value="${Math.round(Number(calcCfg.pg_fee_per_invoice ?? 2500))}">
              </div>
              <div class="form-group">
                <label class="form-label">Jika Penyewa Lewat ... Orang</label>
                <input class="input mono calc-inp" type="number" min="1" step="5" id="ciScaleStep" value="${Math.round(Number(calcCfg.scale_step_tenants ?? 25))}">
              </div>
              <div class="form-group">
                <label class="form-label">Kapasitas Online Nyata / Node</label>
                <input class="input mono calc-inp" type="number" min="100" step="500" id="ciOnlinePerNode" value="${Math.round(Number(calcCfg.online_per_scale_node ?? 3000))}">
              </div>
              <div class="form-group">
                <label class="form-label">Asumsi Pemakaian Online (%)</label>
                <input class="input mono calc-inp" type="number" min="10" max="100" step="5" id="ciOnlineConcPct" value="${Math.round(Number(calcCfg.online_concurrency_pct ?? 40))}">
              </div>
              <div class="form-group">
                <div style="display:flex;justify-content:space-between;align-items:center;">
                  <label class="form-label" style="margin:0;">Biaya Upgrade Server / Node</label>
                  <span class="mono text-muted" style="font-size:11px;" data-rp-for="ciScaleCost"></span>
                </div>
                <input class="input mono calc-inp" type="number" min="0" step="25000" id="ciScaleCost" value="${Math.round(Number(calcCfg.scale_step_cost ?? 200000))}">
              </div>
              <div class="form-group">
                <label class="form-label">Cadangan Pajak / Lain (%)</label>
                <input class="input mono calc-inp" type="number" min="0" max="50" step="0.5" id="ciTaxPct" value="${Number(calcCfg.tax_reserve_pct ?? 0)}">
              </div>
              <div class="form-group">
                <label class="form-label">Target Keuntungan Bersih (%)</label>
                <input class="input mono calc-inp" type="number" min="5" max="95" step="5" id="ciTargetMargin" value="${Number(calcCfg.target_margin_pct ?? 60)}">
              </div>
            </div>
          </details>
        </div>

        <!-- KANAN: LANGKAH 2 — HARGA JUAL & TARGET PENYEWA -->
        <div class="card" style="background:var(--bg-elevated);padding:16px;min-width:0;">
          <div style="font-weight:800;font-size:14px;margin-bottom:4px;display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
            <span>📦 2. Harga Sewa, Target Penyewa &amp; Profit</span>
            <div style="display:flex;gap:6px;flex-wrap:wrap;">
              <button type="button" class="btn btn-ghost btn-sm" id="btnCalcUseQuotaPrices" title="Isi harga sewa otomatis dari Patokan Tarif Satuan Kuota (Bagian B)">✨ Pakai Patokan Kuota</button>
              <button type="button" class="btn btn-ghost btn-sm" id="btnCalcResetOfficial" title="Kembalikan ke harga resmi Paket Sewa saat ini">↺ Harga Resmi</button>
              <button type="button" class="btn btn-primary btn-sm" id="btnCalcApplyPrices" title="Simpan harga sewa simulasi ini ke daftar paket resmi">💾 Terapkan Harga ke Paket</button>
            </div>
          </div>
          <div class="text-muted" style="font-size:11.5px;margin-bottom:10px;">Atur harga &amp; perkiraan jumlah penyewa per paket — HPP modal &amp; kebutuhan VPS ikut terhitung real-time.</div>

          <div class="table-wrap" style="margin-bottom:10px;">
            <table class="data-table saas-calc-tbl">
              <thead>
                <tr>
                  <th>PAKET</th>
                  <th>HARGA / BLN</th>
                  <th>QTY</th>
                  <th>MARGIN</th>
                  <th class="text-right">OMZET</th>
                </tr>
              </thead>
              <tbody>
                ${plans.map(p => {
                  const qtyDefaults = { STARTER: 10, PRO: 6, BUSINESS: 3, SCALE: 2, ISP_30: 1, ENTERPRISE: 1 };
                  const defQty = countsByCode[p.code] !== undefined ? Number(countsByCode[p.code]) : (qtyDefaults[p.code] ?? 1);
                  const rShort = Number(p.max_routers || 0) === 0 ? '>30' : p.max_routers;
                  const ppShort = Number(p.max_pppoe || 0) === 0 ? '>5rb' : Number(p.max_pppoe).toLocaleString('id-ID');
                  const vShort = Number(p.max_vouchers || 0) === 0 ? '>100rb' : `${Math.round(Number(p.max_vouchers) / 1000)}rb`;
                  const oShort = Number(p.max_online_users || 0) === 0 ? '>6rb' : Number(p.max_online_users).toLocaleString('id-ID');
                  return `
                  <tr data-calc-plan-row="${p.id}" data-plan-code="${esc(p.code)}" data-plan-name="${esc(p.name)}">
                    <td>
                      <b style="font-size:12px;">${esc(p.name)}</b>
                      <div class="mono text-muted" style="font-size:10px;white-space:nowrap;">${rShort} Rtr • ${ppShort} PPP • ${vShort} Vcr • ${oShort} Onl</div>
                    </td>
                    <td>
                      <input type="number" min="0" step="10000" class="input mono calc-plan-price calc-inp" data-plan-id="${p.id}" data-plan-code="${esc(p.code)}" data-official-price="${Math.round(Number(p.price_monthly || 0))}" value="${Math.round(Number(p.price_monthly || 0))}" style="width:94px;padding:5px 6px;font-size:11.5px;">
                    </td>
                    <td>
                      <div style="display:inline-flex;align-items:center;gap:2px;">
                        <button type="button" class="btn btn-ghost btn-sm calc-qty-step" data-delta="-1" data-plan-code="${esc(p.code)}" style="padding:3px 6px;">-</button>
                        <input type="number" min="0" step="1" class="input mono calc-plan-qty calc-inp" data-plan-code="${esc(p.code)}" value="${defQty}" style="width:42px;padding:4px 4px;text-align:center;font-size:11.5px;">
                        <button type="button" class="btn btn-ghost btn-sm calc-qty-step" data-delta="1" data-plan-code="${esc(p.code)}" style="padding:3px 6px;">+</button>
                      </div>
                    </td>
                    <td class="mono" style="font-size:10.5px;white-space:nowrap;" data-calc-row-margin="${esc(p.code)}">-</td>
                    <td class="text-right mono" style="font-weight:700;font-size:11.5px;white-space:nowrap;" data-calc-row-rev="${esc(p.code)}">Rp 0</td>
                  </tr>
                  `;
                }).join('')}
              </tbody>
            </table>
          </div>

          <div id="calcLoadSummary" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:8px;padding:10px 12px;border-radius:10px;background:var(--bg-card);border:1px solid var(--border);margin-bottom:12px;font-size:11px;">
            <div><span class="text-muted">Total Router:</span> <b class="mono" id="calcLoadRouters">0</b></div>
            <div><span class="text-muted">Total PPPoE/DHCP:</span> <b class="mono" id="calcLoadPppoe">0</b></div>
            <div><span class="text-muted">Total Voucher:</span> <b class="mono" id="calcLoadVouchers">0</b></div>
            <div><span class="text-muted">Online Aktif:</span> <b class="mono" id="calcLoadOnline">0</b></div>
            <div><span class="text-muted">Kebutuhan VPS:</span> <b class="mono" id="calcLoadNodes">1 VPS cukup</b></div>
          </div>

          <div class="form-grid" style="gap:10px;margin-bottom:12px;">
            <div class="form-group">
              <label class="form-label">Diskon Promo Rata-Rata (%)</label>
              <input class="input mono calc-inp" type="number" min="0" max="90" step="1" id="ciPromoPct" value="${Number(calcCfg.promo_discount_pct ?? 0)}">
            </div>
            <div class="form-group">
              <label class="form-label">Harga Minimal Agar Target Untung Tercapai</label>
              <div id="calcRecPriceBox" class="input mono" style="background:var(--bg-card);font-weight:800;color:var(--emerald);display:flex;align-items:center;font-size:12px;">Rp 0 / penyewa</div>
            </div>
          </div>

          <div style="padding:12px 14px;border-radius:12px;background:var(--bg-card);border:1px solid var(--border);font-size:12.5px;">
            <div style="font-weight:800;margin-bottom:8px;">🧾 Hitungan Singkat Per Bulan</div>
            <div style="display:flex;justify-content:space-between;margin-bottom:4px;"><span>(+) Total Uang Masuk dari Penyewa</span><b class="mono" style="color:var(--accent);" id="bdGrossIn">Rp 0</b></div>
            <div style="display:flex;justify-content:space-between;margin-bottom:4px;"><span>(-) Biaya Server Tetap (VPS + RADIUS + Domain)</span><b class="mono" id="bdFixed">Rp 0</b></div>
            <div style="display:flex;justify-content:space-between;margin-bottom:4px;"><span>(-) Tambahan Upgrade Server (Auto-Scale)</span><b class="mono" id="bdScale">Rp 0</b></div>
            <div style="display:flex;justify-content:space-between;margin-bottom:4px;"><span>(-) Biaya WA, Transfer &amp; Support Penyewa</span><b class="mono" id="bdDirectVar">Rp 0</b></div>
            <div style="display:flex;justify-content:space-between;margin-bottom:4px;"><span>(-) Pengeluaran Tambahan Lainnya</span><b class="mono" id="bdExtraExp">Rp 0</b></div>
            <div style="display:flex;justify-content:space-between;margin-bottom:8px;"><span>(-) Komisi Sales &amp; Cadangan Pajak</span><b class="mono" id="bdPctCost">Rp 0</b></div>
            <div style="display:flex;justify-content:space-between;padding-top:8px;border-top:1px dashed var(--border);font-weight:800;font-size:13.5px;">
              <span>(=) SISA UNTUNG BERSIH ANDA</span><span class="mono" style="color:var(--emerald);" id="bdNetProfit">Rp 0</span>
            </div>
          </div>
        </div>
      </div>

      <!-- PROYEKSI SKALA -->
      <div class="card" style="padding:14px 16px;margin-bottom:14px;">
        <div style="margin-bottom:10px;">
          <b style="font-size:14px;">📈 Simulasi Jika Penyewa Anda Terus Bertambah (5 → 200 ISP)</b>
          <div class="text-muted" style="font-size:11.5px;">Gambaran omzet, modal server, dan keuntungan bersih per bulan seiring bertambahnya penyewa.</div>
        </div>
        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>JUMLAH PENYEWA</th>
                <th>UANG MASUK / BLN</th>
                <th>TOTAL MODAL / BLN</th>
                <th>UNTUNG BERSIH / BLN</th>
                <th>PERSEN UNTUNG</th>
                <th class="text-right">UNTUNG BERSIH / TAHUN</th>
              </tr>
            </thead>
            <tbody id="calcProjTbody"></tbody>
          </table>
        </div>
      </div>

      <!-- KALKULATOR HARGA BERDASARKAN KUOTA LAYANAN -->
      <div class="card" style="padding:16px 18px;border:1.5px solid var(--accent-soft, rgba(99,102,241,0.28));background:var(--bg-elevated);">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
          <div>
            <b style="font-size:15px;">⚖️ Penentu Harga Paket dari Kuota (Router MikroTik, PPPoE/DHCP, Voucher, User Online)</b>
            <div class="text-muted" style="font-size:12px;">Hitung patokan harga jual sewa per paket berdasarkan 4 Fitur Utama (Router, PPPoE/DHCP, Voucher &amp; User Online), lalu simpan langsung ke database paket.</div>
          </div>
          <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
            <select id="qEstTargetPlan" class="input" style="max-width:220px;">
              ${plans.map(p => `<option value="${p.id}">Target: ${esc(p.name)} (${esc(p.code)})</option>`).join('')}
            </select>
            <button type="button" class="btn btn-primary btn-sm" id="btnQuotaApplyPlan">💾 Simpan Kuota &amp; Harga ke Paket</button>
          </div>
        </div>

        <div class="grid-2" style="gap:16px;">
          <div>
            <div style="font-size:11.5px;font-weight:800;text-transform:uppercase;color:var(--text-muted);margin-bottom:8px;">A. Batasan Kuota Yang Diberikan (0 = Unlimited / Custom)</div>
            <div class="form-grid" style="gap:10px;">
              <div class="form-group">
                <label class="form-label">Router MikroTik (0=∞)</label>
                <input type="number" min="0" step="1" id="qeMaxRouters" class="input mono qe-inp" value="${plans[0]?.max_routers ?? 2}">
              </div>
              <div class="form-group">
                <label class="form-label">PPPoE/DHCP (0=∞)</label>
                <input type="number" min="0" step="50" id="qeMaxPppoe" class="input mono qe-inp" value="${plans[0]?.max_pppoe ?? 200}">
              </div>
              <div class="form-group">
                <label class="form-label">Voucher (0=∞)</label>
                <input type="number" min="0" step="500" id="qeMaxVouchers" class="input mono qe-inp" value="${plans[0]?.max_vouchers ?? 5000}">
              </div>
              <div class="form-group">
                <label class="form-label">User Online (0=∞)</label>
                <input type="number" min="0" step="50" id="qeMaxOnline" class="input mono qe-inp" value="${plans[0]?.max_online_users ?? 250}">
              </div>
            </div>
          </div>

          <div>
            <div style="font-size:11.5px;font-weight:800;text-transform:uppercase;color:var(--text-muted);margin-bottom:8px;">B. Tarif Satuan Patokan Harga (Rp / unit / bln — klik 💾 Simpan di atas agar ikut dipakai di Paket Sewa)</div>
            <div class="form-grid" style="gap:10px;">
              <div class="form-group">
                <label class="form-label">Biaya Dasar Sistem / Tenant (Rp)</label>
                <input type="number" min="0" step="5000" id="qeRateBase" class="input mono qe-inp" value="${Math.round(Number(calcCfg.quota_rates?.base_fee ?? 55000))}">
              </div>
              <div class="form-group">
                <label class="form-label">Tarif per Router MikroTik (Rp)</label>
                <input type="number" min="0" step="5000" id="qeRateRouter" class="input mono qe-inp" value="${Math.round(Number(calcCfg.quota_rates?.per_router ?? 20000))}">
              </div>
              <div class="form-group">
                <label class="form-label">Tarif per PPPoE/DHCP (Rp)</label>
                <input type="number" min="0" step="10" id="qeRatePppoe" class="input mono qe-inp" value="${Math.round(Number(calcCfg.quota_rates?.per_pppoe ?? 100))}">
              </div>
              <div class="form-group">
                <label class="form-label">Tarif per Voucher (Rp)</label>
                <input type="number" min="0" step="1" id="qeRateVoucher" class="input mono qe-inp" value="${Math.round(Number(calcCfg.quota_rates?.per_voucher ?? 2))}">
              </div>
              <div class="form-group">
                <label class="form-label">Tarif per User Online (Rp)</label>
                <input type="number" min="0" step="10" id="qeRateOnline" class="input mono qe-inp" value="${Math.round(Number(calcCfg.quota_rates?.per_online ?? 100))}">
              </div>
              <div class="form-group">
                <label class="form-label">💡 Rekomendasi Harga Paket</label>
                <div id="qeResultBox" class="input mono" style="background:var(--bg-card);font-weight:800;color:var(--emerald);display:flex;align-items:center;">Rp 0 / bulan</div>
              </div>
            </div>
            <div id="qeBreakdownText" class="text-muted mono" style="font-size:11px;margin-top:4px;">-</div>
          </div>
        </div>
      </div>
    `;
  } else if (_saasTab === 'billing_cycle') {
    const bMode = bcCfg.billing_mode || 'anniversary';
    tabBody = `
      <div class="ai-banner" style="margin-bottom:14px;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
        <div>
          <div style="font-weight:800;font-size:14px;margin-bottom:2px;">⏳ Pengaturan Siklus Penagihan &amp; Otomasi Tagihan Penyewa (SaaS)</div>
          <div class="text-secondary" style="font-size:12.5px;">Atur siklus terbit tagihan sewa, tanggal jatuh tempo, masa toleransi (grace period), denda keterlambatan, pro-rata upgrade &amp; auto-suspend otomatis.</div>
          ${bcCfg.last_automation_run_at ? `<div class="mono text-muted" style="font-size:11px;margin-top:4px;">Eksekusi terakhir: <b>${esc(bcCfg.last_automation_run_at)}</b> — ${esc(bcCfg.last_automation_summary || '')}</div>` : ''}
        </div>
        <button type="button" class="btn btn-gold btn-sm" id="btnRunSaasCycleNow">⚡ Jalankan Siklus Tagih Sekarang</button>
      </div>

      <div id="saasCycleRunBox" style="display:none;margin-bottom:14px;padding:12px 14px;border-radius:12px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12px;"></div>

      <form id="saasBillingCycleForm">
        <div class="grid-2" style="gap:16px;align-items:start;">
          <div class="card" style="padding:16px;background:var(--bg-elevated);margin:0;">
            <div style="font-weight:800;font-size:14px;margin-bottom:12px;">📅 1. Jadwal &amp; Aturan Terbit Tagihan</div>
            <div class="form-grid" style="gap:10px;">
              <div class="form-group full">
                <label class="form-label">Mode Siklus Penagihan Penyewa</label>
                <select class="input" name="billing_mode" id="bcModeSel">
                  <option value="anniversary" ${bMode === 'anniversary' ? 'selected' : ''}>⭐ Anniversary (Mengikuti Tanggal Aktivasi / Masa Aktif Masing-Masing Penyewa)</option>
                  <option value="fixed_date" ${bMode === 'fixed_date' ? 'selected' : ''}>📆 Fixed Date Bulanan (Semua Penyewa Ditagih pada Tanggal Tetap)</option>
                  <option value="rolling_30" ${bMode === 'rolling_30' ? 'selected' : ''}>🔄 Rolling Prabayar 30 Hari dari Tanggal Lunas Terakhir</option>
                </select>
              </div>
              <div class="form-group">
                <label class="form-label">Siklus Paket Default (Pendaftar Baru)</label>
                <select class="input" name="default_cycle">
                  <option value="monthly" ${(bcCfg.default_cycle || 'monthly') === 'monthly' ? 'selected' : ''}>Bulanan (30 Hari)</option>
                  <option value="yearly" ${bcCfg.default_cycle === 'yearly' ? 'selected' : ''}>Tahunan (365 Hari)</option>
                </select>
              </div>
              <div class="form-group">
                <label class="form-label">Masa Trial Gratis Default (Hari)</label>
                <input class="input mono" type="number" min="1" max="90" name="default_trial_days" value="${Number(bcCfg.default_trial_days ?? 7)}">
              </div>

              <div class="form-group" id="bcFixedIssueWrap" style="${bMode === 'fixed_date' ? '' : 'display:none;'}">
                <label class="form-label">Tgl Terbit Invoice Bulanan (1–28)</label>
                <input class="input mono" type="number" min="1" max="28" name="fixed_issue_day" value="${Number(bcCfg.fixed_issue_day ?? 1)}">
              </div>
              <div class="form-group" id="bcFixedDueWrap" style="${bMode === 'fixed_date' ? '' : 'display:none;'}">
                <label class="form-label">Tgl Jatuh Tempo Bulanan (1–28)</label>
                <input class="input mono" type="number" min="1" max="28" name="fixed_due_day" value="${Number(bcCfg.fixed_due_day ?? 10)}">
              </div>

              <div class="form-group">
                <label class="form-label">Terbitkan Tagihan H-X Sebelum Expired</label>
                <input class="input mono" type="number" min="1" max="30" name="issue_days_before_expiry" id="bcIssueBeforeInp" value="${Number(bcCfg.issue_days_before_expiry ?? 7)}">
                <div class="text-muted" style="font-size:11px;margin-top:2px;">Contoh: 7 = Tagihan terbit 7 hari sebelum masa aktif habis.</div>
              </div>
              <div class="form-group">
                <label class="form-label">Tenggat Jatuh Tempo (Hari Setelah Terbit)</label>
                <input class="input mono" type="number" min="1" max="30" name="due_days_after_issue" id="bcDueAfterInp" value="${Number(bcCfg.due_days_after_issue ?? 7)}">
              </div>

              <div class="form-group full" style="display:flex;flex-direction:column;gap:8px;margin-top:4px;">
                <label style="display:flex;align-items:center;gap:8px;font-size:12px;cursor:pointer;">
                  <input type="checkbox" id="bcAutoGenChk" ${bcCfg.auto_generate_invoices !== false ? 'checked' : ''} style="width:auto;">
                  <span>Otomatis terbitkan tagihan perpanjangan sebelum masa aktif penyewa habis</span>
                </label>
                <label style="display:flex;align-items:center;gap:8px;font-size:12px;cursor:pointer;">
                  <input type="checkbox" id="bcOverrideTrialChk" ${bcCfg.override_plan_trial ? 'checked' : ''} style="width:auto;">
                  <span>Paksa seluruh pendaftar baru mengikuti Masa Trial Default di atas</span>
                </label>
              </div>
            </div>
          </div>

          <div class="card" style="padding:16px;background:var(--bg-elevated);margin:0;">
            <div style="font-weight:800;font-size:14px;margin-bottom:12px;">🛡 2. Grace Period, Auto-Suspend &amp; Aturan Upgrade</div>
            <div class="form-grid" style="gap:10px;">
              <div class="form-group">
                <label class="form-label">Masa Toleransi / Grace Period (Hari)</label>
                <input class="input mono" type="number" min="0" max="30" name="grace_period_days" id="bcGraceInp" value="${Number(bcCfg.grace_period_days ?? 3)}">
                <div class="text-muted" style="font-size:11px;margin-top:2px;">Jumlah hari kelonggaran setelah expired sebelum workspace dikunci.</div>
              </div>
              <div class="form-group">
                <label class="form-label">Denda Keterlambatan (Rp / Invoice)</label>
                <input class="input mono" type="number" min="0" step="5000" name="late_fee_amount" value="${Math.round(Number(bcCfg.late_fee_amount ?? 25000))}">
              </div>
              <div class="form-group full">
                <label class="form-label">Jadwal Pengingat WA Sebelum Jatuh Tempo</label>
                <input class="input mono" name="reminder_schedule" value="${esc(bcCfg.reminder_schedule || 'H-7, H-3, H-1')}" placeholder="H-7, H-3, H-1">
              </div>

              <div class="form-group full" style="display:flex;flex-direction:column;gap:8px;margin-top:4px;">
                <label style="display:flex;align-items:center;gap:8px;font-size:12px;cursor:pointer;">
                  <input type="checkbox" id="bcAutoSuspendChk" ${bcCfg.auto_suspend_overdue !== false ? 'checked' : ''} style="width:auto;">
                  <span>Otomatis <b>Suspend Workspace</b> penyewa yang melewati masa aktif + grace period</span>
                </label>
                <label style="display:flex;align-items:center;gap:8px;font-size:12px;cursor:pointer;">
                  <input type="checkbox" id="bcLateFeeChk" ${bcCfg.late_fee_enabled ? 'checked' : ''} style="width:auto;">
                  <span>Terapkan denda keterlambatan otomatis 1x pada invoice yang melewati jatuh tempo</span>
                </label>
                <label style="display:flex;align-items:center;gap:8px;font-size:12px;cursor:pointer;">
                  <input type="checkbox" id="bcProrataChk" ${bcCfg.allow_prorata_upgrade !== false ? 'checked' : ''} style="width:auto;">
                  <span>Izinkan penyewa <b>Upgrade Pro-Rata</b> (cukup bayar selisih sisa hari aktif)</span>
                </label>
                <label style="display:flex;align-items:center;gap:8px;font-size:12px;cursor:pointer;">
                  <input type="checkbox" id="bcDirectDownChk" ${bcCfg.allow_direct_downgrade !== false ? 'checked' : ''} style="width:auto;">
                  <span>Izinkan penyewa <b>Downgrade Langsung</b> saat masih dalam masa aktif</span>
                </label>
                <label style="display:flex;align-items:center;gap:8px;font-size:12px;cursor:pointer;">
                  <input type="checkbox" id="bcWaRemChk" ${bcCfg.send_wa_reminder !== false ? 'checked' : ''} style="width:auto;">
                  <span>Aktifkan pengingat tagihan &amp; link pembayaran otomatis via WhatsApp Gateway</span>
                </label>
              </div>
            </div>
          </div>
        </div>

        <div style="margin-top:14px;padding:12px 14px;border-radius:12px;background:var(--bg-elevated);border:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
          <div style="font-size:12px;" class="text-secondary">
            📌 Timeline Otomasi: <b>H-<span id="bcPrevIssue">${Number(bcCfg.issue_days_before_expiry ?? 7)}</span></b> Invoice Terbit &amp; Link PG Dikirim →
            <b>H-0</b> Expired / Jatuh Tempo →
            <b>H+<span id="bcPrevGrace">${Number(bcCfg.grace_period_days ?? 3)}</span></b> Toleransi &amp; Auto-Suspend.
          </div>
          <button type="submit" class="btn btn-primary btn-sm">💾 Simpan Siklus Penagihan Penyewa</button>
        </div>
      </form>
    `;
  } else if (_saasTab === 'payment_gateway') {
    const pgMode = pgCfg.pg_mode || 'sandbox';
    const pgProv = pgCfg.pg_provider || 'tripay';
    const chList = pgCfg.channels || [];
    const bankList = pgCfg.manual_banks || [];
    const activeChCount = chList.filter(c => c.is_active).length;
    const activeBankCount = bankList.filter(b => b.is_active !== false && String(b.account_no || '').trim() !== '').length;
    const webhookPreview = `${window.location.origin}${window.location.pathname.replace(/index\.php$/i, '')}api.php?action=saas_pg_webhook&provider=${encodeURIComponent(pgProv)}`;

    tabBody = `
      <div class="ai-banner" style="margin-bottom:14px;">
        <div>
          <div style="font-weight:800;font-size:14px;margin-bottom:2px;">💳 Pengaturan Payment Gateway &amp; Pilihan Metode Bayar Penyewa</div>
          <div class="text-secondary" style="font-size:12.5px;">Tentukan provider gateway pembayaran instan (Tripay, Midtrans, Xendit, Duitku), channel QRIS/VA/E-Wallet yang tersedia untuk penyewa ISP, penanggung biaya admin, serta rekening Transfer Bank Manual.</div>
        </div>
      </div>

      <form id="saasPgConfigForm" autocomplete="off" data-lpignore="true" data-1p-ignore="true">
        <div class="grid-2" style="gap:16px;align-items:stretch;">
          <!-- KIRI: KONEKSI PAYMENT GATEWAY & WEBHOOK -->
          <div class="card" style="padding:16px;background:var(--bg-elevated);margin:0;">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:12px;">
              <div style="font-weight:800;font-size:14px;">⚡ 1. Payment Gateway Otomatis</div>
              <label style="display:flex;align-items:center;gap:6px;font-size:12px;font-weight:700;cursor:pointer;">
                <input type="checkbox" id="pgEnabledChk" ${pgCfg.pg_enabled !== false ? 'checked' : ''} style="width:auto;">
                <span>Aktifkan PG</span>
              </label>
            </div>

            <div class="form-grid" style="gap:10px;">
              <div class="form-group">
                <label class="form-label">Provider Payment Gateway</label>
                <select class="input" name="pg_provider" id="pgProvSel">
                  <option value="tripay" ${pgProv === 'tripay' ? 'selected' : ''}>Tripay (QRIS, VA, Alfamart, E-Wallet)</option>
                  <option value="midtrans" ${pgProv === 'midtrans' ? 'selected' : ''}>Midtrans Snap / Core API</option>
                  <option value="xendit" ${pgProv === 'xendit' ? 'selected' : ''}>Xendit Payment Gateway</option>
                  <option value="duitku" ${pgProv === 'duitku' ? 'selected' : ''}>Duitku PG Indonesia</option>
                </select>
              </div>
              <div class="form-group">
                <label class="form-label">Mode Operasi</label>
                <select class="input" name="pg_mode" id="pgModeSel">
                  <option value="sandbox" ${pgMode === 'sandbox' ? 'selected' : ''}>🧪 Sandbox (Uji Coba &amp; Simulasi Lunas Instan)</option>
                  <option value="production" ${pgMode === 'production' ? 'selected' : ''}>🚀 Production (Live Gateway + Verifikasi Webhook)</option>
                </select>
              </div>
              <div class="form-group">
                <label class="form-label">Merchant Code / Client ID</label>
                <input class="input mono" id="pgMerchantInp" name="pg_merchant_code" autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-form-type="other" value="${esc(pgCfg.pg_merchant_code || '')}" placeholder="Contoh: T12345 / SB-Mid-client">
              </div>
              <div class="form-group">
                <label class="form-label">Batas Kadaluarsa Bayar (Jam)</label>
                <input class="input mono" type="number" min="1" max="168" name="pg_expiry_hours" value="${Number(pgCfg.pg_expiry_hours ?? 24)}">
              </div>
              <div class="form-group">
                <label class="form-label">API Key / Secret Key</label>
                <input class="input mono" type="text" id="pgApiKeyInp" name="pg_api_key" autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-form-type="other" style="-webkit-text-security:disc;" placeholder="${pgCfg.has_pg_api_key ? ('Tersimpan: ' + esc(pgCfg.pg_api_key_masked) + ' (kosongkan jika tetap)') : 'Masukkan API Key Provider'}">
              </div>
              <div class="form-group">
                <label class="form-label">Private Key / Callback Token</label>
                <input class="input mono" type="text" id="pgPrivKeyInp" name="pg_private_key" autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-form-type="other" style="-webkit-text-security:disc;" placeholder="${pgCfg.has_pg_private_key ? ('Tersimpan: ' + esc(pgCfg.pg_private_key_masked) + ' (kosongkan jika tetap)') : 'Untuk verifikasi signature webhook'}">
              </div>
              <div class="form-group full">
                <label class="form-label">Penanggung Biaya Admin Channel PG</label>
                <select class="input" name="pg_fee_bearer">
                  <option value="tenant" ${(pgCfg.pg_fee_bearer || 'tenant') === 'tenant' ? 'selected' : ''}>Ditanggung Penyewa (Biaya admin ditambahkan ke total bayar tenant)</option>
                  <option value="owner" ${pgCfg.pg_fee_bearer === 'owner' ? 'selected' : ''}>Ditanggung Owner SaaS (Penyewa bayar pas sesuai harga paket)</option>
                </select>
              </div>
              <div class="form-group full" style="margin-bottom:2px;">
                <label style="display:flex;align-items:center;gap:8px;font-size:12px;cursor:pointer;margin:0;">
                  <input type="checkbox" id="pgAutoApproveChk" ${pgCfg.auto_approve_pg !== false ? 'checked' : ''} style="width:auto;">
                  <span>Otomatis aktifkan / perpanjang paket penyewa seketika webhook PG valid diterima</span>
                </label>
              </div>
              <div class="form-group full">
                <label class="form-label">URL Webhook Callback (Tempel di Dashboard Provider)</label>
                <div style="display:flex;gap:6px;">
                  <input class="input mono" id="pgWebhookUrlInp" readonly value="${esc(webhookPreview)}">
                  <button type="button" class="btn btn-ghost btn-sm" onclick="Views.copyCode('pgWebhookUrlInp')">📋 Salin</button>
                </div>
              </div>
            </div>

            <div id="pgTestResultBox" style="display:none;margin-top:10px;padding:10px 12px;border-radius:10px;font-size:12px;"></div>

            <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:12px;">
              <button type="button" class="btn btn-gold btn-sm" id="btnTestSaasPg">🔍 Uji Konfigurasi &amp; Webhook</button>
            </div>
          </div>

          <!-- KANAN: REKENING TRANSFER MANUAL -->
          <div class="card" style="padding:16px;background:var(--bg-elevated);margin:0;display:flex;flex-direction:column;justify-content:space-between;gap:12px;">
            <div>
              <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:10px;">
                <div style="font-weight:800;font-size:14px;">🏦 2. Transfer Bank Manual &amp; Konfirmasi</div>
                <label style="display:flex;align-items:center;gap:6px;font-size:12px;font-weight:700;cursor:pointer;">
                  <input type="checkbox" id="pgManualEnabledChk" ${pgCfg.manual_transfer_enabled !== false ? 'checked' : ''} style="width:auto;">
                  <span>Aktifkan Manual</span>
                </label>
              </div>
              <div class="text-muted" style="font-size:11.5px;margin-bottom:10px;">Rekening tujuan resmi yang ditampilkan saat penyewa memilih pembayaran via Transfer Bank Manual &amp; Konfirmasi.</div>

              <div id="pgBankRowsWrap" style="display:flex;flex-direction:column;gap:8px;">
                ${bankList.map((b) => `
                  <div class="pg-bank-row" style="display:grid;grid-template-columns:105px 1fr 1fr auto auto;gap:6px;align-items:center;background:var(--bg-card);border:1px solid var(--border);padding:8px;border-radius:10px;">
                    <input class="input mono pg-b-bank" value="${esc(b.bank_name || '')}" placeholder="BCA/BRI">
                    <input class="input mono pg-b-accno" value="${esc(b.account_no || '')}" placeholder="No. Rekening">
                    <input class="input pg-b-accname" value="${esc(b.account_name || '')}" placeholder="Atas Nama">
                    <label style="display:flex;align-items:center;gap:4px;font-size:11px;cursor:pointer;" title="Aktifkan rekening"><input type="checkbox" class="pg-b-active" ${b.is_active !== false ? 'checked' : ''} style="width:auto;">Aktif</label>
                    <button type="button" class="btn btn-danger btn-sm pg-b-del" style="padding:4px 8px;">✕</button>
                  </div>
                `).join('')}
              </div>

              <div style="margin-top:10px;">
                <button type="button" class="btn btn-ghost btn-sm" id="btnAddSaasBankRow">+ Tambah Rekening Bank Tujuan</button>
              </div>
            </div>

            <div style="padding:12px 14px;border-radius:11px;background:var(--bg-card);border:1px solid var(--border);font-size:12px;line-height:1.55;">
              <div style="font-weight:800;margin-bottom:6px;display:flex;justify-content:space-between;align-items:center;">
                <span>📌 Status Checkout Penyewa Saat Ini</span>
                <span class="badge ${pgMode === 'production' ? 'badge-success' : 'badge-info'} mono">${pgMode.toUpperCase()}</span>
              </div>
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;">
                <div>Gateway Instan: <b>${pgCfg.pg_enabled !== false ? `${esc(pgProv.toUpperCase())} (${activeChCount} channel)` : 'Nonaktif'}</b></div>
                <div>Transfer Manual: <b>${pgCfg.manual_transfer_enabled !== false ? `${activeBankCount} rekening aktif` : 'Nonaktif'}</b></div>
                <div>Biaya Admin: <b>${(pgCfg.pg_fee_bearer || 'tenant') === 'owner' ? 'Owner SaaS' : 'Penyewa'}</b></div>
                <div>Auto-Aktifkan: <b>${pgCfg.auto_approve_pg !== false ? 'Ya (Webhook)' : 'Manual'}</b></div>
              </div>
            </div>
          </div>
        </div>

        <!-- TABEL PILIHAN CHANNEL PAYMENT GATEWAY -->
        <div class="card" style="padding:16px;background:var(--bg-elevated);margin-top:16px;">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:10px;">
            <div>
              <div style="font-weight:800;font-size:14px;">✅ 3. Pilihan Channel Payment Gateway untuk Penyewa</div>
              <div class="text-muted" style="font-size:11.5px;">Centang metode bayar yang ingin disediakan pada modal checkout penyewa dan sesuaikan tarif biaya admin per channel.</div>
            </div>
            <button type="submit" class="btn btn-primary btn-sm">💾 Simpan Pengaturan Pembayaran Penyewa</button>
          </div>
          <div class="table-wrap">
            <table class="data-table">
              <thead>
                <tr>
                  <th style="width:65px;">AKTIF</th>
                  <th>KODE</th>
                  <th>NAMA METODE PEMBAYARAN</th>
                  <th>TIPE</th>
                  <th style="width:150px;">FEE FLAT (RP)</th>
                  <th style="width:120px;">FEE (%)</th>
                </tr>
              </thead>
              <tbody>
                ${chList.map(ch => `
                  <tr class="pg-ch-row" data-code="${esc(ch.code)}">
                    <td><input type="checkbox" class="pg-ch-active" ${ch.is_active ? 'checked' : ''} style="width:auto;"></td>
                    <td class="mono" style="font-weight:800;color:var(--accent);">${esc(ch.code)}</td>
                    <td><input class="input pg-ch-name" value="${esc(ch.name || '')}"></td>
                    <td><span class="badge badge-muted mono">${esc((ch.channel_type || 'va').toUpperCase())}</span></td>
                    <td><input class="input mono pg-ch-flat" type="number" min="0" step="100" value="${Math.round(Number(ch.fee_flat || 0))}"></td>
                    <td><input class="input mono pg-ch-pct" type="number" min="0" max="10" step="0.1" value="${Number(ch.fee_percent || 0)}"></td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>
      </form>
    `;
  } else if (_saasTab === 'domain') {
    const mode = domCfg.mode || 'wildcard';
    const rawVpsIp = String(domCfg.vps_ip || '').trim();
    const safeVpsIp = /^(?:\d{1,3}\.){3}\d{1,3}$|^[0-9a-f:]+$/i.test(rawVpsIp) ? rawVpsIp : '';
    tabBody = `
      <div class="ai-banner" style="margin-bottom:14px;">
        <div>
          <div style="font-weight:800;font-size:14px;margin-bottom:2px;">🌐 Otomatisasi Subdomain SaaS Saat Pendaftar Klik "Buat Database &amp; Mulai Trial Gratis"</div>
          <div class="text-secondary" style="font-size:12.5px;">Agar <b>namaisp.domainanda.com</b> langsung hidup saat pelanggan mendaftar di <b>saas.php</b>, pilih <b>Wildcard DNS (*.)</b> (paling mudah, 1x setting saja) atau <b>Cloudflare API / Webhook</b> untuk membuat record DNS otomatis per tenant.</div>
        </div>
      </div>

      <div class="grid-2" style="gap:16px;align-items:start;">
        <form id="saasDomainForm" class="card" autocomplete="off" data-lpignore="true" data-1p-ignore="true" style="padding:16px;background:var(--bg-elevated);margin:0;">
          <div style="font-weight:800;font-size:14px;margin-bottom:12px;">⚙ Konfigurasi Domain &amp; Penyedia DNS</div>
          <div class="form-grid" style="gap:12px;">
            <div class="form-group full">
              <label class="form-label">Metode Pembuatan Subdomain Otomatis</label>
              <select class="input" id="domModeSel" name="mode">
                <option value="wildcard" ${mode === 'wildcard' ? 'selected' : ''}>⭐ Mode 1: Wildcard DNS (*.domain) — 1x Setting, Langsung Aktif Tanpa Delay (Recommended)</option>
                <option value="cloudflare" ${mode === 'cloudflare' ? 'selected' : ''}>☁ Mode 2: Cloudflare DNS API v4 — Buat &amp; Hapus Subdomain Otomatis via API</option>
                <option value="webhook" ${mode === 'webhook' ? 'selected' : ''}>🔗 Mode 3: Custom Webhook — cPanel / CyberPanel / Script Registrar Lokal</option>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">Domain Utama SaaS Anda *</label>
              <input class="input mono" id="domRootInp" name="root_domain" autocomplete="off" data-lpignore="true" value="${esc(domCfg.root_domain || '')}" placeholder="contoh: ex-radius.com">
              <div class="text-muted" style="font-size:11px;margin-top:2px;">Kosongkan jika masih uji coba localhost.</div>
            </div>
            <div class="form-group">
              <label class="form-label">Protokol Akses</label>
              <select class="input" name="protocol">
                <option value="https" ${(domCfg.protocol || 'https') === 'https' ? 'selected' : ''}>HTTPS (SSL Aktif - Wajib Produksi)</option>
                <option value="http" ${domCfg.protocol === 'http' ? 'selected' : ''}>HTTP (Testing / Tanpa SSL)</option>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">IP Public VPS Aplikasi</label>
              <input class="input mono" id="domIpInp" name="vps_ip" autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-form-type="other" value="${esc(safeVpsIp)}" placeholder="Contoh: 103.150.10.25">
            </div>
            <div class="form-group" id="domRecTypeWrap" style="${mode === 'wildcard' ? 'display:none;' : ''}">
              <label class="form-label">Tipe DNS Record</label>
              <select class="input" name="record_type" id="domRecTypeSel">
                <option value="A" ${(domCfg.record_type || 'A') === 'A' ? 'selected' : ''}>A Record (Arahkan ke IP VPS)</option>
                <option value="CNAME" ${domCfg.record_type === 'CNAME' ? 'selected' : ''}>CNAME Record (Alias Hostname)</option>
              </select>
            </div>
            <div class="form-group full" id="domCnameWrap" style="${(mode !== 'wildcard' && domCfg.record_type === 'CNAME') ? '' : 'display:none;'}">
              <label class="form-label">Target CNAME (Kosong = Domain Utama)</label>
              <input class="input mono" name="cname_target" autocomplete="off" value="${esc(domCfg.cname_target || '')}" placeholder="${esc(domCfg.root_domain || 'server.ex-radius.com')}">
            </div>

            <!-- CLOUDFLARE BLOCK -->
            <div class="form-group full" id="domCfBlock" style="${mode === 'cloudflare' ? '' : 'display:none;'}">
              <div style="padding:12px;border-radius:10px;background:var(--bg-card);border:1px solid var(--border);">
                <div style="font-weight:800;font-size:12.5px;margin-bottom:8px;">☁ Kredensial Cloudflare DNS API v4</div>
                <div class="form-grid" style="gap:10px;">
                  <div class="form-group">
                    <label class="form-label">Cloudflare Zone ID</label>
                    <input class="input mono" name="cf_zone_id" autocomplete="off" data-lpignore="true" value="${esc(domCfg.cf_zone_id || '')}" placeholder="32 digit Zone ID dari Overview Cloudflare">
                  </div>
                  <div class="form-group">
                    <label class="form-label">API Token (Permission: Zone → DNS → Edit)</label>
                    <input class="input mono" type="text" name="cf_api_token" autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-form-type="other" style="-webkit-text-security:disc;" placeholder="${domCfg.has_cf_token ? ('Tersimpan: ' + esc(domCfg.cf_api_token_masked) + ' (kosongkan jika tetap)') : 'Paste Cloudflare API Token'}">
                  </div>
                  <div class="form-group full" style="margin:0;">
                    <label style="display:flex;align-items:center;gap:8px;font-size:12px;cursor:pointer;margin:0;">
                      <input type="checkbox" id="domCfProxy" name="cf_proxied" value="1" ${domCfg.cf_proxied ? 'checked' : ''} style="width:auto;">
                      <span>Aktifkan Cloudflare Proxy (Orange Cloud / Auto-SSL &amp; Anti-DDoS)</span>
                    </label>
                  </div>
                </div>
              </div>
            </div>

            <!-- WEBHOOK BLOCK -->
            <div class="form-group full" id="domWhBlock" style="${mode === 'webhook' ? '' : 'display:none;'}">
              <div style="padding:12px;border-radius:10px;background:var(--bg-card);border:1px solid var(--border);">
                <div style="font-weight:800;font-size:12.5px;margin-bottom:8px;">🔗 Webhook / API Bridge (cPanel, CyberPanel, Registrar Lokal)</div>
                <div class="form-grid" style="gap:10px;">
                  <div class="form-group full">
                    <label class="form-label">Endpoint Webhook URL (POST JSON)</label>
                    <input class="input mono" name="webhook_url" autocomplete="off" data-lpignore="true" value="${esc(domCfg.webhook_url || '')}" placeholder="https://panel-anda.com/api/dns-hook.php">
                  </div>
                  <div class="form-group full">
                    <label class="form-label">Header Secret (X-Webhook-Secret)</label>
                    <input class="input mono" type="text" name="webhook_secret" autocomplete="off" data-lpignore="true" data-1p-ignore="true" data-form-type="other" style="-webkit-text-security:disc;" placeholder="${domCfg.has_webhook_secret ? ('Tersimpan: ' + esc(domCfg.webhook_secret_masked) + ' (kosongkan jika tetap)') : 'Token rahasia opsional'}">
                  </div>
                </div>
              </div>
            </div>

            <div class="form-group full" style="margin-bottom:2px;">
              <label style="display:flex;align-items:center;gap:8px;font-size:12px;cursor:pointer;margin:0;">
                <input type="checkbox" id="domAutoDel" name="auto_delete_dns" value="1" ${domCfg.auto_delete_dns !== false ? 'checked' : ''} style="width:auto;">
                <span>Otomatis hapus record DNS subdomain ketika tenant dihapus permanen (Mode API / Webhook)</span>
              </label>
            </div>
          </div>

          <div id="domTestResult" style="display:none;margin-top:10px;padding:10px 12px;border-radius:10px;font-size:12px;"></div>

          <div style="display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap;margin-top:12px;">
            <button type="button" class="btn btn-gold btn-sm" id="btnDomTest">🔍 Tes Domain / Koneksi API</button>
            <button type="submit" class="btn btn-primary btn-sm">💾 Simpan Pengaturan Domain</button>
          </div>
        </form>

        <div class="card" style="padding:16px;margin:0;">
          <div style="font-weight:800;font-size:14px;margin-bottom:10px;">📖 Cara Menghubungkan ke Penyedia Domain (Sekali Setting)</div>
          <div style="font-size:12.5px;line-height:1.65;color:var(--text-secondary);">
            <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);margin-bottom:10px;border-left:3px solid var(--emerald);">
              <b>Cara 1 — Wildcard DNS (Paling Disarankan, Cocok Semua Penyedia Domain):</b>
              <ol style="margin:6px 0 0;padding-left:18px;">
                <li>Login ke panel DNS domain Anda (Cloudflare / Niagahoster / DomaiNesia / Rumahweb / Namecheap).</li>
                <li>Buat 2 DNS Record ini di menu <b>DNS Management</b>:<br>
                  • Type <code class="mono">A</code> | Name <code class="mono">@</code> | Value <code class="mono" id="guideIp1">${esc(safeVpsIp || 'IP_VPS_ANDA')}</code><br>
                  • Type <code class="mono">A</code> | Name <code class="mono">*</code> | Value <code class="mono" id="guideIp2">${esc(safeVpsIp || 'IP_VPS_ANDA')}</code>
                </li>
                <li>Di VPS Nginx, pasang <code class="mono">server_name *.<span id="guideDom1">${esc(domCfg.root_domain || 'domainanda.com')}</span>;</code> + Wildcard SSL (Cloudflare Proxy / Certbot).</li>
                <li>Hasilnya: siapa pun yang daftar &amp; klik <b>Buat Database &amp; Mulai Trial Gratis</b> langsung bisa login di <b>namaisp.<span id="guideDom2">${esc(domCfg.root_domain || 'domainanda.com')}</span></b> dalam <b>0 detik</b> tanpa tunggu propagasi!</li>
              </ol>
            </div>
            <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border-left:3px solid var(--accent);">
              <b>Cara 2 — Cloudflare API (Auto-Create Subdomain Satu-Per-Satu):</b>
              <ol style="margin:6px 0 0;padding-left:18px;">
                <li>Pindahkan Nameserver domain ke <b>Cloudflare</b> (gratis).</li>
                <li>Buka Cloudflare → pilih domain → salin <b>Zone ID</b> (kanan bawah menu Overview).</li>
                <li>Buat API Token di <i>My Profile → API Tokens → Create Token → Edit zone DNS</i>.</li>
                <li>Masukkan di form sebelah kiri lalu pilih <b>Mode 2 (Cloudflare DNS API)</b>.</li>
                <li>Setiap pendaftar klik <b>Buat Database &amp; Mulai Trial Gratis</b>, PHP backend langsung menembak API Cloudflare membuat record <code class="mono">A/CNAME</code> untuk subdomain baru tersebut!</li>
              </ol>
            </div>
          </div>
        </div>
      </div>
    `;
  } else if (_saasTab === 'finance') {
    const fRes = await api('saas_finance_overview', { params: _saasFinFilters });
    const fd = fRes.data || {};
    _saasFinCache = fd;
    const fs = fd.summary || {};
    const fPeriods = fd.periods || [];
    const fSeries = fd.monthly_series || [];
    const fLedger = fd.ledger || [];
    const planBr = fd.plan_breakdown || [];
    const outBr = fd.out_breakdown || [];
    const allCats = [...new Set([...(fd.in_categories || []), ...(fd.out_categories || [])])];
    const curYr = Number(new Date().getFullYear());
    const netP = Number(fs.net_profit || 0);

    tabBody = `
      <div style="display:flex;flex-direction:column;gap:14px;">
        <div class="toolbar" style="gap:8px;flex-wrap:wrap;">
          <div>
            <b style="font-size:14.5px;">💰 Pembukuan Nyata &amp; Laba Rugi Bisnis Penyewaan SaaS</b>
            <div class="text-muted" style="font-size:11.5px;">Setiap tagihan sewa tenant yang lunas otomatis tercatat di sini — terpisah dari pembukuan pelanggan ISP.</div>
          </div>
          <div style="display:flex;gap:7px;flex-wrap:wrap;">
            <button type="button" class="btn btn-emerald btn-sm" onclick="Views.openSaasFinanceModal('in')">+ Pemasukan Lain</button>
            <button type="button" class="btn btn-gold btn-sm" onclick="Views.openSaasFinanceModal('out')">- Catat Biaya VPS / Ops</button>
            <a class="btn btn-ghost btn-sm" href="${escJs(buildSaasFinUrl('api.php?action=saas_finance_csv&'))}">⬇ Ekspor CSV</a>
            <button type="button" class="btn btn-sm" style="background:#0f172a;color:#fff;" onclick="window.open('${escJs(buildSaasFinUrl('print.php?type=saas_finance&'))}','_blank','noopener')">🖨 Print / PDF</button>
          </div>
        </div>

        ${renderExecutiveTiles([
          {
            key: 'bal', cls: 'crm-tile-indigo', icon: EXEC_ICONS.wallet,
            title: 'Kas Bersih SaaS', count: fmtRp(fs.all_time_balance || 0), unit: '',
            pct: 100, pill: 'Saldo Aktual',
            meta: `Saldo Awal Periode: ${fmtRp(fs.opening_balance || 0)}`,
          },
          {
            key: 'in', cls: 'crm-tile-emerald', icon: EXEC_ICONS.trendUp,
            title: 'Pemasukan Periode', count: '+' + fmtRp(fs.period_in || 0), unit: '',
            pct: 100, pill: `${fs.paid_invoice_count || 0} Inv Lunas`, numStyle: 'color:var(--emerald);',
            meta: `Piutang Unpaid: ${fmtRp((Number(fs.unpaid_receivables || 0) + Number(fs.pending_verify_amount || 0)))}`,
          },
          {
            key: 'out', cls: 'crm-tile-rose', icon: EXEC_ICONS.trendDown,
            title: 'Biaya VPS & Ops', count: '-' + fmtRp(fs.period_out || 0), unit: '',
            pct: Number(fs.period_in || 0) > 0 ? Math.min(100, Math.round((Number(fs.period_out || 0) / Number(fs.period_in || 1)) * 100)) : 0,
            pill: 'Keluar', numStyle: 'color:var(--rose);',
            meta: `Total Kumulatif Keluar: ${fmtRp(fs.all_time_out || 0)}`,
          },
          {
            key: 'net', cls: netP >= 0 ? 'crm-tile-teal' : 'crm-tile-amber', icon: EXEC_ICONS.pulse,
            title: 'Laba Bersih Aktual', count: (netP >= 0 ? '+' : '') + fmtRp(netP), unit: '',
            pct: Math.max(0, Math.min(100, Number(fs.margin_pct || 0))), pill: `Margin ${fs.margin_pct || 0}%`,
            numStyle: `color:${netP >= 0 ? 'var(--emerald)' : 'var(--rose)'};`,
            meta: `Saldo Akhir Periode: ${fmtRp(fs.closing_balance || 0)}`,
          },
        ], null, 4, 'margin-bottom:0;')}

        <div class="toolbar" style="gap:8px;flex-wrap:wrap;">
          <select id="sfPeriodSel" class="input mono" style="max-width:170px;" onchange="Views.applySaasFinanceFilters()">
            <option value="all" ${_saasFinFilters.period === 'all' ? 'selected' : ''}>Semua Periode</option>
            ${fPeriods.map(p => `<option value="${esc(p)}" ${_saasFinFilters.period === p ? 'selected' : ''}>${esc(p)}</option>`).join('')}
          </select>
          <select id="sfYearSel" class="input mono" style="max-width:120px;" onchange="Views.applySaasFinanceFilters()">
            ${[curYr + 1, curYr, curYr - 1, curYr - 2].map(y => `<option value="${y}" ${String(_saasFinFilters.year) === String(y) ? 'selected' : ''}>Grafik ${y}</option>`).join('')}
          </select>
          <select id="sfDirSel" class="input" style="max-width:145px;" onchange="Views.applySaasFinanceFilters()">
            <option value="all" ${_saasFinFilters.direction === 'all' ? 'selected' : ''}>Masuk &amp; Keluar</option>
            <option value="in" ${_saasFinFilters.direction === 'in' ? 'selected' : ''}>Pemasukan (+)</option>
            <option value="out" ${_saasFinFilters.direction === 'out' ? 'selected' : ''}>Pengeluaran (-)</option>
          </select>
          <select id="sfCatSel" class="input" style="max-width:210px;" onchange="Views.applySaasFinanceFilters()">
            <option value="all" ${_saasFinFilters.category === 'all' ? 'selected' : ''}>Semua Kategori</option>
            ${allCats.map(c => `<option value="${esc(c)}" ${_saasFinFilters.category === c ? 'selected' : ''}>${esc(c)}</option>`).join('')}
          </select>
          <input id="sfSearchInp" class="input" style="max-width:210px;" value="${esc(_saasFinFilters.q)}" placeholder="🔍 Cari tenant / invoice / VPS..." onkeydown="if(event.key==='Enter')Views.applySaasFinanceFilters()">
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.applySaasFinanceFilters()">Filter</button>
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetSaasFinanceFilters()">Reset</button>
        </div>

        <div class="grid-2" style="gap:14px;align-items:start;">
          <div class="card" style="padding:14px 16px;background:var(--bg-elevated);margin:0;">
            <b style="font-size:13.5px;">📈 Arus Kas Bisnis Sewa SaaS Tahun ${esc(fd.filters?.year || curYr)}</b>
            ${renderSaasFinSvg(fSeries)}
          </div>
          <div class="card" style="padding:14px 16px;background:var(--bg-elevated);margin:0;">
            <b style="font-size:13.5px;">📊 Sumber Pendapatan per Paket &amp; Biaya Operasional</b>
            <div style="font-size:12px;margin-top:8px;">
              <div style="font-weight:700;color:var(--emerald);margin-bottom:4px;">Pendapatan Lunas per Paket:</div>
              ${planBr.length ? planBr.map(pr => `
                <div style="display:flex;justify-content:space-between;padding:4px 0;border-bottom:1px dashed var(--border);">
                  <span>${esc(pr.plan_name)} (${pr.inv_cnt} trx)</span>
                  <b class="mono" style="color:var(--emerald);">${fmtRp(pr.total_amt)}</b>
                </div>
              `).join('') : '<div class="text-muted" style="font-size:11.5px;margin-bottom:6px;">Belum ada pelunasan invoice di periode ini.</div>'}
              <div style="font-weight:700;color:var(--rose);margin:10px 0 4px;">Rincian Biaya Operasional SaaS:</div>
              ${outBr.length ? outBr.map(ob => `
                <div style="display:flex;justify-content:space-between;padding:4px 0;border-bottom:1px dashed var(--border);">
                  <span>${esc(ob.category)} (${ob.pct}%)</span>
                  <b class="mono" style="color:var(--rose);">-${fmtRp(ob.amount)}</b>
                </div>
              `).join('') : '<div class="text-muted" style="font-size:11.5px;">Belum ada pengeluaran operasional dicatat. Klik "- Catat Biaya VPS / Ops" untuk mencatat.</div>'}
            </div>
          </div>
        </div>

        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>TANGGAL &amp; NO. ENTRI</th>
                <th>KATEGORI &amp; URAIAN</th>
                <th>METODE &amp; REF</th>
                <th class="text-right">MASUK (+)</th>
                <th class="text-right">KELUAR (-)</th>
                <th class="text-right">SALDO BERJALAN</th>
                <th class="text-right">AKSI</th>
              </tr>
            </thead>
            <tbody>
              ${fLedger.length ? fLedger.map(r => {
                const isIn = r.direction === 'in';
                return `
                <tr>
                  <td><div class="mono" style="font-weight:700;font-size:11.5px;">${esc(r.tx_date)}</div><div class="mono text-muted" style="font-size:10.5px;">${esc(r.entry_no)}</div></td>
                  <td><span class="badge ${isIn ? 'badge-success' : 'badge-danger'}" style="font-size:10px;padding:1px 6px;">${esc(r.category)}</span><div style="font-weight:700;font-size:12.5px;margin-top:2px;">${esc(r.title)}</div>${r.notes ? `<div class="text-muted" style="font-size:11px;">${esc(r.notes)}</div>` : ''}</td>
                  <td style="font-size:11.5px;"><div>${esc(r.method)}</div><div class="mono text-muted" style="font-size:10.5px;">${esc(r.reference_no || '')}</div></td>
                  <td class="text-right mono" style="font-weight:700;color:var(--emerald);">${isIn ? '+' + fmtRp(r.amount) : '-'}</td>
                  <td class="text-right mono" style="font-weight:700;color:var(--rose);">${!isIn ? '-' + fmtRp(r.amount) : '-'}</td>
                  <td class="text-right mono" style="font-weight:800;">${fmtRp(r.running_balance)}</td>
                  <td class="text-right">${r.invoice_id ? '<span class="badge badge-muted" style="font-size:10px;">Auto Inv</span>' : `<button type="button" class="btn btn-danger btn-sm" onclick="Views.voidSaasFinanceEntry(${r.id}, '${escJs(r.entry_no)}')">Void</button>`}</td>
                </tr>`;
              }).join('') : '<tr><td colspan="7" class="text-center text-muted" style="padding:26px;">Belum ada mutasi keuangan SaaS pada filter ini.</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>
    `;
  } else {
    tabBody = `
      ${Number(st.pending_verify_count || 0) > 0 ? `
        <div style="padding:10px 14px;border-radius:12px;border:1px solid rgba(245,158,11,0.45);background:rgba(245,158,11,0.08);margin-bottom:12px;font-size:12.5px;">
          ⏳ Terdapat <b>${st.pending_verify_count} konfirmasi transfer manual</b> dari penyewa menunggu validasi Anda untuk mengaktifkan / meng-upgrade paketnya.
        </div>
      ` : ''}
      <div class="toolbar" style="margin-bottom:12px;">
        <div class="text-secondary">Tagihan sewa &amp; perubahan paket penyewa ISP. Menandai lunas otomatis mengganti paket, memperpanjang masa aktif &amp; membuka blokir tenant.</div>
        <button type="button" class="btn btn-primary btn-sm" onclick="Views.openSaasInvoiceModal()">+ Terbitkan Tagihan Sewa</button>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>NO. INVOICE</th><th>ISP PENYEWA</th><th>PAKET &amp; AKSI</th><th>NOMINAL</th><th>JATUH TEMPO</th><th>STATUS</th><th class="text-right">AKSI</th></tr></thead>
          <tbody>
            ${invoices.length ? invoices.map(i => `
              <tr>
                <td class="mono" style="font-weight:700;color:var(--accent);">${esc(i.invoice_no)}</td>
                <td><b>${esc(i.company_name || '-')}</b><div class="mono text-muted" style="font-size:11px;">${esc(i.tenant_slug || '')}</div></td>
                <td>
                  <b>${esc(i.plan_name || '-')}</b>
                  <span class="badge badge-muted" style="font-size:10px;padding:1px 6px;">${esc((i.change_type || 'renew').toUpperCase())}</span>
                  <div class="text-muted" style="font-size:11px;">${esc(i.notes || i.period)}</div>
                </td>
                <td class="mono" style="font-weight:800;">${fmtRp(i.amount)}</td>
                <td class="mono" style="font-size:11.5px;">${esc(i.due_date || '-')}</td>
                <td>
                  ${i.status === 'pending_verification'
                    ? `<span class="badge badge-gold">⏳ Verifikasi Transfer</span><div class="text-muted" style="font-size:10.5px;">${esc(i.sender_name || '')}</div>`
                    : statusBadge(i.status)}
                </td>
                <td class="text-right" style="white-space:nowrap;">
                  ${i.status === 'pending_verification' ? `
                    <button type="button" class="btn btn-gold btn-sm" onclick="Views.openSaasProofReviewModal(${i.id})">🔎 Detail</button>
                    <button type="button" class="btn btn-emerald btn-sm" onclick="Views.paySaasInvoice(${i.id})">✓ Setujui</button>
                  ` : (i.status === 'unpaid' ? `
                    <button type="button" class="btn btn-emerald btn-sm" onclick="Views.paySaasInvoice(${i.id})">✓ Lunas &amp; Aktifkan</button>
                    <button type="button" class="btn btn-danger btn-sm" onclick="Views.cancelSaasInvoice(${i.id})">Batal</button>
                  ` : `<span class="text-muted" style="font-size:11.5px;">${i.paid_at ? 'Lunas ' + esc(i.paid_at.slice(0, 10)) : esc(i.status)}</span>`)}
                </td>
              </tr>
            `).join('') : `<tr><td colspan="7" class="text-center text-muted" style="padding:30px;">Belum ada tagihan sewa SaaS.</td></tr>`}
          </tbody>
        </table>
      </div>
    `;
  }

  el.innerHTML = `
    <div class="saas-hero-banner">
      <div style="position:relative;z-index:1;">
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px;flex-wrap:wrap;">
          <span class="saas-hero-pill">💼 EXRADIUS SAAS CLOUD PLATFORM</span>
          <span class="saas-hero-chip mono">Isolasi DB-per-Tenant</span>
          <span class="saas-hero-chip mono">Dedicated RADIUS &amp; VPN</span>
        </div>
        <div style="font-size:16.5px;font-weight:800;letter-spacing:-0.01em;margin-bottom:3px;">Pusat Kendali Bisnis Penyewaan Billing ISP &amp; EXRadius</div>
        <div style="font-size:12.5px;color:#cbd5e1;">Kelola penyewa ISP, batas Router/Storage/Online, penagihan otomatis &amp; portal registrasi instan dalam satu panel.</div>
      </div>
      <div style="position:relative;z-index:1;display:flex;gap:8px;flex-wrap:wrap;">
        <a class="btn btn-gold btn-sm" href="saas.php" target="_blank" style="font-weight:700;">🌐 Portal Daftar Sewa (saas.php) ↗</a>
        <button type="button" class="btn btn-primary btn-sm" onclick="Views.openSaasTenantModal()" style="font-weight:700;box-shadow:0 4px 14px rgba(56,189,248,0.28);">+ Provision Penyewa Baru</button>
      </div>
    </div>

    <div class="saas-kpi-strip">
      <div class="saas-kpi-card" style="--kpi-tone:#38bdf8;">
        <div class="saas-kpi-top">
          <div class="kpi-label">Total ISP Penyewa</div>
          <span class="saas-kpi-icon">🏢</span>
        </div>
        <div class="kpi-value mono" style="margin-top:6px;">${st.total_tenants || 0}</div>
        <div class="kpi-meta">Database &amp; EXRadius terisolasi</div>
      </div>
      <div class="saas-kpi-card" style="--kpi-tone:#10b981;">
        <div class="saas-kpi-top">
          <div class="kpi-label">Aktif &amp; Masa Trial</div>
          <span class="saas-kpi-icon">✅</span>
        </div>
        <div class="kpi-value mono" style="color:var(--emerald);margin-top:6px;">${(st.active_tenants || 0) + (st.trial_tenants || 0)}</div>
        <div class="kpi-meta">${st.active_tenants || 0} Berbayar • ${st.trial_tenants || 0} Trial</div>
      </div>
      <div class="saas-kpi-card" style="--kpi-tone:#f43f5e;">
        <div class="saas-kpi-top">
          <div class="kpi-label">Suspended / Expired</div>
          <span class="saas-kpi-icon">🔒</span>
        </div>
        <div class="kpi-value mono" style="color:${Number(st.suspended_tenants || 0) > 0 ? 'var(--rose)' : 'var(--text-primary)'};margin-top:6px;">${st.suspended_tenants || 0}</div>
        <div class="kpi-meta">Akses terkunci otomatis</div>
      </div>
      <div class="saas-kpi-card" style="--kpi-tone:#6366f1;">
        <div class="saas-kpi-top">
          <div class="kpi-label">Estimasi MRR Sewa</div>
          <span class="saas-kpi-icon">💎</span>
        </div>
        <div class="kpi-value mono" style="color:var(--accent);margin-top:6px;">${fmtRp(st.mrr_amount || 0)}</div>
        <div class="kpi-meta">Masuk bln ini: <b>${fmtRp(st.paid_this_month || 0)}</b></div>
      </div>
    </div>

    ${Number(st.pending_registrations || 0) > 0 ? `
      <div style="padding:11px 14px;border-radius:12px;border:1px solid rgba(249,115,22,0.45);background:rgba(249,115,22,0.09);margin-bottom:14px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
        <div style="font-size:12.5px;"><b>📝 Ada ${st.pending_registrations} pengajuan pendaftaran ISP baru</b> menunggu persetujuan Admin Owner agar pendaftar bisa lanjut otomatis ke form aktivasi database.</div>
        <button type="button" class="btn btn-primary btn-sm" onclick="Views.switchSaasTab('registrations')">Buka Antrean Daftar →</button>
      </div>
    ` : ''}

    <div class="card">
      <div class="saas-nav-bar">
        ${tabBtn('tenants', `🏢 Daftar Penyewa (${tenants.length})`)}
        ${tabBtn('registrations', `📝 Antrean Daftar (${registrations.length})${Number(st.pending_registrations || 0) > 0 ? ` <span style="margin-left:4px;padding:1px 6px;border-radius:99px;background:#f97316;color:#fff;font-size:10px;font-weight:900;">${st.pending_registrations}</span>` : ''}`)}
        ${tabBtn('plans', `📦 Paket Sewa (${plans.length})`)}
        ${tabBtn('invoices', `🧾 Tagihan Sewa (${invoices.length})`)}
        ${tabBtn('billing_cycle', `⏳ Siklus Tagih`)}
        ${tabBtn('payment_gateway', `💳 Payment Gateway`)}
        ${tabBtn('finance', `💰 Keuangan Sewa`)}
        ${tabBtn('domain', `🌐 Domain &amp; Subdomain`)}
        ${tabBtn('calculator', `🧮 Kalkulator Margin`)}
      </div>
      ${tabBody}
    </div>
  `;

  const sInp = document.getElementById('saasSearchInp');
  if (sInp) {
    if (keepSearchFocus) {
      sInp.focus();
      const len = sInp.value.length;
      sInp.setSelectionRange(len, len);
    }
    sInp.addEventListener('input', (e) => {
      _saasSearch = e.target.value;
      saas_manager(el, null, true);
    });
  }
  document.getElementById('saasStatusSel')?.addEventListener('change', (e) => {
    _saasStatusFilter = e.target.value;
    saas_manager(el);
  });
  document.getElementById('saasRegFilterSel')?.addEventListener('change', (e) => {
    _saasRegFilter = e.target.value;
    saas_manager(el);
  });

  if (_saasTab === 'calculator') {
    wireSaasCalculator(el, plans, tenants, calcCfg.extra_expenses || []);
  } else if (_saasTab === 'domain') {
    wireSaasDomainForm();
  } else if (_saasTab === 'billing_cycle') {
    wireSaasBillingCycleForm(el);
  } else if (_saasTab === 'payment_gateway') {
    wireSaasPaymentGatewayForm(el);
  }
}

function wireSaasBillingCycleForm(hostEl) {
  const modeSel = document.getElementById('bcModeSel');
  const issueWrap = document.getElementById('bcFixedIssueWrap');
  const dueWrap = document.getElementById('bcFixedDueWrap');
  const toggleFixed = () => {
    const show = (modeSel?.value || 'anniversary') === 'fixed_date';
    if (issueWrap) issueWrap.style.display = show ? '' : 'none';
    if (dueWrap) dueWrap.style.display = show ? '' : 'none';
  };
  modeSel?.addEventListener('change', toggleFixed);

  const issueBeforeInp = document.getElementById('bcIssueBeforeInp');
  const graceInp = document.getElementById('bcGraceInp');
  issueBeforeInp?.addEventListener('input', () => {
    const p = document.getElementById('bcPrevIssue');
    if (p) p.textContent = issueBeforeInp.value || '7';
  });
  graceInp?.addEventListener('input', () => {
    const p = document.getElementById('bcPrevGrace');
    if (p) p.textContent = graceInp.value || '3';
  });

  document.getElementById('saasBillingCycleForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const fd = Object.fromEntries(new FormData(e.target).entries());
      fd.auto_generate_invoices = document.getElementById('bcAutoGenChk')?.checked ? 1 : 0;
      fd.override_plan_trial = document.getElementById('bcOverrideTrialChk')?.checked ? 1 : 0;
      fd.auto_suspend_overdue = document.getElementById('bcAutoSuspendChk')?.checked ? 1 : 0;
      fd.late_fee_enabled = document.getElementById('bcLateFeeChk')?.checked ? 1 : 0;
      fd.allow_prorata_upgrade = document.getElementById('bcProrataChk')?.checked ? 1 : 0;
      fd.allow_direct_downgrade = document.getElementById('bcDirectDownChk')?.checked ? 1 : 0;
      fd.send_wa_reminder = document.getElementById('bcWaRemChk')?.checked ? 1 : 0;
      const res = await api('saas_billing_cycle_save', { method: 'POST', body: fd });
      _saasCache.billing_cycle_config = res.data || {};
      toast(res.message || 'Siklus penagihan penyewa disimpan.', 'success');
      saas_manager(hostEl);
    } catch (err) { toast(err.message, 'error'); }
  });

  document.getElementById('btnRunSaasCycleNow')?.addEventListener('click', async () => {
    const btn = document.getElementById('btnRunSaasCycleNow');
    const outBox = document.getElementById('saasCycleRunBox');
    if (btn) btn.disabled = true;
    try {
      const res = await api('saas_billing_cycle_run', { method: 'POST', body: {} });
      const d = res.data || {};
      toast(res.message || 'Siklus tagih dijalankan.', 'success');
      if (outBox) {
        const listHtml = (d.details || []).length
          ? `<ul style="margin:6px 0 0;padding-left:18px;">${d.details.map(x => `<li>${esc(x)}</li>`).join('')}</ul>`
          : '<div class="text-muted" style="margin-top:4px;">Semua penyewa aktif sudah memiliki tagihan atau belum memasuki ambang terbit / auto-suspend.</div>';
        outBox.style.display = 'block';
        outBox.innerHTML = `<div style="font-weight:800;color:var(--emerald);">✅ Hasil Eksekusi (${esc(d.run_at || '')}): <b>${d.invoices_generated || 0} Invoice Terbit</b> • <b>${d.late_fees_applied || 0} Denda</b> • <b>${d.tenants_suspended || 0} Auto-Suspend</b></div>${listHtml}`;
      }
      const ovRes = await api('saas_overview');
      if (ovRes?.data) _saasCache = ovRes.data;
    } catch (err) {
      toast(err.message, 'error');
    } finally {
      if (btn) btn.disabled = false;
    }
  });
}

function wireSaasPaymentGatewayForm(hostEl) {
  const pgMerchInp = document.getElementById('pgMerchantInp');
  const pgApiInp = document.getElementById('pgApiKeyInp');
  const pgPrivInp = document.getElementById('pgPrivKeyInp');
  const expectedMerch = String(_saasCache?.payment_gateway_config?.pg_merchant_code || '');
  const curLoginUser = String(state?.user?.username || '').trim();
  if (typeof window !== 'undefined' && window.setTimeout) {
    window.setTimeout(() => {
      if (pgMerchInp && pgMerchInp.value !== expectedMerch && curLoginUser && pgMerchInp.value === curLoginUser) {
        pgMerchInp.value = expectedMerch;
      }
      if (pgApiInp && pgApiInp.value && document.activeElement !== pgApiInp) pgApiInp.value = '';
      if (pgPrivInp && pgPrivInp.value && document.activeElement !== pgPrivInp) pgPrivInp.value = '';
    }, 80);
  }

  const provSel = document.getElementById('pgProvSel');
  const webhookInp = document.getElementById('pgWebhookUrlInp');
  provSel?.addEventListener('change', () => {
    if (webhookInp) {
      const base = `${window.location.origin}${window.location.pathname.replace(/index\.php$/i, '')}api.php?action=saas_pg_webhook&provider=${encodeURIComponent(provSel.value)}`;
      webhookInp.value = base;
    }
  });

  const banksWrap = document.getElementById('pgBankRowsWrap');
  const wireBankDeletes = () => {
    banksWrap?.querySelectorAll('.pg-b-del').forEach(btn => {
      btn.onclick = () => btn.closest('.pg-bank-row')?.remove();
    });
  };
  wireBankDeletes();

  document.getElementById('btnAddSaasBankRow')?.addEventListener('click', () => {
    if (!banksWrap) return;
    const row = document.createElement('div');
    row.className = 'pg-bank-row';
    row.style.cssText = 'display:grid;grid-template-columns:105px 1fr 1fr auto auto;gap:6px;align-items:center;background:var(--bg-card);border:1px solid var(--border);padding:8px;border-radius:10px;';
    row.innerHTML = `
      <input class="input mono pg-b-bank" placeholder="MANDIRI/BRI">
      <input class="input mono pg-b-accno" placeholder="No. Rekening">
      <input class="input pg-b-accname" placeholder="Atas Nama">
      <label style="display:flex;align-items:center;gap:4px;font-size:11px;cursor:pointer;" title="Aktifkan rekening"><input type="checkbox" class="pg-b-active" checked style="width:auto;">Aktif</label>
      <button type="button" class="btn btn-danger btn-sm pg-b-del" style="padding:4px 8px;">✕</button>`;
    banksWrap.appendChild(row);
    wireBankDeletes();
  });

  const gatherPgForm = () => {
    const form = document.getElementById('saasPgConfigForm');
    const fd = Object.fromEntries(new FormData(form).entries());
    fd.pg_enabled = document.getElementById('pgEnabledChk')?.checked ? 1 : 0;
    fd.manual_transfer_enabled = document.getElementById('pgManualEnabledChk')?.checked ? 1 : 0;
    fd.auto_approve_pg = document.getElementById('pgAutoApproveChk')?.checked ? 1 : 0;

    fd.channels = Array.from(document.querySelectorAll('#saasPgConfigForm .pg-ch-row')).map(tr => ({
      code: tr.getAttribute('data-code'),
      name: tr.querySelector('.pg-ch-name')?.value || '',
      fee_flat: Number(tr.querySelector('.pg-ch-flat')?.value || 0),
      fee_percent: Number(tr.querySelector('.pg-ch-pct')?.value || 0),
      is_active: tr.querySelector('.pg-ch-active')?.checked ? 1 : 0,
    }));

    fd.manual_banks = Array.from(document.querySelectorAll('#pgBankRowsWrap .pg-bank-row')).map(r => ({
      bank_name: r.querySelector('.pg-b-bank')?.value || '',
      account_no: r.querySelector('.pg-b-accno')?.value || '',
      account_name: r.querySelector('.pg-b-accname')?.value || '',
      is_active: r.querySelector('.pg-b-active')?.checked ? 1 : 0,
    })).filter(b => b.bank_name.trim() !== '' || b.account_no.trim() !== '');

    return fd;
  };

  document.getElementById('btnTestSaasPg')?.addEventListener('click', async () => {
    const box = document.getElementById('pgTestResultBox');
    if (box) {
      box.style.display = 'block';
      box.style.background = 'var(--bg-card)';
      box.style.border = '1px solid var(--border)';
      box.textContent = '⏳ Memeriksa konfigurasi Payment Gateway & metode pembayaran...';
    }
    try {
      const res = await api('saas_pg_test', { method: 'POST', body: gatherPgForm() });
      const d = res.data || {};
      if (box) {
        box.style.background = d.ok ? 'rgba(16,185,129,0.1)' : 'rgba(245,158,11,0.12)';
        box.style.border = d.ok ? '1px solid rgba(16,185,129,0.4)' : '1px solid rgba(245,158,11,0.4)';
        box.style.color = d.ok ? 'var(--emerald)' : 'var(--gold)';
        box.textContent = (d.ok ? '✅ ' : '⚠ ') + (d.message || res.message);
      }
    } catch (err) {
      if (box) {
        box.style.background = 'rgba(239,68,68,0.1)';
        box.style.border = '1px solid rgba(239,68,68,0.4)';
        box.style.color = 'var(--rose)';
        box.textContent = '✕ ' + err.message;
      }
    }
  });

  document.getElementById('saasPgConfigForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('saas_pg_save', { method: 'POST', body: gatherPgForm() });
      _saasCache.payment_gateway_config = res.data || {};
      toast(res.message || 'Pengaturan Payment Gateway tersimpan.', 'success');
      saas_manager(hostEl);
    } catch (err) { toast(err.message, 'error'); }
  });
}

function wireSaasDomainForm() {
  const modeSel = document.getElementById('domModeSel');
  const recSel = document.getElementById('domRecTypeSel');
  const cfBlock = document.getElementById('domCfBlock');
  const whBlock = document.getElementById('domWhBlock');
  const recWrap = document.getElementById('domRecTypeWrap');
  const cnameWrap = document.getElementById('domCnameWrap');

  const refreshVis = () => {
    const m = modeSel?.value || 'wildcard';
    const rt = recSel?.value || 'A';
    if (cfBlock) cfBlock.style.display = m === 'cloudflare' ? '' : 'none';
    if (whBlock) whBlock.style.display = m === 'webhook' ? '' : 'none';
    if (recWrap) recWrap.style.display = m === 'wildcard' ? 'none' : '';
    if (cnameWrap) cnameWrap.style.display = (m !== 'wildcard' && rt === 'CNAME') ? '' : 'none';
  };
  modeSel?.addEventListener('change', refreshVis);
  recSel?.addEventListener('change', refreshVis);

  const rootInp = document.getElementById('domRootInp');
  const ipInp = document.getElementById('domIpInp');
  const expectedIp = /^(?:\d{1,3}\.){3}\d{1,3}$|^[0-9a-f:]+$/i.test(String(_saasCache?.domain_config?.vps_ip || '').trim())
    ? String(_saasCache.domain_config.vps_ip).trim()
    : '';
  if (typeof window !== 'undefined' && window.setTimeout) {
    window.setTimeout(() => {
      if (ipInp && document.activeElement !== ipInp) {
        const val = ipInp.value.trim();
        if (val !== '' && !/^(?:\d{1,3}\.){3}\d{1,3}$|^[0-9a-f:]+$/i.test(val)) {
          ipInp.value = expectedIp;
          const i1 = document.getElementById('guideIp1');
          const i2 = document.getElementById('guideIp2');
          if (i1) i1.textContent = expectedIp || 'IP_VPS_ANDA';
          if (i2) i2.textContent = expectedIp || 'IP_VPS_ANDA';
        }
      }
    }, 80);
  }
  rootInp?.addEventListener('input', () => {
    const d = (rootInp.value || '').trim() || 'domainanda.com';
    const g1 = document.getElementById('guideDom1');
    const g2 = document.getElementById('guideDom2');
    if (g1) g1.textContent = d;
    if (g2) g2.textContent = d;
  });
  ipInp?.addEventListener('input', () => {
    const ip = (ipInp.value || '').trim() || 'IP_VPS_ANDA';
    const i1 = document.getElementById('guideIp1');
    const i2 = document.getElementById('guideIp2');
    if (i1) i1.textContent = ip;
    if (i2) i2.textContent = ip;
  });

  const gatherDomForm = () => {
    const form = document.getElementById('saasDomainForm');
    const fd = Object.fromEntries(new FormData(form).entries());
    fd.cf_proxied = document.getElementById('domCfProxy')?.checked ? 1 : 0;
    fd.auto_delete_dns = document.getElementById('domAutoDel')?.checked ? 1 : 0;
    return fd;
  };

  document.getElementById('btnDomTest')?.addEventListener('click', async () => {
    const resBox = document.getElementById('domTestResult');
    if (resBox) {
      resBox.style.display = 'block';
      resBox.style.background = 'var(--bg-card)';
      resBox.style.border = '1px solid var(--border)';
      resBox.textContent = '⏳ Memeriksa konfigurasi domain / API...';
    }
    try {
      const res = await api('saas_domain_test', { method: 'POST', body: gatherDomForm() });
      const d = res.data || {};
      if (resBox) {
        resBox.style.background = d.ok ? 'rgba(16,185,129,0.1)' : 'rgba(245,158,11,0.12)';
        resBox.style.border = d.ok ? '1px solid rgba(16,185,129,0.4)' : '1px solid rgba(245,158,11,0.4)';
        resBox.style.color = d.ok ? 'var(--emerald)' : 'var(--gold)';
        resBox.textContent = (d.ok ? '✅ ' : '⚠ ') + (d.message || res.message);
      }
    } catch (err) {
      if (resBox) {
        resBox.style.background = 'rgba(239,68,68,0.1)';
        resBox.style.border = '1px solid rgba(239,68,68,0.4)';
        resBox.style.color = 'var(--rose)';
        resBox.textContent = '✕ ' + err.message;
      }
    }
  });

  document.getElementById('saasDomainForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('saas_domain_save', { method: 'POST', body: gatherDomForm() });
      _saasCache.domain_config = res.data || {};
      toast(res.message || 'Pengaturan domain tersimpan.', 'success');
      navigate('saas_manager');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function syncSaasTenantDns(id) {
  try {
    const res = await api('saas_tenant_dns_sync', { params: { id } });
    toast(res.message || 'DNS subdomain disinkronkan.', (res.data?.dns_status === 'failed') ? 'warning' : 'success');
    navigate('saas_manager');
  } catch (err) { toast(err.message, 'error'); }
}

function setTenantCycle(cycle) {
  _tenantCycle = cycle === 'yearly' ? 'yearly' : 'monthly';
  navigate('saas_manager');
}

async function requestTenantPlanSwitch(planId, cycle = 'monthly', billingMode = 'full', applyDirect = false) {
  const msg = applyDirect
    ? 'Terapkan Downgrade langsung ke paket ini untuk sisa masa aktif Anda sekarang?'
    : (billingMode === 'prorata'
      ? 'Buat tagihan Upgrade Pro-Rata untuk sisa masa aktif Anda?'
      : 'Buat tagihan paket ini dan lanjut pilih pembayaran (Payment Gateway / Transfer Manual)?');
  if (!confirm(msg)) return;
  try {
    const res = await api('saas_tenant_plan_change', {
      method: 'POST',
      body: { plan_id: planId, cycle, billing_mode: billingMode, apply_direct: applyDirect ? 1 : 0 },
    });
    const d = res.data || {};
    toast(res.message || 'Permintaan perubahan paket diproses.', 'success');
    if (d.applied_immediately) {
      window.location.reload();
      return;
    }
    await navigate('saas_manager');
    if (d.invoice?.id) {
      openTenantPayModal(d.invoice.id, 'pg');
    }
  } catch (err) { toast(err.message, 'error'); }
}

async function openTenantPayModal(invId, initTab = 'pg') {
  let sub = _tenantSubCache || {};
  let inv = (sub.invoices || []).find(x => Number(x.id) === Number(invId));
  if (!inv || !sub.payment_options) {
    try {
      const fresh = await api('saas_subscription_status');
      sub = fresh?.data || {};
      _tenantSubCache = sub;
      inv = (sub.invoices || []).find(x => Number(x.id) === Number(invId));
    } catch (_) {}
  }
  if (!inv) {
    toast('Data tagihan tidak ditemukan.', 'error');
    return;
  }
  const opts = sub.payment_options || {};
  const channels = opts.channels || [];
  const banks = opts.banks || [];
  const bankAccounts = opts.bank_accounts || [];
  const pgEnabled = Boolean(opts.pg_enabled && channels.length);
  const manualEnabled = Boolean(opts.manual_transfer_enabled && banks.length);
  let activePayTab = (initTab === 'manual' && manualEnabled) || !pgEnabled ? 'manual' : 'pg';
  if (!pgEnabled && !manualEnabled) {
    toast('Belum ada metode pembayaran SaaS yang diaktifkan oleh Owner. Hubungi Owner platform.', 'error');
    return;
  }
  const feeOwner = opts.pg_fee_bearer === 'owner';

  openModal(`Pembayaran Tagihan SaaS — ${esc(inv.invoice_no)}`, `
    <div style="margin-bottom:12px;padding:12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
      <div>
        <div style="font-weight:800;font-size:13.5px;">${esc(inv.plan_name || '-')} (${esc((inv.change_type || 'renew').toUpperCase())})</div>
        <div class="text-muted" style="font-size:11.5px;">${esc(inv.notes || '')}</div>
      </div>
      <div class="mono" style="font-size:18px;font-weight:800;color:var(--accent);">${fmtRp(inv.amount)}</div>
    </div>

    <div class="segmented-tabs" style="margin-bottom:14px;">
      ${pgEnabled ? `<button type="button" class="segmented-tab ${activePayTab === 'pg' ? 'active' : ''}" id="tpTabPg">💳 Payment Gateway (Auto-Aktif)</button>` : ''}
      ${manualEnabled ? `<button type="button" class="segmented-tab ${activePayTab === 'manual' ? 'active' : ''}" id="tpTabMan">🏦 Transfer Manual</button>` : ''}
    </div>

    <!-- PANEL PAYMENT GATEWAY -->
    <div id="tpPanelPg" style="${(pgEnabled && activePayTab === 'pg') ? '' : 'display:none;'}">
      <div class="form-group" style="margin-bottom:10px;">
        <label class="form-label">Pilih Metode Payment Gateway (${esc((opts.pg_provider || 'tripay').toUpperCase())} • ${esc((opts.pg_mode || 'sandbox').toUpperCase())})</label>
        <select id="tpPgChannel" class="input">
          ${channels.map(ch => {
            const feeAmt = Math.round(Number(ch.fee_flat || 0) + (Number(inv.amount || 0) * Number(ch.fee_percent || 0) / 100));
            const feeTxt = feeOwner ? 'Bebas Biaya Admin (Ditanggung Owner)' : `Biaya Admin ~${fmtRp(feeAmt)}`;
            return `<option value="${esc(ch.code)}" ${inv.pg_channel === ch.code ? 'selected' : ''}>${esc(ch.name)} (${feeTxt})</option>`;
          }).join('')}
        </select>
      </div>
      <button type="button" class="btn btn-primary" id="btnTpCreatePg" style="width:100%;">⚡ Buat Kode Bayar / QRIS / Virtual Account</button>

      <div id="tpPgBox" style="margin-top:12px;${inv.pg_reference ? '' : 'display:none;'}padding:12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);">
        <div style="font-size:11.5px;color:var(--text-muted);">Referensi Transaksi: <b class="mono" id="tpPgRef">${esc(inv.pg_reference || '')}</b></div>
        <div style="margin:8px 0;font-size:12px;">Kode Bayar / Nomor VA / String QRIS:</div>
        <div style="display:flex;gap:8px;align-items:center;">
          <input id="tpPgCode" class="input mono" readonly value="${esc(inv.pg_pay_code || '')}">
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.copyCode('tpPgCode')">📋 Salin</button>
        </div>
        ${(opts.pg_mode || 'sandbox') === 'sandbox' ? `
          <button type="button" class="btn btn-emerald" id="btnTpSimPaid" style="width:100%;margin-top:10px;">⚡ Simulasi Bayar Lunas (Sandbox → Langsung Aktif)</button>
        ` : `
          <div class="text-muted" style="font-size:11.5px;margin-top:8px;">Setelah Anda membayar melalui QRIS/VA di atas, paket &amp; masa aktif akan terverifikasi otomatis oleh sistem Payment Gateway.</div>
        `}
      </div>
    </div>

    <!-- PANEL TRANSFER MANUAL -->
    <form id="tpFormManual" style="${(manualEnabled && activePayTab === 'manual') ? '' : 'display:none;'}">
      <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12.5px;">
        <div style="font-weight:800;margin-bottom:6px;">🏦 Rekening Tujuan Transfer Resmi Owner SaaS:</div>
        ${bankAccounts.length
          ? bankAccounts.map(b => `<div class="mono" style="font-weight:700;color:var(--accent);margin-bottom:2px;">• ${esc(b.bank_name)}: <b>${esc(b.account_no)}</b> ${b.account_name ? `a.n ${esc(b.account_name)}` : ''}</div>`).join('')
          : banks.map(b => `<div class="mono" style="font-weight:700;color:var(--accent);">• ${esc(b)}</div>`).join('')
        }
      </div>
      <div class="form-grid" style="gap:10px;">
        <div class="form-group">
          <label class="form-label">Transfer ke Bank Tujuan *</label>
          <select class="input" name="transfer_bank" required>
            ${banks.map(b => `<option value="${esc(b)}">${esc(b)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Nama Pengirim Rekening *</label>
          <input class="input" name="sender_name" required value="${esc(inv.sender_name || '')}" placeholder="Nama pemilik rekening pengirim">
        </div>
        <div class="form-group">
          <label class="form-label">No. Referensi / Berita Transfer</label>
          <input class="input mono" name="payment_ref" value="${esc(inv.payment_ref || '')}" placeholder="Opsional (kode mutasi / jam transfer)">
        </div>
        <div class="form-group full">
          <label class="form-label">Catatan Tambahan</label>
          <input class="input" name="notes" value="${esc(inv.notes || '')}" placeholder="Contoh: Transfer dari BCA a.n PT ...">
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Tutup</button>
        <button type="submit" class="btn btn-gold">📤 Kirim Konfirmasi Transfer</button>
      </div>
    </form>
  `, 650);

  const tabPg = document.getElementById('tpTabPg');
  const tabMan = document.getElementById('tpTabMan');
  const panPg = document.getElementById('tpPanelPg');
  const panMan = document.getElementById('tpFormManual');
  tabPg?.addEventListener('click', () => {
    tabPg.classList.add('active'); tabMan?.classList.remove('active');
    if (panPg) panPg.style.display = ''; if (panMan) panMan.style.display = 'none';
  });
  tabMan?.addEventListener('click', () => {
    tabMan.classList.add('active'); tabPg?.classList.remove('active');
    if (panMan) panMan.style.display = ''; if (panPg) panPg.style.display = 'none';
  });

  document.getElementById('btnTpCreatePg')?.addEventListener('click', async () => {
    try {
      const ch = document.getElementById('tpPgChannel')?.value || 'QRIS';
      const res = await api('saas_tenant_pg_create', { method: 'POST', body: { invoice_id: invId, channel: ch } });
      const d = res.data || {};
      const box = document.getElementById('tpPgBox');
      if (box) box.style.display = 'block';
      const refEl = document.getElementById('tpPgRef');
      if (refEl) refEl.textContent = d.pg_reference || '';
      const codeEl = document.getElementById('tpPgCode');
      if (codeEl) codeEl.value = d.pg_pay_code || '';
      toast(res.message || 'Kode bayar Payment Gateway dibuat.', 'success');
    } catch (err) { toast(err.message, 'error'); }
  });

  document.getElementById('btnTpSimPaid')?.addEventListener('click', async () => {
    try {
      const res = await api('saas_tenant_pg_confirm', { method: 'POST', body: { invoice_id: invId } });
      closeModal();
      toast(res.message || 'Pembayaran berhasil! Paket langsung aktif.', 'success');
      window.location.reload();
    } catch (err) { toast(err.message, 'error'); }
  });

  document.getElementById('tpFormManual')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const fd = Object.fromEntries(new FormData(e.target).entries());
      fd.invoice_id = invId;
      const res = await api('saas_tenant_manual_transfer', { method: 'POST', body: fd });
      closeModal();
      toast(res.message || 'Konfirmasi transfer dikirim!', 'success');
      if (typeof window.App?.refreshTenantBillingBanner === 'function') {
        await window.App.refreshTenantBillingBanner();
      }
      navigate('saas_manager');
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openSaasProofReviewModal(invId) {
  const i = (_saasCache.invoices || []).find(x => Number(x.id) === Number(invId));
  if (!i) {
    toast('Tagihan tidak ditemukan.', 'error');
    return;
  }
  openModal(`Validasi Konfirmasi Transfer — ${esc(i.invoice_no)}`, `
    <div style="display:flex;flex-direction:column;gap:12px;">
      <div style="padding:12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12.5px;line-height:1.6;">
        <div><b>ISP Penyewa:</b> ${esc(i.company_name || '-')} (<span class="mono">${esc(i.tenant_slug || '')}</span>)</div>
        <div><b>Target Paket:</b> ${esc(i.plan_name || '-')} • <span class="badge badge-muted">${esc((i.change_type || 'renew').toUpperCase())}</span></div>
        <div><b>Nominal Tagihan:</b> <b class="mono" style="color:var(--accent);">${fmtRp(i.amount)}</b></div>
        <div><b>Pengirim:</b> ${esc(i.sender_name || '-')} → <b>${esc(i.transfer_bank || '-')}</b></div>
        ${i.payment_ref ? `<div><b>No. Ref:</b> <span class="mono">${esc(i.payment_ref)}</span></div>` : ''}
        ${i.notes ? `<div><b>Catatan:</b> ${esc(i.notes)}</div>` : ''}
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;flex-wrap:wrap;">
        <button type="button" class="btn btn-danger btn-sm" onclick="Views.rejectSaasInvoicePrompt(${i.id})">✕ Tolak</button>
        <button type="button" class="btn btn-emerald" onclick="App.closeModal(); Views.paySaasInvoice(${i.id})">✓ Setujui &amp; Aktifkan Paket Penyewa</button>
      </div>
    </div>
  `, 560);
}

async function rejectSaasInvoicePrompt(invId) {
  const reason = prompt('Alasan penolakan bukti transfer (akan dilihat oleh penyewa):', 'Dana belum masuk atau bukti transfer tidak jelas.');
  if (reason === null) return;
  try {
    const res = await api('saas_invoice_reject', { method: 'POST', body: { id: invId, reason } });
    closeModal();
    toast(res.message || 'Bukti transfer ditolak.', 'warning');
    navigate('saas_manager');
  } catch (err) { toast(err.message, 'error'); }
}

function wireSaasCalculator(rootEl, plans, tenants, initExtraExpenses = []) {
  const numVal = (id) => Math.max(0, Number(document.getElementById(id)?.value || 0));
  const setVal = (id, v) => { const x = document.getElementById(id); if (x) x.value = v; };
  let extraExpenses = Array.isArray(initExtraExpenses)
    ? initExtraExpenses.map(e => ({ name: String(e.name || ''), type: String(e.type || 'fixed_monthly'), amount: Math.max(0, Number(e.amount || 0)) }))
    : [];

  const renderExtraExpenses = () => {
    const listEl = document.getElementById('calcExtraExpList');
    if (!listEl) return;
    if (!extraExpenses.length) {
      listEl.innerHTML = '<div class="text-muted" style="font-size:11px;padding:6px 4px;text-align:center;">Belum ada pengeluaran tambahan. Klik tombol di atas bila ada biaya lain.</div>';
      return;
    }
    listEl.innerHTML = extraExpenses.map((ex, idx) => `
      <div class="calc-extra-row" data-idx="${idx}" style="display:grid;grid-template-columns:1.3fr 1fr 1fr auto;gap:6px;align-items:center;padding:6px;border-radius:8px;background:var(--bg-elevated);border:1px solid var(--border);">
        <input class="input calc-ex-name" data-idx="${idx}" value="${esc(ex.name)}" placeholder="Nama pengeluaran" style="font-size:11.5px;padding:5px 7px;">
        <select class="input calc-ex-type" data-idx="${idx}" style="font-size:11px;padding:5px 6px;">
          <option value="fixed_monthly" ${ex.type === 'fixed_monthly' ? 'selected' : ''}>Tetap / Bulan</option>
          <option value="per_tenant" ${ex.type === 'per_tenant' ? 'selected' : ''}>Per Penyewa / Bln</option>
          <option value="one_time" ${ex.type === 'one_time' ? 'selected' : ''}>Sekali Bayar (Awal)</option>
        </select>
        <input class="input mono calc-ex-amt" data-idx="${idx}" type="number" min="0" step="10000" value="${Math.round(Number(ex.amount || 0))}" placeholder="Rp" style="font-size:11.5px;padding:5px 7px;">
        <button type="button" class="btn btn-danger btn-sm calc-ex-del" data-idx="${idx}" style="padding:4px 8px;" title="Hapus baris">✕</button>
      </div>
    `).join('');

    listEl.querySelectorAll('.calc-ex-name').forEach(inp => {
      inp.addEventListener('input', () => {
        const i = Number(inp.getAttribute('data-idx'));
        if (extraExpenses[i]) extraExpenses[i].name = inp.value;
      });
    });
    listEl.querySelectorAll('.calc-ex-type').forEach(sel => {
      sel.addEventListener('change', () => {
        const i = Number(sel.getAttribute('data-idx'));
        if (extraExpenses[i]) extraExpenses[i].type = sel.value;
        recalc();
      });
    });
    listEl.querySelectorAll('.calc-ex-amt').forEach(inp => {
      inp.addEventListener('input', () => {
        const i = Number(inp.getAttribute('data-idx'));
        if (extraExpenses[i]) extraExpenses[i].amount = Math.max(0, Number(inp.value || 0));
        recalc();
      });
    });
    listEl.querySelectorAll('.calc-ex-del').forEach(btn => {
      btn.addEventListener('click', () => {
        const i = Number(btn.getAttribute('data-idx'));
        extraExpenses.splice(i, 1);
        renderExtraExpenses();
        recalc();
      });
    });
  };

  const gatherInput = () => {
    const countsByCode = {};
    const priceByCode = {};
    document.querySelectorAll('.calc-plan-qty').forEach(inp => {
      countsByCode[inp.getAttribute('data-plan-code')] = Math.max(0, Math.round(Number(inp.value || 0)));
    });
    document.querySelectorAll('.calc-plan-price').forEach(inp => {
      priceByCode[inp.getAttribute('data-plan-code')] = Math.max(0, Math.round(Number(inp.value || 0)));
    });
    const baseQr = getSaasQuotaRates();
    const qeBase = document.getElementById('qeRateBase');
    const qeRouter = document.getElementById('qeRateRouter');
    const qePppoe = document.getElementById('qeRatePppoe');
    const qeVoucher = document.getElementById('qeRateVoucher');
    const qeOnline = document.getElementById('qeRateOnline');
    return {
      vps_app_cost: numVal('ciVpsApp'),
      vps_radius_cost: numVal('ciVpsRad'),
      domain_ssl_backup_cost: numVal('ciDomainBackup'),
      capex_setup: numVal('ciCapex'),
      scale_step_tenants: Math.max(1, Math.round(numVal('ciScaleStep') || 21)),
      online_per_scale_node: Math.max(100, Math.round(numVal('ciOnlinePerNode') || 3000)),
      online_concurrency_pct: Math.min(100, Math.max(10, Math.round(numVal('ciOnlineConcPct') || 40))),
      auto_scale_from_vps: Boolean(document.getElementById('ciAutoScaleFromVps')?.checked ?? true),
      scale_step_cost: numVal('ciScaleCost'),
      wa_cost_per_tenant: numVal('ciWaCost'),
      pg_fee_per_invoice: numVal('ciPgFee'),
      support_cost_per_tenant: numVal('ciSupportCost'),
      commission_pct: Math.min(80, numVal('ciCommPct')),
      tax_reserve_pct: Math.min(50, numVal('ciTaxPct')),
      target_margin_pct: Math.min(95, Math.max(5, numVal('ciTargetMargin') || 60)),
      promo_discount_pct: Math.min(90, numVal('ciPromoPct')),
      vps_spec: {
        preset: 'custom',
        cpu_cores: Math.max(1, Math.round(numVal('ciVpsCpu') || 4)),
        ram_gb: Math.max(1, Math.round(numVal('ciVpsRam') || 8)),
        disk_gb: Math.max(20, Math.round(numVal('ciVpsDisk') || 120)),
        bandwidth_tb: Math.max(0, Math.round(numVal('ciVpsBw') || 0)),
      },
      quota_rates: {
        base_fee: qeBase ? Math.max(0, Math.round(Number(qeBase.value || 0))) : baseQr.baseFee,
        per_router: qeRouter ? Math.max(0, Math.round(Number(qeRouter.value || 0))) : baseQr.perRouter,
        per_pppoe: qePppoe ? Math.max(0, Math.round(Number(qePppoe.value || 0))) : baseQr.perPppoe,
        per_voucher: qeVoucher ? Math.max(0, Math.round(Number(qeVoucher.value || 0))) : baseQr.perVoucher,
        per_online: qeOnline ? Math.max(0, Math.round(Number(qeOnline.value || 0))) : baseQr.perOnline,
        per_storage: 0,
      },
      counts_by_code: countsByCode,
      price_by_code: priceByCode,
      extra_expenses: extraExpenses.map(e => ({ name: String(e.name || ''), type: String(e.type || 'fixed_monthly'), amount: Math.max(0, Math.round(Number(e.amount || 0))) })),
    };
  };

  const recalc = () => {
    const c = gatherInput();
    let extraFixedMonthly = 0;
    let extraPerTenantMonthly = 0;
    let extraCapexOneTime = 0;
    (c.extra_expenses || []).forEach(ex => {
      const a = Math.max(0, Number(ex.amount || 0));
      if (ex.type === 'per_tenant') extraPerTenantMonthly += a;
      else if (ex.type === 'one_time') extraCapexOneTime += a;
      else extraFixedMonthly += a;
    });

    const fixedServerOnly = c.vps_app_cost + c.vps_radius_cost + c.domain_ssl_backup_cost;
    const fixedBase = fixedServerOnly + extraFixedMonthly;
    const promoMult = 1 - (c.promo_discount_pct / 100);
    let totalTenants = 0;
    let rawRevenue = 0;
    let totalRoutersSold = 0;
    let totalPppoeSold = 0;
    let totalVouchersSold = 0;
    let totalOnlineSold = 0;
    let totalOnlineWeight = 0;
    let hasUnlimitedTenant = false;

    plans.forEach(p => {
      const code = p.code;
      const qty = c.counts_by_code[code] || 0;
      const pr = c.price_by_code[code] || 0;
      const rowRev = qty * pr * promoMult;
      const rCap = Number(p.max_routers || 0);
      const ppCap = Number(p.max_pppoe || 0);
      const vCap = Number(p.max_vouchers || 0);
      const oCap = Number(p.max_online_users || 0);
      if (qty > 0 && (rCap === 0 || ppCap === 0 || vCap === 0 || oCap === 0)) hasUnlimitedTenant = true;
      totalTenants += qty;
      rawRevenue += rowRev;
      totalRoutersSold += qty * rCap;
      totalPppoeSold += qty * ppCap;
      totalVouchersSold += qty * vCap;
      totalOnlineSold += qty * oCap;
      totalOnlineWeight += qty * (oCap > 0 ? oCap : 8000);
      const cell = document.querySelector(`[data-calc-row-rev="${CSS.escape(code)}"]`);
      if (cell) cell.textContent = fmtRp(rowRev);
    });

    const avgOnlinePerTenant = totalTenants > 0 ? (totalOnlineWeight / totalTenants) : 600;
    const rawConc = Math.round(totalOnlineWeight * (c.online_concurrency_pct / 100));
    const avgConcPerTenant = Math.max(50, Math.round(avgOnlinePerTenant * (c.online_concurrency_pct / 100)));
    const vpsCap = computeSaasVpsCapacity(c.vps_spec, {
      hasDedicatedRadius: c.vps_radius_cost > 0,
      avgConcurrentPerTenant: avgConcPerTenant,
      simTenants: totalTenants,
      simConcurrent: rawConc,
    });
    const effScaleStep = c.auto_scale_from_vps ? vpsCap.safeTenants : c.scale_step_tenants;
    const effOnlinePerNode = c.auto_scale_from_vps ? vpsCap.safeOnline : c.online_per_scale_node;
    const scStepInp = document.getElementById('ciScaleStep');
    const onPerNodeInp = document.getElementById('ciOnlinePerNode');
    if (scStepInp) {
      if (c.auto_scale_from_vps) scStepInp.value = effScaleStep;
      scStepInp.readOnly = c.auto_scale_from_vps;
      scStepInp.style.opacity = c.auto_scale_from_vps ? '0.68' : '1';
    }
    if (onPerNodeInp) {
      if (c.auto_scale_from_vps) onPerNodeInp.value = effOnlinePerNode;
      onPerNodeInp.readOnly = c.auto_scale_from_vps;
      onPerNodeInp.style.opacity = c.auto_scale_from_vps ? '0.68' : '1';
    }

    const scaleInfo = computeSaasScaleNodes(totalTenants, totalOnlineWeight, effScaleStep, effOnlinePerNode, c.online_concurrency_pct);
    const scaleNodes = scaleInfo.nodes;
    const scaleCost = scaleNodes * c.scale_step_cost;
    const infraTotal = fixedBase + scaleCost;
    const baseDirectPerTenant = c.wa_cost_per_tenant + c.pg_fee_per_invoice + c.support_cost_per_tenant;
    const directPerTenant = baseDirectPerTenant + extraPerTenantMonthly;
    const baseDirectVar = totalTenants * baseDirectPerTenant;
    const extraMonthlyTotal = extraFixedMonthly + (totalTenants * extraPerTenantMonthly);
    const pctRatio = (c.commission_pct + c.tax_reserve_pct) / 100;
    const pctCost = rawRevenue * pctRatio;
    const totalOpex = infraTotal + (totalTenants * directPerTenant) + pctCost;
    const netProfit = rawRevenue - totalOpex;
    const marginPct = rawRevenue > 0 ? (netProfit / rawRevenue) * 100 : 0;
    const arpu = totalTenants > 0 ? rawRevenue / totalTenants : 0;
    const unitCost = totalTenants > 0 ? totalOpex / totalTenants : fixedBase;
    const avgPlanPrice = plans.length > 0
      ? (plans.reduce((s, p) => s + Number(c.price_by_code[p.code] ?? p.price_monthly ?? 0), 0) / plans.length) * promoMult
      : 0;
    const bepPrice = totalTenants > 0 ? arpu : avgPlanPrice;
    let bepTenants = 0;
    let bepReachable = false;
    if (bepPrice * (1 - pctRatio) > directPerTenant) {
      for (let n = 1; n <= 500; n++) {
        const revN = n * bepPrice;
        const scN = computeSaasScaleNodes(n, n * avgOnlinePerTenant, effScaleStep, effOnlinePerNode, c.online_concurrency_pct).nodes * c.scale_step_cost;
        const opN = fixedBase + scN + (n * directPerTenant) + (revN * pctRatio);
        if (revN >= opN) {
          bepTenants = n;
          bepReachable = true;
          break;
        }
      }
    }

    // Per-tier HPP, margin badge & Excel summary rows synced directly
    const excelRows = [];
    plans.forEach((p, idx) => {
      const code = p.code;
      const qty = c.counts_by_code[code] || 0;
      const pr = c.price_by_code[code] || 0;
      const effPr = pr * promoMult;
      const w = Number(p.max_online_users || 0) > 0 ? Number(p.max_online_users) : 8000;
      const shareInfra = totalOnlineWeight > 0
        ? (qty > 0 ? (infraTotal * (w / totalOnlineWeight)) : (infraTotal * (w / (totalOnlineWeight + w))))
        : fixedBase;
      const tierPctCost = effPr * pctRatio;
      const tierUnitCost = shareInfra + directPerTenant + tierPctCost;
      const tierUnitNet = effPr - tierUnitCost;
      const tierMargin = effPr > 0 ? (tierUnitNet / effPr) * 100 : -100;
      const mEl = document.querySelector(`[data-calc-row-margin="${CSS.escape(code)}"]`);
      if (mEl) {
        const bCls = tierUnitNet < 0 ? 'badge-danger' : (tierMargin < 50 ? 'badge-warning' : 'badge-success');
        const prefix = tierUnitNet < 0 ? '✕' : (tierMargin < 50 ? '▲' : '✓');
        mEl.innerHTML = `<span class="badge ${bCls} mono" title="Server ${fmtRp(shareInfra)} + Ops ${fmtRp(directPerTenant)} + Komisi/Pajak ${fmtRp(tierPctCost)} = HPP ${fmtRp(tierUnitCost)}">${prefix} ${tierMargin.toFixed(0)}%</span><div class="text-muted" style="font-size:10px;margin-top:2px;">HPP ${fmtRp(tierUnitCost)}</div>`;
      }
      const tierConc = Math.max(50, Math.round(w * (c.online_concurrency_pct / 100)));
      const tierVps = computeSaasVpsCapacity(c.vps_spec, {
        hasDedicatedRadius: c.vps_radius_cost > 0,
        avgConcurrentPerTenant: tierConc,
      });
      excelRows.push({
        no: idx + 1,
        name: p.name,
        code,
        rShort: Number(p.max_routers || 0) === 0 ? '>30' : p.max_routers,
        ppShort: Number(p.max_pppoe || 0) === 0 ? '>5rb' : fmtNumId(p.max_pppoe),
        vShort: Number(p.max_vouchers || 0) === 0 ? '>100rb' : `${Math.round(Number(p.max_vouchers) / 1000)}rb`,
        oShort: Number(p.max_online_users || 0) === 0 ? '>6rb' : fmtNumId(p.max_online_users),
        capPerVps: tierVps.safeTenants,
        capBottleneck: tierVps.bottleneck,
        cpuPerTenant: tierVps.cpuPerTenant,
        ramPerTenantMb: tierVps.ramPerTenantMb,
        diskPerTenantMb: tierVps.diskPerTenantMb,
        isRowOverVps: qty > tierVps.safeTenants,
        unitInfra: shareInfra,
        unitOps: directPerTenant,
        unitPctCost: tierPctCost,
        unitCost: tierUnitCost,
        unitPrice: effPr,
        unitNet: tierUnitNet,
        marginPctRow: tierMargin,
        qty,
        rowCostTotal: qty * tierUnitCost,
        rowRevTotal: qty * effPr,
        rowNetTotal: qty * tierUnitNet,
      });
    });

    const totalVpsNeeded = 1 + scaleNodes;
    const isOverCapacity = scaleNodes > 0 || vpsCap.neededNodes > 1 || vpsCap.cpuUsedPct > 100 || vpsCap.ramUsedPct > 100 || vpsCap.diskUsedPct > 100;
    const overMetrics = [];
    if (vpsCap.cpuUsedPct > 100) overMetrics.push(`CPU ${vpsCap.cpuUsedPct}%`);
    if (vpsCap.ramUsedPct > 100) overMetrics.push(`RAM ${vpsCap.ramUsedPct}%`);
    if (vpsCap.diskUsedPct > 100) overMetrics.push(`Disk ${vpsCap.diskUsedPct}%`);
    if (totalTenants > vpsCap.safeTenants) overMetrics.push(`${totalTenants} penyewa > maks ${vpsCap.safeTenants}/VPS`);
    if (scaleInfo.effConcurrent > vpsCap.safeOnline) overMetrics.push(`${fmtNumId(scaleInfo.effConcurrent)} online > maks ${fmtNumId(vpsCap.safeOnline)}/VPS`);

    const overBannerEl = document.getElementById('calcVpsOverCapBanner');
    if (overBannerEl) {
      if (isOverCapacity) {
        overBannerEl.style.display = 'flex';
        overBannerEl.innerHTML = `
          <div>
            <b style="color:var(--rose);">🚨 PERINGATAN: Beban Melebihi Kapasitas 1× VPS (${vpsCap.cpu} vCPU / ${vpsCap.ram} GB RAM / ${vpsCap.disk} GB NVMe)</b>
            <div style="margin-top:2px;color:var(--text-secondary);">
              Batas terlampaui pada: <b class="mono">${overMetrics.join(' • ') || 'Kapasitas Node'}</b>.
              ${scaleNodes > 0
                ? `Sistem otomatis menghitung kebutuhan <b>${totalVpsNeeded}× VPS</b> (+${scaleNodes} node tambahan = <b>${fmtRp(scaleCost)}/bln</b>), atau Anda dapat menaikkan <b>Spec VPS</b> di Langkah 1.`
                : 'Segera tingkatkan <b>Spec VPS</b> atau kurangi jumlah penyewa per node agar performa tidak melambat.'}
            </div>
          </div>
          <span class="badge badge-danger mono" style="align-self:center;">OVERLOAD • Butuh ${Math.max(totalVpsNeeded, vpsCap.neededNodes)}× VPS</span>
        `;
      } else {
        overBannerEl.style.display = 'none';
        overBannerEl.innerHTML = '';
      }
    }

    const exSpecEl = document.getElementById('calcExcelSpecStrip');
    if (exSpecEl) {
      exSpecEl.textContent = `Spec Aktif: ${vpsCap.cpu} vCPU • ${vpsCap.ram} GB RAM • ${vpsCap.disk} GB NVMe (Pemakaian rata-rata/penyewa: ~${vpsCap.cpuPerTenant.toFixed(2)} vCPU • ${vpsCap.ramPerTenantMb} MB RAM • ${vpsCap.diskPerTenantMb} MB NVMe) → Muat ±${vpsCap.safeTenants} penyewa campuran`;
    }
    const exBody = document.getElementById('calcExcelTbody');
    if (exBody) {
      exBody.innerHTML = excelRows.map(rw => {
        const mCls = rw.unitNet < 0 ? 'badge-danger' : (rw.marginPctRow < 50 ? 'badge-warning' : 'badge-success');
        const netColor = rw.rowNetTotal >= 0 ? 'var(--emerald)' : 'var(--rose)';
        const unitNetColor = rw.unitNet >= 0 ? 'var(--emerald)' : 'var(--rose)';
        const capBadge = rw.isRowOverVps
          ? `<span class="badge badge-danger" title="Qty simulasi (${rw.qty}) melebihi kapasitas 1× VPS (±${rw.capPerVps})">⚠ Over (${rw.qty}/${rw.capPerVps})</span>`
          : `<span class="badge badge-info">±${rw.capPerVps} penyewa</span>`;
        return `
          <tr${rw.isRowOverVps ? ' style="background:rgba(225,29,72,0.06);"' : ''}>
            <td class="mono text-center text-muted">${rw.no}</td>
            <td>
              <b>${esc(rw.name)}</b>
              <div class="mono text-muted" style="font-size:10px;">${rw.rShort} Rtr • ${rw.ppShort} PPP • ${rw.vShort} Vcr • ${rw.oShort} Onl</div>
            </td>
            <td class="text-center mono">
              ${capBadge}
              <div class="text-muted" style="font-size:9.5px;margin-top:2px;">~${rw.cpuPerTenant.toFixed(2)}vCPU • ${rw.ramPerTenantMb}MB RAM • ${rw.diskPerTenantMb}MB</div>
              <div class="text-muted" style="font-size:9px;">Batas: ${esc(rw.capBottleneck)}</div>
            </td>
            <td class="text-right mono text-muted">${fmtRp(rw.unitInfra)}</td>
            <td class="text-right mono text-muted">${fmtRp(rw.unitOps)}</td>
            <td class="text-right mono text-muted">${fmtRp(rw.unitPctCost)}</td>
            <td class="text-right mono" style="font-weight:700;color:var(--gold);">${fmtRp(rw.unitCost)}</td>
            <td class="text-right mono" style="font-weight:700;">${fmtRp(rw.unitPrice)}</td>
            <td class="text-right mono">
              <span style="font-weight:700;color:${unitNetColor};">${fmtRp(rw.unitNet)}</span>
              <span class="badge ${mCls}" style="font-size:9.5px;padding:1px 5px;margin-left:4px;">${rw.marginPctRow.toFixed(0)}%</span>
            </td>
            <td class="text-center mono"${rw.isRowOverVps ? ' style="color:var(--rose);font-weight:800;"' : ''}><b>${rw.qty}</b></td>
            <td class="text-right mono text-muted">${fmtRp(rw.rowCostTotal)}</td>
            <td class="text-right mono" style="font-weight:700;color:var(--accent);">${fmtRp(rw.rowRevTotal)}</td>
            <td class="text-right mono" style="font-weight:800;color:${netColor};">${fmtRp(rw.rowNetTotal)}</td>
          </tr>
        `;
      }).join('');
    }
    const exFoot = document.getElementById('calcExcelTfoot');
    const avgInfraUnit = totalTenants > 0 ? (infraTotal / totalTenants) : fixedBase;
    const avgPctUnit = totalTenants > 0 ? (pctCost / totalTenants) : 0;
    const avgNetUnit = totalTenants > 0 ? (netProfit / totalTenants) : 0;
    if (exFoot) {
      const totNetColor = netProfit >= 0 ? 'var(--emerald)' : 'var(--rose)';
      const footCapBadge = isOverCapacity
        ? `<span class="badge badge-danger">🚨 OVER (${totalTenants}/${vpsCap.safeTenants}) → ${totalVpsNeeded}× VPS</span>`
        : `<span class="badge badge-success">✓ Muat (${totalTenants}/${vpsCap.safeTenants} di 1× VPS)</span>`;
      exFoot.innerHTML = `
        <tr>
          <td class="text-center mono">∑</td>
          <td>TOTAL / RATA-RATA (${totalTenants} penyewa)</td>
          <td class="text-center mono">
            ${footCapBadge}
            <div class="text-muted" style="font-size:9.5px;margin-top:2px;">Avg: ~${vpsCap.cpuPerTenant.toFixed(2)}vCPU • ${vpsCap.ramPerTenantMb}MB RAM • ${vpsCap.diskPerTenantMb}MB</div>
          </td>
          <td class="text-right mono text-muted">${fmtRp(avgInfraUnit)}</td>
          <td class="text-right mono text-muted">${fmtRp(directPerTenant)}</td>
          <td class="text-right mono text-muted">${fmtRp(avgPctUnit)}</td>
          <td class="text-right mono" style="color:var(--gold);">${fmtRp(unitCost)} <span class="text-muted" style="font-size:9.5px;font-weight:500;">(avg)</span></td>
          <td class="text-right mono">${fmtRp(arpu)} <span class="text-muted" style="font-size:9.5px;font-weight:500;">(avg)</span></td>
          <td class="text-right mono" style="color:${totNetColor};">${fmtRp(avgNetUnit)} (${marginPct.toFixed(1)}%)</td>
          <td class="text-center mono">${totalTenants}</td>
          <td class="text-right mono" style="color:var(--gold);">${fmtRp(totalOpex)}</td>
          <td class="text-right mono" style="color:var(--accent);">${fmtRp(rawRevenue)}</td>
          <td class="text-right mono" style="color:${totNetColor};">${fmtRp(netProfit)}</td>
        </tr>
      `;
    }
    const exBdEl = document.getElementById('calcExcelModalBreakdown');
    if (exBdEl) {
      exBdEl.innerHTML = `
        <b style="color:var(--text-secondary);">🧾 Rincian Total Modal / Bln:</b>
        <span>🖥️ Server Tetap (VPS+RAD+Domain): <b class="mono">${fmtRp(fixedServerOnly)}</b></span>
        <span>⚡ Upgrade VPS (+${scaleNodes} node): <b class="mono">${fmtRp(scaleCost)}</b></span>
        <span>📩 WA, PG &amp; Support (${totalTenants}×${fmtRp(baseDirectPerTenant)}): <b class="mono">${fmtRp(baseDirectVar)}</b></span>
        <span>🤝 Komisi Sales &amp; Pajak (${(c.commission_pct + c.tax_reserve_pct).toFixed(1)}%): <b class="mono">${fmtRp(pctCost)}</b></span>
        ${extraMonthlyTotal > 0 ? `<span>📌 Biaya Tambahan: <b class="mono">${fmtRp(extraMonthlyTotal)}</b></span>` : ''}
        <span style="margin-left:auto;">= Total Modal: <b class="mono" style="color:var(--gold);">${fmtRp(totalOpex)}</b></span>
      `;
    }
    rootEl._lastExcelSheet = {
      vpsCap, totalVpsNeeded, c, rows: excelRows,
      totals: { totalTenants, avgInfraUnit, directPerTenant, avgPctUnit, unitCost, arpu, marginPct, totalOpex, rawRevenue, netProfit },
    };

    const lrEl = document.getElementById('calcLoadRouters');
    const lpEl = document.getElementById('calcLoadPppoe');
    const lvEl = document.getElementById('calcLoadVouchers');
    const loEl = document.getElementById('calcLoadOnline');
    const lnEl = document.getElementById('calcLoadNodes');
    if (lrEl) lrEl.textContent = `${fmtNumId(totalRoutersSold)}${hasUnlimitedTenant ? '+' : ''}`;
    if (lpEl) lpEl.textContent = `${fmtNumId(totalPppoeSold)}${hasUnlimitedTenant ? '+' : ''}`;
    if (lvEl) lvEl.textContent = `${fmtNumId(totalVouchersSold)}${hasUnlimitedTenant ? '+' : ''}`;
    if (loEl) loEl.textContent = `${fmtNumId(scaleInfo.effConcurrent)} (~${c.online_concurrency_pct}% dr ${fmtNumId(totalOnlineSold)}${hasUnlimitedTenant ? '+' : ''})`;
    if (lnEl) lnEl.textContent = scaleNodes > 0 ? `${totalVpsNeeded}× VPS (+${scaleNodes} tambahan / ${scaleInfo.trigger})` : '1× VPS Utama (Cukup)';

    const vpsVerEl = document.getElementById('calcVpsVerdict');
    const vpsMetEl = document.getElementById('calcVpsMeters');
    const vpsCapBoxEl = document.getElementById('calcVpsCapBox');
    if (vpsCapBoxEl) {
      vpsCapBoxEl.style.borderColor = isOverCapacity ? 'rgba(225,29,72,0.55)' : 'var(--border-strong)';
      vpsCapBoxEl.style.background = isOverCapacity ? 'rgba(225,29,72,0.05)' : 'var(--bg-elevated)';
    }
    if (vpsVerEl) {
      const ok1 = !isOverCapacity;
      vpsVerEl.innerHTML = ok1
        ? `<span class="badge badge-success">✓ Cukup 1× VPS</span> Muat <b>±${vpsCap.safeTenants} penyewa</b> / <b>${fmtNumId(vpsCap.safeOnline)}</b> online (Batas: ${vpsCap.bottleneck})`
        : `<span class="badge badge-danger">🚨 OVER • Butuh ${Math.max(totalVpsNeeded, vpsCap.neededNodes)}× VPS (+${Math.max(scaleNodes, vpsCap.neededNodes - 1)} tambahan)</span> 1 VPS muat <b>±${vpsCap.safeTenants} penyewa</b> / <b>${fmtNumId(vpsCap.safeOnline)}</b> online`;
    }
    if (vpsMetEl) {
      vpsMetEl.textContent = `Beban vs 1× VPS: CPU ${vpsCap.cpuUsedPct}% (${vpsCap.cpu}vCPU) • RAM ${vpsCap.ramUsedPct}% (${vpsCap.ram}GB) • Disk ${vpsCap.diskUsedPct}% (${vpsCap.disk}GB NVMe) • Rata-rata ~${vpsCap.cpuPerTenant.toFixed(2)}vCPU / ${vpsCap.ramPerTenantMb}MB RAM / 450MB per penyewa`;
      vpsMetEl.style.color = isOverCapacity ? 'var(--rose)' : '';
    }
    const totalCapex = c.capex_setup + extraCapexOneTime;
    const paybackMonths = totalCapex > 0 && netProfit > 0 ? (totalCapex / netProfit) : 0;

    const effKeep = 1 - pctRatio - (c.target_margin_pct / 100);
    const fixedPerTenant = infraTotal / Math.max(1, totalTenants);
    const recArpu = effKeep > 0.04 ? (fixedPerTenant + directPerTenant) / effKeep : 0;

    document.getElementById('calcOutMrr').textContent = fmtRp(rawRevenue);
    document.getElementById('calcOutArrMeta').textContent = `Total dari ${totalTenants} penyewa • Setahun: ${fmtRp(rawRevenue * 12)}`;
    document.getElementById('calcOutOpex').textContent = fmtRp(totalOpex);
    document.getElementById('calcOutCostMeta').textContent = `Modal rata-rata ${fmtRp(unitCost)} / penyewa`;

    const profEl = document.getElementById('calcOutProfit');
    profEl.textContent = fmtRp(netProfit);
    profEl.style.color = netProfit >= 0 ? 'var(--emerald)' : 'var(--rose)';
    document.getElementById('calcOutMarginMeta').textContent = `Untung: ${marginPct.toFixed(1)}% dari uang masuk`;

    document.getElementById('calcOutBep').textContent = bepReachable
      ? `${bepTenants} Penyewa`
      : (bepPrice * (1 - pctRatio) <= directPerTenant ? 'Rugi / Unit' : '> 500 Penyewa');
    document.getElementById('calcOutRoiMeta').textContent = totalCapex <= 0
      ? 'Tanpa modal awal (langsung untung)'
      : (paybackMonths > 0 ? `Modal awal (${fmtRp(totalCapex)}) kembali ±${paybackMonths.toFixed(1)} bln` : 'Belum menutup modal awal');

    // Update Rp hint badges next to each input
    document.querySelectorAll('[data-rp-for]').forEach(el => {
      const targetId = el.getAttribute('data-rp-for');
      el.textContent = fmtRp(numVal(targetId));
    });

    // Update split bar
    const costShare = rawRevenue > 0 ? Math.max(0, Math.min(100, (totalOpex / rawRevenue) * 100)) : 0;
    const profitShare = rawRevenue > 0 ? Math.max(0, 100 - costShare) : 0;
    const barCost = document.getElementById('calcBarCost');
    const barProfit = document.getElementById('calcBarProfit');
    const splitLbl = document.getElementById('calcSplitLabel');
    if (barCost) barCost.style.width = `${costShare.toFixed(1)}%`;
    if (barProfit) barProfit.style.width = `${profitShare.toFixed(1)}%`;
    if (splitLbl) splitLbl.textContent = `Terpakai Modal ${costShare.toFixed(1)}% (${fmtRp(totalOpex)}) • Untung Bersih ${profitShare.toFixed(1)}% (${fmtRp(Math.max(0, netProfit))})`;

    document.getElementById('calcSubInfraBadge').textContent = `Server: ${fmtRp(fixedServerOnly)}/bln`;
    const bdGross = document.getElementById('bdGrossIn');
    if (bdGross) bdGross.textContent = fmtRp(rawRevenue);
    document.getElementById('bdFixed').textContent = fmtRp(fixedServerOnly);
    document.getElementById('bdScale').textContent = fmtRp(scaleCost);
    document.getElementById('bdDirectVar').textContent = fmtRp(baseDirectVar);
    const bdExtra = document.getElementById('bdExtraExp');
    if (bdExtra) bdExtra.textContent = fmtRp(extraMonthlyTotal);
    document.getElementById('bdPctCost').textContent = fmtRp(pctCost);
    const bdNet = document.getElementById('bdNetProfit');
    if (bdNet) {
      bdNet.textContent = fmtRp(netProfit);
      bdNet.style.color = netProfit >= 0 ? 'var(--emerald)' : 'var(--rose)';
    }

    const recEl = document.getElementById('calcRecPriceBox');
    if (recEl) {
      recEl.textContent = recArpu > 0 ? `Min. ${fmtRp(recArpu)} / penyewa (Sekarang: ${fmtRp(arpu)})` : 'Target untung terlalu tinggi terhadap komisi';
      recEl.style.color = arpu >= recArpu ? 'var(--emerald)' : 'var(--gold)';
    }

    // Kesimpulan Bahasa Sehari-Hari
    const advEl = document.getElementById('calcAdvisorBox');
    if (advEl) {
      let badge = '<span class="badge badge-success">✓ BISNIS MENGUNTUNGKAN</span>';
      let advice = '';
      if (totalTenants === 0) {
        badge = '<span class="badge badge-warning">⚠ BELUM ADA PENYEWA</span>';
        advice = 'Tambahkan minimal 1 penyewa di panel kanan untuk melihat perkiraan untung bersih Anda.';
      } else if (netProfit < 0) {
        badge = '<span class="badge badge-danger">✕ MASIH RUGI</span>';
        advice = `Dengan <b>${totalTenants} penyewa</b>, uang masuk (${fmtRp(rawRevenue)}) belum cukup menutup modal (${fmtRp(totalOpex)}). Minimal perlu <b>${bepTenants > 0 ? bepTenants : 'lebih banyak'} penyewa</b> agar tidak rugi.`;
      } else if (marginPct < 50) {
        badge = '<span class="badge badge-warning">▲ UNTUNG TIPIS</span>';
        advice = `Dari <b>${totalTenants} penyewa</b>, sisa untung Anda <b>${fmtRp(netProfit)}/bln</b> (${marginPct.toFixed(1)}%). Agar untung di atas <b>${c.target_margin_pct}%</b>, usahakan rata-rata sewa minimal <b>${fmtRp(recArpu)}/bln</b>.`;
      } else {
        advice = `Dengan <b>${totalTenants} penyewa</b>, uang masuk <b>${fmtRp(rawRevenue)}/bln</b> dikurangi modal <b>${fmtRp(totalOpex)}/bln</b> → sisa untung bersih di kantong Anda <b>${fmtRp(netProfit)}/bln</b> (${fmtRp(netProfit * 12)}/tahun). Cukup dapat <b>${bepTenants} penyewa</b> saja, biaya bulanan sudah aman tertutup!`;
      }
      advEl.innerHTML = `<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">${badge}<span>${advice}</span></div>${isOverCapacity ? `<div style="margin-top:6px;padding:6px 10px;border-radius:8px;background:rgba(225,29,72,0.08);border:1px solid rgba(225,29,72,0.35);color:var(--rose);font-size:12px;">🚨 <b>Peringatan Kapasitas VPS:</b> Total beban simulasi (${overMetrics.join(', ') || 'melebihi 1 node'}) melewati batas aman 1× VPS. Rekomendasi: siapkan <b>${Math.max(totalVpsNeeded, vpsCap.neededNodes)}× VPS</b> atau naikkan Spec VPS di kiri.</div>` : ''}`;
    }

    // Projection rows
    const projBody = document.getElementById('calcProjTbody');
    if (projBody) {
      const scales = [5, 10, 25, 50, 100, 200];
      const avgP = totalTenants > 0 ? arpu : (plans[0]?.price_monthly || 250000) * promoMult;
      projBody.innerHTML = scales.map(n => {
        const g = n * avgP;
        const scN = computeSaasScaleNodes(n, n * avgOnlinePerTenant, effScaleStep, effOnlinePerNode, c.online_concurrency_pct).nodes * c.scale_step_cost;
        const op = fixedBase + scN + (n * directPerTenant) + (g * pctRatio);
        const pf = g - op;
        const mg = g > 0 ? (pf / g) * 100 : 0;
        return `
          <tr>
            <td><b class="mono">${n} ISP Penyewa</b></td>
            <td class="mono">${fmtRp(g)}</td>
            <td class="mono text-muted">${fmtRp(op)}</td>
            <td class="mono" style="font-weight:800;color:${pf >= 0 ? 'var(--emerald)' : 'var(--rose)'};">${fmtRp(pf)}</td>
            <td><span class="badge ${mg >= 65 ? 'badge-success' : (mg >= 35 ? 'badge-info' : 'badge-danger')} mono">${mg.toFixed(1)}%</span></td>
            <td class="text-right mono" style="font-weight:700;">${fmtRp(pf * 12)}</td>
          </tr>
        `;
      }).join('');
    }
  };

  renderExtraExpenses();
  const buildCalcSpreadsheetLines = (sep = '\t') => {
    const sh = rootEl._lastExcelSheet;
    if (!sh) return '';
    const q = (v) => sep === ',' ? `"${String(v ?? '').replace(/"/g, '""')}"` : String(v ?? '').replace(/\t|\n/g, ' ');
    const header = ['No', 'Paket Sewa', 'Kapasitas 1x VPS (Penyewa)', 'Spec per Penyewa (vCPU / RAM MB / Disk MB)', 'Modal Server / Penyewa', 'Ops WA PG Sup / Penyewa', 'Komisi & Pajak / Penyewa', 'Total Modal / Penyewa', 'Harga Sewa / Bln', 'Untung / Penyewa', 'Margin (%)', 'Qty', 'Total Modal / Bln', 'Total Sewa / Bln', 'Total Untung / Bln'];
    const lines = [
      [`Spec VPS: ${sh.vpsCap.cpu} vCPU / ${sh.vpsCap.ram} GB RAM / ${sh.vpsCap.disk} GB NVMe (Muat ±${sh.vpsCap.safeTenants} penyewa campuran / ${sh.vpsCap.safeOnline} online | Butuh ${sh.totalVpsNeeded}x VPS)`].map(q).join(sep),
      header.map(q).join(sep),
      ...sh.rows.map(rw => [
        rw.no, rw.name, rw.capPerVps, `${rw.cpuPerTenant.toFixed(2)} vCPU / ${rw.ramPerTenantMb} MB / ${rw.diskPerTenantMb} MB`,
        Math.round(rw.unitInfra), Math.round(rw.unitOps), Math.round(rw.unitPctCost), Math.round(rw.unitCost), Math.round(rw.unitPrice),
        Math.round(rw.unitNet), rw.marginPctRow.toFixed(1), rw.qty,
        Math.round(rw.rowCostTotal), Math.round(rw.rowRevTotal), Math.round(rw.rowNetTotal),
      ].map(q).join(sep)),
      [
        'TOTAL', 'Semua Paket', sh.vpsCap.safeTenants, `${sh.vpsCap.cpuPerTenant.toFixed(2)} vCPU / ${sh.vpsCap.ramPerTenantMb} MB / ${sh.vpsCap.diskPerTenantMb} MB`,
        Math.round(sh.totals.avgInfraUnit), Math.round(sh.totals.directPerTenant), Math.round(sh.totals.avgPctUnit), Math.round(sh.totals.unitCost), Math.round(sh.totals.arpu),
        Math.round(sh.totals.totalTenants > 0 ? sh.totals.netProfit / sh.totals.totalTenants : 0),
        sh.totals.marginPct.toFixed(1), sh.totals.totalTenants,
        Math.round(sh.totals.totalOpex), Math.round(sh.totals.rawRevenue), Math.round(sh.totals.netProfit),
      ].map(q).join(sep),
    ];
    return lines.join('\n');
  };
  document.getElementById('btnCalcCopyTsv')?.addEventListener('click', async () => {
    const txt = buildCalcSpreadsheetLines('\t');
    if (!txt) return;
    try {
      await navigator.clipboard.writeText(txt);
      toast('Tabel disalin! Langsung tempel (Ctrl+V) di Microsoft Excel atau Google Sheets.', 'success');
    } catch (_) {
      copyCode(txt);
    }
  });
  document.getElementById('btnCalcExportCsv')?.addEventListener('click', () => {
    const csv = '\uFEFF' + buildCalcSpreadsheetLines(',');
    if (!csv) return;
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `kalkulator-margin-saas-${new Date().toISOString().slice(0, 10)}.csv`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1500);
  });
  document.getElementById('btnCalcAddExpense')?.addEventListener('click', () => {
    extraExpenses.push({ name: 'Biaya Lainnya', type: 'fixed_monthly', amount: 100000 });
    renderExtraExpenses();
    recalc();
  });
  rootEl.querySelectorAll('.calc-quick-exp').forEach(btn => {
    btn.addEventListener('click', () => {
      extraExpenses.push({
        name: btn.getAttribute('data-name') || 'Biaya Tambahan',
        type: btn.getAttribute('data-type') || 'fixed_monthly',
        amount: Number(btn.getAttribute('data-amount') || 0),
      });
      renderExtraExpenses();
      recalc();
    });
  });

  rootEl.querySelectorAll('.calc-inp').forEach(inp => inp.addEventListener('input', recalc));
  rootEl.querySelectorAll('.calc-qty-step').forEach(btn => {
    btn.addEventListener('click', () => {
      const code = btn.getAttribute('data-plan-code');
      const delta = Number(btn.getAttribute('data-delta') || 0);
      const qInp = rootEl.querySelector(`.calc-plan-qty[data-plan-code="${CSS.escape(code)}"]`);
      if (!qInp) return;
      qInp.value = Math.max(0, Math.round(Number(qInp.value || 0)) + delta);
      recalc();
    });
  });

  const applyPreset = (vals) => {
    Object.entries(vals).forEach(([id, v]) => setVal(id, v));
    recalc();
  };
  rootEl.querySelectorAll('.vps-spec-preset').forEach(btn => {
    btn.addEventListener('click', () => {
      const cpu = Number(btn.getAttribute('data-cpu') || 4);
      const ram = Number(btn.getAttribute('data-ram') || 8);
      const disk = Number(btn.getAttribute('data-disk') || 120);
      const bw = Number(btn.getAttribute('data-bw') || 4);
      const cost = Number(btn.getAttribute('data-cost') || 250000);
      setVal('ciVpsCpu', cpu);
      setVal('ciVpsRam', ram);
      setVal('ciVpsDisk', disk);
      setVal('ciVpsBw', bw);
      setVal('ciVpsApp', cost);
      setVal('ciScaleCost', cost);
      const c = gatherInput();
      const cap = computeSaasVpsCapacity(c.vps_spec, { hasDedicatedRadius: c.vps_radius_cost > 0 });
      setVal('ciScaleStep', cap.safeTenants);
      setVal('ciOnlinePerNode', cap.safeOnline);
      recalc();
      toast(`Spec VPS ${cpu} vCPU / ${ram} GB RAM / ${disk} GB NVMe diterapkan (kapasitas ±${cap.safeTenants} penyewa / ${fmtNumId(cap.safeOnline)} online).`, 'info');
    });
  });

  document.getElementById('btnApplyVpsCapScale')?.addEventListener('click', () => {
    const c = gatherInput();
    const cap = computeSaasVpsCapacity(c.vps_spec, { hasDedicatedRadius: c.vps_radius_cost > 0 });
    setVal('ciScaleStep', cap.safeTenants);
    setVal('ciOnlinePerNode', cap.safeOnline);
    recalc();
    toast(`Batas Auto-Scale disinkronkan ke kapasitas 1× VPS: ${cap.safeTenants} penyewa atau ${fmtNumId(cap.safeOnline)} user online.`, 'success');
  });

  document.getElementById('btnCalcPresetHemat')?.addEventListener('click', () => applyPreset({
    ciVpsCpu: 2, ciVpsRam: 4, ciVpsDisk: 60, ciVpsBw: 2,
    ciVpsApp: 150000, ciVpsRad: 0, ciDomainBackup: 35000, ciCapex: 1000000,
    ciScaleStep: 15, ciOnlinePerNode: 2700, ciOnlineConcPct: 40, ciScaleCost: 150000, ciWaCost: 0, ciPgFee: 2500, ciSupportCost: 5000, ciCommPct: 0, ciTaxPct: 0, ciTargetMargin: 60,
  }));
  document.getElementById('btnCalcPresetStd')?.addEventListener('click', () => applyPreset({
    ciVpsCpu: 4, ciVpsRam: 8, ciVpsDisk: 120, ciVpsBw: 4,
    ciVpsApp: 250000, ciVpsRad: 150000, ciDomainBackup: 50000, ciCapex: 3000000,
    ciScaleStep: 31, ciOnlinePerNode: 7800, ciOnlineConcPct: 40, ciScaleCost: 250000, ciWaCost: 10000, ciPgFee: 2500, ciSupportCost: 15000, ciCommPct: 10, ciTaxPct: 0, ciTargetMargin: 60,
  }));
  document.getElementById('btnCalcPresetScale')?.addEventListener('click', () => applyPreset({
    ciVpsCpu: 8, ciVpsRam: 16, ciVpsDisk: 240, ciVpsBw: 6,
    ciVpsApp: 550000, ciVpsRad: 350000, ciDomainBackup: 100000, ciCapex: 10000000,
    ciScaleStep: 62, ciOnlinePerNode: 16000, ciOnlineConcPct: 40, ciScaleCost: 450000, ciWaCost: 15000, ciPgFee: 2500, ciSupportCost: 20000, ciCommPct: 15, ciTaxPct: 5, ciTargetMargin: 60,
  }));

  document.getElementById('btnCalcUseQuotaPrices')?.addEventListener('click', () => {
    const liveRates = {
      baseFee: numVal('qeRateBase'),
      perRouter: numVal('qeRateRouter'),
      perPppoe: numVal('qeRatePppoe'),
      perVoucher: numVal('qeRateVoucher'),
      perOnline: numVal('qeRateOnline'),
    };
    let updated = 0;
    document.querySelectorAll('.calc-plan-price').forEach(inp => {
      const pid = Number(inp.getAttribute('data-plan-id'));
      const pObj = plans.find(x => Number(x.id) === pid);
      if (!pObj) return;
      const est = estimateSaasPriceFromQuota(pObj, liveRates);
      if (!est.isUnlimited) {
        inp.value = est.suggested;
        updated++;
      }
    });
    recalc();
    toast(`Simulasi harga ${updated} paket disinkronkan dari Patokan Tarif Kuota! Klik "Terapkan Harga ke Paket" jika ingin menyimpan permanen.`, 'info');
  });

  document.getElementById('btnCalcResetOfficial')?.addEventListener('click', () => {
    document.querySelectorAll('.calc-plan-price').forEach(inp => {
      const off = inp.getAttribute('data-official-price');
      if (off !== null) inp.value = off;
    });
    recalc();
    toast('Harga dikembalikan ke harga resmi Paket Sewa.', 'info');
  });

  document.getElementById('btnCalcLoadActual')?.addEventListener('click', () => {
    const actualMap = {};
    tenants.forEach(t => {
      if (['suspended', 'expired'].includes(t.effective_status || t.status)) return;
      const code = t.plan_code || '';
      if (code) actualMap[code] = (actualMap[code] || 0) + 1;
    });
    document.querySelectorAll('.calc-plan-qty').forEach(inp => {
      const code = inp.getAttribute('data-plan-code');
      inp.value = actualMap[code] || 0;
    });
    recalc();
    toast(`Data tenant aktif aktual (${tenants.length} terdaftar) dimuat ke kalkulator.`, 'info');
  });

  document.getElementById('btnCalcSave')?.addEventListener('click', async () => {
    try {
      const payload = gatherInput();
      const res = await api('saas_calc_save', { method: 'POST', body: payload });
      _saasCache.calc_config = res.data || payload;
      toast(res.message || 'Konfigurasi modal tersimpan.', 'success');
    } catch (err) { toast(err.message, 'error'); }
  });

  document.getElementById('btnCalcApplyPrices')?.addEventListener('click', async () => {
    if (!confirm('Update harga jual bulanan pada Paket Sewa SaaS asli sesuai angka di kalkulator?')) return;
    try {
      const inputs = Array.from(document.querySelectorAll('.calc-plan-price'));
      for (const inp of inputs) {
        const pid = Number(inp.getAttribute('data-plan-id'));
        const newPrice = Math.max(0, Math.round(Number(inp.value || 0)));
        const pObj = plans.find(x => Number(x.id) === pid);
        if (pObj && Math.round(Number(pObj.price_monthly)) !== newPrice) {
          await api('saas_plan_save', {
            method: 'POST',
            body: {
              id: pid,
              code: pObj.code,
              name: pObj.name,
              tagline: pObj.tagline,
              price_monthly: newPrice,
              price_yearly: newPrice * 10,
              max_routers: pObj.max_routers ?? 0,
              max_storage_accounts: pObj.max_storage_accounts ?? 0,
              max_online_users: pObj.max_online_users ?? 0,
              max_customers: pObj.max_customers ?? 0,
              max_pppoe: pObj.max_pppoe ?? 0,
              max_hotspot: pObj.max_hotspot ?? 0,
              max_vouchers: pObj.max_vouchers ?? 0,
              max_users: pObj.max_users ?? 0,
              trial_days: pObj.trial_days,
              badge_label: pObj.badge_label,
              features: pObj.features || [],
              is_active: pObj.is_active ?? 1,
            },
          });
        }
      }
      const cfgPayload = gatherInput();
      const cfgRes = await api('saas_calc_save', { method: 'POST', body: cfgPayload });
      if (cfgRes?.data) _saasCache.calc_config = cfgRes.data;
      toast('Harga jual paket SaaS & konfigurasi kalkulator berhasil disinkronkan!', 'success');
      navigate('saas_manager');
    } catch (err) { toast(err.message, 'error'); }
  });

  recalc();

  // Wire Quota-based Package Price Estimator
  const targetPlanSel = document.getElementById('qEstTargetPlan');
  const syncQuotaFromPlan = () => {
    const pid = Number(targetPlanSel?.value || 0);
    const pObj = plans.find(x => Number(x.id) === pid);
    if (!pObj) return;
    setVal('qeMaxRouters', pObj.max_routers ?? 2);
    setVal('qeMaxPppoe', pObj.max_pppoe ?? 200);
    setVal('qeMaxVouchers', pObj.max_vouchers ?? 5000);
    setVal('qeMaxOnline', pObj.max_online_users ?? 250);
    recalcQuotaPrice();
  };
  const recalcQuotaPrice = () => {
    const est = estimateSaasPriceFromQuota(
      {
        max_routers: numVal('qeMaxRouters'),
        max_pppoe: numVal('qeMaxPppoe'),
        max_vouchers: numVal('qeMaxVouchers'),
        max_online_users: numVal('qeMaxOnline'),
      },
      {
        baseFee: numVal('qeRateBase'),
        perRouter: numVal('qeRateRouter'),
        perPppoe: numVal('qeRatePppoe'),
        perVoucher: numVal('qeRateVoucher'),
        perOnline: numVal('qeRateOnline'),
      }
    );
    const resBox = document.getElementById('qeResultBox');
    const bdBox = document.getElementById('qeBreakdownText');
    if (resBox) resBox.textContent = `${fmtRp(est.suggested)} / bln (${fmtRp(est.yearly)} / thn)`;
    if (bdBox) {
      bdBox.textContent = est.isUnlimited
        ? 'Mode Unlimited / Custom (semua kuota 0) → Disarankan harga tier Enterprise.'
        : `Rincian: Dasar ${fmtRp(est.breakdown.baseFee)} + Router ${fmtRp(est.breakdown.routerCost)} + PPPoE ${fmtRp(est.breakdown.pppoeCost)} + Voucher ${fmtRp(est.breakdown.voucherCost)} + Online ${fmtRp(est.breakdown.onlineCost)}`;
    }
    return est;
  };
  targetPlanSel?.addEventListener('change', syncQuotaFromPlan);
  rootEl.querySelectorAll('.qe-inp').forEach(inp => inp.addEventListener('input', recalcQuotaPrice));
  document.getElementById('btnQuotaApplyPlan')?.addEventListener('click', async () => {
    const pid = Number(targetPlanSel?.value || 0);
    const pObj = plans.find(x => Number(x.id) === pid);
    if (!pObj) return;
    const est = recalcQuotaPrice();
    const maxR = numVal('qeMaxRouters');
    const maxPp = numVal('qeMaxPppoe');
    const maxV = numVal('qeMaxVouchers');
    const maxO = numVal('qeMaxOnline');
    if (!confirm(`Simpan kuota (${fmtRouterSpec(maxR)}, ${fmtPppoeSpec(maxPp)}, ${fmtVoucherSpec(maxV)}, ${fmtOnlineSpec(maxO)}) dan harga ${fmtRp(est.suggested)}/bln ke paket "${pObj.name}"?`)) return;
    try {
      await api('saas_plan_save', {
        method: 'POST',
        body: {
          id: pObj.id,
          code: pObj.code,
          name: pObj.name,
          tagline: '',
          price_monthly: est.suggested,
          price_yearly: est.yearly,
          max_routers: maxR,
          max_pppoe: maxPp,
          max_vouchers: maxV,
          max_online_users: maxO,
          max_storage_accounts: 0,
          max_customers: 0,
          max_hotspot: pObj.max_hotspot ?? 0,
          max_users: pObj.max_users ?? 0,
          trial_days: pObj.trial_days,
          badge_label: pObj.badge_label,
          features: pObj.features || [],
          is_active: pObj.is_active ?? 1,
        },
      });
      const cfgPayload = gatherInput();
      const cfgRes = await api('saas_calc_save', { method: 'POST', body: cfgPayload });
      if (cfgRes?.data) _saasCache.calc_config = cfgRes.data;
      toast(`Kuota, harga & tarif patokan paket "${pObj.name}" berhasil disimpan!`, 'success');
      navigate('saas_manager');
    } catch (err) { toast(err.message, 'error'); }
  });
  syncQuotaFromPlan();
}

function switchSaasTab(tab) {
  _saasTab = SAAS_VALID_TABS.includes(tab) ? tab : 'tenants';
  saveActiveSaasTab(_saasTab);
  navigate('saas_manager');
}

function openSaasTenantModal(existing = null) {
  const t = existing || {};
  const isEdit = Boolean(t.id);
  const plans = _saasCache.plans || [];
  openModal(isEdit ? `Edit Penyewa — ${esc(t.company_name)}` : 'Provisioning Penyewa ISP Baru (SaaS)', `
    <form id="saasTenantForm">
      <input type="hidden" name="id" value="${t.id || ''}">
      <div class="form-grid">
        <div class="form-group"><label class="form-label">Nama Perusahaan / ISP *</label><input class="input" id="saasCompInp" name="company_name" required value="${esc(t.company_name || '')}" placeholder="PT Fiber Nusantara"></div>
        <div class="form-group"><label class="form-label">Subdomain / Slug *</label><input class="input mono" id="saasSlugInp" name="slug" required ${isEdit ? 'readonly' : ''} value="${esc(t.slug || '')}" placeholder="nusantara" style="${isEdit ? 'opacity:0.65;' : ''}"></div>
        <div class="form-group"><label class="form-label">Nama Owner / PIC *</label><input class="input" name="owner_name" required value="${esc(t.owner_name || '')}" placeholder="Bpk. Hendra"></div>
        <div class="form-group"><label class="form-label">WhatsApp / Telepon</label><input class="input mono" name="phone" value="${esc(t.phone || '')}" placeholder="08123456789"></div>
        <div class="form-group"><label class="form-label">Email Owner</label><input class="input" type="email" name="email" value="${esc(t.email || '')}" placeholder="owner@isp.co.id"></div>
        <div class="form-group"><label class="form-label">Paket Sewa *</label>
          <select class="input" name="plan_id">
            ${plans.map(p => `<option value="${p.id}" ${Number(t.plan_id) === Number(p.id) ? 'selected' : ''}>${esc(p.name)} — ${fmtRp(p.price_monthly)}/bln</option>`).join('')}
          </select>
        </div>
        <div class="form-group"><label class="form-label">Siklus Tagihan</label>
          <select class="input" name="billing_cycle">
            <option value="monthly" ${(t.billing_cycle || _saasCache.billing_cycle_config?.default_cycle || 'monthly') === 'monthly' ? 'selected' : ''}>Bulanan (30 Hari)</option>
            <option value="yearly" ${(t.billing_cycle || _saasCache.billing_cycle_config?.default_cycle || 'monthly') === 'yearly' ? 'selected' : ''}>Tahunan (365 Hari)</option>
          </select>
        </div>
        <div class="form-group"><label class="form-label">Status Awal / Aktif</label>
          <select class="input" name="status">
            <option value="trial" ${(t.status || 'trial') === 'trial' ? 'selected' : ''}>Free Trial (Uji Coba)</option>
            <option value="active" ${t.status === 'active' ? 'selected' : ''}>Aktif Berbayar (+Tagihan)</option>
            ${isEdit ? `<option value="suspended" ${t.status === 'suspended' ? 'selected' : ''}>Suspended (Ditangguhkan)</option>` : ''}
          </select>
        </div>
        ${!isEdit ? `
          <div class="form-group"><label class="form-label">Username Admin Penyewa *</label><input class="input mono" name="admin_username" required value="admin"></div>
          <div class="form-group"><label class="form-label">Password Admin Penyewa *</label><input class="input mono" name="admin_password" required value="admin123" minlength="6"></div>
        ` : `
          <div class="form-group"><label class="form-label">Berlaku Hingga (YYYY-MM-DD)</label><input class="input mono" type="date" name="expires_at" value="${esc(t.expires_at || '')}"></div>
        `}
        <div class="form-group full" style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);">
          <div style="font-size:11.5px;font-weight:800;color:var(--accent);margin-bottom:6px;">🎛️ Override Kuota Khusus Penyewa Ini (Opsional — Kosongkan = Ikuti Paket Sewa)</div>
          <div class="grid-2" style="gap:8px;">
            <div>
              <label class="form-label">Router MikroTik (0=∞)</label>
              <input class="input mono" type="number" min="0" name="custom_max_routers" value="${t.custom_max_routers !== null && t.custom_max_routers !== undefined && t.custom_max_routers !== '' ? t.custom_max_routers : ''}" placeholder="Ikut paket (${t.max_routers ?? 0})">
            </div>
            <div>
              <label class="form-label">PPPoE/DHCP (0=∞)</label>
              <input class="input mono" type="number" min="0" name="custom_max_pppoe" value="${t.custom_max_pppoe !== null && t.custom_max_pppoe !== undefined && t.custom_max_pppoe !== '' ? t.custom_max_pppoe : ''}" placeholder="Ikut paket (${t.max_pppoe ?? 0})">
            </div>
            <div>
              <label class="form-label">Voucher (0=∞)</label>
              <input class="input mono" type="number" min="0" name="custom_max_vouchers" value="${t.custom_max_vouchers !== null && t.custom_max_vouchers !== undefined && t.custom_max_vouchers !== '' ? t.custom_max_vouchers : ''}" placeholder="Ikut paket (${t.max_vouchers ?? 0})">
            </div>
            <div>
              <label class="form-label">User Online (0=∞)</label>
              <input class="input mono" type="number" min="0" name="custom_max_online_users" value="${t.custom_max_online_users !== null && t.custom_max_online_users !== undefined && t.custom_max_online_users !== '' ? t.custom_max_online_users : ''}" placeholder="Ikut paket (${t.max_online_users ?? 0})">
            </div>
          </div>
          <input type="hidden" name="custom_max_storage_accounts" value="">
        </div>
        <div class="form-group full"><label class="form-label">Catatan Internal</label><input class="input" name="notes" value="${esc(t.notes || '')}" placeholder="Keterangan server VPN, kontrak, dll."></div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">${isEdit ? 'Simpan Perubahan' : '⚡ Provision Database & Buat Tenant'}</button>
      </div>
    </form>
  `, 680);

  if (!isEdit) {
    const cInp = document.getElementById('saasCompInp');
    const sInp = document.getElementById('saasSlugInp');
    let _slugEdited = false;
    sInp?.addEventListener('input', () => { _slugEdited = true; });
    cInp?.addEventListener('input', () => {
      if (_slugEdited || !sInp) return;
      sInp.value = cInp.value.toLowerCase().replace(/^pt\s+|^cv\s+/i, '').replace(/[^a-z0-9]+/g, '').slice(0, 20);
    });
  }

  document.getElementById('saasTenantForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('saas_tenant_save', { method: 'POST', body: Object.fromEntries(new FormData(e.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      navigate('saas_manager');
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openSaasTenantModalById(id) {
  const t = (_saasCache.tenants || []).find(x => Number(x.id) === Number(id));
  if (t) openSaasTenantModal(t);
}

async function setSaasTenantStatus(id, statusAction, days = 30) {
  try {
    const res = await api('saas_tenant_status', { method: 'POST', body: { id, status_action: statusAction, days } });
    toast(res.message, statusAction === 'suspend' ? 'warning' : 'success');
    navigate('saas_manager');
  } catch (err) { toast(err.message, 'error'); }
}

async function deleteSaasTenant(id, name) {
  if (!confirm(`Hapus penyewa "${name}" beserta file database tenant-nya? Tindakan ini tidak bisa dibatalkan.`)) return;
  try {
    const res = await api('saas_tenant_delete', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
    navigate('saas_manager');
  } catch (err) { toast(err.message, 'error'); }
}

function openSaasPlanModal(existing = null) {
  const p = existing || {};
  const hasExtraCap = Number(p.max_hotspot || 0) > 0 || Number(p.max_users || 0) > 0;
  openModal(p.id ? `Edit Paket Sewa — ${esc(p.name)}` : 'Tambah Paket Sewa SaaS Baru', `
    <form id="saasPlanForm">
      <input type="hidden" name="id" value="${p.id || ''}">
      <input type="hidden" id="spMaxStorage" name="max_storage_accounts" value="0">
      <input type="hidden" id="spMaxCust" name="max_customers" value="0">
      <div class="form-grid">
        <div class="form-group"><label class="form-label">Kode Paket *</label><input class="input mono" name="code" required value="${esc(p.code || '')}" placeholder="PRO"></div>
        <div class="form-group"><label class="form-label">Nama Paket *</label><input class="input" name="name" required value="${esc(p.name || '')}" placeholder="Pro"></div>
        <div class="form-group"><label class="form-label">Harga Bulanan (Rp)</label><input class="input mono" type="number" min="0" id="spPriceMo" name="price_monthly" value="${Math.round(Number(p.price_monthly ?? 150000))}"></div>
        <div class="form-group"><label class="form-label">Harga Tahunan (Rp)</label><input class="input mono" type="number" min="0" id="spPriceYr" name="price_yearly" value="${Math.round(Number(p.price_yearly ?? 1500000))}"></div>

        <div class="form-group"><label class="form-label">Router MikroTik (0=∞)</label><input class="input mono sp-q-inp" type="number" min="0" id="spMaxRouters" name="max_routers" value="${p.max_routers ?? 2}"></div>
        <div class="form-group"><label class="form-label">PPPoE/DHCP (0=∞)</label><input class="input mono sp-q-inp" type="number" min="0" id="spMaxPppoe" name="max_pppoe" value="${p.max_pppoe ?? 200}"></div>
        <div class="form-group"><label class="form-label">Voucher (0=∞)</label><input class="input mono sp-q-inp" type="number" min="0" id="spMaxVouchers" name="max_vouchers" value="${p.max_vouchers ?? 5000}"></div>
        <div class="form-group"><label class="form-label">User Online (0=∞)</label><input class="input mono sp-q-inp" type="number" min="0" id="spMaxOnline" name="max_online_users" value="${p.max_online_users ?? 250}"></div>
        <div class="form-group"><label class="form-label">Durasi Trial (Hari)</label><input class="input mono" type="number" min="0" name="trial_days" value="${p.trial_days ?? 7}"></div>
        <div class="form-group"><label class="form-label">Badge Label (Opsional)</label><input class="input" name="badge_label" value="${esc(p.badge_label || '')}" placeholder="Terlaris / Hemat"></div>
        <div class="form-group full" style="display:flex;align-items:center;">
          <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;cursor:pointer;padding:4px 0;">
            <input type="checkbox" name="is_active" value="1" ${Number(p.is_active ?? 1) === 1 ? 'checked' : ''}> Aktif &amp; Tampilkan di Portal
          </label>
        </div>

        <div class="form-group full">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);flex-wrap:wrap;">
            <div>
              <div style="font-size:11px;font-weight:700;color:var(--text-muted);" id="spRateFormulaLbl">PATOKAN HARGA TERSINKRON KALKULATOR</div>
              <div class="mono" id="spSuggestPrice" style="font-size:14px;font-weight:800;color:var(--emerald);margin-top:2px;">Rp 0 / bulan</div>
              <div class="mono text-muted" id="spMarginHint" style="font-size:11px;margin-top:2px;">-</div>
            </div>
            <button type="button" class="btn btn-ghost btn-sm" id="btnUseSuggestPrice">✨ Pakai Harga Patokan</button>
          </div>
        </div>

        <div class="form-group full">
          <details ${hasExtraCap ? 'open' : ''} style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);">
            <summary style="cursor:pointer;font-size:12px;font-weight:700;color:var(--text-secondary);">⚙️ Batas Tambahan Opsional (Member Hotspot &amp; Akun Staff)</summary>
            <div class="form-grid" style="margin-top:10px;">
              <div class="form-group"><label class="form-label">Cap Member Hotspot Non-Voucher (0=∞)</label><input class="input mono" type="number" min="0" id="spMaxHotspot" name="max_hotspot" value="${p.max_hotspot ?? 0}"></div>
              <div class="form-group"><label class="form-label">Cap Staff / Admin (0=Unlimited)</label><input class="input mono" type="number" min="0" name="max_users" value="${p.max_users ?? 0}"></div>
            </div>
          </details>
        </div>

        <div class="form-group full"><label class="form-label">Tagline (Kosong = Otomatis dari Kuota)</label><input class="input" name="tagline" value="${esc(p.tagline || '')}" placeholder="Otomatis mengikuti Router MikroTik, PPPoE/DHCP, Voucher &amp; User Online"></div>
        <div class="form-group full"><label class="form-label">Daftar Fitur (Sama di Semua Paket • 1 baris per poin)</label><textarea class="input" name="features_text" rows="4">${esc(((p.features && p.features.length) ? p.features : (_saasCache.plans?.[0]?.features || [])).join('\n'))}</textarea></div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Paket SaaS</button>
      </div>
    </form>
  `, 700);
  const updatePlanSuggest = () => {
    const rates = getSaasQuotaRates();
    const maxO = Number(document.getElementById('spMaxOnline')?.value || 0);
    const est = estimateSaasPriceFromQuota({
      max_routers: document.getElementById('spMaxRouters')?.value,
      max_pppoe: document.getElementById('spMaxPppoe')?.value,
      max_vouchers: document.getElementById('spMaxVouchers')?.value,
      max_online_users: maxO,
    }, rates);
    const fLbl = document.getElementById('spRateFormulaLbl');
    if (fLbl) fLbl.textContent = `PATOKAN KALKULATOR (Router × ${fmtRp(rates.perRouter)} + PPPoE × ${fmtRp(rates.perPppoe)} + Voucher × ${fmtRp(rates.perVoucher)} + Online × ${fmtRp(rates.perOnline)} + Dasar ${fmtRp(rates.baseFee)})`;
    const elS = document.getElementById('spSuggestPrice');
    if (elS) elS.textContent = `${fmtRp(est.suggested)} / bln (${fmtRp(est.yearly)} / thn)`;

    const cc = _saasCache.calc_config || {};
    const curPr = Math.max(0, Number(document.getElementById('spPriceMo')?.value || 0));
    const dirPerTenant = Number(cc.wa_cost_per_tenant ?? 10000) + Number(cc.pg_fee_per_invoice ?? 2500) + Number(cc.support_cost_per_tenant ?? 15000);
    const pctRatio = (Number(cc.commission_pct ?? 10) + Number(cc.tax_reserve_pct ?? 0)) / 100;
    const srvBase = Number(cc.vps_app_cost ?? 250000) + Number(cc.vps_radius_cost ?? 150000) + Number(cc.domain_ssl_backup_cost ?? 50000);
    const estShare = srvBase * (Math.min(0.6, Math.max(0.05, (maxO > 0 ? maxO : 10000) / 10000)));
    const hpp = dirPerTenant + estShare + (curPr * pctRatio);
    const netUnit = curPr - hpp;
    const mg = curPr > 0 ? (netUnit / curPr) * 100 : -100;
    const mHint = document.getElementById('spMarginHint');
    if (mHint) {
      mHint.innerHTML = `Estimasi dari Kalkulator: HPP modal ±<b>${fmtRp(hpp)}</b> • Net profit ±<b style="color:${netUnit >= 0 ? 'var(--emerald)' : 'var(--rose)'};">${fmtRp(netUnit)}</b> (${mg.toFixed(0)}%)`;
    }
    return est;
  };
  document.querySelectorAll('.sp-q-inp').forEach(inp => inp.addEventListener('input', updatePlanSuggest));
  document.getElementById('spPriceMo')?.addEventListener('input', updatePlanSuggest);
  document.getElementById('btnUseSuggestPrice')?.addEventListener('click', () => {
    const est = updatePlanSuggest();
    const mInp = document.getElementById('spPriceMo');
    const yInp = document.getElementById('spPriceYr');
    if (mInp) mInp.value = est.suggested;
    if (yInp) yInp.value = est.yearly;
    updatePlanSuggest();
  });
  updatePlanSuggest();
  document.getElementById('saasPlanForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const fd = Object.fromEntries(new FormData(e.target).entries());
      fd.is_active = e.target.querySelector('[name="is_active"]')?.checked ? 1 : 0;
      const res = await api('saas_plan_save', { method: 'POST', body: fd });
      closeModal();
      toast(res.message, 'success');
      navigate('saas_manager');
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openSaasPlanModalById(id) {
  const p = (_saasCache.plans || []).find(x => Number(x.id) === Number(id));
  if (p) openSaasPlanModal(p);
}

async function deleteSaasPlan(id, name) {
  if (!confirm(`Hapus paket sewa "${name}"?`)) return;
  try {
    const res = await api('saas_plan_delete', { method: 'POST', body: { id } });
    toast(res.message || 'Paket dihapus.', 'warning');
    navigate('saas_manager');
  } catch (err) { toast(err.message, 'error'); }
}

function openSaasInvoiceModal(preselectTenantId = null) {
  const tenants = _saasCache.tenants || [];
  openModal('Terbitkan Tagihan Sewa Tenant SaaS', `
    <form id="saasInvForm">
      <div class="form-grid">
        <div class="form-group full"><label class="form-label">ISP Penyewa *</label>
          <select class="input" name="tenant_id" required>
            ${tenants.map(t => `<option value="${t.id}" ${Number(preselectTenantId) === Number(t.id) ? 'selected' : ''}>${esc(t.company_name)} (${esc(t.slug)} • ${esc(t.plan_name)})</option>`).join('')}
          </select>
        </div>
        <div class="form-group"><label class="form-label">Periode (YYYY-MM)</label><input class="input mono" name="period" value="${new Date().toISOString().slice(0, 7)}"></div>
        <div class="form-group"><label class="form-label">Siklus Perpanjangan</label>
          <select class="input" name="cycle">
            <option value="monthly">Bulanan (+30 Hari)</option>
            <option value="yearly">Tahunan (+365 Hari)</option>
          </select>
        </div>
        <div class="form-group"><label class="form-label">Nominal (Kosong = Ikut Harga Paket)</label><input class="input mono" type="number" min="0" name="amount" placeholder="Otomatis dari paket"></div>
        <div class="form-group"><label class="form-label">Jatuh Tempo</label><input class="input mono" type="date" name="due_date" value="${new Date(Date.now() + 7 * 86400000).toISOString().slice(0, 10)}"></div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Terbitkan Tagihan</button>
      </div>
    </form>
  `, 560);
  document.getElementById('saasInvForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('saas_invoice_create', { method: 'POST', body: Object.fromEntries(new FormData(e.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      navigate('saas_manager');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function paySaasInvoice(id) {
  if (!confirm('Konfirmasi tagihan sewa ini LUNAS? Masa aktif ISP penyewa akan otomatis diperpanjang.')) return;
  try {
    const res = await api('saas_invoice_pay', { method: 'POST', body: { id, payment_method: 'Transfer Bank' } });
    toast(res.message, 'success');
    navigate('saas_manager');
  } catch (err) { toast(err.message, 'error'); }
}

async function cancelSaasInvoice(id) {
  try {
    const res = await api('saas_invoice_cancel', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
    navigate('saas_manager');
  } catch (err) { toast(err.message, 'error'); }
}

async function openSaasInfraModal(tenantId) {
  try {
    const res = await api('saas_infra_guide', { params: { id: tenantId } });
    const d = res.data || {};
    openModal(`⚙ Panduan Deploy VPS & EXRadius — ${esc(d.tenant?.slug || '')}`, `
      <div class="text-muted" style="font-size:12px;margin-bottom:10px;">Gunakan konfigurasi di bawah ini jika ingin menjalankan wildcard subdomain otomatis di VPS Linux (Nginx + EXRadius).</div>
      <div style="margin-bottom:12px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;"><b>1. Nginx Wildcard Subdomain</b><button type="button" class="btn btn-ghost btn-sm" onclick="Views.copyCode('saasNginxBox')">📋 Salin</button></div>
        <textarea id="saasNginxBox" class="input mono" style="min-height:160px;font-size:11px;" readonly>${esc(d.nginx_conf || '')}</textarea>
      </div>
      <div>
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;"><b>2. Isolasi EXRadius SQL per Tenant</b><button type="button" class="btn btn-ghost btn-sm" onclick="Views.copyCode('saasFrBox')">📋 Salin</button></div>
        <textarea id="saasFrBox" class="input mono" style="min-height:145px;font-size:11px;" readonly>${esc(d.freeradius_conf || '')}</textarea>
      </div>
    `, 720);
  } catch (err) { toast(err.message, 'error'); }
}

function applySaasFinanceFilters() {
  if (document.getElementById('sfPeriodSel')) _saasFinFilters.period = document.getElementById('sfPeriodSel').value;
  if (document.getElementById('sfYearSel')) _saasFinFilters.year = document.getElementById('sfYearSel').value;
  if (document.getElementById('sfDirSel')) _saasFinFilters.direction = document.getElementById('sfDirSel').value;
  if (document.getElementById('sfCatSel')) _saasFinFilters.category = document.getElementById('sfCatSel').value;
  if (document.getElementById('sfSearchInp')) _saasFinFilters.q = document.getElementById('sfSearchInp').value;
  navigate('saas_manager');
}

function resetSaasFinanceFilters() {
  _saasFinFilters = {
    period: new Date().toISOString().slice(0, 7),
    year: String(new Date().getFullYear()),
    direction: 'all',
    category: 'all',
    q: '',
  };
  navigate('saas_manager');
}

function openSaasFinanceModal(dir = 'out') {
  const isOut = dir !== 'in';
  const cats = isOut
    ? (_saasFinCache?.out_categories || ['Sewa VPS & Server Cloud', 'Domain, SSL & Backup Storage', 'Operasional Lain SaaS'])
    : (_saasFinCache?.in_categories || ['Biaya Setup / Instalasi SaaS', 'Pemasukan Lain Bisnis SaaS']);
  const today = new Date().toISOString().slice(0, 10);
  openModal(isOut ? 'Catat Biaya Operasional / Server SaaS' : 'Catat Pemasukan Lain Bisnis SaaS', `
    <form id="saasFinForm">
      <input type="hidden" name="direction" value="${isOut ? 'out' : 'in'}">
      <div class="form-grid">
        <div class="form-group"><label class="form-label">Tanggal *</label><input type="date" class="input mono" name="tx_date" required value="${today}"></div>
        <div class="form-group"><label class="form-label">Kategori *</label>
          <select class="input" name="category" required>${cats.map(c => `<option value="${esc(c)}">${esc(c)}</option>`).join('')}</select>
        </div>
        <div class="form-group full"><label class="form-label">Keterangan / Uraian Transaksi *</label><input class="input" name="title" required placeholder="${isOut ? 'Contoh: Bayar Tagihan VPS Contabo / DigitalOcean Des 2026' : 'Contoh: Biaya Setup & Custom Domain PT Fiber Net'}"></div>
        <div class="form-group"><label class="form-label">Nominal (Rp) *</label><input type="number" min="1" step="1000" class="input mono" name="amount" required placeholder="250000"></div>
        <div class="form-group"><label class="form-label">Metode Pembayaran</label>
          <select class="input" name="method">
            <option value="Transfer Bank">Transfer Bank</option>
            <option value="QRIS / E-Wallet">QRIS / E-Wallet</option>
            <option value="Kartu Kredit / PayPal">Kartu Kredit / PayPal (VPS)</option>
            <option value="Kas Tunai">Kas Tunai</option>
          </select>
        </div>
        <div class="form-group"><label class="form-label">No. Referensi / Invoice VPS</label><input class="input mono" name="reference_no" placeholder="Opsional"></div>
        <div class="form-group"><label class="form-label">Catatan Tambahan</label><input class="input" name="notes" placeholder="Opsional"></div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn ${isOut ? 'btn-gold' : 'btn-emerald'}">💾 Simpan Catatan Keuangan</button>
      </div>
    </form>
  `, 600);
  document.getElementById('saasFinForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('saas_finance_entry_add', { method: 'POST', body: Object.fromEntries(new FormData(e.target).entries()) });
      closeModal();
      toast(res.message || 'Catatan tersimpan.', 'success');
      navigate('saas_manager');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function voidSaasFinanceEntry(id, entryNo) {
  if (!confirm(`Batalkan (Void) catatan kas SaaS "${entryNo}"?`)) return;
  try {
    const res = await api('saas_finance_entry_void', { method: 'POST', body: { id } });
    toast(res.message || 'Catatan dibatalkan.', 'warning');
    navigate('saas_manager');
  } catch (err) { toast(err.message, 'error'); }
}

function getSaasRegById(id) {
  return (_saasCache?.registrations || []).find(r => Number(r.id) === Number(id)) || null;
}

function buildSaasRegCredentialsWaHref(phone, companyName, loginUrl, adminUser, adminPass) {
  let d = String(phone || '').replace(/[^0-9]/g, '');
  if (d.startsWith('0')) d = '62' + d.slice(1);
  if (d.length < 8) return '';
  const msg = `Halo! Akun EXRadius SaaS Cloud untuk *${companyName}* telah *AKTIF*.\n\nBerikut detail akses aplikasi billing ISP Anda:\nURL Login: ${loginUrl}\nUsername: ${adminUser}\nPassword: ${adminPass}\n\nSilakan login dan segera ganti password Anda jika diperlukan. Terima kasih!`;
  return `https://wa.me/${d}?text=${encodeURIComponent(msg)}`;
}

function openApproveRegistrationModal(id) {
  const r = getSaasRegById(id);
  if (!r) return toast('Data pengajuan tidak ditemukan.', 'error');
  const plans = _saasCache.plans || [];
  const domCfg = _saasCache.domain_config || {};
  const rootDom = domCfg.root_domain || '';
  const domProto = domCfg.protocol === 'http' ? 'http' : 'https';
  openModal(`🚀 Setujui & Aktifkan Workspace ISP — ${esc(r.reg_code)}`, `
    <form id="saasApproveRegForm">
      <input type="hidden" name="id" value="${r.id}">
      <input type="hidden" name="provision_now" value="1">
      <div style="padding:10px 12px;border-radius:10px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.3);margin-bottom:12px;font-size:12px;">
        <div><b>✅ Form terisi otomatis</b> dari data pengajuan pendaftar (${esc(r.reg_code)}${r.city ? ' • ' + esc(r.city) : ''}).</div>
        ${r.notes ? `<div class="text-muted" style="margin-top:3px;"><b>Catatan pendaftar:</b> "${esc(r.notes)}"</div>` : ''}
      </div>
      <div class="form-grid" style="grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;">
        <div class="form-group">
          <label class="form-label">Pilih Paket Sewa *</label>
          <select class="input" name="plan_id" required>
            ${plans.map(p => `<option value="${p.id}" ${Number(r.plan_id) === Number(p.id) ? 'selected' : ''}>${esc(p.name)} (${fmtRp(p.price_monthly)}/bln)</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Siklus Langganan *</label>
          <select class="input" name="billing_cycle" required>
            <option value="monthly" ${(r.billing_cycle || 'monthly') === 'monthly' ? 'selected' : ''}>Bulanan (Bayar Tiap Bulan)</option>
            <option value="yearly" ${r.billing_cycle === 'yearly' ? 'selected' : ''}>Tahunan (Hemat 2 Bulan)</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Nama ISP / RT-RW Net *</label>
          <input class="input" name="company_name" required value="${esc(r.company_name || '')}">
        </div>
        <div class="form-group">
          <label class="form-label">Subdomain / Slug Akses *</label>
          <input class="input mono" id="apvSlugInp" name="slug" required value="${esc(r.desired_slug || '')}" pattern="[a-zA-Z0-9_-]{3,32}">
          <div id="apvSlugPrev" class="mono text-muted" style="font-size:10.5px;margin-top:3px;">-</div>
        </div>
        <div class="form-group">
          <label class="form-label">Nama Pemilik / PIC *</label>
          <input class="input" name="owner_name" required value="${esc(r.owner_name || '')}">
        </div>
        <div class="form-group">
          <label class="form-label">Nomor WhatsApp *</label>
          <input class="input mono" name="phone" required value="${esc(r.phone || '')}">
        </div>
        <div class="form-group">
          <label class="form-label">Email</label>
          <input class="input" type="email" name="email" value="${esc(r.email || '')}">
        </div>
        <div class="form-group">
          <label class="form-label">Username Admin Login *</label>
          <input class="input mono" name="admin_username" required value="admin">
        </div>
        <div class="form-group">
          <div style="display:flex;justify-content:space-between;align-items:center;">
            <label class="form-label" style="margin:0;">Password Admin (Min. 6 Karakter) *</label>
            <button type="button" class="btn btn-ghost btn-sm" id="btnGenApvPass" style="padding:1px 6px;font-size:10px;">🎲 Acak</button>
          </div>
          <input class="input mono" id="apvPassInp" name="admin_password" required minlength="6" placeholder="Min. 6 karakter">
        </div>
        <div class="form-group full" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;padding-top:4px;">
          <div style="min-width:220px;">
            <label class="form-label">Status Awal Langganan</label>
            <select class="input" name="status">
              <option value="trial" selected>✦ Uji Coba (Trial Gratis)</option>
              <option value="active">● Langsung Aktif Berbayar</option>
            </select>
          </div>
        </div>
      </div>
      <div id="saasApproveResult"></div>
      <div id="saasApproveActions" style="display:flex;justify-content:flex-end;gap:10px;margin-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary" id="btnConfirmApproveReg">⚡ Buat Database &amp; Aktifkan Workspace</button>
      </div>
    </form>
  `, 760);

  const sInp = document.getElementById('apvSlugInp');
  const sPrev = document.getElementById('apvSlugPrev');
  const updApvPrev = () => {
    const clean = (sInp?.value || '').toLowerCase().replace(/[^a-z0-9_-]/g, '') || 'slug';
    if (sPrev) sPrev.textContent = rootDom ? `${domProto}://${clean}.${rootDom}` : `./?tenant=${clean}`;
  };
  sInp?.addEventListener('input', updApvPrev);
  updApvPrev();

  document.getElementById('btnGenApvPass')?.addEventListener('click', () => {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
    let pw = 'Ex@';
    for (let i = 0; i < 6; i++) pw += chars[Math.floor(Math.random() * chars.length)];
    const pEl = document.getElementById('apvPassInp');
    if (pEl) pEl.value = pw;
  });

  document.getElementById('saasApproveRegForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = document.getElementById('btnConfirmApproveReg');
    const fd = Object.fromEntries(new FormData(e.target).entries());
    const snapUser = String(fd.admin_username || 'admin');
    const snapPass = String(fd.admin_password || '');
    btn.disabled = true;
    btn.textContent = 'Menyiapkan database & subdomain...';
    try {
      const res = await api('saas_registration_approve', { method: 'POST', body: fd });
      const d = res.data || {};
      toast(res.message || 'Workspace berhasil diaktifkan.', 'success');
      const mainUrl = (d.fqdn && d.subdomain_url) ? d.subdomain_url : (rootDom ? `${domProto}://${d.slug}.${rootDom}/` : (d.preview_url || `./?tenant=${encodeURIComponent(d.slug)}`));
      const waHref = buildSaasRegCredentialsWaHref(d.phone || fd.phone || r.phone, d.company_name || fd.company_name || r.company_name, mainUrl, snapUser, snapPass);
      document.getElementById('saasApproveActions').style.display = 'none';
      document.getElementById('saasApproveResult').innerHTML = `
        <div style="margin-top:12px;padding:14px;border-radius:12px;background:rgba(16,185,129,0.09);border:1px solid rgba(16,185,129,0.35);">
          <div style="font-weight:800;color:var(--emerald);margin-bottom:6px;">✅ Workspace ${esc(d.company_name)} Siap Digunakan!</div>
          <div style="font-size:12px;margin-bottom:8px;">
            Subdomain: <code class="mono">${esc(d.fqdn || d.slug)}</code> • Database: <code class="mono">${esc(d.db_name || '-')}</code> • Berlaku s/d: <b>${esc(d.expires_at || '-')}</b>
          </div>
          <div class="mono" style="padding:8px 10px;border-radius:8px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12px;margin-bottom:10px;">
            URL: <b>${esc(mainUrl)}</b><br>
            Username: <b>${esc(snapUser)}</b> • Password: <b>${esc(snapPass)}</b>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="button" class="btn btn-primary btn-sm" id="btnCopyApprCreds">📋 Salin Info Login</button>
            ${waHref ? `<a class="btn btn-emerald btn-sm" href="${esc(waHref)}" target="_blank" rel="noopener">💬 Kirim Akun ke WhatsApp</a>` : ''}
            <a class="btn btn-ghost btn-sm" href="./?tenant=${encodeURIComponent(d.slug || '')}">👁 Buka Workspace</a>
            <button type="button" class="btn btn-ghost btn-sm" onclick="App.closeModal()">Tutup</button>
          </div>
        </div>
      `;
      document.getElementById('btnCopyApprCreds')?.addEventListener('click', () => {
        copyCode(`Workspace EXRadius: ${d.company_name}\nURL: ${mainUrl}\nUsername: ${snapUser}\nPassword: ${snapPass}`);
      });
      navigate('saas_manager');
    } catch (err) {
      btn.disabled = false;
      btn.textContent = '⚡ Buat Database & Aktifkan Workspace';
      toast(err.message, 'error');
    }
  });
}

function rejectSaasRegistrationPrompt(id) {
  const r = getSaasRegById(id);
  if (!r) return;
  openModal(`✕ Tolak Pengajuan — ${esc(r.reg_code)}`, `
    <form id="saasRejectRegForm">
      <input type="hidden" name="id" value="${r.id}">
      <div class="form-group">
        <label class="form-label">Alasan Penolakan untuk ${esc(r.company_name)} *</label>
        <input class="input" name="reason" required placeholder="Contoh: Subdomain tidak sesuai / data kontak perlu konfirmasi ulang">
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:10px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-danger">Tolak Pengajuan</button>
      </div>
    </form>
  `, 460);
  document.getElementById('saasRejectRegForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const fd = Object.fromEntries(new FormData(e.target).entries());
      const res = await api('saas_registration_reject', { method: 'POST', body: fd });
      closeModal();
      toast(res.message || 'Pengajuan ditolak.', 'warning');
      navigate('saas_manager');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function deleteSaasRegistration(id, regCode) {
  if (!confirm(`Hapus data pengajuan "${regCode}"?`)) return;
  try {
    const res = await api('saas_registration_delete', { method: 'DELETE', params: { id } });
    toast(res.message || 'Pengajuan dihapus.', 'warning');
    navigate('saas_manager');
  } catch (err) { toast(err.message, 'error'); }
}

export const exportsMap = {
  saas_manager,
  saas_calculator,
  switchSaasTab,
  openSaasTenantModal,
  openSaasTenantModalById,
  setSaasTenantStatus,
  deleteSaasTenant,
  openApproveRegistrationModal,
  rejectSaasRegistrationPrompt,
  deleteSaasRegistration,
  openSaasPlanModal,
  openSaasPlanModalById,
  deleteSaasPlan,
  openSaasInvoiceModal,
  paySaasInvoice,
  cancelSaasInvoice,
  openSaasInfraModal,
  syncSaasTenantDns,
  setTenantCycle,
  requestTenantPlanSwitch,
  openTenantPayModal,
  openSaasProofReviewModal,
  rejectSaasInvoicePrompt,
  applySaasFinanceFilters,
  resetSaasFinanceFilters,
  openSaasFinanceModal,
  voidSaasFinanceEntry,
};
