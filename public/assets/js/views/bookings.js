import { api, fmtRp, esc, escJs, statusBadge, opticalBadge, toast, openModal, closeModal, openDrawer, closeDrawer, navigate, canViewMoney, state, updateBookingBadge, mountOdpRadarWidget, parseGeoCoordPair, BILLING_PAY_METHOD_LABELS, PRORATA_MODE_LABELS, formatPayMethodLabel, formatProrataModeLabel } from './shared.js?v=12.61';

// =========================================================================
// 18. BOOKING, INSTALASI & AKTIVASI (SMART PSB INTAKE)
// =========================================================================
let _bookingViewMode = (() => {
  try {
    return localStorage.getItem('vizbill_psb_view_mode') === 'cards' ? 'cards' : 'table';
  } catch (_) {
    return 'table';
  }
})();
let _bookingStageFilter = 'all';
let _readySubTab = 'pending'; // pending | activated | both
let _bookingTechFilter = '';
let _bookingSourceFilter = '';
let _bookingServiceFilter = '';
let _bookingQuery = '';
let _bookingSlaOnly = false;
let _bookingFilterOpen = localStorage.getItem('vizbill_psb_filters_open') !== '0';
let _bookingCache = { items: [], stats: {}, technicians: [] };

const PSB_SLOTS = {
  pagi: 'Pagi (08:00–11:00)',
  siang: 'Siang (11:00–14:00)',
  sore: 'Sore (14:00–17:00)',
  fleksibel: 'Fleksibel',
};

function _fmtShortDate(iso) {
  const s = String(iso || '').trim().slice(0, 10);
  if (!/^\d{4}-\d{2}-\d{2}$/.test(s)) return s || '-';
  const [y, m, d] = s.split('-');
  const months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  return `${Number(d)} ${months[Number(m) - 1] || m} ${y}`;
}

function _initials(name) {
  return String(name || 'P').trim().split(/\s+/).slice(0, 2).map(w => (w[0] || '').toUpperCase()).join('') || 'P';
}

function psbSourceLabel(src) {
  return ({ admin: 'Admin', portal_web: 'Portal Web', whatsapp: 'WhatsApp', sales: 'Sales', reseller: 'Mitra/Agen' })[src] || src || 'Admin';
}



const BOOKING_STAGE_META = {
  all:                          { label: 'Semua Antrean PSB',        short: 'Semua',            tone: 'slate',   dot: '#64748b' },
  booked:                       { label: '1. Booking Masuk',          short: '1. Booking',       tone: 'amber',   dot: '#d97706' },
  survey_scheduled:             { label: '2. Terjadwal Survey & ODP', short: '2. Terjadwal',     tone: 'sky',     dot: '#0284c7' },
  installing:                   { label: '3. Proses Instalasi',       short: '3. Instalasi',     tone: 'violet',  dot: '#7c3aed' },
  ready_group:                  { label: '4. Aktivasi & Aktif',       short: '4. Aktivasi & Aktif', tone: 'emerald', dot: '#059669' },
  installed_pending_activation: { label: '4. Aktivasi & Aktif',       short: '4. Aktivasi & Aktif', tone: 'emerald', dot: '#059669' },
  activated:                    { label: '4. Aktivasi & Aktif',       short: '4. Aktivasi & Aktif', tone: 'emerald', dot: '#059669' },
  cancelled:                    { label: 'Dibatalkan',                short: 'Dibatalkan',       tone: 'rose',    dot: '#e11d48' },
};

const BOOKING_STAGE_LABELS = Object.fromEntries(
  Object.entries(BOOKING_STAGE_META).map(([k, v]) => [k, v.label])
);

const PSB_MODE_PILLS = {
  pppoe: '<span class="badge badge-info psb-tag-pill">PPPoE</span>',
  dedicated: '<span class="badge badge-purple psb-tag-pill">Dedicated</span>',
  hotspot: '<span class="badge badge-gold psb-tag-pill">Hotspot</span>',
};

const PSB_STAGE_TONE = {
  booked: 'amber',
  survey_scheduled: 'sky',
  installing: 'violet',
  installed_pending_activation: 'gold',
  activated: 'emerald',
  cancelled: 'rose',
};

function _psbModePill(mode) {
  return PSB_MODE_PILLS[String(mode || 'pppoe').toLowerCase()] || '<span class="badge badge-muted psb-tag-pill">PPPoE</span>';
}

function _deriveBookingRow(b, nowTs) {
  const isSlaLate = !['activated', 'cancelled'].includes(b.status)
    && b.sla_deadline
    && Date.parse(String(b.sla_deadline).replace(' ', 'T')) < nowTs;
  const slotKey = b.scheduled_slot || b.preferred_slot || '';
  return {
    isSlaLate,
    slotTxt: PSB_SLOTS[slotKey] || slotKey || '-',
    dateTxt: _fmtShortDate(b.scheduled_date || b.preferred_date),
    tone: PSB_STAGE_TONE[b.status] || 'slate',
    hasOptical: Boolean(b.installed_at && (b.odp_code || Number(b.rx_power_dbm || 0) < 0)),
    feeNum: Number(b.installation_fee || 0),
  };
}

function buildPsbMicroCards(st, items, isReadyGroup, pendingReadyItems, activatedItems) {
  const stageMeta = BOOKING_STAGE_META[_bookingStageFilter] || BOOKING_STAGE_META.all;
  const openTotal = Math.max(1, Number(st.open_pipeline || 0));
  const slaOverdue = Number(st.sla_overdue || 0);

  let midCard;
  if (isReadyGroup) {
    midCard = {
      title: 'Siap Aktivasi',
      val: pendingReadyItems.length,
      pill: `Aktif: ${activatedItems.length}`,
      tone: 'emerald',
      ico: '⚡',
      pct: Math.min(100, Math.round((pendingReadyItems.length / Math.max(1, pendingReadyItems.length + activatedItems.length)) * 100)),
    };
  } else if (_bookingStageFilter === 'installing') {
    midCard = {
      title: 'Sedang Instalasi',
      val: Number(st.installing || 0),
      pill: `Siap Aktif: ${st.installed_pending_activation || 0}`,
      tone: 'violet',
      ico: '🔧',
      pct: Math.min(100, Math.round((Number(st.installing || 0) / openTotal) * 100)),
    };
  } else if (_bookingStageFilter === 'survey_scheduled') {
    midCard = {
      title: 'Terjadwal ODP',
      val: Number(st.survey_scheduled || 0),
      pill: `Pasang: ${st.installing || 0}`,
      tone: 'sky',
      ico: '📐',
      pct: Math.min(100, Math.round((Number(st.survey_scheduled || 0) / openTotal) * 100)),
    };
  } else {
    midCard = {
      title: 'Siap Aktivasi',
      val: Number(st.installed_pending_activation || 0),
      pill: `Aktif: ${st.activated || 0}`,
      tone: 'emerald',
      ico: '⚡',
      pct: Math.min(100, Math.round((Number(st.installed_pending_activation || 0) / openTotal) * 100)),
    };
  }

  const cards = [
    {
      title: stageMeta.short,
      val: items.length,
      pill: `Open: ${st.open_pipeline || 0}`,
      tone: stageMeta.tone,
      ico: '◈',
      pct: Math.min(100, Math.round((items.length / Math.max(1, Number(st.total || openTotal))) * 100)),
    },
    {
      title: 'Jadwal Hari Ini',
      val: Number(st.today_schedule || 0),
      pill: 'Slot Hari Ini',
      tone: 'amber',
      ico: '◷',
      pct: Math.min(100, Math.round((Number(st.today_schedule || 0) / openTotal) * 100)),
    },
    midCard,
    {
      title: 'SLA > 24 Jam',
      val: slaOverdue,
      pill: _bookingSlaOnly ? 'Filter ON' : 'Klik Filter',
      tone: 'rose',
      ico: '⚠',
      pct: Math.min(100, Math.round((slaOverdue / openTotal) * 100)),
      clickable: true,
      active: _bookingSlaOnly,
      pulse: slaOverdue > 0,
    },
  ];

  return `
    <div class="psb-micro-grid">
      ${cards.map(c => {
        const tag = c.clickable ? 'button' : 'div';
        const attrs = c.clickable
          ? `type="button" onclick="Views.toggleBookingSlaFilter()" title="Filter antrean melewati SLA 24 jam"`
          : '';
        return `
          <${tag} class="psb-micro-card psb-tone-${c.tone} ${c.clickable ? 'is-clickable' : ''} ${c.active ? 'is-active' : ''}" ${attrs}>
            <div class="psb-micro-ico">${c.ico}</div>
            <div class="psb-micro-body">
              <div class="psb-micro-top">
                <span class="psb-micro-lbl">${c.pulse ? '<span class="psb-pulse-dot"></span>' : ''}${esc(c.title)}</span>
                <span class="psb-micro-pill">${esc(c.pill)}</span>
              </div>
              <div class="psb-micro-bottom">
                <span class="psb-micro-val">${c.val}</span>
                <span class="psb-micro-track"><span class="psb-micro-fill" style="width:${Math.max(c.val > 0 ? 12 : 0, c.pct)}%;"></span></span>
              </div>
            </div>
          </${tag}>
        `;
      }).join('')}
    </div>
  `;
}

async function bookings(el, forcedStage = null) {
  if (forcedStage !== null) {
    _bookingStageFilter = forcedStage;
  }
  if (!state.cache.packages.length || !state.cache.pops.length) {
    await App.prefetchReferenceData();
  }
  const res = await api('bookings', {
    params: {
      status: _bookingStageFilter !== 'all' ? _bookingStageFilter : '',
      technician_id: _bookingTechFilter,
      source_channel: _bookingSourceFilter,
      service_type: _bookingServiceFilter,
      q: _bookingQuery,
    },
  });
  _bookingCache = res.data || { items: [], stats: {}, technicians: [] };
  const rawItems = _bookingCache.items || [];
  const st = _bookingCache.stats || {};
  const techs = _bookingCache.technicians || [];
  updateBookingBadge(st);

  const nowTs = Date.now();
  const isReadyGroup = _bookingStageFilter === 'ready_group' || _bookingStageFilter === 'installed_pending_activation' || _bookingStageFilter === 'activated';
  const pendingReadyItems = isReadyGroup ? rawItems.filter(b => b.status === 'installed_pending_activation') : [];
  const activatedItems = isReadyGroup ? rawItems.filter(b => b.status === 'activated') : [];

  let items = rawItems;
  if (isReadyGroup) {
    if (_readySubTab === 'pending') items = pendingReadyItems;
    else if (_readySubTab === 'activated') items = activatedItems;
  }
  if (_bookingSlaOnly) {
    items = items.filter(b => !['activated', 'cancelled'].includes(b.status) && b.sla_deadline && Date.parse(b.sla_deadline.replace(' ', 'T')) < nowTs);
  }

  const publicBookingUrl = new URL('portal.php?mode=booking', window.location.href).toString();
  const activeFilterChips = [];
  if (_bookingQuery) activeFilterChips.push({ key: 'q', label: `Cari: "${_bookingQuery}"` });
  if (_bookingTechFilter) {
    const selTech = techs.find(t => String(t.id) === String(_bookingTechFilter));
    activeFilterChips.push({ key: 'tech', label: `Teknisi: ${selTech ? selTech.full_name : '#' + _bookingTechFilter}` });
  }
  if (_bookingServiceFilter) {
    const svcLbl = ({ pppoe: 'PPPoE', dedicated: 'Dedicated', hotspot: 'Member Hotspot' })[_bookingServiceFilter] || _bookingServiceFilter;
    activeFilterChips.push({ key: 'service', label: `Layanan: ${svcLbl}` });
  }
  if (_bookingSourceFilter) {
    activeFilterChips.push({ key: 'source', label: `Sumber: ${psbSourceLabel(_bookingSourceFilter)}` });
  }
  if (_bookingSlaOnly) {
    activeFilterChips.push({ key: 'sla', label: 'SLA Terlambat' });
  }
  const activeFilterCount = activeFilterChips.length;
  const hasFilters = activeFilterCount > 0;
  const readyTotalCount = Number(st.installed_pending_activation || 0) + Number(st.activated || 0);
  const stageNav = [
    { key: 'all', label: 'Semua', cnt: st.total || 0 },
    { key: 'booked', label: '1. Booking', cnt: st.booked || 0 },
    { key: 'survey_scheduled', label: '2. Terjadwal', cnt: st.survey_scheduled || 0 },
    { key: 'installing', label: '3. Instalasi', cnt: st.installing || 0 },
    { key: 'ready_group', label: '4. Aktivasi & Aktif', cnt: readyTotalCount },
    { key: 'cancelled', label: 'Dibatalkan', cnt: st.cancelled || 0 },
  ];

  const isAllMenu = state.route === 'bookings_all';
  const visibleStageNav = isAllMenu
    ? stageNav
    : stageNav.filter(s => _bookingStageFilter === s.key || (s.key === 'ready_group' && isReadyGroup));

  el.innerHTML = `
    <div class="psb-cmd-bar">
      <div class="psb-cmd-top">
        <div class="psb-nav-pills">
          ${visibleStageNav.map(s => {
            const isAct = _bookingStageFilter === s.key || (s.key === 'ready_group' && isReadyGroup);
            const meta = BOOKING_STAGE_META[s.key] || BOOKING_STAGE_META.all;
            if (!isAllMenu) {
              return `<span class="psb-nav-pill active psb-pill-static" style="--stage-dot:${meta.dot};"><span class="psb-stage-dot"></span><span>${esc(s.label)}</span><span class="psb-nav-cnt">${s.cnt}</span></span>`;
            }
            return `<button type="button" class="psb-nav-pill ${isAct ? 'active' : ''}" style="--stage-dot:${meta.dot};" onclick="Views.setBookingStageFilter('${s.key}')"><span class="psb-stage-dot"></span><span>${esc(s.label)}</span><span class="psb-nav-cnt">${s.cnt}</span></button>`;
          }).join('')}
        </div>
        <div class="psb-cmd-actions">
          <div class="psb-view-switch" role="group" aria-label="Mode tampilan antrean">
            <button type="button" class="psb-view-btn ${_bookingViewMode === 'table' ? 'active' : ''}" onclick="Views.setBookingViewMode('table')" title="Tampilan Tabel Ringkas">☰ Tabel</button>
            <button type="button" class="psb-view-btn ${_bookingViewMode === 'cards' ? 'active' : ''}" onclick="Views.setBookingViewMode('cards')" title="Tampilan Mini Card">◫ Kartu</button>
          </div>
          <button id="bookingFilterToggleBtn" type="button" class="btn ${_bookingFilterOpen || hasFilters ? 'btn-soft-accent' : 'btn-ghost'} btn-sm" onclick="Views.toggleBookingFiltersPanel()" aria-expanded="${_bookingFilterOpen ? 'true' : 'false'}" data-active-cnt="${activeFilterCount}" title="Tampilkan atau sembunyikan panel filter">
            ${_bookingFilterOpen ? `🔍 Sembunyikan Filter${hasFilters ? ` (${activeFilterCount})` : ''} ▴` : `🔍 Tampilkan Filter${hasFilters ? ` (${activeFilterCount} Aktif)` : ''} ▾`}
          </button>
          <button id="bookingQuickResetBtn" type="button" class="btn btn-ghost btn-sm psb-quick-reset ${hasFilters && !_bookingFilterOpen ? '' : 'is-hidden'}" onclick="Views.resetBookingFilters()" title="Reset semua filter aktif">↺ Reset</button>
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.copyBookingPortalLink('${escJs(publicBookingUrl)}')" title="${esc(publicBookingUrl)}">📋 Link</button>
          <a class="btn btn-ghost btn-sm" href="portal.php?mode=booking" target="_blank">Portal ↗</a>
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.openBookingModal()">+ Booking</button>
        </div>
      </div>

      <div id="bookingFilterPanel" class="psb-filter-panel ${_bookingFilterOpen ? '' : 'is-hidden'}">
        <div class="psb-filter-grid">
          <div class="psb-filter-search">
            <input id="bookingSearchInput" class="input" placeholder="Cari kode PSB, token, nama, WA, alamat, SN..." value="${esc(_bookingQuery)}" onkeydown="if(event.key==='Enter')Views.applyBookingFilters()">
            <span class="psb-filter-search-ico">🔍</span>
          </div>
          <select id="bookingTechFilterSel" class="input psb-filter-sel" onchange="Views.applyBookingFilters()">
            <option value="">👷 Semua Teknisi</option>
            ${(() => {
              const fTechs = techs.filter(t => Boolean(t.is_field_tech) || Number(t.date_load_total || 0) > 0 || String(_bookingTechFilter) === String(t.id));
              const list = fTechs.length ? fTechs : techs;
              return list.map(t => `<option value="${t.id}" ${String(_bookingTechFilter) === String(t.id) ? 'selected' : ''}>${esc(t.full_name)} (${t.date_load_total || 0})</option>`).join('');
            })()}
          </select>
          <select id="bookingServiceFilterSel" class="input psb-filter-sel" onchange="Views.applyBookingFilters()">
            <option value="">🌐 Semua Layanan</option>
            <option value="pppoe" ${_bookingServiceFilter === 'pppoe' ? 'selected' : ''}>PPPoE</option>
            <option value="dedicated" ${_bookingServiceFilter === 'dedicated' ? 'selected' : ''}>Dedicated</option>
            <option value="hotspot" ${_bookingServiceFilter === 'hotspot' ? 'selected' : ''}>Member Hotspot</option>
          </select>
          <select id="bookingSourceFilterSel" class="input psb-filter-sel" onchange="Views.applyBookingFilters()">
            <option value="">📥 Semua Sumber</option>
            <option value="admin" ${_bookingSourceFilter === 'admin' ? 'selected' : ''}>Admin</option>
            <option value="portal_web" ${_bookingSourceFilter === 'portal_web' ? 'selected' : ''}>Portal Web</option>
            <option value="whatsapp" ${_bookingSourceFilter === 'whatsapp' ? 'selected' : ''}>WhatsApp</option>
            <option value="sales" ${_bookingSourceFilter === 'sales' ? 'selected' : ''}>Sales</option>
            <option value="reseller" ${_bookingSourceFilter === 'reseller' ? 'selected' : ''}>Mitra/Agen</option>
          </select>
          <div class="psb-filter-btns">
            <button type="button" class="btn ${_bookingSlaOnly ? 'btn-danger' : 'btn-ghost'} btn-sm" onclick="Views.toggleBookingSlaFilter()" title="Filter antrean melewati target SLA 24 jam">
              ⏱ SLA <span class="badge ${Number(st.sla_overdue || 0) > 0 ? 'badge-rose' : 'badge-muted'} mono" style="margin-left:3px;">${st.sla_overdue || 0}</span>
            </button>
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyBookingFilters()">Terapkan</button>
            ${hasFilters ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetBookingFilters()" title="Reset semua filter">↺ Reset</button>` : ''}
          </div>
        </div>
        ${hasFilters ? `
          <div class="psb-active-filters">
            <span class="psb-active-filters-lbl">Filter Aktif:</span>
            ${activeFilterChips.map(ch => `
              <button type="button" class="psb-filter-chip" onclick="Views.clearSingleBookingFilter('${ch.key}')" title="Hapus filter ini">
                <span>${esc(ch.label)}</span><span class="psb-chip-x">&times;</span>
              </button>
            `).join('')}
          </div>
        ` : ''}
      </div>
    </div>

    ${buildPsbMicroCards(st, items, isReadyGroup, pendingReadyItems, activatedItems)}

    <div class="card psb-surface-card">
      <div class="psb-toolbar-row">
        <div class="psb-toolbar-title-wrap">
          <div class="psb-toolbar-heading">
            <span class="psb-stage-accent-dot" style="background:${(BOOKING_STAGE_META[_bookingStageFilter] || BOOKING_STAGE_META.all).dot};"></span>
            <span>${esc(BOOKING_STAGE_LABELS[_bookingStageFilter] || 'Antrean PSB')}</span>
            <span class="badge badge-info mono psb-tag-pill">${items.length} Data</span>
            ${hasFilters ? `<span class="badge badge-amber mono psb-tag-pill">${activeFilterCount} Filter</span>` : ''}
          </div>
          <div class="psb-toolbar-meta">Open: <b>${st.open_pipeline || 0}</b> &bull; Hari ini: <b>${st.today_schedule || 0}</b> &bull; Siap aktif: <b>${st.installed_pending_activation || 0}</b></div>
        </div>
        <div class="psb-toolbar-right">
          ${isReadyGroup ? `
            <div class="psb-ready-tabs">
              <button type="button" class="psb-ready-tab ${_readySubTab === 'pending' ? 'active' : ''}" onclick="Views.setReadySubTab('pending')">⚡ Siap Aktivasi <span class="mono">(${pendingReadyItems.length})</span></button>
              <button type="button" class="psb-ready-tab ${_readySubTab === 'activated' ? 'active' : ''}" onclick="Views.setReadySubTab('activated')">✓ Sudah Aktif <span class="mono">(${activatedItems.length})</span></button>
              <button type="button" class="psb-ready-tab ${_readySubTab === 'both' ? 'active' : ''}" onclick="Views.setReadySubTab('both')">Semua <span class="mono">(${rawItems.length})</span></button>
            </div>
          ` : ''}
        </div>
      </div>

      ${_bookingViewMode === 'cards' ? renderBookingMiniCards(items) : renderBookingTable(items)}
    </div>
  `;
}

const bookings_all = (el) => bookings(el, 'all');
const bookings_booked = (el) => bookings(el, 'booked');
const bookings_scheduled = (el) => bookings(el, 'survey_scheduled');
const bookings_installing = (el) => bookings(el, 'installing');
const bookings_ready = (el) => bookings(el, 'ready_group');
const bookings_activated = (el) => { _readySubTab = 'activated'; return bookings(el, 'ready_group'); };
const bookings_cancelled = (el) => bookings(el, 'cancelled');

function renderBookingCardAction(b) {
  switch (b.status) {
    case 'booked':
      return `<button class="btn btn-primary btn-sm psb-act-main" onclick="Views.openBookingScheduleModal(${b.id})">📅 Jadwalkan</button>`;
    case 'survey_scheduled':
      return `<button class="btn btn-primary btn-sm psb-act-main" onclick="Views.startBookingInstall(${b.id})">🔧 Mulai Pasang</button>
              <a class="btn btn-ghost btn-sm" href="print.php?type=spk&booking_id=${b.id}" target="_blank" title="Cetak SPK">🖨 SPK</a>`;
    case 'installing':
      return `<button class="btn btn-emerald btn-sm psb-act-main" onclick="Views.openBookingCompleteModal(${b.id})">✓ Selesai &amp; QA</button>
              <a class="btn btn-ghost btn-sm" href="print.php?type=spk&booking_id=${b.id}" target="_blank" title="Cetak SPK">🖨</a>`;
    case 'installed_pending_activation':
      return `<button class="btn btn-gold btn-sm psb-act-main" onclick="Views.openBookingActivateModal(${b.id})">⚡ Aktivasi 1-Klik</button>
              <a class="btn btn-ghost btn-sm" href="print.php?type=bast&booking_id=${b.id}" target="_blank" title="Cetak BAST">🖨</a>`;
    case 'activated':
      return `<button class="btn btn-ghost btn-sm psb-act-main" onclick="Views.openCustomerDrawer(${b.customer_id})">👤 Profil</button>
              <a class="btn btn-ghost btn-sm" href="print.php?type=bast&booking_id=${b.id}" target="_blank" title="Cetak BAST">🖨 BAST</a>`;
    default:
      return `<button class="btn btn-ghost btn-sm psb-act-main" onclick="Views.reopenBookingAction(${b.id})">↺ Buka Kembali</button>`;
  }
}

function renderBookingRowActions(b) {
  const canCancel = !['activated', 'cancelled'].includes(String(b.status || '').toLowerCase());
  return `
    ${renderBookingCardAction(b)}
    <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openBookingDrawer(${b.id})" title="Detail &amp; Log">Detail</button>
    ${canCancel ? `<button type="button" class="btn btn-danger btn-sm psb-act-cancel" onclick="Views.cancelBookingPrompt(${b.id}, '${escJs(b.booking_code)}')" title="Batalkan Antrean Booking &amp; Lepas ODP">✕ Batal</button>` : ''}
  `;
}

function renderBookingKanban(items) {
  const cols = [
    { key: 'booked', title: '1. Booking Masuk', color: 'var(--amber)' },
    { key: 'survey_scheduled', title: '2. Terjadwal & ODP', color: 'var(--accent)' },
    { key: 'installing', title: '3. Proses Instalasi', color: 'var(--purple)' },
    { key: 'installed_pending_activation', title: '4. Siap Aktivasi', color: 'var(--gold)' },
    { key: 'activated', title: '5. Aktif & Online', color: 'var(--emerald)' },
  ];
  const nowTs = Date.now();
  return `
    <div class="pipeline-board">
      ${cols.map(col => {
        const list = items.filter(x => x.status === col.key);
        return `
          <div class="pipeline-col">
            <div class="pipeline-col-head">
              <span style="color:${col.color};">${esc(col.title)}</span>
              <span class="badge badge-muted">${list.length}</span>
            </div>
            ${list.length === 0 ? `<div class="text-muted" style="font-size:12px;text-align:center;padding:24px 8px;">Tidak ada antrean</div>` : list.map(b => {
              const isSlaLate = !['activated', 'cancelled'].includes(b.status) && b.sla_deadline && Date.parse(b.sla_deadline.replace(' ', 'T')) < nowTs;
              return `
                <div class="pipeline-card">
                  <div style="display:flex;justify-content:space-between;align-items:center;gap:4px;">
                    <span class="mono" style="font-size:11px;font-weight:800;color:var(--accent);">${esc(b.booking_code)}</span>
                    <div style="display:flex;gap:4px;">
                      ${isSlaLate ? '<span class="badge badge-danger" style="font-size:9.5px;padding:2px 5px;">SLA!</span>' : ''}
                      <span class="badge badge-muted" style="font-size:9.5px;padding:2px 5px;">${esc(psbSourceLabel(b.source_channel))}</span>
                    </div>
                  </div>
                  <div>
                    <div style="font-weight:700;font-size:13.5px;line-height:1.25;">${esc(b.full_name)}</div>
                    <div class="text-muted mono" style="font-size:11px;">${esc(b.phone)} • ${esc(b.area || b.pop_city || '-')}</div>
                  </div>
                  <div style="font-size:11.5px;padding:6px 8px;border-radius:8px;background:var(--bg-elevated);display:flex;justify-content:space-between;gap:6px;">
                    <span><b>${esc(b.package_name || '-')}</b></span>
                    <span class="mono" style="color:${Number(b.installation_fee) > 0 ? 'var(--gold)' : 'var(--emerald)'};">${Number(b.installation_fee) > 0 ? fmtRp(b.installation_fee) : 'Free PSB'}</span>
                  </div>
                  ${b.technician_name ? `<div style="font-size:11px;color:var(--text-secondary);">👷 ${esc(b.technician_name)} • ${esc(b.scheduled_date || b.preferred_date || '-')}</div>` : `<div style="font-size:11px;color:var(--text-muted);">📅 Minat: ${esc(b.preferred_date || '-')} (${esc(b.preferred_slot || 'pagi')})</div>`}
                  ${b.odp_code ? `<div style="font-size:11px;display:flex;justify-content:space-between;align-items:center;"><span class="mono">🔌 ${esc(b.odp_code)} #${b.odp_port || '-'}</span>${b.installed_at && (b.odp_code || Number(b.rx_power_dbm || 0) < 0) ? opticalBadge(b.rx_power_dbm) : ''}</div>` : ''}
                  ${b.customer_code ? `<div class="mono" style="font-size:11px;color:var(--emerald);font-weight:700;">✓ ${esc(b.customer_code)} (${esc(b.pppoe_username || '-')})</div>` : ''}
                  <div style="display:flex;gap:6px;margin-top:4px;">
                    ${renderBookingCardAction(b)}
                    <button class="btn btn-ghost btn-sm" onclick="Views.openBookingDrawer(${b.id})" title="Detail & Log">🔍</button>
                  </div>
                </div>
              `;
            }).join('')}
          </div>
        `;
      }).join('')}
    </div>
  `;
}

function renderBookingMiniCards(items) {
  if (!items.length) {
    return `<div class="text-muted" style="text-align:center;padding:32px 12px;font-size:12px;">Belum ada data antrean yang cocok dengan filter saat ini.</div>`;
  }
  const nowTs = Date.now();
  return `
    <div class="psb-mini-grid">
      ${items.map(b => {
        const d = _deriveBookingRow(b, nowTs);
        return `
          <div class="psb-mini-card psb-tone-${d.tone}">
            <div class="psb-mini-head">
              <div class="psb-mini-code-wrap">
                <span class="mono psb-mini-code">${esc(b.booking_code)}</span>
                ${_psbModePill(b.service_type)}
                ${d.isSlaLate ? '<span class="badge badge-danger psb-tag-pill">SLA!</span>' : ''}
              </div>
              ${statusBadge(b.status)}
            </div>

            <div class="psb-mini-cust">
              <span class="psb-avatar">${esc(_initials(b.full_name))}</span>
              <div class="psb-mini-cust-info">
                <div class="psb-mini-name">${esc(b.full_name)}</div>
                <div class="mono text-muted psb-mini-sub" title="${esc(b.address || '')}">${esc(b.phone)} &bull; ${esc(b.area || b.pop_city || '-')}</div>
              </div>
              <span class="psb-slot-pill">${esc(psbSourceLabel(b.source_channel))}</span>
            </div>

            <div class="psb-mini-actions">
              ${renderBookingRowActions(b)}
            </div>

            <div class="psb-mini-meta-box">
              <div class="psb-mini-meta-row">
                <span class="psb-mini-pkg">${esc(b.package_name || '-')}</span>
                <span class="mono ${d.feeNum > 0 ? 'text-gold' : 'text-emerald'}" style="font-weight:700;font-size:10.5px;">${d.feeNum > 0 ? fmtRp(d.feeNum) : 'Gratis PSB'}</span>
              </div>
              <div class="psb-mini-meta-row text-secondary">
                <span>${b.technician_name ? `👷 ${esc(b.technician_name)}` : '⏳ Menunggu Jadwal'}${Array.isArray(b.technician_ids) && b.technician_ids.length > 1 ? ` <b>(Tim ${b.technician_ids.length})</b>` : ''}</span>
                <span class="mono">${esc(d.dateTxt)}</span>
              </div>
              <div class="psb-mini-meta-row">
                <span class="mono text-muted">${b.odp_code ? `🔌 ${esc(b.odp_code)} #${b.odp_port || '-'}` : '🔌 Belum ODP'}</span>
                <span class="psb-mini-tech-badges">
                  ${d.hasOptical ? opticalBadge(b.rx_power_dbm) : ''}
                  ${b.customer_code ? `<span class="badge badge-success mono psb-tag-pill">✓ ${esc(b.customer_code)}</span>` : (b.pppoe_username ? `<span class="mono text-muted" style="font-size:10px;">${esc(b.pppoe_username)}</span>` : '')}
                </span>
              </div>
            </div>
          </div>
        `;
      }).join('')}
    </div>
  `;
}

function renderBookingTable(items) {
  const nowTs = Date.now();
  return `
      <div class="table-wrap psb-table-wrap">
        <table class="data-table psb-table">
          <thead>
            <tr>
              <th>Kode &amp; Mode</th>
              <th>Aksi</th>
              <th>Calon Pelanggan</th>
              <th>Paket &amp; Biaya PSB</th>
              <th>Teknisi &amp; Jadwal</th>
              <th>ODP / Optik / User</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            ${items.length === 0 ? `<tr><td colspan="7" class="text-muted" style="text-align:center;padding:30px;">Belum ada data booking yang cocok dengan filter saat ini.</td></tr>` : items.map(b => {
              const d = _deriveBookingRow(b, nowTs);
              return `
              <tr>
                <td>
                  <div style="display:flex;align-items:center;gap:4px;flex-wrap:wrap;">
                    <span class="mono" style="font-weight:800;color:var(--accent);font-size:11.5px;white-space:nowrap;">${esc(b.booking_code)}</span>
                    ${_psbModePill(b.service_type)}
                    ${d.isSlaLate ? '<span class="badge badge-danger psb-tag-pill">SLA!</span>' : ''}
                  </div>
                  <div style="display:flex;align-items:center;gap:4px;margin-top:3px;flex-wrap:wrap;">
                    <span class="psb-slot-pill">${esc(b.tracking_token)}</span>
                    <span class="text-muted" style="font-size:10px;">${esc(psbSourceLabel(b.source_channel))}</span>
                  </div>
                </td>
                <td>
                  <div class="psb-row-actions">
                    ${renderBookingRowActions(b)}
                  </div>
                </td>
                <td>
                  <div style="display:flex;align-items:center;gap:7px;">
                    <span class="psb-avatar">${esc(_initials(b.full_name))}</span>
                    <div style="min-width:0;">
                      <div style="font-weight:700;font-size:12px;line-height:1.2;">${esc(b.full_name)}</div>
                      <div class="text-muted mono" style="font-size:10px;margin-top:1px;">${esc(b.phone)} &bull; ${esc(b.area || b.pop_city || '-')}</div>
                      <div class="text-muted psb-addr" title="${esc(b.address || '')}">${esc(b.address || '-')}</div>
                    </div>
                  </div>
                </td>
                <td>
                  <div style="font-weight:700;font-size:11.5px;line-height:1.25;">${esc(b.package_name || '-')}</div>
                  <div style="margin-top:3px;">
                    ${d.feeNum > 0
                      ? `<span class="badge badge-gold mono psb-tag-pill">PSB: ${fmtRp(d.feeNum)}</span>`
                      : `<span class="badge badge-success psb-tag-pill">PSB: Gratis</span>`}
                  </div>
                </td>
                <td>
                  <div style="display:flex;align-items:center;gap:4px;flex-wrap:wrap;line-height:1.25;">${b.technician_name
                    ? `<span style="font-weight:700;font-size:11.5px;">👷 ${esc(b.technician_name)}</span>${Array.isArray(b.technician_ids) && b.technician_ids.length > 1 ? `<span class="badge badge-info psb-tag-pill">Tim ${b.technician_ids.length}</span>` : ''}`
                    : '<span class="badge badge-muted psb-tag-pill">Menunggu Jadwal</span>'}</div>
                  <div style="display:flex;align-items:center;gap:4px;margin-top:3px;flex-wrap:wrap;">
                    <span class="mono text-secondary" style="font-size:10px;white-space:nowrap;">${esc(d.dateTxt)}</span>
                    <span class="psb-slot-pill">${esc(d.slotTxt)}</span>
                  </div>
                </td>
                <td>
                  <div class="mono" style="font-size:10.5px;font-weight:600;">${b.odp_code ? `🔌 ${esc(b.odp_code)} #${b.odp_port || '-'}` : '<span class="text-muted">Belum alokasi ODP</span>'}</div>
                  <div style="display:flex;gap:4px;align-items:center;margin-top:3px;flex-wrap:wrap;">
                    ${d.hasOptical ? opticalBadge(b.rx_power_dbm) : ''}
                    ${b.ont_name ? `<span class="badge badge-muted psb-tag-pill">📡 ${esc(b.ont_name)}</span>` : ''}
                    ${b.pppoe_username ? `<span class="mono text-muted" style="font-size:10px;">${esc(b.pppoe_username)}</span>` : ''}
                    ${b.customer_code ? `<span class="badge badge-success mono psb-tag-pill">✓ ${esc(b.customer_code)}</span>` : ''}
                    ${b.status === 'cancelled' && b.cancel_reason ? `<span class="text-muted" style="font-size:10px;max-width:155px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="${esc(b.cancel_reason)}">${esc(b.cancel_reason)}</span>` : ''}
                  </div>
                </td>
                <td>${statusBadge(b.status)}</td>
              </tr>`;
            }).join('')}
          </tbody>
        </table>
      </div>
  `;
}

function copyBookingPortalLink(url) {
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(url).then(() => toast('Link Booking Mandiri disalin ke clipboard!', 'success')).catch(() => toast(url, 'info'));
  } else {
    toast(url, 'info');
  }
}

function refreshCurrentBookingView() {
  const vc = document.getElementById('viewContainer');
  if (vc && String(state.route || '').startsWith('bookings')) {
    return bookings(vc, null);
  }
  return navigate('bookings');
}

function setBookingViewMode(mode) {
  _bookingViewMode = mode === 'cards' ? 'cards' : 'table';
  try { localStorage.setItem('vizbill_psb_view_mode', _bookingViewMode); } catch (_) {}
  refreshCurrentBookingView();
}

function setBookingStageFilter(st) {
  // Never switch sidebar menu from stage pills; only filter in-place inside Semua Antrean
  if (state.route !== 'bookings_all') return;
  _bookingStageFilter = st || 'all';
  if (_bookingStageFilter === 'ready_group' || _bookingStageFilter === 'installed_pending_activation') {
    _readySubTab = 'pending';
  }
  refreshCurrentBookingView();
}

function setReadySubTab(tab) {
  _readySubTab = ['pending', 'activated', 'both'].includes(tab) ? tab : 'pending';
  refreshCurrentBookingView();
}

function applyBookingFilters() {
  const qEl = document.getElementById('bookingSearchInput');
  const tEl = document.getElementById('bookingTechFilterSel');
  const sEl = document.getElementById('bookingServiceFilterSel');
  const srcEl = document.getElementById('bookingSourceFilterSel');
  _bookingQuery = qEl ? qEl.value.trim() : '';
  _bookingTechFilter = tEl ? tEl.value : '';
  _bookingServiceFilter = sEl ? sEl.value : '';
  _bookingSourceFilter = srcEl ? srcEl.value : '';
  refreshCurrentBookingView();
}

function toggleBookingFiltersPanel() {
  _bookingFilterOpen = !_bookingFilterOpen;
  try {
    localStorage.setItem('vizbill_psb_filters_open', _bookingFilterOpen ? '1' : '0');
  } catch (_) {}
  const panel = document.getElementById('bookingFilterPanel');
  const btn = document.getElementById('bookingFilterToggleBtn');
  const quickReset = document.getElementById('bookingQuickResetBtn');
  if (panel && btn) {
    panel.classList.toggle('is-hidden', !_bookingFilterOpen);
    const activeCnt = Number(btn.dataset.activeCnt || 0);
    if (quickReset) quickReset.classList.toggle('is-hidden', _bookingFilterOpen || activeCnt === 0);
    btn.setAttribute('aria-expanded', _bookingFilterOpen ? 'true' : 'false');
    btn.classList.toggle('btn-soft-accent', _bookingFilterOpen || activeCnt > 0);
    btn.classList.toggle('btn-ghost', !_bookingFilterOpen && activeCnt === 0);
    btn.textContent = _bookingFilterOpen
      ? `🔍 Sembunyikan Filter${activeCnt > 0 ? ` (${activeCnt})` : ''} ▴`
      : `🔍 Tampilkan Filter${activeCnt > 0 ? ` (${activeCnt} Aktif)` : ''} ▾`;
    if (_bookingFilterOpen) {
      const qEl = document.getElementById('bookingSearchInput');
      if (qEl) qEl.focus();
    }
    return;
  }
  refreshCurrentBookingView();
}

function toggleBookingSlaFilter() {
  _bookingSlaOnly = !_bookingSlaOnly;
  refreshCurrentBookingView();
}

function clearSingleBookingFilter(key) {
  if (key === 'q') _bookingQuery = '';
  else if (key === 'tech') _bookingTechFilter = '';
  else if (key === 'service') _bookingServiceFilter = '';
  else if (key === 'source') _bookingSourceFilter = '';
  else if (key === 'sla') _bookingSlaOnly = false;
  refreshCurrentBookingView();
}

function resetBookingFilters() {
  _bookingQuery = '';
  _bookingTechFilter = '';
  _bookingServiceFilter = '';
  _bookingSourceFilter = '';
  _bookingSlaOnly = false;
  refreshCurrentBookingView();
}

async function openBookingDrawer(id) {
  try {
    const res = await api('booking_detail', { params: { id } });
    const { booking: b, logs, checklist, billing_preview: bp } = res.data;
    const steps = [
      ['booked', '1. Booking'],
      ['survey_scheduled', '2. Terjadwal'],
      ['installing', '3. Instalasi'],
      ['installed_pending_activation', '4. Siap Aktif'],
      ['activated', '5. Aktif'],
    ];
    const curIdx = steps.findIndex(s => s[0] === b.status);

    openDrawer(`Detail PSB — ${b.booking_code}`, `
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:14px;">
        <div>
          ${statusBadge(b.status)}
          <span class="badge badge-muted mono" style="margin-left:6px;">Token: ${esc(b.tracking_token)}</span>
        </div>
        <div style="display:flex;gap:6px;">
          <a class="btn btn-ghost btn-sm" href="print.php?type=spk&booking_id=${b.id}" target="_blank">🖨 SPK</a>
          <a class="btn btn-ghost btn-sm" href="print.php?type=bast&booking_id=${b.id}" target="_blank">🖨 BAST</a>
        </div>
      </div>

      <div class="psb-stepper">
        ${steps.map(([k, lbl], idx) => `
          <div class="psb-step ${b.status === 'activated' || (curIdx >= 0 && idx < curIdx) ? 'done' : (idx === curIdx ? 'current' : '')}">
            ${esc(lbl)}
          </div>
        `).join('')}
      </div>

      <div class="card" style="margin-bottom:14px;padding:14px;">
        <div style="font-weight:800;font-size:15px;margin-bottom:6px;">${esc(b.full_name)}</div>
        <div class="text-secondary" style="font-size:12.5px;line-height:1.6;">
          <div>📱 WhatsApp: <b class="mono">${esc(b.phone)}</b> &nbsp;•&nbsp; POP: <b>${esc(b.pop_name || '-')}</b></div>
          <div>📍 Alamat: ${esc(b.address || '-')} (${esc(b.area || '-')})</div>
          <div>⚡ Paket: <b>${esc(b.package_name)}</b> (${b.speed_down_mbps}/${b.speed_up_mbps} Mbps)${canViewMoney() ? ` • Biaya PSB: <b>${Number(b.installation_fee) > 0 ? fmtRp(b.installation_fee) : 'Gratis'}</b>` : ''}</div>
          <div>👷 Teknisi: <b>${esc(b.technician_name || 'Belum Ditugaskan')}</b>${Array.isArray(b.technician_ids) && b.technician_ids.length > 1 ? ` <span class="badge badge-info" style="font-size:9.5px;padding:1px 6px;">Tim ${b.technician_ids.length} Orang</span>` : ''} • Jadwal: <b class="mono">${esc(b.scheduled_date || b.preferred_date || '-')} (${esc(PSB_SLOTS[b.scheduled_slot || b.preferred_slot] || '-')})</b></div>
          <div>🔌 ODP: <b class="mono">${b.odp_code ? `${esc(b.odp_code)} Port #${b.odp_port || '-'}` : 'Belum Ditetapkan'}</b> &nbsp;•&nbsp; Redaman: ${b.installed_at && (b.odp_code || Number(b.rx_power_dbm || 0) < 0) ? opticalBadge(b.rx_power_dbm) : '<span class="text-muted">Belum diukur</span>'}</div>
          ${(b.ont_name || b.ont_serial) ? `<div>📡 Perangkat ONT/AP: <b>${esc(b.ont_name || '-')}</b> ${b.ont_serial ? `(<code class="mono">${esc(b.ont_serial)}</code>)` : ''}</div>` : ''}
          <div>🔑 Kredensial Akses: ${b.pppoe_username ? `<code class="mono">${esc(b.pppoe_username)}</code> / <code class="mono">${esc(b.pppoe_password || '-')}</code>` : '<span class="text-muted">Akan dibuat &amp; diprovisioning saat Aktivasi</span>'}</div>
          ${Number(b.bonus_hotspot_enabled || 0) === 1 && b.bonus_hotspot_username ? `<div>🎁 Bonus 1 User Hotspot: <code class="mono">${esc(b.bonus_hotspot_username)}</code> / <code class="mono">${esc(b.bonus_hotspot_password || '-')}</code> <span class="badge badge-info" style="font-size:9.5px;padding:1px 6px;">Isolir Ikut Paket Utama</span></div>` : ''}
          ${b.customer_code ? `<div style="margin-top:6px;color:var(--emerald);font-weight:700;">✓ Pelanggan Terbentuk: ${esc(b.customer_code)} ${b.first_invoice_no ? `• Invoice Awal: ${esc(b.first_invoice_no)} (${esc(b.first_invoice_status)})` : ''}</div>` : ''}
          ${canViewMoney() && b.status === 'activated' && (Number(b.booking_fee || 0) > 0 || Number(b.tech_install_fee || 0) > 0) ? `
            <div style="margin-top:6px;padding-top:6px;border-top:1px dashed var(--border);font-size:12px;">
              💼 <b>Fee Karyawan:</b>
              ${Number(b.booking_fee || 0) > 0 ? `<span style="margin-right:10px;">Fee Booking ${fmtRp(b.booking_fee)} (${esc(b.booking_fee_employee_name || '-')} • <b>${b.booking_fee_payout_mode === 'instant' ? `💸 Cair Aktif ${esc(b.booking_fee_expense_no || '')}` : '🗓 Gabung Gaji'}</b>)</span>` : ''}
              ${Number(b.tech_install_fee || 0) > 0 ? `<span>Fee Instalasi ${fmtRp(b.tech_install_fee)} (${esc(b.tech_install_fee_employee_name || '-')} • <b>${b.tech_install_fee_payout_mode === 'instant' ? `💸 Cair Aktif ${esc(b.tech_install_fee_expense_no || '')}` : '🗓 Gabung Gaji'}</b>)</span>` : ''}
            </div>
          ` : ''}
        </div>
      </div>

      ${canViewMoney() && b.status !== 'activated' && b.status !== 'cancelled' && bp && !bp.is_free ? `
        <div class="card" style="margin-bottom:14px;padding:12px 14px;border-color:rgba(0,212,255,0.28);">
          <div style="font-size:11px;font-weight:800;color:var(--accent);text-transform:uppercase;margin-bottom:6px;">Estimasi Tagihan Pelanggan Awal (${esc(bp.prorata_note || 'Pro-Rata')})</div>
          <div style="display:flex;justify-content:space-between;font-size:12.5px;"><span>Paket (${esc(bp.prorata_mode)})</span><b class="mono">${fmtRp(bp.package_subtotal)}</b></div>
          <div style="display:flex;justify-content:space-between;font-size:12.5px;"><span>Biaya PSB (Pasang Baru)</span><b class="mono">${fmtRp(bp.psb_fee ?? bp.installation_fee ?? 0)}</b></div>
          <div style="display:flex;justify-content:space-between;font-size:12.5px;"><span>PPN (${bp.ppn_rate || 0}%)</span><b class="mono">${fmtRp(bp.tax_amount)}</b></div>
          <div style="display:flex;justify-content:space-between;font-size:14px;font-weight:800;margin-top:6px;padding-top:6px;border-top:1px dashed var(--border);"><span>Total Estimasi Tagihan Pelanggan</span><span class="mono" style="color:var(--gold);">${fmtRp(bp.total_amount)}</span></div>
          ${(Number(bp.booking_fee || 0) > 0 || Number(bp.tech_install_fee || 0) > 0) ? `<div style="margin-top:6px;font-size:11.5px;color:var(--text-secondary);">💼 Fee Karyawan (${Number(bp.employee_fee_instant_total || 0) > 0 ? 'Cair Aktif' : 'Gabung Gaji'}): <b>${fmtRp(Number(bp.booking_fee || 0) + Number(bp.tech_install_fee || 0))}</b> (tidak ditagihkan)</div>` : ''}
        </div>
      ` : ''}

      ${b.installed_at ? `
        <div class="card" style="margin-bottom:14px;padding:12px 14px;">
          <div style="font-size:11px;font-weight:800;color:var(--emerald);text-transform:uppercase;margin-bottom:6px;">Checklist Quality Assurance Lapangan</div>
          <div style="display:flex;flex-wrap:wrap;gap:6px;">
            ${[
              ['survey_ok', 'Survey OK'],
              ['odp_port_ok', 'Port ODP OK'],
              ['dropcore_ok', 'Dropcore Rapi'],
              ['ont_registered', 'ONT Terdaftar'],
              ['optical_power_ok', 'Optik Sehat'],
              ['speedtest_ok', 'Speedtest OK'],
              ['bast_signed', 'BAST TTD'],
            ].map(([k, lbl]) => `<span class="badge ${checklist[k] ? 'badge-success' : 'badge-muted'}">${checklist[k] ? '✓' : '○'} ${lbl}</span>`).join('')}
          </div>
          ${(checklist.speedtest_down_mbps || checklist.speedtest_up_mbps) ? `<div class="mono text-secondary" style="font-size:11.5px;margin-top:8px;">Speedtest: ↓ ${checklist.speedtest_down_mbps} Mbps / ↑ ${checklist.speedtest_up_mbps} Mbps • Kabel: ${b.cable_used_meter || 0}m</div>` : ''}
        </div>
      ` : ''}

      <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;">
        ${b.status === 'booked' ? `<button class="btn btn-primary btn-sm" onclick="App.closeDrawer();Views.openBookingScheduleModal(${b.id})">📅 Jadwalkan Teknisi &amp; ODP</button>` : ''}
        ${b.status === 'survey_scheduled' ? `<button class="btn btn-ghost btn-sm" onclick="App.closeDrawer();Views.openBookingScheduleModal(${b.id})">✎ Ubah Jadwal / ODP</button><button class="btn btn-primary btn-sm" onclick="Views.startBookingInstall(${b.id})">🔧 Mulai Instalasi</button>` : ''}
        ${b.status === 'installing' ? `<button class="btn btn-ghost btn-sm" onclick="App.closeDrawer();Views.openBookingScheduleModal(${b.id})">✎ Ubah ODP</button><button class="btn btn-emerald btn-sm" onclick="App.closeDrawer();Views.openBookingCompleteModal(${b.id})">✓ Selesaikan Instalasi &amp; QA</button>` : ''}
        ${b.status === 'installed_pending_activation' ? `<button class="btn btn-ghost btn-sm" onclick="App.closeDrawer();Views.openBookingCompleteModal(${b.id})">✎ Edit Teknis/QA</button><button class="btn btn-gold btn-sm" onclick="App.closeDrawer();Views.openBookingActivateModal(${b.id})">⚡ Aktivasi &amp; Provisioning</button>` : ''}
        ${b.status === 'activated' && b.customer_id ? `<button class="btn btn-primary btn-sm" onclick="App.closeDrawer();Views.openCustomerDrawer(${b.customer_id})">👤 Buka Profil Pelanggan</button>` : ''}
        ${b.status === 'activated' && b.first_invoice_id ? `<a class="btn btn-ghost btn-sm" href="print.php?type=invoice&invoice_id=${b.first_invoice_id}" target="_blank">🧾 Cetak Invoice Awal</a>` : ''}
        ${!['activated', 'cancelled'].includes(b.status) ? `<button class="btn btn-danger btn-sm" onclick="Views.cancelBookingPrompt(${b.id}, '${escJs(b.booking_code)}')">✕ Batalkan</button>` : ''}
        ${b.status === 'cancelled' ? `<button class="btn btn-primary btn-sm" onclick="Views.reopenBookingAction(${b.id})">↺ Buka Kembali</button>` : ''}
      </div>

      <div style="font-size:11px;font-weight:800;color:var(--text-secondary);text-transform:uppercase;margin-bottom:8px;">Riwayat Progres Instalasi</div>
      <div style="display:flex;flex-direction:column;gap:8px;">
        ${(logs || []).map(l => `
          <div style="padding:9px 11px;border-radius:10px;background:var(--bg-elevated);border-left:3px solid var(--accent);font-size:12px;">
            <div style="display:flex;justify-content:space-between;gap:8px;">
              <b>${esc(l.action_title)}</b>
              <span class="mono text-muted" style="font-size:10.5px;">${esc(l.created_at)}</span>
            </div>
            <div class="text-secondary" style="margin-top:2px;">${esc(l.notes || '')}</div>
            <div class="text-muted" style="font-size:10.5px;margin-top:2px;">Oleh: ${esc(l.actor_name || 'System')}</div>
          </div>
        `).join('')}
      </div>
    `);
  } catch (err) { toast(err.message, 'error'); }
}

async function renderOdpPortPickerHtml(odpId, bookingId = null, preselectedPort = 0, selectEl = null) {
  if (!odpId) return '<div class="text-muted" style="font-size:11.5px;margin-top:6px;">Pilih Node ODP untuk melihat matriks ketersediaan port real-time.</div>';
  try {
    const res = await api('booking_odp_ports', { params: { odp_id: odpId, booking_id: bookingId || '' } });
    const d = res.data;
    const canPre = preselectedPort > 0 && d.ports.some(pt => Number(pt.port) === Number(preselectedPort) && (pt.status === 'free' || pt.status === 'self'));
    const chosen = canPre ? Number(preselectedPort) : Number(d.first_free_port || 0);
    const usedNow = Number(d.used_count ?? (Number(d.total_ports || 0) - Number(d.free_count || 0)));

    if (selectEl && selectEl.options && selectEl.selectedIndex >= 0) {
      const opt = selectEl.options[selectEl.selectedIndex];
      if (opt && String(opt.value) === String(odpId)) {
        opt.textContent = `${d.odp.code} — ${d.odp.name} (${usedNow}/${d.total_ports} Terpakai • Tersedia ${d.free_count})`;
      }
    }

    return `
      <div style="margin-top:8px;padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);">
        <div style="display:flex;justify-content:space-between;align-items:center;font-size:11.5px;flex-wrap:wrap;gap:6px;">
          <span>Matriks Port <b>${esc(d.odp.code)}</b> (Terpakai: <b>${usedNow}</b> / ${d.total_ports} &bull; Tersedia: <b style="color:var(--emerald);">${d.free_count}</b>)</span>
          <span class="text-muted" style="font-size:10.5px;">Hijau=Kosong • Merah=Terpakai • Kuning=Reservasi</span>
        </div>
        <div class="odp-port-grid">
          ${d.ports.map(pt => {
            const canPick = pt.status === 'free' || pt.status === 'self';
            const isSel = Number(pt.port) === chosen && canPick;
            const cls = isSel ? 'free selected' : (pt.status === 'self' ? 'free' : pt.status);
            const title = pt.status === 'free' ? `Port ${pt.port} Tersedia` : (pt.status === 'self' ? `Port ${pt.port} (Reservasi Booking Ini)` : `Port ${pt.port} dipakai ${pt.owner_name} (${pt.owner_code})`);
            return `<button type="button" class="odp-port-btn ${cls}" ${canPick ? `onclick="Views.selectOdpPortBtn(this, ${pt.port})"` : 'disabled'} title="${esc(title)}">#${pt.port}</button>`;
          }).join('')}
        </div>
        ${!chosen ? `<div style="margin-top:6px;font-size:11.5px;color:var(--rose);font-weight:600;">⚠ Semua port pada ODP ini sudah terpakai/direservasi. Pilih ODP lain.</div>` : ''}
        <input type="hidden" id="selectedOdpPortInput" name="odp_port" value="${chosen || ''}">
      </div>
    `;
  } catch (err) {
    return `<div style="color:var(--rose);font-size:12px;margin-top:6px;">${esc(err.message)}</div>`;
  }
}

function selectOdpPortBtn(btn, port) {
  const grid = btn.closest('.odp-port-grid');
  if (grid) {
    grid.querySelectorAll('.odp-port-btn').forEach(b => b.classList.remove('selected'));
  }
  btn.classList.add('selected');
  const hid = document.getElementById('selectedOdpPortInput');
  if (hid) hid.value = String(port);
}

async function openBookingModal() {
  if (!state.cache.pops.length) {
    await App.prefetchReferenceData();
  }
  try {
    const pkgRes = await api('packages');
    if (pkgRes && Array.isArray(pkgRes.data)) state.cache.packages = pkgRes.data;
  } catch (_) {}
  const pops = state.cache.pops || [];
  const pkgs = (state.cache.packages || []).filter(p => Number(p.is_active ?? 1) === 1);
  const initPopId = Number(state.selectedPopId || (pops[0] && pops[0].id) || 1);
  const tomorrow = new Date(Date.now() + 86400000).toISOString().slice(0, 10);

  const fmtPkgPeriod = (p) => {
    let u = String(p.validity_unit || 'days').toLowerCase();
    let val = Number(p.validity_value || 0);
    const days = Math.max(1, Number(p.validity_days || 30));
    if (val <= 0 || (u === 'days' && val <= 1 && days > 1)) {
      if (days >= 360 && (days % 365) <= 5) {
        u = 'years';
        val = Math.max(1, Math.round(days / 365));
      } else if (days >= 28 && (days % 30) <= 2) {
        u = 'months';
        val = Math.max(1, Math.round(days / 30));
      } else {
        u = 'days';
        val = days;
      }
    }
    const ul = { months: 'bln', days: 'hr', hours: 'jam', weeks: 'mgg', years: 'thn' }[u] || 'hr';
    return val === 1 && u === 'months' ? '1 bln' : `${val} ${ul}`;
  };

  openModal('📝 Booking Pasang Baru (PSB) — Smart Intake', `
    <form id="bookingCreateForm">
      <input type="hidden" id="bkServiceType" name="service_type" value="pppoe">

      <div class="mode-selector-grid" id="bkModeGrid">
        <button type="button" class="mode-card-btn active" data-mode="pppoe">
          <b style="font-size:13px;">🔌 FTTH PPPoE</b>
          <span class="text-muted" style="font-size:11px;">Rumah / Kantor via ODP &amp; ONT</span>
        </button>
        <button type="button" class="mode-card-btn" data-mode="dedicated">
          <b style="font-size:13px;">🏢 Dedicated / Static</b>
          <span class="text-muted" style="font-size:11px;">Korporat SLA &amp; IP Static</span>
        </button>
        <button type="button" class="mode-card-btn" data-mode="hotspot">
          <b style="font-size:13px;">📶 Member / Hotspot</b>
          <span class="text-muted" style="font-size:11px;">Member WiFi pakai kabel (ODP &amp; ONT/AP)</span>
        </button>
      </div>

      <div id="bkModeBanner" class="form-info-banner">
        <span style="font-size:16px;flex-shrink:0;">📥</span>
        <span>Booking baru masuk ke antrean <b>1. Booking Masuk</b> terlebih dahulu. Penjadwalan teknisi &amp; alokasi port ODP dilakukan pada tahap berikutnya.</span>
      </div>

      <div class="form-section-box">
        <div class="form-section-head">
          <span class="form-section-title"><span>👤</span> Identitas Calon Pelanggan</span>
          <span class="form-section-sub">Data kontak &amp; verifikasi</span>
        </div>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label">Nama Calon Pelanggan *</label>
            <input class="input" name="full_name" required placeholder="Nama lengkap / PT / CV" autocomplete="off">
          </div>
          <div class="form-group">
            <label class="form-label">Nomor WhatsApp *</label>
            <input class="input mono" name="phone" required placeholder="0812... / 62812..." autocomplete="off">
          </div>
          <div class="form-group">
            <label class="form-label">Email <span class="text-muted" style="font-weight:500;">Opsional</span></label>
            <input class="input" type="email" name="email" placeholder="opsional@email.com">
          </div>
          <div class="form-group">
            <label class="form-label">NIK / KTP <span class="text-muted" style="font-weight:500;">Opsional</span></label>
            <input class="input mono" name="identity_no" maxlength="32" placeholder="16 digit NIK">
          </div>
        </div>
      </div>

      <div class="form-section-box">
        <div class="form-section-head">
          <span class="form-section-title"><span>📍</span> Lokasi &amp; Alamat Pemasangan</span>
          <span class="form-section-sub">Cabang POP &amp; titik instalasi</span>
        </div>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label">POP / Cabang *</label>
            <select class="input" name="pop_id" id="bkPopSel">
              ${pops.map(p => `<option value="${p.id}" ${Number(p.id) === initPopId ? 'selected' : ''}>${esc(p.code)} — ${esc(p.city)}</option>`).join('')}
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Area / Cluster</label>
            <input class="input" name="area" list="bkMasterAreaList" placeholder="Contoh: Kemang / Dago / BSD">
            <datalist id="bkMasterAreaList">
              ${(state.cache.areas || []).map(a => `<option value="${esc(a.name)}">`).join('')}
            </datalist>
          </div>
          <div class="form-group full">
            <label class="form-label">Alamat Pemasangan Lengkap *</label>
            <textarea class="input" name="address" rows="2" required placeholder="Jl. Nama Jalan, No. Rumah, RT/RW, Patokan..."></textarea>
          </div>
          <div class="form-group full">
            <label class="form-label">Koordinat GPS / Shareloc Rumah <span class="text-muted" style="font-weight:500;">Opsional (untuk Radar Tikor ODP Terdekat)</span></label>
            <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
              <input type="text" id="bkCoordPaste" class="input mono" style="flex:1 1 200px;font-size:11.5px;" placeholder="Tempel Link Google Maps / Tikor (-6.2615, 106.8195)" autocomplete="off" onkeydown="if(event.key==='Enter'){event.preventDefault();}">
              <input type="number" step="any" min="-90" max="90" name="latitude" id="bkLatInp" class="input mono" style="width:120px;font-size:11.5px;" placeholder="Lat">
              <input type="number" step="any" min="-180" max="180" name="longitude" id="bkLngInp" class="input mono" style="width:120px;font-size:11.5px;" placeholder="Lng">
              <button type="button" id="bkGpsBtn" class="btn btn-ghost btn-sm" style="height:34px;padding:0 10px;font-size:11px;" title="Ambil Koordinat GPS Perangkat">📍 GPS</button>
            </div>
          </div>
        </div>
      </div>

      <div class="form-section-box">
        <div class="form-section-head">
          <span class="form-section-title"><span>📦</span> Paket Layanan, Biaya PSB &amp; Jadwal Minat</span>
          <span id="bkPkgSummary" class="badge badge-info" style="font-size:10.5px;">-</span>
        </div>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label">
              <span>Paket Internet *</span>
              <span id="bkPkgModeHint" class="badge badge-info" style="font-size:9.5px;padding:1.5px 6px;">PPPoE</span>
            </label>
            <select class="input" name="package_id" id="bkPkgSel"></select>
          </div>
          <div class="form-group">
            <label class="form-label">Sumber Lead / Channel</label>
            <select class="input" name="source_channel">
              ${(() => {
                const isSalesActor = String(state.user?.role || '').toLowerCase() === 'sales';
                return `
                  <option value="admin" ${!isSalesActor ? 'selected' : ''}>Input Admin / CS</option>
                  <option value="whatsapp">WhatsApp Sales</option>
                  <option value="sales" ${isSalesActor ? 'selected' : ''}>Tim Sales Lapangan</option>
                  <option value="reseller">Mitra / Reseller</option>
                  <option value="portal_web">Portal Web</option>
                `;
              })()}
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Mode Biaya Pasang (PSB)</label>
            <select class="input" name="installation_fee_mode" id="bkPsbMode">
              <option value="normal">Normal (Ikut Tarif Paket)</option>
              <option value="free_promo">Promo Gratis Biaya Pasang (Rp 0)</option>
              <option value="custom">Nominal Custom</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">
              <span>Nominal PSB (Rp)</span>
              <span id="bkPsbBadge" class="badge badge-muted" style="font-size:10px;padding:1.5px 7px;">Otomatis</span>
            </label>
            <input class="input mono" type="number" min="0" name="installation_fee" id="bkPsbFee" value="250000" readonly>
          </div>
          <div class="form-group">
            <label class="form-label">Preferensi Tanggal Pasang</label>
            <input class="input mono" type="date" name="preferred_date" value="${tomorrow}">
          </div>
          <div class="form-group">
            <label class="form-label">Slot Waktu Minat</label>
            <select class="input" name="preferred_slot">
              ${Object.entries(PSB_SLOTS).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('')}
            </select>
          </div>
          <div class="form-group full">
            <label class="form-label">Catatan Survey / Permintaan Khusus</label>
            <input class="input" id="bkNotesInput" name="notes" placeholder="Contoh: Rumah cat putih pagar hitam, hubungi 30 menit sebelum datang">
          </div>
        </div>
      </div>

      <label class="form-switch-card">
        <span>
          <strong style="display:block;font-size:12.5px;">📲 Kirim Notifikasi WhatsApp Otomatis</strong>
          <span class="text-muted" style="font-size:11px;">Kirim konfirmasi booking + Token Lacak ke WhatsApp calon pelanggan</span>
        </span>
        <input type="checkbox" name="notify_wa" value="1" checked style="width:17px;height:17px;accent-color:var(--accent);cursor:pointer;">
      </label>

      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" id="bkSubmitBtn" class="btn btn-primary">✓ Simpan Booking PSB</button>
      </div>
    </form>
  `, 760);

  const syncFee = () => {
    const sel = document.getElementById('bkPkgSel');
    const opt = sel && sel.options[sel.selectedIndex];
    const modeEl = document.getElementById('bkPsbMode');
    if (modeEl) modeEl.disabled = false;
    const mode = modeEl ? modeEl.value : 'normal';
    const feeEl = document.getElementById('bkPsbFee');
    const badgeEl = document.getElementById('bkPsbBadge');
    const pkgSummaryEl = document.getElementById('bkPkgSummary');

    if (pkgSummaryEl && opt && opt.value) {
      const price = Number(opt.getAttribute('data-price') || 0);
      const spd = Number(opt.getAttribute('data-speed') || 0);
      const period = opt.getAttribute('data-period') || 'bln';
      pkgSummaryEl.textContent = `${spd} Mbps • ${fmtRp(price)}/${period}`;
    } else if (pkgSummaryEl) {
      pkgSummaryEl.textContent = 'Belum ada paket';
    }

    if (!feeEl) return;
    if (mode === 'free_promo') {
      feeEl.value = 0;
      feeEl.readOnly = true;
      if (badgeEl) {
        badgeEl.className = 'badge badge-success';
        badgeEl.textContent = 'Promo Rp 0';
      }
    } else if (mode === 'custom') {
      feeEl.readOnly = false;
      if (badgeEl) {
        badgeEl.className = 'badge badge-gold';
        badgeEl.textContent = 'Custom';
      }
    } else {
      const isFreePkg = opt && opt.value && Number(opt.getAttribute('data-free')) === 1;
      const val = isFreePkg ? 0 : (opt && opt.value ? Number(opt.getAttribute('data-psb') || 0) : 250000);
      feeEl.value = val;
      feeEl.readOnly = true;
      if (badgeEl) {
        badgeEl.className = val > 0 ? 'badge badge-info' : 'badge badge-success';
        badgeEl.textContent = val > 0 ? 'Tarif Paket' : 'Gratis Paket';
      }
    }
  };

  const _resolveIntakeAt = (p) => {
    const raw = String(p.access_type || '').toLowerCase().trim();
    if (raw) return raw;
    const cat = String(p.category || 'pppoe').toLowerCase();
    if (cat === 'dedicated') return 'static_ip';
    if (cat === 'hotspot') return Number(p.reseller_margin || 0) > 0 || /^VCR/i.test(String(p.code || '')) ? 'voucher' : 'hotspot';
    return 'pppoe';
  };

  const populatePackagesForMode = (targetMode) => {
    const sel = document.getElementById('bkPkgSel');
    const hint = document.getElementById('bkPkgModeHint');
    const banner = document.getElementById('bkModeBanner');
    const notesInp = document.getElementById('bkNotesInput');
    const psbModeEl = document.getElementById('bkPsbMode');
    if (!sel) return;

    const billablePkgs = pkgs.filter(p => Number(p.is_free_customer_profile || 0) !== 1 && Number(p.is_unlimited_free || 0) !== 1);
    let matched = [];
    if (targetMode === 'dedicated') {
      matched = billablePkgs.filter(p => _resolveIntakeAt(p) === 'static_ip' || String(p.category || '') === 'dedicated');
    } else if (targetMode === 'hotspot') {
      matched = billablePkgs.filter(p => _resolveIntakeAt(p) === 'hotspot' || String(p.category || '') === 'hotspot');
      matched.sort((a, b) => {
        const aIsMember = _resolveIntakeAt(a) === 'hotspot' && !/^VCR/i.test(String(a.code || '')) ? 0 : 1;
        const bIsMember = _resolveIntakeAt(b) === 'hotspot' && !/^VCR/i.test(String(b.code || '')) ? 0 : 1;
        if (aIsMember !== bIsMember) return aIsMember - bIsMember;
        return Number(a.price || 0) - Number(b.price || 0);
      });
    } else {
      matched = billablePkgs.filter(p => ['pppoe', 'other'].includes(_resolveIntakeAt(p)) && String(p.category || 'pppoe') !== 'dedicated' && String(p.category || '') !== 'hotspot');
    }

    const modeMeta = {
      pppoe:     { label: 'FTTH PPPoE', cls: 'badge-info' },
      dedicated: { label: 'Dedicated / Static', cls: 'badge-warning' },
      hotspot:   { label: 'Member / Hotspot', cls: 'badge-purple' },
    }[targetMode] || { label: 'PPPoE', cls: 'badge-info' };

    const nonVoucherFallback = billablePkgs.filter(p => _resolveIntakeAt(p) !== 'voucher');
    const usingFallback = matched.length === 0;
    const list = usingFallback ? (nonVoucherFallback.length ? nonVoucherFallback : billablePkgs) : matched;

    if (hint) {
      hint.className = `badge ${usingFallback ? 'badge-muted' : modeMeta.cls}`;
      hint.textContent = usingFallback ? 'Semua Paket (Kosong)' : `${modeMeta.label} (${list.length})`;
    }

    sel.innerHTML = list.length
      ? list.map((p, idx) => {
          const per = fmtPkgPeriod(p);
          return `<option value="${p.id}" data-cat="${esc(p.category)}" data-price="${p.price || 0}" data-speed="${p.speed_down_mbps || 0}" data-period="${esc(per)}" data-psb="${p.installation_fee || 0}" data-free="${p.free_installation || 0}" ${idx === 0 ? 'selected' : ''}>${esc(p.name)}${canViewMoney() ? ` — ${fmtRp(p.price)}/${esc(per)}` : ''} (${p.speed_down_mbps}M)</option>`;
        }).join('')
      : '<option value="">-- Belum ada paket aktif --</option>';

    if (banner) {
      banner.innerHTML = targetMode === 'hotspot'
        ? `<span style="font-size:16px;flex-shrink:0;">📶</span><span>Mode <b>Member / Hotspot (Kabel)</b>: Pilihan paket diambil dari <b>Paket Internet (Hotspot Member / WiFi)</b>. Menggunakan penarikan kabel ke ODP &amp; ONT/AP serta mengikuti tarif Biaya PSB paket.</span>`
        : `<span style="font-size:16px;flex-shrink:0;">📥</span><span>Booking baru masuk ke antrean <b>1. Booking Masuk</b> terlebih dahulu. Penjadwalan teknisi &amp; alokasi port ODP dilakukan pada tahap berikutnya.</span>`;
    }
    if (notesInp) {
      notesInp.placeholder = targetMode === 'hotspot'
        ? 'Contoh: Member WiFi kabel ke ONT/AP ruang tamu, tarikan dropcore ±75m'
        : 'Contoh: Rumah cat putih pagar hitam, hubungi 30 menit sebelum datang';
    }
    if (psbModeEl && psbModeEl.disabled) {
      psbModeEl.disabled = false;
      psbModeEl.value = 'normal';
    }
    syncFee();
  };

  document.querySelectorAll('#bkModeGrid .mode-card-btn').forEach(btn => {
    btn.addEventListener('click', () => {
      const targetMode = btn.getAttribute('data-mode');
      document.querySelectorAll('#bkModeGrid .mode-card-btn').forEach(b => b.classList.remove('active'));
      btn.classList.add('active');
      document.getElementById('bkServiceType').value = targetMode;
      populatePackagesForMode(targetMode);
    });
  });

  const bkPaste = document.getElementById('bkCoordPaste');
  const bkLat = document.getElementById('bkLatInp');
  const bkLng = document.getElementById('bkLngInp');
  const bkGpsBtn = document.getElementById('bkGpsBtn');
  if (bkPaste) {
    bkPaste.addEventListener('input', () => {
      const p = parseGeoCoordPair(bkPaste.value);
      if (p) {
        if (bkLat) bkLat.value = p.lat.toFixed(7);
        if (bkLng) bkLng.value = p.lng.toFixed(7);
        toast(`Koordinat terbaca: ${p.lat.toFixed(6)}, ${p.lng.toFixed(6)}`, 'success');
      } else if (/maps\.app\.goo\.gl|goo\.gl\/maps/i.test(bkPaste.value)) {
        toast('Link pendek Maps belum berisi angka tikor. Buka link lalu salin URL lengkap.', 'warning');
      }
    });
  }
  if (bkGpsBtn) {
    bkGpsBtn.addEventListener('click', () => {
      if (!navigator.geolocation) {
        toast('Browser tidak mendukung GPS langsung.', 'warning');
        return;
      }
      bkGpsBtn.disabled = true;
      bkGpsBtn.textContent = '⏳...';
      navigator.geolocation.getCurrentPosition(
        (pos) => {
          bkGpsBtn.disabled = false;
          bkGpsBtn.textContent = '📍 GPS';
          if (bkLat) bkLat.value = pos.coords.latitude.toFixed(7);
          if (bkLng) bkLng.value = pos.coords.longitude.toFixed(7);
          toast('Lokasi GPS perangkat berhasil diambil.', 'success');
        },
        (err) => {
          bkGpsBtn.disabled = false;
          bkGpsBtn.textContent = '📍 GPS';
          toast(`Gagal membaca GPS (${err.message || 'izin ditolak'}).`, 'warning');
        },
        { enableHighAccuracy: true, timeout: 8000 }
      );
    });
  }

  document.getElementById('bkPkgSel').addEventListener('change', syncFee);
  document.getElementById('bkPsbMode').addEventListener('change', syncFee);
  populatePackagesForMode('pppoe');

  document.getElementById('bookingCreateForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const submitBtn = document.getElementById('bkSubmitBtn');
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    const psbModeEl = document.getElementById('bkPsbMode');
    if (psbModeEl) body.installation_fee_mode = psbModeEl.value;
    delete body.technician_id;
    body.notify_wa = fd.get('notify_wa') ? 1 : 0;

    if (submitBtn) {
      submitBtn.disabled = true;
      submitBtn.textContent = 'Menyimpan...';
    }
    try {
      const res = await api('booking_create', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      refreshCurrentBookingView();
    } catch (err) {
      toast(err.message, 'error');
      if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.textContent = '✓ Simpan Booking PSB';
      }
    }
  });
}

async function openBookingScheduleModal(id) {
  if (!state.cache.routers.length || !state.cache.odps.length) {
    await App.prefetchReferenceData();
  }
  try {
    const odpRes = await api('odps');
    if (odpRes && Array.isArray(odpRes.data)) state.cache.odps = odpRes.data;
  } catch (_) {}
  const detail = (await api('booking_detail', { params: { id } })).data;
  const b = detail.booking;
  const schedDate = b.scheduled_date || b.preferred_date || new Date().toISOString().slice(0, 10);
  let techs = (await api('booking_technicians', { params: { pop_id: b.pop_id, date: schedDate } })).data || [];
  const odps = (state.cache.odps || []).filter(o => !b.pop_id || Number(o.pop_id) === Number(b.pop_id) || Number(o.id) === Number(b.odp_id || 0));
  const allOdps = odps.length ? odps : (state.cache.odps || []);
  let selectedTechIds = Array.isArray(b.technician_ids) && b.technician_ids.length
    ? b.technician_ids.map(x => Number(x)).filter(x => x > 0)
    : (Number(b.technician_id || 0) > 0 ? [Number(b.technician_id)] : []);
  let showAllStaff = false;
  const getFieldTechs = (list) => {
    const selSet = new Set(selectedTechIds);
    const ft = list.filter(t => Boolean(t.is_field_tech) || selSet.has(Number(t.id)));
    return ft.length ? ft : list;
  };
  const hasOtherStaff = techs.length > getFieldTechs(techs).length;

  openModal(`📅 Penjadwalan & Reservasi ODP — ${b.booking_code}`, `
    <form id="bookingScheduleForm">
      <input type="hidden" name="id" value="${b.id}">
      <div class="card" style="padding:10px 14px;margin-bottom:14px;background:var(--bg-elevated);">
        <b>${esc(b.full_name)}</b> • <span class="mono">${esc(b.phone)}</span> • ${esc(b.package_name)}<br>
        <span class="text-secondary" style="font-size:12px;">📍 ${esc(b.address)} (${esc(b.area)})</span>
      </div>

      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Tanggal Survey / Pasang *</label>
          <input class="input mono" type="date" id="schedDateInput" name="scheduled_date" value="${esc(schedDate)}" required>
        </div>
        <div class="form-group">
          <label class="form-label">Slot Kunjungan *</label>
          <select class="input" name="scheduled_slot">
            ${Object.entries(PSB_SLOTS).map(([k, v]) => `<option value="${k}" ${(b.scheduled_slot || b.preferred_slot || 'pagi') === k ? 'selected' : ''}>${esc(v)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group full" id="schedTechWrap">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
            <label class="form-label" style="margin:0;">Teknisi Lapangan * <span class="text-muted" style="font-weight:500;text-transform:none;">(Bisa pilih lebih dari 1)</span></label>
            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
              <span id="schedTechSummaryBadge" class="badge badge-info" style="font-size:10.5px;">0 Teknisi</span>
              ${hasOtherStaff ? `<button type="button" id="schedTechAllToggle" class="btn btn-ghost btn-sm" style="padding:2px 8px;font-size:10.5px;" title="Tampilkan staf divisi lain sebagai pendamping">👥 Staf Lain</button>` : ''}
              <button type="button" id="schedTechClearBtn" class="btn btn-ghost btn-sm" style="padding:2px 8px;font-size:10.5px;display:none;">Reset</button>
            </div>
          </div>
          <input type="text" id="schedTechSearch" class="input" style="margin-bottom:8px;font-size:12px;padding:6px 10px;display:none;" placeholder="🔍 Cari nama atau posisi teknisi...">
          <div id="schedTechGrid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(235px,1fr));gap:8px;max-height:210px;overflow-y:auto;padding:8px;border-radius:11px;border:1px solid var(--border-strong);background:var(--bg-elevated);"></div>
          <div class="text-muted" style="font-size:11px;margin-top:5px;">Menampilkan teknisi &amp; tim NOC lapangan. Teknisi pertama yang dipilih otomatis menjadi <b>Ketua / Lead</b>.</div>
        </div>

          <div class="form-group">
            <label class="form-label" style="display:flex;justify-content:space-between;align-items:center;gap:6px;">
              <span>Reservasi Node ODP FTTH / Kabel</span>
              <button type="button" id="schedRadarToggleBtn" class="btn btn-ghost btn-sm odp-radar-toggle-btn">🎯 Radar ODP Terdekat ▾</button>
            </label>
            <select class="input" id="schedOdpSel" name="odp_id">
              <option value="">-- Tentukan Saat Survey Lapangan --</option>
              ${allOdps.map(o => `<option value="${o.id}" ${Number(b.odp_id) === Number(o.id) ? 'selected' : ''}>${esc(o.code)} — ${esc(o.name)} (${o.used_ports}/${o.total_ports} Terpakai • Tersedia ${Math.max(0, Number(o.total_ports || 8) - Number(o.used_ports || 0))})</option>`).join('')}
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Estimasi Panjang Kabel Dropcore (Meter)</label>
            <input class="input mono" type="number" min="0" id="schedDistInp" name="distance_meter" value="${b.distance_meter || 75}">
          </div>
          <div class="form-group full" id="schedOdpRadarWrap"></div>
          <div class="form-group full" id="schedPortMatrixWrap"></div>

        <div class="form-group full">
          <label class="form-label">Status Kelayakan Survey</label>
          <select class="input" name="survey_result">
            <option value="feasible" ${b.survey_result === 'feasible' ? 'selected' : ''}>✓ Layak Pasang (Feasible)</option>
            <option value="need_expansion" ${b.survey_result === 'need_expansion' ? 'selected' : ''}>⚠ Butuh Tarik Jalur / Ekspansi ODP</option>
            <option value="pending" ${b.survey_result === 'pending' ? 'selected' : ''}>◷ Menunggu Survey On-Site</option>
          </select>
        </div>
        <div class="form-group full">
          <label class="form-label">Catatan Survey / Jalur Tiang</label>
          <textarea class="input" name="survey_notes" rows="2" placeholder="Keterangan akses tiang / jalur kabel / jarak ODP">${esc(b.survey_notes || '')}</textarea>
        </div>
        <div class="form-group full">
          <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;cursor:pointer;">
            <input type="checkbox" name="notify_wa" value="1" checked>
            <span>Kirim WhatsApp info teknisi &amp; jadwal kunjungan ke pelanggan</span>
          </label>
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:16px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" id="btnSchedSubmit" class="btn btn-primary">${b.odp_id ? 'Simpan Jadwal &amp; Reservasi Port' : 'Simpan Jadwal Survey'}</button>
      </div>
    </form>
  `, 740);

  let _schedSubmitting = false;
  const odpSel = document.getElementById('schedOdpSel');
  const syncSchedSubmitLabel = () => {
    const btn = document.getElementById('btnSchedSubmit');
    if (!btn || _schedSubmitting) return;
    btn.textContent = (odpSel && odpSel.value) ? 'Simpan Jadwal & Reservasi Port' : 'Simpan Jadwal Survey';
  };
  const refreshMatrix = async () => {
    const wrap = document.getElementById('schedPortMatrixWrap');
    if (!wrap || !odpSel) return;
    const prePort = Number(odpSel.value) === Number(b.odp_id || 0) ? Number(b.odp_port || 0) : 0;
    wrap.innerHTML = await renderOdpPortPickerHtml(odpSel.value, b.id, prePort, odpSel);
    syncSchedSubmitLabel();
  };
  if (odpSel) {
    odpSel.addEventListener('change', refreshMatrix);
    refreshMatrix();
    mountOdpRadarWidget({
      containerEl: document.getElementById('schedOdpRadarWrap'),
      selectEl: odpSel,
      toggleBtnEl: document.getElementById('schedRadarToggleBtn'),
      odps: allOdps,
      initialLat: b.latitude,
      initialLng: b.longitude,
      cableInputEl: document.getElementById('schedDistInp'),
      customerArea: b.area || b.pop_city || '',
      customerLabel: b.full_name || 'Rumah Pelanggan',
      autoOpenIfGps: true,
    });
  }

  const schedTechGrid = document.getElementById('schedTechGrid');
  const schedTechBadge = document.getElementById('schedTechSummaryBadge');
  const schedTechClear = document.getElementById('schedTechClearBtn');
  const schedTechSearch = document.getElementById('schedTechSearch');
  const schedTechAllToggle = document.getElementById('schedTechAllToggle');

  const renderTechPicker = () => {
    if (!schedTechGrid) return;
    const baseList = showAllStaff ? techs : getFieldTechs(techs);
    if (schedTechSearch) {
      schedTechSearch.style.display = baseList.length > 6 ? 'block' : 'none';
    }
    if (schedTechAllToggle) {
      schedTechAllToggle.textContent = showAllStaff ? '👷 Hanya Teknisi / NOC' : `👥 Staf Lain (${Math.max(0, techs.length - getFieldTechs(techs).length)})`;
      schedTechAllToggle.className = `btn ${showAllStaff ? 'btn-soft-accent' : 'btn-ghost'} btn-sm`;
    }
    const q = (schedTechSearch && schedTechSearch.style.display !== 'none' ? schedTechSearch.value : '').trim().toLowerCase();
    const selSet = new Set(selectedTechIds);
    const filtered = q
      ? baseList.filter(t => `${t.full_name || ''} ${t.position || ''} ${t.department || ''}`.toLowerCase().includes(q))
      : baseList;

    if (!filtered.length) {
      schedTechGrid.innerHTML = `<div class="text-muted" style="grid-column:1/-1;text-align:center;padding:16px;font-size:12px;">Tidak ada teknisi yang cocok dengan pencarian.</div>`;
    } else {
      schedTechGrid.innerHTML = filtered.map(t => {
        const tid = Number(t.id);
        const isSel = selSet.has(tid);
        const isLead = isSel && selectedTechIds[0] === tid;
        const isField = Boolean(t.is_field_tech);
        const jobs = Number(t.date_load_total || 0);
        return `
          <button type="button" class="psb-tech-card" data-tid="${tid}"
                  style="text-align:left;padding:8px 10px;border-radius:9px;cursor:pointer;display:flex;align-items:center;gap:9px;transition:all .15s;border:1.5px solid ${isSel ? 'var(--accent)' : 'var(--border)'};background:${isSel ? 'var(--accent-soft)' : 'var(--bg-card)'};color:var(--text-primary);width:100%;">
            <span style="width:18px;height:18px;border-radius:5px;flex-shrink:0;display:inline-flex;align-items:center;justify-content:center;font-size:11px;font-weight:800;border:1.5px solid ${isSel ? 'var(--accent)' : 'var(--border-strong)'};background:${isSel ? 'var(--accent)' : 'transparent'};color:${isSel ? '#fff' : 'transparent'};">✓</span>
            <span style="min-width:0;flex:1;display:block;">
              <span style="display:flex;align-items:center;gap:5px;flex-wrap:wrap;">
                <b style="font-size:12.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:135px;">${esc(t.full_name)}</b>
                ${isLead ? '<span class="badge badge-info" style="font-size:9px;padding:1px 5px;">Lead</span>' : ''}
                ${!isField ? '<span class="badge badge-muted" style="font-size:9px;padding:1px 5px;">Staf</span>' : ''}
              </span>
              <span class="text-muted" style="font-size:10.5px;display:flex;align-items:center;justify-content:space-between;gap:6px;margin-top:2px;">
                <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${esc(t.position || t.department || 'Teknisi')}${t.pop_code ? ` • ${esc(t.pop_code)}` : ''}</span>
                <span class="mono" style="font-weight:700;color:${jobs > 0 ? 'var(--gold)' : 'var(--emerald)'};flex-shrink:0;">${jobs} job</span>
              </span>
            </span>
          </button>
        `;
      }).join('');
    }

    schedTechGrid.querySelectorAll('.psb-tech-card').forEach(card => {
      card.addEventListener('click', () => {
        const tid = Number(card.getAttribute('data-tid') || 0);
        if (!tid) return;
        const idx = selectedTechIds.indexOf(tid);
        if (idx >= 0) {
          selectedTechIds.splice(idx, 1);
        } else {
          selectedTechIds.push(tid);
        }
        renderTechPicker();
      });
    });

    if (schedTechBadge) {
      if (selectedTechIds.length === 0) {
        schedTechBadge.className = 'badge badge-warning';
        schedTechBadge.textContent = '⚠ Belum dipilih (min. 1)';
      } else {
        const leadEmp = techs.find(t => Number(t.id) === selectedTechIds[0]);
        const leadTxt = leadEmp ? leadEmp.full_name.split(' ')[0] : `#${selectedTechIds[0]}`;
        schedTechBadge.className = 'badge badge-success';
        schedTechBadge.textContent = selectedTechIds.length === 1
          ? `✓ 1 Teknisi • ${leadTxt}`
          : `✓ ${selectedTechIds.length} Teknisi • Lead: ${leadTxt}`;
      }
    }
    if (schedTechClear) {
      schedTechClear.style.display = selectedTechIds.length > 0 ? 'inline-flex' : 'none';
    }
    if (schedTechGrid && selectedTechIds.length > 0) {
      schedTechGrid.style.borderColor = 'var(--border-strong)';
    }
  };

  if (schedTechSearch) {
    schedTechSearch.addEventListener('input', renderTechPicker);
  }
  if (schedTechAllToggle) {
    schedTechAllToggle.addEventListener('click', () => {
      showAllStaff = !showAllStaff;
      renderTechPicker();
    });
  }
  if (schedTechClear) {
    schedTechClear.addEventListener('click', () => {
      selectedTechIds = [];
      renderTechPicker();
    });
  }
  renderTechPicker();

  document.getElementById('schedDateInput').addEventListener('change', async (e) => {
    try {
      techs = (await api('booking_technicians', { params: { pop_id: b.pop_id, date: e.target.value || new Date().toISOString().slice(0, 10) } })).data || [];
      renderTechPicker();
    } catch (_) {}
  });

  document.getElementById('bookingScheduleForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    if (_schedSubmitting) return;
    if (!selectedTechIds.length) {
      toast('Pilih minimal 1 teknisi lapangan terlebih dahulu.', 'error');
      if (schedTechGrid) schedTechGrid.style.borderColor = 'var(--rose)';
      return;
    }
    const btn = document.getElementById('btnSchedSubmit');
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    body.technician_ids = selectedTechIds.slice();
    body.technician_id = selectedTechIds[0];
    body.notify_wa = fd.get('notify_wa') ? 1 : 0;
    _schedSubmitting = true;
    if (btn) { btn.disabled = true; btn.textContent = 'Menyimpan...'; }
    try {
      const res = await api('booking_schedule', { method: 'POST', body });
      closeModal();
      await App.prefetchReferenceData();
      const hasWarn = Array.isArray(res.data?.warnings) && res.data.warnings.length > 0;
      toast(res.message, hasWarn ? 'warning' : 'success');
      refreshCurrentBookingView();
    } catch (err) {
      toast(err.message, 'error');
      _schedSubmitting = false;
      if (btn) { btn.disabled = false; syncSchedSubmitLabel(); }
    }
  });
}

async function startBookingInstall(id) {
  try {
    const res = await api('booking_install_start', { method: 'POST', body: { id } });
    toast(res.message, 'success');
    closeDrawer();
    refreshCurrentBookingView();
  } catch (err) {
    toast(err.message, 'error');
    if (String(err.message).toLowerCase().includes('teknisi')) {
      openBookingScheduleModal(id);
    }
  }
}

async function openBookingCompleteModal(id) {
  if (!state.cache.routers.length || !state.cache.odps.length) {
    await App.prefetchReferenceData();
  }
  try {
    const odpRes = await api('odps');
    if (odpRes && Array.isArray(odpRes.data)) state.cache.odps = odpRes.data;
  } catch (_) {}
  const detail = (await api('booking_detail', { params: { id } })).data;
  const b = detail.booking;
  const chk = detail.checklist || {};
  const isHotspot = b.service_type === 'hotspot';
  const odps = (state.cache.odps || []).filter(o => !b.pop_id || Number(o.pop_id) === Number(b.pop_id) || Number(o.id) === Number(b.odp_id || 0));
  const allOdps = odps.length ? odps : (state.cache.odps || []);
  const initSnOn = (b.ont_serial_enabled !== undefined && b.ont_serial_enabled !== null)
    ? Number(b.ont_serial_enabled) === 1
    : !(b.installed_at && !b.ont_serial);
  const initMacOn = (b.mac_address_enabled !== undefined && b.mac_address_enabled !== null)
    ? Number(b.mac_address_enabled) === 1
    : (!b.installed_at || Boolean(b.mac_address));

  openModal(`🔧 Penyelesaian Instalasi & QA Optik — ${b.booking_code}`, `
    <form id="bookingCompleteForm">
      <input type="hidden" name="id" value="${b.id}">
      <div class="form-grid">
          <div class="form-group">
            <label class="form-label" style="display:flex;justify-content:space-between;align-items:center;gap:6px;">
              <span>Node ODP Terpasang ${isHotspot ? '(Kabel/FO)' : '*'}</span>
              <button type="button" id="cmpRadarToggleBtn" class="btn btn-ghost btn-sm odp-radar-toggle-btn">🎯 Radar ODP Terdekat ▾</button>
            </label>
            <select class="input" id="cmpOdpSel" name="odp_id" ${!isHotspot ? 'required' : ''}>
              <option value="">-- ${isHotspot ? 'Opsional (Kabel LAN Langsung) / Pilih ODP' : 'Pilih Node ODP'} --</option>
              ${allOdps.map(o => `<option value="${o.id}" ${Number(b.odp_id) === Number(o.id) ? 'selected' : ''}>${esc(o.code)} — ${esc(o.name)} (${o.used_ports}/${o.total_ports} Terpakai • Tersedia ${Math.max(0, Number(o.total_ports || 8) - Number(o.used_ports || 0))})</option>`).join('')}
            </select>
          </div>
          <div class="form-group">
            ${(() => {
              const hasRx = Number(b.rx_power_dbm || 0) < 0;
              const needOptical = !isHotspot || Boolean(b.odp_id);
              const rxVal = hasRx ? b.rx_power_dbm : (needOptical ? -19.2 : '');
              return `
                <label class="form-label">Redaman Optik RX (dBm) ${needOptical ? '*' : '<span class="text-muted">(Opsional)</span>'} <span id="cmpOptBadge">${rxVal !== '' ? opticalBadge(rxVal) : '<span class="badge badge-muted">Non-Optik</span>'}</span></label>
                <input class="input mono" type="number" step="any" min="-40" max="-6" id="cmpRxPower" name="rx_power_dbm" value="${rxVal}" placeholder="${needOptical ? '-19.2' : 'Kosongkan jika LAN/AP'}" ${needOptical ? 'required' : ''}>
              `;
            })()}
          </div>
          <div class="form-group full" id="cmpOdpRadarWrap"></div>
          <div class="form-group full" id="cmpPortMatrixWrap"></div>
          <div class="form-group">
            <label class="form-label" style="display:flex;justify-content:space-between;align-items:center;">
              <span>Nama / Tipe ONT / AP</span>
              <span id="cmpOntVendorBadge" class="badge badge-muted" style="font-size:9.5px;padding:1px 6px;">Ketik / Pilih</span>
            </label>
            <input id="cmpOntName" class="input" name="ont_name" list="cmpOntModelList" maxlength="120" value="${esc(b.ont_name || '')}" placeholder="Contoh: ZTE F609 v3 / Huawei HG8245H5" autocomplete="off">
            <datalist id="cmpOntModelList">
              ${(() => {
                const mList = (state.cache.ontModels && state.cache.ontModels.length)
                  ? state.cache.ontModels.map(m => m.model_name)
                  : ['ZTE F609 v3', 'ZTE F670L Dual-Band', 'ZTE F663N v3a', 'Huawei EchoLife HG8245H5', 'Huawei OptiXstar EG8145V5', 'FiberHome HG6145D2', 'FiberHome AN5506-04-FA', 'TP-Link XX230v', 'CDAT FD512XW', 'MikroTik hAP ac2 / AP', 'Ruijie Reyee RG-EW1200G'];
                return mList.map(m => `<option value="${esc(m)}">`).join('');
              })()}
            </datalist>
            <div id="cmpOntQuickChips" style="display:flex;gap:4px;flex-wrap:wrap;margin-top:5px;">
              ${(() => {
                const chips = (state.cache.ontModels && state.cache.ontModels.length)
                  ? state.cache.ontModels.slice(0, 6).map(m => m.model_name)
                  : ['ZTE F609 v3', 'ZTE F670L', 'Huawei HG8245H5', 'FiberHome HG6145D2', 'TP-Link XX230v', 'MikroTik AP'];
                return chips.map(m => `<button type="button" class="btn btn-ghost btn-sm cmp-ont-chip" data-ont="${esc(m)}" style="padding:1.5px 7px;font-size:10px;border-radius:99px;">${esc(m)}</button>`).join('');
              })()}
            </div>
          </div>
          <div class="form-group">
            <div class="form-label" style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
              <span>Serial Number ONT / ONU / AP</span>
              <span style="display:inline-flex;align-items:center;gap:6px;">
                <span id="cmpOntSnBadge" class="badge ${initSnOn ? 'badge-success' : 'badge-muted'}" style="font-size:9.5px;padding:1.5px 6px;">${initSnOn ? 'ON' : 'OFF'}</span>
                <label class="inv-switch inv-switch-sm" title="Aktif/Nonaktifkan input Serial Number ONT">
                  <input type="checkbox" id="cmpOntSnToggle" name="ont_serial_enabled" value="1" ${initSnOn ? 'checked' : ''}>
                  <span class="inv-switch-slider"></span>
                </label>
              </span>
            </div>
            <input id="cmpOntSerial" class="input mono" name="ont_serial" value="${esc(initSnOn ? (b.ont_serial || '') : '')}" placeholder="${initSnOn ? 'Otomatis jika kosong (ZTEGC...)' : 'Dinonaktifkan (Tanpa SN)'}" autocomplete="off" ${initSnOn ? '' : 'disabled'} style="${initSnOn ? '' : 'opacity:0.52;'}">
            <div id="cmpOntSnHint" class="text-muted" style="font-size:10.5px;margin-top:5px;">${initSnOn ? 'Scan / ketik SN otomatis mendeteksi merk ONT (ZTEG, HWTC, FHTT)' : 'Mode OFF: Serial Number ONT tidak wajib / dikosongkan.'}</div>
            ${Array.isArray(state.cache.ontStockReady) && state.cache.ontStockReady.length ? `
              <div style="margin-top:6px;">
                <div class="text-muted" style="font-size:10px;margin-bottom:3px;">📦 Pakai Stok ONT Cabutan Siap Pakai (${state.cache.ontStockReady.length}):</div>
                <div style="display:flex;gap:4px;flex-wrap:wrap;">
                  ${state.cache.ontStockReady.slice(0, 5).map(u => `<button type="button" class="btn btn-ghost btn-sm cmp-ont-stock-chip" data-sn="${esc(u.ont_serial)}" data-name="${esc(u.ont_name || '')}" data-mac="${esc(u.mac_address || '')}" style="padding:2px 7px;font-size:10px;border-color:rgba(16,185,129,0.4);color:var(--emerald);" title="Ex: ${esc(u.source_customer_name || 'Gudang')} • ${esc(u.ont_name || '')}">📦 ${esc(u.ont_serial)}${u.ont_name ? ' (' + esc(u.ont_name) + ')' : ''}</button>`).join('')}
                </div>
              </div>` : ''}
          </div>
          <div class="form-group">
            <label class="form-label">Panjang Kabel Terpakai (m)</label>
            <input class="input mono" type="number" min="0" id="cmpCableUsedInp" name="cable_used_meter" value="${b.installed_at ? Number(b.cable_used_meter || 0) : (Number(b.cable_used_meter || 0) || Number(b.distance_meter || 0) || 75)}">
          </div>

        <div class="form-group">
          <div class="form-label" style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
            <span>MAC Address ONT / CPE</span>
            <span style="display:inline-flex;align-items:center;gap:6px;">
              <span id="cmpMacBadge" class="badge ${initMacOn ? 'badge-success' : 'badge-muted'}" style="font-size:9.5px;padding:1.5px 6px;">${initMacOn ? 'ON' : 'OFF'}</span>
              <label class="inv-switch inv-switch-sm" title="Aktif/Nonaktifkan input MAC Address">
                <input type="checkbox" id="cmpMacToggle" name="mac_address_enabled" value="1" ${initMacOn ? 'checked' : ''}>
                <span class="inv-switch-slider"></span>
              </label>
            </span>
          </div>
          <input id="cmpMacInput" class="input mono" name="mac_address" value="${esc(initMacOn ? (b.mac_address || '') : '')}" placeholder="${initMacOn ? 'AA:BB:CC:11:22:33' : 'Dinonaktifkan (Tanpa MAC)'}" autocomplete="off" ${initMacOn ? '' : 'disabled'} style="${initMacOn ? '' : 'opacity:0.52;'}">
          <div id="cmpMacHint" class="text-muted" style="font-size:10.5px;margin-top:5px;">${initMacOn ? 'Opsional: isi jika memakai MAC Binding / inventaris CPE' : 'Mode OFF: Bebas MAC Address (tanpa MAC binding RADIUS).'}</div>
        </div>
        <div class="form-group">
          <label class="form-label">Hasil Speedtest Download (Mbps)</label>
          <input class="input mono" type="number" step="0.1" min="0" name="speedtest_down_mbps" value="${chk.speedtest_down_mbps || b.speed_down_mbps || 50}">
        </div>
        <div class="form-group">
          <label class="form-label">Hasil Speedtest Upload (Mbps)</label>
          <input class="input mono" type="number" step="0.1" min="0" name="speedtest_up_mbps" value="${chk.speedtest_up_mbps || b.speed_up_mbps || 20}">
        </div>
        <div class="form-group full">
          <div style="padding:9px 12px;border-radius:9px;background:var(--bg-elevated);border:1px dashed var(--border);font-size:11.5px;color:var(--text-secondary);">
            🔐 <b>Info Provisioning:</b> Username &amp; Password akses dibuat dan disinkronkan ke EXRadius pada tahap <b>Aktivasi 1-Klik</b>.
          </div>
        </div>

        <div class="form-group full">
          <label class="form-label">Checklist Verifikasi Mutu Lapangan (QA)</label>
          <div class="qa-check-grid">
            <label class="qa-check-item"><input type="checkbox" name="chk_survey_ok" ${chk.survey_ok !== false ? 'checked' : ''}><span>✓ Survey Lokasi &amp; Jalur Aman</span></label>
            <label class="qa-check-item"><input type="checkbox" name="chk_odp_port_ok" ${chk.odp_port_ok !== false ? 'checked' : ''}><span>✓ Terminasi Port ODP Rapi</span></label>
            <label class="qa-check-item"><input type="checkbox" name="chk_dropcore_ok" ${chk.dropcore_ok !== false ? 'checked' : ''}><span>✓ Tarikan Dropcore &amp; Clamp Rapi</span></label>
            <label class="qa-check-item"><input type="checkbox" name="chk_ont_registered" ${chk.ont_registered !== false ? 'checked' : ''}><span>✓ ONT Terdaftar &amp; WiFi Dites</span></label>
            <label class="qa-check-item"><input type="checkbox" name="chk_speedtest_ok" ${chk.speedtest_ok !== false ? 'checked' : ''}><span>✓ Speedtest Sesuai Paket</span></label>
            <label class="qa-check-item"><input type="checkbox" name="chk_bast_signed" ${chk.bast_signed !== false ? 'checked' : ''}><span>✓ BAST Disetujui Pelanggan</span></label>
          </div>
        </div>
        <div class="form-group full">
          <label class="form-label">Catatan Teknisi</label>
          <input class="input" name="technician_notes" value="${esc(chk.technician_notes || '')}" placeholder="Contoh: ONT di ruang tengah, WiFi 5GHz aktif & signal OK">
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:16px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" id="btnCompleteSubmit" class="btn btn-emerald">Simpan QA &amp; Tandai Siap Aktivasi</button>
      </div>
    </form>
  `, 760);

  const cmpOntName = document.getElementById('cmpOntName');
  const cmpOntSerial = document.getElementById('cmpOntSerial');
  const cmpOntBadge = document.getElementById('cmpOntVendorBadge');
  const detectOntVendor = (sn) => {
    const u = String(sn || '').trim().toUpperCase();
    if (u.startsWith('ZTEG')) return { vendor: 'ZTE', suggest: 'ZTE F609 v3' };
    if (u.startsWith('HWTC') || u.startsWith('485754')) return { vendor: 'Huawei', suggest: 'Huawei EchoLife HG8245H5' };
    if (u.startsWith('FHTT')) return { vendor: 'FiberHome', suggest: 'FiberHome HG6145D2' };
    if (u.startsWith('CDAT')) return { vendor: 'CDAT', suggest: 'CDAT FD512XW' };
    if (u.startsWith('ALCL')) return { vendor: 'Nokia', suggest: 'Nokia G-2425G-A' };
    if (u.startsWith('TPLK')) return { vendor: 'TP-Link', suggest: 'TP-Link XX230v' };
    return null;
  };
  document.querySelectorAll('#cmpOntQuickChips .cmp-ont-chip').forEach(btn => {
    btn.addEventListener('click', () => {
      if (cmpOntName) {
        cmpOntName.value = btn.getAttribute('data-ont') || '';
        cmpOntName.focus();
      }
      if (cmpOntBadge) {
        cmpOntBadge.className = 'badge badge-success';
        cmpOntBadge.textContent = 'Terpilih';
      }
    });
  });
  const cmpSnTog = document.getElementById('cmpOntSnToggle');
  const cmpSnBadge = document.getElementById('cmpOntSnBadge');
  const cmpSnHint = document.getElementById('cmpOntSnHint');
  const cmpMacTog = document.getElementById('cmpMacToggle');
  const cmpMacInp = document.getElementById('cmpMacInput');
  const cmpMacBadge = document.getElementById('cmpMacBadge');
  const cmpMacHint = document.getElementById('cmpMacHint');
  let _savedSnVal = b.ont_serial || '';
  let _savedMacVal = b.mac_address || '';

  const syncOntDetect = () => {
    const snOn = !cmpSnTog || cmpSnTog.checked;
    const hit = snOn && cmpOntSerial ? detectOntVendor(cmpOntSerial.value) : null;
    if (cmpOntBadge) {
      if (!snOn) {
        cmpOntBadge.className = 'badge badge-muted';
        cmpOntBadge.textContent = cmpOntName && cmpOntName.value.trim() ? 'Terisi' : 'SN OFF';
      } else if (hit) {
        cmpOntBadge.className = 'badge badge-info';
        cmpOntBadge.textContent = `Terdeteksi: ${hit.vendor}`;
      } else if (cmpOntName && cmpOntName.value.trim()) {
        cmpOntBadge.className = 'badge badge-success';
        cmpOntBadge.textContent = 'Terisi';
      } else {
        cmpOntBadge.className = 'badge badge-muted';
        cmpOntBadge.textContent = 'Ketik / Pilih';
      }
    }
    if (hit && cmpOntName && !cmpOntName.value.trim()) {
      cmpOntName.value = hit.suggest;
    }
  };
  if (cmpOntSerial) {
    cmpOntSerial.addEventListener('input', () => {
      _savedSnVal = cmpOntSerial.value;
      syncOntDetect();
    });
  }
  document.querySelectorAll('.cmp-ont-stock-chip').forEach(btn => {
    btn.addEventListener('click', () => {
      const sn = btn.getAttribute('data-sn') || '';
      const nm = btn.getAttribute('data-name') || '';
      const mc = btn.getAttribute('data-mac') || '';
      if (cmpSnTog && !cmpSnTog.checked) {
        cmpSnTog.checked = true;
        cmpSnTog.dispatchEvent(new Event('change'));
      }
      if (cmpOntSerial) {
        cmpOntSerial.value = sn;
        _savedSnVal = sn;
      }
      if (cmpOntName && nm) cmpOntName.value = nm;
      if (mc && cmpMacInp) {
        if (cmpMacTog && !cmpMacTog.checked) {
          cmpMacTog.checked = true;
          cmpMacTog.dispatchEvent(new Event('change'));
        }
        cmpMacInp.value = mc;
        _savedMacVal = mc;
      }
      syncOntDetect();
    });
  });
  if (cmpSnTog && cmpOntSerial) {
    cmpSnTog.addEventListener('change', () => {
      const on = cmpSnTog.checked;
      if (!on) {
        if (cmpOntSerial.value.trim()) _savedSnVal = cmpOntSerial.value;
        cmpOntSerial.value = '';
      } else if (!cmpOntSerial.value.trim() && _savedSnVal) {
        cmpOntSerial.value = _savedSnVal;
      }
      cmpOntSerial.disabled = !on;
      cmpOntSerial.style.opacity = on ? '1' : '0.52';
      cmpOntSerial.placeholder = on ? 'Otomatis jika kosong (ZTEGC...)' : 'Dinonaktifkan (Tanpa SN)';
      if (cmpSnBadge) {
        cmpSnBadge.className = `badge ${on ? 'badge-success' : 'badge-muted'}`;
        cmpSnBadge.textContent = on ? 'ON' : 'OFF';
      }
      if (cmpSnHint) {
        cmpSnHint.textContent = on
          ? 'Scan / ketik SN otomatis mendeteksi merk ONT (ZTEG, HWTC, FHTT)'
          : 'Mode OFF: Serial Number ONT tidak wajib / dikosongkan.';
      }
      syncOntDetect();
    });
  }
  if (cmpMacInp) {
    cmpMacInp.addEventListener('input', () => { _savedMacVal = cmpMacInp.value; });
  }
  if (cmpMacTog && cmpMacInp) {
    cmpMacTog.addEventListener('change', () => {
      const on = cmpMacTog.checked;
      if (!on) {
        if (cmpMacInp.value.trim()) _savedMacVal = cmpMacInp.value;
        cmpMacInp.value = '';
      } else if (!cmpMacInp.value.trim() && _savedMacVal) {
        cmpMacInp.value = _savedMacVal;
      }
      cmpMacInp.disabled = !on;
      cmpMacInp.style.opacity = on ? '1' : '0.52';
      cmpMacInp.placeholder = on ? 'AA:BB:CC:11:22:33' : 'Dinonaktifkan (Tanpa MAC)';
      if (cmpMacBadge) {
        cmpMacBadge.className = `badge ${on ? 'badge-success' : 'badge-muted'}`;
        cmpMacBadge.textContent = on ? 'ON' : 'OFF';
      }
      if (cmpMacHint) {
        cmpMacHint.textContent = on
          ? 'Opsional: isi jika memakai MAC Binding / inventaris CPE'
          : 'Mode OFF: Bebas MAC Address (tanpa MAC binding RADIUS).';
      }
    });
  }
  syncOntDetect();
  const rxInput = document.getElementById('cmpRxPower');
  if (rxInput) {
    rxInput.addEventListener('input', () => {
      const bEl = document.getElementById('cmpOptBadge');
      if (bEl) bEl.innerHTML = rxInput.value !== '' ? opticalBadge(rxInput.value) : '<span class="badge badge-muted">Non-Optik</span>';
    });
  }
  const refreshCmpMatrix = async () => {
    const wrap = document.getElementById('cmpPortMatrixWrap');
    const sel = document.getElementById('cmpOdpSel');
    if (!wrap || !sel) return;
    if (rxInput && isHotspot) {
      const hasOdp = Boolean(sel.value);
      rxInput.required = hasOdp;
      if (hasOdp && rxInput.value === '') rxInput.value = '-19.2';
      const bEl = document.getElementById('cmpOptBadge');
      if (bEl) bEl.innerHTML = rxInput.value !== '' ? opticalBadge(rxInput.value) : '<span class="badge badge-muted">Non-Optik</span>';
    }
    const prePort = Number(sel.value) === Number(b.odp_id || 0) ? Number(b.odp_port || 0) : 0;
    wrap.innerHTML = await renderOdpPortPickerHtml(sel.value, b.id, prePort, sel);
  };
  const cmpOdpSel = document.getElementById('cmpOdpSel');
  if (cmpOdpSel) {
    cmpOdpSel.addEventListener('change', refreshCmpMatrix);
    refreshCmpMatrix();
    mountOdpRadarWidget({
      containerEl: document.getElementById('cmpOdpRadarWrap'),
      selectEl: cmpOdpSel,
      toggleBtnEl: document.getElementById('cmpRadarToggleBtn'),
      odps: allOdps,
      initialLat: b.latitude,
      initialLng: b.longitude,
      cableInputEl: document.getElementById('cmpCableUsedInp'),
      customerArea: b.area || b.pop_city || '',
      customerLabel: b.full_name || 'Rumah Pelanggan',
      autoOpenIfGps: false,
    });
  }

  let _cmpSubmitting = false;
  document.getElementById('bookingCompleteForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    if (_cmpSubmitting) return;
    const btn = document.getElementById('btnCompleteSubmit');
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    const snOn = !cmpSnTog || cmpSnTog.checked;
    const macOn = !cmpMacTog || cmpMacTog.checked;
    body.ont_serial_enabled = snOn ? 1 : 0;
    body.mac_address_enabled = macOn ? 1 : 0;
    if (!snOn) body.ont_serial = '';
    if (!macOn) body.mac_address = '';
    body.checklist = {
      survey_ok: !!fd.get('chk_survey_ok'),
      odp_port_ok: !!fd.get('chk_odp_port_ok'),
      dropcore_ok: !!fd.get('chk_dropcore_ok'),
      ont_registered: !!fd.get('chk_ont_registered'),
      speedtest_ok: !!fd.get('chk_speedtest_ok'),
      bast_signed: !!fd.get('chk_bast_signed'),
      speedtest_down_mbps: Number(fd.get('speedtest_down_mbps') || 0),
      speedtest_up_mbps: Number(fd.get('speedtest_up_mbps') || 0),
      technician_notes: String(fd.get('technician_notes') || ''),
    };
    _cmpSubmitting = true;
    if (btn) { btn.disabled = true; btn.textContent = 'Menyimpan QA...'; }
    try {
      const res = await api('booking_install_complete', { method: 'POST', body });
      closeModal();
      await App.prefetchReferenceData();
      const hasWarn = Array.isArray(res.data?.warnings) && res.data.warnings.length > 0;
      toast(res.message, hasWarn ? 'warning' : 'success');
      refreshCurrentBookingView();
    } catch (err) {
      toast(err.message, 'error');
      _cmpSubmitting = false;
      if (btn) { btn.disabled = false; btn.textContent = 'Simpan QA & Tandai Siap Aktivasi'; }
    }
  });
}

async function openBookingActivateModal(id) {
  if (!state.cache.routers.length || !state.cache.packages.length) {
    await App.prefetchReferenceData();
  }
  try {
    const pkgRes = await api('packages');
    if (pkgRes && Array.isArray(pkgRes.data)) state.cache.packages = pkgRes.data;
  } catch (_) {}
  const detail = (await api('booking_detail', { params: { id } })).data;
  const b = detail.booking;
  const bp = detail.billing_preview || {};
  const gr = detail.global_rules || {};
  const emps = detail.employees || [];
  const cashAccounts = detail.cash_accounts || [];
  const assignedTechSet = new Set((Array.isArray(b.technician_ids) ? b.technician_ids : (b.technician_id ? [b.technician_id] : [])).map(x => Number(x)));
  const empOpts = (selId) => '<option value="">-- Pilih Karyawan Penerima --</option>' +
    emps.map(e => `<option value="${e.id}" ${Number(selId) === Number(e.id) ? 'selected' : ''}>${assignedTechSet.has(Number(e.id)) ? '★ ' : ''}${esc(e.full_name)} (${esc(e.position || e.department || 'Karyawan')})</option>`).join('');
  const defBookEmpId = bp.booking_fee_employee_id || b.booking_fee_employee_id || b.sales_employee_id || '';
  const defTechEmpId = bp.tech_install_fee_employee_id || b.tech_install_fee_employee_id || b.technician_id || '';
  const initBookPayoutMode = 'instant';
  const initTechPayoutMode = 'instant';
  const initGlobalPayoutMode = 'instant';
  const initPayoutMethod = bp.fee_payout_method || 'Transfer Bank';
  const isFree = Number(b.is_free) === 1;
  const isHotspot = b.service_type === 'hotspot' || b.package_access_type === 'hotspot' || b.package_category === 'hotspot';
  const hsSharedUsers = Math.max(1, Number(b.package_shared_users || 1));
  const popRouters = (state.cache.routers || []).filter(r => !b.pop_id || Number(r.pop_id) === Number(b.pop_id));
  const allRouters = popRouters.length ? popRouters : (state.cache.routers || []);

  const gCycleLbl = gr.cycle_default_type === 'anniversary' ? 'Sesuai Tanggal Aktivasi' : `Tanggal Serentak (Terbit Tgl ${gr.cycle_issue_day || 1})`;
  const gPayLbl = gr.cycle_default_payment_mode === 'postpaid' ? 'Pasca Bayar' : 'Prabayar';
  const gPayMethLbl = formatPayMethodLabel(gr.cycle_default_payment_method || 'gateway_qris');
  const gProrataLbl = gr.cycle_default_type === 'anniversary'
    ? 'Tanpa Prorata (Anniversary)'
    : (gr.cycle_prorata_enabled ? `Prorata (${formatProrataModeLabel(gr.cycle_prorata_mode || 'daily_exact')})` : 'Tanpa Prorata');
  const gDueLbl = gr.cycle_due_mode === 'relative_days'
    ? `H+${gr.cycle_due_days_after || 7} Hari • ${gr.cycle_isolir_time || '23:59'} WIB`
    : `Tgl ${gr.cycle_due_day || 12} Tiap Bulan • ${gr.cycle_isolir_time || '23:59'} WIB`;

  const initCustom = (b.billing_cycle_type && b.billing_cycle_type !== 'inherit')
    || (b.payment_mode && b.payment_mode !== 'inherit')
    || (b.due_mode && b.due_mode !== 'inherit')
    || (b.prorata_mode && b.prorata_mode !== 'inherit')
    || (b.default_payment_method && b.default_payment_method !== 'inherit')
    || !!b.invoice_issue_day;
  const initScope = initCustom ? 'custom' : 'inherit';
  const initCycleType = (b.billing_cycle_type && b.billing_cycle_type !== 'inherit') ? b.billing_cycle_type : (gr.cycle_default_type === 'anniversary' ? 'anniversary' : 'fixed_date');
  const initPayMode = (b.payment_mode && b.payment_mode !== 'inherit') ? b.payment_mode : (gr.cycle_default_payment_mode === 'postpaid' ? 'postpaid' : 'prepaid');
  const initDefPayMethod = (b.default_payment_method && b.default_payment_method !== 'inherit') ? b.default_payment_method : 'inherit';
  const initProrataOn = initCycleType === 'anniversary'
    ? (b.prorata_mode && !['inherit', 'full_no_prorata'].includes(b.prorata_mode))
    : (b.prorata_mode && b.prorata_mode !== 'inherit' ? b.prorata_mode !== 'full_no_prorata' : !!gr.cycle_prorata_enabled);
  const validProKeys = Object.keys(PRORATA_MODE_LABELS).filter(k => k !== 'full_no_prorata');
  const initProrataMode = validProKeys.includes(b.prorata_mode)
    ? b.prorata_mode
    : (validProKeys.includes(gr.cycle_prorata_mode) ? gr.cycle_prorata_mode : 'daily_exact');
  const initDueMode = (b.due_mode && b.due_mode !== 'inherit') ? b.due_mode : (gr.cycle_due_mode === 'relative_days' ? 'relative_days' : 'fixed_day');
  const initIssueDay = Math.max(1, Math.min(28, Number(b.invoice_issue_day || gr.cycle_issue_day || 1)));
  const initDueDay = Number(b.billing_day || gr.cycle_due_day || 12);
  const initDueDaysAfter = Number(b.due_days_after || gr.cycle_due_days_after || 7);
  const initIsolirTime = b.isolir_time || gr.cycle_isolir_time || '23:59';
  const initSysPpnRate = Math.max(0, Math.min(30, Number(bp.default_system_ppn_rate ?? gr.ppn_rate ?? 11) || 11));
  const initPpnOn = !isFree && Boolean(bp.ppn_enabled);
  const initPpnMode = initPpnOn ? 'add_ppn' : 'no_ppn';
  const initPpnRate = Math.max(0, Math.min(30, Number(bp.ppn_input_rate ?? bp.ppn_rate ?? initSysPpnRate) || initSysPpnRate));

  let initUser = b.pppoe_username || '';
  let initPass = b.pppoe_password || '';
  let initPin = String(Math.floor(100000 + Math.random() * 900000));
  let initBonusUser = b.bonus_hotspot_username || '';
  let initBonusPass = b.bonus_hotspot_password || '';
  if (!initUser || !initPass || !initBonusUser || !initBonusPass) {
    try {
      const sug = (await api('booking_suggest_creds', { params: { id: b.id } })).data;
      if (!initUser) initUser = sug.pppoe_username || '';
      if (!initPass) initPass = sug.pppoe_password || '';
      if (sug.portal_pin) initPin = sug.portal_pin;
      if (!initBonusUser) initBonusUser = sug.bonus_hotspot_username || '';
      if (!initBonusPass) initBonusPass = sug.bonus_hotspot_password || '';
    } catch (_) {}
  }
  const initBonusOn = Number(b.bonus_hotspot_enabled || 0) === 1;
  const activePkgs = (state.cache.packages || []).filter(p => Number(p.is_active ?? 1) === 1);
  let hotspotBonusPkgs = activePkgs.filter(p =>
    (String(p.access_type || '') === 'hotspot' || Number(p.is_free_customer_profile || 0) === 1 || (p.category === 'hotspot' && String(p.access_type || '') !== 'voucher'))
  );
  if (!hotspotBonusPkgs.length) {
    hotspotBonusPkgs = activePkgs.filter(p => p.category === 'hotspot');
  }
  hotspotBonusPkgs.sort((a, bPkg) => Number(bPkg.is_free_customer_profile || 0) - Number(a.is_free_customer_profile || 0));
  const defBonusPkgId = Number(b.bonus_hotspot_package_id || (hotspotBonusPkgs[0] && Number(hotspotBonusPkgs[0].is_free_customer_profile) === 1 ? hotspotBonusPkgs[0].id : 0) || 0);

  openModal(`⚡ Aktivasi & Provisioning 1-Klik — ${b.booking_code}`, `
    <form id="bookingActivateForm">
      <input type="hidden" name="id" value="${b.id}">
      <input type="hidden" id="actModelScope" name="invoice_model_scope" value="${initScope}">
      <input type="hidden" id="actCycleTypeHid" name="billing_cycle_type" value="${esc(initCycleType)}">
      <input type="hidden" id="actPayModeHid" name="payment_mode" value="${esc(initPayMode)}">
      <input type="hidden" id="actProrataModeHid" name="prorata_mode" value="${esc(initProrataMode)}">
      <input type="hidden" id="actDueModeHid" name="due_mode" value="${esc(initDueMode)}">

      <div class="card" style="padding:12px 14px;margin-bottom:14px;background:var(--bg-elevated);border-color:rgba(16,185,129,0.35);">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
          <div>
            <div style="font-weight:800;font-size:15px;">${esc(b.full_name)}</div>
            <div class="text-secondary" style="font-size:12px;">${esc(b.package_name)} (${b.speed_down_mbps}/${b.speed_up_mbps} Mbps) • ${b.odp_code ? `${esc(b.odp_code)} #${b.odp_port}` : (isHotspot ? 'Hotspot Kabel / LAN' : '-')}</div>
          </div>
          ${(b.odp_code || Number(b.rx_power_dbm || 0) < 0) ? opticalBadge(b.rx_power_dbm) : (isHotspot ? '<span class="badge badge-purple">Member / Hotspot</span>' : '')}
        </div>
        ${(b.ont_name || b.ont_serial || b.mac_address || Number(b.cable_used_meter || 0) > 0) ? `<div class="mono text-muted" style="font-size:11.5px;margin-top:6px;">${b.ont_name ? `ONT/AP: <b>${esc(b.ont_name)}</b> • ` : ''}SN: <b>${esc(b.ont_serial || '-')}</b> • MAC: <b>${esc(b.mac_address || '-')}</b> • Kabel: ${b.cable_used_meter || 0}m</div>` : ''}
      </div>

      <div style="font-size:11px;font-weight:800;color:var(--accent);text-transform:uppercase;letter-spacing:0.06em;margin-bottom:8px;">1. Provisioning Kredensial Akses &amp; Jaringan (EXRadius / MikroTik)</div>
      ${isHotspot ? `
        <div class="form-info-banner" style="margin-bottom:10px;">
          <span style="font-size:16px;flex-shrink:0;">📶</span>
          <span>Mode <b>Member / Hotspot (WiFi)</b>: Kredensial dibuat sebagai <b>Hotspot User</b> di EXRadius (tanpa PPP Secret), memakai profil <b>${esc(b.mikrotik_profile || 'PROF-HS')}</b> &amp; batas <b>${hsSharedUsers} Perangkat Simultan</b>${b.odp_code ? ` via kabel <b>${esc(b.odp_code)} #${b.odp_port || '-'}</b>` : ''}.</span>
        </div>
      ` : ''}
      <div class="form-grid" style="margin-bottom:14px;">
        <div class="form-group">
          <div class="form-label" style="display:flex;justify-content:space-between;align-items:center;">
            <span>${isHotspot ? 'Username Hotspot (Auto-Unik jika kosong)' : 'Username PPPoE (Auto-Unik jika kosong)'}</span>
            <button type="button" class="btn btn-ghost btn-sm" id="btnActGenCred" style="padding:1px 7px;font-size:10px;color:var(--accent);">✨ Auto-Generate</button>
          </div>
          <input id="actUsernameInput" class="input mono" name="pppoe_username" value="${esc(initUser)}" placeholder="${isHotspot ? 'Kosongkan untuk auto-generate (hs_...)' : 'Kosongkan untuk auto-generate'}" autocomplete="off">
          <div id="actUserStatus" style="font-size:11px;margin-top:4px;color:var(--emerald);">✓ Siap dicek</div>
        </div>
        <div class="form-group">
          <div class="form-label" style="display:flex;justify-content:space-between;align-items:center;">
            <span>${isHotspot ? 'Password Hotspot / WiFi (Auto jika kosong)' : 'Password Akses (Auto jika kosong)'}</span>
            <button type="button" class="btn btn-ghost btn-sm" id="btnActGenPass" style="padding:1px 7px;font-size:10px;color:var(--gold);">🎲 Acak</button>
          </div>
          <input id="actPasswordInput" class="input mono" name="pppoe_password" value="${esc(initPass)}" placeholder="${isHotspot ? 'Kosongkan untuk auto (HS#xxxx)' : 'Kosongkan untuk auto-generate'}" autocomplete="off">
          <div style="font-size:11px;margin-top:4px;" class="text-muted">Min. 4 karakter (dikirim ke EXRadius &amp; WA)</div>
        </div>
        <div class="form-group">
          <label class="form-label">Router / NAS Provisioning</label>
          <select class="input" name="router_id">
            ${allRouters.map(r => `<option value="${r.id}" ${Number(b.router_id) === Number(r.id) ? 'selected' : ''}>${esc(r.name)} (${esc(r.host)})</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">${isHotspot ? 'IP Static Hotspot (Opsional)' : 'IP Static (Opsional — Framed-IP-Address)'}</label>
          <input id="actStaticIpInput" class="input mono" name="static_ip" value="${esc(b.static_ip || '')}" placeholder="${isHotspot ? 'Kosong = Pool Hotspot DHCP (POOL-HOTSPOT)' : 'Kosong = Dynamic Pool (103.x.x.x)'}" autocomplete="off">
          <div id="actIpStatus" style="font-size:11px;margin-top:4px;" class="text-muted">${isHotspot ? 'Pool Hotspot DHCP (otomatis)' : 'Dynamic IP Pool (otomatis)'}</div>
        </div>
        <div class="form-group full">
          <label class="form-label">PIN Portal Pelanggan (6 Digit)</label>
          <input id="actPortalPinInput" class="input mono" name="portal_pin" maxlength="6" pattern="\\d{6}" value="${esc(initPin)}" placeholder="6 digit angka" style="max-width:220px;">
        </div>

        <div class="form-group full" style="margin-bottom:0;">
          <div style="padding:12px 14px;border-radius:12px;border:1.5px solid ${initBonusOn ? 'rgba(16,185,129,0.5)' : 'var(--border-strong)'};background:var(--bg-elevated);" id="actBonusHsCard">
            <label style="display:flex;align-items:center;justify-content:space-between;gap:10px;cursor:pointer;">
              <span style="display:flex;align-items:center;gap:10px;">
                <input type="checkbox" id="chkActBonusHs" name="bonus_hotspot_enabled" value="1" ${initBonusOn ? 'checked' : ''} style="width:17px;height:17px;accent-color:var(--emerald);flex-shrink:0;">
                <span>
                  <strong style="display:block;font-size:12.5px;">${isHotspot ? '🎁 Bonus Tambahan +1 User Hotspot (User &amp; Pass)' : '🎁 Gratis 1 User Hotspot (User &amp; Pass)'} <span class="badge badge-info" style="font-size:9.5px;padding:1.5px 6px;margin-left:4px;">Opsional</span></strong>
                  <span class="text-muted" style="font-size:11px;">${isHotspot ? 'Opsional akun WiFi ekstra 1 perangkat terpisah' : 'Bisa dipakai atau tidak'} &bull; 1 Perangkat Simultan &bull; <b>Isolir otomatis mengikuti status paket utama (${esc(b.package_name)})</b></span>
                </span>
              </span>
              <span id="actBonusHsBadge" class="badge ${initBonusOn ? 'badge-success' : 'badge-muted'}" style="font-size:10px;flex-shrink:0;">${initBonusOn ? 'Aktif (Sync Paket)' : 'Tidak Dipakai'}</span>
            </label>

            <div id="actBonusHsBox" style="display:${initBonusOn ? 'block' : 'none'};margin-top:12px;padding-top:12px;border-top:1px dashed var(--border);">
              <div class="form-grid" style="gap:10px;">
                <div class="form-group" style="margin-bottom:0;">
                  <div class="form-label" style="display:flex;justify-content:space-between;align-items:center;">
                    <span>Username Hotspot Bonus</span>
                    <button type="button" class="btn btn-ghost btn-sm" id="btnActBonusHsGen" style="padding:1px 7px;font-size:10px;color:var(--accent);">✨ Auto</button>
                  </div>
                  <input id="actBonusHsUser" class="input mono" name="bonus_hotspot_username" value="${esc(initBonusUser)}" placeholder="Contoh: hs_budi123" autocomplete="off">
                  <div id="actBonusHsUserStatus" style="font-size:11px;margin-top:4px;color:var(--emerald);">✓ Siap digunakan</div>
                </div>
                <div class="form-group" style="margin-bottom:0;">
                  <div class="form-label" style="display:flex;justify-content:space-between;align-items:center;">
                    <span>Password Hotspot Bonus</span>
                    <button type="button" class="btn btn-ghost btn-sm" id="btnActBonusHsPassGen" style="padding:1px 7px;font-size:10px;color:var(--gold);">🎲 Acak</button>
                  </div>
                  <input id="actBonusHsPass" class="input mono" name="bonus_hotspot_password" value="${esc(initBonusPass)}" placeholder="Min. 4 karakter" autocomplete="off">
                  <div class="text-muted" style="font-size:11px;margin-top:4px;">Simultaneous-Use: 1 Perangkat</div>
                </div>
                <div class="form-group full" style="margin-bottom:0;">
                  <label class="form-label">Profil Bandwidth Hotspot Bonus</label>
                  <select id="actBonusHsPkg" class="input" name="bonus_hotspot_package_id">
                    <option value="" ${!defBonusPkgId ? 'selected' : ''}>✨ Default Otomatis (PROF-HS-BONUS • 3M/5M • 1 User)</option>
                    ${hotspotBonusPkgs.map(hp => `<option value="${hp.id}" ${Number(hp.id) === defBonusPkgId ? 'selected' : ''}>${esc(hp.name)}${Number(hp.is_free_customer_profile) === 1 ? ' ★ Khusus Gratis Pelanggan' : ''} (${hp.speed_down_mbps}/${hp.speed_up_mbps} Mbps • ${esc(hp.mikrotik_profile)})</option>`).join('')}
                  </select>
                </div>
              </div>
              <div style="margin-top:9px;padding:7px 10px;border-radius:8px;background:var(--accent-soft);border:1px solid var(--nav-active-border);font-size:11px;color:var(--text-secondary);">
                🔒 <b>Sinkronisasi Auto-Isolir:</b> Bila pelanggan menunggak/terisolir, cuti, atau berhenti pada paket utama, user Hotspot bonus ini <b>otomatis ikut terisolir &amp; diputus seketika</b> oleh EXRadius + CoA.
              </div>
            </div>
          </div>
        </div>
      </div>

      <div style="font-size:11px;font-weight:800;color:var(--gold);text-transform:uppercase;letter-spacing:0.06em;margin-bottom:8px;padding-top:10px;border-top:1px solid var(--border);">2. Pilih Model Invoice Pelanggan (Siklus, Metode Bayar, Prorata &amp; Jatuh Tempo)</div>
      <div class="inv-radio-grid-2" id="actModelScopeCards" style="margin-bottom:12px;">
        <button type="button" class="inv-radio-card ${initScope === 'inherit' ? 'active' : ''}" data-val="inherit">
          <div>
            <div style="display:flex;align-items:center;gap:6px;margin-bottom:3px;">
              <b style="font-size:12.5px;">🌐 Ikut Default Sistem</b>
              <span class="badge badge-success" style="font-size:9.5px;padding:2px 6px;">Otomatis</span>
            </div>
            <div class="text-secondary" style="font-size:11px;line-height:1.45;">${esc(gCycleLbl)} • <b>${esc(gPayLbl)}</b><br>${esc(gProrataLbl)} • ${esc(gDueLbl)}<br><span style="color:var(--accent);font-weight:600;">💳 ${esc(gPayMethLbl)}</span></div>
          </div>
          <span class="inv-radio-dot">✓</span>
        </button>
        <button type="button" class="inv-radio-card ${initScope === 'custom' ? 'active' : ''}" data-val="custom">
          <div>
            <div style="font-weight:700;font-size:12.5px;margin-bottom:3px;">🎛 Sesuaikan Khusus Pelanggan Ini</div>
            <div class="text-secondary" style="font-size:11px;line-height:1.4;">Pilih sendiri siklus Anniversary/Kalender, Prabayar/Pasca Bayar, rumus Prorata, &amp; jatuh tempo pelanggan.</div>
          </div>
          <span class="inv-radio-dot">✓</span>
        </button>
      </div>

      <div id="actCustomModelWrap" style="display:${initScope === 'custom' ? 'block' : 'none'};padding:12px 14px;border-radius:12px;background:var(--bg-surface);border:1px solid var(--border-strong);margin-bottom:14px;">
        <div style="font-weight:700;font-size:12px;margin-bottom:6px;">A. Mode Penentuan Tanggal Tagihan:</div>
        <div class="inv-radio-grid-2" id="actCycleCards" style="margin-bottom:10px;">
          <button type="button" class="inv-radio-card ${initCycleType === 'anniversary' ? 'active' : ''}" data-val="anniversary" style="padding:9px 11px;">
            <div><b style="font-size:12px;">Sesuai Tanggal Aktivasi</b><div class="text-muted" style="font-size:10.5px;">Anniversary tiap bulan (tanpa prorata)</div></div>
            <span class="inv-radio-dot">✓</span>
          </button>
          <button type="button" class="inv-radio-card ${initCycleType === 'fixed_date' ? 'active' : ''}" data-val="fixed_date" style="padding:9px 11px;">
            <div><b style="font-size:12px;">Tanggal Serentak (Kalender)</b><div class="text-muted" style="font-size:10.5px;">Terbit serentak tgl kalender + opsi prorata</div></div>
            <span class="inv-radio-dot">✓</span>
          </button>
        </div>

        <div style="font-weight:700;font-size:12px;margin-bottom:6px;">B. Metode Pembayaran Tagihan:</div>
        <div class="inv-radio-grid-2" id="actPayModeCards" style="margin-bottom:10px;">
          <button type="button" class="inv-radio-card ${initPayMode === 'prepaid' ? 'active' : ''}" data-val="prepaid" style="padding:9px 11px;">
            <div><b style="font-size:12px;">Prabayar</b><div class="text-muted" style="font-size:10.5px;">Bayar dulu baru pakai (Prepaid)</div></div>
            <span class="inv-radio-dot">✓</span>
          </button>
          <button type="button" class="inv-radio-card ${initPayMode === 'postpaid' ? 'active' : ''}" data-val="postpaid" style="padding:9px 11px;">
            <div><b style="font-size:12px;">Pasca Bayar</b><div class="text-muted" style="font-size:10.5px;">Pakai dulu baru bayar (Postpaid)</div></div>
            <span class="inv-radio-dot">✓</span>
          </button>
        </div>

        <div class="inv-prorata-box" id="actProrataBox" style="margin-bottom:10px;padding:10px 12px;${initCycleType === 'anniversary' ? 'opacity:0.55;' : ''}">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;">
            <div>
              <div style="font-weight:700;font-size:12px;color:var(--accent);">C. Prorata Tagihan Pertama</div>
              <div id="actProrataHint" class="text-muted" style="font-size:11px;">${initCycleType === 'anniversary' ? 'Otomatis nonaktif untuk siklus Anniversary (tarif penuh).' : '✓ Aktif untuk Prabayar / Pasca Bayar dengan Tanggal Serentak (bulan berikutnya normal).'}</div>
            </div>
            <label class="inv-switch">
              <input type="checkbox" id="actProrataToggle" ${initProrataOn && initCycleType !== 'anniversary' ? 'checked' : ''} ${initCycleType === 'anniversary' ? 'disabled' : ''}>
              <span class="inv-switch-slider"></span>
            </label>
          </div>
          <div id="actProrataCardsWrap" style="display:${initProrataOn && initCycleType !== 'anniversary' ? 'block' : 'none'};margin-top:8px;">
            <div class="inv-radio-list" id="actProrataCards" style="gap:6px;">
              <button type="button" class="inv-radio-card ${initProrataMode === 'daily_exact' ? 'active' : ''}" data-val="daily_exact" style="padding:8px 11px;">
                <div><b style="font-size:12px;">Sangat Akurat (Bulan Berjalan)</b> <span class="badge badge-success" style="font-size:9.5px;padding:1px 6px;">Disarankan</span><div class="text-muted" style="font-size:10.5px;">Harga ÷ Total Hari Bulan Ini × Hari Pemakaian</div></div>
                <span class="inv-radio-dot">✓</span>
              </button>
              <button type="button" class="inv-radio-card ${initProrataMode === 'daily_30' ? 'active' : ''}" data-val="daily_30" style="padding:8px 11px;">
                <div><b style="font-size:12px;">Konstan 30 Hari</b><div class="text-muted" style="font-size:10.5px;">Harga ÷ 30 × Hari Pemakaian</div></div>
                <span class="inv-radio-dot">✓</span>
              </button>
              <button type="button" class="inv-radio-card ${initProrataMode === 'half_month' ? 'active' : ''}" data-val="half_month" style="padding:8px 11px;">
                <div><b style="font-size:12px;">Paruh Bulan (Cut-Off Tengah)</b><div class="text-muted" style="font-size:10.5px;">Tgl 1–15: Penuh • Tgl 16–31: Diskon 50%</div></div>
                <span class="inv-radio-dot">✓</span>
              </button>
              <button type="button" class="inv-radio-card ${initProrataMode === 'weekly_tier' ? 'active' : ''}" data-val="weekly_tier" style="padding:8px 11px;">
                <div><b style="font-size:12px;">Mingguan / 4 Tier (100% / 75% / 50% / 25%)</b><div class="text-muted" style="font-size:10.5px;">Otomatis sesuai minggu tanggal pasang</div></div>
                <span class="inv-radio-dot">✓</span>
              </button>
              <button type="button" class="inv-radio-card ${initProrataMode === 'round_up_5000' ? 'active' : ''}" data-val="round_up_5000" style="padding:8px 11px;">
                <div><b style="font-size:12px;">Harian Presisi + Pembulatan Rp 5.000</b><div class="text-muted" style="font-size:10.5px;">Hasil prorata dibulatkan ke atas kelipatan Rp 5.000</div></div>
                <span class="inv-radio-dot">✓</span>
              </button>
              <button type="button" class="inv-radio-card ${initProrataMode === 'round_up_10000' ? 'active' : ''}" data-val="round_up_10000" style="padding:8px 11px;">
                <div><b style="font-size:12px;">Harian Presisi + Pembulatan Rp 10.000</b><div class="text-muted" style="font-size:10.5px;">Hasil prorata dibulatkan ke atas kelipatan Rp 10.000</div></div>
                <span class="inv-radio-dot">✓</span>
              </button>
              <button type="button" class="inv-radio-card ${initProrataMode === 'cutoff_merge_next' ? 'active' : ''}" data-val="cutoff_merge_next" style="padding:8px 11px;">
                <div><b style="font-size:12px;">Gabung Pro-Rata + 1 Bulan Penuh Berikutnya</b> <span class="badge badge-info" style="font-size:9.5px;padding:1px 6px;">1 Invoice</span><div class="text-muted" style="font-size:10.5px;">Sisa hari bulan ini + bulan depan digabung jadi 1 invoice (bulan depan tidak ditagih lagi)</div></div>
                <span class="inv-radio-dot">✓</span>
              </button>
              <button type="button" class="inv-radio-card ${initProrataMode === 'cutoff_free_next' ? 'active' : ''}" data-val="cutoff_free_next" style="padding:8px 11px;">
                <div><b style="font-size:12px;">Cut-Off Akhir Bulan (Gratis Bulan Ini)</b><div class="text-muted" style="font-size:10.5px;">Aktif lewat tanggal cut-off → internet bulan ini gratis, mulai tagih bulan depan</div></div>
                <span class="inv-radio-dot">✓</span>
              </button>
            </div>
          </div>
        </div>

        <div style="font-weight:700;font-size:12px;margin-bottom:6px;">D. Mode Jatuh Tempo &amp; Jam Isolir WIB:</div>
        <div class="inv-radio-grid-2" id="actDueModeCards" style="margin-bottom:8px;">
          <button type="button" class="inv-radio-card danger ${initDueMode === 'relative_days' ? 'active' : ''}" data-val="relative_days" style="padding:9px 11px;">
            <div><b style="font-size:12px;">H+Hari dari Terbit / Aktivasi</b><div class="text-muted" style="font-size:10.5px;">Dihitung X hari setelah terbit/aktivasi</div></div>
            <span class="inv-radio-dot">✓</span>
          </button>
          <button type="button" class="inv-radio-card danger ${initDueMode === 'fixed_day' ? 'active' : ''}" data-val="fixed_day" style="padding:9px 11px;">
            <div><b style="font-size:12px;">Tanggal Tetap Setiap Bulan</b><div class="text-muted" style="font-size:10.5px;">Jatuh tempo di 1 tanggal tetap (1–31)</div></div>
            <span class="inv-radio-dot">✓</span>
          </button>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
          <div id="actIssueDayWrap" class="inv-addon-group" style="display:${initCycleType === 'anniversary' ? 'none' : 'inline-flex'};" title="Tanggal terbit invoice bulanan rutin (1–28)">
            <span class="inv-addon-unit" style="border-left:none;border-right:1px solid var(--border);">Terbit Tgl</span>
            <input id="actIssueDayInput" name="invoice_issue_day" type="number" min="1" max="28" value="${initIssueDay}" style="width:58px;">
            <span class="inv-addon-unit">Tiap Bln</span>
          </div>
          <div id="actDueRelWrap" class="inv-addon-group" style="display:${initDueMode === 'relative_days' ? 'inline-flex' : 'none'};">
            <span class="inv-addon-unit" style="border-left:none;border-right:1px solid var(--border);">JT H+</span>
            <input id="actDueDaysAfterInput" name="due_days_after" type="number" min="1" max="60" value="${initDueDaysAfter}" style="width:58px;">
            <span class="inv-addon-unit">Hari</span>
          </div>
          <div id="actDueFixWrap" class="inv-addon-group" style="display:${initDueMode === 'fixed_day' ? 'inline-flex' : 'none'};">
            <span class="inv-addon-unit" style="border-left:none;border-right:1px solid var(--border);">JT Tgl</span>
            <input id="actDueDayInput" name="billing_day" type="number" min="1" max="31" value="${initDueDay}" style="width:60px;">
            <span class="inv-addon-unit">Tiap Bln</span>
          </div>
          <span class="text-muted" style="font-size:11px;font-weight:800;">PUKUL</span>
          <input id="actIsolirTimeInput" class="input mono" type="time" name="isolir_time" value="${esc(initIsolirTime)}" style="width:116px;">
          <span class="text-muted" style="font-size:11.5px;font-weight:700;">WIB</span>
        </div>
        <div id="actDueScheduleHint" class="text-muted" style="font-size:11px;margin-bottom:10px;line-height:1.45;"></div>

        <div style="font-weight:700;font-size:12px;margin-bottom:6px;">E. Metode Pembayaran Tagihan (Sesuai Aturan):</div>
        <select id="actDefPayMethodSel" name="default_payment_method" class="input" style="font-size:12px;">
          <option value="inherit" ${initDefPayMethod === 'inherit' ? 'selected' : ''}>🌐 Ikuti Aturan Default Sistem (${esc(gPayMethLbl)})</option>
          ${Object.entries(BILLING_PAY_METHOD_LABELS).map(([k, lbl]) => `<option value="${esc(k)}" ${initDefPayMethod === k ? 'selected' : ''}>${esc(lbl)}</option>`).join('')}
        </select>
      </div>

      <div class="form-grid">
        <!-- 3. BIAYA TAGIHAN AWAL KE PELANGGAN (BIAYA PSB) -->
        <div class="form-group full" id="actPsbFeeCard" style="margin-bottom:4px;">
          <div style="font-size:11px;font-weight:800;color:var(--accent);text-transform:uppercase;letter-spacing:0.06em;margin-bottom:8px;">3. Biaya Pasang Baru (PSB) — Bayar Setelah Aktivasi / Saat Aktivasi</div>
          <div style="padding:11px 13px;border-radius:11px;background:var(--bg-elevated);border:1px solid rgba(0,212,255,0.35);">
            <label style="display:flex;align-items:center;justify-content:space-between;gap:8px;cursor:pointer;margin-bottom:8px;flex-wrap:wrap;">
              <span style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:700;">
                <input type="checkbox" id="actPsbFeeChk" ${!isFree && (bp.psb_fee_enabled ?? bp.installation_fee_enabled) ? 'checked' : ''} ${isFree ? 'disabled' : ''}>
                <span>🧾 Biaya PSB (Pasang Baru Pelanggan)</span>
              </span>
              <span id="actPsbFeeBadge" class="badge ${!isFree && (bp.psb_fee_enabled ?? bp.installation_fee_enabled) ? 'badge-info' : 'badge-success'}" style="font-size:10px;">
                ${!isFree && (bp.psb_fee_enabled ?? bp.installation_fee_enabled) ? 'Bayar Setelah Aktivasi (Invoice Awal)' : 'Gratis / Promo PSB'}
              </span>
            </label>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <span class="mono text-muted" style="font-size:12px;font-weight:700;">Rp</span>
              <input id="actPsbFeeAmt" class="input mono" type="number" min="0" step="1000" style="max-width:220px;${(!isFree && (bp.psb_fee_enabled ?? bp.installation_fee_enabled)) ? '' : 'opacity:0.55;'}"
                     value="${Math.round(Number((bp.psb_fee_input ?? bp.installation_fee_input) > 0 ? (bp.psb_fee_input ?? bp.installation_fee_input) : (bp.suggested_psb_fee ?? bp.suggested_installation_fee ?? 250000)))}"
                     data-suggested="${Math.round(Number(bp.suggested_psb_fee ?? bp.suggested_installation_fee ?? 250000))}"
                     ${(!isFree && (bp.psb_fee_enabled ?? bp.installation_fee_enabled)) ? '' : 'readonly'}>
              <span id="actPsbTimingHint" class="text-muted" style="font-size:11px;">Pelanggan langsung aktif; Biaya PSB masuk Invoice Awal &amp; dibayar setelah aktivasi sesuai JT (+PPN).</span>
            </div>
            <label id="actPsbDeferWrap" style="display:none;align-items:center;gap:8px;margin-top:8px;padding-top:8px;border-top:1px dashed var(--border);font-size:11.5px;cursor:pointer;">
              <input type="checkbox" id="actPsbDeferChk" value="1">
              <span>🗓 <b>Tagih Biaya PSB di siklus invoice rutin berikutnya</b> (pelanggan aktif sekarang, belum terbit invoice hari ini)</span>
            </label>
          </div>
        </div>

        <!-- 3B. PPN TAGIHAN PELANGGAN (FLEKSIBEL DI AKTIVASI) -->
        <div class="form-group full" id="actPpnCard" style="margin-bottom:4px;">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
            <div style="font-size:11px;font-weight:800;color:var(--accent);text-transform:uppercase;letter-spacing:0.06em;">3B. Pajak Pertambahan Nilai (PPN) Pelanggan</div>
            <span id="actPpnBadge" class="badge ${initPpnOn ? 'badge-info' : 'badge-muted'}" style="font-size:10px;">
              ${isFree ? 'Gratis / Non-PPN' : (initPpnOn ? `+PPN ${initPpnRate}%` : 'Tanpa PPN (0%)')}
            </span>
          </div>
          <div style="padding:11px 13px;border-radius:11px;background:var(--bg-elevated);border:1px solid ${initPpnOn ? 'rgba(0,212,255,0.4)' : 'var(--border-strong)'};${isFree ? 'opacity:0.55;' : ''}">
            <input type="hidden" id="actPpnModeHid" name="ppn_mode" value="${initPpnMode}">
            <div class="inv-radio-grid-2" id="actPpnCards" style="gap:8px;">
              <button type="button" class="inv-radio-card ${!initPpnOn ? 'active' : ''}" data-val="no_ppn" style="padding:9px 11px;" ${isFree ? 'disabled' : ''}>
                <div>
                  <b style="font-size:12.5px;">🚫 Tanpa PPN (0%)</b>
                  <div class="text-muted" style="font-size:10.5px;">Tagihan bersih tanpa tambahan PPN / sudah termasuk</div>
                </div>
                <span class="inv-radio-dot">✓</span>
              </button>
              <button type="button" class="inv-radio-card ${initPpnOn ? 'active' : ''}" data-val="add_ppn" style="padding:9px 11px;" ${isFree ? 'disabled' : ''}>
                <div>
                  <b style="font-size:12.5px;">🧾 Kenakan PPN (+)</b>
                  <div class="text-muted" style="font-size:10.5px;">Tambahkan PPN di atas tagihan aktivasi &amp; bulanan</div>
                </div>
                <span class="inv-radio-dot">✓</span>
              </button>
            </div>
            <div id="actPpnRateWrap" style="display:${initPpnOn ? 'flex' : 'none'};align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-top:10px;padding-top:9px;border-top:1px dashed var(--border);">
              <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <span style="font-size:12px;font-weight:700;">Tarif PPN:</span>
                <div class="inv-addon-group" style="display:inline-flex;">
                  <input id="actPpnRateInput" name="ppn_rate" type="number" min="0" max="30" step="0.1" value="${initPpnRate}" style="width:68px;" ${isFree ? 'disabled' : ''}>
                  <span class="inv-addon-unit">%</span>
                </div>
                <button type="button" class="btn btn-ghost btn-sm act-ppn-preset" data-rate="11" style="padding:3px 9px;font-size:11px;${Number(initPpnRate) === 11 ? 'border-color:var(--accent);color:var(--accent);' : ''}">11%</button>
                <button type="button" class="btn btn-ghost btn-sm act-ppn-preset" data-rate="12" style="padding:3px 9px;font-size:11px;${Number(initPpnRate) === 12 ? 'border-color:var(--accent);color:var(--accent);' : ''}">12%</button>
              </div>
              <span class="text-muted" style="font-size:11px;">Berlaku di Tagihan #1 &amp; siklus bulanan pelanggan ini.</span>
            </div>
          </div>
        </div>

        <!-- 4. FEE KARYAWAN (DICAIRKAN SAAT AKTIF, BUKAN DITAGIHKAN KE PELANGGAN) -->
        <div class="form-group full" style="margin-bottom:4px;">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
            <div style="font-size:11px;font-weight:800;color:var(--emerald);text-transform:uppercase;letter-spacing:0.06em;">4. Fee Karyawan &amp; Mekanisme Pencairan</div>
            <span class="badge badge-muted" style="font-size:10px;">💼 Tidak Ditagihkan ke Pelanggan</span>
          </div>
          <input type="hidden" id="actFeePayoutModeHid" value="instant">
        </div>

        <div class="form-group" id="actBookingFeeCard">
          <div style="padding:10px 12px;border-radius:11px;background:var(--bg-elevated);border:1px solid var(--border-strong);">
            <label style="display:flex;align-items:center;justify-content:space-between;gap:8px;cursor:pointer;margin-bottom:8px;">
              <span style="display:flex;align-items:center;gap:8px;font-size:12.5px;font-weight:700;">
                <input type="checkbox" id="actBookingFeeChk" ${bp.booking_fee_enabled ? 'checked' : ''}>
                <span>🎫 Fee Booking (Sales/Admin)</span>
              </span>
              <span id="actBookingFeeBadge" class="badge ${bp.booking_fee_enabled ? 'badge-warning' : 'badge-muted'}" style="font-size:10px;">
                ${bp.booking_fee_enabled ? 'Cair Aktif' : 'Tidak Ada'}
              </span>
            </label>
            <div style="display:flex;align-items:center;gap:6px;margin-bottom:8px;">
              <span class="mono text-muted" style="font-size:12px;font-weight:700;">Rp</span>
              <input id="actBookingFeeAmt" class="input mono" type="number" min="0" step="1000"
                     value="${Math.round(Number(bp.booking_fee_input > 0 ? bp.booking_fee_input : (bp.suggested_booking_fee || 100000)))}"
                     data-suggested="${Math.round(Number(bp.suggested_booking_fee || 100000))}"
                     ${bp.booking_fee_enabled ? '' : 'readonly'}
                     style="${bp.booking_fee_enabled ? '' : 'opacity:0.55;'}">
            </div>
            <div style="display:flex;flex-direction:column;gap:6px;">
              <select id="actBookingFeeEmpSel" class="input" style="font-size:11.5px;${bp.booking_fee_enabled ? '' : 'opacity:0.55;'}" ${bp.booking_fee_enabled ? '' : 'disabled'}>
                ${empOpts(defBookEmpId)}
              </select>
              <input type="hidden" id="actBookingFeePayoutSel" value="instant">
            </div>
          </div>
        </div>

        <div class="form-group" id="actTechInstallFeeCard">
          <div style="padding:10px 12px;border-radius:11px;background:var(--bg-elevated);border:1px solid var(--border-strong);">
            <label style="display:flex;align-items:center;justify-content:space-between;gap:8px;cursor:pointer;margin-bottom:8px;">
              <span style="display:flex;align-items:center;gap:8px;font-size:12.5px;font-weight:700;">
                <input type="checkbox" id="actTechInstallFeeChk" ${bp.tech_install_fee_enabled ? 'checked' : ''}>
                <span>🔧 Fee Instalasi (Teknisi)</span>
              </span>
              <span id="actTechInstallFeeBadge" class="badge ${bp.tech_install_fee_enabled ? 'badge-warning' : 'badge-muted'}" style="font-size:10px;">
                ${bp.tech_install_fee_enabled ? 'Cair Aktif' : 'Tidak Ada'}
              </span>
            </label>
            <div style="display:flex;align-items:center;gap:6px;margin-bottom:8px;">
              <span class="mono text-muted" style="font-size:12px;font-weight:700;">Rp</span>
              <input id="actTechInstallFeeAmt" class="input mono" type="number" min="0" step="1000"
                     value="${Math.round(Number(bp.tech_install_fee_input > 0 ? bp.tech_install_fee_input : (bp.suggested_tech_install_fee || 100000)))}"
                     data-suggested="${Math.round(Number(bp.suggested_tech_install_fee || 100000))}"
                     ${bp.tech_install_fee_enabled ? '' : 'readonly'}
                     style="${bp.tech_install_fee_enabled ? '' : 'opacity:0.55;'}">
            </div>
            <div style="display:flex;flex-direction:column;gap:6px;">
              <select id="actTechInstallFeeEmpSel" class="input" style="font-size:11.5px;${bp.tech_install_fee_enabled ? '' : 'opacity:0.55;'}" ${bp.tech_install_fee_enabled ? '' : 'disabled'}>
                ${empOpts(defTechEmpId)}
              </select>
              ${assignedTechSet.size > 1 ? `<div class="text-muted" style="font-size:10.5px;">👷 Tim PSB: ${esc(b.technician_name || '-')}</div>` : ''}
              <input type="hidden" id="actTechInstallFeePayoutSel" value="instant">
            </div>
          </div>
        </div>

        <div class="form-group full" id="actInstantPayoutWrap" style="display:none;">
          <div style="padding:10px 13px;border-radius:11px;background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.32);display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
            <div>
              <div style="font-size:12px;font-weight:700;color:var(--gold);">💸 Pengaturan Pencairan Langsung Saat Aktif</div>
              <div class="text-muted" style="font-size:11px;">Otomatis mencatat Pengeluaran Kas Operasional POP &amp; notifikasi WA penerima.</div>
            </div>
            <select id="actFeePayoutMethodSel" name="fee_payout_method" class="input" style="max-width:250px;">
              <option value="Transfer Bank" ${initPayoutMethod === 'Transfer Bank' ? 'selected' : ''}>Transfer Bank (Rekening Karyawan)</option>
              <option value="Tunai Kasir / POP" ${initPayoutMethod === 'Tunai Kasir / POP' ? 'selected' : ''}>Tunai Kasir / POP</option>
              <option value="E-Wallet" ${initPayoutMethod === 'E-Wallet' ? 'selected' : ''}>E-Wallet (DANA / OVO / GoPay)</option>
              <option value="Kas Lapangan" ${initPayoutMethod === 'Kas Lapangan' ? 'selected' : ''}>Kas Lapangan / Petty Cash</option>
            </select>
          </div>
        </div>

        <div class="form-group full" id="actBillingPreviewBox">
          <div class="card" style="padding:12px 14px;border-color:rgba(0,212,255,0.3);">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
              <div style="font-size:11px;font-weight:800;color:var(--accent);text-transform:uppercase;" id="bpProrataTitle">Kalkulasi Tagihan Awal Pelanggan (${esc(bp.prorata_note || '-')})</div>
              <span class="badge badge-info mono" id="bpModelSummary" style="font-size:10px;">JT: ${esc(bp.computed_first_due_date || '-')}</span>
            </div>
            <div id="bpPayRuleBanner" style="padding:7px 10px;border-radius:8px;background:var(--bg-elevated);border:1px solid var(--border);font-size:11.5px;margin-bottom:8px;display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
              <span>💳 Aturan Pembayaran: <b id="bpPayMethodTxt">${esc(bp.effective_payment_method_label || gPayMethLbl)}</b></span>
              <span class="badge badge-muted mono" id="bpScheduleTxt" style="font-size:10px;">Siklus Rutin: Tgl ${esc(bp.effective_issue_day || gr.cycle_issue_day || 1)} Tiap Bln</span>
            </div>
            <div style="display:flex;justify-content:space-between;font-size:12.5px;gap:8px;"><span id="bpPkgLabel">Internet (${esc(bp.period_coverage_label || 'Periode Berjalan')})</span><b class="mono" id="bpPkgSub">${fmtRp(bp.package_subtotal || 0)}</b></div>
            <div style="display:flex;justify-content:space-between;font-size:12.5px;gap:8px;"><span>Biaya PSB (Pasang Baru — 1x bayar)</span><b class="mono" id="bpPsb">${fmtRp(bp.psb_fee ?? bp.installation_fee ?? 0)}</b></div>
            <div style="display:flex;justify-content:space-between;font-size:12.5px;gap:8px;"><span id="bpTaxLabel">PPN (${bp.ppn_enabled ? (bp.ppn_rate || 0) + '%' : '0% — Tanpa PPN'})</span><b class="mono" id="bpTax">${fmtRp(bp.tax_amount || 0)}</b></div>
            <div id="bpUniqueRow" style="display:${bp.has_unique_code ? 'flex' : 'none'};justify-content:space-between;font-size:12px;" class="text-muted"><span>Kode Unik Transfer Manual</span><b class="mono">+ 3 Digit Acak</b></div>
            <div style="display:flex;justify-content:space-between;font-size:14.5px;font-weight:800;margin-top:6px;padding-top:6px;border-top:1px dashed var(--border);"><span>Estimasi Total Tagihan #1 (Aktivasi)</span><span class="mono" style="color:var(--gold);" id="bpTot">${fmtRp(bp.total_amount || 0)}</span></div>
            <div id="bpPaymentTimelineBox" style="margin-top:10px;padding:9px 11px;border-radius:10px;background:rgba(14,165,233,0.06);border:1px solid rgba(14,165,233,0.22);font-size:11.5px;line-height:1.5;">
              <div style="font-weight:800;color:var(--accent);font-size:11px;text-transform:uppercase;letter-spacing:0.04em;margin-bottom:4px;">🗓 Jadwal Bayar Pelanggan ke Perusahaan (Tagihan #1 vs Internet Bulanan)</div>
              <div id="bpTimelineStep1">• Memuat jadwal pembayaran tagihan #1...</div>
              <div id="bpTimelineStep2" style="margin-top:3px;">• Memuat jadwal penagihan internet rutin...</div>
              <div id="bpTimelineConflictNote" style="display:none;margin-top:6px;padding:6px 8px;border-radius:7px;background:rgba(245,158,11,0.12);border:1px solid rgba(245,158,11,0.35);color:var(--text-primary);font-size:11px;"></div>
            </div>
            <div id="bpEmpFeeNote" style="margin-top:6px;font-size:11.5px;color:var(--emerald);display:${(Number(bp.booking_fee || 0) + Number(bp.tech_install_fee || 0)) > 0 ? 'flex' : 'none'};justify-content:space-between;gap:8px;flex-wrap:wrap;">
              <span id="bpEmpFeeLabel">💼 Fee Karyawan (TIDAK ditagihkan ke pelanggan)</span>
              <b class="mono" id="bpEmpFeeTot">${fmtRp(Number(bp.booking_fee || 0) + Number(bp.tech_install_fee || 0))}</b>
            </div>
          </div>
        </div>

        <div class="form-group full">
          <label class="form-label" style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
            <span>Kebijakan Aktivasi &amp; Pembayaran Awal (Sesuai Aturan)</span>
            <span id="actPolicyRuleBadge" class="badge badge-info" style="font-size:10px;">Prabayar • Bayar Setelah Aktivasi</span>
          </label>
          <select class="input" id="actModeSel" name="activation_mode" ${isFree ? 'disabled' : ''}>
            <option value="post_bill">1. Aktifkan Sekarang + Biaya PSB &amp; Prorata Bayar Setelah Aktivasi (Sesuai JT)</option>
            <option value="paid_now">2. Terima Pelunasan Awal Sekarang (Saat Aktivasi) &amp; Aktifkan</option>
            <option value="wait_payment">3. Walled-Garden (Terisolir hingga Tagihan Awal Lunas → Auto Un-Isolir)</option>
            <option value="no_invoice" ${isFree ? 'selected' : ''}>4. Aktifkan Tanpa Invoice Awal (Gratis / Tagih PSB Siklus Berikut)</option>
          </select>
        </div>

        <div id="actPaidNowFields" class="form-group full" style="display:none;">
          <div class="form-grid" style="gap:10px;">
            <div class="form-group" style="margin:0;">
              <label class="form-label">Metode Pembayaran Diterima (Sesuai Aturan)</label>
              <select class="input" id="actPaidMethodSel" name="payment_method">
                <option value="QRIS">QRIS Instan</option>
                <option value="BCA Virtual Account">BCA Virtual Account</option>
                <option value="Mandiri Virtual Account">Mandiri Virtual Account</option>
                <option value="BRI Virtual Account">BRI Virtual Account</option>
                <option value="BNI Virtual Account">BNI Virtual Account</option>
                <option value="E-Wallet (DANA/OVO/ShopeePay)">E-Wallet (DANA/OVO/ShopeePay)</option>
                <option value="Transfer Bank">Transfer Bank</option>
                <option value="Tunai Teknisi">Tunai ke Teknisi / Loket</option>
              </select>
            </div>
            <div class="form-group" style="margin:0;">
              <label class="form-label">Masuk ke Akun Kas / Bank (Buku Kas Global)</label>
              <select class="input" id="actPaidCashAccSel" name="cash_account_id">
                ${cashAccounts.length
                  ? cashAccounts.map(a => `<option value="${a.id}" data-type="${esc(a.account_type || 'cash')}" ${Number(a.is_default) === 1 ? 'selected' : ''}>🏦 ${esc(a.name)} (${esc((a.account_type || 'cash').toUpperCase())})</option>`).join('')
                  : '<option value="">Akun Kas Default</option>'}
              </select>
            </div>
            <div class="form-group full" style="margin:0;">
              <label class="form-label">Kanal / Catatan Penerimaan</label>
              <input class="input" id="actPaidChannelInp" name="payment_channel" value="PSB Lapangan / Loket">
            </div>
          </div>
        </div>

        <div class="form-group full">
          <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;cursor:pointer;">
            <input type="checkbox" name="notify_wa" value="1" checked>
            <span>Kirim WhatsApp kredensial PPPoE/Portal &amp; link pembayaran otomatis</span>
          </label>
        </div>
      </div>

      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:16px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" id="btnActSubmit" class="btn btn-emerald">⚡ Eksekusi Aktivasi &amp; Sync EXRadius</button>
      </div>
    </form>
  `, 790);

  let _credTimer = null;
  let _credsValid = true;
  const chkBonusHs = document.getElementById('chkActBonusHs');
  const boxBonusHs = document.getElementById('actBonusHsBox');
  const cardBonusHs = document.getElementById('actBonusHsCard');
  const bdgBonusHs = document.getElementById('actBonusHsBadge');
  const inpBonusUser = document.getElementById('actBonusHsUser');
  const inpBonusPass = document.getElementById('actBonusHsPass');
  const selBonusPkg = document.getElementById('actBonusHsPkg');

  const checkCredsLive = async () => {
    const u = document.getElementById('actUsernameInput').value.trim();
    const ip = document.getElementById('actStaticIpInput').value.trim();
    const bu = (chkBonusHs && chkBonusHs.checked && inpBonusUser) ? inpBonusUser.value.trim() : '';
    const uSt = document.getElementById('actUserStatus');
    const ipSt = document.getElementById('actIpStatus');
    const bSt = document.getElementById('actBonusHsUserStatus');
    try {
      const chkRes = await api('booking_check_creds', { params: { id: b.id, username: u, static_ip: ip, bonus_username: bu } });
      const c = chkRes.data;
      const bonusOk = !(chkBonusHs && chkBonusHs.checked) || c.bonus_username_available !== false;
      _credsValid = !!(c.username_available && c.static_ip_available && bonusOk);
      if (uSt) {
        uSt.textContent = (c.username_available ? '✓ ' : '✕ ') + c.username_message;
        uSt.style.color = c.username_available ? 'var(--emerald)' : 'var(--rose)';
      }
      if (ipSt) {
        ipSt.textContent = (c.static_ip_available ? (ip ? '✓ ' : '') : '✕ ') + c.static_ip_message;
        ipSt.style.color = !c.static_ip_available ? 'var(--rose)' : (ip ? 'var(--emerald)' : 'var(--text-muted)');
      }
      if (bSt && chkBonusHs && chkBonusHs.checked) {
        const bOk = c.bonus_username_available !== false;
        bSt.textContent = (bOk ? '✓ ' : '✕ ') + (c.bonus_username_message || 'Siap digunakan');
        bSt.style.color = bOk ? 'var(--emerald)' : 'var(--rose)';
      }
    } catch (_) {}
  };
  const scheduleCredCheck = () => {
    if (_credTimer) clearTimeout(_credTimer);
    _credTimer = setTimeout(checkCredsLive, 260);
  };
  document.getElementById('actUsernameInput').addEventListener('input', scheduleCredCheck);
  document.getElementById('actStaticIpInput').addEventListener('input', scheduleCredCheck);
  if (inpBonusUser) inpBonusUser.addEventListener('input', scheduleCredCheck);
  if (chkBonusHs) {
    chkBonusHs.addEventListener('change', () => {
      const on = chkBonusHs.checked;
      if (boxBonusHs) boxBonusHs.style.display = on ? 'block' : 'none';
      if (cardBonusHs) cardBonusHs.style.borderColor = on ? 'rgba(16,185,129,0.5)' : 'var(--border-strong)';
      if (bdgBonusHs) {
        bdgBonusHs.className = `badge ${on ? 'badge-success' : 'badge-muted'}`;
        bdgBonusHs.textContent = on ? 'Aktif (Sync Paket)' : 'Tidak Dipakai';
      }
      if (on && inpBonusUser && !inpBonusUser.value.trim()) {
        inpBonusUser.value = initBonusUser || '';
      }
      if (on && inpBonusPass && !inpBonusPass.value.trim()) {
        inpBonusPass.value = initBonusPass || ('HS#' + Math.floor(1000 + Math.random() * 9000));
      }
      checkCredsLive();
    });
  }
  const btnBonusGen = document.getElementById('btnActBonusHsGen');
  if (btnBonusGen) {
    btnBonusGen.addEventListener('click', async () => {
      try {
        const sug = (await api('booking_suggest_creds', { params: { id: b.id } })).data;
        if (inpBonusUser) inpBonusUser.value = sug.bonus_hotspot_username || '';
        if (inpBonusPass && !inpBonusPass.value.trim()) inpBonusPass.value = sug.bonus_hotspot_password || '';
        checkCredsLive();
      } catch (err) { toast(err.message, 'error'); }
    });
  }
  const btnBonusPass = document.getElementById('btnActBonusHsPassGen');
  if (btnBonusPass) {
    btnBonusPass.addEventListener('click', () => {
      if (inpBonusPass) inpBonusPass.value = 'HS#' + Math.floor(1000 + Math.random() * 9000);
    });
  }
  checkCredsLive();

  document.getElementById('btnActGenCred').addEventListener('click', async () => {
    try {
      const sug = (await api('booking_suggest_creds', { params: { id: b.id } })).data;
      document.getElementById('actUsernameInput').value = sug.pppoe_username || '';
      if (!document.getElementById('actPasswordInput').value.trim()) {
        document.getElementById('actPasswordInput').value = sug.pppoe_password || '';
      }
      checkCredsLive();
    } catch (err) { toast(err.message, 'error'); }
  });
  document.getElementById('btnActGenPass').addEventListener('click', () => {
    const pfx = isHotspot ? 'HS#' : 'VB#';
    document.getElementById('actPasswordInput').value = pfx + Math.floor(1000 + Math.random() * 9000);
  });

  const scopeHid = document.getElementById('actModelScope');
  const customWrap = document.getElementById('actCustomModelWrap');
  const cycleHid = document.getElementById('actCycleTypeHid');
  const payModeHid = document.getElementById('actPayModeHid');
  const prorataTog = document.getElementById('actProrataToggle');
  const prorataCardsWrap = document.getElementById('actProrataCardsWrap');
  const prorataModeHid = document.getElementById('actProrataModeHid');
  const dueModeHid = document.getElementById('actDueModeHid');
  const issueDayWrap = document.getElementById('actIssueDayWrap');
  const issueDayEl = document.getElementById('actIssueDayInput');
  const dueRelWrap = document.getElementById('actDueRelWrap');
  const dueFixWrap = document.getElementById('actDueFixWrap');
  const dueDayEl = document.getElementById('actDueDayInput');
  const dueAfterEl = document.getElementById('actDueDaysAfterInput');
  const isolirTimeEl = document.getElementById('actIsolirTimeInput');
  const dueSchedHint = document.getElementById('actDueScheduleHint');
  const defPayMethodSel = document.getElementById('actDefPayMethodSel');
  const psbDeferWrap = document.getElementById('actPsbDeferWrap');
  const psbDeferChk = document.getElementById('actPsbDeferChk');
  const psbTimingHint = document.getElementById('actPsbTimingHint');
  const ppnModeHid = document.getElementById('actPpnModeHid');
  const ppnRateWrap = document.getElementById('actPpnRateWrap');
  const ppnRateInp = document.getElementById('actPpnRateInput');
  const ppnBadge = document.getElementById('actPpnBadge');
  const paidMethodSel = document.getElementById('actPaidMethodSel');
  const paidCashAccSel = document.getElementById('actPaidCashAccSel');
  const policyRuleBadge = document.getElementById('actPolicyRuleBadge');

  const feePayoutHid = document.getElementById('actFeePayoutModeHid');
  const feePayoutMethodSel = document.getElementById('actFeePayoutMethodSel');
  const instantPayoutWrap = document.getElementById('actInstantPayoutWrap');
  const chkPsb = document.getElementById('actPsbFeeChk');
  const amtPsb = document.getElementById('actPsbFeeAmt');
  const bdgPsb = document.getElementById('actPsbFeeBadge');
  const chkBook = document.getElementById('actBookingFeeChk');
  const amtBook = document.getElementById('actBookingFeeAmt');
  const bdgBook = document.getElementById('actBookingFeeBadge');
  const empBookSel = document.getElementById('actBookingFeeEmpSel');
  const payBookSel = document.getElementById('actBookingFeePayoutSel');
  const chkTech = document.getElementById('actTechInstallFeeChk');
  const amtTech = document.getElementById('actTechInstallFeeAmt');
  const bdgTech = document.getElementById('actTechInstallFeeBadge');
  const empTechSel = document.getElementById('actTechInstallFeeEmpSel');
  const payTechSel = document.getElementById('actTechInstallFeePayoutSel');
  const actModeSel = document.getElementById('actModeSel');

  let _feeTimer = null;
  const prorataBox = document.getElementById('actProrataBox');
  const prorataHint = document.getElementById('actProrataHint');
  let _lastEffectivePayMethod = bp.effective_payment_method || gr.cycle_default_payment_method || 'gateway_qris';
  let _lastDueDate = bp.computed_first_due_date || '-';
  let _lastPreviewData = bp;
  const renderTimelineExplanation = (d, curActMode, psbDeferOn) => {
    const t1 = document.getElementById('bpTimelineStep1');
    const t2 = document.getElementById('bpTimelineStep2');
    const warn = document.getElementById('bpTimelineConflictNote');
    if (!t1 || !t2) return;
    const actDate = d.activation_date || new Date().toISOString().slice(0, 10);
    const due1 = d.computed_first_due_date || _lastDueDate || '-';
    const isolirT = d.effective_isolir_time || '23:59';
    const payMeth = d.effective_payment_method_label || formatPayMethodLabel(_lastEffectivePayMethod);
    const tot1 = fmtRp(d.total_amount || 0);
    const psbVal = Math.max(0, Number(d.psb_fee ?? (amtPsb ? amtPsb.value : 0)));
    const nextPer = d.next_routine_period || '-';
    const nextIss = d.next_routine_issue_date || '-';
    const nextDue = d.next_routine_due_date || '-';
    const nextEst = fmtRp(d.next_routine_amount_est || 0);

    if (curActMode === 'no_invoice') {
      if (psbDeferOn && psbVal > 0) {
        t1.innerHTML = `<b>① Tagihan Hari Ini (${esc(actDate)}):</b> <b style="color:var(--emerald);">Rp 0</b> (tidak ada tagihan awal saat pasang; Biaya PSB <b>${fmtRp(psbVal)}</b> ditunda).`;
        t2.innerHTML = `<b>② Penagihan Internet &amp; PSB (${esc(nextPer)}):</b> Terbit 1 invoice gabungan pada <b>${esc(nextIss)}</b> (Paket + PSB ≈ <b>${nextEst}</b>) • dibayar s/d JT <b>${esc(nextDue)}</b>.`;
      } else {
        t1.innerHTML = `<b>① Tagihan Hari Ini (${esc(actDate)}):</b> <b style="color:var(--emerald);">Rp 0</b> (pelanggan aktif tanpa tagihan awal).`;
        t2.innerHTML = isFree
          ? `<b>② Penagihan Internet Rutin:</b> Bebas tagihan bulanan selama status Pelanggan Gratis aktif.`
          : `<b>② Penagihan Internet Rutin (${esc(nextPer)}):</b> Terbit otomatis tgl <b>${esc(nextIss)}</b> (≈ <b>${nextEst}</b>/bln) • JT <b>${esc(nextDue)}</b>.`;
      }
      if (warn) warn.style.display = 'none';
      return;
    }

    if (curActMode === 'paid_now') {
      const mNow = paidMethodSel ? paidMethodSel.value : payMeth;
      t1.innerHTML = `<b>① Tagihan #1 (${tot1}):</b> Dibayar pelanggan <b>SEKARANG (${esc(actDate)})</b> ke perusahaan via <b>${esc(mNow)}</b> → langsung <b>LUNAS</b> hari ini &amp; masuk Buku Kas.`;
    } else if (curActMode === 'wait_payment') {
      t1.innerHTML = `<b>① Tagihan #1 (${tot1}):</b> Terbit <b>Hari Ini (${esc(actDate)})</b>. Internet <b>terisolir dulu</b> hingga pelanggan melunasi via <b>${esc(payMeth)}</b> (maks JT <b>${esc(due1)} ${esc(isolirT)} WIB</b>).`;
    } else {
      t1.innerHTML = `<b>① Tagihan #1 (${tot1}):</b> Terbit <b>Hari Ini (${esc(actDate)})</b> (internet langsung aktif), dibayar pelanggan ke perusahaan paling lambat <b>${esc(due1)} (${esc(isolirT)} WIB)</b> via <b>${esc(payMeth)}</b>.`;
    }

    if (d.merges_next_month && d.merged_next_period) {
      t2.innerHTML = `<b>② Penagihan Internet Rutin:</b> Periode <b>${esc(d.merged_next_period)}</b> <b>SUDAH TERMASUK</b> di Tagihan #1 ini. Tagihan rutin baru terbit lagi tgl <b>${esc(nextIss)}</b> (${esc(nextPer)} • tanpa PSB • JT <b>${esc(nextDue)}</b>).`;
    } else {
      t2.innerHTML = `<b>② Penagihan Internet Rutin (${esc(nextPer)}):</b> Terbit terpisah pada tgl <b>${esc(nextIss)}</b> untuk paket bulan <b>${esc(nextPer)}</b> (<b>± ${nextEst}</b>, <u>tanpa Biaya PSB lagi</u>) • JT <b>${esc(nextDue)}</b>.`;
    }

    if (warn) {
      if (d.same_due_warning && curActMode === 'post_bill') {
        warn.style.display = 'block';
        warn.innerHTML = `💡 <b>Biar Tidak Membingungkan Pelanggan:</b> Karena aktivasi dekat akhir bulan, Tagihan #1 (Prorata+PSB) &amp; Tagihan #2 (${esc(nextPer)}) sama-sama ber-JT <b>${esc(due1)}</b>. Jika ingin pelanggan cukup bayar <b>1 tagihan saja</b>: pilih <b>Kebijakan #2 (Lunas Saat Aktivasi)</b>, atau <b>Kebijakan #4 + Tagih PSB Siklus Berikutnya</b>, atau aktifkan mode Prorata <b>Gabung Pro-Rata + 1 Bulan Penuh Berikutnya</b>.`;
      } else {
        warn.style.display = 'none';
      }
    }
  };
  const syncPaidNowFromRule = (effMethod) => {
    const methodMap = {
      gateway_qris: ['QRIS', 'gateway'],
      gateway_va_bca: ['BCA Virtual Account', 'gateway'],
      gateway_va_mandiri: ['Mandiri Virtual Account', 'gateway'],
      gateway_va_bri: ['BRI Virtual Account', 'gateway'],
      gateway_va_bni: ['BNI Virtual Account', 'gateway'],
      gateway_ewallet: ['E-Wallet (DANA/OVO/ShopeePay)', 'gateway'],
      manual_transfer: ['Transfer Bank', 'bank'],
      collector_cash: ['Tunai Teknisi', 'cash'],
      auto_deposit: ['Tunai Teknisi', 'cash'],
    };
    const [mVal, accType] = methodMap[effMethod] || ['Tunai Teknisi', 'cash'];
    if (paidMethodSel && paidMethodSel.dataset.userPicked !== '1') {
      paidMethodSel.value = mVal;
    }
    if (paidCashAccSel && paidCashAccSel.dataset.userPicked !== '1') {
      const optMatch = Array.from(paidCashAccSel.options).find(o => o.getAttribute('data-type') === accType)
        || (accType === 'gateway' ? Array.from(paidCashAccSel.options).find(o => o.getAttribute('data-type') === 'bank') : null);
      if (optMatch) paidCashAccSel.value = optMatch.value;
    }
  };
  if (paidMethodSel) paidMethodSel.addEventListener('change', () => {
    paidMethodSel.dataset.userPicked = '1';
    if (actModeSel && actModeSel.value === 'paid_now') {
      renderTimelineExplanation(_lastPreviewData, 'paid_now', false);
    }
  });
  if (paidCashAccSel) paidCashAccSel.addEventListener('change', () => { paidCashAccSel.dataset.userPicked = '1'; });

  const syncModelAndFeeVisuals = () => {
    const isCustom = scopeHid && scopeHid.value === 'custom';
    const isAnniv = cycleHid && cycleHid.value === 'anniversary';
    const curPayMode = isCustom ? (payModeHid ? payModeHid.value : 'prepaid') : (gr.cycle_default_payment_mode === 'postpaid' ? 'postpaid' : 'prepaid');
    const curPayMeth = isCustom && defPayMethodSel && defPayMethodSel.value !== 'inherit'
      ? defPayMethodSel.value
      : (gr.cycle_default_payment_method || 'gateway_qris');
    _lastEffectivePayMethod = curPayMeth;

    if (customWrap) customWrap.style.display = isCustom ? 'block' : 'none';
    if (prorataTog) {
      if (isAnniv) {
        prorataTog.checked = false;
        prorataTog.disabled = true;
      } else {
        prorataTog.disabled = false;
      }
    }
    if (prorataBox) prorataBox.style.opacity = isAnniv ? '0.55' : '1';
    if (prorataHint) {
      prorataHint.textContent = isAnniv
        ? 'Otomatis nonaktif untuk siklus Anniversary (tarif penuh).'
        : `✓ Aktif untuk ${curPayMode === 'postpaid' ? 'Pasca Bayar' : 'Prabayar'} + Tanggal Serentak (bulan berikutnya normal).`;
    }
    if (prorataCardsWrap && prorataTog) prorataCardsWrap.style.display = (!isAnniv && prorataTog.checked) ? 'block' : 'none';
    if (issueDayWrap) issueDayWrap.style.display = isAnniv ? 'none' : 'inline-flex';
    if (dueRelWrap && dueModeHid) dueRelWrap.style.display = dueModeHid.value === 'relative_days' ? 'inline-flex' : 'none';
    if (dueFixWrap && dueModeHid) dueFixWrap.style.display = dueModeHid.value === 'fixed_day' ? 'inline-flex' : 'none';
    if (dueSchedHint) {
      const issD = Math.max(1, Math.min(28, Number(issueDayEl?.value || gr.cycle_issue_day || 1)));
      const dueD = Math.max(1, Math.min(31, Number(dueDayEl?.value || gr.cycle_due_day || 12)));
      const aftD = Math.max(1, Math.min(60, Number(dueAfterEl?.value || gr.cycle_due_days_after || 7)));
      const isoT = (isolirTimeEl?.value || gr.cycle_isolir_time || '23:59');
      const curDm = dueModeHid ? dueModeHid.value : 'fixed_day';
      if (isAnniv) {
        dueSchedHint.innerHTML = curDm === 'fixed_day'
          ? `📅 Siklus Anniversary: Invoice terbit otomatis tiap <b>Tgl Aktivasi</b>, jatuh tempo <b>Tgl ${dueD}</b> • Auto-Isolir <b>${esc(isoT)} WIB</b>.`
          : `📅 Siklus Anniversary: Invoice terbit otomatis tiap <b>Tgl Aktivasi</b>, jatuh tempo <b>H+${aftD} hari</b> • Auto-Isolir <b>${esc(isoT)} WIB</b>.`;
      } else {
        dueSchedHint.innerHTML = curDm === 'fixed_day'
          ? `📄 Invoice rutin terbit tiap <b>Tgl ${issD}</b> → Jatuh tempo <b>Tgl ${dueD}</b> ${dueD < issD ? '<span style="color:var(--gold);">(bulan berikutnya)</span>' : '(bulan yang sama)'} • Auto-Isolir <b>${esc(isoT)} WIB</b>.`
          : `📄 Invoice rutin terbit tiap <b>Tgl ${issD}</b> → Jatuh tempo <b>H+${aftD} hari</b> setelah terbit • Auto-Isolir <b>${esc(isoT)} WIB</b>.`;
      }
    }

    const curActMode = isFree ? 'no_invoice' : (actModeSel ? actModeSel.value : 'post_bill');
    const noInv = isFree || curActMode === 'no_invoice';
    const curPpnOn = !isFree && ppnModeHid && ppnModeHid.value === 'add_ppn';
    const curPpnRate = curPpnOn ? Math.max(0, Math.min(30, Number(ppnRateInp ? ppnRateInp.value : initPpnRate) || 0)) : 0;
    if (ppnRateWrap) ppnRateWrap.style.display = curPpnOn ? 'flex' : 'none';
    if (ppnBadge) {
      ppnBadge.textContent = isFree
        ? 'Gratis / Non-PPN'
        : (curPpnOn ? (curPpnRate > 0 ? `+PPN ${curPpnRate}%` : 'PPN 0%') : 'Tanpa PPN (0%)');
      ppnBadge.className = `badge ${(curPpnOn && curPpnRate > 0) ? 'badge-info' : 'badge-muted'}`;
    }
    document.querySelectorAll('.act-ppn-preset').forEach(btn => {
      const r = Number(btn.getAttribute('data-rate') || 0);
      const isMatch = curPpnOn && Number(ppnRateInp?.value || 0) === r;
      btn.style.borderColor = isMatch ? 'var(--accent)' : '';
      btn.style.color = isMatch ? 'var(--accent)' : '';
    });
    const bpTaxLblEl = document.getElementById('bpTaxLabel');
    if (bpTaxLblEl) {
      bpTaxLblEl.textContent = (curPpnOn && curPpnRate > 0 && !noInv) ? `PPN (${curPpnRate}%)` : 'PPN (0% — Tanpa PPN)';
    }
    const psbDeferOn = !isFree && curActMode === 'no_invoice' && !!(psbDeferChk && psbDeferChk.checked);
    if (psbDeferWrap && chkPsb) {
      psbDeferWrap.style.display = (!isFree && curActMode === 'no_invoice' && chkPsb.checked) ? 'flex' : 'none';
    }
    if (chkPsb && amtPsb && bdgPsb) {
      chkPsb.disabled = isFree;
      const on = !isFree && chkPsb.checked && (!noInv || psbDeferOn);
      amtPsb.readOnly = !(!isFree && chkPsb.checked);
      amtPsb.style.opacity = (!isFree && chkPsb.checked) ? '1' : '0.55';
      if (isFree || !chkPsb.checked) {
        bdgPsb.textContent = 'Gratis / Promo PSB';
        bdgPsb.className = 'badge badge-success';
      } else if (curActMode === 'no_invoice') {
        bdgPsb.textContent = psbDeferOn ? '🗓 Ditagih Siklus Berikutnya' : 'Nonaktif (Tanpa Inv Awal)';
        bdgPsb.className = 'badge ' + (psbDeferOn ? 'badge-gold' : 'badge-muted');
      } else if (curActMode === 'paid_now') {
        bdgPsb.textContent = '💸 Dilunasi Saat Aktivasi';
        bdgPsb.className = 'badge badge-success';
      } else if (curActMode === 'wait_payment') {
        bdgPsb.textContent = '🔒 Wajib Lunas Sebelum Aktif';
        bdgPsb.className = 'badge badge-warning';
      } else {
        bdgPsb.textContent = '🕒 Bayar Setelah Aktivasi (Invoice Awal)';
        bdgPsb.className = 'badge badge-info';
      }
      const ppnTagTxt = (curPpnOn && curPpnRate > 0) ? `(+PPN ${curPpnRate}%)` : '(Tanpa PPN)';
      if (psbTimingHint) {
        psbTimingHint.textContent = curActMode === 'paid_now'
          ? `Ditagihkan dan langsung dilunasi saat aktivasi ${ppnTagTxt}.`
          : (curActMode === 'no_invoice'
            ? (psbDeferOn ? `Pelanggan langsung aktif; Biaya PSB masuk otomatis ke invoice siklus rutin berikutnya ${ppnTagTxt}.` : 'Tidak ada invoice awal hari ini.')
            : (curActMode === 'wait_payment'
              ? `Masuk Invoice Awal ${ppnTagTxt} — koneksi terisolir hingga pelanggan melunasi.`
              : `Pelanggan langsung aktif; Biaya PSB masuk Invoice Awal & dibayar setelah aktivasi s/d JT ${_lastDueDate} ${ppnTagTxt}.`));
      }
    }
    if (actModeSel) {
      const opt1 = actModeSel.querySelector('option[value="post_bill"]');
      const opt3 = actModeSel.querySelector('option[value="wait_payment"]');
      const payLbl = formatPayMethodLabel(curPayMeth);
      if (opt1) opt1.textContent = `1. Aktifkan Sekarang + Biaya PSB & Tagihan Bayar Setelah Aktivasi (JT ${_lastDueDate} • ${payLbl})`;
      if (opt3) opt3.textContent = `3. Walled-Garden ${curPayMode === 'postpaid' ? 'Pasca Bayar' : 'Prabayar'} (Terisolir hingga Tagihan Lunas → Auto Un-Isolir)`;
    }
    if (policyRuleBadge) {
      const mTxt = curPayMode === 'postpaid' ? 'Pasca Bayar' : 'Prabayar';
      const pTxt = curActMode === 'paid_now' ? 'Lunas Saat Aktivasi' : (curActMode === 'wait_payment' ? 'Bayar Dulu Baru Aktif' : (curActMode === 'no_invoice' ? (psbDeferOn ? 'PSB Siklus Berikutnya' : 'Tanpa Tagihan Awal') : 'Bayar Setelah Aktivasi'));
      policyRuleBadge.textContent = `${mTxt} • ${pTxt}`;
    }
    syncPaidNowFromRule(curPayMeth);
    const bookMode = 'instant';
    const techMode = 'instant';
    if (chkBook && amtBook && bdgBook && empBookSel) {
      const on = chkBook.checked;
      amtBook.readOnly = !on;
      amtBook.style.opacity = on ? '1' : '0.55';
      empBookSel.disabled = !on;
      empBookSel.style.opacity = on ? '1' : '0.55';
      bdgBook.textContent = on ? 'Cair Aktif' : 'Tidak Ada';
      bdgBook.className = 'badge ' + (on ? 'badge-warning' : 'badge-muted');
    }
    if (chkTech && amtTech && bdgTech && empTechSel) {
      const on = chkTech.checked;
      amtTech.readOnly = !on;
      amtTech.style.opacity = on ? '1' : '0.55';
      empTechSel.disabled = !on;
      empTechSel.style.opacity = on ? '1' : '0.55';
      bdgTech.textContent = on ? 'Cair Aktif' : 'Tidak Ada';
      bdgTech.className = 'badge ' + (on ? 'badge-warning' : 'badge-muted');
    }
    const bookVal = chkBook && chkBook.checked && amtBook ? Math.max(0, Number(amtBook.value || 0)) : 0;
    const techVal = chkTech && chkTech.checked && amtTech ? Math.max(0, Number(amtTech.value || 0)) : 0;
    const instantVal = bookVal + techVal;
    const anyInstant = (chkBook && chkBook.checked) || (chkTech && chkTech.checked);
    if (instantPayoutWrap) instantPayoutWrap.style.display = anyInstant ? 'block' : 'none';

    const empTot = bookVal + techVal;
    const empNote = document.getElementById('bpEmpFeeNote');
    const empLbl = document.getElementById('bpEmpFeeLabel');
    const empTotEl = document.getElementById('bpEmpFeeTot');
    if (empNote && empTotEl && empLbl) {
      empNote.style.display = empTot > 0 ? 'flex' : 'none';
      empLbl.textContent = `💼 Fee Karyawan (TIDAK ditagihkan) • 💸 Cair Aktif ${fmtRp(instantVal)}`;
      empTotEl.textContent = fmtRp(empTot);
    }
    if (actModeSel) {
      document.getElementById('actPaidNowFields').style.display = actModeSel.value === 'paid_now' ? 'block' : 'none';
    }
  };

  const refreshBillingPreview = async () => {
    syncModelAndFeeVisuals();
    const curActMode = isFree ? 'no_invoice' : (actModeSel ? actModeSel.value : 'post_bill');
    const noInv = isFree || curActMode === 'no_invoice';
    const psbDeferOn = !isFree && curActMode === 'no_invoice' && !!(psbDeferChk && psbDeferChk.checked) && !!(chkPsb && chkPsb.checked);
    const uniqueRowEl = document.getElementById('bpUniqueRow');
    const payMethTxtEl = document.getElementById('bpPayMethodTxt');
    const schedTxtEl = document.getElementById('bpScheduleTxt');
    if (payMethTxtEl) payMethTxtEl.textContent = formatPayMethodLabel(_lastEffectivePayMethod);
    if (schedTxtEl) schedTxtEl.textContent = `Siklus Rutin: Tgl ${gr.cycle_issue_day || 1} Tiap Bln`;
    const pkgLblEl = document.getElementById('bpPkgLabel');
    const isCustom = scopeHid && scopeHid.value === 'custom';
    const curPpnMode = !isFree && ppnModeHid ? ppnModeHid.value : 'no_ppn';
    const curPpnRate = curPpnMode === 'add_ppn' ? Math.max(0, Math.min(30, Number(ppnRateInp ? ppnRateInp.value : initPpnRate) || 0)) : 0;
    try {
      const params = {
        id: b.id,
        invoice_model_scope: isCustom ? 'custom' : 'inherit',
        psb_fee_enabled: chkPsb && chkPsb.checked ? '1' : '0',
        psb_fee: amtPsb ? Math.max(0, Number(amtPsb.value || 0)) : 0,
        psb_defer_to_cycle: psbDeferOn ? '1' : '0',
        ppn_mode: curPpnMode,
        ppn_enabled: curPpnMode === 'add_ppn' ? '1' : '0',
        ppn_rate: curPpnRate,
        booking_fee_enabled: chkBook && chkBook.checked ? '1' : '0',
        booking_fee: amtBook ? Math.max(0, Number(amtBook.value || 0)) : 0,
        booking_fee_employee_id: empBookSel ? empBookSel.value : '',
        booking_fee_payout_mode: 'instant',
        tech_install_fee_enabled: chkTech && chkTech.checked ? '1' : '0',
        tech_install_fee: amtTech ? Math.max(0, Number(amtTech.value || 0)) : 0,
        tech_install_fee_employee_id: empTechSel ? empTechSel.value : '',
        tech_install_fee_payout_mode: 'instant',
        fee_payout_method: feePayoutMethodSel ? feePayoutMethodSel.value : 'Transfer Bank',
      };
      if (isCustom) {
        params.billing_cycle_type = cycleHid ? cycleHid.value : 'fixed_date';
        params.payment_mode = payModeHid ? payModeHid.value : 'prepaid';
        params.prorata_enabled = prorataTog && prorataTog.checked ? '1' : '0';
        params.prorata_mode = prorataTog && prorataTog.checked ? (prorataModeHid ? prorataModeHid.value : 'daily_exact') : 'full_no_prorata';
        params.due_mode = dueModeHid ? dueModeHid.value : 'fixed_day';
        params.invoice_issue_day = issueDayEl ? Math.max(1, Math.min(28, Number(issueDayEl.value || 1))) : 1;
        params.billing_day = dueDayEl ? Math.max(1, Math.min(31, Number(dueDayEl.value || 12))) : 12;
        params.due_days_after = dueAfterEl ? Math.max(1, Math.min(60, Number(dueAfterEl.value || 7))) : 7;
        params.isolir_time = isolirTimeEl ? (isolirTimeEl.value || '23:59') : '23:59';
        params.default_payment_method = defPayMethodSel ? defPayMethodSel.value : 'inherit';
      }
      const pRes = await api('booking_billing_preview', { params });
      const d = pRes.data;
      _lastPreviewData = d;
      _lastDueDate = d.computed_first_due_date || '-';
      _lastEffectivePayMethod = d.effective_payment_method || _lastEffectivePayMethod;
      if (payMethTxtEl) payMethTxtEl.textContent = d.effective_payment_method_label || formatPayMethodLabel(_lastEffectivePayMethod);
      if (schedTxtEl) schedTxtEl.textContent = d.effective_cycle_type === 'anniversary' ? 'Siklus: Ikut Tgl Aktivasi' : `Siklus Rutin: Tgl ${d.effective_issue_day || gr.cycle_issue_day || 1} Tiap Bln`;
      if (noInv) {
        document.getElementById('bpProrataTitle').textContent = psbDeferOn
          ? 'Kalkulasi Tagihan Awal (Biaya PSB Ditagih di Siklus Rutin Berikutnya)'
          : 'Kalkulasi Tagihan Awal Pelanggan (Tanpa Invoice Awal)';
        document.getElementById('bpModelSummary').textContent = psbDeferOn ? 'PSB Masuk Siklus Berikutnya' : 'Gratis / Tanpa Invoice';
        if (pkgLblEl) pkgLblEl.textContent = 'Internet (Tanpa Invoice Awal Hari Ini)';
        document.getElementById('bpPkgSub').textContent = fmtRp(0);
        document.getElementById('bpPsb').textContent = psbDeferOn ? `${fmtRp(amtPsb ? amtPsb.value : 0)} (Di Siklus ${(d.next_routine_period || 'Berikutnya')})` : fmtRp(0);
        document.getElementById('bpTax').textContent = fmtRp(0);
        if (uniqueRowEl) uniqueRowEl.style.display = 'none';
        document.getElementById('bpTot').textContent = fmtRp(0);
        renderTimelineExplanation(d, curActMode, psbDeferOn);
        syncModelAndFeeVisuals();
        return;
      }
      const mLbl = `${d.effective_cycle_type === 'anniversary' ? 'Anniversary' : 'Kalender'} • ${d.effective_payment_mode === 'postpaid' ? 'Pasca Bayar' : 'Prabayar'} • JT: ${_lastDueDate} (${d.effective_isolir_time || '23:59'} WIB)`;
      document.getElementById('bpProrataTitle').textContent = `Kalkulasi Tagihan Awal Pelanggan (${d.prorata_note || '-'})`;
      document.getElementById('bpModelSummary').textContent = mLbl;
      if (pkgLblEl) pkgLblEl.textContent = `Internet (${d.period_coverage_label || 'Periode Berjalan'})`;
      document.getElementById('bpPkgSub').textContent = fmtRp(d.package_subtotal || 0);
      document.getElementById('bpPsb').textContent = fmtRp(d.psb_fee ?? d.installation_fee ?? 0);
      document.getElementById('bpTax').textContent = fmtRp(d.tax_amount || 0);
      if (uniqueRowEl) uniqueRowEl.style.display = (d.has_unique_code && curActMode !== 'paid_now') ? 'flex' : 'none';
      document.getElementById('bpTot').textContent = fmtRp(d.total_amount || 0);
      renderTimelineExplanation(d, curActMode, false);
      syncModelAndFeeVisuals();
    } catch (err) { toast(err.message, 'error'); }
  };

  const schedulePreviewRefresh = () => {
    if (_feeTimer) clearTimeout(_feeTimer);
    _feeTimer = setTimeout(refreshBillingPreview, 180);
  };

  const bindActCards = (boxId, hidEl, onPick = null) => {
    const box = document.getElementById(boxId);
    if (!box || !hidEl) return;
    box.querySelectorAll('.inv-radio-card[data-val]').forEach(btn => {
      btn.addEventListener('click', () => {
        box.querySelectorAll('.inv-radio-card').forEach(x => x.classList.remove('active'));
        btn.classList.add('active');
        hidEl.value = btn.getAttribute('data-val') || '';
        if (onPick) onPick(hidEl.value);
        refreshBillingPreview();
      });
    });
  };

  bindActCards('actModelScopeCards', scopeHid);
  bindActCards('actCycleCards', cycleHid, (val) => {
    if (prorataTog) {
      prorataTog.checked = val !== 'anniversary' && !!gr.cycle_prorata_enabled;
    }
  });
  bindActCards('actPayModeCards', payModeHid);
  bindActCards('actProrataCards', prorataModeHid);
  bindActCards('actDueModeCards', dueModeHid);
  bindActCards('actPpnCards', ppnModeHid);
  document.querySelectorAll('.act-ppn-preset').forEach(btn => {
    btn.addEventListener('click', () => {
      if (isFree) return;
      if (ppnModeHid) ppnModeHid.value = 'add_ppn';
      const box = document.getElementById('actPpnCards');
      if (box) {
        box.querySelectorAll('.inv-radio-card').forEach(x => x.classList.toggle('active', x.getAttribute('data-val') === 'add_ppn'));
      }
      if (ppnRateInp) ppnRateInp.value = btn.getAttribute('data-rate') || '11';
      refreshBillingPreview();
    });
  });
  if (ppnRateInp) {
    ppnRateInp.addEventListener('input', () => {
      syncModelAndFeeVisuals();
      schedulePreviewRefresh();
    });
  }
  bindActCards('actFeePayoutCards', feePayoutHid, (val) => {
    if (payBookSel) payBookSel.value = val;
    if (payTechSel) payTechSel.value = val;
  });
  const syncTopPayoutCards = () => {
    const box = document.getElementById('actFeePayoutCards');
    if (!box) return;
    const bm = payBookSel ? payBookSel.value : 'payroll';
    const tm = payTechSel ? payTechSel.value : 'payroll';
    const activeMode = (bm === tm) ? bm : '';
    box.querySelectorAll('.inv-radio-card[data-val]').forEach(btn => {
      btn.classList.toggle('active', activeMode !== '' && btn.getAttribute('data-val') === activeMode);
    });
    syncModelAndFeeVisuals();
  };
  if (payBookSel) payBookSel.addEventListener('change', syncTopPayoutCards);
  if (payTechSel) payTechSel.addEventListener('change', syncTopPayoutCards);

  if (prorataTog) prorataTog.addEventListener('change', refreshBillingPreview);
  if (defPayMethodSel) defPayMethodSel.addEventListener('change', refreshBillingPreview);
  if (psbDeferChk) psbDeferChk.addEventListener('change', refreshBillingPreview);
  [issueDayEl, dueDayEl, dueAfterEl, isolirTimeEl].forEach(el => {
    if (el) el.addEventListener('input', () => {
      syncModelAndFeeVisuals();
      schedulePreviewRefresh();
    });
  });

  if (chkPsb) {
    chkPsb.addEventListener('change', () => {
      if (chkPsb.checked && amtPsb && Number(amtPsb.value || 0) <= 0) {
        amtPsb.value = amtPsb.getAttribute('data-suggested') || '250000';
      }
      refreshBillingPreview();
    });
  }
  if (chkBook) {
    chkBook.addEventListener('change', () => {
      if (chkBook.checked && amtBook && Number(amtBook.value || 0) <= 0) {
        amtBook.value = amtBook.getAttribute('data-suggested') || '100000';
      }
      syncModelAndFeeVisuals();
    });
  }
  if (chkTech) {
    chkTech.addEventListener('change', () => {
      if (chkTech.checked && amtTech && Number(amtTech.value || 0) <= 0) {
        amtTech.value = amtTech.getAttribute('data-suggested') || '100000';
      }
      syncModelAndFeeVisuals();
    });
  }
  if (amtPsb) amtPsb.addEventListener('input', schedulePreviewRefresh);
  if (amtBook) amtBook.addEventListener('input', syncModelAndFeeVisuals);
  if (amtTech) amtTech.addEventListener('input', syncModelAndFeeVisuals);
  if (actModeSel) actModeSel.addEventListener('change', refreshBillingPreview);
  refreshBillingPreview();

  let _submitting = false;
  document.getElementById('bookingActivateForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    if (_submitting) return;
    await checkCredsLive();
    if (!_credsValid) {
      toast('Perbaiki Username atau IP Static yang bertabrakan/tidak valid sebelum aktivasi.', 'error');
      return;
    }
    if (chkPsb && chkPsb.checked && amtPsb && Number(amtPsb.value) < 0) {
      toast('Nominal Biaya PSB tidak boleh negatif.', 'error');
      return;
    }
    if (chkBook && chkBook.checked) {
      if (amtBook && Number(amtBook.value) < 0) {
        toast('Nominal Fee Booking karyawan tidak boleh negatif.', 'error');
        return;
      }
      if (Number(amtBook ? amtBook.value : 0) > 0 && (!empBookSel || !empBookSel.value)) {
        toast('Pilih karyawan penerima Fee Booking terlebih dahulu.', 'error');
        return;
      }
    }
    if (chkTech && chkTech.checked) {
      if (amtTech && Number(amtTech.value) < 0) {
        toast('Nominal Fee Instalasi teknisi tidak boleh negatif.', 'error');
        return;
      }
      if (Number(amtTech ? amtTech.value : 0) > 0 && (!empTechSel || !empTechSel.value)) {
        toast('Pilih teknisi/karyawan penerima Fee Instalasi terlebih dahulu.', 'error');
        return;
      }
    }
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    const snOn = b.ont_serial_enabled === undefined || b.ont_serial_enabled === null || Number(b.ont_serial_enabled) === 1;
    const macOn = b.mac_address_enabled === undefined || b.mac_address_enabled === null || Number(b.mac_address_enabled) === 1;
    body.ont_serial_enabled = snOn ? 1 : 0;
    body.mac_address_enabled = macOn ? 1 : 0;
    if (!snOn) body.ont_serial = '';
    if (!macOn) body.mac_address = '';
    body.notify_wa = fd.get('notify_wa') ? 1 : 0;
    body.bonus_hotspot_enabled = chkBonusHs && chkBonusHs.checked ? 1 : 0;
    body.bonus_hotspot_username = (chkBonusHs && chkBonusHs.checked && inpBonusUser) ? inpBonusUser.value.trim() : '';
    body.bonus_hotspot_password = (chkBonusHs && chkBonusHs.checked && inpBonusPass) ? inpBonusPass.value.trim() : '';
    body.bonus_hotspot_package_id = (chkBonusHs && chkBonusHs.checked && selBonusPkg && selBonusPkg.value) ? Number(selBonusPkg.value) : null;
    body.psb_fee_enabled = chkPsb && chkPsb.checked ? 1 : 0;
    body.psb_fee = amtPsb ? Math.max(0, Number(amtPsb.value || 0)) : 0;
    body.psb_defer_to_cycle = (psbDeferChk && psbDeferChk.checked && body.activation_mode === 'no_invoice') ? 1 : 0;
    const chosenPpnMode = (!isFree && ppnModeHid && ppnModeHid.value === 'add_ppn') ? 'add_ppn' : 'no_ppn';
    const chosenPpnRate = chosenPpnMode === 'add_ppn' ? Number(ppnRateInp ? ppnRateInp.value : initPpnRate) : 0;
    if (chosenPpnMode === 'add_ppn' && (Number.isNaN(chosenPpnRate) || chosenPpnRate < 0 || chosenPpnRate > 30)) {
      toast('Tarif PPN harus antara 0% sampai 30%.', 'error');
      return;
    }
    body.ppn_mode = chosenPpnMode;
    body.ppn_enabled = chosenPpnMode === 'add_ppn' ? 1 : 0;
    body.ppn_rate = chosenPpnRate;
    body.booking_fee_enabled = chkBook && chkBook.checked ? 1 : 0;
    body.booking_fee = amtBook ? Math.max(0, Number(amtBook.value || 0)) : 0;
    body.booking_fee_employee_id = empBookSel && empBookSel.value ? Number(empBookSel.value) : null;
    body.booking_fee_payout_mode = 'instant';
    body.tech_install_fee_enabled = chkTech && chkTech.checked ? 1 : 0;
    body.tech_install_fee = amtTech ? Math.max(0, Number(amtTech.value || 0)) : 0;
    body.tech_install_fee_employee_id = empTechSel && empTechSel.value ? Number(empTechSel.value) : null;
    body.tech_install_fee_payout_mode = 'instant';
    body.fee_payout_method = feePayoutMethodSel ? feePayoutMethodSel.value : 'Transfer Bank';
    body.invoice_model_scope = scopeHid ? scopeHid.value : 'inherit';
    if (body.invoice_model_scope === 'custom') {
      body.prorata_enabled = prorataTog && prorataTog.checked ? 1 : 0;
      body.prorata_mode = prorataTog && prorataTog.checked ? (prorataModeHid ? prorataModeHid.value : 'daily_exact') : 'full_no_prorata';
    } else {
      body.prorata_mode = 'inherit';
    }
    if (isFree) body.activation_mode = 'no_invoice';
    const btn = document.getElementById('btnActSubmit');
    _submitting = true;
    if (btn) { btn.disabled = true; btn.textContent = '⏳ Memproses Provisioning...'; }
    try {
      const res = await api('booking_activate', { method: 'POST', body });
      const d = res.data;
      await App.prefetchReferenceData();
      toast(res.message, 'success');
      refreshCurrentBookingView();
      const im = d.invoice_model || {};
      const empIncs = d.employee_incentives || [];
      openModal('🎉 Aktivasi Layanan Berhasil!', `
        <div style="text-align:center;padding:8px 0 14px;">
          <div style="font-size:36px;margin-bottom:6px;">✅</div>
          <div style="font-size:17px;font-weight:800;">Pelanggan <span class="mono" style="color:var(--accent);">${esc(d.customer_code)}</span> Telah Teraktivasi!</div>
          <div class="text-secondary" style="font-size:13px;margin-top:4px;">Status: <b>${esc(d.customer_status)}</b> • EXRadius &amp; MikroTik tersinkronisasi</div>
        </div>
        <div class="card" style="padding:12px 14px;background:var(--bg-elevated);margin-bottom:14px;font-size:12.5px;">
          <div>${(d.service_type === 'hotspot' || isHotspot) ? 'Username Hotspot' : 'Username PPPoE'}: <code class="mono">${esc(d.pppoe_username)}</code> &nbsp;•&nbsp; Password: <code class="mono">${esc(d.pppoe_password)}</code></div>
          <div>PIN Portal Pelanggan: <code class="mono">${esc(d.portal_pin)}</code></div>
          ${Number(d.bonus_hotspot_enabled) === 1 && d.bonus_hotspot_username ? `<div style="margin-top:4px;color:var(--emerald);">🎁 Bonus 1 User Hotspot: <code class="mono">${esc(d.bonus_hotspot_username)}</code> / <code class="mono">${esc(d.bonus_hotspot_password)}</code> <span class="badge badge-info" style="font-size:9.5px;padding:1px 6px;">Isolir Ikut Paket Utama</span></div>` : ''}
          ${im.cycle_type ? `<div style="margin-top:4px;">Model Invoice: <b>${esc(im.cycle_type === 'anniversary' ? 'Sesuai Tanggal Aktivasi' : 'Tanggal Serentak (Kalender)')} • ${esc(im.payment_mode === 'postpaid' ? 'Pasca Bayar' : 'Prabayar')}</b>${im.default_payment_method_label ? ` • 💳 <b>${esc(im.default_payment_method_label)}</b>` : ''}</div>` : ''}
          ${Number(d.psb_fee || d.installation_fee || 0) > 0 ? `<div style="margin-top:4px;">Biaya PSB Pelanggan: <b class="mono">${fmtRp(d.psb_fee || d.installation_fee || 0)}</b> ${d.psb_defer_to_cycle ? '<span class="badge badge-gold">Ditagih Siklus Berikutnya</span>' : ''}</div>` : '<div style="margin-top:4px;">Biaya PSB Pelanggan: <b style="color:var(--emerald);">Gratis / Promo (Rp 0)</b></div>'}
          ${d.first_invoice_no ? `<div style="margin-top:6px;">Invoice Awal: <b class="mono">${esc(d.first_invoice_no)}</b> (${fmtRp(d.first_invoice_total)} • JT ${esc(d.first_invoice_due_date || '-')})</div>` : ''}
          <div style="margin-top:4px;">Pajak PPN: ${Number(d.ppn_enabled) === 1 && Number(d.ppn_rate || 0) > 0 ? `<span class="badge badge-info">PPN ${esc(d.ppn_rate)}%</span> (${fmtRp(d.first_invoice_tax || 0)})` : '<span class="badge badge-muted">Tanpa PPN (0%)</span>'}</div>
          ${empIncs.length ? `<div style="margin-top:6px;padding-top:6px;border-top:1px dashed var(--border);display:flex;flex-direction:column;gap:3px;">
            ${empIncs.map(x => x.payout_mode === 'instant'
              ? `<div style="color:var(--gold);">💸 <b>Cair Saat Aktif</b> (${esc(x.payout_method || 'Kas')} • ${esc(x.expense_no || '')}): <b>${esc(x.category)}</b> — ${esc(x.employee_name)} (${fmtRp(x.amount)})</div>`
              : `<div style="color:var(--emerald);">🗓 <b>Gabung Gaji (Payroll)</b>: <b>${esc(x.category)}</b> — ${esc(x.employee_name)} (${fmtRp(x.amount)})</div>`
            ).join('')}
          </div>` : ''}
        </div>
        <div style="display:flex;gap:8px;justify-content:center;flex-wrap:wrap;">
          <a class="btn btn-primary btn-sm" href="print.php?type=bast&booking_id=${b.id}" target="_blank">🖨 Cetak BAST Aktivasi</a>
          ${d.first_invoice_id ? `<a class="btn btn-ghost btn-sm" href="print.php?type=invoice&invoice_id=${d.first_invoice_id}" target="_blank">🧾 Cetak Invoice Awal</a>` : ''}
          <button class="btn btn-ghost btn-sm" onclick="App.closeModal();Views.openCustomerDrawer(${d.customer_id})">👤 Profil Pelanggan</button>
          <button class="btn btn-emerald btn-sm" onclick="App.closeModal();App.navigate('bookings')">Selesai</button>
        </div>
      `, 560);
    } catch (err) {
      toast(err.message, 'error');
      _submitting = false;
      if (btn) { btn.disabled = false; btn.textContent = '⚡ Eksekusi Aktivasi & Sync EXRadius'; }
    }
  });
}

async function cancelBookingPrompt(id, code) {
  const reason = prompt(`Masukkan alasan pembatalan booking ${code} (reservasi port ODP akan dilepas otomatis):`, 'Pelanggan membatalkan pemasangan');
  if (reason === null) return;
  try {
    const res = await api('booking_cancel', { method: 'POST', body: { id, reason } });
    closeDrawer();
    await App.prefetchReferenceData();
    toast(res.message, 'warning');
    refreshCurrentBookingView();
  } catch (err) { toast(err.message, 'error'); }
}

async function reopenBookingAction(id) {
  try {
    const res = await api('booking_reopen', { method: 'POST', body: { id } });
    closeDrawer();
    toast(res.message, 'success');
    refreshCurrentBookingView();
  } catch (err) { toast(err.message, 'error'); }
}

export const exportsMap = {
  bookings,
  bookings_all,
  bookings_booked,
  bookings_scheduled,
  bookings_installing,
  bookings_ready,
  bookings_activated,
  bookings_cancelled,
  copyBookingPortalLink,
  setBookingViewMode,
  setBookingStageFilter,
  setReadySubTab,
  applyBookingFilters,
  toggleBookingFiltersPanel,
  toggleBookingSlaFilter,
  clearSingleBookingFilter,
  resetBookingFilters,
  openBookingDrawer,
  selectOdpPortBtn,
  openBookingModal,
  openBookingScheduleModal,
  startBookingInstall,
  openBookingCompleteModal,
  openBookingActivateModal,
  cancelBookingPrompt,
  reopenBookingAction,
};
