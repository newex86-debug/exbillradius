import { api, fmtRp, esc, escJs, toast, openModal, closeModal, navigate, canViewMoney, state, copyCode, showProfileSyncResultModal } from './shared.js?v=12.63';

// =========================================================================
// 4. PAKET INTERNET & LAYANAN (MODERN ISP PACKAGE CONFIGURATION ENGINE)
// =========================================================================
let _pkgCatFilter = 'all';
let _pkgSearch = '';

const PKG_ACCESS_META = {
  pppoe:     { label: 'PPPoE (Broadband Fiber)', short: 'PPPOE',     cat: 'pppoe',     badge: 'badge-info',    ico: '🔌' },
  hotspot:   { label: 'Hotspot (Member / WiFi)', short: 'HOTSPOT',   cat: 'hotspot',   badge: 'badge-purple',  ico: '📶' },
  voucher:   { label: 'Voucher (Prabayar)',      short: 'VOUCHER',   cat: 'hotspot',   badge: 'badge-gold',    ico: '🎫' },
  static_ip: { label: 'Static IP (Dedicated)',   short: 'STATIC IP', cat: 'dedicated', badge: 'badge-warning', ico: '🏢' },
  other:     { label: 'Lainnya',                 short: 'LAINNYA',   cat: 'pppoe',     badge: 'badge-muted',   ico: '🌐' },
};

const PKG_SWATCHES = ['#4f46e5', '#2563eb', '#0284c7', '#0d9488', '#16a34a', '#d97706', '#e11d48', '#9333ea'];

const PKG_UNIT_LABELS = {
  months: 'Bulan',
  days:   'Hari',
  hours:  'Jam',
  weeks:  'Minggu',
  years:  'Tahun',
};

function _resolveAccessType(p) {
  const c = String(p.category || 'pppoe').toLowerCase();
  const raw = String(p.access_type || '').toLowerCase();
  if (c === 'dedicated') return raw === 'static_ip' ? 'static_ip' : 'static_ip';
  if (c === 'hotspot') {
    if (raw === 'hotspot' || raw === 'voucher') return raw;
    const isVcr = String(p.code || '').toUpperCase().startsWith('VCR')
      || String(p.name || '').toLowerCase().includes('voucher')
      || String(p.promo_badge || '').toLowerCase() === 'voucher'
      || Number(p.reseller_margin || 0) > 0;
    return isVcr ? 'voucher' : 'hotspot';
  }
  return PKG_ACCESS_META[raw] ? raw : 'pppoe';
}

function _formatValidityLabel(p) {
  let unit = String(p.validity_unit || 'days').toLowerCase();
  let val = Number(p.validity_value || 0);
  const days = Math.max(1, Number(p.validity_days || 30));
  if (val <= 0 || (unit === 'days' && val <= 1 && days > 1)) {
    if (days >= 360 && (days % 365) <= 5) {
      unit = 'years';
      val = Math.max(1, Math.round(days / 365));
    } else if (days >= 28 && (days % 30) <= 2) {
      unit = 'months';
      val = Math.max(1, Math.round(days / 30));
    } else if (days >= 7 && (days % 7) === 0) {
      unit = 'weeks';
      val = Math.max(1, Math.round(days / 7));
    } else {
      unit = 'days';
      val = days;
    }
  }
  return `${val} ${PKG_UNIT_LABELS[unit] || 'Hari'}`;
}

function _parseRateKbps(tok) {
  const m = String(tok || '').trim().match(/^(\d+(?:\.\d+)?)\s*([kKmMgG]?)$/);
  if (!m) return 0;
  const n = Number(m[1]);
  const u = (m[2] || 'M').toUpperCase();
  if (u === 'G') return Math.round(n * 1000000);
  if (u === 'K') return Math.round(n);
  return Math.round(n * 1000);
}

function _computeMikrotikRatePreview(p) {
  const explicit = String(p.rate_limit_str || '').trim();
  if (explicit && explicit.includes(' ')) return explicit;

  const down = Math.max(1, Number(p.speed_down_mbps || 20));
  const up = Math.max(1, Number(p.speed_up_mbps || down));
  const base = explicit || `${up}M/${down}M`;
  const burstRaw = String(p.burst_limit || '').trim();
  if (!burstRaw || burstRaw === '-') return base;

  let burstNorm = `${Math.round(up * 1.5)}M/${Math.round(down * 1.5)}M`;
  const m = burstRaw.match(/^(\d+)\s*([kKmMgG]?)\s*\/\s*(\d+)\s*([kKmMgG]?)$/);
  if (m) {
    let k1 = _parseRateKbps(m[1] + (m[2] || 'M'));
    let k2 = _parseRateKbps(m[3] + (m[4] || 'M'));
    if (k1 > k2 && down > up) [k1, k2] = [k2, k1];
    burstNorm = `${Math.max(up, Math.ceil(k1 / 1000))}M/${Math.max(down, Math.ceil(k2 / 1000))}M`;
  }
  let threshNorm = `${Math.max(1, Math.round(up * 0.75))}M/${Math.max(1, Math.round(down * 0.75))}M`;
  const tm = String(p.burst_threshold || '').trim().match(/^(\d+)\s*([kKmMgG]?)\s*\/\s*(\d+)\s*([kKmMgG]?)$/);
  if (tm) {
    let tk1 = _parseRateKbps(tm[1] + (tm[2] || 'M'));
    let tk2 = _parseRateKbps(tm[3] + (tm[4] || 'M'));
    if (tk1 > tk2 && down > up) [tk1, tk2] = [tk2, tk1];
    threshNorm = `${Math.max(1, Math.min(up, Math.floor(tk1 / 1000)))}M/${Math.max(1, Math.min(down, Math.floor(tk2 / 1000)))}M`;
  }
  let bTime = String(p.burst_time || '16/16').trim();
  if (!/^\d+\/\d+$/.test(bTime)) bTime = '16/16';
  const prio = Math.max(1, Math.min(8, Number(p.priority || (p.category === 'dedicated' ? 1 : 8))));
  return `${base} ${burstNorm} ${threshNorm} ${bTime} ${prio}`;
}

function setPackageFilter(cat) {
  _pkgCatFilter = cat;
  const vc = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
  if (vc) (Array.isArray(state.cache.packages) ? renderPackagesView(vc) : packages(vc));
}

function openPackageModalById(id) {
  const found = (state.cache.packages || []).find(x => Number(x.id) === Number(id));
  if (!found) {
    toast('Data paket tidak ditemukan. Muat ulang halaman.', 'error');
    return;
  }
  openPackageModal(found);
}

function duplicatePackageById(id) {
  const found = (state.cache.packages || []).find(x => Number(x.id) === Number(id));
  if (!found) return;
  const clone = Object.assign({}, found, {
    id: '',
    code: `${found.code}-COPY`,
    name: `${found.name} (Copy)`,
    mikrotik_profile: found.mikrotik_profile ? `${found.mikrotik_profile}-COPY` : '',
  });
  openPackageModal(clone, true);
}

async function packages(el) {
  const res = await api('packages');
  state.cache.packages = res.data || [];
  renderPackagesView(el);
}

function renderPackagesView(el) {
  const allItems = state.cache.packages || [];

  const activeItems = allItems.filter(p => Number(p.is_active ?? 1) === 1);
  const totalSubs = allItems.reduce((s, p) => s + Number(p.subscriber_count || 0), 0);
  const totalMrr = allItems.reduce((s, p) => s + Number(p.monthly_revenue_est || 0), 0);
  const topPkg = [...allItems].sort((a, b) => Number(b.subscriber_count || 0) - Number(a.subscriber_count || 0))[0];

  const q = _pkgSearch.trim().toLowerCase();
  const items = allItems.filter(p => {
    const at = _resolveAccessType(p);
    const isAct = Number(p.is_active ?? 1) === 1;
    if (_pkgCatFilter === 'inactive' && isAct) return false;
    if (_pkgCatFilter === 'all' && !isAct) return false;
    if (_pkgCatFilter === 'pppoe' && (!isAct || _resolveAccessType(p) !== 'pppoe')) return false;
    if (_pkgCatFilter === 'dedicated' && (!isAct || (p.category !== 'dedicated' && at !== 'static_ip'))) return false;
    if (_pkgCatFilter === 'hotspot' && (!isAct || (at !== 'hotspot'))) return false;
    if (_pkgCatFilter === 'voucher' && (!isAct || (at !== 'voucher'))) return false;
    if (_pkgCatFilter === 'other' && (!isAct || (at !== 'other'))) return false;
    if (q) {
      const hay = `${p.code} ${p.name} ${p.mikrotik_profile} ${p.description || ''} ${p.promo_badge || ''} ${p.address_list || ''} ${at}`.toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  });

  const cntBy = (fn) => activeItems.filter(fn).length;
  const cntInactive = allItems.filter(p => Number(p.is_active ?? 1) === 0).length;
  const catTab = (id, lbl) =>
    `<button class="btn ${_pkgCatFilter === id ? 'btn-primary' : 'btn-ghost'} btn-sm" onclick="Views.setPackageFilter('${id}')">${lbl}</button>`;

  el.innerHTML = `
    <div class="grid-kpi">
      <div class="kpi-card">
        <div class="kpi-label">Paket Aktif Dijual</div>
        <div class="kpi-value" style="color:var(--accent);margin-top:6px;">${activeItems.length} <span style="font-size:14px;color:var(--text-muted);">/ ${allItems.length} total</span></div>
        <div class="kpi-meta">PPPoE: ${cntBy(p => p.category === 'pppoe')} &bull; Static IP: ${cntBy(p => p.category === 'dedicated')} &bull; WiFi/Voucher: ${cntBy(p => p.category === 'hotspot')}</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Total Pelanggan Terdaftar</div>
        <div class="kpi-value" style="color:var(--emerald);margin-top:6px;">${totalSubs}</div>
        <div class="kpi-meta">Tersinkron ke grup EXRadius &amp; MikroTik</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Estimasi MRR Bulanan</div>
        <div class="kpi-value" style="color:var(--gold);margin-top:6px;">${fmtRp(totalMrr)}</div>
        <div class="kpi-meta">Pelanggan aktif PPPoE &amp; Dedicated Static IP</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Paket Terlaris</div>
        <div style="font-size:16px;font-weight:800;margin-top:8px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${topPkg ? esc(topPkg.name) : '-'}</div>
        <div class="kpi-meta">${topPkg ? `${topPkg.subscriber_count} pelanggan &bull; ${fmtRp(topPkg.price)}` : 'Belum ada data'}</div>
      </div>
    </div>

    <div class="toolbar" style="margin-bottom:16px;">
      <div class="toolbar-group">
        ${catTab('all', `⚡ Semua Aktif (${activeItems.length})`)}
        ${catTab('pppoe', `🔌 PPPoE (${cntBy(p => _resolveAccessType(p) === 'pppoe')})`)}
        ${catTab('dedicated', `🏢 Static IP (${cntBy(p => p.category === 'dedicated' || _resolveAccessType(p) === 'static_ip')})`)}
        ${catTab('hotspot', `📶 Hotspot (${cntBy(p => _resolveAccessType(p) === 'hotspot')})`)}
        ${catTab('voucher', `🎫 Voucher (${cntBy(p => _resolveAccessType(p) === 'voucher')})`)}
        ${cntBy(p => _resolveAccessType(p) === 'other') > 0 ? catTab('other', `🌐 Lainnya (${cntBy(p => _resolveAccessType(p) === 'other')})`) : ''}
        ${cntInactive > 0 ? catTab('inactive', `⏸ Nonaktif (${cntInactive})`) : ''}
      </div>
      <div class="toolbar-group">
        <input id="pkgSearchInput" class="input" style="width:210px;padding:7px 11px;font-size:12.5px;" placeholder="🔍 Cari nama / kode / profil..." value="${esc(_pkgSearch)}">
        <button class="btn btn-emerald btn-sm" onclick="Views.syncPackageNetwork(0)" title="Sinkronkan seluruh profil ke FreeRADIUS SQL & Router MikroTik via API">⚡ Sync Semua ke MikroTik</button>
        <button class="btn btn-ghost btn-sm" onclick="Views.openVoucherProfileModal()">📄 + Profil Voucher</button>
        <button class="btn btn-primary btn-sm" onclick="Views.openPackageModal()">+ Buat Paket Baru</button>
      </div>
    </div>

    <div class="card">
      ${items.length ? `
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Paket &amp; Kode</th>
              <th>Kategori</th>
              <th>Harga &amp; Masa Aktif</th>
              <th>Bandwidth &amp; Rate-Limit</th>
              <th>Profil, PSB &amp; FUP</th>
              <th>Pelanggan &amp; Status</th>
              <th class="text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            ${items.map(p => {
              const at = _resolveAccessType(p);
              const meta = PKG_ACCESS_META[at] || PKG_ACCESS_META.pppoe;
              const accent = /^#[0-9a-fA-F]{6}$/.test(p.accent_color || '') ? p.accent_color : '#4f46e5';
              const isHs = p.category === 'hotspot';
              const isActive = Number(p.is_active ?? 1) === 1;
              const showPortal = Number(p.show_in_portal ?? 1) === 1;
              const rateStr = p.mikrotik_rate_limit || _computeMikrotikRatePreview(p);
              const fupGb = Number(p.fup_quota_gb || 0);
              const valLabel = _formatValidityLabel(p);
              const profLbl = Number(p.use_custom_profile ?? 0) === 1 || (p.mikrotik_profile && !p.mikrotik_profile.startsWith('PROF-'))
                ? p.mikrotik_profile
                : (p.mikrotik_profile || 'Default Profil');
              const speedText = Number(p.speed_down_mbps) === Number(p.speed_up_mbps)
                ? `${p.speed_down_mbps} Mbps (1:1)`
                : `${p.speed_down_mbps}M Down / ${p.speed_up_mbps}M Up`;
              const hasFees = Number(p.reseller_margin || 0) > 0 || Number(p.biller_fee || 0) > 0 || Number(p.mitra_sales_fee || 0) > 0;

              return `
              <tr style="${!isActive ? 'opacity:0.65;' : ''}">
                <td>
                  <div style="display:flex;align-items:center;gap:7px;flex-wrap:wrap;">
                    <span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:${esc(accent)};flex-shrink:0;"></span>
                    <b style="font-size:13.5px;">${esc(p.name)}</b>
                    ${p.promo_badge ? `<span class="badge badge-success" style="font-size:9.5px;padding:1.5px 6px;">${esc(p.promo_badge)}</span>` : ''}
                    ${isActive && !showPortal ? '<span class="badge badge-muted" style="font-size:9.5px;padding:1.5px 6px;" title="Disembunyikan dari Portal Sales">Privat</span>' : ''}
                  </div>
                  <div class="text-muted" style="font-size:11px;margin-top:3px;max-width:195px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="${esc(p.description || '')}">
                    <span class="mono" style="font-weight:700;color:var(--text-secondary);">${esc(p.code)}</span>${p.description ? ` &bull; ${esc(p.description)}` : ''}
                  </div>
                </td>
                <td>
                  <span class="badge ${meta.badge}" style="font-size:10px;">${esc(meta.ico)} ${esc(meta.short)}</span>
                  <div class="text-muted" style="font-size:11px;margin-top:4px;">Maks. ${Number(p.shared_users || 1)} Perangkat</div>
                </td>
                <td>
                  ${canViewMoney() ? `
                    <div style="display:flex;align-items:baseline;gap:5px;flex-wrap:wrap;">
                      <b class="mono" style="font-size:13px;color:${esc(accent)};">${fmtRp(p.price)}</b>
                      <span class="text-muted" style="font-size:11px;">/ ${esc(valLabel)}</span>
                    </div>
                    <div style="display:flex;gap:4px;flex-wrap:wrap;margin-top:4px;">
                      <span class="badge ${Number(p.ppn_included) ? 'badge-success' : 'badge-muted'}" style="font-size:9.5px;padding:1px 6px;">${Number(p.ppn_included) ? 'Inc. PPN' : '+PPN 11%'}</span>
                      ${hasFees ? `
                        ${Number(p.reseller_margin || 0) > 0 ? `<span class="badge badge-purple mono" style="font-size:9.5px;padding:1px 5px;" title="Margin Reseller">Rsl: ${fmtRp(p.reseller_margin)}</span>` : ''}
                        ${Number(p.biller_fee || 0) > 0 ? `<span class="badge badge-info mono" style="font-size:9.5px;padding:1px 5px;" title="Fee Biller">Blr: ${fmtRp(p.biller_fee)}</span>` : ''}
                        ${Number(p.mitra_sales_fee || 0) > 0 ? `<span class="badge badge-success mono" style="font-size:9.5px;padding:1px 5px;" title="Komisi Mitra">Mtr: ${fmtRp(p.mitra_sales_fee)}</span>` : ''}
                      ` : ''}
                    </div>
                  ` : `<span class="badge badge-muted mono" style="font-size:10px;">/ ${esc(valLabel)} • 🔒 Terbatas</span>`}
                </td>
                <td>
                  <div style="font-weight:700;font-size:12px;">⚡ ${esc(speedText)}</div>
                  <div style="display:flex;align-items:center;gap:4px;margin-top:4px;">
                    <code class="mono" style="font-size:10px;padding:2px 5px;border-radius:6px;background:var(--accent-soft);color:var(--accent);max-width:148px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="${esc(rateStr)}">${esc(rateStr)}</code>
                    <button type="button" class="btn btn-ghost btn-xs" style="padding:2px 5px;" onclick="Views.copyCode('${escJs(rateStr)}')" title="Salin Rate-Limit">📋</button>
                  </div>
                </td>
                <td>
                  <div class="mono" style="font-size:11.5px;font-weight:700;">${esc(profLbl)}</div>
                  <div class="text-muted" style="font-size:11px;margin-top:3px;">
                    ${!isHs && canViewMoney()
                      ? `<span style="font-weight:600;color:${Number(p.free_installation) || Number(p.installation_fee || 0) <= 0 ? 'var(--emerald)' : 'var(--gold)'};">${Number(p.free_installation) || Number(p.installation_fee || 0) <= 0 ? 'Free PSB' : 'PSB ' + fmtRp(p.installation_fee)}</span> &bull; `
                      : ''}
                    ${fupGb > 0 ? `FUP ${fupGb}GB` : 'Unlimited'}${p.address_list ? ` &bull; <span class="mono">${esc(p.address_list)}</span>` : ''}
                  </div>
                </td>
                <td>
                  <div style="font-size:12px;white-space:nowrap;"><b>${p.subscriber_count}</b> <span class="text-muted">Plg</span></div>
                  <div style="margin-top:4px;">
                    <span class="badge ${isActive ? 'badge-success' : 'badge-muted'}" style="font-size:9.5px;padding:1.5px 6px;">${isActive ? '• ACTIVE' : '• NONAKTIF'}</span>
                  </div>
                </td>
                <td class="text-right" style="white-space:nowrap;width:1%;">
                  <button class="btn btn-emerald btn-xs" onclick="Views.syncPackageNetwork(${p.id})" title="Push profil ke FreeRADIUS & Router MikroTik">⚡ Sync</button>
                  <button class="btn btn-ghost btn-xs" onclick="Views.openPackageModalById(${p.id})">✎ Edit</button>
                  <button class="btn btn-ghost btn-xs" onclick="Views.duplicatePackageById(${p.id})" title="Duplikat Paket">📋</button>
                  <button class="btn btn-danger btn-xs" onclick="Views.deletePackage(${p.id})">Hapus</button>
                </td>
              </tr>`;
            }).join('')}
          </tbody>
        </table>
      </div>` : `<div style="text-align:center;padding:38px;color:var(--text-secondary);">Tidak ada paket yang cocok dengan filter pencarian saat ini.</div>`}
    </div>
  `;

  const sInp = document.getElementById('pkgSearchInput');
  if (sInp) {
    sInp.addEventListener('input', () => {
      _pkgSearch = sInp.value;
      renderPackagesView(el);
      const ref = document.getElementById('pkgSearchInput');
      if (ref && typeof ref.focus === 'function') {
        ref.focus();
        if (typeof ref.setSelectionRange === 'function') ref.setSelectionRange(ref.value.length, ref.value.length);
      }
    });
  }
}

function applyPackageTemplate(tpl) {
  const form = document.getElementById('pkgForm');
  if (!form) return;
  const presets = {
    home20: {
      code: 'HOME-20', name: 'INTERNET 20 MBPS', access_type: 'pppoe',
      speed_down_mbps: 20, speed_up_mbps: 10, price: 200000, validity_value: 1, validity_unit: 'months',
      installation_fee: 250000, free_installation: false, ppn_included: true,
      reseller_margin: 15000, biller_fee: 2500, mitra_sales_fee: 25000,
      accent_color: '#4f46e5', shared_users: 1, fup_quota_gb: 0, rate_limit_str: '',
      description: 'Internet fiber rumahan stabil 20 Mbps unlimited tanpa FUP.',
    },
    home50: {
      code: 'HOME-50', name: 'INTERNET 50 MBPS ULTRA', access_type: 'pppoe',
      speed_down_mbps: 50, speed_up_mbps: 25, price: 345000, validity_value: 1, validity_unit: 'months',
      installation_fee: 0, free_installation: true, ppn_included: true,
      reseller_margin: 25000, biller_fee: 3000, mitra_sales_fee: 35000,
      accent_color: '#0d9488', shared_users: 1, fup_quota_gb: 0, rate_limit_str: '25M/50M 38M/75M 19M/38M 16/16 7',
      description: 'Paket keluarga cepat 50 Mbps bebas FUP + promo gratis biaya pasang baru.',
    },
    ded100: {
      code: 'BIZ-100', name: 'DEDICATED STATIC 100 MBPS', access_type: 'static_ip',
      speed_down_mbps: 100, speed_up_mbps: 100, price: 2450000, validity_value: 1, validity_unit: 'months',
      installation_fee: 0, free_installation: true, ppn_included: false,
      reseller_margin: 150000, biller_fee: 10000, mitra_sales_fee: 200000,
      accent_color: '#d97706', shared_users: 1, fup_quota_gb: 0, rate_limit_str: '100M/100M 0/0 0/0 0/0 1 100M/100M',
      description: 'Dedicated symmetrical 1:1 SLA 99.9% dengan IP Public Static & Queue Prioritas P1.',
    },
    hs24h: {
      code: 'VCH-24H', name: 'VOUCHER WIFI 24 JAM', access_type: 'voucher',
      speed_down_mbps: 10, speed_up_mbps: 10, price: 5000, validity_value: 24, validity_unit: 'hours',
      installation_fee: 0, free_installation: true, ppn_included: true,
      reseller_margin: 1000, biller_fee: 0, mitra_sales_fee: 0,
      accent_color: '#9333ea', shared_users: 1, fup_quota_gb: 0, rate_limit_str: '10M/10M 15M/15M 7M/7M 12/12 8',
      description: 'Voucher akses WiFi prabayar 24 jam penuh tanpa batasan kuota.',
    },
  };
  const d = presets[tpl];
  if (!d) return;
  const resetFields = {
    use_custom_profile: false,
    use_address_list: false,
    mikrotik_profile: '',
    ip_pool: '',
    address_list: '',
    fup_quota_gb: 0,
    burst_limit: '',
    burst_threshold: '',
    show_in_portal: false,
  };
  Object.entries(Object.assign({}, resetFields, d)).forEach(([k, v]) => {
    const el = form.elements[k];
    if (!el) return;
    if (el.type === 'checkbox') el.checked = Boolean(v);
    else el.value = v;
  });
  if (d.accent_color && typeof window._pkgSetAccent === 'function') window._pkgSetAccent(d.accent_color);
  if (typeof window._pkgSyncUi === 'function') window._pkgSyncUi(true);
  toast(`Preset "${d.name}" diterapkan ke editor.`, 'info');
}

function openPackageModal(existing = null, isDuplicate = false) {
  const p = existing || {};
  const isEdit = Boolean(p.id) && !isDuplicate;
  const initAccess = isEdit || isDuplicate ? _resolveAccessType(p) : 'pppoe';
  const initCat = (PKG_ACCESS_META[initAccess] || PKG_ACCESS_META.pppoe).cat;
  const initAccent = /^#[0-9a-fA-F]{6}$/.test(p.accent_color || '') ? p.accent_color.toLowerCase() : '#4f46e5';

  const initValUnit = (isEdit || isDuplicate)
    ? (p.validity_unit || (initCat === 'hotspot' ? 'days' : 'months'))
    : 'months';
  const initValNum = (isEdit || isDuplicate)
    ? (Number(p.validity_value || 0) > 0 ? Number(p.validity_value) : (initValUnit === 'months' ? Math.max(1, Math.round(Number(p.validity_days || 30) / 30)) : Math.max(1, Number(p.validity_days || 30))))
    : 1;

  const initSpeedDown = (isEdit || isDuplicate) ? Number(p.speed_down_mbps || 20) : '';
  const initSpeedUp = (isEdit || isDuplicate) ? Number(p.speed_up_mbps || initSpeedDown || 20) : '';
  const initPrice = (isEdit || isDuplicate) ? Number(p.price ?? 0) : '';
  const initShared = Number(p.shared_users || 1);
  const isActive = isEdit ? Number(p.is_active ?? 1) === 1 : true;
  const showPortal = isEdit || isDuplicate ? Number(p.show_in_portal ?? 1) === 1 : false;
  const freePsb = isEdit || isDuplicate ? Boolean(Number(p.free_installation)) : (initCat === 'hotspot');
  const ppnInc = isEdit || isDuplicate ? Boolean(Number(p.ppn_included || 0)) : true;
  const useCustomProf = isEdit || isDuplicate ? (Boolean(Number(p.use_custom_profile)) || (Boolean(p.mikrotik_profile) && !String(p.mikrotik_profile).startsWith('PROF-'))) : false;
  const useAddrList = isEdit || isDuplicate ? (Boolean(Number(p.use_address_list)) || Boolean(p.address_list)) : false;
  const fupGb = Number(p.fup_quota_gb || 0);

  openModal(
    isEdit ? `Konfigurasi Paket — ${p.name}` : (isDuplicate ? `Duplikat Paket — ${p.name}` : 'Konfigurasi Paket Baru'),
    `
    <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin:-8px 0 14px;">
      <span class="text-muted" style="font-size:12px;">ISP Package Configuration Tool &bull; Sinkron otomatis ke EXRadius &amp; MikroTik</span>
      ${!isEdit ? `
      <div style="display:flex;align-items:center;gap:5px;flex-wrap:wrap;">
        <span class="text-muted" style="font-size:11px;font-weight:700;">Preset Cepat:</span>
        <button type="button" class="pkg-preset-chip" onclick="Views.applyPackageTemplate('home20')">Home 20M</button>
        <button type="button" class="pkg-preset-chip" onclick="Views.applyPackageTemplate('home50')">Home 50M</button>
        <button type="button" class="pkg-preset-chip" onclick="Views.applyPackageTemplate('ded100')">Static IP 100M</button>
        <button type="button" class="pkg-preset-chip" onclick="Views.applyPackageTemplate('hs24h')">Voucher 24H</button>
      </div>` : ''}
    </div>

    <form id="pkgForm" novalidate>
      <input type="hidden" name="id" value="${isEdit ? p.id : ''}">
      <input type="hidden" id="pkgAccentColor" name="accent_color" value="${esc(initAccent)}">
      <input type="hidden" id="pkgBurstLimit" name="burst_limit" value="${esc(p.burst_limit || '')}">
      <input type="hidden" id="pkgBurstThresh" name="burst_threshold" value="${esc(p.burst_threshold || '')}">
      <input type="hidden" id="pkgBurstTime" name="burst_time" value="${esc(p.burst_time || '16/16')}">
      <input type="hidden" id="pkgPriorityHid" name="priority" value="${Number(p.priority || (initCat === 'dedicated' ? 1 : 8))}">
      <input type="hidden" id="pkgSpeedUpHid" name="speed_up_mbps" value="${esc(initSpeedUp)}">

      <div class="pkg-cfg-layout">
        <!-- LEFT CONFIGURATION COLUMNS -->
        <div class="pkg-cfg-main">

          <!-- A. INFORMASI PAKET -->
          <div class="pkg-cfg-card">
            <div class="pkg-cfg-card-head">
              <div class="pkg-cfg-head-left">
                <span class="pkg-cfg-icon" style="background:rgba(79,70,229,0.12);color:#4f46e5;">ⓘ</span>
                <span class="pkg-cfg-title">A. INFORMASI PAKET</span>
              </div>
              <span class="mono text-muted" id="pkgCodeBadge" style="font-size:11px;">Kode otomatis</span>
            </div>

            <div class="form-group">
              <label class="form-label">Nama Paket <span style="color:var(--rose);">*</span></label>
              <input id="pkgName" class="input" name="name" required value="${esc(p.name || '')}" placeholder="CONTOH: INTERNET 20 MBPS" autocomplete="off">
            </div>

            <div class="form-grid" style="margin-top:4px;">
              <div class="form-group">
                <label class="form-label">Type Akses <span style="color:var(--rose);">*</span></label>
                <select id="pkgAccessType" class="input" name="access_type">
                  ${Object.entries(PKG_ACCESS_META).map(([k, m]) =>
                    `<option value="${k}" ${initAccess === k ? 'selected' : ''}>${esc(m.label)}</option>`
                  ).join('')}
                </select>
              </div>
              <div class="form-group">
                <label class="form-label">Kecepatan (Mbps) <span style="color:var(--rose);">*</span></label>
                <div class="pkg-inline-unit-wrap">
                  <input id="pkgSpeedDown" class="input mono" type="number" min="1" max="100000" name="speed_down_mbps" required value="${esc(initSpeedDown)}" placeholder="Contoh: 20">
                  <span class="pkg-inline-suffix">Mbps</span>
                </div>
                <div class="pkg-preset-chips">
                  <span class="text-muted" style="font-size:10.5px;">Preset Cepat:</span>
                  ${[10, 20, 30, 50, 100].map(sp =>
                    `<button type="button" class="pkg-preset-chip" data-speed-preset="${sp}">${sp}M</button>`
                  ).join('')}
                </div>
              </div>
            </div>

            <div class="form-group" style="margin-top:4px;">
              <label class="form-label">Deskripsi Singkat</label>
              <input id="pkgDesc" class="input" name="description" value="${esc(p.description || '')}" placeholder="Keterangan singkat paket ini...">
            </div>

            <div class="form-group" style="margin-bottom:2px;">
              <label class="form-label">Warna Aksen Paket (Tema Kartu &amp; Preview)</label>
              <div class="pkg-swatch-row" id="pkgSwatchRow">
                ${PKG_SWATCHES.map(hex => `
                  <button type="button" class="pkg-swatch-btn ${initAccent === hex ? 'active' : ''}" data-swatch="${hex}" style="background:${hex};" title="Warna ${hex}">${initAccent === hex ? '✓' : ''}</button>
                `).join('')}
                <input type="color" id="pkgColorPicker" class="pkg-swatch-picker" value="${esc(initAccent)}" title="Pilih warna custom">
              </div>
            </div>
          </div>

          <!-- B. KONFIGURASI MIKROTIK -->
          <div class="pkg-cfg-card">
            <div class="pkg-cfg-card-head">
              <div class="pkg-cfg-head-left">
                <span class="pkg-cfg-icon" style="background:rgba(37,99,235,0.12);color:#2563eb;">🖧</span>
                <span class="pkg-cfg-title">B. KONFIGURASI MIKROTIK</span>
              </div>
              <button type="button" id="btnToggleAdvGen" class="btn btn-ghost btn-sm" style="font-size:11.5px;border-color:var(--border-strong);color:var(--accent);">⚙ Advanced Generator</button>
            </div>

            <div class="form-group">
              <label class="form-label">
                <span>Rate Limit <span class="text-muted" title="Format MikroTik Queue: rx/tx [burst-rx/tx thresh-rx/tx time prio min-rx/tx]">ⓘ</span></span>
                <span id="pkgRateComputedBadge" class="mono text-muted" style="font-size:10.5px;"></span>
              </label>
              <div style="display:flex;gap:8px;align-items:center;">
                <input id="pkgRateStr" class="input mono" name="rate_limit_str" value="${esc(p.rate_limit_str || '')}" placeholder="Contoh: 4M/4M 0/0 0/0 0/0 8 0/0" autocomplete="off">
                <button type="button" id="btnCopyRateStr" class="btn btn-ghost btn-icon" title="Salin Rate Limit">📋</button>
              </div>
              <div class="text-muted" style="font-size:11px;margin-top:4px;">⚡ Jika dikosongkan, EXRadius otomatis menerapkan <b>Default Profil</b> sesuai Kecepatan.</div>
            </div>

            <!-- Inline Collapsible Advanced Generator -->
            <div id="pkgAdvGenBox" class="pkg-adv-gen-box" style="display:none;">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
                <span style="font-size:11.5px;font-weight:800;color:var(--accent);">⚙ Advanced MikroTik Rate-Limit &amp; Burst Generator</span>
                <button type="button" id="btnApplyAdvGen" class="btn btn-primary btn-sm" style="padding:4px 10px;font-size:11px;">✓ Terapkan ke Rate Limit</button>
              </div>
              <div class="form-grid">
                <div class="form-group" style="margin-bottom:6px;">
                  <label class="form-label">Upload Limit (Mbps)</label>
                  <input id="advGenUp" class="input mono" type="number" min="1" max="100000" value="${esc(initSpeedUp || initSpeedDown || 20)}">
                </div>
                <div class="form-group" style="margin-bottom:6px;">
                  <label class="form-label">Priority Queue (1–8)</label>
                  <select id="advGenPrio" class="input">
                    ${[1,2,3,4,5,6,7,8].map(n => `<option value="${n}" ${Number(p.priority || (initCat === 'dedicated' ? 1 : 8)) === n ? 'selected' : ''}>Priority ${n}${n === 1 ? ' (Tertinggi)' : (n === 8 ? ' (Standar)' : '')}</option>`).join('')}
                  </select>
                </div>
                <div class="form-group" style="margin-bottom:6px;">
                  <label class="form-label">Burst Ratio (+%)</label>
                  <select id="advGenBurstPct" class="input">
                    <option value="0">Tanpa Burst (0/0)</option>
                    <option value="25">+25% Burst</option>
                    <option value="50" selected>+50% Burst (Rekomendasi)</option>
                    <option value="100">+100% Double Burst</option>
                  </select>
                </div>
                <div class="form-group" style="margin-bottom:6px;">
                  <label class="form-label">Burst Time (dtk Up/Down)</label>
                  <input id="advGenBurstTime" class="input mono" value="${esc(p.burst_time || '16/16')}" placeholder="16/16">
                </div>
              </div>
            </div>

            <div class="form-grid" style="margin-top:12px;">
              <div id="pkgOptCardProf" class="pkg-option-card ${useCustomProf ? 'active' : ''}">
                <label class="pkg-option-card-head">
                  <span>
                    <strong style="display:block;font-size:12px;">MikroTik Group / Profil Khusus</strong>
                    <span class="text-muted" style="font-size:11px;">Default otomatis: Menggunakan nama paket / profil standar MikroTik.</span>
                  </span>
                  <input type="checkbox" id="chkCustomProfile" name="use_custom_profile" value="1" ${useCustomProf ? 'checked' : ''} style="width:16px;height:16px;accent-color:var(--accent);flex-shrink:0;margin-top:2px;">
                </label>
                <div id="pkgCustomProfFields" style="display:${useCustomProf ? 'block' : 'none'};margin-top:10px;padding-top:10px;border-top:1px dashed var(--border);">
                  <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;margin-bottom:6px;">
                    <span class="form-label" style="margin:0;">Nama Group &amp; IP Pool</span>
                  </div>
                  <div id="comboPkgProfile" class="combo-wrap" style="margin-bottom:6px;">
                    <input id="pkgProfile" class="input mono" name="mikrotik_profile" autocomplete="off" value="${esc(p.mikrotik_profile || '')}" placeholder="PROF-CUSTOM-20M" style="font-size:12px;">
                    <button type="button" class="combo-toggle" id="btnToggleProfCombo">▾</button>
                    <div id="menuPkgProfile" class="combo-menu"></div>
                  </div>
                  <div id="comboPkgPool" class="combo-wrap">
                    <input id="pkgPool" class="input mono" name="ip_pool" autocomplete="off" value="${esc(p.ip_pool || '')}" placeholder="POOL-PPPOE" style="font-size:12px;">
                    <button type="button" class="combo-toggle" id="btnTogglePoolCombo">▾</button>
                    <div id="menuPkgPool" class="combo-menu"></div>
                  </div>
                </div>
              </div>

              <div id="pkgOptCardAddr" class="pkg-option-card ${useAddrList ? 'active' : ''}">
                <label class="pkg-option-card-head">
                  <span>
                    <strong style="display:block;font-size:12px;">MikroTik Address List (Opsional)</strong>
                    <span class="text-muted" style="font-size:11px;">Untuk aturan firewall mangle / routing khusus pelanggan.</span>
                  </span>
                  <input type="checkbox" id="chkAddressList" name="use_address_list" value="1" ${useAddrList ? 'checked' : ''} style="width:16px;height:16px;accent-color:var(--accent);flex-shrink:0;margin-top:2px;">
                </label>
                <div id="pkgAddrListFields" style="display:${useAddrList ? 'block' : 'none'};margin-top:10px;padding-top:10px;border-top:1px dashed var(--border);">
                  <label class="form-label" style="margin-bottom:4px;">Nama Address List (RADIUS Framed)</label>
                  <input id="pkgAddrListInput" class="input mono" name="address_list" value="${esc(p.address_list || '')}" placeholder="Contoh: VIP-ROUTING / GAME-QUEUE" style="font-size:12px;">
                </div>
              </div>
            </div>
          </div>

          <!-- C. LIMITASI & MASA AKTIF -->
          <div class="pkg-cfg-card">
            <div class="pkg-cfg-card-head">
              <div class="pkg-cfg-head-left">
                <span class="pkg-cfg-icon" style="background:rgba(217,119,6,0.12);color:#d97706;">◷</span>
                <span class="pkg-cfg-title">C. LIMITASI &amp; MASA AKTIF</span>
              </div>
            </div>

            <div class="form-grid">
              <div class="form-group">
                <label class="form-label">Masa Aktif <span style="color:var(--rose);">*</span></label>
                <div style="display:flex;gap:8px;">
                  <input id="pkgValidityVal" class="input mono" type="number" min="1" max="3650" name="validity_value" value="${initValNum}" style="width:86px;flex-shrink:0;">
                  <select id="pkgValidityUnit" class="input" name="validity_unit" style="flex:1;">
                    ${Object.entries(PKG_UNIT_LABELS).map(([k, lbl]) =>
                      `<option value="${k}" ${initValUnit === k ? 'selected' : ''}>${lbl}</option>`
                    ).join('')}
                  </select>
                </div>
              </div>
              <div class="form-group">
                <label class="form-label">Shared Device (Batas Perangkat Simultan) <span style="color:var(--rose);">*</span></label>
                <div style="display:flex;align-items:center;gap:8px;">
                  <input id="pkgSharedUsers" class="input mono" type="number" min="1" max="50" name="shared_users" value="${initShared}" style="width:86px;flex-shrink:0;">
                  <span class="text-muted" style="font-size:12px;">Perangkat (HP/Laptop) bersamaan</span>
                </div>
              </div>
            </div>

            <div id="pkgSharedInfoBox" class="pkg-info-box"></div>

            <label class="pkg-toggle-row">
              <span class="inv-switch">
                <input type="checkbox" id="pkgIsActive" name="is_active" value="1" ${isActive ? 'checked' : ''}>
                <span class="inv-switch-slider"></span>
              </span>
              <span>
                <strong style="display:block;font-size:12.5px;">Paket Aktif</strong>
                <span class="text-muted" style="font-size:11px;">Pelanggan bisa berlangganan paket ini.</span>
              </span>
            </label>

            <label class="pkg-toggle-row">
              <span class="inv-switch">
                <input type="checkbox" id="pkgShowPortal" name="show_in_portal" value="1" ${showPortal ? 'checked' : ''}>
                <span class="inv-switch-slider"></span>
              </span>
              <span>
                <strong style="display:block;font-size:12.5px;">Tampilkan di Portal Sales</strong>
                <span class="text-muted" style="font-size:11px;">Hanya paket aktif yang dicentang ini yang dapat dipilih oleh Sales/Afiliasi saat membuat booking.</span>
              </span>
            </label>
          </div>

          <!-- D. HARGA JUAL, PPN, PSB & FUP -->
          <div class="pkg-cfg-card">
            <div class="pkg-cfg-card-head">
              <div class="pkg-cfg-head-left">
                <span class="pkg-cfg-icon" style="background:rgba(16,185,129,0.12);color:#10b981;">Rp</span>
                <span class="pkg-cfg-title">D. HARGA JUAL, BIAYA PSB &amp; KUOTA</span>
              </div>
              <span id="pkgMonthlyTotalBadge" class="badge badge-success mono" style="font-size:10.5px;">Rp 0</span>
            </div>

            <div class="form-grid">
              <div class="form-group">
                <label class="form-label">Harga Jual Paket <span style="color:var(--rose);">*</span></label>
                <div class="pkg-inline-unit-wrap">
                  <span class="pkg-inline-prefix">Rp</span>
                  <input id="pkgPrice" class="input mono" type="number" min="0" required name="price" value="${esc(initPrice)}" placeholder="Contoh: 150000">
                </div>
              </div>
              <div class="form-group">
                <label class="form-label">Kode Paket <span class="text-muted" style="font-weight:500;">Otomatis jika kosong</span></label>
                <input id="pkgCode" class="input mono" name="code" value="${esc(p.code || '')}" placeholder="AUTO (misal HOME-20)" style="text-transform:uppercase;">
              </div>

              <div class="form-group full" style="margin-bottom:4px;">
                <label class="pkg-toggle-row" style="margin-top:0;">
                  <span class="inv-switch">
                    <input type="checkbox" id="pkgPpnInc" name="ppn_included" value="1" ${ppnInc ? 'checked' : ''}>
                    <span class="inv-switch-slider"></span>
                  </span>
                  <span>
                    <strong style="display:block;font-size:12.5px;">Harga Sudah Termasuk PPN 11%</strong>
                    <span class="text-muted" style="font-size:11px;">Jika dimatikan, invoice otomatis menambahkan pajak PPN 11% di atas harga dasar.</span>
                  </span>
                </label>
              </div>

              <div id="pkgPsbRow" class="form-group" style="${initCat === 'hotspot' ? 'display:none;' : ''}">
                <label class="form-label">Biaya Pasang Baru / PSB (Rp)</label>
                <div class="pkg-inline-unit-wrap">
                  <span class="pkg-inline-prefix">Rp</span>
                  <input id="pkgPsbFee" class="input mono" type="number" min="0" name="installation_fee" value="${freePsb ? 0 : (p.installation_fee ?? 250000)}" ${freePsb ? 'readonly' : ''}>
                </div>
              </div>
              <div id="pkgPsbPromoRow" class="form-group" style="justify-content:flex-end;${initCat === 'hotspot' ? 'display:none;' : ''}">
                <label class="pkg-toggle-row" style="margin-top:0;padding:8px 12px;">
                  <span class="inv-switch">
                    <input type="checkbox" id="pkgFreePsb" name="free_installation" value="1" ${freePsb ? 'checked' : ''}>
                    <span class="inv-switch-slider"></span>
                  </span>
                  <span style="font-size:12px;font-weight:700;color:var(--emerald);">Gratis Pasang Baru (PSB Rp 0)</span>
                </label>
              </div>

              <div class="form-group">
                <label class="form-label">Kuota FUP (GB) <span class="text-muted" style="font-weight:500;">0 = Unlimited</span></label>
                <input id="pkgFupQuota" class="input mono" type="number" min="0" name="fup_quota_gb" value="${fupGb}">
              </div>
              <div class="form-group" id="pkgFupSpeedWrap" style="${fupGb > 0 ? '' : 'opacity:0.55;'}">
                <label class="form-label">Kecepatan Setelah FUP (Down / Up Mbps)</label>
                <div style="display:flex;gap:6px;">
                  <input id="pkgFupDown" class="input mono" type="number" min="0" name="fup_speed_down_mbps" value="${p.fup_speed_down_mbps || 10}" placeholder="Down" ${fupGb > 0 ? '' : 'disabled'}>
                  <input id="pkgFupUp" class="input mono" type="number" min="0" name="fup_speed_up_mbps" value="${p.fup_speed_up_mbps || 5}" placeholder="Up" ${fupGb > 0 ? '' : 'disabled'}>
                </div>
              </div>

              <div class="form-group">
                <label class="form-label">Badge Promo <span class="text-muted" style="font-weight:500;">Opsional</span></label>
                <input class="input" name="promo_badge" value="${esc(p.promo_badge || '')}" placeholder="Contoh: TERLARIS / HEMAT">
              </div>
              <div class="form-group">
                <label class="form-label">Target SLA Jaringan (%)</label>
                <input id="pkgSla" class="input mono" type="number" step="0.1" min="90" max="100" name="sla_percent" value="${p.sla_percent ?? (initCat === 'dedicated' ? 99.9 : 99.0)}">
              </div>
            </div>

            <!-- SUB-PANEL KOMISI & FEE MITRA / BILLER / RESELLER -->
            <div class="pkg-partner-fee-box">
              <div class="pkg-partner-fee-head">
                <div style="display:flex;align-items:center;gap:7px;">
                  <span style="font-size:15px;">🤝</span>
                  <div>
                    <div style="font-size:11.5px;font-weight:800;letter-spacing:0.04em;color:var(--emerald);text-transform:uppercase;">Fee Mitra / Biller / Reseller</div>
                    <div class="text-muted" style="font-size:10.5px;">Otomatis dipakai saat Reseller beli paket/voucher, Loket Biller bayar tagihan, atau Mitra closing PSB</div>
                  </div>
                </div>
                <div class="pkg-preset-chips" style="margin-top:0;">
                  <button type="button" class="pkg-preset-chip" data-fee-pct="5" title="Set Fee Reseller 5% & Mitra 10%">5%</button>
                  <button type="button" class="pkg-preset-chip" data-fee-pct="10" title="Set Fee Reseller 10% & Mitra 15%">10%</button>
                  <button type="button" class="pkg-preset-chip" data-fee-biller="2500" title="Set Fee Loket Biller Rp 2.500">Biller 2.5K</button>
                  <button type="button" class="pkg-preset-chip" data-fee-reset="1" title="Reset semua fee ke Rp 0">Reset 0</button>
                </div>
              </div>

              <div class="pkg-fee-grid">
                <div class="form-group" style="margin-bottom:0;">
                  <label class="form-label">
                    <span>Fee Reseller / Margin</span>
                    <span id="lblResellerPct" class="mono text-muted" style="font-size:10px;">0%</span>
                  </label>
                  <div class="pkg-inline-unit-wrap">
                    <span class="pkg-inline-prefix">Rp</span>
                    <input id="pkgResellerMargin" class="input mono" type="number" min="0" step="100" name="reseller_margin" value="${Number(p.reseller_margin ?? 0)}" placeholder="0">
                  </div>
                </div>
                <div class="form-group" style="margin-bottom:0;">
                  <label class="form-label">
                    <span>Fee Loket Biller</span>
                    <span class="text-muted" style="font-size:10px;font-weight:500;">0 = Default</span>
                  </label>
                  <div class="pkg-inline-unit-wrap">
                    <span class="pkg-inline-prefix">Rp</span>
                    <input id="pkgBillerFee" class="input mono" type="number" min="0" step="100" name="biller_fee" value="${Number(p.biller_fee ?? 0)}" placeholder="0">
                  </div>
                </div>
                <div class="form-group" style="margin-bottom:0;">
                  <label class="form-label">
                    <span>Fee Mitra / Sales PSB</span>
                    <span id="lblMitraPct" class="mono text-muted" style="font-size:10px;">Closing</span>
                  </label>
                  <div class="pkg-inline-unit-wrap">
                    <span class="pkg-inline-prefix">Rp</span>
                    <input id="pkgMitraFee" class="input mono" type="number" min="0" step="500" name="mitra_sales_fee" value="${Number(p.mitra_sales_fee ?? 0)}" placeholder="0">
                  </div>
                </div>
              </div>

              <div id="pkgFeeCalcBar" class="pkg-fee-calc-bar"></div>
              <div id="pkgFeeSimNote" class="text-muted" style="font-size:11px;margin-top:8px;line-height:1.45;"></div>
            </div>
          </div>

        </div>

        <!-- RIGHT STICKY COLUMN: E. PREVIEW VISUAL -->
        <div class="pkg-cfg-preview-col">
          <div class="pkg-preview-eyebrow">E. PREVIEW VISUAL</div>
          <div id="pkgLivePreviewCard" class="pkg-preview-card" style="border-top-color:${esc(initAccent)};"></div>
          <label class="pkg-info-box" style="margin-top:2px;cursor:pointer;display:flex;align-items:flex-start;gap:8px;">
            <input type="checkbox" id="pkgSyncRoutersChk" checked style="margin-top:2px;accent-color:var(--emerald);">
            <span id="pkgRadiusSummaryText" style="font-size:11px;">Sinkronisasi real ke <b>FreeRADIUS SQL</b> (<code>radgroupcheck</code>/<code>radgroupreply</code>) &amp; push profil ke <b>Router MikroTik API</b> saat disimpan.</span>
          </label>
        </div>
      </div>

      <!-- STICKY FOOTER BAR -->
      <div class="modal-footer-bar" style="justify-content:space-between;flex-wrap:wrap;">
        <div id="pkgValidationPill" class="pkg-valid-pill warn">⚠ Lengkapi Nama Paket, Kecepatan, dan Harga Jual</div>
        <div style="display:flex;align-items:center;gap:10px;margin-left:auto;">
          <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
          <button id="btnSavePkg" type="submit" class="btn btn-primary">Lanjutkan Simpan &gt;</button>
        </div>
      </div>
    </form>
  `,
    1020
  );

  // Elements
  const form = document.getElementById('pkgForm');
  const elName = document.getElementById('pkgName');
  const elAccess = document.getElementById('pkgAccessType');
  const elSpeedDown = document.getElementById('pkgSpeedDown');
  const elSpeedUpHid = document.getElementById('pkgSpeedUpHid');
  const elDesc = document.getElementById('pkgDesc');
  const elAccentHid = document.getElementById('pkgAccentColor');
  const elColorPicker = document.getElementById('pkgColorPicker');
  const elRateStr = document.getElementById('pkgRateStr');
  const elAdvGenBox = document.getElementById('pkgAdvGenBox');
  const elAdvUp = document.getElementById('advGenUp');
  const elAdvPrio = document.getElementById('advGenPrio');
  const elAdvBurstPct = document.getElementById('advGenBurstPct');
  const elAdvBurstTime = document.getElementById('advGenBurstTime');
  const elBurstHid = document.getElementById('pkgBurstLimit');
  const elThreshHid = document.getElementById('pkgBurstThresh');
  const elTimeHid = document.getElementById('pkgBurstTime');
  const elPrioHid = document.getElementById('pkgPriorityHid');

  const chkCustomProf = document.getElementById('chkCustomProfile');
  const wrapCustomProf = document.getElementById('pkgCustomProfFields');
  const cardCustomProf = document.getElementById('pkgOptCardProf');
  const elProf = document.getElementById('pkgProfile');
  const elPool = document.getElementById('pkgPool');

  const chkAddrList = document.getElementById('chkAddressList');
  const wrapAddrList = document.getElementById('pkgAddrListFields');
  const cardAddrList = document.getElementById('pkgOptCardAddr');
  const elAddrList = document.getElementById('pkgAddrListInput');

  const elValNum = document.getElementById('pkgValidityVal');
  const elValUnit = document.getElementById('pkgValidityUnit');
  const elShared = document.getElementById('pkgSharedUsers');
  const elIsActive = document.getElementById('pkgIsActive');
  const elShowPortal = document.getElementById('pkgShowPortal');

  const elPrice = document.getElementById('pkgPrice');
  const elCode = document.getElementById('pkgCode');
  const elPpn = document.getElementById('pkgPpnInc');
  const elFreePsb = document.getElementById('pkgFreePsb');
  const elPsbFee = document.getElementById('pkgPsbFee');
  const elFup = document.getElementById('pkgFupQuota');
  const elFupDown = document.getElementById('pkgFupDown');
  const elFupUp = document.getElementById('pkgFupUp');
  const elFupWrap = document.getElementById('pkgFupSpeedWrap');
  const elResellerMargin = document.getElementById('pkgResellerMargin');
  const elBillerFee = document.getElementById('pkgBillerFee');
  const elMitraFee = document.getElementById('pkgMitraFee');

  let upSpeedLinkedToDown = !((isEdit || isDuplicate) && Number(p.speed_up_mbps || 0) !== Number(p.speed_down_mbps || 0));

  function setAccentColor(hex) {
    const clean = /^#[0-9a-fA-F]{6}$/.test(hex || '') ? hex.toLowerCase() : '#4f46e5';
    elAccentHid.value = clean;
    if (elColorPicker) elColorPicker.value = clean;
    document.querySelectorAll('#pkgSwatchRow .pkg-swatch-btn').forEach(btn => {
      const isMatch = btn.getAttribute('data-swatch') === clean;
      btn.classList.toggle('active', isMatch);
      btn.textContent = isMatch ? '✓' : '';
    });
    syncPkgUi(false);
  }

  function syncPkgUi(onAccessChange = false) {
    const at = elAccess.value || 'pppoe';
    const meta = PKG_ACCESS_META[at] || PKG_ACCESS_META.pppoe;
    const isHs = meta.cat === 'hotspot';
    const isDed = meta.cat === 'dedicated';

    document.getElementById('pkgPsbRow').style.display = isHs ? 'none' : '';
    document.getElementById('pkgPsbPromoRow').style.display = isHs ? 'none' : '';

    if (onAccessChange && !isEdit) {
      elPrioHid.value = isDed ? '1' : '8';
      if (elAdvPrio) elAdvPrio.value = elPrioHid.value;
      document.getElementById('pkgSla').value = isDed ? '99.9' : (isHs ? '98.5' : '99.0');
      if (!elPool.value.trim() || ['POOL-PPPOE', 'POOL-HOTSPOT', 'POOL-DEDICATED'].includes(elPool.value.trim())) {
        elPool.value = isHs ? 'POOL-HOTSPOT' : (isDed ? 'POOL-DEDICATED' : 'POOL-PPPOE');
      }
      if (isHs) {
        elFreePsb.checked = true;
        elPsbFee.value = 0;
        if (at === 'voucher') {
          elValNum.value = 24;
          elValUnit.value = 'hours';
        }
      } else {
        elValNum.value = 1;
        elValUnit.value = 'months';
        if (isDed) {
          elFreePsb.checked = true;
          elPsbFee.value = 0;
        }
      }
    }

    if (elFreePsb.checked || isHs) {
      elPsbFee.value = 0;
      elPsbFee.readOnly = true;
    } else {
      elPsbFee.readOnly = false;
    }

    const hasFup = Number(elFup.value || 0) > 0;
    elFupDown.disabled = !hasFup;
    elFupUp.disabled = !hasFup;
    elFupWrap.style.opacity = hasFup ? '1' : '0.55';

    // Toggle cards visibility
    wrapCustomProf.style.display = chkCustomProf.checked ? 'block' : 'none';
    cardCustomProf.classList.toggle('active', chkCustomProf.checked);
    wrapAddrList.style.display = chkAddrList.checked ? 'block' : 'none';
    cardAddrList.classList.toggle('active', chkAddrList.checked);

    // Highlight matching speed chip
    const spdDownVal = Number(elSpeedDown.value || 0);
    document.querySelectorAll('[data-speed-preset]').forEach(ch => {
      ch.classList.toggle('active', Number(ch.getAttribute('data-speed-preset')) === spdDownVal);
    });
    if (upSpeedLinkedToDown && spdDownVal > 0) {
      elSpeedUpHid.value = String(spdDownVal);
      if (elAdvUp) elAdvUp.value = String(spdDownVal);
    }

    const effUp = Math.max(1, Number(elSpeedUpHid.value || spdDownVal || 1));
    const effDown = Math.max(1, spdDownVal || 1);

    // Shared device smart notice
    const sharedCnt = Math.max(1, Number(elShared.value || 1));
    const sharedBox = document.getElementById('pkgSharedInfoBox');
    if (sharedBox) {
      sharedBox.innerHTML = sharedCnt === 1
        ? `<span style="font-size:14px;flex-shrink:0;">🔒</span><div><strong style="display:block;color:var(--text-primary);">Batas Simultan 1 Perangkat (Port-Limit &amp; Simultaneous-Use)</strong>Hanya 1 HP/Laptop yang dapat login bersamaan. Perangkat kedua akan ditolak seketika oleh router MikroTik dan EXRadius.</div>`
        : `<span style="font-size:14px;flex-shrink:0;">👥</span><div><strong style="display:block;color:var(--text-primary);">Multi-Device (${sharedCnt} Perangkat Simultan)</strong>Maksimal <b>${sharedCnt} perangkat</b> dapat terhubung bersamaan menggunakan akun yang sama pada router MikroTik &amp; EXRadius.</div>`;
    }

    // Price & PPN calculation
    const rawPriceStr = String(elPrice.value ?? '').trim();
    const hasPrice = rawPriceStr !== '' && !Number.isNaN(Number(rawPriceStr)) && Number(rawPriceStr) >= 0;
    const priceNum = hasPrice ? Number(rawPriceStr) : 0;
    const ppnNet = elPpn.checked ? priceNum : Math.round(priceNum * 1.11);
    const totalBadge = document.getElementById('pkgMonthlyTotalBadge');
    if (totalBadge) {
      totalBadge.textContent = elPpn.checked ? `${fmtRp(priceNum)} (Net)` : `${fmtRp(ppnNet)} (+PPN 11%)`;
    }

    // Fee Mitra / Biller / Reseller Live Calculator
    const fReseller = Math.max(0, Number(elResellerMargin ? elResellerMargin.value : 0));
    const fBiller = Math.max(0, Number(elBillerFee ? elBillerFee.value : 0));
    const fMitra = Math.max(0, Number(elMitraFee ? elMitraFee.value : 0));
    const resellerModal = Math.max(0, priceNum - fReseller);
    const resellerPct = priceNum > 0 ? Math.round((fReseller / priceNum) * 1000) / 10 : 0;
    const mitraPct = priceNum > 0 ? Math.round((fMitra / priceNum) * 1000) / 10 : 0;
    const feeInvalid = (fReseller > priceNum) || (priceNum > 0 && fBiller > priceNum);

    const lblResPct = document.getElementById('lblResellerPct');
    if (lblResPct) lblResPct.textContent = priceNum > 0 ? `${resellerPct}%` : 'Rp';
    const lblMitraPct = document.getElementById('lblMitraPct');
    if (lblMitraPct) lblMitraPct.textContent = (priceNum > 0 && fMitra > 0) ? `${mitraPct}%` : 'Closing';

    const feeCalcBar = document.getElementById('pkgFeeCalcBar');
    if (feeCalcBar) {
      feeCalcBar.innerHTML = `
        <div class="pkg-fee-calc-col">
          <div class="text-muted" style="font-size:10px;font-weight:700;text-transform:uppercase;">Harga Jual</div>
          <div class="mono" style="font-size:13.5px;font-weight:800;margin-top:2px;">${fmtRp(priceNum)}</div>
        </div>
        <div class="pkg-fee-calc-col">
          <div style="font-size:10px;font-weight:700;text-transform:uppercase;color:${feeInvalid ? 'var(--rose)' : '#4f46e5'};">Margin Reseller ${priceNum > 0 ? `(${resellerPct}%)` : ''}</div>
          <div class="mono" style="font-size:13.5px;font-weight:800;margin-top:2px;color:${feeInvalid ? 'var(--rose)' : '#4f46e5'};">${fmtRp(fReseller)}</div>
        </div>
        <div class="pkg-fee-calc-col">
          <div style="font-size:10px;font-weight:700;text-transform:uppercase;color:var(--emerald);">Modal Reseller / Net ISP</div>
          <div class="mono" style="font-size:13.5px;font-weight:800;margin-top:2px;color:${fReseller > priceNum ? 'var(--rose)' : 'var(--emerald)'};">${fReseller > priceNum ? '⚠ Melebihi Harga' : fmtRp(resellerModal)}</div>
        </div>
      `;
    }
    const feeSimNote = document.getElementById('pkgFeeSimNote');
    if (feeSimNote) {
      if (feeInvalid) {
        feeSimNote.innerHTML = `<span style="color:var(--rose);font-weight:700;">⚠ Fee Reseller atau Loket Biller tidak boleh melebihi Harga Jual Paket (${fmtRp(priceNum)}).</span>`;
      } else {
        const parts = [];
        if (fReseller > 0) parts.push(`<b>Reseller</b> dipotong saldo <b>${fmtRp(resellerModal)}</b> (untung <b>${fmtRp(fReseller)}</b>)`);
        if (fBiller > 0) parts.push(`<b>Loket Biller</b> mendapat komisi <b>${fmtRp(fBiller)}</b>/tagihan`);
        else parts.push(`<b>Loket Biller</b> memakai tarif default agen (Rp 0 = ikuti profil loket)`);
        if (fMitra > 0) parts.push(`<b>Mitra Sales</b> mendapat insentif closing <b>${fmtRp(fMitra)}</b>`);
        feeSimNote.innerHTML = `💡 ${parts.join(' &bull; ')}.`;
      }
    }

    // Auto code preview badge
    const codeVal = elCode.value.trim().toUpperCase();
    const codeBadge = document.getElementById('pkgCodeBadge');
    if (codeBadge) {
      codeBadge.textContent = codeVal ? `Kode: ${codeVal}` : 'Kode otomatis dari nama paket';
    }

    // Rate limit preview badge
    const typedRate = elRateStr.value.trim();
    const computedRate = typedRate || _computeMikrotikRatePreview({
      category: meta.cat,
      speed_down_mbps: effDown,
      speed_up_mbps: effUp,
      burst_limit: elBurstHid.value,
      burst_threshold: elThreshHid.value,
      burst_time: elTimeHid.value,
      priority: elPrioHid.value,
      rate_limit_str: typedRate,
    });
    const rateBadge = document.getElementById('pkgRateComputedBadge');
    if (rateBadge) {
      rateBadge.textContent = spdDownVal > 0 || typedRate ? `Aktif: ${computedRate}` : '';
    }

    // Validation status pill
    const hasName = elName.value.trim().length > 0;
    const hasSpeed = spdDownVal > 0 || typedRate.length > 0;
    const isValid = hasName && hasSpeed && hasPrice && !feeInvalid;
    const valPill = document.getElementById('pkgValidationPill');
    if (valPill) {
      if (isValid) {
        valPill.className = 'pkg-valid-pill ok';
        valPill.innerHTML = '✓ Siap Disimpan &amp; Sync ke MikroTik / EXRadius';
      } else if (feeInvalid) {
        valPill.className = 'pkg-valid-pill warn';
        valPill.textContent = '⚠ Periksa kembali Fee Reseller / Biller agar tidak melebihi Harga Jual';
      } else {
        const missing = [];
        if (!hasName) missing.push('Nama Paket');
        if (!hasSpeed) missing.push('Kecepatan');
        if (!hasPrice) missing.push('Harga Jual');
        valPill.className = 'pkg-valid-pill warn';
        valPill.textContent = `⚠ Lengkapi ${missing.join(', ')}`;
      }
    }

    // Right column E. PREVIEW VISUAL
    const accent = elAccentHid.value || '#4f46e5';
    const previewCard = document.getElementById('pkgLivePreviewCard');
    const unitTxt = PKG_UNIT_LABELS[elValUnit.value] || 'Bulan';
    const valCount = Math.max(1, Number(elValNum.value || 1));
    const profText = (chkCustomProf.checked && elProf.value.trim()) ? elProf.value.trim() : 'Default Profil';
    const addrText = (chkAddrList.checked && elAddrList.value.trim()) ? elAddrList.value.trim() : '';
    const act = elIsActive.checked;
    const speedDisplay = spdDownVal > 0
      ? (effUp !== spdDownVal ? `${spdDownVal}M Down / ${effUp}M Up` : `${spdDownVal} Mbps`)
      : '0 Mbps (Belum diisi)';

    if (previewCard) {
      previewCard.style.borderTopColor = accent;
      previewCard.innerHTML = `
        <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;">
          <span style="display:inline-flex;align-items:center;gap:6px;font-size:10.5px;font-weight:800;letter-spacing:0.06em;color:${esc(accent)};text-transform:uppercase;">
            <span style="width:7px;height:7px;border-radius:50%;background:${esc(accent)};display:inline-block;"></span>
            ${esc(meta.short)}
          </span>
          ${elShowPortal.checked ? '<span class="badge badge-info" style="font-size:9.5px;padding:1.5px 6px;">Portal Sales</span>' : ''}
        </div>

        <div>
          <div style="font-size:18px;font-weight:800;letter-spacing:-0.02em;line-height:1.2;word-break:break-word;">${esc(elName.value.trim() || 'NAMA PAKET')}</div>
          <div class="text-muted" style="font-size:11.5px;margin-top:4px;line-height:1.4;">${esc(elDesc.value.trim() || 'Deskripsi akan tampil di sini...')}</div>
        </div>

        <div style="display:flex;align-items:baseline;gap:5px;flex-wrap:wrap;">
          <span style="font-size:26px;font-weight:800;letter-spacing:-0.03em;color:var(--text-primary);">${fmtRp(priceNum)}</span>
          <span class="text-muted" style="font-size:12px;">/ ${valCount} ${esc(unitTxt)}</span>
        </div>

        <div class="pkg-preview-specs">
          <div class="pkg-preview-spec-row">
            <span class="pkg-preview-spec-ico" style="background:rgba(59,130,246,0.12);color:#3b82f6;">⚡</span>
            <span><b style="color:var(--text-primary);">${esc(speedDisplay)}</b></span>
          </div>
          <div class="pkg-preview-spec-row">
            <span class="pkg-preview-spec-ico" style="background:rgba(249,115,22,0.12);color:#f97316;">📱</span>
            <span>Maks. <b style="color:var(--text-primary);">${sharedCnt} Perangkat</b> (Simultan)</span>
          </div>
          <div class="pkg-preview-spec-row">
            <span class="pkg-preview-spec-ico" style="background:rgba(168,85,247,0.12);color:#a855f7;">🧭</span>
            <span class="mono" style="font-size:11.5px;">${esc(profText)}</span>
          </div>
          ${addrText ? `
          <div class="pkg-preview-spec-row">
            <span class="pkg-preview-spec-ico" style="background:rgba(14,165,164,0.12);color:#0ea5a4;">🧱</span>
            <span class="mono" style="font-size:11px;">List: <b>${esc(addrText)}</b></span>
          </div>` : ''}
          ${(fReseller > 0 || fBiller > 0 || fMitra > 0) ? `
          <div class="pkg-preview-spec-row" style="align-items:flex-start;">
            <span class="pkg-preview-spec-ico" style="background:rgba(16,185,129,0.12);color:#10b981;">🤝</span>
            <span style="font-size:11px;line-height:1.4;">
              ${fReseller > 0 ? `Reseller: <b>${fmtRp(fReseller)}</b>` : ''}
              ${fReseller > 0 && (fBiller > 0 || fMitra > 0) ? ' &bull; ' : ''}
              ${fBiller > 0 ? `Biller: <b>${fmtRp(fBiller)}</b>` : ''}
              ${fBiller > 0 && fMitra > 0 ? ' &bull; ' : ''}
              ${fMitra > 0 ? `Mitra: <b>${fmtRp(fMitra)}</b>` : ''}
            </span>
          </div>` : ''}
        </div>

        <div class="pkg-preview-status-bar">
          <span>STATUS</span>
          <span class="badge ${act ? 'badge-success' : 'badge-danger'}" style="font-size:10px;padding:2.5px 9px;">
            ${act ? '&bull; ACTIVE' : '&bull; NONAKTIF'}
          </span>
        </div>
      `;
    }
  }

  window._pkgSyncUi = syncPkgUi;
  window._pkgSetAccent = setAccentColor;
  let advGenApplied = false;

  // Bind color swatches
  document.querySelectorAll('#pkgSwatchRow .pkg-swatch-btn').forEach(btn => {
    btn.addEventListener('click', () => setAccentColor(btn.getAttribute('data-swatch')));
  });
  if (elColorPicker) {
    elColorPicker.addEventListener('input', () => setAccentColor(elColorPicker.value));
  }

  // Bind speed presets
  document.querySelectorAll('[data-speed-preset]').forEach(btn => {
    btn.addEventListener('click', () => {
      const sp = btn.getAttribute('data-speed-preset');
      elSpeedDown.value = sp;
      upSpeedLinkedToDown = true;
      elSpeedUpHid.value = sp;
      if (elAdvUp) elAdvUp.value = sp;
      if (advGenApplied) {
        const pct = Number(elAdvBurstPct.value || 0);
        const bt = (elAdvBurstTime.value.trim().match(/^\d+\/\d+$/) ? elAdvBurstTime.value.trim() : '16/16');
        const prio = Math.max(1, Math.min(8, Number(elAdvPrio.value || 8)));
        const n = Number(sp);
        elRateStr.value = pct > 0
          ? `${n}M/${n}M ${Math.round(n * (1 + pct / 100))}M/${Math.round(n * (1 + pct / 100))}M ${Math.max(1, Math.round(n * 0.75))}M/${Math.max(1, Math.round(n * 0.75))}M ${bt} ${prio}`
          : `${n}M/${n}M 0/0 0/0 0/0 ${prio} 0/0`;
      }
      syncPkgUi(false);
    });
  });

  // Bind Advanced Generator toggle & apply
  document.getElementById('btnToggleAdvGen').addEventListener('click', () => {
    const isOpen = elAdvGenBox.style.display !== 'none';
    elAdvGenBox.style.display = isOpen ? 'none' : 'block';
    if (!isOpen && Number(elSpeedDown.value || 0) > 0 && !Number(elAdvUp.value || 0)) {
      elAdvUp.value = elSpeedDown.value;
    }
  });
  document.getElementById('btnApplyAdvGen').addEventListener('click', () => {
    const d = Math.max(1, Number(elSpeedDown.value || 20));
    const u = Math.max(1, Number(elAdvUp.value || d));
    const pct = Number(elAdvBurstPct.value || 0);
    const bt = (elAdvBurstTime.value.trim().match(/^\d+\/\d+$/) ? elAdvBurstTime.value.trim() : '16/16');
    const prio = Math.max(1, Math.min(8, Number(elAdvPrio.value || 8)));

    advGenApplied = true;
    upSpeedLinkedToDown = (u === d);
    elSpeedUpHid.value = String(u);
    elTimeHid.value = bt;
    elPrioHid.value = String(prio);

    if (pct > 0) {
      const bu = Math.round(u * (1 + pct / 100));
      const bd = Math.round(d * (1 + pct / 100));
      const tu = Math.max(1, Math.round(u * 0.75));
      const td = Math.max(1, Math.round(d * 0.75));
      elBurstHid.value = `${bu}M/${bd}M`;
      elThreshHid.value = `${tu}M/${td}M`;
      elRateStr.value = `${u}M/${d}M ${bu}M/${bd}M ${tu}M/${td}M ${bt} ${prio}`;
    } else {
      elBurstHid.value = '';
      elThreshHid.value = '';
      elRateStr.value = `${u}M/${d}M 0/0 0/0 0/0 ${prio} 0/0`;
    }
    syncPkgUi(false);
    toast('Rate Limit MikroTik diterapkan.', 'success');
  });

  // Copy Rate Limit button
  document.getElementById('btnCopyRateStr').addEventListener('click', () => {
    const val = elRateStr.value.trim() || `${Math.max(1, Number(elSpeedUpHid.value || elSpeedDown.value || 4))}M/${Math.max(1, Number(elSpeedDown.value || 4))}M 0/0 0/0 0/0 8 0/0`;
    copyCode(val);
  });

  // Reactive input bindings
  elAccess.addEventListener('change', () => syncPkgUi(true));
  [elName, elSpeedDown, elDesc, elRateStr, elProf, elPool, elAddrList, elValNum, elValUnit, elShared, elIsActive, elShowPortal, elPrice, elCode, elPpn, elFreePsb, elPsbFee, elFup, elResellerMargin, elBillerFee, elMitraFee].forEach(node => {
    if (!node) return;
    node.addEventListener('input', () => syncPkgUi(false));
    node.addEventListener('change', () => syncPkgUi(false));
  });
  [chkCustomProf, chkAddrList].forEach(node => {
    node.addEventListener('change', () => syncPkgUi(false));
  });

  // Quick partner fee presets
  document.querySelectorAll('[data-fee-pct]').forEach(btn => {
    btn.addEventListener('click', () => {
      const pct = Number(btn.getAttribute('data-fee-pct') || 0);
      const priceNow = Math.max(0, Number(elPrice.value || 0));
      if (priceNow <= 0) {
        toast('Isi Harga Jual Paket terlebih dahulu untuk hitung persentase.', 'warning');
        elPrice.focus();
        return;
      }
      elResellerMargin.value = Math.round(priceNow * (pct / 100));
      elMitraFee.value = Math.round(priceNow * ((pct + 5) / 100));
      syncPkgUi(false);
    });
  });
  document.querySelectorAll('[data-fee-biller]').forEach(btn => {
    btn.addEventListener('click', () => {
      elBillerFee.value = btn.getAttribute('data-fee-biller') || 2500;
      syncPkgUi(false);
    });
  });
  document.querySelectorAll('[data-fee-reset]').forEach(btn => {
    btn.addEventListener('click', () => {
      elResellerMargin.value = 0;
      elBillerFee.value = 0;
      elMitraFee.value = 0;
      syncPkgUi(false);
    });
  });

  // Live Router Resource Combo Dropdowns inside Custom Profile box
  let _pkgProfilesRes = [];
  let _pkgPoolsRes = [];
  const wrapProf = document.getElementById('comboPkgProfile');
  const menuProf = document.getElementById('menuPkgProfile');
  const wrapPool = document.getElementById('comboPkgPool');
  const menuPool = document.getElementById('menuPkgPool');

  function renderProfileMenu(filterText = '') {
    const q = String(filterText || '').trim().toLowerCase();
    const curVal = elProf.value.trim();
    const filtered = _pkgProfilesRes.filter(item =>
      !q || item.name.toLowerCase().includes(q) || (item.source || '').toLowerCase().includes(q)
    );
    let html = filtered.map(item => `
      <button type="button" class="combo-item ${curVal === item.name ? 'active' : ''}" data-pick-prof="${esc(item.name)}" data-pick-pool="${esc(item.pool || '')}">
        <div style="min-width:0;">
          <div class="mono" style="font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${esc(item.name)}</div>
          <div class="text-muted mono" style="font-size:10px;">${esc(item.rate_limit || 'Auto Rate')}${item.pool ? ' • ' + esc(item.pool) : ''}</div>
        </div>
        <span class="badge badge-info" style="font-size:9.5px;padding:2px 6px;">${esc(item.source || item.type || 'MikroTik')}</span>
      </button>
    `).join('');
    if (!html) html = '<div class="text-muted" style="padding:8px;text-align:center;font-size:11px;">Ketik nama profil atau klik Tarik Router.</div>';
    menuProf.innerHTML = html;
    menuProf.querySelectorAll('[data-pick-prof]').forEach(btn => {
      btn.addEventListener('mousedown', (ev) => {
        ev.preventDefault();
        elProf.value = btn.getAttribute('data-pick-prof') || '';
        const lp = btn.getAttribute('data-pick-pool') || '';
        if (lp) elPool.value = lp;
        wrapProf.classList.remove('open');
        syncPkgUi(false);
      });
    });
  }

  function renderPoolMenu(filterText = '') {
    const q = String(filterText || '').trim().toLowerCase();
    const curVal = elPool.value.trim();
    const filtered = _pkgPoolsRes.filter(item =>
      !q || item.name.toLowerCase().includes(q) || (item.ranges || '').toLowerCase().includes(q)
    );
    let html = filtered.map(item => `
      <button type="button" class="combo-item ${curVal === item.name ? 'active' : ''}" data-pick-pool="${esc(item.name)}">
        <div style="min-width:0;">
          <div class="mono" style="font-weight:700;">${esc(item.name)}</div>
          <div class="text-muted mono" style="font-size:10px;">Range: ${esc(item.ranges || '-')}</div>
        </div>
      </button>
    `).join('');
    if (!html) html = '<div class="text-muted" style="padding:8px;text-align:center;font-size:11px;">Ketik nama IP Pool MikroTik.</div>';
    menuPool.innerHTML = html;
    menuPool.querySelectorAll('[data-pick-pool]').forEach(btn => {
      btn.addEventListener('mousedown', (ev) => {
        ev.preventDefault();
        elPool.value = btn.getAttribute('data-pick-pool') || '';
        wrapPool.classList.remove('open');
        syncPkgUi(false);
      });
    });
  }

  function loadLocalPkgResources() {
    const pkgs = state.cache.packages || [];
    const profMap = new Map();
    const poolMap = new Map([
      ['POOL-PPPOE', { name: 'POOL-PPPOE', ranges: '10.10.0.2-10.10.15.254', category: 'pppoe' }],
      ['POOL-HOTSPOT', { name: 'POOL-HOTSPOT', ranges: '10.20.0.2-10.20.7.254', category: 'hotspot' }],
      ['POOL-DEDICATED', { name: 'POOL-DEDICATED', ranges: '103.145.20.2-103.145.20.254', category: 'dedicated' }],
      ['POOL-ISOLIR', { name: 'POOL-ISOLIR', ranges: '172.16.99.2-172.16.99.254', category: 'isolir' }],
    ]);
    pkgs.forEach(pk => {
      const prof = String(pk.mikrotik_profile || '').trim();
      if (prof && !profMap.has(prof)) {
        profMap.set(prof, {
          name: prof,
          type: pk.category || 'pppoe',
          rate_limit: pk.mikrotik_rate_limit || `${pk.speed_up_mbps || 0}M/${pk.speed_down_mbps || 0}M`,
          pool: pk.ip_pool || '',
        });
      }
      const pl = String(pk.ip_pool || '').trim();
      if (pl && !poolMap.has(pl)) {
        poolMap.set(pl, { name: pl, ranges: '-', category: pk.category || 'pppoe' });
      }
    });
    _pkgProfilesRes = Array.from(profMap.values());
    _pkgPoolsRes = Array.from(poolMap.values());
    renderProfileMenu('');
    renderPoolMenu('');
  }

  document.getElementById('btnToggleProfCombo').addEventListener('click', (ev) => {
    ev.stopPropagation();
    wrapPool.classList.remove('open');
    const willOpen = !wrapProf.classList.contains('open');
    wrapProf.classList.toggle('open', willOpen);
    if (willOpen) { renderProfileMenu(''); elProf.focus(); }
  });
  document.getElementById('btnTogglePoolCombo').addEventListener('click', (ev) => {
    ev.stopPropagation();
    wrapProf.classList.remove('open');
    const willOpen = !wrapPool.classList.contains('open');
    wrapPool.classList.toggle('open', willOpen);
    if (willOpen) { renderPoolMenu(''); elPool.focus(); }
  });
  elProf.addEventListener('focus', () => { wrapPool.classList.remove('open'); renderProfileMenu(elProf.value); wrapProf.classList.add('open'); });
  elProf.addEventListener('input', () => { renderProfileMenu(elProf.value); wrapProf.classList.add('open'); });
  elProf.addEventListener('blur', () => setTimeout(() => wrapProf.classList.remove('open'), 160));
  elPool.addEventListener('focus', () => { wrapProf.classList.remove('open'); renderPoolMenu(elPool.value); wrapPool.classList.add('open'); });
  elPool.addEventListener('input', () => { renderPoolMenu(elPool.value); wrapPool.classList.add('open'); });
  elPool.addEventListener('blur', () => setTimeout(() => wrapPool.classList.remove('open'), 160));

  syncPkgUi(false);
  loadLocalPkgResources();

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const pkgName = elName.value.trim();
    const speedDown = Number(elSpeedDown.value || 0);
    const priceRaw = String(elPrice.value ?? '').trim();

    if (!pkgName) {
      toast('Nama Paket wajib diisi.', 'warning');
      elName.focus();
      return;
    }
    if (speedDown <= 0 && !elRateStr.value.trim()) {
      toast('Kecepatan (Mbps) atau Rate Limit wajib diisi.', 'warning');
      elSpeedDown.focus();
      return;
    }
    if (priceRaw === '' || Number(priceRaw) < 0) {
      toast('Harga Jual Paket wajib diisi (boleh 0 untuk paket gratis).', 'warning');
      elPrice.focus();
      return;
    }
    const numPrice = Number(priceRaw);
    if (Number(elResellerMargin.value || 0) > numPrice) {
      toast('Fee Reseller tidak boleh melebihi Harga Jual Paket.', 'error');
      elResellerMargin.focus();
      return;
    }
    if (numPrice > 0 && Number(elBillerFee.value || 0) > numPrice) {
      toast('Fee Loket Biller tidak boleh melebihi Harga Jual Paket.', 'error');
      elBillerFee.focus();
      return;
    }

    const btn = document.getElementById('btnSavePkg');
    const fd = new FormData(form);
    const body = Object.fromEntries(fd.entries());
    const atMeta = PKG_ACCESS_META[elAccess.value] || PKG_ACCESS_META.pppoe;
    body.category = atMeta.cat;
    body.access_type = elAccess.value;
    body.code = String(body.code || '').trim().toUpperCase();
    body.free_installation = elFreePsb.checked ? 1 : 0;
    body.ppn_included = elPpn.checked ? 1 : 0;
    body.is_active = elIsActive.checked ? 1 : 0;
    body.show_in_portal = elShowPortal.checked ? 1 : 0;
    body.use_custom_profile = chkCustomProf.checked ? 1 : 0;
    body.use_address_list = chkAddrList.checked ? 1 : 0;
    body.sync_routers = document.getElementById('pkgSyncRoutersChk')?.checked ? 1 : 0;
    if (!chkCustomProf.checked) body.mikrotik_profile = '';
    if (!chkAddrList.checked) body.address_list = '';
    if (Number(body.speed_up_mbps || 0) <= 0) body.speed_up_mbps = Math.max(1, speedDown || 1);
    if (Number(body.fup_quota_gb || 0) <= 0) {
      body.fup_speed_down_mbps = 0;
      body.fup_speed_up_mbps = 0;
    }

    btn.disabled = true;
    btn.textContent = 'Menyimpan & Sync RADIUS...';
    try {
      const res = await api('package_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      navigate('packages');
    } catch (err) {
      toast(err.message, 'error');
      btn.disabled = false;
      btn.textContent = 'Lanjutkan Simpan >';
    }
  });
}

async function syncPackageNetwork(pkgId = 0) {
  const isAll = Number(pkgId || 0) <= 0;
  toast(isAll ? 'Menyinkronkan seluruh profil paket & hotspot ke EXRadius & MikroTik...' : 'Menyinkronkan profil ke EXRadius & MikroTik...', 'info');
  try {
    const res = await api('package_sync_network', {
      method: 'POST',
      body: isAll ? { sync_all: 1 } : { id: Number(pkgId) },
    });
    const d = res.data || {};
    toast(res.message, 'success');
    if (!isAll && d.mikrotik) {
      showProfileSyncResultModal(d, 'Hasil Sync Real Profil Paket');
    }
    if (state.route === 'packages') navigate('packages');
  } catch (err) {
    toast(err.message, 'error');
  }
}

async function deletePackage(id, labelOverride = null) {
  const found = (state.cache.packages || []).find(x => Number(x.id) === Number(id));
  const label = labelOverride ? `"${labelOverride}"` : (found ? `"${found.name}" (${found.code})` : `ID #${id}`);
  if (!confirm(`Hapus paket internet ${label}? Grup RADIUS paket ini juga akan dibersihkan.`)) return;
  try {
    const res = await api('package_delete', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    navigate(state.route === 'vouchers' ? 'vouchers' : 'packages');
  } catch (err) { toast(err.message, 'error'); }
}

export const exportsMap = {
  packages,
  openPackageModal,
  openPackageModalById,
  duplicatePackageById,
  setPackageFilter,
  applyPackageTemplate,
  syncPackageNetwork,
  deletePackage,
};
