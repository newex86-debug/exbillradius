/**
 * VizBill â€” Pusat Migrasi Billing Sebelah & FreeRADIUS / MikroTik
 */
import { api, esc, escJs, toast } from './shared.js?v=10.69';

let _migState = {
  source_system: 'rlradius',
  entity_type: 'customers',
  source_format: 'auto',
  conflict_mode: 'skip',
  auto_create_packages: 1,
  sync_radius: 1,
  router_id: '',
  default_package_id: '',
  pop_id: '',
  raw_content: '',
  column_map: {},
  preview: null,
  lastResult: null,
};

const SOURCE_DEFS = [
  { id: 'rlradius', label: 'RLRadius / MixRadius', icon: 'âš¡', desc: 'Export CSV, Excel-CSV (;), atau JSON pelanggan/voucher' },
  { id: 'mikhmon', label: 'Mikhmon / Userman', icon: 'ðŸŽ«', desc: 'Export CSV user/voucher hotspot atau script .rsc' },
  { id: 'mikrotik_rsc', label: 'Backup MikroTik (.rsc)', icon: 'ðŸ“œ', desc: '/ppp secret, /ppp profile, /ip hotspot user dari Winbox' },
  { id: 'freeradius_sql', label: 'FreeRADIUS Dump (.sql)', icon: 'ðŸ›¡ï¸', desc: 'INSERT INTO radcheck, radusergroup, radreply' },
  { id: 'daloradius', label: 'PHPNuxBill / Dalo / Excel', icon: 'ðŸ“Š', desc: 'Auto-mapping kolom fleksibel dari billing apa pun' },
  { id: 'mikrotik_live', label: 'Tarik Live RouterOS API', icon: 'ðŸ“¡', desc: 'Tarik langsung PPPoE & Hotspot dari router online' },
];

const SAMPLE_SNIPPETS = {
  rlradius_customers: `full_name;pppoe_username;pppoe_password;service_type;paket;harga;rate_limit;phone;area;address;odp_name;status\nAndi Wijaya;andi.net;123456;pppoe;Home 20 Mbps;185000;10M/20M;081234567890;Cibinong;Perum Melati A3;ODP-CIB-01;active\nKopi Kenangan;member.kopi;kopi88;hotspot;Member WiFi 10M;100000;5M/10M;085699887766;Sentul;Ruko Niaga 12;;active`,
  mikrotik_rsc_customers: `/ppp secret\nadd name=rudi.fiber password=rahasia123 profile=Home-30M service=pppoe comment="Rudi Hartono - Cibinong"\nadd name=kantor.pt password=bisnis99 profile=Biz-50M remote-address=10.99.0.10 caller-id=AA:BB:CC:DD:EE:01 comment="PT Maju Jaya"`,
  freeradius_sql_customers: `INSERT INTO radcheck (username, attribute, op, value) VALUES ('dina.pppoe', 'Cleartext-Password', ':=', 'dina123'), ('toko.hs', 'Cleartext-Password', ':=', 'hs999');\nINSERT INTO radusergroup (username, groupname, priority) VALUES ('dina.pppoe', 'PAKET-HOME-20M', 1), ('toko.hs', 'HS-MEMBER-10M', 1);\nINSERT INTO radgroupreply (groupname, attribute, op, value) VALUES ('PAKET-HOME-20M', 'Mikrotik-Rate-Limit', ':=', '10M/20M');`,
  packages: `code,name,category,rate_limit,price,mikrotik_profile,ip_pool\nHOME-15M,Home Lite 15 Mbps,pppoe,7M/15M,150000,PROF-15M,POOL-PPPOE\nHS-24H,Hotspot 24 Jam,hotspot,2M/5M,5000,PROF-HS-24H,POOL-HOTSPOT`,
  vouchers: `batch_code,code,password,package_name,price,validity_hours,status\nMIG-01,WIFI8811,WIFI8811,Hotspot 24 Jam,5000,24,unused\nMIG-01,WIFI8812,772109,Hotspot 24 Jam,5000,24,unused`,
  odp: `code,name,olt_name,odc_code,area,total_ports,address\nODP-MIG-01,ODP Jalan Baru 01,OLT-PUSAT,ODC-A1,Cibinong,16,Jl. Baru No. 8\nODP-MIG-02,ODP Jalan Baru 02,OLT-PUSAT,ODC-A1,Cibinong,8,Gg. Mangga No. 2`,
};

export async function migration(el) {
  const res = await api('migration_overview');
  const d = res.data || {};
  const routers = d.routers || [];
  const packages = d.packages || [];
  const pops = d.pops || [];
  const logs = d.logs || [];

  const isLive = _migState.source_system === 'mikrotik_live';
  const prev = _migState.preview;
  const srcMeta = SOURCE_DEFS.find(s => s.id === _migState.source_system) || SOURCE_DEFS[0];

  el.innerHTML = `
    <div style="display:flex;flex-direction:column;gap:14px;">
      <!-- BANNER INTRO -->
      <div class="ai-banner">
        <div>
          <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px;flex-wrap:wrap;">
            <span class="badge badge-success">ðŸšš PUSAT MIGRASI BILLING &amp; RADIUS</span>
            <span class="badge badge-info mono">RLRadius â€¢ Mikhmon â€¢ MikroTik .rsc â€¢ FreeRADIUS SQL â€¢ CSV</span>
          </div>
          <div style="font-size:13px;font-weight:700;">Pindahkan pelanggan PPPoE, Member Hotspot, Paket, Voucher &amp; ODP dari billing sebelah dalam hitungan detik dengan Dry-Run &amp; Rollback Aman.</div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
          <a class="btn btn-gold btn-sm" href="api.php?action=migration_template&amp;entity=${encodeURIComponent(_migState.entity_type)}">â¬‡ Template CSV (${esc(_migState.entity_type)})</a>
        </div>
      </div>

      ${_migState.lastResult ? `
        <div class="card" style="border-color:var(--emerald);background:rgba(16,185,129,0.06);padding:12px 16px;">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
            <div>
              <b style="color:var(--emerald);">âœ… Migrasi Batch ${esc(_migState.lastResult.batch_no)} Berhasil!</b>
              <div class="text-secondary" style="font-size:12.5px;margin-top:2px;">
                Masuk Baru: <b>${_migState.lastResult.inserted}</b> â€¢ Update: <b>${_migState.lastResult.updated}</b> â€¢ Lewati: <b>${_migState.lastResult.skipped}</b> â€¢ Error: <b>${_migState.lastResult.errors}</b> â€¢ Paket Baru Otomatis: <b>${_migState.lastResult.auto_created_packages}</b>
              </div>
            </div>
            <button type="button" class="btn btn-danger btn-sm" onclick="Views.rollbackMigrationBatch(${_migState.lastResult.log_id})">â†© Rollback Batch Ini</button>
          </div>
        </div>
      ` : ''}

      <!-- STEP 1: PILIH SUMBER BILLING SEBELAH -->
      <div class="card" style="padding:16px;">
        <div style="font-weight:800;font-size:14px;margin-bottom:10px;">1. Pilih Asal Billing / Sumber Data RADIUS</div>
        <div class="grid-3" style="gap:10px;margin-bottom:14px;">
          ${SOURCE_DEFS.map(s => `
            <button type="button" onclick="Views.setMigrationSource('${s.id}')" style="text-align:left;padding:12px;border-radius:12px;border:${_migState.source_system === s.id ? '2px solid var(--accent)' : '1px solid var(--border)'};background:${_migState.source_system === s.id ? 'rgba(79,70,229,0.06)' : 'var(--bg-elevated)'};cursor:pointer;">
              <div style="font-weight:800;font-size:13px;color:var(--text-primary);">${s.icon} ${esc(s.label)}</div>
              <div class="text-muted" style="font-size:11.5px;margin-top:3px;line-height:1.4;">${esc(s.desc)}</div>
            </button>
          `).join('')}
        </div>

        <!-- STEP 2: KONFIGURASI TARGET & OPSI -->
        <div style="font-weight:800;font-size:14px;margin-bottom:10px;">2. Target Data, Penanganan Duplikat &amp; Sync FreeRADIUS</div>
        <div class="form-grid" style="gap:10px;margin-bottom:14px;">
          <div class="form-group">
            <label class="form-label">Jenis Data yang Dimigrasi *</label>
            <select class="input" id="migEntitySel" onchange="Views.onMigFieldChange()">
              <option value="customers" ${_migState.entity_type === 'customers' ? 'selected' : ''}>ðŸ‘¥ Pelanggan (PPPoE, Hotspot Member &amp; Static IP)</option>
              <option value="packages" ${_migState.entity_type === 'packages' ? 'selected' : ''}>âš¡ Paket Internet &amp; Profil Bandwidth</option>
              <option value="vouchers" ${_migState.entity_type === 'vouchers' ? 'selected' : ''}>ðŸŽ« Stok &amp; Kode Voucher Hotspot</option>
              ${!isLive ? `<option value="odp" ${_migState.entity_type === 'odp' ? 'selected' : ''}>ðŸ—ºï¸ Titik ODP Jaringan FTTH</option>` : ''}
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Jika Username / Kode Sudah Ada</label>
            <select class="input" id="migConflictSel" onchange="Views.onMigFieldChange()">
              <option value="skip" ${_migState.conflict_mode === 'skip' ? 'selected' : ''}>Lewati Data Duplikat (Aman, Jangan Timpa)</option>
              <option value="update" ${_migState.conflict_mode === 'update' ? 'selected' : ''}>Update / Timpa Data Lama dengan Data Baru</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Router MikroTik POP Target (Opsional)</label>
            <select class="input" id="migRouterSel" onchange="Views.onMigFieldChange()">
              <option value="">-- ${isLive ? 'Pilih Router Sumber API *' : 'Semua / Belum Ditautkan ke Router'} --</option>
              ${routers.map(r => `<option value="${r.id}" ${String(_migState.router_id) === String(r.id) ? 'selected' : ''}>${esc(r.name)} (${esc(r.host)} â€¢ ${esc(r.mode)})</option>`).join('')}
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Paket Cadangan (Jika Kolom Paket Kosong)</label>
            <select class="input" id="migDefPkgSel" onchange="Views.onMigFieldChange()">
              <option value="">-- Auto-Pilih Sesuai Kategori --</option>
              ${packages.map(p => `<option value="${p.id}" ${String(_migState.default_package_id) === String(p.id) ? 'selected' : ''}>${esc(p.name)} (${esc(p.category)})</option>`).join('')}
            </select>
          </div>
          ${pops.length > 1 ? `
            <div class="form-group">
              <label class="form-label">Cabang POP</label>
              <select class="input" id="migPopSel" onchange="Views.onMigFieldChange()">
                <option value="">Ikuti POP Aktif / Pusat</option>
                ${pops.map(p => `<option value="${p.id}" ${String(_migState.pop_id) === String(p.id) ? 'selected' : ''}>${esc(p.name)}</option>`).join('')}
              </select>
            </div>
          ` : ''}
        </div>

        <div style="display:flex;gap:18px;flex-wrap:wrap;margin-bottom:14px;padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);">
          <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;font-weight:700;cursor:pointer;">
            <input type="checkbox" id="migAutoPkgChk" ${_migState.auto_create_packages ? 'checked' : ''} onchange="Views.onMigFieldChange()" style="width:auto;">
            Otomatis buat Paket Internet baru jika nama paket dari billing sebelah belum ada di sistem
          </label>
          <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;font-weight:700;cursor:pointer;">
            <input type="checkbox" id="migSyncRadChk" ${_migState.sync_radius ? 'checked' : ''} onchange="Views.onMigFieldChange()" style="width:auto;">
            Otomatis Sync akun PPPoE / Hotspot / Voucher ke FreeRADIUS (radcheck &amp; radusergroup)
          </label>
        </div>

        <!-- STEP 3: INPUT DATA / FILE -->
        <div style="font-weight:800;font-size:14px;margin-bottom:8px;">3. ${isLive ? 'Tarik Data Langsung dari MikroTik API' : `Upload File atau Tempel Data (${esc(srcMeta.label)})`}</div>
        ${isLive ? `
          <div style="padding:14px;border-radius:12px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12.5px;margin-bottom:12px;">
            ðŸ“¡ Pilih router bermode <b>Live RouterOS API</b> pada dropdown <i>Router MikroTik POP</i> di atas, lalu klik <b>Analisa &amp; Tarik Preview</b>. Sistem membaca <code>/ppp/secret</code>, <code>/ppp/profile</code>, atau <code>/ip/hotspot/user</code> secara real-time sebelum disimpan ke database.
          </div>
        ` : `
          <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:8px;">
            <input type="file" id="migFileInput" class="input" style="max-width:340px;" accept=".csv,.txt,.rsc,.sql,.json">
            <select id="migFmtSel" class="input" style="max-width:190px;" onchange="Views.onMigFieldChange()">
              <option value="auto" ${_migState.source_format === 'auto' ? 'selected' : ''}>Deteksi Format Otomatis</option>
              <option value="csv" ${_migState.source_format === 'csv' ? 'selected' : ''}>CSV / Excel (; / , / Tab)</option>
              <option value="rsc" ${_migState.source_format === 'rsc' ? 'selected' : ''}>Script MikroTik (.rsc)</option>
              <option value="sql" ${_migState.source_format === 'sql' ? 'selected' : ''}>FreeRADIUS SQL (.sql)</option>
              <option value="json" ${_migState.source_format === 'json' ? 'selected' : ''}>JSON Export (.json)</option>
            </select>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.loadMigrationSample()">ðŸ“„ Muat Contoh Data</button>
          </div>
          <textarea id="migRawBox" class="input mono" rows="6" style="font-size:11.5px;margin-bottom:12px;" placeholder="Tempelkan isi CSV / script .rsc / INSERT INTO radcheck .sql / JSON di sini, atau pilih file di atas...">${esc(_migState.raw_content)}</textarea>
        `}

        <div style="display:flex;gap:10px;justify-content:flex-end;flex-wrap:wrap;">
          <button type="button" class="btn btn-primary" onclick="Views.runMigrationPreview()">ðŸ” Analisa &amp; Preview (Dry-Run Aman)</button>
        </div>
      </div>

      <!-- STEP 4: HASIL ANALISA, COLUMN MAPPER & EKSEKUSI -->
      ${prev ? `
        <div class="card" style="padding:16px;border-color:rgba(79,70,229,0.35);">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px;">
            <div>
              <b style="font-size:15px;">4. Hasil Analisa Dry-Run &amp; Pemetaan Kolom</b>
              <div class="text-muted" style="font-size:12px;">Format terdeteksi: <span class="badge badge-info mono">${esc((prev.detected_format || '').toUpperCase())}</span> â€¢ Target: <b>${esc(prev.entity_type)}</b></div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
              <button type="button" class="btn btn-ghost btn-sm" onclick="Views.runMigrationPreview()">â†» Re-Analisa Mapping</button>
              <button type="button" class="btn btn-emerald" ${(prev.quota_error || (prev.stats?.insert === 0 && _migState.conflict_mode === 'skip')) ? 'disabled' : ''} onclick="Views.executeMigrationRun()">âš¡ Eksekusi Migrasi Sekarang (${_migState.conflict_mode === 'update' ? (prev.stats.insert + prev.stats.conflict) : prev.stats.insert} Data)</button>
            </div>
          </div>

          ${prev.quota_error ? `
            <div style="padding:10px 12px;border-radius:10px;background:rgba(244,63,94,0.1);border:1px solid rgba(244,63,94,0.35);color:var(--rose);font-size:12.5px;margin-bottom:12px;">
              â›” <b>Terbatas Kuota SaaS:</b> ${esc(prev.quota_error)}
            </div>
          ` : ''}

          <div class="grid-kpi" style="margin-bottom:12px;">
            <div class="kpi-card"><div class="kpi-label">Total Baris Terbaca</div><div class="kpi-value mono">${prev.stats?.total || 0}</div></div>
            <div class="kpi-card"><div class="kpi-label">Data Baru (Siap Masuk)</div><div class="kpi-value mono" style="color:var(--emerald);">${prev.stats?.insert || 0}</div></div>
            <div class="kpi-card"><div class="kpi-label">Duplikat (Skip/Update)</div><div class="kpi-value mono" style="color:var(--gold);">${prev.stats?.conflict || 0}</div></div>
            <div class="kpi-card"><div class="kpi-label">Baris Tidak Valid</div><div class="kpi-value mono" style="color:var(--rose);">${prev.stats?.error || 0}</div></div>
          </div>

          ${(prev.new_packages || []).length ? `
            <div style="padding:9px 12px;border-radius:10px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.3);font-size:12px;margin-bottom:12px;">
              âœ¨ <b>${prev.new_packages.length} Paket Baru akan dibuat otomatis:</b> <span class="mono">${prev.new_packages.map(p => esc(p)).join(', ')}</span>
            </div>
          ` : ''}

          <!-- SMART COLUMN MAPPER -->
          ${(prev.headers || []).length && prev.detected_format === 'csv' ? `
            <details style="margin-bottom:12px;padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);">
              <summary style="cursor:pointer;font-weight:700;font-size:12.5px;">ðŸ§© Sesuaikan Pemetaan Kolom CSV Manual (Sudah Dipetakan Otomatis)</summary>
              <div class="form-grid" style="gap:8px;margin-top:10px;">
                ${Object.entries(prev.target_fields || {}).map(([tField, tLabel]) => `
                  <div class="form-group">
                    <label class="form-label" style="font-size:11px;">${esc(tLabel)}</label>
                    <select class="input mig-col-map" data-target-field="${esc(tField)}" style="padding:5px 8px;font-size:11.5px;">
                      <option value="">-- Kosong / Otomatis --</option>
                      ${prev.headers.map(h => `<option value="${esc(h)}" ${(prev.suggested_map?.[tField] || '') === h ? 'selected' : ''}>${esc(h)}</option>`).join('')}
                    </select>
                  </div>
                `).join('')}
              </div>
            </details>
          ` : ''}

          <div class="table-wrap">
            <table class="data-table">
              <thead>
                <tr>
                  <th>#</th>
                  <th>NAMA / KODE</th>
                  <th>USERNAME / PROFIL</th>
                  <th>TIPE / PAKET</th>
                  <th>AKSI</th>
                  <th>KETERANGAN ANALISA</th>
                </tr>
              </thead>
              <tbody>
                ${(prev.preview_rows || []).map(r => {
                  const stCls = r._action === 'insert' ? 'badge-success' : (r._action === 'conflict' ? 'badge-gold' : 'badge-danger');
                  const mainTitle = r.full_name || r.name || r.code || '-';
                  const subId = r.pppoe_username || r.code || r.customer_code || '-';
                  const pkgInfo = r.package_name || r.mikrotik_profile || r.olt_name || '-';
                  return `
                  <tr>
                    <td class="mono">${r._row}</td>
                    <td><b>${esc(mainTitle)}</b>${r.phone ? `<div class="mono text-muted" style="font-size:11px;">${esc(r.phone)}</div>` : ''}</td>
                    <td class="mono" style="font-size:11.5px;">${esc(subId)}</td>
                    <td><span class="badge badge-info">${esc(r.service_type || r.category || prev.entity_type)}</span> <span style="font-size:11.5px;">${esc(pkgInfo)}</span></td>
                    <td><span class="badge ${stCls}">${esc((r._action || '').toUpperCase())}</span></td>
                    <td class="text-muted" style="font-size:11.5px;">${esc(r._reason || '')}</td>
                  </tr>
                  `;
                }).join('')}
              </tbody>
            </table>
          </div>
        </div>
      ` : ''}

      <!-- RIWAYAT MIGRASI & ROLLBACK -->
      <div class="card" style="padding:16px;">
        <div style="font-weight:800;font-size:14px;margin-bottom:10px;">ðŸ“œ Riwayat Batch Migrasi &amp; Rollback</div>
        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>NO. BATCH &amp; WAKTU</th>
                <th>SUMBER &amp; TARGET</th>
                <th>HASIL (BARU / UPD / SKIP / ERR)</th>
                <th>PETUGAS</th>
                <th>STATUS</th>
                <th class="text-right">AKSI</th>
              </tr>
            </thead>
            <tbody>
              ${logs.length ? logs.map(l => `
                <tr>
                  <td><b class="mono" style="color:var(--accent);">${esc(l.batch_no)}</b><div class="mono text-muted" style="font-size:11px;">${esc(l.created_at || '')}</div></td>
                  <td><b>${esc(l.source_system)}</b> (${esc((l.source_format || '').toUpperCase())}) â†’ <span class="badge badge-muted">${esc(l.entity_type)}</span></td>
                  <td class="mono" style="font-size:12px;">
                    <b style="color:var(--emerald);">+${l.inserted_count}</b> /
                    <b>${l.updated_count}</b> /
                    <span class="text-muted">${l.skipped_count}</span> /
                    <span style="color:${Number(l.error_count) > 0 ? 'var(--rose)' : 'inherit'};">${l.error_count}</span>
                  </td>
                  <td style="font-size:12px;">${esc(l.created_by || '-')}</td>
                  <td>${l.status === 'rolled_back' ? '<span class="badge badge-warning">â†© Rolled Back</span>' : '<span class="badge badge-success">âœ“ Selesai</span>'}</td>
                  <td class="text-right">
                    ${l.status !== 'rolled_back' && (Number(l.inserted_count) > 0 || (l.created_pkg_ids_json && l.created_pkg_ids_json !== '[]')) ? `
                      <button type="button" class="btn btn-danger btn-sm" onclick="Views.rollbackMigrationBatch(${l.id})">â†© Rollback</button>
                    ` : '<span class="text-muted" style="font-size:11px;">â€”</span>'}
                  </td>
                </tr>
              `).join('') : '<tr><td colspan="6" class="text-center text-muted" style="padding:26px;">Belum ada riwayat migrasi dari billing lain.</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  `;

  document.getElementById('migFileInput')?.addEventListener('change', (e) => {
    const f = e.target.files?.[0];
    if (!f) return;
    if (f.size > 8 * 1024 * 1024) {
      toast('Ukuran file maksimal 8 MB.', 'error');
      return;
    }
    const reader = new FileReader();
    reader.onload = () => {
      _migState.raw_content = String(reader.result || '');
      const box = document.getElementById('migRawBox');
      if (box) box.value = _migState.raw_content;
      toast(`File "${f.name}" dimuat (${Math.round(f.size / 1024)} KB). Klik Analisa & Preview.`, 'info');
    };
    reader.readAsText(f);
  });
}

function captureMigFormInputs() {
  const ent = document.getElementById('migEntitySel')?.value;
  if (ent) _migState.entity_type = ent;
  const cf = document.getElementById('migConflictSel')?.value;
  if (cf) _migState.conflict_mode = cf;
  const rtr = document.getElementById('migRouterSel')?.value;
  if (rtr !== undefined) _migState.router_id = rtr;
  const pkg = document.getElementById('migDefPkgSel')?.value;
  if (pkg !== undefined) _migState.default_package_id = pkg;
  const pop = document.getElementById('migPopSel')?.value;
  if (pop !== undefined) _migState.pop_id = pop;
  const fmt = document.getElementById('migFmtSel')?.value;
  if (fmt) _migState.source_format = fmt;
  const rawEl = document.getElementById('migRawBox');
  if (rawEl) _migState.raw_content = rawEl.value;
  _migState.auto_create_packages = document.getElementById('migAutoPkgChk')?.checked ? 1 : 0;
  _migState.sync_radius = document.getElementById('migSyncRadChk')?.checked ? 1 : 0;

  const mapEls = document.querySelectorAll('.mig-col-map');
  if (mapEls.length) {
    const cm = {};
    mapEls.forEach(sel => {
      const tf = sel.getAttribute('data-target-field');
      if (tf) cm[tf] = sel.value || '';
    });
    _migState.column_map = cm;
  }
}

function setMigrationSource(srcId) {
  captureMigFormInputs();
  _migState.source_system = srcId;
  _migState.source_format = 'auto';
  _migState.preview = null;
  _migState.column_map = {};
  if (srcId === 'mikrotik_live' && _migState.entity_type === 'odp') {
    _migState.entity_type = 'customers';
  }
  const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
  if (el) migration(el);
}

function onMigFieldChange() {
  const prevEnt = _migState.entity_type;
  captureMigFormInputs();
  if (prevEnt !== _migState.entity_type) {
    _migState.column_map = {};
    _migState.preview = null;
    const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
    if (el) migration(el);
  }
}

function loadMigrationSample() {
  captureMigFormInputs();
  let key = _migState.entity_type;
  if (key === 'customers') {
    if (_migState.source_system === 'mikrotik_rsc') key = 'mikrotik_rsc_customers';
    else if (_migState.source_system === 'freeradius_sql') key = 'freeradius_sql_customers';
    else key = 'rlradius_customers';
  }
  _migState.raw_content = SAMPLE_SNIPPETS[key] || SAMPLE_SNIPPETS.rlradius_customers;
  _migState.column_map = {};
  const box = document.getElementById('migRawBox');
  if (box) box.value = _migState.raw_content;
  toast('Contoh data dimuat. Klik "Analisa & Preview (Dry-Run Aman)" untuk melihat hasil pemetaan.', 'info');
}

async function runMigrationPreview() {
  captureMigFormInputs();
  try {
    const res = await api('migration_preview', {
      method: 'POST',
      body: {
        source_system: _migState.source_system,
        source_format: _migState.source_format,
        entity_type: _migState.entity_type,
        conflict_mode: _migState.conflict_mode,
        auto_create_packages: _migState.auto_create_packages,
        sync_radius: _migState.sync_radius,
        router_id: _migState.router_id,
        default_package_id: _migState.default_package_id,
        pop_id: _migState.pop_id,
        raw_content: _migState.raw_content,
        column_map: _migState.column_map,
      },
    });
    _migState.preview = res.data || null;
    _migState.lastResult = null;
    const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
    if (el) migration(el);
  } catch (err) { toast(err.message, 'error'); }
}

async function executeMigrationRun() {
  captureMigFormInputs();
  if (!confirm(`Jalankan migrasi nyata sekarang untuk data "${_migState.entity_type}"?`)) return;
  try {
    const res = await api('migration_execute', {
      method: 'POST',
      body: {
        source_system: _migState.source_system,
        source_format: _migState.source_format,
        entity_type: _migState.entity_type,
        conflict_mode: _migState.conflict_mode,
        auto_create_packages: _migState.auto_create_packages,
        sync_radius: _migState.sync_radius,
        router_id: _migState.router_id,
        default_package_id: _migState.default_package_id,
        pop_id: _migState.pop_id,
        raw_content: _migState.raw_content,
        column_map: _migState.column_map,
      },
    });
    _migState.lastResult = res.data || null;
    _migState.preview = null;
    toast(res.message || 'Migrasi berhasil dijalankan!', 'success');
    const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
    if (el) migration(el);
  } catch (err) { toast(err.message, 'error'); }
}

async function rollbackMigrationBatch(logId) {
  if (!confirm('Yakin Rollback batch migrasi ini? Semua data baru & akun FreeRADIUS dari batch ini akan dihapus bersih.')) return;
  try {
    const res = await api('migration_rollback', { method: 'POST', body: { id: logId } });
    _migState.lastResult = null;
    toast(res.message || 'Batch di-rollback.', 'warning');
    const el = document.getElementById('hubSubContent') || document.getElementById('viewContainer');
    if (el) migration(el);
  } catch (err) { toast(err.message, 'error'); }
}

export const exportsMap = {
  migration,
  setMigrationSource,
  onMigFieldChange,
  loadMigrationSample,
  runMigrationPreview,
  executeMigrationRun,
  rollbackMigrationBatch,
};
