/**
 * VizBill â€” Hub Master Data Referensi (Wilayah/Area, Tipe ONT/CPE, POP, Paket, Karyawan, Perangkat & Akses)
 */
import { api, fmtRp, esc, escJs, statusBadge, toast, openModal, closeModal, state } from './shared.js?v=10.69';

let _mdTab = 'areas';
let _mdSearch = '';
let _mdPopFilter = 'all';
let _mdDataCache = null;

const VENDOR_BADGE = {
  ZTE: 'badge-info',
  Huawei: 'badge-success',
  FiberHome: 'badge-purple',
  MikroTik: 'badge-warning',
  'TP-Link': 'badge-gold',
};

async function master_data(el, forcedTab = null) {
  if (forcedTab) _mdTab = forcedTab;
  const res = await api('master_overview');
  const d = res.data || {};
  _mdDataCache = d;
  if (Array.isArray(d.pops) && (!Array.isArray(state.cache.pops) || !state.cache.pops.length)) {
    state.cache.pops = d.pops;
  }
  if (Array.isArray(d.packages) && (!Array.isArray(state.cache.packages) || !state.cache.packages.length)) {
    state.cache.packages = d.packages;
  }
  if (Array.isArray(d.employees)) window._payrollEmpCache = d.employees;
  if (Array.isArray(d.positions)) window._payrollPosCache = d.positions;

  const s = d.summary || {};
  const q = _mdSearch.trim().toLowerCase();
  const pops = d.pops || [];

  const tabBtn = (id, label, count) => `
    <button type="button" class="btn ${_mdTab === id ? 'btn-primary' : 'btn-ghost'} btn-sm" onclick="Views.switchMasterTab('${id}')">
      ${label} <span class="badge ${_mdTab === id ? 'badge-muted' : 'badge-muted'}" style="margin-left:4px;font-size:10px;padding:1px 6px;">${count}</span>
    </button>
  `;

  let bodyHtml = '';

  if (_mdTab === 'areas') {
    const rows = (d.areas || []).filter(a => {
      if (_mdPopFilter !== 'all' && String(a.pop_id || '') !== String(_mdPopFilter)) return false;
      if (q) {
        const hay = `${a.code} ${a.name} ${a.village || ''} ${a.district || ''} ${a.pop_code || ''} ${a.notes || ''}`.toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });

    bodyHtml = `
      <div class="toolbar" style="margin-bottom:12px;">
        <div class="toolbar-group">
          <input id="mdSearchInp" class="input" style="width:230px;" placeholder="ðŸ” Cari kode / wilayah / desa..." value="${esc(_mdSearch)}">
          <select id="mdPopSel" class="input" style="width:190px;" onchange="Views.applyMasterFilters()">
            <option value="all" ${_mdPopFilter === 'all' ? 'selected' : ''}>Semua POP Induk</option>
            ${pops.map(p => `<option value="${p.id}" ${String(_mdPopFilter) === String(p.id) ? 'selected' : ''}>${esc(p.code)} â€” ${esc(p.city)}</option>`).join('')}
          </select>
        </div>
        <button type="button" class="btn btn-primary btn-sm" onclick="Views.openMasterAreaModal()">+ Tambah Wilayah / Area</button>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Kode</th>
              <th>Nama Wilayah / Area</th>
              <th>Desa &amp; Kecamatan</th>
              <th>POP Induk</th>
              <th>Pemakaian</th>
              <th>Status</th>
              <th class="text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            ${rows.length ? rows.map(a => `
              <tr style="${Number(a.is_active) === 1 ? '' : 'opacity:0.6;'}">
                <td class="mono" style="font-weight:700;color:var(--accent);">${esc(a.code)}</td>
                <td>
                  <div style="font-weight:700;">${esc(a.name)}</div>
                  ${a.notes ? `<div class="text-muted" style="font-size:11px;">${esc(a.notes)}</div>` : ''}
                </td>
                <td>${esc(a.village || '-')} ${a.district ? `<span class="text-muted">â€¢ Kec. ${esc(a.district)}</span>` : ''}</td>
                <td>${a.pop_code ? `<span class="badge badge-info mono">${esc(a.pop_code)}</span>` : '<span class="text-muted">Semua POP</span>'}</td>
                <td class="mono" style="font-size:12px;"><b>${a.customer_count || 0}</b> Plg â€¢ <b>${a.odp_count || 0}</b> ODP</td>
                <td><span class="badge ${Number(a.is_active) === 1 ? 'badge-success' : 'badge-muted'}">${Number(a.is_active) === 1 ? 'Aktif' : 'Nonaktif'}</span></td>
                <td class="text-right" style="white-space:nowrap;">
                  <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openMasterAreaModalById(${a.id})">Edit</button>
                  <button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteMasterArea(${a.id}, '${escJs(a.name)}')">Hapus</button>
                </td>
              </tr>
            `).join('') : '<tr><td colspan="7" class="text-center text-muted" style="padding:32px;">Belum ada wilayah yang sesuai filter.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;
  } else if (_mdTab === 'ont') {
    const rows = (d.ont_models || []).filter(m => {
      if (!q) return true;
      return `${m.vendor} ${m.model_name} ${m.category} ${m.sn_prefix}`.toLowerCase().includes(q);
    });
    bodyHtml = `
      <div class="toolbar" style="margin-bottom:12px;">
        <div class="toolbar-group">
          <input id="mdSearchInp" class="input" style="width:240px;" placeholder="ðŸ” Cari vendor / model ONT..." value="${esc(_mdSearch)}">
        </div>
        <button type="button" class="btn btn-primary btn-sm" onclick="Views.openMasterOntModal()">+ Tambah Tipe ONT / CPE</button>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Vendor</th>
              <th>Nama / Tipe Model ONT</th>
              <th>Kategori</th>
              <th>Prefix SN</th>
              <th>Terpasang</th>
              <th>Status</th>
              <th class="text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            ${rows.length ? rows.map(m => `
              <tr style="${Number(m.is_active) === 1 ? '' : 'opacity:0.6;'}">
                <td><span class="badge ${VENDOR_BADGE[m.vendor] || 'badge-muted'}">${esc(m.vendor)}</span></td>
                <td style="font-weight:700;">${esc(m.model_name)}</td>
                <td>${esc(m.category || 'ONT GPON')}</td>
                <td class="mono">${esc(m.sn_prefix || '-')}</td>
                <td class="mono"><b>${m.deployed_count || 0}</b> unit</td>
                <td><span class="badge ${Number(m.is_active) === 1 ? 'badge-success' : 'badge-muted'}">${Number(m.is_active) === 1 ? 'Aktif' : 'Nonaktif'}</span></td>
                <td class="text-right" style="white-space:nowrap;">
                  <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openMasterOntModalById(${m.id})">Edit</button>
                  <button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteMasterOnt(${m.id}, '${escJs(m.model_name)}')">Hapus</button>
                </td>
              </tr>
            `).join('') : '<tr><td colspan="7" class="text-center text-muted" style="padding:32px;">Belum ada model ONT yang cocok.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;
  } else if (_mdTab === 'pops') {
    bodyHtml = `
      <div class="toolbar" style="margin-bottom:12px;">
        <div class="text-secondary" style="font-size:12.5px;">Daftar POP / Cabang operasional ISP.</div>
        <div class="toolbar-group">
          <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('pops')">Buka Manajemen POP Lengkap â†’</button>
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.openPopModal()">+ Tambah POP Baru</button>
        </div>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Kode</th><th>Nama Cabang / Kota</th><th>PIC / Kontak</th><th>Infrastruktur</th><th>Status</th><th class="text-right">Aksi</th></tr></thead>
          <tbody>
            ${pops.map(p => `
              <tr>
                <td class="mono" style="font-weight:700;color:var(--accent);">${esc(p.code)}</td>
                <td><div style="font-weight:700;">${esc(p.name)}</div><div class="text-muted" style="font-size:11px;">${esc(p.city)}</div></td>
                <td><div>${esc(p.pic_name || '-')}</div><div class="mono text-muted" style="font-size:11px;">${esc(p.pic_phone || '')}</div></td>
                <td class="mono" style="font-size:11.5px;">${p.customers_count || 0} Plg â€¢ ${p.routers_count || 0} NAS â€¢ ${p.odps_count || 0} ODP</td>
                <td>${statusBadge(p.status || 'online')}</td>
                <td class="text-right"><button type="button" class="btn btn-ghost btn-sm" onclick="Views.openPopModalById(${p.id})">Edit</button></td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div>
    `;
  } else if (_mdTab === 'packages') {
    const pkgs = d.packages || [];
    bodyHtml = `
      <div class="toolbar" style="margin-bottom:12px;">
        <div class="text-secondary" style="font-size:12.5px;">Katalog paket internet &amp; profil bandwidth MikroTik.</div>
        <div class="toolbar-group">
          <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('packages')">Buka Halaman Paket â†’</button>
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.openPackageModal()">+ Buat Paket</button>
        </div>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>Kode</th><th>Nama Paket</th><th>Kategori</th><th>Bandwidth</th><th>Tarif</th><th>Pelanggan</th><th>Status</th><th class="text-right">Aksi</th></tr></thead>
          <tbody>
            ${pkgs.map(p => `
              <tr>
                <td class="mono" style="font-weight:700;">${esc(p.code)}</td>
                <td><div style="font-weight:700;">${esc(p.name)}</div><div class="mono text-muted" style="font-size:11px;">${esc(p.mikrotik_profile || '-')}</div></td>
                <td><span class="badge badge-info">${esc(String(p.access_type || p.category).toUpperCase())}</span></td>
                <td class="mono">${p.speed_down_mbps}M / ${p.speed_up_mbps}M</td>
                <td class="mono" style="font-weight:700;color:var(--accent);">${fmtRp(p.price)}</td>
                <td class="mono">${p.subscriber_count || 0}</td>
                <td><span class="badge ${Number(p.is_active) === 1 ? 'badge-success' : 'badge-muted'}">${Number(p.is_active) === 1 ? 'Aktif' : 'Nonaktif'}</span></td>
                <td class="text-right"><button type="button" class="btn btn-ghost btn-sm" onclick="Views.openPackageModalById(${p.id})">Edit</button></td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div>
    `;
  } else if (_mdTab === 'employees') {
    const emps = d.employees || [];
    const posList = d.positions || [];
    bodyHtml = `
      <div class="toolbar" style="margin-bottom:12px;">
        <div class="text-secondary" style="font-size:12.5px;">Master SDM (${emps.length} Karyawan) &amp; Struktur Jabatan (${posList.length} Jabatan).</div>
        <div class="toolbar-group">
          <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('payroll')">Buka HR &amp; Payroll â†’</button>
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openPositionModal()">+ Tambah Jabatan</button>
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.openEmployeeModal()">+ Tambah Karyawan</button>
        </div>
      </div>
      <div class="grid-2">
        <div class="table-wrap">
          <table class="data-table">
            <thead><tr><th>Karyawan</th><th>Jabatan</th><th>POP</th><th>Status</th><th class="text-right">Aksi</th></tr></thead>
            <tbody>
              ${emps.map(e => `
                <tr>
                  <td><div style="font-weight:700;">${esc(e.full_name)}</div><div class="mono text-muted" style="font-size:11px;">${esc(e.employee_code)} â€¢ ${esc(e.phone || '-')}</div></td>
                  <td>${esc(e.position)}<div class="text-muted" style="font-size:11px;">${esc(e.department)}</div></td>
                  <td>${e.pop_code ? `<span class="badge badge-info mono">${esc(e.pop_code)}</span>` : 'Pusat'}</td>
                  <td><span class="badge ${e.status === 'active' ? 'badge-success' : 'badge-muted'}">${esc(e.status)}</span></td>
                  <td class="text-right"><button type="button" class="btn btn-ghost btn-sm" onclick="Views.openEmployeeModalById(${e.id})">Edit</button></td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        </div>
        <div class="table-wrap">
          <table class="data-table">
            <thead><tr><th>Jabatan</th><th>Departemen</th><th>Gaji Pokok</th><th>Anggota</th><th class="text-right">Aksi</th></tr></thead>
            <tbody>
              ${posList.map(jp => `
                <tr>
                  <td style="font-weight:700;">${esc(jp.name || jp.title || '')}</td>
                  <td><span class="badge badge-muted">${esc(jp.department)}</span></td>
                  <td class="mono">${fmtRp(jp.default_base_salary ?? jp.base_salary ?? 0)}</td>
                  <td class="mono">${jp.headcount || 0} org</td>
                  <td class="text-right"><button type="button" class="btn btn-ghost btn-sm" onclick="Views.openPositionModalById(${jp.id})">Edit</button></td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        </div>
      </div>
    `;
  } else if (_mdTab === 'network') {
    const routers = d.routers || [];
    const odps = d.odps || [];
    bodyHtml = `
      <div class="grid-2">
        <div>
          <div class="toolbar" style="margin-bottom:10px;">
            <b style="font-size:13px;">ðŸ›¡ Router / NAS Server (${routers.length})</b>
            <div class="toolbar-group">
              <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('radius')">RADIUS â†’</button>
              <button type="button" class="btn btn-primary btn-sm" onclick="Views.openNasModal()">+ NAS</button>
            </div>
          </div>
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>Nama Router</th><th>Host IP</th><th>POP</th><th>Status</th></tr></thead>
              <tbody>
                ${routers.map(r => `<tr><td><b>${esc(r.name)}</b></td><td class="mono">${esc(r.host)}</td><td>${esc(r.pop_code || '-')}</td><td>${statusBadge(r.status || 'online')}</td></tr>`).join('')}
              </tbody>
            </table>
          </div>
        </div>
        <div>
          <div class="toolbar" style="margin-bottom:10px;">
            <b style="font-size:13px;">ðŸŒ³ Node ODP FTTH (${odps.length})</b>
            <div class="toolbar-group">
              <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('ftth')">Peta FTTH â†’</button>
              <button type="button" class="btn btn-primary btn-sm" onclick="Views.openOdpModal()">+ Node ODP</button>
            </div>
          </div>
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>Kode</th><th>Nama / Area</th><th>Port</th><th>Status</th></tr></thead>
              <tbody>
                ${odps.map(o => `<tr><td class="mono" style="font-weight:700;">${esc(o.code)}</td><td><b>${esc(o.name)}</b><div class="text-muted" style="font-size:11px;">${esc(o.area || '-')}</div></td><td class="mono">${o.used_ports}/${o.total_ports}</td><td>${statusBadge(o.status || 'active')}</td></tr>`).join('')}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    `;
  } else if (_mdTab === 'partners_users') {
    const resList = d.resellers || [];
    const users = d.users || [];
    bodyHtml = `
      <div class="grid-2">
        <div>
          <div class="toolbar" style="margin-bottom:10px;">
            <b style="font-size:13px;">ðŸª Master Reseller &amp; Mitra (${resList.length})</b>
            <div class="toolbar-group">
              <button type="button" class="btn btn-ghost btn-sm" onclick="App.navigate('resellers')">Hub Reseller â†’</button>
              <button type="button" class="btn btn-primary btn-sm" onclick="Views.openResellerModal()">+ Mitra</button>
            </div>
          </div>
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>Kode</th><th>Nama Mitra</th><th>Wilayah</th><th>Status</th></tr></thead>
              <tbody>
                ${resList.map(r => `<tr><td class="mono" style="font-weight:700;">${esc(r.code)}</td><td><b>${esc(r.name)}</b><div class="text-muted" style="font-size:11px;">${esc(r.phone || '-')}</div></td><td>${esc(r.area || '-')}</td><td>${statusBadge(r.status || 'active')}</td></tr>`).join('')}
              </tbody>
            </table>
          </div>
        </div>
        <div>
          <div class="toolbar" style="margin-bottom:10px;">
            <b style="font-size:13px;">ðŸ”‘ Akun Staff &amp; Role Login (${users.length})</b>
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.openUserModal()">+ Tambah Staff</button>
          </div>
          <div class="table-wrap">
            <table class="data-table">
              <thead><tr><th>Nama</th><th>Username</th><th>Role</th><th>Status</th></tr></thead>
              <tbody>
                ${users.map(u => `<tr><td><b>${esc(u.full_name)}</b><div class="text-muted" style="font-size:11px;">${esc(u.email || '-')}</div></td><td class="mono">${esc(u.username)}</td><td><span class="badge badge-info">${esc(String(u.role || '').toUpperCase())}</span></td><td>${statusBadge(u.status || 'active')}</td></tr>`).join('')}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    `;
  }

  el.innerHTML = `
    <div style="display:flex;flex-direction:column;gap:14px;">
      <div class="grid-kpi">
        <div class="kpi-card">
          <div class="kpi-label">Master Wilayah &amp; Cabang</div>
          <div class="kpi-value" style="color:var(--accent);margin-top:6px;">${s.areas_count || 0} <span style="font-size:13px;color:var(--text-muted);">Area</span></div>
          <div class="kpi-meta">${s.pops_count || 0} POP / Cabang aktif</div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">Master Perangkat ONT / CPE</div>
          <div class="kpi-value" style="color:var(--emerald);margin-top:6px;">${s.ont_models_count || 0} <span style="font-size:13px;color:var(--text-muted);">Tipe</span></div>
          <div class="kpi-meta">Terhubung langsung ke form Booking &amp; CRM</div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">Paket &amp; Infrastruktur</div>
          <div class="kpi-value" style="color:var(--gold);margin-top:6px;">${s.packages_count || 0} <span style="font-size:13px;color:var(--text-muted);">Paket</span></div>
          <div class="kpi-meta">${s.routers_count || 0} Router NAS â€¢ ${s.odps_count || 0} Node ODP</div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">SDM, Mitra &amp; Akses</div>
          <div class="kpi-value" style="color:var(--purple);margin-top:6px;">${s.employees_count || 0} <span style="font-size:13px;color:var(--text-muted);">Staf</span></div>
          <div class="kpi-meta">${s.positions_count || 0} Jabatan â€¢ ${s.resellers_count || 0} Reseller â€¢ ${s.users_count || 0} User</div>
        </div>
      </div>

      <div class="card">
        <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px;padding-bottom:12px;border-bottom:1px solid var(--border);">
          ${tabBtn('areas', 'ðŸ“ Wilayah & Desa', s.areas_count || 0)}
          ${tabBtn('ont', 'ðŸ“Ÿ Tipe ONT / CPE', s.ont_models_count || 0)}
          ${tabBtn('pops', 'ðŸ¢ POP / Cabang', s.pops_count || 0)}
          ${tabBtn('packages', 'âš¡ Paket Internet', s.packages_count || 0)}
          ${tabBtn('employees', 'ðŸ‘· Karyawan & Jabatan', s.employees_count || 0)}
          ${tabBtn('network', 'ðŸ›¡ Router NAS & ODP', (s.routers_count || 0) + (s.odps_count || 0))}
          ${tabBtn('partners_users', 'ðŸ”‘ Reseller & Staff', (s.resellers_count || 0) + (s.users_count || 0))}
        </div>
        ${bodyHtml}
      </div>
    </div>
  `;

  const sInp = document.getElementById('mdSearchInp');
  if (sInp) {
    sInp.addEventListener('input', () => {
      _mdSearch = sInp.value;
      master_data(el);
      const ref = document.getElementById('mdSearchInp');
      if (ref) { ref.focus(); ref.setSelectionRange(ref.value.length, ref.value.length); }
    });
  }
}

function switchMasterTab(tab) {
  _mdTab = tab;
  const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
  if (el) master_data(el);
}

function applyMasterFilters() {
  _mdPopFilter = document.getElementById('mdPopSel')?.value || 'all';
  const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
  if (el) master_data(el);
}

function openMasterAreaModalById(id) {
  const row = (_mdDataCache?.areas || []).find(x => Number(x.id) === Number(id));
  if (!row) return;
  openMasterAreaModal(row);
}

function openMasterAreaModal(existing = null) {
  const a = existing || {};
  const pops = _mdDataCache?.pops || (window.App?.state?.cache?.pops || []);
  openModal(a.id ? `Edit Wilayah â€” ${esc(a.name)}` : '+ Tambah Master Wilayah / Area', `
    <form id="mdAreaForm">
      <input type="hidden" name="id" value="${a.id || ''}">
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Kode Wilayah</label>
          <input class="input mono" name="code" value="${esc(a.code || '')}" placeholder="Otomatis (AREA-001)">
        </div>
        <div class="form-group">
          <label class="form-label">POP / Cabang Induk</label>
          <select class="input" name="pop_id">
            <option value="">Semua POP / Umum</option>
            ${pops.map(p => `<option value="${p.id}" ${Number(a.pop_id || 0) === Number(p.id) ? 'selected' : ''}>${esc(p.code)} â€” ${esc(p.city)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group full">
          <label class="form-label">Nama Wilayah / Area / Cluster *</label>
          <input class="input" name="name" required value="${esc(a.name || '')}" placeholder="Contoh: Dago Pakar / Kemang / BSD City">
        </div>
        <div class="form-group">
          <label class="form-label">Desa / Kelurahan</label>
          <input class="input" name="village" value="${esc(a.village || '')}" placeholder="Contoh: Sirnajaya">
        </div>
        <div class="form-group">
          <label class="form-label">Kecamatan</label>
          <input class="input" name="district" value="${esc(a.district || '')}" placeholder="Contoh: Sukamakmur">
        </div>
        <div class="form-group">
          <label class="form-label">Status</label>
          <select class="input" name="is_active">
            <option value="1" ${Number(a.is_active ?? 1) === 1 ? 'selected' : ''}>Aktif</option>
            <option value="0" ${Number(a.is_active ?? 1) === 0 ? 'selected' : ''}>Nonaktif</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Catatan</label>
          <input class="input" name="notes" value="${esc(a.notes || '')}" placeholder="Keterangan coverage / patokan">
        </div>
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">ðŸ’¾ Simpan Wilayah</button>
      </div>
    </form>
  `, 540);
  document.getElementById('mdAreaForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    try {
      const res = await api('master_area_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      window.App?.prefetchReferenceData?.().catch(() => {});
      const vc = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
      if (vc) master_data(vc, 'areas');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function deleteMasterArea(id, name) {
  if (!confirm(`Hapus wilayah '${name}' dari Master Data?`)) return;
  try {
    const res = await api('master_area_delete', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
    window.App?.prefetchReferenceData?.().catch(() => {});
    const vc = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
    if (vc) master_data(vc, 'areas');
  } catch (err) { toast(err.message, 'error'); }
}

function openMasterOntModalById(id) {
  const row = (_mdDataCache?.ont_models || []).find(x => Number(x.id) === Number(id));
  if (!row) return;
  openMasterOntModal(row);
}

function openMasterOntModal(existing = null) {
  const m = existing || {};
  openModal(m.id ? `Edit Model ONT â€” ${esc(m.model_name)}` : '+ Tambah Master Tipe ONT / CPE', `
    <form id="mdOntForm">
      <input type="hidden" name="id" value="${m.id || ''}">
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Vendor / Merk *</label>
          <input class="input" name="vendor" required list="mdVendorList" value="${esc(m.vendor || '')}" placeholder="ZTE / Huawei / FiberHome">
          <datalist id="mdVendorList">
            <option value="ZTE"><option value="Huawei"><option value="FiberHome"><option value="TP-Link"><option value="MikroTik"><option value="Ruijie"><option value="CDAT">
          </datalist>
        </div>
        <div class="form-group">
          <label class="form-label">Prefix SN (Opsional)</label>
          <input class="input mono" name="sn_prefix" value="${esc(m.sn_prefix || '')}" placeholder="ZTEG / HWTC / FHTT">
        </div>
        <div class="form-group full">
          <label class="form-label">Nama / Tipe Model ONT / CPE *</label>
          <input class="input" name="model_name" required value="${esc(m.model_name || '')}" placeholder="Contoh: ZTE F670L Dual-Band">
        </div>
        <div class="form-group">
          <label class="form-label">Kategori</label>
          <select class="input" name="category">
            ${['ONT GPON', 'ONT GPON WiFi 5', 'ONT GPON WiFi 6', 'ONT EPON', 'Router / Hotspot AP', 'CPE Wireless'].map(cat => `<option value="${esc(cat)}" ${(m.category || 'ONT GPON') === cat ? 'selected' : ''}>${esc(cat)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Status</label>
          <select class="input" name="is_active">
            <option value="1" ${Number(m.is_active ?? 1) === 1 ? 'selected' : ''}>Aktif</option>
            <option value="0" ${Number(m.is_active ?? 1) === 0 ? 'selected' : ''}>Nonaktif</option>
          </select>
        </div>
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">ðŸ’¾ Simpan Model ONT</button>
      </div>
    </form>
  `, 520);
  document.getElementById('mdOntForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    try {
      const res = await api('master_ont_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      window.App?.prefetchReferenceData?.().catch(() => {});
      const vc = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
      if (vc) master_data(vc, 'ont');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function deleteMasterOnt(id, name) {
  if (!confirm(`Hapus tipe ONT '${name}' dari Master Data?`)) return;
  try {
    const res = await api('master_ont_delete', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
    window.App?.prefetchReferenceData?.().catch(() => {});
    const vc = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
    if (vc) master_data(vc, 'ont');
  } catch (err) { toast(err.message, 'error'); }
}

export const exportsMap = {
  master_data,
  switchMasterTab,
  applyMasterFilters,
  openMasterAreaModal,
  openMasterAreaModalById,
  deleteMasterArea,
  openMasterOntModal,
  openMasterOntModalById,
  deleteMasterOnt,
};
