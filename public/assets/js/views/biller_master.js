/**
 * VizBill — Master Biller (Konfigurasi Tarif Biller, POS Loket Bayar Tagihan & Riwayat Transaksi Biller)
 */
import { api, fmtRp, esc, escJs, toast, openModal, closeModal, isFinFilterOpen, renderFinFilterToggle, renderFinKpis } from './shared.js?v=12.05';

let _bmTab = 'master';
let _bmFilters = { status: 'all', reseller_id: '', q: '' };
let _bmCache = { kpis: {}, billers: [], packages: [], transactions: [], payable_preview: [] };
let _bmPosState = { billerId: 0, searchQuery: '', invoices: [], selectedInv: null, receipt: null };

export async function biller_master(el, forcedTab = null) {
  if (forcedTab) _bmTab = forcedTab;
  const res = await api('biller_master', {
    params: {
      status: _bmFilters.status,
      reseller_id: _bmFilters.reseller_id,
      q: _bmFilters.q,
    },
  });
  const d = res.data || {};
  _bmCache = d;
  const k = d.kpis || {};
  const billers = d.billers || [];
  const packages = d.packages || [];
  const transactions = d.transactions || [];
  const activeBillers = billers.filter(b => b.status === 'active');

  if (!activeBillers.some(b => Number(b.id) === Number(_bmPosState.billerId))) {
    _bmPosState.billerId = activeBillers.length ? Number(activeBillers[0].id) : 0;
  }
  if (!_bmPosState.invoices.length && (d.payable_preview || []).length) {
    _bmPosState.invoices = d.payable_preview || [];
  }

  const activeFilterCnt = [_bmFilters.q, _bmFilters.status !== 'all', Boolean(_bmFilters.reseller_id)].filter(Boolean).length;
  const filterOpen = isFinFilterOpen('bm');
  const selAgent = activeBillers.find(b => Number(b.id) === Number(_bmPosState.billerId)) || activeBillers[0] || null;
  const inv = _bmPosState.selectedInv;

  let feePreview = 0;
  let adminPreview = Number(selAgent?.biller_admin_charge || 0);
  if (inv && selAgent) {
    const payBase = Number(inv.remaining_amount || 0);
    const pkgFee = Math.max(0, Number(inv.pkg_biller_fee || 0));
    feePreview = pkgFee > 0
      ? Math.round(pkgFee)
      : (selAgent.biller_fee_type === 'percent'
        ? Math.round(payBase * (Number(selAgent.biller_fee_value || 0) / 100))
        : Math.round(Number(selAgent.biller_fee_value || 0)));
    feePreview = Math.min(feePreview, Math.round(payBase * 0.5));
  }

  el.innerHTML = `
    <div class="fin-page">
      <div class="fin-cmd-bar">
        <div class="fin-cmd-top">
          <div class="fin-tab-pills">
            <button type="button" class="fin-tab-pill ${_bmTab === 'master' ? 'active' : ''}" onclick="Views.switchBillerTab('master')">
              <span>Master Tarif &amp; Biller</span><span class="fin-tab-cnt">${billers.length}</span>
            </button>
            <button type="button" class="fin-tab-pill ${_bmTab === 'pos' ? 'active' : ''}" onclick="Views.switchBillerTab('pos')">
              <span>POS Loket Bayar Tagihan</span><span class="fin-tab-cnt">${Number(k.payable_invoices_cnt || 0)}</span>
            </button>
            <button type="button" class="fin-tab-pill ${_bmTab === 'history' ? 'active' : ''}" onclick="Views.switchBillerTab('history')">
              <span>Riwayat Transaksi Biller</span><span class="fin-tab-cnt">${transactions.length}</span>
            </button>
          </div>
          <div class="fin-cmd-actions">
            ${_bmTab !== 'pos' ? renderFinFilterToggle('bm', 'bmFilterPanel', 'bmFilterToggleBtn', 'bmQuickResetBtn', activeFilterCnt, 'Views.resetBillerFilters()') : ''}
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.openBillerCreateModal()">+ Daftarkan Biller Baru</button>
          </div>
        </div>

        ${_bmTab !== 'pos' ? `
        <div id="bmFilterPanel" class="fin-filter-panel ${filterOpen ? '' : 'is-hidden'}">
          <div class="fin-filter-grid">
            <div>
              <label class="fin-filter-lbl">Cari Biller / No Resi / Invoice</label>
              <input id="bmQueryInp" class="input" placeholder="🔍 Nama biller, MTX/..., INV-..." value="${esc(_bmFilters.q)}" onkeydown="if(event.key==='Enter'){event.preventDefault();Views.applyBillerFilters();}">
            </div>
            <div>
              <label class="fin-filter-lbl">Status Biller</label>
              <select id="bmStatusSel" class="input" onchange="Views.applyBillerFilters()">
                <option value="all" ${_bmFilters.status === 'all' ? 'selected' : ''}>Semua Status</option>
                <option value="active" ${_bmFilters.status === 'active' ? 'selected' : ''}>✓ Aktif</option>
                <option value="suspended" ${_bmFilters.status === 'suspended' ? 'selected' : ''}>⛔ Suspended</option>
              </select>
            </div>
            <div>
              <label class="fin-filter-lbl">Filter Loket Biller</label>
              <select id="bmResSel" class="input" onchange="Views.applyBillerFilters()">
                <option value="">Semua Loket</option>
                ${billers.map(b => `<option value="${b.id}" ${String(_bmFilters.reseller_id) === String(b.id) ? 'selected' : ''}>${esc(b.name)} (${esc(b.code)})</option>`).join('')}
              </select>
            </div>
          </div>
          <div style="display:flex;justify-content:flex-end;gap:6px;">
            <button type="button" class="btn btn-primary btn-sm" onclick="Views.applyBillerFilters()">Terapkan</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="Views.resetBillerFilters()">↺ Reset</button>
          </div>
        </div>` : ''}
      </div>

      ${renderFinKpis([
        {
          key: 'master', tone: 'fin-tone-slate',
          title: 'Mitra Biller Aktif', value: `${Number(k.active_billers_cnt || 0)} / ${Number(k.biller_agents_cnt || 0)}`,
          pill: 'Loket PPOB',
          meta: `Total Saldo Biller: ${fmtRp(k.total_biller_balance || 0)}`,
          onclick: "Views.switchBillerTab('master')",
        },
        {
          key: 'pos', tone: 'fin-tone-emerald',
          title: 'Volume Tagihan Terbayar', value: fmtRp(k.biller_turnover || 0),
          pill: `${Number(k.biller_tx_count || 0)} transaksi`, valStyle: 'color:var(--emerald);',
          meta: `${Number(k.payable_invoices_cnt || 0)} invoice siap bayar di loket`,
          onclick: "Views.switchBillerTab('pos')",
        },
        {
          key: 'history', tone: 'fin-tone-amber',
          title: 'Total Fee Biller Dihasilkan', value: fmtRp(k.total_fee_earned || 0),
          pill: 'Fee Loket',
          meta: 'Komisi loket dipotong langsung saat bayar tagihan',
          onclick: "Views.switchBillerTab('history')",
        },
        {
          key: 'topup', tone: 'fin-tone-violet',
          title: 'Top-Up & Deposit Mitra', value: 'Kelola',
          pill: 'Saldo',
          meta: 'Lihat riwayat isi saldo & setujui top-up portal',
          onclick: "App.navigate('reseller_topups')",
        },
      ], _bmTab, 4)}

      <div class="card" style="padding:14px 16px;">
        ${_bmTab === 'master' ? `
          <div style="display:flex;flex-direction:column;gap:18px;">
            <div>
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;flex-wrap:wrap;gap:8px;">
                <b style="font-size:13px;">🧾 Daftar Mitra Biller &amp; Skema Fee (${billers.length})</b>
                <span class="text-muted" style="font-size:11.5px;">Mencakup mitra bertipe <b>Loket Biller</b> dan <b>Reseller + Biller</b>.</span>
              </div>
              <div class="table-wrap">
                <table class="data-table gcb-table">
                  <thead>
                    <tr>
                      <th>Mitra Biller</th>
                      <th>Tipe</th>
                      <th>Saldo &amp; Daya Beli</th>
                      <th>Skema Fee Biller</th>
                      <th>Admin Struk</th>
                      <th>Transaksi &amp; Omzet</th>
                      <th>Status</th>
                      <th class="text-right">Aksi</th>
                    </tr>
                  </thead>
                  <tbody>
                    ${billers.length ? billers.map(b => `
                      <tr>
                        <td>
                          <div class="mono" style="font-weight:800;color:var(--accent);">${esc(b.code)}</div>
                          <div style="font-weight:700;">${esc(b.name)}</div>
                          <div class="text-muted" style="font-size:10.5px;">${esc(b.owner_name)} • ${esc(b.area || '-')}</div>
                        </td>
                        <td><span class="badge ${b.agent_type === 'biller' ? 'badge-warning' : 'badge-purple'} inv-tag-xs">${b.agent_type === 'biller' ? 'Khusus Biller' : 'Reseller+Biller'}</span></td>
                        <td>
                          <div class="mono" style="font-weight:800;color:${b.balance < 0 ? 'var(--rose)' : 'var(--emerald)'};">${fmtRp(b.balance)}</div>
                          <div class="text-muted mono" style="font-size:10.5px;">Daya beli: ${fmtRp(b.available_funds)}</div>
                        </td>
                        <td class="mono" style="font-weight:700;">${b.biller_fee_type === 'percent' ? `${b.biller_fee_value}%` : fmtRp(b.biller_fee_value)} <span class="text-muted" style="font-weight:400;">(${b.biller_fee_type === 'percent' ? 'Persen' : 'Flat'})</span></td>
                        <td class="mono">${fmtRp(b.biller_admin_charge)}</td>
                        <td>
                          <div class="mono" style="font-weight:700;">${b.bill_count}x</div>
                          <div class="text-muted mono" style="font-size:10.5px;">${fmtRp(b.bill_volume)}</div>
                        </td>
                        <td><span class="badge ${b.status === 'active' ? 'badge-success' : 'badge-danger'} inv-tag-xs">${b.status === 'active' ? 'AKTIF' : 'SUSPEND'}</span></td>
                        <td class="text-right" style="white-space:nowrap;">
                          <div style="display:inline-flex;gap:4px;">
                            <button type="button" class="btn btn-emerald btn-sm inv-btn-xs" onclick="Views.openBillerPosFor(${b.id})" title="Buka POS Loket">🧾 Bayar</button>
                            <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.openBillerTopupModal(${b.id})" title="Isi Saldo Biller">💳 Saldo</button>
                            <button type="button" class="btn btn-ghost btn-sm inv-btn-xs" onclick="Views.openBillerEditModal(${b.id})" title="Edit Tarif Biller">✎ Tarif</button>
                          </div>
                        </td>
                      </tr>
                    `).join('') : '<tr><td colspan="8" class="text-center text-muted" style="padding:28px;">Belum ada Mitra Biller terdaftar. Klik <b>+ Daftarkan Biller Baru</b>.</td></tr>'}
                  </tbody>
                </table>
              </div>
            </div>

            <div>
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;flex-wrap:wrap;gap:8px;">
                <b style="font-size:13px;">⚙️ Master Fee Biller Khusus per Paket Internet (${packages.length})</b>
                <span class="text-muted" style="font-size:11.5px;">Jika diisi <b>&gt; Rp 0</b>, nominal ini memprioritaskan fee paket di atas tarif default mitra biller. Isi <b>0</b> untuk ikuti tarif mitra.</span>
              </div>
              <div class="table-wrap">
                <table class="data-table gcb-table">
                  <thead>
                    <tr>
                      <th>Kode &amp; Paket</th>
                      <th>Kategori</th>
                      <th class="text-right">Harga Paket</th>
                      <th>Fee Biller Paket (Rp)</th>
                      <th class="text-right">Simpan</th>
                    </tr>
                  </thead>
                  <tbody>
                    ${packages.length ? packages.map(p => `
                      <tr>
                        <td>
                          <span class="mono" style="font-weight:700;color:var(--accent);">${esc(p.code)}</span>
                          <span style="font-weight:700;margin-left:6px;">${esc(p.name)}</span>
                        </td>
                        <td><span class="badge badge-muted inv-tag-xs">${esc(String(p.category || 'pppoe').toUpperCase())}</span></td>
                        <td class="text-right mono">${fmtRp(p.price)}</td>
                        <td style="width:190px;">
                          <input id="bmPkgFee_${p.id}" type="number" min="0" step="500" class="input mono" style="padding:5px 8px;font-size:12px;" value="${Math.round(Number(p.biller_fee || 0))}">
                        </td>
                        <td class="text-right">
                          <button type="button" class="btn btn-primary btn-sm inv-btn-xs" onclick="Views.saveBillerPkgFee(${p.id})">💾 Simpan</button>
                        </td>
                      </tr>
                    `).join('') : '<tr><td colspan="5" class="text-center text-muted" style="padding:24px;">Belum ada paket layanan aktif.</td></tr>'}
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        ` : (_bmTab === 'pos' ? `
          <div style="display:grid;grid-template-columns:1.15fr 1fr;gap:16px;align-items:start;">
            <div>
              <div style="display:flex;gap:8px;margin-bottom:10px;flex-wrap:wrap;align-items:end;">
                <div style="flex:1;min-width:200px;">
                  <label class="fin-filter-lbl">Pilih Mitra Loket Biller *</label>
                  <select id="bmPosAgentSel" class="input" onchange="Views.selectMasterBillerAgent(this.value)">
                    ${activeBillers.length ? activeBillers.map(b => `<option value="${b.id}" ${Number(b.id) === Number(selAgent?.id) ? 'selected' : ''}>${esc(b.name)} (${esc(b.code)}) — Daya Beli: ${fmtRp(b.available_funds)}</option>`).join('') : '<option value="">Tidak ada Biller Aktif</option>'}
                  </select>
                </div>
                <div style="flex:1;min-width:200px;">
                  <label class="fin-filter-lbl">Cari Tagihan Pelanggan (Nama / Kode / INV / PPPoE)</label>
                  <div style="display:flex;gap:6px;">
                    <input id="bmPosSearchInp" class="input" value="${esc(_bmPosState.searchQuery || '')}" placeholder="🔍 Ketik nama atau no invoice..." onkeydown="if(event.key==='Enter'){event.preventDefault();Views.searchMasterBillerBills();}">
                    <button type="button" class="btn btn-primary btn-sm" onclick="Views.searchMasterBillerBills()">Cari</button>
                  </div>
                </div>
              </div>

              <div class="table-wrap" style="max-height:380px;overflow:auto;border:1px solid var(--border);border-radius:10px;">
                <table class="data-table gcb-table">
                  <thead>
                    <tr>
                      <th>Invoice &amp; Pelanggan</th>
                      <th>Paket &amp; JT</th>
                      <th class="text-right">Sisa Tagihan</th>
                      <th class="text-right">Pilih</th>
                    </tr>
                  </thead>
                  <tbody>
                    ${(_bmPosState.invoices || []).length ? _bmPosState.invoices.map(iv => `
                      <tr style="cursor:pointer;${Number(inv?.id) === Number(iv.id) ? 'background:rgba(30,75,122,0.08);' : ''}" onclick="Views.pickMasterBillerBill(${iv.id})">
                        <td>
                          <div class="mono" style="font-weight:700;color:var(--accent);">${esc(iv.invoice_no)}</div>
                          <div style="font-weight:700;font-size:12px;">${esc(iv.full_name)}</div>
                          <div class="text-muted mono" style="font-size:10.5px;">${esc(iv.customer_code)} • ${esc(iv.area || '-')}</div>
                        </td>
                        <td>
                          <div style="font-size:12px;font-weight:600;">${esc(iv.package_name || '-')}</div>
                          <div class="text-muted mono" style="font-size:10.5px;">JT: ${esc(iv.due_date || '-')} <span class="badge ${iv.status === 'overdue' ? 'badge-danger' : 'badge-warning'} inv-tag-xs">${esc(String(iv.status).toUpperCase())}</span></div>
                        </td>
                        <td class="text-right mono" style="font-weight:800;color:var(--rose);">${fmtRp(iv.remaining_amount)}</td>
                        <td class="text-right"><button type="button" class="btn btn-primary btn-sm inv-btn-xs">Pilih</button></td>
                      </tr>
                    `).join('') : '<tr><td colspan="4" class="text-center text-muted" style="padding:28px;">Tidak ada tagihan terbuka yang cocok.</td></tr>'}
                  </tbody>
                </table>
              </div>
            </div>

            <div style="padding:14px 16px;border-radius:12px;border:1px solid var(--border);background:var(--bg-elevated);">
              <h4 style="margin:0 0 10px 0;font-size:13.5px;">🧾 Rincian Pembayaran Loket Biller</h4>
              ${_bmPosState.receipt ? `
                <div style="padding:12px;border-radius:10px;background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.3);margin-bottom:12px;font-size:12px;">
                  <div style="font-weight:800;color:var(--emerald);margin-bottom:4px;">✅ Pembayaran Loket Berhasil (${esc(_bmPosState.receipt.receipt_no)})</div>
                  <div>Invoice <b class="mono">${esc(_bmPosState.receipt.invoice_no)}</b> a.n <b>${esc(_bmPosState.receipt.customer_name)}</b> • Net Debit: <b class="mono">${fmtRp(_bmPosState.receipt.net_debit)}</b> • Fee Biller: <b class="mono">${fmtRp(_bmPosState.receipt.fee_earned)}</b></div>
                  <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px;">
                    <a class="btn btn-primary btn-sm inv-btn-xs" href="${esc(_bmPosState.receipt.print_biller_url)}" target="_blank">🖨 Struk Loket</a>
                    <a class="btn btn-ghost btn-sm inv-btn-xs" href="${esc(_bmPosState.receipt.print_thermal_url)}" target="_blank">🖨 Thermal</a>
                    <a class="btn btn-ghost btn-sm inv-btn-xs" href="${esc(_bmPosState.receipt.print_a4_url)}" target="_blank">📄 A4</a>
                  </div>
                </div>
              ` : ''}

              ${selAgent && inv ? `
                <form id="bmPosPayForm">
                  <div style="font-size:12px;display:flex;flex-direction:column;gap:6px;margin-bottom:12px;">
                    <div style="display:flex;justify-content:space-between;"><span>Loket Biller:</span><b>${esc(selAgent.name)} (${esc(selAgent.code)})</b></div>
                    <div style="display:flex;justify-content:space-between;"><span>Daya Beli Tersedia:</span><b class="mono" style="color:var(--emerald);">${fmtRp(selAgent.available_funds)}</b></div>
                    <div style="display:flex;justify-content:space-between;"><span>Pelanggan / Invoice:</span><b class="mono">${esc(inv.invoice_no)} • ${esc(inv.full_name)}</b></div>
                    <div style="display:flex;justify-content:space-between;"><span>Sisa Tagihan:</span><b class="mono" style="color:var(--rose);">${fmtRp(inv.remaining_amount)}</b></div>
                  </div>
                  <div class="form-group">
                    <label class="form-label">Nominal Bayar Tagihan (Rp)</label>
                    <input id="bmPosPayAmt" type="number" class="input mono" min="1000" max="${Math.ceil(Number(inv.remaining_amount || 0))}" value="${Math.round(Number(inv.remaining_amount || 0))}" oninput="Views.recalcMasterBillerPay()" required>
                  </div>
                  <div class="form-group">
                    <label class="form-label">Catatan Resi (Opsional)</label>
                    <input id="bmPosNotes" class="input" placeholder="Pembayaran loket mitra...">
                  </div>
                  <div style="padding:10px 12px;border-radius:10px;border:1px dashed var(--border);font-size:12px;margin-bottom:12px;">
                    <div style="display:flex;justify-content:space-between;"><span>Estimasi Fee Biller${Number(inv.pkg_biller_fee || 0) > 0 ? ' (Tarif Paket)' : ''}:</span><b id="bmPosFeeVal" class="mono" style="color:var(--emerald);">+${fmtRp(feePreview)}</b></div>
                    <div style="display:flex;justify-content:space-between;margin-top:3px;"><span>Biaya Admin Struk Pelanggan:</span><b class="mono">${fmtRp(adminPreview)}</b></div>
                    <div style="display:flex;justify-content:space-between;margin-top:3px;"><span>Total Bayar Pelanggan di Loket:</span><b id="bmPosCustTotVal" class="mono">${fmtRp(Math.round(Number(inv.remaining_amount || 0)) + adminPreview)}</b></div>
                    <div style="display:flex;justify-content:space-between;margin-top:4px;padding-top:4px;border-top:1px dashed var(--border);"><span><b>Potong Saldo Loket (Net Debit):</b></span><b id="bmPosNetVal" class="mono" style="color:var(--accent);">${fmtRp(Math.max(0, Number(inv.remaining_amount || 0) - feePreview))}</b></div>
                    <div id="bmPosBalWarn" style="display:${Math.max(0, Number(inv.remaining_amount || 0) - feePreview) > Number(selAgent.available_funds || 0) + 0.01 ? 'block' : 'none'};margin-top:6px;color:var(--rose);font-size:11px;font-weight:700;">⚠ Saldo + limit loket tidak cukup untuk transaksi ini.</div>
                  </div>
                  <button id="bmPosPaySubmitBtn" type="button" class="btn btn-emerald" style="width:100%;" ${Math.max(0, Number(inv.remaining_amount || 0) - feePreview) > Number(selAgent.available_funds || 0) + 0.01 ? 'disabled' : ''} onclick="Views.submitMasterBillerPayment()">✓ Proses Pembayaran Loket</button>
                </form>
              ` : `
                <div class="text-center text-muted" style="padding:36px 12px;font-size:12.5px;">
                  ${!selAgent ? 'Daftarkan atau aktifkan minimal 1 Mitra Biller terlebih dahulu.' : 'Pilih salah satu tagihan pelanggan di sebelah kiri untuk memproses pembayaran via Loket Biller.'}
                </div>
              `}
            </div>
          </div>
        ` : `
          <div class="table-wrap">
            <table class="data-table gcb-table">
              <thead>
                <tr>
                  <th>Tanggal &amp; No Resi</th>
                  <th>Loket Biller</th>
                  <th>Invoice &amp; Pelanggan</th>
                  <th class="text-right">Tagihan (Gross)</th>
                  <th class="text-right">Fee Biller</th>
                  <th class="text-right">Net Debit Saldo</th>
                  <th class="text-right">Cetak</th>
                </tr>
              </thead>
              <tbody>
                ${transactions.length ? transactions.map(t => `
                  <tr>
                    <td>
                      <div class="mono" style="font-weight:700;color:var(--accent);">${esc(t.tx_no)}</div>
                      <div class="text-muted mono" style="font-size:10.5px;">${esc(String(t.created_at || '').slice(0, 16))}</div>
                    </td>
                    <td>
                      <div style="font-weight:700;">${esc(t.reseller_name)}</div>
                      <div class="text-muted mono" style="font-size:10.5px;">${esc(t.reseller_code)}</div>
                    </td>
                    <td>
                      <div class="mono" style="font-weight:700;">${esc(t.reference_code || '-')}</div>
                      <div class="text-muted" style="font-size:11px;">${esc(t.customer_name || '-')}</div>
                    </td>
                    <td class="text-right mono" style="font-weight:700;">${fmtRp(t.gross_amount)}</td>
                    <td class="text-right mono" style="color:var(--emerald);">+${fmtRp(t.commission_amount)}</td>
                    <td class="text-right mono" style="font-weight:700;">${fmtRp(t.net_amount)}</td>
                    <td class="text-right"><a class="btn btn-ghost btn-sm inv-btn-xs" href="print.php?type=biller_receipt&tx_no=${encodeURIComponent(t.tx_no)}" target="_blank">🖨 Resi</a></td>
                  </tr>
                `).join('') : '<tr><td colspan="7" class="text-center text-muted" style="padding:32px;">Belum ada transaksi Loket Biller pada filter ini.</td></tr>'}
              </tbody>
            </table>
          </div>
        `)}
      </div>
    </div>
  `;
}

function switchBillerTab(tab) {
  _bmTab = tab;
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) biller_master(vc);
}

function applyBillerFilters() {
  _bmFilters = {
    q: (document.getElementById('bmQueryInp')?.value || '').trim(),
    status: document.getElementById('bmStatusSel')?.value || 'all',
    reseller_id: document.getElementById('bmResSel')?.value || '',
  };
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) biller_master(vc);
}

function resetBillerFilters() {
  _bmFilters = { status: 'all', reseller_id: '', q: '' };
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) biller_master(vc);
}

function openBillerCreateModal() {
  if (typeof Views.openPartnerModal === 'function') {
    Views.openPartnerModal(null, 'biller', () => {
      const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
      if (vc) biller_master(vc);
    });
  }
}

function openBillerEditModal(id) {
  const b = (_bmCache.billers || []).find(x => Number(x.id) === Number(id));
  if (b && typeof Views.openPartnerModal === 'function') {
    Views.openPartnerModal(b, b.agent_type || 'biller', () => {
      const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
      if (vc) biller_master(vc);
    });
  }
}

function openBillerTopupModal(id) {
  const b = (_bmCache.billers || []).find(x => Number(x.id) === Number(id));
  if (b && typeof Views.openPartnerTopupModal === 'function') {
    Views.openPartnerTopupModal(b, () => {
      const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
      if (vc) biller_master(vc);
    });
  }
}

async function saveBillerPkgFee(packageId) {
  const inp = document.getElementById(`bmPkgFee_${packageId}`);
  const fee = Math.max(0, Number(inp?.value || 0));
  try {
    const res = await api('biller_package_fee_save', { method: 'POST', body: { package_id: packageId, biller_fee: fee } });
    _bmPosState.invoices = [];
    _bmPosState.selectedInv = null;
    toast(res.message, 'success');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) biller_master(vc);
  } catch (err) { toast(err.message, 'error'); }
}

function openBillerPosFor(billerId) {
  _bmPosState.billerId = Number(billerId);
  _bmPosState.receipt = null;
  _bmTab = 'pos';
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) biller_master(vc);
}

function selectMasterBillerAgent(id) {
  _bmPosState.billerId = Number(id || 0);
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) biller_master(vc, 'pos');
}

async function searchMasterBillerBills() {
  const q = (document.getElementById('bmPosSearchInp')?.value || '').trim();
  _bmPosState.searchQuery = q;
  try {
    const res = await api('reseller_bill_search', { params: { q } });
    _bmPosState.invoices = res.data || [];
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) biller_master(vc, 'pos');
  } catch (err) { toast(err.message, 'error'); }
}

function pickMasterBillerBill(invId) {
  _bmPosState.selectedInv = (_bmPosState.invoices || []).find(x => Number(x.id) === Number(invId)) || null;
  _bmPosState.receipt = null;
  const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
  if (vc) biller_master(vc, 'pos');
}

function recalcMasterBillerPay() {
  const billers = (_bmCache.billers || []).filter(b => b.status === 'active');
  const selAgent = billers.find(b => Number(b.id) === Number(_bmPosState.billerId)) || billers[0] || null;
  const inv = _bmPosState.selectedInv;
  if (!selAgent || !inv) return;
  const payAmt = Math.max(0, Number(document.getElementById('bmPosPayAmt')?.value || 0));
  const pkgFee = Math.max(0, Number(inv.pkg_biller_fee || 0));
  let fee = pkgFee > 0
    ? Math.round(pkgFee)
    : (selAgent.biller_fee_type === 'percent'
      ? Math.round(payAmt * (Number(selAgent.biller_fee_value || 0) / 100))
      : Math.round(Number(selAgent.biller_fee_value || 0)));
  fee = Math.min(fee, Math.round(payAmt * 0.5));
  const net = Math.max(0, payAmt - fee);
  const custTot = payAmt + Number(selAgent.biller_admin_charge || 0);
  const shortFunds = net > Number(selAgent.available_funds || 0) + 0.01;
  const elF = document.getElementById('bmPosFeeVal');
  const elN = document.getElementById('bmPosNetVal');
  const elCT = document.getElementById('bmPosCustTotVal');
  const elWarn = document.getElementById('bmPosBalWarn');
  const elBtn = document.getElementById('bmPosPaySubmitBtn');
  if (elF) elF.textContent = `+${fmtRp(fee)}`;
  if (elN) elN.textContent = fmtRp(net);
  if (elCT) elCT.textContent = fmtRp(custTot);
  if (elWarn) elWarn.style.display = shortFunds ? 'block' : 'none';
  if (elBtn) elBtn.disabled = shortFunds || payAmt < 1000;
}

async function submitMasterBillerPayment() {
  if (!_bmPosState.billerId || !_bmPosState.selectedInv) {
    toast('Pilih Loket Biller dan Invoice terlebih dahulu.', 'warning');
    return;
  }
  const payAmount = Number(document.getElementById('bmPosPayAmt')?.value || 0);
  const notes = (document.getElementById('bmPosNotes')?.value || '').trim();
  try {
    const res = await api('reseller_bill_pay', {
      method: 'POST',
      body: {
        reseller_id: _bmPosState.billerId,
        invoice_id: _bmPosState.selectedInv.id,
        pay_amount: payAmount,
        notes,
      },
    });
    _bmPosState.receipt = res.data || null;
    _bmPosState.selectedInv = null;
    _bmPosState.invoices = [];
    toast(res.message, 'success');
    const vc = (document.getElementById('hubSubContent') || document.getElementById('viewContainer'));
    if (vc) biller_master(vc, 'pos');
  } catch (err) { toast(err.message, 'error'); }
}

export const exportsMap = {
  biller_master,
  switchBillerTab,
  applyBillerFilters,
  resetBillerFilters,
  openBillerCreateModal,
  openBillerEditModal,
  openBillerTopupModal,
  saveBillerPkgFee,
  openBillerPosFor,
  selectMasterBillerAgent,
  searchMasterBillerBills,
  pickMasterBillerBill,
  recalcMasterBillerPay,
  submitMasterBillerPayment,
};
