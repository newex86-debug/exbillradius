import { api, esc, escJs, statusBadge, opticalBadge, toast, openModal, closeModal, navigate } from './shared.js?v=11.27';

let _tktTab = 'all';
let _tktCache = [];

function switchTicketTab(tab) {
  _tktTab = tab || 'all';
  const vc = document.getElementById('viewContainer');
  if (vc) tickets(vc);
}

async function tickets(el) {
  const res = await api('tickets');
  const all = res.data || [];
  _tktCache = all;

  const openCnt = all.filter(t => t.status === 'open').length;
  const procCnt = all.filter(t => t.status === 'in_progress').length;
  const resCnt = all.filter(t => t.status === 'resolved').length;
  const pickupOpenCnt = all.filter(t => t.category === 'Penarikan Perangkat' && !['resolved', 'closed'].includes(t.status)).length;

  const items = all.filter(t => {
    if (_tktTab === 'open') return t.status === 'open';
    if (_tktTab === 'in_progress') return t.status === 'in_progress';
    if (_tktTab === 'pickup') return t.category === 'Penarikan Perangkat' && !['resolved', 'closed'].includes(t.status);
    if (_tktTab === 'resolved') return ['resolved', 'closed'].includes(t.status);
    return true;
  });

  el.innerHTML = `
    <div class="card">
      <div class="toolbar" style="flex-wrap:wrap;gap:10px;">
        <div class="fin-tab-pills">
          <button type="button" class="fin-tab-pill ${_tktTab === 'all' ? 'active' : ''}" onclick="Views.switchTicketTab('all')"><span>Semua</span><span class="fin-tab-cnt">${all.length}</span></button>
          <button type="button" class="fin-tab-pill ${_tktTab === 'open' ? 'active' : ''}" onclick="Views.switchTicketTab('open')"><span>Terbuka</span><span class="fin-tab-cnt">${openCnt}</span></button>
          <button type="button" class="fin-tab-pill ${_tktTab === 'in_progress' ? 'active' : ''}" onclick="Views.switchTicketTab('in_progress')"><span>Diproses</span><span class="fin-tab-cnt">${procCnt}</span></button>
          <button type="button" class="fin-tab-pill ${_tktTab === 'pickup' ? 'active' : ''}" style="${_tktTab !== 'pickup' && pickupOpenCnt > 0 ? 'color:#b45309;' : ''}" onclick="Views.switchTicketTab('pickup')"><span>📦 Penarikan ONT</span><span class="fin-tab-cnt">${pickupOpenCnt}</span></button>
          <button type="button" class="fin-tab-pill ${_tktTab === 'resolved' ? 'active' : ''}" onclick="Views.switchTicketTab('resolved')"><span>Selesai</span><span class="fin-tab-cnt">${resCnt}</span></button>
        </div>
        <button class="btn btn-primary btn-sm" onclick="Views.openTicketModal()">+ Buat Tiket Gangguan</button>
      </div>
      <div class="table-wrap">
        <table class="data-table">
          <thead><tr><th>No Tiket &amp; Keluhan</th><th>Pelanggan &amp; Aset</th><th>Prioritas</th><th>Teknisi / SLA</th><th>Status</th><th class="text-right">Aksi Teknisi</th></tr></thead>
          <tbody>
            ${items.length ? items.map(t => {
              const isPickup = t.category === 'Penarikan Perangkat';
              const isClosed = ['resolved', 'closed'].includes(t.status);
              return `
              <tr>
                <td style="max-width:290px;">
                  <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                    <span class="mono" style="font-weight:700;color:var(--accent);">${esc(t.ticket_no)}</span>
                    ${isPickup ? '<span class="badge badge-warning" style="font-size:9.5px;padding:1px 6px;">📦 Penarikan ONT</span>' : ''}
                  </div>
                  <div style="font-weight:600;margin-top:2px;">${esc(t.subject)}</div>
                  <div class="text-muted" style="font-size:11.5px;">${esc(t.category)} • ${esc(t.description || '')}</div>
                  ${t.resolution_notes ? `<div class="text-muted" style="font-size:11px;margin-top:2px;color:var(--emerald);">✓ ${esc(t.resolution_notes)}</div>` : ''}
                </td>
                <td>
                  <div style="font-weight:600;cursor:pointer;color:var(--accent);" onclick="Views.openCustomerDrawer(${t.customer_id})">${esc(t.full_name)}</div>
                  <div class="text-muted" style="font-size:11.5px;">${esc(t.area || '-')} • ${opticalBadge(t.rx_power_dbm)}</div>
                  ${(t.ont_serial || t.static_ip || Number(t.odp_port || 0) > 0) ? `
                    <div class="mono text-muted" style="font-size:10.5px;margin-top:2px;">
                      ${t.ont_serial ? `SN: <b>${esc(t.ont_serial)}</b>` : ''}
                      ${t.static_ip ? ` • IP: ${esc(t.static_ip)}` : ''}
                      ${Number(t.odp_port || 0) > 0 ? ` • Port #${t.odp_port}` : ''}
                    </div>` : ''}
                </td>
                <td>${statusBadge(t.priority)}</td>
                <td style="font-size:12px;">
                  <div><b>${esc(t.assigned_to)}</b></div>
                  <div class="mono text-muted" style="font-size:11px;">SLA: ${esc(t.sla_deadline)}</div>
                </td>
                <td>${statusBadge(t.status)}</td>
                <td class="text-right" style="white-space:nowrap;">
                  ${isPickup && !isClosed ? `<button type="button" class="btn btn-emerald btn-sm" onclick="Views.openOntPickupModal(${t.id})" title="Tandai ONT Sudah Ditarik, Lepas IP/ODP &amp; Masukkan ke Stok Siap Pakai">📦 Sudah Ditarik → Stok</button>` : ''}
                  ${!isPickup && !isClosed && t.customer_id ? `<button type="button" class="btn btn-ghost btn-sm" onclick="Views.openReplaceOntModal(${t.customer_id}, ${t.id}, '${escJs(t.subject || 'ONT error / gangguan')}')" title="Ganti ONT Error (RMA Swap), Catat Stok &amp; Selesaikan Tiket">🔄 Ganti ONT</button>` : ''}
                  ${t.status === 'open' ? `<button class="btn btn-primary btn-sm" onclick="Views.updateTicketStatus(${t.id}, 'in_progress', '${escJs(t.assigned_to)}')">Proses</button>` : ''}
                  ${!isPickup && !isClosed ? `<button class="btn btn-emerald btn-sm" onclick="Views.updateTicketStatus(${t.id}, 'resolved', '${escJs(t.assigned_to)}')">Selesai</button>` : ''}
                  ${isClosed ? '<span class="text-muted">✓ Closed</span>' : ''}
                </td>
              </tr>`;
            }).join('') : '<tr><td colspan="6" class="text-center text-muted" style="padding:32px;">Tidak ada tiket pada kategori ini.</td></tr>'}
          </tbody>
        </table>
      </div>
    </div>
  `;
}

function openOntPickupModal(ticketId) {
  const t = (_tktCache || []).find(x => Number(x.id) === Number(ticketId));
  if (!t) {
    toast('Data tiket tidak ditemukan.', 'error');
    return;
  }
  const hasOdpOrIp = Boolean((t.odp_id && Number(t.odp_port || 0) > 0) || (t.static_ip && String(t.static_ip).trim() !== ''));

  openModal(`📦 Konfirmasi Penarikan ONT — ${esc(t.ticket_no)}`, `
    <form id="ontPickupForm">
      <input type="hidden" name="ticket_id" value="${t.id}">
      <input type="hidden" name="customer_id" value="${t.customer_id}">
      <div style="padding:11px 13px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);margin-bottom:12px;font-size:12px;">
        <div style="font-weight:800;font-size:13.5px;">${esc(t.full_name)} <span class="mono text-muted" style="font-size:11px;">(${esc(t.customer_code)})</span></div>
        <div class="text-muted" style="margin-top:2px;">Area: ${esc(t.area || '-')} • Model Tercatat: <b>${esc(t.ont_name || '-')}</b></div>
      </div>

      <div class="form-grid" style="gap:10px;">
        <div class="form-group">
          <label class="form-label">Serial Number (SN) ONT Ditarik</label>
          <input class="input mono" name="ont_serial" value="${esc(t.ont_serial || '')}" placeholder="Contoh: ZTEGC98A421F">
          <div class="text-muted" style="font-size:10.5px;margin-top:3px;">SN akan dipindahkan dari arsip pelanggan ke <b>Stok ONT Gudang POP</b>.</div>
        </div>
        <div class="form-group">
          <label class="form-label">Tipe / Model ONT</label>
          <input class="input" name="ont_name" value="${esc(t.ont_name || '')}" placeholder="ZTE F609 v3 / HG8245H5">
        </div>
        <div class="form-group">
          <label class="form-label">MAC Address</label>
          <input class="input mono" name="mac_address" value="${esc(t.mac_address || '')}" placeholder="AA:BB:CC:11:22:33">
        </div>
        <div class="form-group">
          <label class="form-label">Kondisi Fisik Perangkat *</label>
          <select class="input" name="condition_grade">
            <option value="good" selected>✅ Bagus — Masuk Stok Siap Pakai Ulang (Ready)</option>
            <option value="fair">🟡 Layak Pakai — Masuk Stok Siap Pakai Ulang (Ready)</option>
            <option value="faulty">⛔ Rusak / Mati — Masuk Arsip Afkir (Retired)</option>
          </select>
        </div>
      </div>

      <div style="padding:9px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);display:grid;gap:6px;margin-bottom:12px;font-size:12px;">
        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
          <input type="checkbox" name="release_odp" value="1" checked>
          <span>🔌 Pastikan Port ODP dilepas &amp; kapasitas ODP dihitung ulang ${Number(t.odp_port || 0) > 0 ? `(Saat ini #${t.odp_port})` : ''}</span>
        </label>
        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
          <input type="checkbox" name="release_static_ip" value="1" checked>
          <span>🌐 Pastikan IP Static dilepas ${t.static_ip ? `(<code class="mono">${esc(t.static_ip)}</code>)` : ''}</span>
        </label>
        ${!hasOdpOrIp ? '<div class="text-muted" style="font-size:11px;">ℹ ODP &amp; IP Static sudah terlepas saat Stop Permanen.</div>' : ''}
      </div>

      <div class="form-group">
        <label class="form-label">Catatan Penarikan Teknisi</label>
        <input class="input" name="notes" placeholder="Contoh: Modem + adaptor lengkap diterima di gudang POP">
      </div>

      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-emerald">✓ Selesaikan Tiket &amp; Masuk Stok ONT</button>
      </div>
    </form>
  `, 580);

  document.getElementById('ontPickupForm')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const body = Object.fromEntries(fd.entries());
    body.ticket_id = Number(body.ticket_id);
    body.customer_id = Number(body.customer_id);
    body.release_odp = fd.has('release_odp') ? 1 : 0;
    body.release_static_ip = fd.has('release_static_ip') ? 1 : 0;
    try {
      const res = await api('ticket_ont_pickup', { method: 'POST', body });
      closeModal();
      toast(res.message, 'success');
      window.App?.prefetchReferenceData?.().catch(() => {});
      const vc = document.getElementById('viewContainer');
      if (vc) tickets(vc);
      else navigate('tickets');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function openTicketModal() {
  const custRes = await api('customers');
  const custs = custRes.data.items || [];
  openModal('Buat Tiket Gangguan / Pemasangan', `
    <form id="tktForm">
      <div class="form-grid">
        <div class="form-group full"><label class="form-label">Pelanggan *</label>
          <select class="input" name="customer_id" required>
            ${custs.map(c => `<option value="${c.id}">${esc(c.customer_code)} — ${esc(c.full_name)} (${esc(c.area)})</option>`).join('')}
          </select>
        </div>
        <div class="form-group"><label class="form-label">Kategori</label>
          <select class="input" name="category">
            <option>LOS Merah / Putus</option>
            <option>Koneksi Lambat / Ping Tinggi</option>
            <option>Redaman Tinggi</option>
            <option>Upgrade Paket</option>
            <option>Relokasi / Pindah ODP</option>
            <option>Penarikan Perangkat</option>
          </select>
        </div>
        <div class="form-group"><label class="form-label">Prioritas SLA</label>
          <select class="input" name="priority">
            <option value="urgent">Urgent (SLA 4 Jam)</option>
            <option value="high" selected>High (SLA 8 Jam)</option>
            <option value="normal">Normal (SLA 24 Jam)</option>
            <option value="low">Low (SLA 48 Jam)</option>
          </select>
        </div>
        <div class="form-group full"><label class="form-label">Judul Gangguan *</label><input class="input" name="subject" required placeholder="Contoh: ONT LOS merah pasca hujan"></div>
        <div class="form-group"><label class="form-label">Teknisi Ditugaskan</label><input class="input" name="assigned_to" value="Budi Santoso"></div>
        <div class="form-group full"><label class="form-label">Detail Laporan</label><textarea class="input" name="description"></textarea></div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:10px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button type="submit" class="btn btn-primary">Terbitkan Tiket</button>
      </div>
    </form>
  `);
  document.getElementById('tktForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const res = await api('ticket_create', { method: 'POST', body: Object.fromEntries(new FormData(e.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      navigate('tickets');
    } catch (err) { toast(err.message, 'error'); }
  });
}

async function updateTicketStatus(id, status, assignedTo) {
  try {
    const res = await api('ticket_update', {
      method: 'POST',
      body: { id, status, assigned_to: assignedTo, resolution_notes: status === 'resolved' ? 'Diselesaikan & sinyal normal kembali.' : '' },
    });
    toast(res.message, 'success');
    window.App?.prefetchReferenceData?.().catch(() => {});
    const vc = document.getElementById('viewContainer');
    if (vc) tickets(vc);
    else navigate('tickets');
  } catch (err) { toast(err.message, 'error'); }
}

export const exportsMap = {
  tickets,
  switchTicketTab,
  openTicketModal,
  updateTicketStatus,
  openOntPickupModal,
};
