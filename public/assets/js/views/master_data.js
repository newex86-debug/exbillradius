/**
 * VizBill — Hub Master Data Referensi (Wilayah/Area, Tipe ONT/CPE, POP, Paket, Karyawan, Perangkat & Akses)
 */
import { api, fmtRp, esc, escJs, statusBadge, toast, openModal, closeModal, state } from './shared.js?v=11.85';

const ALLOWED_MD_TABS = ['areas', 'ont', 'ont_stock'];
let _mdTab = (() => {
  try {
    const t = sessionStorage.getItem('vizbill_md_tab') || 'areas';
    return ALLOWED_MD_TABS.includes(t) ? t : 'areas';
  } catch (_) { return 'areas'; }
})();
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
  if (forcedTab) {
    _mdTab = ALLOWED_MD_TABS.includes(forcedTab) ? forcedTab : 'areas';
    try { sessionStorage.setItem('vizbill_md_tab', _mdTab); } catch (_) {}
  }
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

  renderMasterDataView(el);
}

function renderMasterDataView(el) {
  if (!ALLOWED_MD_TABS.includes(_mdTab)) _mdTab = 'areas';
  const d = _mdDataCache || {};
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
          <input id="mdSearchInp" class="input" style="width:230px;" placeholder="🔍 Cari kode / wilayah / desa..." value="${esc(_mdSearch)}">
          <select id="mdPopSel" class="input" style="width:190px;" onchange="Views.applyMasterFilters()">
            <option value="all" ${_mdPopFilter === 'all' ? 'selected' : ''}>Semua POP Induk</option>
            ${pops.map(p => `<option value="${p.id}" ${String(_mdPopFilter) === String(p.id) ? 'selected' : ''}>${esc(p.code)} — ${esc(p.city)}</option>`).join('')}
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
                <td>${esc(a.village || '-')} ${a.district ? `<span class="text-muted">• Kec. ${esc(a.district)}</span>` : ''}</td>
                <td>${a.pop_code ? `<span class="badge badge-info mono">${esc(a.pop_code)}</span>` : '<span class="text-muted">Semua POP</span>'}</td>
                <td class="mono" style="font-size:12px;"><b>${a.customer_count || 0}</b> Plg • <b>${a.odp_count || 0}</b> ODP</td>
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
          <input id="mdSearchInp" class="input" style="width:240px;" placeholder="🔍 Cari vendor / model ONT..." value="${esc(_mdSearch)}">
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
  } else if (_mdTab === 'ont_stock') {
    const stockRows = (d.ont_stock || []).filter(u => {
      if (_mdPopFilter !== 'all' && String(u.pop_id || '') !== String(_mdPopFilter)) return false;
      if (q) {
        const hay = `${u.ont_serial || ''} ${u.ont_name || ''} ${u.mac_address || ''} ${u.vendor || ''} ${u.source_customer_name || ''} ${u.deployed_customer_name || ''} ${u.notes || ''}`.toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });
    const condLbl = { good: '✅ Bagus', fair: '🟡 Layak', faulty: '⛔ Rusak' };
    const stBadge = (st) => st === 'ready'
      ? '<span class="badge badge-success">📦 Siap Pakai</span>'
      : (st === 'deployed' ? '<span class="badge badge-info">⚡ Terpasang</span>' : '<span class="badge badge-danger">⛔ Afkir / Rusak</span>');
    bodyHtml = `
      <div class="toolbar" style="margin-bottom:12px;">
        <div class="toolbar-group">
          <input id="mdSearchInp" class="input" style="width:240px;" placeholder="🔍 Cari SN, MAC, model, ex-pelanggan..." value="${esc(_mdSearch)}">
          <select id="mdPopSel" class="input" style="width:185px;" onchange="Views.applyMasterFilters()">
            <option value="all" ${_mdPopFilter === 'all' ? 'selected' : ''}>Semua POP</option>
            ${pops.map(p => `<option value="${p.id}" ${String(_mdPopFilter) === String(p.id) ? 'selected' : ''}>${esc(p.code)} — ${esc(p.city)}</option>`).join('')}
          </select>
        </div>
        <button type="button" class="btn btn-primary btn-sm" onclick="Views.openMasterOntStockModal()">+ Tambah Stok ONT</button>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Serial Number &amp; MAC</th>
              <th>Model &amp; Vendor</th>
              <th>Kondisi &amp; Status</th>
              <th>Riwayat Penarikan / Pakai Ulang</th>
              <th>POP</th>
              <th class="text-right">Aksi</th>
            </tr>
          </thead>
          <tbody>
            ${stockRows.length ? stockRows.map(u => `
              <tr>
                <td>
                  <div class="mono" style="font-weight:800;color:var(--accent);">${esc(u.ont_serial)}</div>
                  <div class="text-muted mono" style="font-size:11px;">MAC: ${esc(u.mac_address || '-')}</div>
                </td>
                <td>
                  <div style="font-weight:700;">${esc(u.ont_name || '-')}</div>
                  <div><span class="badge ${VENDOR_BADGE[u.vendor] || 'badge-muted'}" style="font-size:9.5px;">${esc(u.vendor || 'ONT')}</span></div>
                </td>
                <td>
                  <div>${stBadge(u.status)}</div>
                  <div style="font-size:11px;margin-top:3px;">${condLbl[u.condition_grade] || esc(u.condition_grade || 'good')}</div>
                </td>
                <td style="font-size:11.5px;">
                  ${u.source_customer_name ? `<div>Ex: <b>${esc(u.source_customer_name)}</b> <span class="text-muted mono" style="font-size:10.5px;">${esc(String(u.recovered_at || '').slice(0, 10))}</span></div>` : ''}
                  ${u.deployed_customer_name ? `<div style="color:var(--emerald);">→ Dipakai: <b>${esc(u.deployed_customer_name)}</b></div>` : ''}
                  ${u.notes ? `<div class="text-muted" style="font-size:10.5px;">${esc(u.notes)}</div>` : ''}
                </td>
                <td>${u.pop_code ? `<span class="badge badge-info mono">${esc(u.pop_code)}</span>` : '-'}</td>
                <td class="text-right" style="white-space:nowrap;">
                  <button type="button" class="btn btn-ghost btn-sm" onclick="Views.openMasterOntStockModalById(${u.id})">Edit</button>
                  <button type="button" class="btn btn-danger btn-sm" onclick="Views.deleteMasterOntStock(${u.id}, '${escJs(u.ont_serial)}')">Hapus</button>
                </td>
              </tr>
            `).join('') : '<tr><td colspan="6" class="text-center text-muted" style="padding:32px;">Belum ada unit stok ONT cabutan / gudang. Saat pelanggan Stop Permanen &amp; ONT ditarik, unit otomatis tercatat di sini.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;
  }

  el.innerHTML = `
    <div style="display:flex;flex-direction:column;gap:14px;">
      <div class="grid-kpi">
        <div class="kpi-card">
          <div class="kpi-label">Master Wilayah &amp; Desa</div>
          <div class="kpi-value" style="color:var(--accent);margin-top:6px;">${s.areas_count || 0} <span style="font-size:13px;color:var(--text-muted);">Area</span></div>
          <div class="kpi-meta">${s.pops_count || 0} POP / Cabang induk tersedia</div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">Tipe Perangkat ONT / CPE</div>
          <div class="kpi-value" style="color:var(--emerald);margin-top:6px;">${s.ont_models_count || 0} <span style="font-size:13px;color:var(--text-muted);">Tipe</span></div>
          <div class="kpi-meta">Katalog model ONT/Router pelanggan</div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">Stok ONT Cabutan &amp; Gudang</div>
          <div class="kpi-value" style="color:var(--gold);margin-top:6px;">${s.ont_stock_ready_count || 0} <span style="font-size:13px;color:var(--text-muted);">Siap Pakai</span></div>
          <div class="kpi-meta">${s.ont_stock_count || 0} total unit tercatat di gudang</div>
        </div>
        <div class="kpi-card">
          <div class="kpi-label">Paket Internet &amp; Profil</div>
          <div class="kpi-value" style="color:var(--purple);margin-top:6px;">${s.packages_count || 0} <span style="font-size:13px;color:var(--text-muted);">Paket</span></div>
          <div class="kpi-meta"><a href="javascript:void(0)" onclick="App.navigate('packages')" style="color:var(--accent);font-weight:700;text-decoration:none;">Kelola di Tab Paket Internet →</a></div>
        </div>
      </div>

      <div class="card">
        <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px;padding-bottom:12px;border-bottom:1px solid var(--border);">
          ${tabBtn('areas', '📍 Wilayah & Desa', s.areas_count || 0)}
          ${tabBtn('ont', '📟 Tipe ONT / CPE', s.ont_models_count || 0)}
          ${tabBtn('ont_stock', '📦 Stok ONT Cabutan', `${s.ont_stock_ready_count || 0}/${s.ont_stock_count || 0}`)}
        </div>
        ${bodyHtml}
      </div>
    </div>
  `;

  const sInp = document.getElementById('mdSearchInp');
  if (sInp) {
    sInp.addEventListener('input', () => {
      _mdSearch = sInp.value;
      renderMasterDataView(el);
      const ref = document.getElementById('mdSearchInp');
      if (ref && typeof ref.focus === 'function') {
        ref.focus();
        if (typeof ref.setSelectionRange === 'function') ref.setSelectionRange(ref.value.length, ref.value.length);
      }
    });
  }
}

function switchMasterTab(tab) {
  _mdTab = ALLOWED_MD_TABS.includes(tab) ? tab : 'areas';
  try { sessionStorage.setItem('vizbill_md_tab', _mdTab); } catch (_) {}
  const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
  if (el) (_mdDataCache ? renderMasterDataView(el) : master_data(el));
}

function applyMasterFilters() {
  _mdPopFilter = document.getElementById('mdPopSel')?.value || 'all';
  const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
  if (el) (_mdDataCache ? renderMasterDataView(el) : master_data(el));
}

function openMasterAreaModalById(id) {
  const row = (_mdDataCache?.areas || []).find(x => Number(x.id) === Number(id));
  if (!row) return;
  openMasterAreaModal(row);
}

function openMasterAreaModal(existing = null) {
  const a = existing || {};
  const pops = _mdDataCache?.pops || (window.App?.state?.cache?.pops || []);
  openModal(a.id ? `Edit Wilayah — ${esc(a.name)}` : '+ Tambah Master Wilayah / Area', `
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
            ${pops.map(p => `<option value="${p.id}" ${Number(a.pop_id || 0) === Number(p.id) ? 'selected' : ''}>${esc(p.code)} — ${esc(p.city)}</option>`).join('')}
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
        <button type="submit" class="btn btn-primary">💾 Simpan Wilayah</button>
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
  openModal(m.id ? `Edit Model ONT — ${esc(m.model_name)}` : '+ Tambah Master Tipe ONT / CPE', `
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
        <button type="submit" class="btn btn-primary">💾 Simpan Model ONT</button>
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

function openMasterOntStockModalById(id) {
  const row = (_mdDataCache?.ont_stock || []).find(x => Number(x.id) === Number(id));
  if (!row) return;
  openMasterOntStockModal(row);
}

function openMasterOntStockModal(existing = null) {
  const u = existing || {};
  const pops = _mdDataCache?.pops || [];
  openModal(u.id ? `Edit Stok ONT — ${esc(u.ont_serial)}` : 'Tambah Unit Stok ONT Gudang', `
    <form id="mdOntStockForm">
      ${u.id ? `<input type="hidden" name="id" value="${u.id}">` : ''}
      <div class="form-grid" style="gap:10px;">
        <div class="form-group">
          <label class="form-label">Serial Number (SN) *</label>
          <input class="input mono" name="ont_serial" required value="${esc(u.ont_serial || '')}" placeholder="ZTEGC98A421F">
        </div>
        <div class="form-group">
          <label class="form-label">Model / Tipe ONT</label>
          <input class="input" name="ont_name" value="${esc(u.ont_name || '')}" placeholder="ZTE F670L">
        </div>
        <div class="form-group">
          <label class="form-label">MAC Address</label>
          <input class="input mono" name="mac_address" value="${esc(u.mac_address || '')}" placeholder="AA:BB:CC:11:22:33">
        </div>
        <div class="form-group">
          <label class="form-label">Cabang POP</label>
          <select class="input" name="pop_id">
            ${pops.map(p => `<option value="${p.id}" ${Number(u.pop_id || 1) === Number(p.id) ? 'selected' : ''}>${esc(p.code)} — ${esc(p.city)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Kondisi Fisik</label>
          <select class="input" name="condition_grade">
            <option value="good" ${(u.condition_grade || 'good') === 'good' ? 'selected' : ''}>✅ Bagus</option>
            <option value="fair" ${u.condition_grade === 'fair' ? 'selected' : ''}>🟡 Layak Pakai</option>
            <option value="faulty" ${u.condition_grade === 'faulty' ? 'selected' : ''}>⛔ Rusak / Afkir</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Status Gudang</label>
          <select class="input" name="status">
            <option value="ready" ${(u.status || 'ready') === 'ready' ? 'selected' : ''}>📦 Siap Pakai (Ready)</option>
            <option value="deployed" ${u.status === 'deployed' ? 'selected' : ''}>⚡ Terpasang (Deployed)</option>
            <option value="retired" ${u.status === 'retired' ? 'selected' : ''}>⛔ Afkir (Retired)</option>
          </select>
        </div>
        <div class="form-group full">
          <label class="form-label">Catatan</label>
          <input class="input" name="notes" value="${esc(u.notes || '')}" placeholder="Stok gudang / bekas penarikan">
        </div>
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">💾 Simpan Unit Stok</button>
      </div>
    </form>
  `, 540);
  document.getElementById('mdOntStockForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const body = Object.fromEntries(new FormData(e.target).entries());
    try {
      const res = await api('master_ont_stock_save', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      window.App?.prefetchReferenceData?.().catch(() => {});
      const vc = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
      if (vc) master_data(vc, 'ont_stock');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function deleteMasterOntStock(id, sn) {
  if (!confirm(`Hapus unit stok ONT '${sn}'?`)) return;
  try {
    const res = await api('master_ont_stock_delete', { method: 'POST', body: { id } });
    toast(res.message, 'warning');
    window.App?.prefetchReferenceData?.().catch(() => {});
    const vc = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
    if (vc) master_data(vc, 'ont_stock');
  } catch (err) { toast(err.message, 'error'); }
}

async function openResellerModal(existing = null) {
  if (!state.cache.pops || !state.cache.pops.length) {
    try { const pp = await api('pops'); state.cache.pops = pp.data || []; } catch (_) {}
  }
  const pops = state.cache.pops || [];
  const e = existing || {};
  const isEdit = !!e.id;

  openModal(isEdit ? `✎ Edit Mitra — ${esc(e.code)}` : '🏪 Daftarkan Mitra Reseller Baru', `
    <form id="resellerForm">
      ${isEdit ? `<input type="hidden" name="id" value="${e.id}">` : ''}
      <div class="form-grid">
        <div class="form-group">
          <label class="form-label">Nama Outlet / Mitra *</label>
          <input class="input" name="name" value="${esc(e.name || '')}" placeholder="Contoh: Warung Kopi Barokah" required>
        </div>
        <div class="form-group">
          <label class="form-label">Nama Pemilik *</label>
          <input class="input" name="owner_name" value="${esc(e.owner_name || '')}" placeholder="Nama lengkap pemilik" required>
        </div>
        <div class="form-group">
          <label class="form-label">Nomor HP / WhatsApp *</label>
          <input class="input mono" name="phone" value="${esc(e.phone || '')}" placeholder="0812..." required>
        </div>
        <div class="form-group">
          <label class="form-label">Kode Mitra ${isEdit ? '(Tetap)' : '(Otomatis jika kosong)'}</label>
          <input class="input mono" name="code" value="${esc(e.code || '')}" placeholder="AGN-JKT-009" ${isEdit ? 'readonly' : ''}>
        </div>
        <div class="form-group">
          <label class="form-label">Tipe Mitra</label>
          <select class="input" name="agent_type">
            <option value="voucher" ${(e.agent_type || 'voucher') === 'voucher' ? 'selected' : ''}>🎫 Reseller Voucher Hotspot</option>
            <option value="both" ${e.agent_type === 'both' ? 'selected' : ''}>🏪 Voucher &amp; Penagihan Mitra</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Tier Kemitraan</label>
          <select class="input" name="tier">
            <option value="bronze" ${e.tier === 'bronze' ? 'selected' : ''}>🥉 Bronze</option>
            <option value="silver" ${(e.tier || 'silver') === 'silver' ? 'selected' : ''}>🥈 Silver</option>
            <option value="gold" ${e.tier === 'gold' ? 'selected' : ''}>🏆 Gold</option>
            <option value="platinum" ${e.tier === 'platinum' ? 'selected' : ''}>💎 Platinum</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">POP / Cabang Induk</label>
          <select class="input" name="pop_id">
            ${pops.map(p => `<option value="${p.id}" ${Number(e.pop_id || 0) === Number(p.id) ? 'selected' : ''}>${esc(p.code)} — ${esc(p.name)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Area / Cluster</label>
          <input class="input" name="area" value="${esc(e.area || '')}" placeholder="Contoh: Kemang / Dago">
        </div>
        <div class="form-group">
          <label class="form-label">Diskon / Komisi Voucher (%)</label>
          <input class="input mono" type="number" step="0.5" min="0" max="60" name="voucher_discount_pct" value="${e.voucher_discount_pct ?? 15}">
        </div>
        <div class="form-group">
          <label class="form-label">Limit Kasbon / Piutang (Rp)</label>
          <input class="input mono" type="number" step="50000" min="0" name="credit_limit" value="${Math.round(Number(e.credit_limit || 0))}">
        </div>
        ${!isEdit ? `
          <div class="form-group">
            <label class="form-label">Saldo Deposit Awal (Rp)</label>
            <input class="input mono" type="number" step="50000" min="0" name="initial_balance" value="0">
          </div>
        ` : ''}
        <div class="form-group">
          <label class="form-label">Rekening Bank Mitra</label>
          <input class="input" name="bank_info" value="${esc(e.bank_info || '')}" placeholder="BCA 1234567890 a.n ...">
        </div>
        <div class="form-group full">
          <label class="form-label">Alamat Outlet &amp; Catatan</label>
          <input class="input" name="address" value="${esc(e.address || '')}" placeholder="Alamat lengkap outlet mitra">
        </div>
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">${isEdit ? '💾 Simpan Perubahan' : '✓ Daftarkan Mitra'}</button>
      </div>
    </form>
  `, 680);

  document.getElementById('resellerForm')?.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    try {
      const res = await api('reseller_save', { method: 'POST', body: Object.fromEntries(new FormData(ev.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      const vc = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
      if (vc) master_data(vc);
    } catch (err) { toast(err.message, 'error'); }
  });
}

function openResellerModalById(id) {
  const r = (_mdDataCache?.resellers || []).find(x => Number(x.id) === Number(id));
  if (r) openResellerModal(r);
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
  openMasterOntStockModal,
  openMasterOntStockModalById,
  deleteMasterOntStock,
  openResellerModal,
  openResellerModalById,
};
