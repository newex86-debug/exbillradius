/**
 * VizBill — Pendaftaran & Manajemen Mitra (Reseller Voucher, Reseller + Biller, & Loket Biller)
 */
import { api, fmtRp, esc, escJs, toast, openModal, closeModal, state, isFinFilterOpen, renderFinFilterToggle } from './shared.js?v=12.68';

let _rpTab = 'all';
let _rpHier = 'all'; // 'all' | 'master' | 'loket'
let _rpFilters = { tier: 'all', status: 'all', q: '' };
let _rpCache = { kpis: {}, agents: [], master_billers: [], pops: [] };

function fmtShortDate(dt) {
  if (!dt) return '';
  return String(dt).slice(0, 10);
}

function partnerInitials(name) {
  const parts = String(name || 'M').trim().split(/\s+/);
  return parts[0] ? parts[0].charAt(0).toUpperCase() : 'M';
}

function avatarColor(name) {
  const palette = ['#2563eb', '#059669', '#7c3aed', '#0284c7', '#4f46e5', '#0d9488'];
  let sum = 0;
  const s = String(name || '');
  for (let i = 0; i < s.length; i++) sum += s.charCodeAt(i);
  return palette[sum % palette.length];
}

export async function reseller_partners(el, forcedTab = null) {
  if (forcedTab) _rpTab = forcedTab;
  const res = await api('reseller_partners', {
    params: {
      type: _rpTab === 'all' ? 'all' : _rpTab,
      tier: _rpFilters.tier,
      status: _rpFilters.status,
      q: _rpFilters.q,
    },
  });
  const d = res.data || {};
  _rpCache = d;
  const k = d.kpis || {};
  let agents = d.agents || [];
  if (_rpHier === 'master') {
    agents = agents.filter(a => Number(a.is_master_biller || 0) === 1);
  } else if (_rpHier === 'loket') {
    agents = agents.filter(a => Number(a.is_master_biller || 0) !== 1);
  }

  const sbTopup = document.getElementById('badgeTopupPending');
  if (sbTopup) {
    const pCnt = Number(k.pending_topups || 0);
    sbTopup.textContent = pCnt;
    sbTopup.style.display = pCnt > 0 ? 'inline-flex' : 'none';
  }

  const activeFilterCnt = [_rpTab !== 'all', _rpFilters.tier !== 'all', _rpFilters.status !== 'all'].filter(Boolean).length;
  const filterOpen = isFinFilterOpen('rp');
  const activeCnt = Number(k.active_agents || 0);
  const inactCnt = Number(k.inactive_agents || 0);
  const mbCnt = Number(k.master_biller_count || 0);
  const loketCnt = Number(k.loket_biasa_count ?? Math.max(0, Number(k.total_agents || 0) - mbCnt));

  el.innerHTML = `
    <div class="fin-page">
      <div class="ex-banner-top">
        <div style="display:flex;align-items:center;gap:12px;">
          <div style="width:40px;height:40px;border-radius:11px;background:#0f172a;color:#fbbf24;display:inline-flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0;">👑</div>
          <div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <b style="font-size:14px;">Ekosistem Multi-Tier Reseller</b>
              <span class="badge badge-success inv-tag-xs">${activeCnt} Aktif</span>
              ${inactCnt > 0 ? `<span class="badge badge-danger inv-tag-xs">${inactCnt} Nonaktif</span>` : ''}
            </div>
            <div class="text-muted" style="font-size:11.5px;margin-top:2px;">Dompet saldo, distributor Master Biller, jaringan loket binaan &amp; akses portal.</div>
          </div>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <button type="button" class="btn btn-emerald btn-sm" onclick="Views.openPartnerModal(null, 'both')">+ Buat Akun Reseller Baru</button>
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.copyPartnerRegLink()">🔗 Link Daftar Mandiri</button>
        </div>
      </div>

      <div class="ex-kpi-row ex-kpi-4">
        <div class="ex-kpi-card ${_rpHier === 'all' ? 'is-active' : ''}" style="--ex-accent:#6366f1;" onclick="Views.setPartnerHierarchyTab('all')">
          <div>
            <div class="ex-kpi-lbl">TOTAL MITRA</div>
            <div class="ex-kpi-val">${Number(k.total_agents || 0)}</div>
            <div class="ex-kpi-sub"><span style="color:var(--emerald);font-weight:700;">${activeCnt} Aktif</span> • <span style="color:var(--rose);">${inactCnt} Nonaktif</span></div>
          </div>
          <div class="ex-kpi-ico">🏪</div>
        </div>
        <div class="ex-kpi-card ${_rpHier === 'master' ? 'is-active' : ''}" style="--ex-accent:#d97706;" onclick="Views.setPartnerHierarchyTab('master')">
          <div>
            <div class="ex-kpi-lbl">MASTER BILLER</div>
            <div class="ex-kpi-val" style="color:#d97706;">${mbCnt}</div>
            <div class="ex-kpi-sub">Distributor modal binaan</div>
          </div>
          <div class="ex-kpi-ico">👑</div>
        </div>
        <div class="ex-kpi-card ${_rpHier === 'loket' ? 'is-active' : ''}" style="--ex-accent:#7c3aed;" onclick="Views.setPartnerHierarchyTab('loket')">
          <div>
            <div class="ex-kpi-lbl">MITRA LOKET BIASA</div>
            <div class="ex-kpi-val" style="color:#7c3aed;">${loketCnt}</div>
            <div class="ex-kpi-sub">Loket voucher &amp; tagihan</div>
          </div>
          <div class="ex-kpi-ico">💳</div>
        </div>
        <div class="ex-kpi-card ex-kpi-dark" onclick="App.navigate('reseller_topups')">
          <div>
            <div class="ex-kpi-lbl">TOTAL SALDO BEREDAR</div>
            <div class="ex-kpi-val">${fmtRp(k.total_deposit || 0)}</div>
            <div class="ex-kpi-sub" style="color:#34d399;">Saldo aktif di dompet mitra</div>
          </div>
          <div class="ex-kpi-ico">💰</div>
        </div>
      </div>

      <div class="ex-filter-bar">
        <div class="ex-card-tabs">
          <button type="button" class="ex-card-tab-btn ${_rpHier === 'all' ? 'is-active' : ''}" onclick="Views.setPartnerHierarchyTab('all')">Semua Mitra <span class="ex-ch-cnt">${Number(k.total_agents || 0)}</span></button>
          <button type="button" class="ex-card-tab-btn ${_rpHier === 'master' ? 'is-active' : ''}" onclick="Views.setPartnerHierarchyTab('master')">👑 Master Biller <span class="ex-ch-cnt">${mbCnt}</span></button>
          <button type="button" class="ex-card-tab-btn ${_rpHier === 'loket' ? 'is-active' : ''}" onclick="Views.setPartnerHierarchyTab('loket')">🏪 Loket Biasa <span class="ex-ch-cnt">${loketCnt}</span></button>
        </div>
        <div class="ex-search-wrap">
          <span class="ex-search-ico">🔍</span>
          <input id="rpQueryInp" class="input" placeholder="Cari nama, konter/outlet, WA, kode..." value="${esc(_rpFilters.q)}" onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyPartnerFilters();}">
        </div>
        ${renderFinFilterToggle('rp', 'rpFilterPanel', 'rpFilterToggleBtn', 'rpQuickResetBtn', activeFilterCnt, 'Views.resetPartnerFilters()')}
      </div>

      <div id="rpFilterPanel" class="fin-filter-panel ${filterOpen ? '' : 'is-hidden'}" style="margin-bottom:12px;">
        <div class="fin-filter-grid">
          <div>
            <label class="fin-filter-lbl">Jenis Kemitraan</label>
            <select id="rpTypeSel" class="input" onchange="Views.switchPartnerTab(this.value)">
              <option value="all" ${_rpTab === 'all' ? 'selected' : ''}>Semua Jenis</option>
              <option value="voucher" ${_rpTab === 'voucher' ? 'selected' : ''}>Reseller Voucher</option>
              <option value="both" ${_rpTab === 'both' ? 'selected' : ''}>Reseller + Biller</option>
              <option value="biller" ${_rpTab === 'biller' ? 'selected' : ''}>Loket Biller</option>
            </select>
          </div>
          <div>
            <label class="fin-filter-lbl">Tier Kemitraan</label>
            <select id="rpTierSel" class="input" onchange="Views.applyPartnerFilters()">
              <option value="all" ${_rpFilters.tier === 'all' ? 'selected' : ''}>Semua Tier</option>
              <option value="bronze" ${_rpFilters.tier === 'bronze' ? 'selected' : ''}>Bronze</option>
              <option value="silver" ${_rpFilters.tier === 'silver' ? 'selected' : ''}>Silver</option>
              <option value="gold" ${_rpFilters.tier === 'gold' ? 'selected' : ''}>Gold</option>
              <option value="platinum" ${_rpFilters.tier === 'platinum' ? 'selected' : ''}>Platinum</option>
            </select>
          </div>
          <div>
            <label class="fin-filter-lbl">Status Akun</label>
            <select id="rpStatusSel" class="input" onchange="Views.applyPartnerFilters()">
              <option value="all" ${_rpFilters.status === 'all' ? 'selected' : ''}>Semua Status</option>
              <option value="active" ${_rpFilters.status === 'active' ? 'selected' : ''}>✓ Aktif</option>
              <option value="suspended" ${_rpFilters.status === 'suspended' ? 'selected' : ''}>⛔ Suspended</option>
            </select>
          </div>
        </div>
        <div style="display:flex;justify-content:flex-end;gap:6px;">
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyPartnerFilters()">Terapkan</button>
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetPartnerFilters()">↺ Reset</button>
        </div>
      </div>

      <div class="card" style="padding:12px 14px;">
        <div class="table-wrap">
          <table class="data-table gcb-table">
            <thead>
              <tr>
                <th>MITRA &amp; TINGKATAN</th>
                <th>SPONSOR / MASTER</th>
                <th>LOKET BINAAN</th>
                <th>SALDO DOMPET</th>
                <th>STATUS</th>
                <th class="text-right">AKSI</th>
              </tr>
            </thead>
            <tbody>
              ${agents.length ? agents.map(a => {
                const waNum = String(a.phone || '').replace(/\D+/g, '').replace(/^0/, '62');
                const tierLbl = Number(a.is_master_biller || 0) === 1
                  ? '<span class="badge badge-warning inv-tag-xs">👑 MASTER BILLER</span>'
                  : (a.agent_type === 'biller' ? '<span class="badge badge-info inv-tag-xs">🧾 LOKET BILLER</span>'
                    : (a.agent_type === 'both' ? '<span class="badge badge-purple inv-tag-xs">🏪 RESELLER + BILLER</span>'
                      : '<span class="badge badge-success inv-tag-xs">🎫 RESELLER VOUCHER</span>'));
                const allowCnt = Array.isArray(a.allowed_package_ids) ? a.allowed_package_ids.length : 0;
                return `
                <tr>
                  <td>
                    <div style="display:flex;align-items:center;gap:10px;">
                      <span style="width:32px;height:32px;border-radius:50%;background:${avatarColor(a.name)};color:#fff;font-weight:800;font-size:13px;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;">${esc(partnerInitials(a.name))}</span>
                      <div>
                        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                          <b style="font-size:13px;">${esc(a.name)}</b>
                          ${tierLbl}
                          ${a.voucher_payment_scheme === 'konsinyasi' ? '<span class="badge badge-warning inv-tag-xs">🤝 Wajib Konsinyasi</span>' : ''}
                          ${allowCnt > 0 ? `<span class="badge badge-info inv-tag-xs">🔒 ${allowCnt} Paket</span>` : ''}
                        </div>
                        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:2px;font-size:11px;">
                          <span class="badge badge-info inv-tag-xs">${esc(a.owner_name || a.code)}</span>
                          ${a.email ? `<span class="mono text-muted">${esc(a.email)}</span>` : ''}
                          <span class="mono text-muted">${esc(a.phone || '-')}</span>
                          ${waNum ? `<a href="https://wa.me/${waNum}" target="_blank" style="color:var(--emerald);font-weight:700;text-decoration:none;font-size:10.5px;">🟢 WA</a>` : ''}
                          ${a.area ? `<span class="text-muted">• 📍 ${esc(a.area)}</span>` : ''}
                        </div>
                      </div>
                    </div>
                  </td>
                  <td>
                    ${a.parent_name
                      ? `<span class="badge badge-warning inv-tag-xs">👑 ${esc(a.parent_name)}</span>`
                      : '<span class="text-muted" style="font-style:italic;font-size:11.5px;">Mandiri (Tanpa Sponsor)</span>'}
                  </td>
                  <td class="mono" style="font-size:12px;">
                    ${Number(a.downline_count || 0) > 0 ? `<span class="badge badge-purple inv-tag-xs">${a.downline_count} Loket</span>` : '<span class="text-muted">-</span>'}
                  </td>
                  <td>
                    <div class="mono" style="font-weight:800;font-size:13px;color:${a.balance < 0 ? 'var(--rose)' : 'var(--text-primary)'};">${fmtRp(a.balance)}</div>
                    <div style="font-size:10.5px;color:${a.balance > 0 ? 'var(--emerald)' : 'var(--text-muted)'};">
                      ${a.balance > 0 ? '• Saldo Aktif' : (Number(a.credit_limit || 0) > 0 ? `Limit: ${fmtRp(a.credit_limit)}` : '• Saldo Kosong')}
                    </div>
                  </td>
                  <td>
                    <span class="badge ${a.status === 'active' ? 'badge-success' : 'badge-danger'} inv-tag-xs">${a.status === 'active' ? 'Aktif' : 'Nonaktif'}</span>
                  </td>
                  <td class="text-right" style="white-space:nowrap;">
                    <div style="display:inline-flex;gap:5px;align-items:center;">
                      <button type="button" class="btn btn-emerald btn-sm inv-btn-xs" onclick="Views.openPartnerTopupModalById(${a.id})">💲 Isi Saldo</button>
                      <div class="ex-act-dropdown">
                        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="this.closest('.ex-act-dropdown').classList.toggle('open')">Aksi ∨</button>
                        <div class="ex-act-menu right">
                          <button type="button" class="ex-act-item" onclick="this.closest('.ex-act-dropdown').classList.remove('open');Views.openPartnerModalById(${a.id})">✎ Edit Profil &amp; Sponsor</button>
                          ${a.agent_type !== 'voucher' ? `<button type="button" class="ex-act-item" onclick="this.closest('.ex-act-dropdown').classList.remove('open');App.navigate('biller_master')">🧾 Kelola Fee Biller</button>` : ''}
                          <button type="button" class="ex-act-item danger" onclick="this.closest('.ex-act-dropdown').classList.remove('open');Views.togglePartnerStatus(${a.id}, '${escJs(a.name)}', '${escJs(a.status)}')">${a.status === 'active' ? '⏸ Nonaktifkan' : '▶ Aktifkan Kembali'}</button>
                        </div>
                      </div>
                    </div>
                  </td>
                </tr>`;
              }).join('') : '<tr><td colspan="6" class="text-center text-muted" style="padding:32px;">Belum ada mitra pada filter ini.</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  `;
}

function setPartnerHierarchyTab(hier) {
  _rpHier = hier || 'all';
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) reseller_partners(vc);
}

function copyPartnerRegLink() {
  const link = `${window.location.origin}${window.location.pathname.replace(/\/[^/]*$/, '/')}reseller.php?register=1`;
  navigator.clipboard?.writeText(link).then(
    () => toast('Link portal pendaftaran reseller disalin: ' + link, 'success'),
    () => prompt('Salin link pendaftaran reseller:', link)
  );
}

function switchPartnerTab(tab) {
  _rpTab = tab;
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) reseller_partners(vc);
}

function applyPartnerFilters() {
  _rpFilters = {
    q: (document.getElementById('rpQueryInp')?.value || '').trim(),
    tier: document.getElementById('rpTierSel')?.value || 'all',
    status: document.getElementById('rpStatusSel')?.value || 'all',
  };
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) reseller_partners(vc);
}

function resetPartnerFilters() {
  _rpTab = 'all';
  _rpHier = 'all';
  _rpFilters = { tier: 'all', status: 'all', q: '' };
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) reseller_partners(vc);
}

async function openPartnerModal(existing = null, presetAgentType = null, onSaved = null) {
  if (!state.cache.pops || !state.cache.pops.length) {
    try { const pp = await api('pops'); state.cache.pops = pp.data || []; } catch (_) {}
  }
  if (!state.cache.packages || !state.cache.packages.length) {
    try { const pk = await api('packages'); state.cache.packages = pk.data || []; } catch (_) {}
  }
  if (!_rpCache.master_billers || !_rpCache.master_billers.length) {
    try {
      const rp = await api('reseller_partners', { params: { type: 'all', status: 'all' } });
      if (rp?.data?.master_billers) _rpCache.master_billers = rp.data.master_billers;
    } catch (_) {}
  }
  const pops = state.cache.pops || _rpCache.pops || [];
  const hsPkgs = (state.cache.packages || []).filter(p => Number(p.is_active ?? 1) === 1 && Number(p.is_unlimited_free || 0) === 0 && Number(p.is_free_customer_profile || 0) === 0 && Number(p.price || 0) > 0 && (p.category === 'hotspot' || p.access_type === 'hotspot' || p.category === 'voucher'));
  const e = existing || {};
  const isEdit = !!e.id;
  const initType = e.agent_type || presetAgentType || 'both';
  const initBillerOn = initType === 'both' || initType === 'biller';
  const initVoucherOn = initType === 'both' || initType === 'voucher';
  const initIsMaster = Number(e.is_master_biller || 0) === 1;
  const initScheme = e.voucher_payment_scheme === 'konsinyasi' ? 'konsinyasi' : 'flexible';
  const initAllowedIds = Array.isArray(e.allowed_package_ids) ? e.allowed_package_ids.map(Number).filter(n => n > 0) : [];
  const initRestricted = initAllowedIds.length > 0;
  const initOwner = e.owner_name || '';
  const initOutlet = e.name && e.name !== initOwner ? e.name : (isEdit ? (e.name || '') : '');
  const initDefer = isEdit ? false : false;
  const initRecMin = (initBillerOn && initVoucherOn) ? 300000 : (initBillerOn ? 200000 : 100000);

  openModal(isEdit ? `🏪 Edit Akun Mitra — ${esc(e.code)}` : '🏪 Buat Akun Reseller Baru', `
    <div class="text-muted" style="font-size:12px;margin:-8px 0 12px;">Daftarkan akun login mitra loket pembayaran / reseller voucher secara instan</div>
    <form id="partnerRegForm">
      ${isEdit ? `<input type="hidden" name="id" value="${e.id}">` : ''}
      <input type="hidden" id="rfIsMasterHid" name="is_master_biller" value="${initIsMaster ? '1' : '0'}">
      <input type="hidden" id="rfAgentTypeHid" name="agent_type" value="${esc(initType)}">
      <input type="hidden" id="rfVcrSchemeHid" name="voucher_payment_scheme" value="${esc(initScheme)}">

      <!-- PILIH TIPE KEMITRAAN -->
      <div style="margin-bottom:14px;">
        <label class="form-label" style="font-size:11px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;">PILIH TIPE KEMITRAAN <span style="color:#ef4444;">*</span></label>
        <div class="inv-radio-grid-2" id="rfRoleCards" style="gap:10px;">
          <button type="button" class="inv-radio-card ${!initIsMaster ? 'active' : ''}" data-role="reseller" style="padding:10px 13px;justify-content:flex-start;gap:11px;${!initIsMaster ? 'border-color:#10b981;background:rgba(16,185,129,0.06);box-shadow:0 0 0 1.5px rgba(16,185,129,0.2);' : ''}">
            <span style="width:32px;height:32px;border-radius:9px;background:rgba(16,185,129,0.14);display:inline-flex;align-items:center;justify-content:center;font-size:16px;flex-shrink:0;">🏪</span>
            <div>
              <div style="font-size:13px;font-weight:800;color:var(--text-primary);">Mitra Reseller</div>
              <div class="text-muted" style="font-size:11px;">Voucher Hotspot &amp; Loket</div>
            </div>
          </button>
          <button type="button" class="inv-radio-card ${initIsMaster ? 'active' : ''}" data-role="master" style="padding:10px 13px;justify-content:flex-start;gap:11px;${initIsMaster ? 'border-color:#f59e0b;background:rgba(245,158,11,0.08);box-shadow:0 0 0 1.5px rgba(245,158,11,0.25);' : ''}">
            <span style="width:32px;height:32px;border-radius:9px;background:rgba(245,158,11,0.15);display:inline-flex;align-items:center;justify-content:center;font-size:16px;flex-shrink:0;">👑</span>
            <div>
              <div style="font-size:13px;font-weight:800;color:var(--text-primary);">Master Biller</div>
              <div class="text-muted" style="font-size:11px;">Distributor &amp; Downline</div>
            </div>
          </button>
        </div>
      </div>

      <!-- DATA LOGIN & KONTAK MITRA -->
      <div style="border-top:1px solid var(--border);padding-top:12px;margin-bottom:14px;">
        <div style="font-size:11px;font-weight:800;letter-spacing:0.05em;color:#64748b;text-transform:uppercase;margin-bottom:10px;">DATA LOGIN &amp; KONTAK MITRA</div>
        <div class="form-grid" style="gap:10px;">
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:11.5px;">Nama Lengkap / Pemilik <span style="color:#ef4444;">*</span></label>
            <input class="input" name="owner_name" id="rfOwnerInp" value="${esc(initOwner)}" placeholder="Contoh: Budi Santoso" required>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:11.5px;">Nama Konter / Outlet (Opsional)</label>
            <input class="input" name="name" id="rfOutletInp" value="${esc(initOutlet)}" placeholder="Tampil di cetakan voucher">
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:11.5px;">Email Login <span style="color:#ef4444;">*</span></label>
            <input class="input" type="email" name="email" id="rfEmailInp" value="${esc(e.email || '')}" placeholder="reseller@contoh.com" ${!isEdit ? 'required' : ''}>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:11.5px;">No. WhatsApp / HP</label>
            <input class="input mono" name="phone" id="rfPhoneInp" value="${esc(e.phone || '')}" placeholder="08xxxxxxxxxx">
          </div>
          <div class="form-group" style="margin:0;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
              <label class="form-label" style="margin:0;font-size:11.5px;">Password Login <span style="color:#ef4444;">${isEdit ? '' : '*'}</span></label>
              <button type="button" id="rfRandPassBtn" class="btn btn-ghost btn-sm inv-btn-xs" style="padding:1px 6px;font-size:11px;color:#059669;">🎲 Acak</button>
            </div>
            <input class="input mono" name="password" id="rfPassInp" value="${isEdit ? '' : 'reseller123'}" placeholder="${isEdit ? 'Kosongkan jika tetap' : 'Min. 4 karakter'}" ${isEdit ? '' : 'required'}>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label" style="font-size:11.5px;">Wilayah / Area Usaha</label>
            <select class="input" id="rfPopAreaSel" name="pop_id">
              ${pops.length
                ? pops.map((p, idx) => `<option value="${p.id}" data-area="${idx === 0 ? '' : esc(p.name)}" ${(Number(e.pop_id || pops[0]?.id) === Number(p.id)) ? 'selected' : ''}>${idx === 0 ? 'Semua Wilayah (Pusat)' : `${esc(p.name)} (${esc(p.code)})`}</option>`).join('')
                : '<option value="1" data-area="">Semua Wilayah (Pusat)</option>'}
            </select>
            <input type="hidden" name="area" id="rfAreaHid" value="${esc(e.area || '')}">
          </div>
          <div class="form-group full" id="rfSponsorWrap" style="margin:0;display:${initIsMaster ? 'none' : 'block'};">
            <label class="form-label" style="font-size:11.5px;">Sponsor / Master Biller (Opsional)</label>
            <select class="input" name="parent_reseller_id" id="rfSponsorSel">
              <option value="">Mandiri (Tanpa Sponsor Master)</option>
              ${(_rpCache.master_billers || []).filter(mb => Number(mb.id) !== Number(e.id || 0)).map(mb => `<option value="${mb.id}" ${Number(e.parent_reseller_id || 0) === Number(mb.id) ? 'selected' : ''}>👑 ${esc(mb.name)} (${esc(mb.code)})</option>`).join('')}
            </select>
          </div>
        </div>
      </div>

      ${!isEdit ? `
      <!-- SALDO MODAL AWAL -->
      <div style="border-top:1px solid var(--border);padding-top:12px;margin-bottom:14px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;gap:8px;flex-wrap:wrap;">
          <label class="form-label" style="margin:0;font-size:11px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;">SALDO MODAL AWAL (RP)</label>
          <span id="rfRecBalText" class="text-muted" style="font-size:11.5px;">Min rekomendasi (Biller + Reseller): <b>${fmtRp(initRecMin)}</b></span>
        </div>
        <input class="input mono" type="number" min="0" step="10000" name="initial_balance" id="rfInitBalInp" value="${initRecMin}" style="font-weight:700;">
        <div id="rfBalReadout" style="font-size:11.5px;color:#475569;margin-top:5px;">Nominal terbaca: <b style="color:#059669;">${fmtRp(initRecMin)}</b>. Saldo ini langsung tersedia di dompet reseller.</div>
        <label style="display:inline-flex;align-items:center;gap:8px;margin-top:8px;font-size:11.5px;color:#475569;cursor:pointer;">
          <input type="checkbox" id="rfDeferBalChk" name="defer_initial_balance" value="1" ${initDefer ? 'checked' : ''}>
          <span id="rfDeferBalLbl">Isi saldo menyusul nanti (mulai Rp 0; top-up pertama tetap wajib min. ${fmtRp(initRecMin)})</span>
        </label>
        <input type="hidden" name="min_first_topup" id="rfMinTopupHid" value="${initRecMin}">
      </div>` : `
      <div style="border-top:1px solid var(--border);padding-top:10px;margin-bottom:12px;display:flex;justify-content:space-between;align-items:center;">
        <span class="text-muted" style="font-size:11.5px;">Saldo Dompet Saat Ini: <b class="mono" style="color:#059669;">${fmtRp(e.balance || 0)}</b></span>
        <span class="mono text-muted" style="font-size:11px;">Kode: ${esc(e.code)}</span>
      </div>`}

      <!-- LAYANAN KEMITRAAN YANG DIAKTIFKAN -->
      <div style="border-top:1px solid var(--border);padding-top:12px;margin-bottom:14px;">
        <label class="form-label" style="font-size:11px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;margin-bottom:8px;">LAYANAN KEMITRAAN YANG DIAKTIFKAN</label>
        <div class="inv-radio-grid-2" style="gap:10px;">
          <label id="rfSvcBillerCard" style="border:1.5px solid ${initBillerOn ? '#10b981' : 'var(--border-strong)'};background:${initBillerOn ? 'rgba(16,185,129,0.06)' : 'var(--bg-elevated)'};border-radius:11px;padding:10px 12px;display:flex;align-items:center;gap:10px;cursor:pointer;">
            <input type="checkbox" id="rfSvcBillerChk" ${initBillerOn ? 'checked' : ''} style="accent-color:#10b981;width:16px;height:16px;">
            <div>
              <div style="font-size:12.5px;font-weight:800;color:var(--text-primary);">💳 Bayar Tagihan Internet</div>
              <div class="text-muted" style="font-size:11px;">Loket bayar bulanan warga</div>
            </div>
          </label>
          <label id="rfSvcVoucherCard" style="border:1.5px solid ${initVoucherOn ? '#4f46e5' : 'var(--border-strong)'};background:${initVoucherOn ? 'rgba(79,70,229,0.06)' : 'var(--bg-elevated)'};border-radius:11px;padding:10px 12px;display:flex;align-items:center;gap:10px;cursor:pointer;">
            <input type="checkbox" id="rfSvcVoucherChk" ${initVoucherOn ? 'checked' : ''} style="accent-color:#4f46e5;width:16px;height:16px;">
            <div>
              <div style="font-size:12.5px;font-weight:800;color:var(--text-primary);">🎫 Jual Voucher Hotspot</div>
              <div class="text-muted" style="font-size:11px;">Cetak &amp; generate voucher</div>
            </div>
          </label>
        </div>
      </div>

      <!-- VOUCHER CONFIG WRAPPER (Shown when Jual Voucher Hotspot checked) -->
      <div id="rfVoucherConfigWrap" style="display:${initVoucherOn ? 'block' : 'none'};">
        <!-- SKEMA PEMBAYARAN VOUCHER -->
        <div style="margin-bottom:14px;">
          <label class="form-label" style="font-size:11px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;margin-bottom:7px;">SKEMA PEMBAYARAN VOUCHER</label>
          <div class="inv-radio-grid-2" id="rfVcrSchemeCards" style="gap:8px;">
            <button type="button" class="inv-radio-card ${initScheme !== 'konsinyasi' ? 'active' : ''}" data-val="flexible" style="padding:9px 12px;justify-content:flex-start;gap:8px;">
              <span class="vcr-radio-dot"></span>
              <span style="font-size:12px;font-weight:700;">💳 Fleksibel (Saldo / Kasbon)</span>
            </button>
            <button type="button" class="inv-radio-card ${initScheme === 'konsinyasi' ? 'active' : ''}" data-val="konsinyasi" style="padding:9px 12px;justify-content:flex-start;gap:8px;">
              <span class="vcr-radio-dot"></span>
              <span style="font-size:12px;font-weight:700;">🤝 Wajib Konsinyasi</span>
            </button>
          </div>
        </div>

        <!-- HAK AKSES PAKET VOUCHER -->
        <div style="margin-bottom:12px;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:7px;gap:8px;">
            <label class="form-label" style="margin:0;font-size:11px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;">HAK AKSES PAKET VOUCHER</label>
            <button type="button" id="rfPkgRestrictBtn" class="btn btn-ghost btn-sm inv-btn-xs" style="color:#4f46e5;font-weight:700;font-size:11px;">${initRestricted ? '🔓 Izinkan Semua Paket' : '🔒 Batasi Paket Tertentu'}</button>
          </div>
          <div id="rfPkgFreeNote" style="display:${initRestricted ? 'none' : 'flex'};align-items:flex-start;gap:8px;padding:10px 12px;border-radius:10px;background:rgba(56,189,248,0.08);border:1px solid rgba(56,189,248,0.28);font-size:11.5px;color:#0369a1;line-height:1.45;">
            <span>🌐</span>
            <span><b>Bebas Semua Profil:</b> Mitra dapat menjual seluruh paket voucher hotspot aktif tanpa pembatasan.</span>
          </div>
          <div id="rfPkgPickWrap" style="display:${initRestricted ? 'block' : 'none'};padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border-strong);">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
              <span id="rfPkgSelCount" style="font-size:11px;font-weight:700;color:#475569;">Centang profil voucher yang diizinkan untuk akun mitra ini:</span>
              <div style="display:inline-flex;gap:6px;">
                <button type="button" id="rfPkgAllBtn" class="btn btn-ghost btn-sm inv-btn-xs" style="font-size:10.5px;padding:2px 8px;">✓ Pilih Semua</button>
                <button type="button" id="rfPkgNoneBtn" class="btn btn-ghost btn-sm inv-btn-xs" style="font-size:10.5px;padding:2px 8px;">Kosongkan</button>
              </div>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(185px,1fr));gap:6px;">
              ${hsPkgs.length ? hsPkgs.map(p => `
                <label style="display:flex;align-items:center;gap:6px;padding:6px 8px;border-radius:8px;border:1px solid var(--border);background:var(--bg-card);font-size:11.5px;cursor:pointer;">
                  <input type="checkbox" class="rf-allow-pkg-chk" value="${p.id}" ${(initAllowedIds.length === 0 || initAllowedIds.includes(Number(p.id))) ? 'checked' : ''}>
                  <span style="font-weight:700;">${esc(p.name)}</span>
                  <span class="mono text-muted" style="font-size:10px;margin-left:auto;">${fmtRp(p.price)}</span>
                </label>
              `).join('') : '<div class="text-muted" style="font-size:11px;">Belum ada paket voucher aktif.</div>'}
            </div>
          </div>
        </div>
      </div>

      <!-- COMPACT ADVANCED TOGGLE (Preserves Tier, Komisi %, Fee Loket, Limit Kasbon, Rekening) -->
      <div style="margin-bottom:12px;">
        <button type="button" id="rfAdvBtn" class="btn btn-ghost btn-sm inv-btn-xs" style="padding:2px 9px;font-size:11px;border:1px solid var(--border);">⚙ Pengaturan Komisi, Tier, Fee Biller &amp; Limit ▾</button>
        <div id="rfAdvBox" style="display:none;margin-top:8px;padding:11px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border-strong);">
          <div class="form-grid" style="gap:9px;">
            <div class="form-group" style="margin:0;">
              <label class="form-label" style="font-size:11px;">Tier Kemitraan</label>
              <select class="input" name="tier" id="rfTier">
                <option value="bronze" ${e.tier === 'bronze' ? 'selected' : ''}>🥉 Bronze</option>
                <option value="silver" ${(e.tier || 'silver') === 'silver' ? 'selected' : ''}>🥈 Silver</option>
                <option value="gold" ${e.tier === 'gold' ? 'selected' : ''}>🏆 Gold</option>
                <option value="platinum" ${e.tier === 'platinum' ? 'selected' : ''}>💎 Platinum</option>
              </select>
            </div>
            <div class="form-group" style="margin:0;">
              <label class="form-label" style="font-size:11px;">Komisi / Diskon Voucher (%)</label>
              <input class="input mono" type="number" step="0.5" min="0" max="60" name="voucher_discount_pct" id="rfVDisc" value="${e.voucher_discount_pct ?? 15}">
              <div class="text-muted" style="font-size:10px;margin-top:3px;line-height:1.35;">Potongan harga modal voucher untuk reseller (dipakai jika paket tidak set margin tetap).</div>
            </div>
            <div class="form-group" style="margin:0;">
              <label class="form-label" style="font-size:11px;">Limit Kasbon / Piutang (Rp)</label>
              <input class="input mono" type="number" step="50000" min="0" name="credit_limit" id="rfCredit" value="${Math.round(Number(e.credit_limit || 0))}">
              <div class="text-muted" style="font-size:10px;margin-top:3px;line-height:1.35;">Batas maksimal saldo boleh minus (utang sementara) saat transaksi.</div>
            </div>
            <div class="form-group" style="margin:0;">
              <label class="form-label" style="font-size:11px;">Biaya Admin Loket Biller (Rp)</label>
              <input class="input mono" type="number" step="500" min="0" name="biller_admin_charge" id="rfAdminCharge" value="${Math.round(Number(e.biller_admin_charge ?? 2500))}">
              <div id="rfAdminHint" class="text-muted" style="font-size:10px;margin-top:3px;line-height:1.35;">Ditambahkan ke total bayar pelanggan di struk loket sebagai pendapatan loket (tidak memotong saldo).</div>
            </div>
            <div class="form-group" style="margin:0;">
              <label class="form-label" style="font-size:11px;">Fee Biller <span class="text-muted" style="font-weight:500;">(Komisi ISP)</span></label>
              <div style="display:grid;grid-template-columns:108px 1fr;gap:6px;">
                <select class="input" name="biller_fee_type" id="rfFeeType">
                  <option value="flat" ${(e.biller_fee_type || 'flat') === 'flat' ? 'selected' : ''}>Flat (Rp)</option>
                  <option value="percent" ${e.biller_fee_type === 'percent' ? 'selected' : ''}>Persen (%)</option>
                </select>
                <input class="input mono" type="number" step="0.5" min="0" name="biller_fee_value" id="rfFeeVal" value="${e.biller_fee_value ?? 2500}">
              </div>
              <div id="rfFeeHint" style="font-size:10px;margin-top:3px;line-height:1.35;color:#475569;"></div>
            </div>
            <div class="form-group" style="margin:0;">
              <label class="form-label" style="font-size:11px;">Kode Mitra ${isEdit ? '(Tetap)' : '(Auto)'}</label>
              <input class="input mono" name="code" value="${esc(e.code || '')}" placeholder="Otomatis" ${isEdit ? 'readonly' : ''}>
            </div>
            <div class="form-group full" style="margin:0;">
              <label class="form-label" style="font-size:11px;">Rekening Bank / Alamat Outlet</label>
              <input class="input" name="bank_info" value="${esc(e.bank_info || '')}" placeholder="BCA 1234567890 a.n ...">
            </div>
          </div>
        </div>
      </div>

      <div class="modal-footer-bar" style="padding-top:12px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" id="rfSubmitBtn" class="btn btn-sm" style="background:#0f172a;color:#fff;padding:8px 18px;font-weight:700;">✓ ${isEdit ? 'Simpan Perubahan' : 'Buat & Aktifkan Akun'}</button>
      </div>
    </form>
  `, 620);

  const form = document.getElementById('partnerRegForm');
  const hidMaster = document.getElementById('rfIsMasterHid');
  const hidAgentType = document.getElementById('rfAgentTypeHid');
  const hidScheme = document.getElementById('rfVcrSchemeHid');
  const sponsorWrap = document.getElementById('rfSponsorWrap');
  const sponsorSel = document.getElementById('rfSponsorSel');
  const chkBiller = document.getElementById('rfSvcBillerChk');
  const chkVoucher = document.getElementById('rfSvcVoucherChk');
  const cardBiller = document.getElementById('rfSvcBillerCard');
  const cardVoucher = document.getElementById('rfSvcVoucherCard');
  const vcrConfigWrap = document.getElementById('rfVoucherConfigWrap');
  const initBalInp = document.getElementById('rfInitBalInp');
  const deferChk = document.getElementById('rfDeferBalChk');
  const recBalText = document.getElementById('rfRecBalText');
  const balReadout = document.getElementById('rfBalReadout');
  const deferLbl = document.getElementById('rfDeferBalLbl');
  const minTopHid = document.getElementById('rfMinTopupHid');
  const popAreaSel = document.getElementById('rfPopAreaSel');
  const areaHid = document.getElementById('rfAreaHid');
  const restrictBtn = document.getElementById('rfPkgRestrictBtn');
  const freeNote = document.getElementById('rfPkgFreeNote');
  const pickWrap = document.getElementById('rfPkgPickWrap');
  let isPkgRestricted = initRestricted;

  // Sync Role Cards (plus smart Tier recommendation when creating)
  let tierManuallyEdited = isEdit;
  const tierSelEl = document.getElementById('rfTier');
  tierSelEl?.addEventListener('change', () => { tierManuallyEdited = true; });
  document.querySelectorAll('#rfRoleCards .inv-radio-card').forEach(btn => {
    btn.addEventListener('click', () => {
      const isM = btn.dataset.role === 'master';
      hidMaster.value = isM ? '1' : '0';
      document.querySelectorAll('#rfRoleCards .inv-radio-card').forEach(b => {
        const m = b.dataset.role === 'master';
        const on = (m === isM);
        b.classList.toggle('active', on);
        b.style.borderColor = on ? (m ? '#f59e0b' : '#10b981') : 'var(--border-strong)';
        b.style.background = on ? (m ? 'rgba(245,158,11,0.08)' : 'rgba(16,185,129,0.06)') : 'var(--bg-elevated)';
        b.style.boxShadow = on ? (m ? '0 0 0 1.5px rgba(245,158,11,0.25)' : '0 0 0 1.5px rgba(16,185,129,0.2)') : 'none';
      });
      if (sponsorWrap) sponsorWrap.style.display = isM ? 'none' : 'block';
      if (isM && sponsorSel) sponsorSel.value = '';
      if (!tierManuallyEdited && tierSelEl) {
        tierSelEl.value = isM ? 'gold' : 'silver';
      }
    });
  });

  // Randomize password helper
  document.getElementById('rfRandPassBtn')?.addEventListener('click', () => {
    const chars = 'abcdefghjkmnpqrstuvwxyz23456789';
    let pw = 'mitra';
    for (let i = 0; i < 4; i++) pw += chars[Math.floor(Math.random() * chars.length)];
    const pEl = document.getElementById('rfPassInp');
    if (pEl) pEl.value = pw;
  });

  // Sync POP / Area automatically in both Create & Edit modes
  if (popAreaSel && areaHid) {
    const syncAreaFromPop = () => {
      const opt = popAreaSel.options[popAreaSel.selectedIndex];
      areaHid.value = opt?.dataset?.area || '';
    };
    popAreaSel.addEventListener('change', syncAreaFromPop);
    if (!isEdit || !areaHid.value) syncAreaFromPop();
  }

  // Sync Initial Balance & Services
  let prevAutoRec = initRecMin;
  const syncServiceAndBal = (source = '') => {
    let bOn = Boolean(chkBiller?.checked);
    let vOn = Boolean(chkVoucher?.checked);
    if (!bOn && !vOn) {
      if (source === 'biller' && chkVoucher) { chkVoucher.checked = true; vOn = true; }
      else if (chkBiller) { chkBiller.checked = true; bOn = true; }
    }
    const atype = (bOn && vOn) ? 'both' : (bOn ? 'biller' : 'voucher');
    if (hidAgentType) hidAgentType.value = atype;
    if (cardBiller) {
      cardBiller.style.borderColor = bOn ? '#10b981' : 'var(--border-strong)';
      cardBiller.style.background = bOn ? 'rgba(16,185,129,0.06)' : 'var(--bg-elevated)';
    }
    if (cardVoucher) {
      cardVoucher.style.borderColor = vOn ? '#4f46e5' : 'var(--border-strong)';
      cardVoucher.style.background = vOn ? 'rgba(79,70,229,0.06)' : 'var(--bg-elevated)';
    }
    if (vcrConfigWrap) vcrConfigWrap.style.display = vOn ? 'block' : 'none';

    const recAmt = (bOn && vOn) ? 300000 : (bOn ? 200000 : 100000);
    const recLbl = (bOn && vOn) ? 'Biller + Reseller' : (bOn ? 'Loket Biller' : 'Reseller Voucher');
    if (recBalText) recBalText.innerHTML = `Min rekomendasi (${recLbl}): <b>${fmtRp(recAmt)}</b>`;
    if (deferLbl) deferLbl.textContent = `Isi saldo menyusul nanti (mulai Rp 0; top-up pertama tetap wajib min. ${fmtRp(recAmt)})`;
    if (minTopHid) minTopHid.value = String(recAmt);

    if (initBalInp) {
      if (deferChk?.checked) {
        initBalInp.value = 0;
        initBalInp.readOnly = true;
        initBalInp.style.opacity = '0.6';
      } else {
        if (initBalInp.readOnly || Number(initBalInp.value) === prevAutoRec) {
          initBalInp.value = recAmt;
        }
        initBalInp.readOnly = false;
        initBalInp.style.opacity = '1';
      }
      prevAutoRec = recAmt;
      const numVal = Math.max(0, Number(initBalInp.value || 0));
      if (balReadout) {
        balReadout.innerHTML = numVal > 0
          ? `Nominal terbaca: <b style="color:#059669;">${fmtRp(numVal)}</b>. Saldo ini langsung tersedia di dompet reseller.`
          : `Saldo awal diset <b style="color:#b45309;">Rp 0</b> (menyusul; top-up pertama min. <b>${fmtRp(recAmt)}</b>).`;
      }
    }
  };
  chkBiller?.addEventListener('change', () => syncServiceAndBal('biller'));
  chkVoucher?.addEventListener('change', () => syncServiceAndBal('voucher'));
  deferChk?.addEventListener('change', () => syncServiceAndBal('defer'));
  initBalInp?.addEventListener('input', () => syncServiceAndBal('input'));
  syncServiceAndBal();

  // Voucher Payment Scheme Radio Cards
  document.querySelectorAll('#rfVcrSchemeCards .inv-radio-card').forEach(btn => {
    btn.addEventListener('click', () => {
      const val = btn.dataset.val || 'flexible';
      hidScheme.value = val;
      document.querySelectorAll('#rfVcrSchemeCards .inv-radio-card').forEach(b => b.classList.toggle('active', b === btn));
    });
  });

  // Restrict Package Toggle + live selection counter
  const syncPkgSelCount = () => {
    const allChks = Array.from(form.querySelectorAll('.rf-allow-pkg-chk'));
    const selChks = allChks.filter(c => c.checked);
    const cntEl = document.getElementById('rfPkgSelCount');
    if (cntEl) {
      if (!allChks.length) {
        cntEl.innerHTML = 'Belum ada paket voucher aktif.';
        cntEl.style.color = 'var(--text-muted)';
      } else if (selChks.length === 0) {
        cntEl.innerHTML = '⚠ Pilih minimal 1 paket agar pembatasan berlaku (0 dipilih)';
        cntEl.style.color = '#be123c';
      } else {
        cntEl.innerHTML = `✓ <b>${selChks.length}</b> dari ${allChks.length} profil diizinkan:`;
        cntEl.style.color = '#047857';
      }
    }
    if (pickWrap) pickWrap.style.borderColor = (isPkgRestricted && allChks.length > 0 && selChks.length === 0) ? '#ef4444' : 'var(--border-strong)';
  };
  form.querySelectorAll('.rf-allow-pkg-chk').forEach(c => c.addEventListener('change', syncPkgSelCount));
  document.getElementById('rfPkgAllBtn')?.addEventListener('click', () => {
    form.querySelectorAll('.rf-allow-pkg-chk').forEach(c => { c.checked = true; });
    syncPkgSelCount();
  });
  document.getElementById('rfPkgNoneBtn')?.addEventListener('click', () => {
    form.querySelectorAll('.rf-allow-pkg-chk').forEach(c => { c.checked = false; });
    syncPkgSelCount();
  });
  restrictBtn?.addEventListener('click', () => {
    isPkgRestricted = !isPkgRestricted;
    if (freeNote) freeNote.style.display = isPkgRestricted ? 'none' : 'flex';
    if (pickWrap) pickWrap.style.display = isPkgRestricted ? 'block' : 'none';
    restrictBtn.textContent = isPkgRestricted ? '🔓 Izinkan Semua Paket' : '🔒 Batasi Paket Tertentu';
    syncPkgSelCount();
  });
  syncPkgSelCount();

  // Collapsible Advanced Fields & Biller Fee Live Explanation
  const advBtn = document.getElementById('rfAdvBtn');
  const advBox = document.getElementById('rfAdvBox');
  const feeTypeEl = document.getElementById('rfFeeType');
  const feeValEl = document.getElementById('rfFeeVal');
  const feeHintEl = document.getElementById('rfFeeHint');
  const syncBillerFeeHint = () => {
    if (!feeHintEl) return;
    const fType = feeTypeEl?.value || 'flat';
    const fVal = Math.max(0, Number(feeValEl?.value || 0));
    if (fType === 'percent') {
      feeHintEl.style.color = '#047857';
      feeHintEl.innerHTML = `Komisi dari ISP sebesar <b>${fVal}%</b> dari nominal tagihan (otomatis mengurangi saldo yang terpotong saat bayar tagihan).`;
    } else if (fVal > 0 && fVal < 50) {
      feeHintEl.style.color = '#b45309';
      feeHintEl.innerHTML = `⚠ Nominal <b>${fmtRp(fVal)}</b> sangat kecil untuk tipe Flat — jika maksudnya persen, ubah pilihan di kiri menjadi <b>Persen (%)</b>.`;
    } else {
      feeHintEl.style.color = '#475569';
      feeHintEl.innerHTML = `Komisi tetap dari ISP sebesar <b>${fmtRp(fVal)}</b> per transaksi (otomatis mengurangi saldo terpotong mitra).`;
    }
  };
  feeTypeEl?.addEventListener('change', syncBillerFeeHint);
  feeValEl?.addEventListener('input', syncBillerFeeHint);
  syncBillerFeeHint();

  advBtn?.addEventListener('click', () => {
    const open = advBox.style.display === 'none';
    advBox.style.display = open ? 'block' : 'none';
    advBtn.textContent = open ? '⚙ Sembunyikan Pengaturan Lanjutan ▴' : '⚙ Pengaturan Komisi, Tier, Fee Biller & Limit ▾';
  });

  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const submitBtn = document.getElementById('rfSubmitBtn');
    const body = Object.fromEntries(new FormData(ev.target).entries());
    if (hidAgentType.value === 'biller') {
      body.voucher_payment_scheme = 'flexible';
      body.allowed_package_ids = [];
    } else if (isPkgRestricted) {
      const picked = Array.from(form.querySelectorAll('.rf-allow-pkg-chk:checked')).map(c => Number(c.value)).filter(n => n > 0);
      if (!picked.length) {
        if (pickWrap) pickWrap.style.borderColor = '#ef4444';
        toast('Pilih minimal 1 paket voucher atau klik "Izinkan Semua Paket".', 'error');
        return;
      }
      body.allowed_package_ids = picked;
    } else {
      body.allowed_package_ids = [];
    }
    if (deferChk?.checked) body.initial_balance = 0;

    if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = '⏳ Menyimpan...'; }
    try {
      const res = await api('reseller_save', { method: 'POST', body });
      window._voucherResellerAgentsCache = null;
      closeModal();
      toast(res.message, 'success');
      if (typeof onSaved === 'function') {
        onSaved(res.data);
      } else {
        const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
        if (vc && typeof Views[state.route] === 'function') Views[state.route](vc);
      }
    } catch (err) {
      toast(err.message, 'error');
      if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = isEdit ? '✓ Simpan Perubahan' : '✓ Buat & Aktifkan Akun'; }
    }
  });
}

function openPartnerModalById(id) {
  const a = (_rpCache.agents || []).find(x => Number(x.id) === Number(id));
  if (a) openPartnerModal(a);
}

function openPartnerTopupModalById(id, afterCallback = null) {
  const a = (_rpCache.agents || []).find(x => Number(x.id) === Number(id));
  if (a) openPartnerTopupModal(a, afterCallback);
}

function openPartnerTopupModal(agent, afterCallback = null) {
  if (!agent) return;
  const defaultDue = new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10);
  const defaultPic = window.App?.state?.user?.full_name || 'Admin';
  openModal(`💳 Isi Saldo Deposit — ${esc(agent.name)}`, `
    <form id="rpTopupForm">
      <input type="hidden" name="reseller_id" value="${agent.id}">
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:14px;">
        <div style="padding:10px 12px;border-radius:10px;background:rgba(30,75,122,0.06);border:1px solid rgba(30,75,122,0.2);">
          <div style="font-size:10.5px;color:var(--text-muted);">Saldo Saat Ini</div>
          <div class="mono" style="font-weight:800;font-size:16px;white-space:nowrap;color:${agent.balance < 0 ? 'var(--rose)' : 'var(--emerald)'};">${fmtRp(agent.balance)}</div>
        </div>
        <div style="padding:10px 12px;border-radius:10px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.24);">
          <div style="font-size:10.5px;color:var(--text-muted);">Estimasi Saldo Baru</div>
          <div id="rpTopupNewBal" class="mono" style="font-weight:800;font-size:16px;white-space:nowrap;color:var(--accent);">${fmtRp(agent.balance + 500000)}</div>
        </div>
      </div>

      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Jenis Mutasi *</label>
          <select class="input" name="tx_type" id="rpTopupType">
            <option value="topup">💳 Top-Up Deposit Tunai / Transfer (+ Tambah Saldo &amp; Masuk Kas)</option>
            <option value="topup_kasbon">⏳ Isi Saldo Kasbon / Tempo (Masuk Penagihan Reseller)</option>
            <option value="settlement">💵 Koreksi Setoran Saldo (+ Kredit)</option>
            <option value="adjustment_credit">⚖ Koreksi Tambah Saldo (+ Kredit)</option>
            <option value="adjustment_debit">⚖ Koreksi Potong Saldo (- Debit)</option>
          </select>
        </div>
        <div class="form-group" id="rpPayMethodWrap">
          <label class="form-label">Metode Pembayaran</label>
          <select id="rpPayMethodSel" class="input" name="payment_method">
            <option value="Cash / Tunai">💵 Cash / Tunai</option>
            <option value="Transfer">🏦 Transfer</option>
            <option value="Kasbon / Tempo" hidden>⏳ Kasbon / Tempo (Bayar Nanti)</option>
          </select>
        </div>
        <div class="form-group" id="rpDueDateWrap">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;gap:6px;">
            <label class="form-label" style="margin:0;">Tanggal Jatuh Tempo</label>
            <button type="button" id="rpUseKasbonBtn" class="btn btn-ghost btn-sm inv-btn-xs" style="font-size:10px;padding:1px 6px;color:#b45309;border-color:rgba(217,119,6,0.35);">⏳ Pakai Kasbon</button>
          </div>
          <input id="rpDueDateInp" type="date" class="input mono" name="due_date" value="${esc(defaultDue)}" disabled>
        </div>
        <div class="form-group" id="rpCollectorWrap" style="display:none;">
          <label class="form-label">Nama Penagih / PIC <span class="text-muted" style="font-size:10px;font-weight:600;">🔒 Sesuai Akun</span></label>
          <input class="input" name="collector_name" value="${esc(defaultPic)}" readonly style="background:var(--bg-elevated);color:var(--text-secondary);cursor:not-allowed;" title="Terkunci sesuai akun login">
        </div>
        <div class="form-group" id="rpAreaWrap" style="display:none;">
          <label class="form-label">Wilayah / Area Penagihan</label>
          <input class="input" name="area" value="${esc(agent.area || '')}" placeholder="Wilayah / area mitra">
        </div>
        <div class="form-group full">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;flex-wrap:wrap;gap:4px;">
            <label class="form-label" style="margin:0;">Nominal (Rp) *</label>
            <div style="display:flex;gap:4px;flex-wrap:wrap;">
              ${[100000, 250000, 500000, 1000000, 2000000, 5000000].map(n => `<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" data-rpamt="${n}">${(n / 1000).toLocaleString('id-ID')}rb</button>`).join('')}
            </div>
          </div>
          <input class="input mono" type="number" min="1000" step="1000" name="amount" id="rpTopupAmt" value="500000" required>
        </div>
        <div class="form-group full">
          <label class="form-label">Catatan / Bukti Transfer</label>
          <input id="rpNotesInp" class="input" name="notes" placeholder="Contoh: Transfer masuk a.n ${esc(agent.owner_name || '')}">
        </div>
        <div id="rpKasbonHint" class="form-group full" style="display:none;padding:9px 12px;border-radius:10px;background:rgba(217,119,6,0.08);border:1px solid rgba(217,119,6,0.28);font-size:11.5px;color:#92400e;line-height:1.45;margin-bottom:0;">
          <b>⏳ Mode Penagihan Kasbon:</b> Saldo deposit mitra langsung bertambah saat ini, dan tagihan piutang otomatis masuk ke <b>Penagihan Reseller</b> sesuai <b>Tanggal Jatuh Tempo</b> &amp; <b>PIC</b>. Dana masuk ke <b>Buku Kas Global</b> setelah dibayar &amp; divalidasi di <b>Pelunasan Reseller</b>.
        </div>
      </div>

      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button id="rpSubmitBtn" type="submit" class="btn btn-emerald">✓ Proses Isi Saldo</button>
      </div>
    </form>
  `, 580);

  const form = document.getElementById('rpTopupForm');
  const elType = document.getElementById('rpTopupType');
  const paySel = document.getElementById('rpPayMethodSel');
  const dueInp = document.getElementById('rpDueDateInp');
  const useKasBtn = document.getElementById('rpUseKasbonBtn');
  const colWrap = document.getElementById('rpCollectorWrap');
  const areaWrap = document.getElementById('rpAreaWrap');
  const elAmt = document.getElementById('rpTopupAmt');
  const elNew = document.getElementById('rpTopupNewBal');
  const elNotes = document.getElementById('rpNotesInp');
  const kasHint = document.getElementById('rpKasbonHint');
  const submitBtn = document.getElementById('rpSubmitBtn');

  useKasBtn?.addEventListener('click', () => {
    if (elType) {
      elType.value = elType.value === 'topup_kasbon' ? 'topup' : 'topup_kasbon';
      recalc();
      if (elType.value === 'topup_kasbon') dueInp?.focus();
    }
  });

  const recalc = () => {
    const isKasbon = elType?.value === 'topup_kasbon';
    if (paySel) {
      paySel.disabled = isKasbon;
      if (isKasbon) {
        paySel.value = 'Kasbon / Tempo';
      } else if (paySel.value === 'Kasbon / Tempo') {
        paySel.value = 'Cash / Tunai';
      }
    }
    if (dueInp) {
      dueInp.disabled = !isKasbon;
      dueInp.required = isKasbon;
      dueInp.style.borderColor = isKasbon ? '#d97706' : '';
    }
    if (useKasBtn) {
      useKasBtn.textContent = isKasbon ? '✓ Kasbon Aktif' : '⏳ Pakai Kasbon';
      useKasBtn.style.background = isKasbon ? 'rgba(217,119,6,0.14)' : '';
    }
    if (colWrap) colWrap.style.display = isKasbon ? '' : 'none';
    if (areaWrap) areaWrap.style.display = isKasbon ? '' : 'none';
    if (kasHint) kasHint.style.display = isKasbon ? 'block' : 'none';
    if (elNotes) {
      elNotes.placeholder = isKasbon
        ? 'Contoh: Isi saldo kasbon tempo 2 hari'
        : `Contoh: Transfer masuk a.n ${agent.owner_name || ''}`;
    }
    if (submitBtn) {
      submitBtn.textContent = isKasbon ? '⏳ Proses Isi Saldo Kasbon' : '✓ Proses Isi Saldo';
    }
    const amt = Math.max(0, Number(elAmt.value || 0));
    const bal = elType.value === 'adjustment_debit' ? (Number(agent.balance) - amt) : (Number(agent.balance) + amt);
    elNew.textContent = fmtRp(bal);
    elNew.style.color = bal < 0 ? 'var(--rose)' : 'var(--emerald)';
  };
  elType?.addEventListener('change', recalc);
  elAmt?.addEventListener('input', recalc);
  form.querySelectorAll('[data-rpamt]').forEach(b => b.addEventListener('click', () => { elAmt.value = b.dataset.rpamt; recalc(); }));
  recalc();

  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    try {
      const res = await api('reseller_topup', { method: 'POST', body: Object.fromEntries(new FormData(ev.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      window.App?.refreshNavBadges?.();
      if (typeof afterCallback === 'function') {
        afterCallback();
      } else {
        const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
        if (vc && typeof Views[state.route] === 'function') Views[state.route](vc);
      }
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function togglePartnerStatus(id, name, currentStatus) {
  const lbl = currentStatus === 'active' ? 'SUSPEND' : 'AKTIFKAN KEMBALI';
  if (!confirm(`Yakin ingin ${lbl} mitra ${name}?`)) return;
  try {
    const res = await api('reseller_toggle', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc && typeof Views[state.route] === 'function') Views[state.route](vc);
  } catch (err) { toast(err.message, 'error'); }
}

export const exportsMap = {
  reseller_partners,
  switchPartnerTab,
  setPartnerHierarchyTab,
  copyPartnerRegLink,
  applyPartnerFilters,
  resetPartnerFilters,
  openPartnerModal,
  openPartnerModalById,
  openPartnerTopupModal,
  openPartnerTopupModalById,
  togglePartnerStatus,
};
