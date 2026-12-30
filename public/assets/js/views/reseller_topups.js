/**
 * VizBill — Riwayat Isi Saldo Mitra (Persetujuan Top-Up Portal, Isi Saldo Deposit & Mutasi Buku Besar)
 */
import { api, fmtRp, esc, escJs, toast, openModal, closeModal, isFinFilterOpen, renderFinFilterToggle } from './shared.js?v=11.64';

let _rtTab = 'ledger';
let _rtFilters = { reseller_id: '', tx_type: 'all', date_from: '', date_to: '', q: '' };
let _rtCache = { kpis: {}, pending_requests: [], requests: [], ledger: [], resellers: [] };

function fmtRtDate(dt) {
  if (!dt) return '-';
  const d = String(dt).slice(0, 10).split('-');
  if (d.length !== 3) return dt;
  const m = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  return `${Number(d[2])} ${m[Math.max(0, Number(d[1]) - 1)] || d[1]} ${d[0]}`;
}

export async function reseller_topups(el, forcedTab = null) {
  if (forcedTab) _rtTab = forcedTab;
  const res = await api('reseller_topups', {
    params: {
      reseller_id: _rtFilters.reseller_id,
      tx_type: _rtFilters.tx_type,
      date_from: _rtFilters.date_from,
      date_to: _rtFilters.date_to,
      q: _rtFilters.q,
    },
  });
  const d = res.data || {};
  _rtCache = d;
  const k = d.kpis || {};
  const pendingReqs = d.pending_requests || [];
  const requests = d.requests || [];
  const ledger = d.ledger || [];
  const resellers = d.resellers || [];

  const sbTopup = document.getElementById('badgeTopupPending');
  if (sbTopup) {
    const cnt = Number(k.pending_count || 0);
    sbTopup.textContent = cnt;
    sbTopup.style.display = cnt > 0 ? 'inline-flex' : 'none';
  }

  const activeFilterCnt = [
    Boolean(_rtFilters.reseller_id),
    _rtFilters.tx_type !== 'all',
    Boolean(_rtFilters.date_from),
    Boolean(_rtFilters.date_to),
  ].filter(Boolean).length;
  const filterOpen = isFinFilterOpen('rt');

  const csvParams = new URLSearchParams({
    action: 'reseller_topups_csv',
    reseller_id: _rtFilters.reseller_id,
    tx_type: _rtFilters.tx_type,
    date_from: _rtFilters.date_from,
    date_to: _rtFilters.date_to,
    q: _rtFilters.q,
  }).toString();

  const saldoMasuk = Number(k.total_saldo_masuk || k.total_topup_in || 0);
  const saldoTerpakai = Number(k.total_saldo_terpakai || 0);
  const reqDoneCnt = requests.filter(r => r.status !== 'pending').length;

  el.innerHTML = `
    <div class="fin-page">
      ${pendingReqs.length ? `
      <div class="card" style="padding:12px 14px;border-color:rgba(138,90,20,0.35);background:rgba(217,119,6,0.06);margin-bottom:12px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;flex-wrap:wrap;gap:6px;">
          <b style="font-size:12.5px;color:#92400e;">⏳ ${pendingReqs.length} Pengajuan Top-Up Menunggu Persetujuan (${fmtRp(k.pending_amount || 0)})</b>
          <span class="text-muted" style="font-size:11px;">Setelah disetujui, saldo mitra bertambah &amp; otomatis tercatat ke Buku Kas Global.</span>
        </div>
        <div style="display:flex;flex-direction:column;gap:6px;">
          ${pendingReqs.map(rq => `
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;padding:8px 10px;border-radius:8px;background:var(--bg-card);border:1px solid var(--border);flex-wrap:wrap;">
              <div style="display:flex;align-items:center;gap:10px;font-size:12px;">
                ${safeTopupProof(rq.proof_url) ? `<img src="${esc(safeTopupProof(rq.proof_url))}" alt="Bukti" style="width:38px;height:38px;object-fit:cover;border-radius:6px;border:1px solid var(--border);cursor:pointer;flex-shrink:0;" onclick="Views.openTopupProofModal(${rq.id})">` : ''}
                <div>
                  <span class="mono" style="font-weight:800;color:var(--accent);">${esc(rq.request_no)}</span>
                  • <b>${esc(rq.reseller_name)}</b> (${esc(rq.reseller_code)})
                  • <b class="mono" style="color:var(--emerald);">${fmtRp(rq.amount)}</b>
                  <div class="text-muted" style="font-size:11px;">${esc(rq.bank_channel || 'Transfer Bank')} • Pengirim: ${esc(rq.sender_name || '-')}${rq.transfer_note ? ` • ${esc(rq.transfer_note)}` : ''}</div>
                </div>
              </div>
              <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                ${safeTopupProof(rq.proof_url)
                  ? `<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.openTopupProofModal(${rq.id})">📷 Bukti TF</button>`
                  : `<span class="badge badge-muted inv-tag-xs">⚠ Tanpa Bukti</span>`}
                <button type="button" class="btn btn-emerald btn-sm inv-btn-xs" onclick="Views.reviewTopupRequestItem(${rq.id}, 'approve', '${escJs(rq.request_no)}')">✓ Setujui Top-Up</button>
                <button type="button" class="btn btn-danger btn-sm inv-btn-xs" onclick="Views.reviewTopupRequestItem(${rq.id}, 'reject', '${escJs(rq.request_no)}')">✕ Tolak</button>
              </div>
            </div>
          `).join('')}
        </div>
      </div>` : ''}

      <div class="ex-banner-top">
        <div style="display:flex;align-items:center;gap:12px;">
          <div style="width:38px;height:38px;border-radius:10px;background:#0f172a;color:#38bdf8;display:inline-flex;align-items:center;justify-content:center;font-size:16px;flex-shrink:0;">💳</div>
          <div>
            <b style="font-size:14px;">Riwayat Saldo &amp; Keuangan Reseller</b>
            <div class="text-muted" style="font-size:11.5px;">Mutasi dompet reseller, pembelian voucher, loket biller, dan kasbon</div>
          </div>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <a class="btn btn-ghost btn-sm" href="api.php?${csvParams}" target="_blank">⬇ CSV</a>
          <button type="button" class="btn btn-sm" style="background:#0f172a;color:#fff;" onclick="Views.openTopupDirectModal()">+ Isi Saldo Manual</button>
        </div>
      </div>

      <div class="ex-kpi-row ex-kpi-4">
        <div class="ex-kpi-card ex-kpi-dark" onclick="App.navigate('reseller_partners')">
          <div>
            <div class="ex-kpi-lbl">TOTAL SALDO BEREDAR</div>
            <div class="ex-kpi-val">${fmtRp(k.total_deposit_balance || 0)}</div>
            <div class="ex-kpi-sub">Aktif di ${Number(k.active_balance_agents || 0)} reseller</div>
          </div>
          <div class="ex-kpi-ico">💼</div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#10b981;" onclick="Views.switchTopupTab('ledger')">
          <div>
            <div class="ex-kpi-lbl">TOTAL SALDO MASUK</div>
            <div class="ex-kpi-val" style="color:var(--emerald);">+ ${fmtRp(saldoMasuk)}</div>
            <div class="ex-kpi-sub">${Number(k.kasbon_unpaid_count || 0) > 0 ? `Piutang Kasbon: ${fmtRp(k.kasbon_unpaid_amount || 0)}` : 'Kasbon, Tunai & Gateway'}</div>
          </div>
          <div class="ex-kpi-ico">↑</div>
        </div>
        <div class="ex-kpi-card" style="--ex-accent:#f43f5e;" onclick="Views.switchTopupTab('ledger')">
          <div>
            <div class="ex-kpi-lbl">SALDO TERPAKAI</div>
            <div class="ex-kpi-val" style="color:var(--rose);">- ${fmtRp(saldoTerpakai)}</div>
            <div class="ex-kpi-sub">Voucher &amp; Tagihan Loket</div>
          </div>
          <div class="ex-kpi-ico">↓</div>
        </div>
        <div class="ex-kpi-card ${_rtTab === 'requests' ? 'is-active' : ''}" style="--ex-accent:#f59e0b;" onclick="Views.switchTopupTab('requests')">
          <div>
            <div class="ex-kpi-lbl">PERMINTAAN PENDING</div>
            <div class="ex-kpi-val" style="color:#d97706;">${Number(k.pending_count || 0)} <span style="font-size:12px;font-weight:700;">Pengajuan</span></div>
            <div class="ex-kpi-sub">${reqDoneCnt} Selesai • ${requests.length} Total</div>
          </div>
          <div class="ex-kpi-ico">🕒</div>
        </div>
      </div>

      <div class="ex-ch-tabs">
        <button type="button" class="ex-ch-pill ${_rtTab === 'ledger' ? 'is-active' : ''}" onclick="Views.switchTopupTab('ledger')">
          <span>💳 Mutasi Saldo (Kredit &amp; Debit)</span><span class="ex-ch-cnt">${ledger.length}</span>
        </button>
        <button type="button" class="ex-ch-pill ${_rtTab === 'requests' ? 'is-active' : ''}" onclick="Views.switchTopupTab('requests')">
          <span>🧾 Permintaan &amp; Top Up Saldo</span><span class="ex-ch-cnt">${requests.length}</span>
        </button>
      </div>

      ${_rtTab === 'ledger' ? `
      <div class="ex-filter-bar">
        <div class="ex-search-wrap">
          <span class="ex-search-ico">🔍</span>
          <input id="rtQueryInp" class="input" placeholder="Cari keterangan, kode ref, nama..." value="${esc(_rtFilters.q)}" onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyTopupFilters();}">
        </div>
        ${renderFinFilterToggle('rt', 'rtFilterPanel', 'rtFilterToggleBtn', 'rtQuickResetBtn', activeFilterCnt, 'Views.resetTopupFilters()')}
      </div>
      <div id="rtFilterPanel" class="fin-filter-panel ${filterOpen ? '' : 'is-hidden'}" style="margin-bottom:12px;">
        <div class="fin-filter-grid">
          <div>
            <label class="fin-filter-lbl">Mitra Reseller / Biller</label>
            <select id="rtResSel" class="input" onchange="Views.applyTopupFilters()">
              <option value="">Semua Mitra</option>
              ${resellers.map(r => `<option value="${r.id}" ${String(_rtFilters.reseller_id) === String(r.id) ? 'selected' : ''}>${esc(r.name)} (${esc(r.code)})</option>`).join('')}
            </select>
          </div>
          <div>
            <label class="fin-filter-lbl">Jenis Mutasi</label>
            <select id="rtTypeSel" class="input" onchange="Views.applyTopupFilters()">
              <option value="all" ${_rtFilters.tx_type === 'all' ? 'selected' : ''}>Semua Mutasi (Kredit &amp; Debit)</option>
              <option value="topup_only" ${_rtFilters.tx_type === 'topup_only' ? 'selected' : ''}>Isi Saldo, Koreksi &amp; Pelunasan</option>
              <option value="topup" ${_rtFilters.tx_type === 'topup' ? 'selected' : ''}>Hanya Top-Up Deposit</option>
              <option value="adjustment" ${_rtFilters.tx_type === 'adjustment' ? 'selected' : ''}>Hanya Penyesuaian Saldo</option>
              <option value="settlement" ${_rtFilters.tx_type === 'settlement' ? 'selected' : ''}>Pelunasan Kasbon / Konsinyasi</option>
            </select>
          </div>
          <div>
            <label class="fin-filter-lbl">Dari Tanggal</label>
            <input id="rtFromInp" type="date" class="input mono" value="${esc(_rtFilters.date_from)}" onchange="Views.applyTopupFilters()">
          </div>
          <div>
            <label class="fin-filter-lbl">Sampai Tanggal</label>
            <input id="rtToInp" type="date" class="input mono" value="${esc(_rtFilters.date_to)}" onchange="Views.applyTopupFilters()">
          </div>
        </div>
        <div style="display:flex;justify-content:flex-end;gap:6px;">
          <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyTopupFilters()">Terapkan</button>
          <button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetTopupFilters()">↺ Reset</button>
        </div>
      </div>` : ''}

      <div class="card" style="padding:12px 14px;">
        ${_rtTab === 'ledger' ? `
          <div class="table-wrap">
            <table class="data-table gcb-table">
              <thead>
                <tr>
                  <th>WAKTU &amp; TANGGAL</th>
                  <th>RESELLER</th>
                  <th>TIPE</th>
                  <th>NOMINAL</th>
                  <th>KETERANGAN &amp; REFERENSI</th>
                  <th class="text-right">AKSI</th>
                </tr>
              </thead>
              <tbody>
                ${ledger.length ? ledger.map(r => {
                  const isDebit = r.direction === 'debit';
                  const waPhone = String(r.reseller_phone || '').replace(/\D+/g, '').replace(/^0/, '62');
                  const canDelete = !['voucher_purchase', 'bill_payment', 'bill_settlement', 'kasbon_repay'].includes(String(r.tx_type || '')) && r.reference_type !== 'reseller_bill_payment';
                  return `
                    <tr>
                      <td style="white-space:nowrap;">
                        <div style="font-weight:700;font-size:12.5px;">${esc(fmtRtDate(r.created_at))}</div>
                        <div class="text-muted mono" style="font-size:10.5px;">${esc(String(r.created_at || '').slice(11, 16).replace(':', '.'))} WIB</div>
                      </td>
                      <td>
                        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                          <b style="font-size:12.5px;">${esc(r.reseller_name)}</b>
                          ${r.reseller_area ? `<span class="badge badge-info inv-tag-xs">${esc(r.reseller_area)}</span>` : ''}
                        </div>
                        <div class="mono text-muted" style="font-size:10.5px;display:flex;align-items:center;gap:6px;">
                          <span>${esc(r.reseller_phone || r.reseller_code)}</span>
                          ${waPhone ? `<a href="https://wa.me/${waPhone}" target="_blank" style="color:var(--emerald);font-weight:700;text-decoration:none;">🟢 WA</a>` : ''}
                        </div>
                      </td>
                      <td>
                        <span class="badge ${isDebit ? 'badge-danger' : 'badge-success'} inv-tag-xs">${isDebit ? '− - DEBIT (Keluar)' : '+ KREDIT (Masuk)'}</span>
                      </td>
                      <td class="mono" style="font-weight:800;white-space:nowrap;color:${isDebit ? 'var(--rose)' : 'var(--emerald)'};">${isDebit ? '-' : '+'} ${fmtRp(r.net_amount)}</td>
                      <td>
                        <div style="font-size:12px;font-weight:600;">${esc(r.notes || r.tx_type || '-')}</div>
                        <div style="display:flex;align-items:center;gap:5px;flex-wrap:wrap;margin-top:3px;">
                          ${r.reference_code ? `<span class="badge badge-muted mono inv-tag-xs">Ref: ${esc(r.reference_code)}</span>` : `<span class="badge badge-muted mono inv-tag-xs">${esc(r.tx_no)}</span>`}
                          ${r.tx_type === 'topup' && r.reference_type === 'reseller_bill' ? `<span class="badge ${r.status === 'completed' ? 'badge-success' : 'badge-warning'} inv-tag-xs">${r.status === 'completed' ? '✓ Kasbon Lunas' : '⏳ Kasbon'}</span>` : ''}
                          ${r.bill_due_date ? `<span class="badge badge-muted inv-tag-xs">Tempo: ${esc(r.bill_due_date)}</span>` : ''}
                        </div>
                      </td>
                      <td class="text-right" style="white-space:nowrap;">
                        <div style="display:inline-flex;gap:4px;">
                          <button type="button" class="btn btn-emerald btn-sm inv-btn-xs" onclick="Views.openTopupDirectModal(${r.reseller_id}, 'topup')">+ Isi Saldo</button>
                          <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.openTopupDirectModal(${r.reseller_id}, 'adjustment_credit')">✎ Koreksi</button>
                          ${canDelete ? `<button type="button" class="btn btn-danger btn-sm inv-btn-xs" onclick="Views.deleteTopupTxItem(${r.id}, '${escJs(r.tx_no)}')">🗑 Hapus</button>` : ''}
                        </div>
                      </td>
                    </tr>`;
                }).join('') : '<tr><td colspan="6" class="text-center text-muted" style="padding:32px;">Belum ada riwayat isi saldo pada filter ini.</td></tr>'}
              </tbody>
            </table>
          </div>
        ` : `
          <div class="table-wrap">
            <table class="data-table gcb-table">
              <thead>
                <tr>
                  <th>No Pengajuan &amp; Tanggal</th>
                  <th>Mitra</th>
                  <th>Bank &amp; Pengirim</th>
                  <th>Bukti Transfer</th>
                  <th class="text-right">Nominal</th>
                  <th>Status</th>
                  <th class="text-right">Aksi</th>
                </tr>
              </thead>
              <tbody>
                ${requests.length ? requests.map(rq => `
                  <tr>
                    <td>
                      <div class="mono" style="font-weight:700;color:var(--accent);">${esc(rq.request_no)}</div>
                      <div class="text-muted mono" style="font-size:10.5px;">${esc(String(rq.created_at || '').slice(0, 16))}</div>
                    </td>
                    <td>
                      <div style="font-weight:700;">${esc(rq.reseller_name)}</div>
                      <div class="text-muted mono" style="font-size:10.5px;">${esc(rq.reseller_code)} • Saldo kini: ${fmtRp(rq.current_balance)}</div>
                    </td>
                    <td>
                      <div style="font-weight:600;font-size:12px;">${esc(rq.bank_channel || '-')}</div>
                      <div class="text-muted" style="font-size:11px;">Pengirim: ${esc(rq.sender_name || '-')}${rq.transfer_note ? ` • ${esc(rq.transfer_note)}` : ''}</div>
                    </td>
                    <td>
                      ${safeTopupProof(rq.proof_url) ? `
                        <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.openTopupProofModal(${rq.id})">📷 Lihat Bukti</button>
                      ` : '<span class="badge badge-muted inv-tag-xs">—</span>'}
                    </td>
                    <td class="text-right mono" style="font-weight:800;color:var(--emerald);">${fmtRp(rq.amount)}</td>
                    <td>
                      ${rq.status === 'pending'
                        ? '<span class="badge badge-warning inv-tag-xs">⏳ MENUNGGU</span>'
                        : (rq.status === 'approved'
                          ? `<span class="badge badge-success inv-tag-xs">✓ DISETUJUI</span><div class="text-muted" style="font-size:10px;">Oleh ${esc(rq.reviewed_by || '-')}</div>`
                          : `<span class="badge badge-danger inv-tag-xs">✕ DITOLAK</span><div class="text-muted" style="font-size:10px;">Oleh ${esc(rq.reviewed_by || '-')}${rq.reject_reason ? ` • ${esc(rq.reject_reason)}` : ''}</div>`)}
                    </td>
                    <td class="text-right">
                      ${rq.status === 'pending' ? `
                        <button type="button" class="btn btn-emerald btn-sm inv-btn-xs" onclick="Views.reviewTopupRequestItem(${rq.id}, 'approve', '${escJs(rq.request_no)}')">✓ Setujui</button>
                        <button type="button" class="btn btn-danger btn-sm inv-btn-xs" onclick="Views.reviewTopupRequestItem(${rq.id}, 'reject', '${escJs(rq.request_no)}')">✕ Tolak</button>
                      ` : '<span class="text-muted" style="font-size:11px;">Selesai</span>'}
                    </td>
                  </tr>
                `).join('') : '<tr><td colspan="7" class="text-center text-muted" style="padding:32px;">Belum ada pengajuan top-up dari portal mitra.</td></tr>'}
              </tbody>
            </table>
          </div>
        `}
      </div>
    </div>
  `;
}

function switchTopupTab(tab) {
  _rtTab = tab;
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) reseller_topups(vc);
}

function applyTopupFilters() {
  _rtFilters = {
    q: (document.getElementById('rtQueryInp')?.value || '').trim(),
    reseller_id: document.getElementById('rtResSel')?.value || '',
    tx_type: document.getElementById('rtTypeSel')?.value || 'all',
    date_from: document.getElementById('rtFromInp')?.value || '',
    date_to: document.getElementById('rtToInp')?.value || '',
  };
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) reseller_topups(vc);
}

function resetTopupFilters() {
  _rtFilters = { reseller_id: '', tx_type: 'all', date_from: '', date_to: '', q: '' };
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) reseller_topups(vc);
}

async function deleteTopupTxItem(txId, txNo) {
  if (!confirm(`Hapus & kembalikan mutasi saldo ${txNo}?\n\nSaldo mitra akan dikembalikan sesuai mutasi sebelumnya (dan tagihan kasbon terkait dibatalkan jika belum ada setoran).`)) return;
  try {
    const res = await api('reseller_tx_delete', { method: 'POST', params: { id: txId }, body: { id: txId } });
    toast(res.message, 'warning');
    window.App?.refreshNavBadges?.();
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) reseller_topups(vc);
  } catch (err) { toast(err.message, 'error'); }
}

function openTopupDirectModal(preselectResellerId = null, preselectTxType = 'topup') {
  const list = (_rtCache.resellers || []).filter(r => r.status === 'active');
  if (!list.length) {
    toast('Belum ada Mitra Reseller / Biller aktif. Daftarkan mitra terlebih dahulu.', 'warning');
    return;
  }
  const defaultDue = new Date(Date.now() + 2 * 86400000).toISOString().slice(0, 10);
  const defaultPic = window.App?.state?.user?.full_name || 'Admin';
  const preSelAgent = list.find(r => Number(r.id) === Number(preselectResellerId || 0)) || list[0];
  openModal('💳 Isi Saldo / Penyesuaian Deposit Mitra', `
    <form id="rtDirectTopupForm">
      <div class="form-grid">
        <div class="form-group full">
          <label class="form-label">Pilih Mitra Reseller / Biller *</label>
          <select id="rtAgentSel" class="input" name="reseller_id" required>
            ${list.map(r => `<option value="${r.id}" data-bal="${r.balance}" data-area="${esc(r.area || '')}" ${Number(preselectResellerId || 0) === Number(r.id) ? 'selected' : ''}>${esc(r.name)} (${esc(r.code)}) — Saldo: ${fmtRp(r.balance)}</option>`).join('')}
          </select>
        </div>
        <div class="form-group full">
          <label class="form-label">Jenis Mutasi *</label>
          <select id="rtMutType" class="input" name="tx_type">
            <option value="topup" ${preselectTxType === 'topup' ? 'selected' : ''}>💳 Top-Up Deposit Tunai / Transfer (+ Masuk Buku Kas Global)</option>
            <option value="topup_kasbon" ${preselectTxType === 'topup_kasbon' ? 'selected' : ''}>⏳ Isi Saldo Kasbon / Tempo (Masuk Penagihan Reseller)</option>
            <option value="settlement" ${preselectTxType === 'settlement' ? 'selected' : ''}>💵 Koreksi Setoran Saldo (+ Kredit)</option>
            <option value="adjustment_credit" ${preselectTxType === 'adjustment_credit' ? 'selected' : ''}>⚖ Koreksi Tambah Saldo (+ Kredit)</option>
            <option value="adjustment_debit" ${preselectTxType === 'adjustment_debit' ? 'selected' : ''}>⚖ Koreksi Potong Saldo (- Debit)</option>
          </select>
        </div>
        <div class="form-group" id="rtPayMethodWrap">
          <label class="form-label">Metode Pembayaran</label>
          <select id="rtPayMethodSel" class="input" name="payment_method">
            <option value="Cash / Tunai">💵 Cash / Tunai</option>
            <option value="Transfer">🏦 Transfer</option>
            <option value="Kasbon / Tempo" hidden>⏳ Kasbon / Tempo (Bayar Nanti)</option>
          </select>
        </div>
        <div class="form-group" id="rtDueDateWrap">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;gap:6px;">
            <label class="form-label" style="margin:0;">Tanggal Jatuh Tempo</label>
            <button type="button" id="rtUseKasbonBtn" class="btn btn-ghost btn-sm inv-btn-xs" style="font-size:10px;padding:1px 6px;color:#b45309;border-color:rgba(217,119,6,0.35);">⏳ Pakai Kasbon</button>
          </div>
          <input id="rtDueDateInp" type="date" class="input mono" name="due_date" value="${esc(defaultDue)}" disabled>
        </div>
        <div class="form-group" id="rtCollectorWrap" style="display:none;">
          <label class="form-label">Nama Penagih / PIC <span class="text-muted" style="font-size:10px;font-weight:600;">🔒 Sesuai Akun</span></label>
          <input class="input" name="collector_name" value="${esc(defaultPic)}" readonly style="background:var(--bg-elevated);color:var(--text-secondary);cursor:not-allowed;" title="Terkunci sesuai akun login">
        </div>
        <div class="form-group" id="rtAreaWrap" style="display:none;">
          <label class="form-label">Wilayah / Area Penagihan</label>
          <input id="rtAreaInp" class="input" name="area" value="${esc(preSelAgent?.area || '')}" placeholder="Otomatis dari profil mitra">
        </div>
        <div class="form-group full">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;flex-wrap:wrap;gap:4px;">
            <label class="form-label" style="margin:0;">Nominal (Rp) *</label>
            <div style="display:flex;gap:4px;flex-wrap:wrap;">
              ${[100000, 250000, 500000, 1000000, 2000000, 5000000].map(n => `<button type="button" class="btn btn-ghost btn-sm inv-btn-xs" data-rtamt="${n}">${(n / 1000).toLocaleString('id-ID')}rb</button>`).join('')}
            </div>
          </div>
          <input id="rtDirectAmt" type="number" class="input mono" min="1000" step="1000" name="amount" value="500000" required>
        </div>
        <div class="form-group full">
          <label class="form-label">Catatan / Referensi Bukti Transfer</label>
          <input id="rtNotesInp" class="input" name="notes" placeholder="Contoh: Top-up transfer masuk BCA">
        </div>
        <div id="rtKasbonHint" class="form-group full" style="display:none;padding:9px 12px;border-radius:10px;background:rgba(217,119,6,0.08);border:1px solid rgba(217,119,6,0.28);font-size:11.5px;color:#92400e;line-height:1.45;margin-bottom:0;">
          <b>⏳ Mode Penagihan Kasbon:</b> Saldo deposit mitra langsung bertambah saat ini, dan tagihan piutang otomatis masuk ke <b>Penagihan Reseller</b> sesuai <b>Tanggal Jatuh Tempo</b> &amp; <b>PIC</b>. Dana masuk ke <b>Buku Kas Global</b> setelah dibayar &amp; divalidasi di <b>Pelunasan Reseller</b>.
        </div>
        <div class="form-group full" style="padding:10px 12px;border-radius:10px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.24);display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:0;">
          <span style="font-size:12px;">Estimasi Saldo Mitra Setelah Mutasi:</span>
          <b id="rtDirectPreview" class="mono" style="font-size:15px;color:var(--emerald);white-space:nowrap;flex-shrink:0;">Rp 0</b>
        </div>
      </div>
      <div class="modal-footer-bar">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Batal</button>
        <button id="rtSubmitBtn" type="submit" class="btn btn-emerald">✓ Proses Isi Saldo</button>
      </div>
    </form>
  `, 580);

  const form = document.getElementById('rtDirectTopupForm');
  const selAg = document.getElementById('rtAgentSel');
  const selTp = document.getElementById('rtMutType');
  const paySel = document.getElementById('rtPayMethodSel');
  const dueInp = document.getElementById('rtDueDateInp');
  const useKasBtn = document.getElementById('rtUseKasbonBtn');
  const colWrap = document.getElementById('rtCollectorWrap');
  const areaWrap = document.getElementById('rtAreaWrap');
  const areaInp = document.getElementById('rtAreaInp');
  const inpAm = document.getElementById('rtDirectAmt');
  const inpNotes = document.getElementById('rtNotesInp');
  const out = document.getElementById('rtDirectPreview');
  const kasHint = document.getElementById('rtKasbonHint');
  const submitBtn = document.getElementById('rtSubmitBtn');

  useKasBtn?.addEventListener('click', () => {
    if (selTp) {
      selTp.value = selTp.value === 'topup_kasbon' ? 'topup' : 'topup_kasbon';
      syncPreview();
      if (selTp.value === 'topup_kasbon') dueInp?.focus();
    }
  });

  selAg?.addEventListener('change', () => {
    const a = selAg?.selectedOptions?.[0]?.dataset?.area || '';
    if (areaInp) areaInp.value = a;
  });

  const syncPreview = () => {
    const isKasbon = selTp?.value === 'topup_kasbon';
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
    if (inpNotes) {
      inpNotes.placeholder = isKasbon
        ? 'Contoh: Isi saldo kasbon tempo 2 hari'
        : 'Contoh: Top-up transfer masuk BCA';
    }
    if (submitBtn) {
      submitBtn.textContent = isKasbon ? '⏳ Proses Isi Saldo Kasbon' : '✓ Proses Isi Saldo';
    }
    const curBal = Number(selAg?.selectedOptions?.[0]?.dataset?.bal || 0);
    const amt = Math.max(0, Number(inpAm?.value || 0));
    const after = selTp?.value === 'adjustment_debit' ? (curBal - amt) : (curBal + amt);
    if (out) {
      out.textContent = fmtRp(after);
      out.style.color = after < 0 ? 'var(--rose)' : 'var(--emerald)';
    }
  };
  selAg?.addEventListener('change', syncPreview);
  selTp?.addEventListener('change', syncPreview);
  inpAm?.addEventListener('input', syncPreview);
  form.querySelectorAll('[data-rtamt]').forEach(b => b.addEventListener('click', () => { inpAm.value = b.dataset.rtamt; syncPreview(); }));
  syncPreview();

  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const origTxt = submitBtn ? submitBtn.textContent : '✓ Proses Isi Saldo';
    if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = '⏳ Memproses...'; }
    try {
      const res = await api('reseller_topup', { method: 'POST', body: Object.fromEntries(new FormData(ev.target).entries()) });
      closeModal();
      toast(res.message, 'success');
      window.App?.refreshNavBadges?.();
      const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
      if (vc) reseller_topups(vc);
    } catch (err) {
      toast(err.message, 'error');
      if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = origTxt; }
    }
  });
}

function safeTopupProof(url) {
  const u = String(url || '').trim();
  return u.startsWith('uploads/reseller_topup_proofs/') ? u : '';
}

function openTopupProofModal(reqId) {
  const rq = (_rtCache.requests || []).find(x => Number(x.id) === Number(reqId));
  if (!rq) return;
  const proof = safeTopupProof(rq.proof_url);
  const newBal = Number(rq.current_balance || 0) + Number(rq.amount || 0);
  openModal(`📷 Verifikasi Bukti Transfer — ${esc(rq.request_no)}`, `
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:12px;">
      <div style="padding:10px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12px;">
        <div class="text-muted" style="font-size:10.5px;">Mitra Pengaju</div>
        <div style="font-weight:800;">${esc(rq.reseller_name)}</div>
        <div class="mono text-muted" style="font-size:11px;">${esc(rq.reseller_code)} • Saldo kini: ${fmtRp(rq.current_balance)}</div>
      </div>
      <div style="padding:10px 12px;border-radius:10px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.25);font-size:12px;">
        <div class="text-muted" style="font-size:10.5px;">Nominal &amp; Estimasi Setelah ACC</div>
        <div class="mono" style="font-weight:800;font-size:15px;color:var(--emerald);">+${fmtRp(rq.amount)}</div>
        <div class="mono text-muted" style="font-size:11px;">Saldo menjadi: <b style="color:var(--text-main);">${fmtRp(newBal)}</b></div>
      </div>
    </div>
    <div style="padding:9px 12px;border-radius:10px;background:var(--bg-elevated);border:1px solid var(--border);font-size:12px;margin-bottom:12px;">
      <div><b>Channel:</b> ${esc(rq.bank_channel || '-')} • <b>Pengirim:</b> ${esc(rq.sender_name || '-')}</div>
      ${rq.transfer_note ? `<div class="text-muted" style="margin-top:3px;">Catatan: ${esc(rq.transfer_note)}</div>` : ''}
      ${rq.reject_reason ? `<div style="color:var(--rose);margin-top:3px;">Alasan Ditolak: ${esc(rq.reject_reason)}</div>` : ''}
    </div>
    ${proof ? `
      <div style="text-align:center;background:#0f172a;padding:10px;border-radius:10px;border:1px solid var(--border);margin-bottom:12px;">
        <img src="${esc(proof)}" alt="Bukti Transfer ${esc(rq.request_no)}" style="max-height:380px;max-width:100%;border-radius:6px;object-fit:contain;cursor:zoom-in;" onclick="window.open('${escJs(proof)}', '_blank')">
      </div>
    ` : '<div class="text-center text-muted" style="padding:24px;border:1px dashed var(--border);border-radius:10px;margin-bottom:12px;">Tidak ada lampiran bukti transfer.</div>'}
    <div class="modal-footer-bar" style="justify-content:space-between;">
      <div>${proof ? `<a class="btn btn-ghost btn-sm" href="${esc(proof)}" target="_blank">🔗 Buka Penuh</a>` : ''}</div>
      <div style="display:flex;gap:8px;">
        <button type="button" class="btn btn-ghost" onclick="App.closeModal()">Tutup</button>
        ${rq.status === 'pending' ? `
          <button type="button" class="btn btn-danger btn-sm" onclick="Views.reviewTopupRequestItem(${rq.id}, 'reject', '${escJs(rq.request_no)}', true)">✕ Tolak</button>
          <button type="button" class="btn btn-emerald btn-sm" onclick="Views.reviewTopupRequestItem(${rq.id}, 'approve', '${escJs(rq.request_no)}', true)">✓ Setujui Top-Up</button>
        ` : ''}
      </div>
    </div>
  `, 600);
}

async function reviewTopupRequestItem(id, decision, reqNo, fromProofModal = false) {
  let rejectReason = '';
  if (decision === 'approve') {
    if (!confirm(`Setujui top-up ${reqNo}? Saldo mitra akan langsung bertambah & tercatat di Buku Kas Global.`)) return;
  } else {
    const r = prompt(`Tolak pengajuan top-up ${reqNo}?\nMasukkan alasan penolakan (opsional):`, 'Bukti transfer tidak terbaca / mutasi belum masuk');
    if (r === null) return;
    rejectReason = r.trim();
  }
  try {
    const res = await api('reseller_topup_review', { method: 'POST', body: { id, decision, reject_reason: rejectReason } });
    if (fromProofModal) closeModal();
    toast(res.message, decision === 'approve' ? 'success' : 'warning');
    window.App?.refreshNavBadges?.();
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) reseller_topups(vc);
  } catch (err) { toast(err.message, 'error'); }
}

export const exportsMap = {
  reseller_topups,
  switchTopupTab,
  applyTopupFilters,
  resetTopupFilters,
  openTopupDirectModal,
  openTopupProofModal,
  reviewTopupRequestItem,
  deleteTopupTxItem,
};
